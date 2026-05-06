---
description: Run the test suite inside the running container
allowed-tools: Bash(docker compose exec app php tests/test.php)
---

Run the tests and capture the output:

!`docker compose exec app php tests/test.php`

Report the result back to the user (pass/fail counts and any `[FAIL]` lines).

If anything failed:
- Read the failing test in `tests/test.php` and the code paths it exercises.
- Propose the smallest fix that would make it pass — describe the change in plain English first, with file paths and the specific edit.
- Ask the user to confirm before editing any code. Do not modify files until they say "go".
