# Running Application Tests

This guide explains how to install and run the OSPOS test suite.
See the linked documentation for more detail about CodeIgniter and PHPUnit.

## Resources

- [CodeIgniter 4 User Guide on Testing](https://codeigniter.com/user_guide/testing/index.html)
- [PHPUnit documentation](https://phpunit.de/documentation.html)
- [CodeIgniter 4 testing discussion](https://forum.codeigniter.com/showthread.php?tid=81830)

## Requirements

Install the PHP dependencies with `composer install`.
Install XDebug only if you need code coverage.
Enable `xdebug.mode=coverage` in `php.ini` to collect coverage.

On macOS or Linux, you can make a short link to PHPUnit.

```console
ln -s ./vendor/bin/phpunit ./phpunit
```

## Setting up

Some tests need a running database.
Set the `tests` database group in `app/Config/Database.php` or `.env` to a test database.
See the [CodeIgniter database testing guide](https://codeigniter.com/user_guide/testing/database.html) for details.

## Running the tests

Run the full test suite from the project root.

```console
./vendor/bin/phpunit --no-coverage --colors=never
```

On Windows, run `vendor\bin\phpunit` from the project root.
You can pass a test directory to run only the tests in that directory.

```console
./vendor/bin/phpunit app/Models
```

## Shared test script

Run `bash tools/ospos-test.sh <issue> test` for the full suite in no database, clean database, and seeded database modes.
Run `bash tools/ospos-test.sh <issue> test --mode none`, `--mode clean`, or `--mode seeded` to choose one mode.
Run `bash tools/ospos-test.sh <issue> test --filter <text>` or add test file paths to run a focused test set in clean mode.
Run `bash tools/ospos-test.sh <issue> style [--base <ref>]` for the PHP syntax and coding standards gate.
Run `bash tools/ospos-test.sh <issue> up [--restaurant] [--empty]` to start a local shop and `bash tools/ospos-test.sh <issue> down` to remove only that project's stack and code copies.
The issue can include a lowercase suffix, such as `495-base`, to keep separate stacks for the same issue.
The script snapshots the worktree before each run, so PHPUnit cannot write into the worktree and edits during a run do not change its copy.
Each result line is `PASS`, `FAIL`, or `INCOMPLETE` with test, skip, known failure, new failure, and time counts.
Exit codes are 0 for pass, 1 for new failures, 2 for incomplete runs, 3 for setup failures, 64 for invalid use, and 130 for a stopped run.
The script checks `tests/known-failures.tsv` against the exact mode, kind, full test id and message, so another failure of the same test is still new.
Add an entry only after proving the same failure occurs on an unchanged base worktree, and include the reason and issue number.
The seeded database comes from `tests/_support/used-shop.sql` and includes the `admin`, `manager1`, `cashier1`, `cashier2`, and `stock1` accounts with password `pointofsale`.
The built image packages, Node packages and assets are shared by all worktrees in `ospos-test-cache` inside the common Git folder, and are built again when their lock or source files change.
A project name belongs to one worktree until `down` is run for it.
`down` also works during a run of the same project: that run then ends as `INCOMPLETE`.
Run `up` again to copy the current code into the running shop: it keeps the database and the port, and it always sets the till layout (shop, or restaurant with `--restaurant`).
`up --empty` makes a shop with only the `admin` account, as `tests/qa-e2e/cashier-day` needs.
Each account can be signed in from one browser only, so use a different account for each browser.
At most three PHPUnit runs work at the same time on the laptop, over all projects; others wait.
Run `bash tests/ospos-test-script-test.sh` after changing the script.
A full run without a database must use an address that refuses at once: with a host name that does not exist, each of about 600 tests waited for the name lookup and the run took 29 minutes instead of 4 seconds.

Run the shop-command tests from the project root with `bash tests/shop-command-test.sh`.
They use a throwaway local Git origin and stub Docker, curl, backup, and restore commands; they do not use a real shop or Docker stack.

Run the pure-Bash retention checks with `bash tests/backup-retention-test.sh`. They use fixed UTC times and made-up archives to check retention rules, month and week boundaries, Beirut daylight-saving transitions, marker kinds, rollback protection, and the legacy keep-all setting.

Run `bash tests/backup-container-test.sh` to exercise the real container backup script with a stub `mysqldump` and verify that a missing USB copy leaves old main-folder archives untouched.

`OSPOS_BACKUP_NOW_EPOCH` is a test-only override used by the retention and scheduled-launcher tests to set the current UTC time. `OSPOS_BACKUP_HOURLY_TASK_NAME` and `OSPOS_BACKUP_DAILY_TASK_NAME` give the Windows test throwaway task names. Do not set these overrides in a shop installation.

The shop-command cases cover update ordering, backup kinds and retention reasons, hourly status and scheduling, scheduled skips before Docker, missing pinned-image guidance, advice across marker and lock combinations, rollback-active and update-pending states, typed lock clearing, archive validation, restore exit phases, concurrent installs, partial-database backup refusals, and the handover reset (typed confirmation, refusals, order of steps, failure marker, and the Windows folder).

On Windows PowerShell 5.1, `tests/windows-backup-schedule-test.ps1` checks Task Scheduler registration and removal, old daily-task removal, and scheduled backup skips without Docker. The workflow runs it in the `windows-certificate` job.

The test runner creates its temporary files under `$TMPDIR`, with the current directory as a fallback.

## Generating code coverage

Run PHPUnit with coverage options to create text and HTML reports.

```console
./vendor/bin/phpunit --colors --coverage-text=tests/coverage.txt --coverage-html=tests/coverage/ -d memory_limit=1024m
```

The text report is saved to `tests/coverage.txt`.
The HTML report is saved to `tests/coverage/index.html`.

## PHPUnit configuration

The root `phpunit.xml.dist` file supplies the default PHPUnit settings.
Copy it to the ignored `phpunit.xml` file if you need local settings.
You can use the local file to select tests or change report options.

## Test cases

`AssetIntegrityTest` reads all four asset blocks from the generated `header_assets.php` partial.
It fails with a build command when that generated partial is missing.
It checks that every stylesheet and script named by the partial, the default theme stylesheet, and the favicon exists under `public/`.
It checks that the production bundle keeps the right-to-left and print stylesheets.
It checks that every icon produced by the `copy-menubar` task exists.
It checks that `header.php` has no inject markers or content-hashed asset names.
Run `npm run build` from the project root before running this test.

`AssetCacheControlTest` checks the year-long cache rule against sample names and against every built file under `public/resources/`, and that the copied theme folders are left out.

Every test needs a test case class.
CodeIgniter provides the `CodeIgniter\Test\CIUnitTestCase` class for this purpose.
Create shared test setup in a custom class when several tests need the same helpers.

## Creating tests

Put all tests in the `tests/` directory.
Use test method names that start with `test` and describe the behavior being checked.
Review the linked guides and check that each test covers a clear case.

## Database tests

Database tests can use migrations, seed data, or a mock database.
Point each test case to the right seed data and migrations.
Add any setup steps to the `setUp()` method.
See the [CodeIgniter database testing guide](https://codeigniter.com/user_guide/testing/database.html) for details.

## Shop test run

[`tests/qa-shop`](qa-shop/README.md) tests a published shop image through the browser with the shop's settings, a checklist and screenshots.

## Audit of a whole month

[`audit-shop/`](audit-shop/README.md) runs a simulated month through a published image and compares every report with separate books.
