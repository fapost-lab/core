#!/usr/bin/env bash
# Reads changed file paths on stdin and prints the PHPUnit test files to run for them, one per line:
# a changed test itself, and every test named after a changed class (Foo.php -> FooTest.php).
#
# tests/Architecture is left out: those are PHPStan rule classes, not test cases, and PHPUnit aborts on them.

set -euo pipefail

while IFS= read -r file; do
  case "$file" in
    tests/Architecture/*) ;;
    tests/*Test.php)
      if [ -f "$file" ]; then echo "$file"; fi ;;
    *.php)
      find tests -name "$(basename "$file" .php)Test.php" -not -path 'tests/Architecture/*' ;;
  esac
done | sort -u
