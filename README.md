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

## Requirements

Use 64-bit PHP 8.5 or later and load [`src/bootstrap.php`](src/bootstrap.php). Run [`./run_tests.sh`](test/run_tests.sh) from `test/`. The script enables PHP assertions for the test suite.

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

The bus can throw a reusable PHP exception for an access or address fault. `PH680P0` catches it, builds the guest exception frame and loads the PC from the vector. This keeps fault checks out of the opcode handlers' normal bus accesses. See [`executeFor()`](#68k-to-php-jit) for how handled faults affect the instruction budget.

### Intentional User Mode Differences from 68000

By design, there are some differences to the 68000 the emulation core does not specifically handle. The following divergences affect both user and supervisor mode:

- Full 32-bit addressing:
    - All 32 bits of the address are exposed to the _IBusAccessible_ implementation.
    - An _IBusAccessible_ Address24Bit adapter is provided that masks off the upper 8 bits of an address to better simulate the original 24-bit addressing behaviour.

- Bus width:
    - The original 68000 transfers 16-bit word at a time. For predecrement and postincrement addressing modes, this means that should an address or access fault occur for a long sized access, a given register may only have been half updated, e.g. adjusted by 2 and not 4.
    - _IBusAccessible_ accesses will always transfer a full byte, word or long and any registers affected by predecrement/postincrement updated accordingly.

- Misaligned accesses:
    - The original 68000 raises an address error on a word or long access at an odd address.
    - Use the `WordAligned` adapter to enforce this behaviour.

- Branch displacements:
    - Branch displacements recognise 0xFF in the short displacement field as indicating that a 32-bit long branch displacement follows, as per the 68020+

Use `WordAligned` and `Address24Bit` together for 68000 alignment and 24-bit addressing.

Without these adapters, the normal user mode operation is more akin to a 68020 running 68000 object code.

### Intentional Supervisor Mode Differences from the 68000

The vector base register starts at zero and lets supervisor code relocate the exception vectors. Supervisor `MOVEC` can access the VBR and USP, as well as the cache registers below.

## 68k-to-PHP JIT

`PH680P0` sets the CACR enable bit on construction and reset. To translate code, attach an [`InstructionCache`](src/Processor/InstructionCache.php) configured for the current bus. The interpreter fetches instructions through the bus when no cache is attached or an address is outside the configured ranges. Guest translation works with PHP's OPcache JIT disabled.

```php
use ABadCafe\G8PHPhousand\Device\Memory\CodeROM;
use ABadCafe\G8PHPhousand\Processor\InstructionCache;
use ABadCafe\G8PHPhousand\Processor\PH680P0;

require 'src/bootstrap.php';

$oROM = new CodeROM(pack('n', 0x60FE)); // A short branch back to itself.
$oCPU = new PH680P0($oROM);
$oCPU->setInstructionCache(new InstructionCache([[0, $oROM->getLength(), true]]));
$oCPU->executeFor(1000);
```

Each range specifies a start address, a byte length and an optional immutability flag. Use addresses as seen by the CPU, including when the bus uses an adapter. Ranges must be disjoint, with even starts and lengths. Add only ranges where instruction reads are repeatable and have no side effects. Leave the flag out for writable code. Set it to `true` only when the code and its mapping stay fixed until the cache is cleared.

Supervisor `MOVEC` can access CACR and CAAR. From PHP, call `$oCPU->setRegister('cacr', 0)` to select the interpreter.

`executeFor($iBudget)` attempts up to that many guest instructions and returns the number retired. A handled guest fault spends one attempt and loads the handler address from its vector. A completed `STOP` retires and ends the call. `execute()` calls `executeFor(PHP_INT_MAX)`.

| CACR bit | Effect |
| --- | --- |
| 0, enable | Use translations. Clearing the bit keeps valid entries for later use. |
| 1, freeze | Use existing valid entries and handle misses in the interpreter. |
| 2, clear entry | Discard spans that cover the four-byte index selected by CAAR bits 7 to 2, including spans that start before that index. |
| 3, clear all | Discard all spans. |

Clear commands read back as zero. Every CACR write sets enable and freeze from the value written, including a write that clears entries. A CPU reset clears CAAR and discards all translations. The bit assignments come from the [M68020 user manual, §4.3](https://www.nxp.com/docs/en/reference-manual/M68020UM.pdf#page=51). On a physical 68020, reset clears the enable bit.

The compiler emits `NOP`, `MOVEQ`, `DBF` and short `BRA` and `Bcc` branches. It also emits `ADDQ` and `SUBQ` to `Dn`, `An` or `(An)`. Quick arithmetic on `An` supports word and long sizes. A branch within the span stays in the closure. A branch out of the span returns to the dispatcher at its target. The interpreter handles unsupported instructions at their original PC. With the trace bit set or the experimental jump or immediate cache enabled, `PH680P0` uses the interpreter.

The first eligible visit records the entry PC. The next visit can compile it if the record is still cached and the cache is unfrozen. Each of the 256 slots holds at most one span of up to 24 instructions. A span stays within one configured range and one 256-byte code page. A closure returns after at most 256 retired instructions.

A loop of `ADDQ` and `SUBQ` on data registers followed by `DBF` back to the entry can run in batches if the arithmetic leaves the counter register alone. The closure runs as many whole iterations as the counter and budget allow, then publishes the final condition codes. With one arithmetic instruction per register, it combines the repeated updates at the original operand size. If the loop finishes with budget left, execution continues at the next compiled instruction in the span. When the budget is too small for one iteration, the closure executes instructions individually.

The cache delegate compares the saved words of a writable span through the bus on entry. After a translated data access, it checks each subsequent opcode and extension just before executing that instruction. These checks catch changes through aliases and changes to the mapping. Immutable spans skip the comparisons. Generated data accesses use the ordinary bus, with the current registers and PC visible to the device.

A failed speculative read limits what the cache can validate or compile. The interpreter handles the failure if guest execution reaches that address. When the cache has already read the opcode at the current PC and falls back, the interpreter can use that word directly.

Replacing the bus detaches the cache and rebinds effective addressing modes. Attach a cache configured for the replacement bus before translating again.

### Benchmarks

Run these commands from the repository root.

```sh
php -dzend.assertions=-1 -dopcache.enable_cli=0 test/bench_translation.php
php -dzend.assertions=-1 -dopcache.enable_cli=1 -dopcache.jit_buffer_size=32M -dopcache.jit=tracing test/bench_translation.php
```

For the baseline, copy the current `test/bench_translation.php` into the `test/` directory of a separate checkout of `124ef5a`. Run the same commands there. Use the same logical CPU for both versions.

Each workload executes 262,144 guest instructions. Per `DBF` iteration, the independent register loop performs three quick arithmetic operations on different registers. The dependent loop applies three operand sizes to the same register. The bus loop performs three read-modify-write operations on RAM through `PagedMap`. The first three workloads run from immutable ROM. The fourth repeats the bus loop with code in writable `BinaryRAM` and data on a separate page. The interpreter loop and word cache use the jump and immediate cache settings from `test/bench_rom.php`.

Both versions ran on PHP 8.5.13 on one logical CPU of a shared Intel Xeon W-11955M host. There were two pairs of fresh processes per OPcache setting, with the version order reversed in the second pair. Each process reported the median of nine timed runs after four warm-up runs. Compile times measure decoding and closure generation over 11 fresh translations per process. The table shows the midpoint of the two process medians. Interpreter and word-cache figures come from the current revision. Throughput is in millions of guest instructions per second.

| Workload | OPcache JIT | Interpreter loop | Word cache | `PH680P0` interpreter | Baseline guest JIT | Current guest JIT | Compile, baseline / current (µs) |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Independent registers | Off | 2.05 | 2.51 | 1.71 | 4.55 | 192.84 | 211.4 / 275.3 |
| Independent registers | Tracing | 3.04 | 3.39 | 2.64 | 6.91 | 343.60 | 312.3 / 305.5 |
| Dependent register | Off | 2.06 | 2.47 | 1.72 | 4.60 | 65.88 | 163.2 / 403.0 |
| Dependent register | Tracing | 3.00 | 3.35 | 2.67 | 7.12 | 75.56 | 284.1 / 728.1 |
| Bus | Off | 1.38 | 1.58 | 1.25 | 1.70 | 1.67 | 223.3 / 207.9 |
| Bus | Tracing | 2.45 | 2.65 | 2.18 | 2.40 | 2.39 | 276.3 / 134.2 |
| Bus with writable code | Off | 1.28 | 1.59 | 1.12 | 1.53 | 1.11 | 151.6 / 237.0 |
| Bus with writable code | Tracing | 2.32 | 2.65 | 2.06 | 2.11 | 1.75 | 122.1 / 128.9 |

Batching gives the register loops the largest gains. The ROM bus loop runs at about the same speed as the baseline guest JIT. With writable code, the validation reads bring throughput close to the interpreter with OPcache off and below it with tracing enabled.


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

## Device\PagedMap

_IBusAccessible_ implementation that manages a set of other _IBusAccessible_ instances that are placed at specific locations within a paged view of the address space to facilitate the wiring of virtual hardware.

- Page sizes are powers of two from 256 bytes to 1 MiB.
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
