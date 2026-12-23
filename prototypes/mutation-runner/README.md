# Independent mutation runner experiment

A deliberately fixture-specific proof of concept comparing an independent PHPUnit
mutation runner with the Infection adapter prototype. It only targets the `+` in
`Calculator::addOne()` and changes it to `-`; it is not a mutation testing library.
It uses the same fixture and instrumentation as `../infection-adapter`.

```sh
composer install
composer --working-dir=../infection-adapter install
php compare.php
```

Infection requires PCOV or Xdebug. `compare.php` runs one baseline and one mutant
process for the independent runner and runs Infection with the Plus mutator. It
checks the actual PHPUnit assertion and Infection's JSON report. The second case
has outer middleware replace the final processed stream with original source:

```text
composed AST: independent=KILLED (exit 0), Infection=KILLED (exit 0)
replaced final stream: independent=INVALID (exit 2), Infection=ESCAPED (exit 0)
```

The independent process registers a fixture-specific mutation in the shared AST
at the end of the transformer phase. An outer middleware reparses the final
stream and checks that the exact fixture expression is `-`, then records a
receipt for the parent. The parent runs baseline and mutant separately, requires
a passing baseline and a receipt, and distinguishes a specific test assertion
failure from errors. It returns 0 for a valid killed/survived result and 2 for an
invalid run. No Infection runtime code is used by this runner.

The two approaches mutate at different stages: Infection mutates source before
the fixture's AST instrumentation, while the independent experiment mutates the
shared AST afterwards. Equivalent results here do not establish general semantic
parity. The outer observer works for this controlled fixture and cannot observe a
middleware registered further outside it; it is not a runner-level final hook.
The receipt proves only the checked syntax at stream handoff, not execution of
the expression. This prototype has no general AST location mapping, coverage
selection, process orchestration beyond serial baseline/mutant, reliable timeout
classification, support for reset/attach after verification, or OPcache handling.
Do not use its results as production mutation scores.
