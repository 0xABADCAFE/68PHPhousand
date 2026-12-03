```
    _/_/_/    _/_/    _/_/_/   _/    _/  _/_/_/   _/                                                            _/
  _/       _/    _/  _/    _/ _/    _/  _/    _/ _/_/_/     _/_/   _/    _/   _/_/_/    _/_/_/  _/_/_/     _/_/_/
 _/_/_/     _/_/    _/_/_/   _/_/_/_/  _/_/_/   _/    _/ _/    _/ _/    _/ _/_/      _/    _/  _/    _/ _/    _/
_/    _/ _/    _/  _/       _/    _/  _/       _/    _/ _/    _/ _/    _/     _/_/  _/    _/  _/    _/ _/    _/
 _/_/     _/_/    _/       _/    _/  _/       _/    _/   _/_/    _/_/_/  _/_/_/      _/_/_/  _/    _/   _/_/_/

>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>>> Damn you, linkedin, what have you started ? <<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<<
```
# 68PHPhousand

The world's least sensible 68000 emulator, spiritual successor to [SixPHPhive02](https://github.com/0xABADCAFE/sixphphive02).

## Architecture

The design separates the CPU from the outside world and uses dependency injection to attach external devices to the CPU. Inside the CPU, abstractions are minimal and functional e.g.

- Register sets and basic state.
- Addressing mode calculators.

An internal array maps 68000 opcode words to specific closure handelers that execute the operation required. These handlers are either:

- Defined directly.
- Metaprogrammed using template code that is evaluated when the CPU is instantiated.

The CPU class is rather monolithic and quite coupled internally for performance reasons. To make the code more manageable, logical areas of concern are separated out into traits that are composed together.

## Design Decisions

### Interpreter Model

The basic operation of the interpreter is to fetch the next instruction word from the program counter, decode it then execute the logic, fetching any additional extension words needed along the way.

- The original intent was to use a pretty simple nested `switch/case` approach to the decode stage. For example, the upper 4 bits of the word could be switched to choose the _instruction line_, which most 68000 instructions are grouped by. Next, another switch, performed on more specific bits in the word and calling out to specific reusable handlers where possible.
- Experimentation with this approach quickly revealed that this approach was not particularly performant or simple.

In the end, the solution adopted takes the entire instruction opcode word and uses it as a key to a map of closure functions, where each closure performs the complete operation indicated by the instruction word. This turned out to be much faster and more predictable:

- The map lookup has constant time semantics because all instruction opcodes are the same length and map lookup scales with key length.
- The function called can perform as much of the necessary logic as needed using simple imperative code.

On the flip side, it's well known that indirections like this aren't free:

- A simple test that creates an array of 32K empty closures and calls them 100,000,000 times gave a very repeatable througput of ~32M calls/sec on an old i7 7500U used as a reference.
- This gave a theoretical light-speed of 32 MIPs for this solution on the hardware, but neglects the cost of any IO or logic.
- Good enough and far more predictable than a tree of nested, conditional logic.

The principle downside of this approach is that it requires potentially very many handler functions to be written, up to one for each supported opcode:

- Many functions would differ ony by some minor detail, e.g. the operand size, addressing mode, small immediate value etc.
- Manually writing that many would be tedious and error prone.

To solve this issue, while allowing for each function to be tailored to the specific operand size and other concerns, handler functions are _templated_:

- Leans into PHP's ability to rapidly process templates to generate output.
- In this case, the output is the PHP code that defines a handler function.
- Template processing is specialised to take care of operand sizes, etc. implicitly.
- The generated functions are evaluated into existence on startup and assigned to their opcode indexes:
    - Typically one generated handler is indexed to multiple opcodes that differ by addressing mode as this is already abstracted out.

### Error Handling

Lots of things can theoretically go wrong during the execution of an instruction. For example, a read from or write to some location could fail because nothing is configured to exist there.

One approach would be to make read operations have nullable returns to indicate a problem like this and similarly a write operation could return a boolean. Aside from the asymmetry of this, it means that every access has to be specifically checked and in any well-behaved code that's a penalty. A tight interpreter loop benefits from not having to continuously check for errors.

An obvious solition is to use Exceptions. However, exception construction is pretty expensive and we aren't really interested in the stack trace because we aren't actually dealing with a software exception in the traditional sense, we are looking for an alternative return path. To achieve this, the implementation actually instantiates a number of member exception instances that constructed at startup are thrown to initiate 68000 exception processing:

```php
        // Halting or actual interpreter errors
        try {
            while (true) {
                // Interpreted 68000 errors
                try {
                    while(true) {
                        $iOpcode = $this->oOutside->readWord($this->iProgramCounter);
                        $this->iProgramCounter += ISize::WORD;
                        $this->aHandler[$iOpcode]($iOpcode);
                    };
                }
                catch (Fault\Access $oFault) {
                    $this->processAccessError();
                }
                catch (Fault\Address $oFault) {
                    $this->processAddressError();
                }
                catch (\DivisionByZeroError $oFault) {
                    $this->processZeroDivideError();
                }
                // Other exception vector types
            }
        }
        catch (Halted $oHalt) {
           // bail
        }

```


### Intentional User Mode Differences from 68000

By design, there are some differences to the 68000 the emulation core does not specifically handle. The following divergences affect both user and supervisor mode:

- Full 32-bit addressing:
    - All 32 bits of the address are exposed to the _IBusAccessible_ implementation.
    - An _IBusAccessible_ Address24Bit adapter is provided that masks off the upper 8 bits of an address to better simulate the original 24-bit addressing behaviour.

- Bus width:
    - The original 68000 transfers 16-bit word at a time. For predecrement and postincrement addressing modes, this means that should an address or access fault occur for a long sized access, a given register may only have been half updated, e.g. adjusted by 2 and not 4.
    - _IBusAccessible_ accesses will always transfer a full byte, word or long and any registers affected by predecrement/postincrement updated accordingly.

- Misaligned accesses:
    - The original 68000 is incapable of accessing a word or long on an odd address boundary, triggering an access fault.
    - This will not happen by default. An _IBusAccessible_ WordAligned adapter is provided that will trigger an access fault for misalgned word/long accesses.

- Branch displacements:
    - Branch displacements recognise 0xFF in the short displacement field as indicating that a 32-bit long branch displacement follows, as per the 68020+

Using the WordAligned and Address24Bit adapters together more faithfully recreate the access fault behaviour of the original 68000 at the cost of making memory accesses slower.

Without these adapters, the normal user mode operation is more akin to a 68020 running 68000 object code.

### Intentional Supervisor Mode differences from the 68000

The following supervisor mode differces are intentional:

- Vector Base Register:
    - Initially set to 0, this allows the relocation of the vector base for exception handling.
    - The MOVEC instruction is implemented to facilitate management of the VBR. Also supports the USP.


# Work In Progress

Follows a similar design principle to [SixPHPhive02](https://github.com/0xABADCAFE/sixphphive02/tree/main) with a decoupled memory / CPU model.

The implementation makes heavy use of `assert()` which is required for the basic tests to function. Assertions should be disabled for performance when running code normally.

## 68k-to-PHP JIT

The emulator requires PHP 8.5 or newer. `PH680P0` enables translation on construction and after a CPU reset. A supervisor program can change CACR with `MOVEC`. From PHP, call `$oCPU->setRegister('cacr', 0)` to select interpreter mode.

`executeFor($iBudget)` attempts up to that many guest instructions and returns the number retired. A fault uses one attempt and installs the exception handler PC. A completed `STOP` counts as retired. `execute()` uses the same dispatcher until the guest stops.

| CACR bit | Effect |
| --- | --- |
| 0, enable | Use translations. Clearing the bit keeps valid entries for later use. |
| 1, freeze | Use existing valid entries and handle misses in the interpreter. |
| 2, clear entry | Discard spans that cover the four-byte index selected by CAAR bits 7 to 2, including spans that start before that index. |
| 3, clear all | Discard all spans. |

Clear commands read back as zero. A `PH680P0` reset restores CACR to enable only, clears CAAR and invalidates the translation cache. The control bits follow the [M68020 user manual, §4.3](https://www.nxp.com/docs/en/reference-manual/M68020UM.pdf#page=51).

The compiler emits `NOP`, `MOVEQ`, short `BRA` and conditional branches, and `DBF`. It also emits `ADDQ` and `SUBQ` to `Dn`, `An` or `(An)`. Quick arithmetic on `An` supports word and long sizes. Branches to an instruction in the span stay in the same PHP closure, including backward branches that form a loop. Branches leaving the span, unsupported opcodes, and instruction budgets return to the dispatcher at the next guest PC. With the trace bit set or the older experimental jump and immediate caches enabled, `PH680P0` uses the interpreter.

Translation starts on the second visit to an eligible entry PC with the same code version. Each of the 256 cache slots holds at most one span, and each span covers up to 24 instructions within a single 256-byte guest page. A closure returns to the dispatcher after at most 256 retired instructions. The compiler reads code from `BinaryRAM` or `CodeROM`, either directly or through `PagedMap`. Other code devices and bus adapters use interpreter fetches unless the device supplies the side-effect-free instruction source interface.

RAM writes invalidate the version for every touched code page, including later instructions and extension words in overlapping spans. The RAM version table has 256 buckets, so pages with colliding indices invalidate conservatively. Bus instructions use the normal data bus and make current registers and PC visible to the device. They check for invalidation before continuing. Replacing the bus flushes translations and rebinds effective addressing modes. Adding a mapping to `PagedMap` leaves existing pages attached and makes the new page available on the next dispatch.

### Benchmarks

Run these commands from the repository root.

```sh
php -dzend.assertions=-1 -dopcache.enable_cli=0 test/bench_translation.php
php -dzend.assertions=-1 -dopcache.enable_cli=1 -dopcache.jit_buffer_size=32M -dopcache.jit=tracing test/bench_translation.php
```

Each workload executes 262,144 instructions. The register workload performs three quick arithmetic operations per `DBF` iteration. The bus workload performs three read-modify-write operations per iteration on RAM mapped separately from the ROM holding the loop. Each row gives the median of nine timed runs after four warm-up runs. Compile times measure template rendering and closure creation over 11 cold compilations. The interpreter loop and instruction-word cache use the jump and immediate cache settings from `test/bench_rom.php`.

Measured on PHP 8.5.13, pinned to one logical CPU of a shared Intel Xeon W-11955M host. Throughput is in millions of guest instructions per second.

| Workload | OPcache JIT | Interpreter loop | Word cache | `PH680P0` interpreter | 68k-to-PHP JIT | Compile (µs) |
| --- | --- | ---: | ---: | ---: | ---: | ---: |
| Registers | Off | 1.77 | 2.19 | 1.48 | 3.80 | 242.2 |
| Registers | Tracing | 2.51 | 2.81 | 2.35 | 5.91 | 102.7 |
| Bus | Off | 1.22 | 1.34 | 1.08 | 1.45 | 287.3 |
| Bus | Tracing | 2.04 | 2.20 | 1.87 | 2.07 | 1277.2 |

The guest JIT was 1.73 to 2.11 times as fast as the word cache on the register loop. On the bus loop it was about 9% faster with OPcache JIT off and 6% slower with OPcache tracing enabled. The data bus and its state checks remain on the execution path for each memory instruction. Absolute throughput varied across runs on the shared host.


# Interfaces

Under the root namespace, `ABadCafe\G8PHPhousand\` the following interfaces exist.

## IDevice

Principle interface for any device (CPU or something attached) that can be soft or hard reset.

## Device\IReadable

Defines an entity that can be read from as byte, word (16-bit) or long (32-bit). All values read are considered to be raw/unsigned.

## Device\IWriteable

Defines an entity that can be written to as byte, word (16-bit) or long (32-bit). All values written are considered to be raw/unsigned.

## Device\IBusAccessible

Union inteface of _IDevice_, _Device\IReadable_ and _Device\IWriteable_. Most devices will implement this interface.

## Device\IAddressMapped

Defines the position and size of an entity within the 68000 address map.

## Device\IMemory

Union of _IBusAccessible_ and _IAddressMapped_ for a potentially relocatable block of memory.

## Device\NullDevice

_IBusAccessible_ implementation that ignores all writes and returns zero for all reads.

## Processor\IRegister

Enumerates general purpose (data/address) registers.

## Processor\IConditionCode

Enumerates the 16 standard condition codes used by branching/conditional set.

## Processor\IOpcode

Various masks and other enumerated values needed for decoding instruction words.

## Processor\EAMode\IReadOnly

Read-only interface for an Effective Address target, such as a specific register or memory location.

## Processor\EAMode\IReadWrite

Writeable extension of _Processor\EATarget\IReadOnly_.

# Classes/Traits

## Device\PageMapped

_IBusAccessible_ implementation that manages a set of other _IBusAccessible_ instances that are placed at specific locations within a paged view of the address space to facilitate the wiring of virtual hardware.

- The size of the pages are a power of 2, from 256 to 65536.
- _IBusAccessible_ instances are expected to occupy a contiguous span of pages. However it is possible to add the same instance to different parts of the memory map for mirroring or other use cases.
- No two _IBusAccessible_ instances may occupy the same page.
- The upper bits of an address are used to identify the page and therefore the _IBusAccessible_ instance to route an IO request to.
- No address translation is performed. An _IBusAccessible_ instance mapped to address 0x1000 will still see the address as 0x1000.


## Device\Memory\BinaryRAM

Implementation of _Device\IMemory_ that manages a block of memory of a given length, with some given start address. The length and start addresses must be divisible by 4. Memory is managed as a binary string with big-endian semantics for word/long accesses. There are no alignment assertions for the memory (these may be made by the CPU), but addresses are asserted to be within bounds and the values written are asserted to be within the unsigned limits implied by the access size.

## Device\Memory\SparseRAM

Implementation of _Device\IMemory_ that treats the memory as an associative array of address/value bytes. This covers the full address range.

## Device\Memory\SparseWordRAM

Variant of _SparseRAM_ that models the memory as 16-bit words. This is intended to have the fastest read performance for basic code.

## Device\Memory\CodeROM

_Device\IMemory_ implementation as a sparse word-based ROM that accepts a raw binary image to load.

## Processor\Base

Abstract base implementation of the CPU, defining the main state and the basic _IDevice_ requirements.

## Processor\RegisterSet

Simple structure type that manages a set of 8 explicit integer values and an index array to allow them to be selected by register number and various masked values from within opcodes.

## Processor\DataRegisterSet

Concretisation of +RegisterSet_ specifically for the Data Registers. This assists with type safety to ensure the correct register sets are used by addressing mode implementations.

## Processor\AddressRegisterSet

Concretisation of _RegisterSet_ specifically for the Address Registers. This assists with type safety to ensure the correct register sets are used by addressing mode implementations.

## Processor\TRegisterUnit

Implementation logic for maintaining the _DataRegisterSet_, _AddressRegisterSet_, Program Counter, Condition Code and Status Registers.

## Processor\TAddressUnit

Implementation logic for addressing modes. Manages the set of EAModes that are available.

## Processor\EAMode\Direct\*

Implementations of addressing modes that directly access register values or immediates:

- DataRegister `dN`
- AddressRegister `aN`
- Immediate `#N`

## Processor\EAMode\Indirect\*

- Basic `(aN)`
- Displacement `d16(aN)`, `d16(pc)`
- PostIncrement `(aN)+`
- PreDecrement `-(aN)`
- Indexed `d8(aN,xN.w|.l)`, `d8(pc,xN.w|.l)`

Implementations of addressing modes that use indirection to access values in memory. A specific concretisation exists for PostIncrement and PreDecrement for the A7 register, which maintains word alignment.

## Processor\EAMode\TWithBusAccess

Trait that provides external memory access to addressing mode calculations.

## Processor\EAMode\TWithExtensionWords

Trait that provides the necessary mechanisms to fetch extension words used for addressing modes.

## Processor\EAMode\TWithLatch

Trait that provides latching of the effective address calculated for read, to be reused on write. For destination effective address modes, an operand effective address is generated on access and reused on write.

## Processor\EAMode\TWithoutLatch

Counterpart to TWithLatch that provides a no-op implementation of resetLatch() so that EAModes can share a common interface where there are specific behavioural exceptions.
