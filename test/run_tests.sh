#!/bin/sh

set -e

php -dzend.assertions=1 test_memory.php
php -dzend.assertions=1 test_regs.php
php -dzend.assertions=1 test_eamodes.php
php -dzend.assertions=1 test_op_direct.php
php -dzend.assertions=1 test_scc.php
php -dzend.assertions=1 test_translation.php
