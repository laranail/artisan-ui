# Changelog

All notable changes to `laranail/artisan-ui` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.0] - 2026-12-15

### Changed -- `laravel/framework` floor raised to 13.46

- `laravel/framework` now requires `^13.46`. Releases from 13.0.0 to 13.45.x are named by security
  advisories published on 2026-11-17, 2026-11-24, 2026-12-02 and 2026-12-09, and Composer's security
  blocking refuses them, so no installation could resolve to them anyway; the constraint now says so.

### Fixed

- A run whose flags change its risk now locks and records by that risk, not by the command's name:
  `cache:clear --locks` waits for the shared destructive lock instead of flushing it under a running
  `migrate:fresh`, and is recorded as destructive; a `tidy --dry-run` preview no longer takes the
  destructive lock or waits on one. The confirmation already followed the run; the executor did not.
- **Behaviour change:** `tidy` reports a failed cache flush as a failed run (exit `1`) instead of
  printing "Cache tidied." `all` still sweeps its file roots first.
- `tidy logs` and `all` keep the file access denials are written to when `log_channel` is set, as
  they already kept the audit trail's.
- **Behaviour change:** `schema:dump`, `*:install` and `*.install` run only in
  `risk.writes_files_environments`, as writes-files commands do. Classifying them destructive had
  dropped them out of that rule, so they ran in production with a password.
- Output is scrubbed of the values typed into this run's secret-named fields, of secret-labelled
  `Label ..... value` lines, and of a `base64:` application key printed on its own, so
  `env:encrypt --key=...` and `key:generate --show` no longer store the key in History.
- **Behaviour change:** `inertia:start-ssr`, `horizon:work` and `horizon:supervisor` are forbidden:
  each runs until stopped and held a PHP worker. `dusk` and `dusk:fails` are destructive, as `test` is.
- History says it is unavailable, instead of failing, when the runs table is missing (after a
  `migrate:fresh` or `db:wipe` on the audit connection). `illuminate/pagination` is now
  declared, which `illuminate/database` already required.
- The doctor's "Run locks" check warns on the `array` and `null` stores, whose locks and rate limits
  hold only inside one PHP process.

### Deprecated

- `OptionDefinition::parameterKey()`, `FilePathGuard::assertSafePath()` and `CommandRegistry::flush()`:
  nothing in the package calls them. Each still works; the earliest removal is 0.2.0.

### Added

- History has an **Only my runs** filter (`?mine=1`), and names each run's user by type as well as
  id, since an id alone is ambiguous across user models. The default is still every run.

- `laranail::artisan-ui.tidy`, moved from `laranail/toolkit` (`laranail::toolkit.tidy`, removed
  there in laranail/toolkit#43, which its current `v0.1.0` includes). Path-confined maintenance: `cache`, `logs`, `temp`, `storage`, `db` and `all`,
  with `--days`, `--size`, `--seed`, `--optimize`, `--dry-run`, `--unfiltered` and `--force`.
  Behaviour is unchanged: every deletion stays inside `storage_path()`, an unscoped sweep of user
  uploads is refused (outright in production), and `db` runs `migrate:fresh` only with `--force`
  and never as part of `all`. Its collaborators are now the framework's cache `Repository` and the
  PSR-3 logger. It is classified destructive in the panel. Its tests, including the user-file
  guard regression, moved with it. See `docs/tools/tidy.md`.

### Changed

- **Behaviour change:** `cache:clear --locks` is classified destructive for that run, so the panel asks
  for the typed name and a password: it flushes the lock store itself, which let a Safe user drop a
  running destructive command's lock. `cache:clear` without it stays safe.

- Package classes take the framework's contracts instead of `config()` and the `Date` facade
  (`SecurityHeaders`, `CsrfTokenController`, `DestructiveConfirmation`), and
  `tests/Arch/NoFacadeCallsTest.php` keeps it that way with package-tools' `assertNoFacadeCallsIn()`
  and a floor of 75 files. The run model's two `app()` calls are marked exempt: Eloquent builds
  models without the container. No behaviour changes.

- **Behaviour change:** a `tidy` run with `--dry-run` no longer asks for the typed name and a password,
  because it deletes nothing; tidy's Preview quick actions now run in one click. Every other tidy run
  still confirms, and no other command's `--dry-run` is trusted. `RiskClassifier::classifyRun()` is the
  new per-run classification; `classify()` is unchanged.

- History shows a failed run's exception message only to holders of `view-environment`, the ability
  that already guards server details; other `view-history` holders see the run id, as the live run
  response does.

- History's **Rerun** link carries the run id (`?rerun=<id>`) instead of the recorded input, which
  reached access logs and browser history in the query string. The form is filled on the server, for
  those with `view-history`, from the recorded (already redacted) input. Query-string prefill links
  still work.

- Quick-action group labels, descriptions and action labels, and the environment panel's row labels,
  render through `__()` keyed by their English text, so an application can translate them in its own
  `lang/<locale>.json`. Untranslated, they render as before.

- **Behaviour change:** more commands are classified destructive, so the panel now asks for the
  typed name and a password before running them: `schema:dump` (whose `--prune` deletes every
  migration file), installers (`*:install`, `*.install`, this package's own included),
  `telescope:clear`/`prune`, `pulse:clear`/`purge`, `scout:flush`/`delete-index`/`delete-all-indexes`,
  `passport:keys` and `test`. Until now they fell through to the Safe default. An application that
  wants one back as safe lists it under `risk.safe`.

- `LICENSE` is the plain MIT text with every copyright line, so GitHub and Packagist detect it as MIT; the attribution prose moved to `attribution.md`.
- Test credentials are generated at run time with `TestCredentials` instead of being written into
  the tests, and `tests/Arch/NoLiteralCredentialsTest.php` fails the suite on any literal
  credential left behind, so secret scanning has nothing to report. A second test there keeps
  every generated credential's purpose a single plain word, because secret scanning reads a
  compound purpose as the password itself. The `laranail/package-tools` floor is now `^0.1.10`,
  the first release shipping that check. It is now `^0.1.13`, the first release shipping `AssertsNoFacadeCalls`, which `tests/Arch/NoFacadeCallsTest.php` uses.

- The Caches quick-action group gains `clear-compiled`, and a new Tidy group pre-fills tidy's
  regenerable actions (`cache`, `logs --days=7`, `temp`), each with a dry-run twin and none for
  `storage` or `db`. Together they replace toolkit's unauthenticated `GET` maintenance routes,
  which were not ported.

- `require` declares what `src/` uses directly: `illuminate/config`, `illuminate/container` and
  `illuminate/translation` (reached through `config()`, `app()` and `__()`), and `laravel/framework`,
  because those helpers and `report()`/`now()` are defined only in `Illuminate/Foundation/helpers.php`,
  which no split package ships. `laravel/framework` replaces every `illuminate/*` split, so an application installs nothing
  new. `tests/Unit/DeclaredRequirementsTest.php` now fails when `src/` uses an Illuminate component,
  facade or global helper that `require` does not name.

### Fixed

- Command links show a visible focus ring (the old near-white background on white was about 1.04:1),
  risk badges carry their help as screen-reader text as well as a tooltip, and the greyed-out quick
  action and the error-page status code meet contrast. The header shows the environment name only to
  those with the `view-environment` ability, as the environment panel does. The environment panel no
  longer opens a database connection to read the server version; it names the driver, and the
  version only when the connection is already open.

- A `beforeRun` hook that throws now shows "Something went wrong" and reaches the notifier, instead
  of silently doing nothing; a hook returning `false` is still a quiet veto. A `422` error with no
  field to sit beside (an `arguments` or `options` error) is shown in the status line rather than
  dropped.

- With the `database` audit driver and no run table, a run's start is logged once, not twice: the
  finish used to log the start again although it had already fallen back to the log.
- `docs/tools/execution.md` no longer says the previous time limit is "restored": PHP restarts the
  timer, so the rest of the request gets the previous limit afresh.

- A wrong password before a destructive command is now logged and dispatches `AccessDenied` with the
  reason `password`, like every other denial; it was throttled but left no trace. A guard with no user
  provider gets a clear refusal instead of a fatal 500, and doctor's "Auth guard" check warns about it.
- The asset route answers a bare `404` outside `environments` and `allowed_ips`, as the panel's other
  routes give nothing away there; it used to serve the bundle to anyone, which confirmed the panel existed.
- Doctor gains a "CSRF protection" check that fails when `laranail.artisan-ui.middleware` (or the
  groups it names) has no CSRF middleware. The config comment no longer implies the package adds it.

- The run form names what happened on a `502`, `503` or `504` (the proxy stopped waiting; the
  command may still be running, so check History before running it again), a lost connection, a
  `429` and a `401`, where it used to say "Something went wrong. Try again.", which invited a second
  run of a command still in progress. `docs/tools/execution.md` explains matching the proxy's read
  timeout to `limits.time_limit`.

- `tidy logs` and `tidy all` no longer delete the file the panel's audit trail is written to (the
  `log` driver's channel, which the `database` driver also falls back to), so a panel user can no
  longer erase the record of who ran what with one click. The summary says how many files it kept.
- Doctor's "Run locks" check now warns when the cache store keeps its locks in the data that
  `cache:clear`, `optimize:clear` and tidy flush, which let a Safe command drop a running
  destructive command's lock. The fix is the store's own `lock_connection`, `lock_table` or
  `lock_path`; see `docs/tools/execution.md`.

- A finished run no longer stays in memory for the life of a long-lived worker. Its shutdown guard
  kept its callback, and with it the executor, the run's unredacted input and its lock, because PHP
  holds every registered shutdown function until the process exits. The guard now drops the
  callback once it is disarmed or has run.
- A run whose lock cannot be released (`db:wipe` or `migrate:fresh` on the database cache store
  drops `cache_locks`) is no longer answered with a 500 after it succeeded and was recorded. The
  failure is logged at warning and the lock left to expire.
- `tidy` now fails, with exit code 1 and the nested command named, when a command it runs fails:
  `migrate:fresh`, `db:seed`, `cache:clear` or `optimize:clear`. Their exit codes were ignored, so a
  failed `migrate:fresh` printed "Database refreshed." and the panel recorded the run as succeeded.
- A command that has already run in a long-lived worker no longer lists the application's own
  `command` argument. Discovery reads each command's native definition, not the one Symfony merges
  the application definition into after a run.

- `tidy storage --days=0 --force` (or `--size=0`, or a non-numeric `--days`) no longer deletes
  every upload. A zero filter counted as a scope, which got it past both the user-file gate and the
  production refusal. A zero is now no filter, so the gate refuses the sweep, and a value that is not
  a whole number is rejected with exit code 1 before anything runs.

- **Windows CI installs the current PHP patch.** setup-php reused the PHP the Windows image
  ships (8.5.11) after 8.5.12 fixed a security issue, so `roave/security-advisories` refused
  to install and the Windows leg failed on every pull request. The cross-platform job now
  sets setup-php's `update` (an environment variable) off Linux, so it upgrades to the latest patch.

## [0.1.0] - 2026-09-26

First release. It adopts [`lorisleiva/artisan-ui`](https://github.com/lorisleiva/artisan-ui) (last commit 2021-06, Laravel 8 only) into the laranail family on Laravel 13 and PHP 8.4/8.5. It folds in every upstream issue and pull request, and the features of [`pabloleone/artisan-ui`](https://github.com/pabloleone/artisan-ui) and [`dev-arindam-roy/artisan-ui`](https://github.com/dev-arindam-roy/artisan-ui), on an authorization model none of the three had.

### Upstream issues and pull requests

- lorisleiva #2: the arguments panel still opens when a command has required arguments, and no longer renders invalid JavaScript (`{ open:  }`) when it does not.
- lorisleiva #3: the open command group is kept in the URL hash.
- lorisleiva #6, #7, #10: superseded by the Laravel 13 upgrade. The output panel scrolls horizontally (#7), and every run is non-interactive (#10), so a prompting command answers its default instead of hanging a worker.
- lorisleiva #9: allow and deny lists, with the matching fixed so `migrate:*` also covers `migrate`.
- pabloleone `pabloleone-patch-1`: the unmerged before/after events, as `CommandExecuting`, `CommandExecuted` and `CommandFailed`.
- pabloleone #2: rerunning a command with the same input is covered by a regression test.

### Access

- The panel is off by default, allowed only in `local`, and every Gate ability denies until the application defines it. An application definition always wins over the package default.
- Access is decided for the signed-in user of a configurable guard, through four abilities: `laranail-artisan-ui.access`, `.run` (given the command and its input), `.view-history` and `.view-environment`. There is no package login and no stored credential.
- Optional IP/CIDR allowlist; every malformed entry fails closed.
- Denials are logged, dispatched as `AccessDenied`, and never explain themselves to the requester. Browsers get the panel's own denial page, which stays within the CSP; JSON clients get the bare status.

### Running commands

- Discovery of every Laravel command, grouped by namespace, with search. Hidden and console-level commands are left out.
- Risk classes decide what a run takes: safe; writes files (only in configured environments); destructive (the command name typed back and a fresh password confirmation); forbidden (never listed or runnable: long-running processes, interactive shells, and `config:show`).
- One POST endpoint runs everything: CSRF, a per-user rate limit, validation against the command's own definition (global options such as `--env` refused), per-command locks, bounded input and output.
- Output keeps its ANSI colour as text segments, rendered with `textContent`; secrets are redacted before anything is shown or recorded.
- Quick actions (caches, storage, database, framework tables with a duplicate-migration guard, generators, maintenance) pre-fill a form and never run on their own.
- Output decorators per command pattern, from configuration or `ArtisanUI::decorate()`.
- An environment panel, gated by its own ability.

### Audit

- Every run is recorded when it starts and when it ends: to a log channel by default, or to `laranail_artisan_ui_runs` with the database driver, which adds a filterable History screen and rerun.
- The run table is pruned daily on the scheduler after `audit.retention_days`, while `audit.schedule_prune` is on (the default).
- If the table disappears mid-run (`migrate:fresh`), the record falls back to the log and the audit store is reported as degraded.

### Hardening from review

- Text a command prints with `echo` or `print` is captured into the run output, and so capped, redacted and audited, instead of leaking into the HTTP response.
- Redaction:
  - runs in linear time (it was quadratic on long runs of blank lines);
  - also scrubs secrets that exist only in configuration, as under `config:cache`;
  - masks the head of a secret cut in half at the output cap.
- Risk classes:
  - `invoke-serialized-closure` and `schedule:finish` are forbidden even when hidden commands are listed;
  - `schedule:test`, `queue:retry`, `queue:retry-batch` and `env:encrypt` are destructive.
- The exception reported for a failed run carries a redacted copy of its cause chain (class, location and scrubbed trace kept), so a DSN in a driver's message never reaches logs or monitoring.
- A run killed by the time limit or a fatal error is recorded as errored and its lock released, from a shutdown handler; lock lifetimes are clamped to the time limit plus a minute.
- A guest from a disallowed environment or address gets a 403, not a login redirect that reveals the panel.
- The client:
  - sends one run however fast Run or the password dialog is submitted;
  - never leaves "Running..." behind;
  - falls back when `<dialog>.showModal()` is missing;
  - supports value-optional options ("send without a value") and negatable flags (`--no-name`).
- Accessibility:
  - errors inside collapsed sections are revealed;
  - every list row is labelled;
  - removing a row keeps focus;
  - the Rerun link is no longer nested in a disclosure button;
  - dark-mode muted text meets WCAG AA contrast.
- Dark mode follows the system preference in CSS, so pages never flash light and the script-free denial page is dark too.
- Echo capture keeps its order relative to console output and honours `ob_clean()`. A command that removes the capture buffer gets a note and a logged warning.
- Config-seeded redaction is restricted to credential keys, so stock config such as the `_cache` store key and facade aliases no longer masks ordinary output.
- Lock lifetimes are never capped below what the operator configured; a run whose listener throws is closed out at once rather than at worker exit; the shutdown guard releases its state.
- Cancelling the password dialog while the check is pending cancels the run.
- A disabled panel answers the framework's bare 404.
- History rerun restores negated flags and valueless options.
- Every user-facing string, validator messages included, is in the translation file. A test fails on any key the code asks for that the file lacks.

### Found by the first CI run

- An exception from a `run:before` listener or a hook no longer leaves an unhandled promise rejection: the client reports it as a failed run and tells the notifier. Every test had passed locally; the exit code had been hidden by piping `npm test` through `grep`.
- CodeQL is skipped while the repository is private, since code scanning there needs GitHub Advanced Security; it runs once the repository is public.
- The README carries the Tests and Static analysis badges, now that both run.

### Failure handling

- A command that throws is recorded as errored and reported to the exception handler with its cause preserved; the browser gets a run id, in every environment.
- A failing output decorator withholds the output instead of showing it undecorated.
- Tolerated anomalies (truncated output, a cache store that cannot lock, an audit fallback) are logged at warning level.

### Tooling

- `laranail::artisan-ui.install`, `laranail::artisan-ui.doctor` (also part of `laranail::package-tools.doctor`) and `laranail::artisan-ui.policy`. The doctor probes the cache store, since an unreachable one fails every run in the rate limiter before the panel is consulted.
- CI runs the suite on Linux (PHP 8.4/8.5, lowest and stable dependencies) and Windows on every pull request, and on macOS weekly.
- Vulnerabilities are reported through GitHub private vulnerability reporting, with `security@simtabi.com` as the fallback.
- A workbench application (`composer serve`) with an admin and a non-admin user, for trying the panel end to end.
- `ArtisanUI::fake()` for applications' own tests.
- A framework-free ES module client with a composition root, cancelable `laranail-artisan-ui:*` events and hooks, and a strict CSP. The client (9 KB) and the compiled Tailwind stylesheet (31 KB) are committed and served from a content-hashed route; upstream shipped an unpurged 4 MB stylesheet and loaded Alpine and axios from a CDN without version pins.

[Unreleased]: https://github.com/laranail/artisan-ui/compare/v0.2.0...HEAD
[0.2.0]: https://github.com/laranail/artisan-ui/compare/v0.1.0...v0.2.0
