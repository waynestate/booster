---
title: "Commands | Booster docs"
description: "Every Booster command and option, generated from the tool itself."
url: https://booster.apps.wayne.edu/docs/reference/commands.html
llms: https://booster.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# Commands [#](https://booster.apps.wayne.edu/docs/reference/commands.html#commands)

This page lists every command and option Booster takes; the table is generated from the tool by the docs build. With no flags, `detect`, `plan` and `run` start from what Booster finds in the app and climb to the newest PHP and Laravel the policy supports; see [What a run does by default](https://booster.apps.wayne.edu/docs/guides/quick-start.html#what-a-run-does-by-default).

| Command | What it does |
| --- | --- |
| `booster detect` | Say which of the five stack permutations an app is, and its PHP, Laravel and Vue versions. |
| `booster hops` | List every hop Booster knows. |
| `booster init` | Write the coding-tab playbooks (.agents/skills). With --check, fail when they are stale. |
| `booster plan` | Show the ordered hops from the app to a supported version. Changes nothing. |
| `booster replay` | The replay gate on its own: init drafts booster-replay.json, record saves how the app answers now, check fails when an answer changed. |
| `booster run` | Run the plan: Rector, composer.json edits and a test gate per hop. Edits the working copy only. |
| `booster scan` | Advisory scans: show what will break on a PHP version, and what PHPStan says there. Changes nothing. |

### `booster detect` [#](https://booster.apps.wayne.edu/docs/reference/commands.html#booster-detect)

Say which of the five stack permutations an app is, and its PHP, Laravel and Vue versions.

Usage: `booster detect [--path PATH] [--format FORMAT]`

| Option | Meaning | Default |
| --- | --- | --- |
| `--path=VALUE` | Path to the application. | `.` |
| `--format=VALUE` | Output format (text, json). | `text` |
| `--silent` | Do not output any message |  |

### `booster hops` [#](https://booster.apps.wayne.edu/docs/reference/commands.html#booster-hops)

List every hop Booster knows.

Usage: `booster hops [--format FORMAT]`

| Option | Meaning | Default |
| --- | --- | --- |
| `--format=VALUE` | Output format (text, json). | `text` |
| `--silent` | Do not output any message |  |

### `booster init` [#](https://booster.apps.wayne.edu/docs/reference/commands.html#booster-init)

Write the coding-tab playbooks (.agents/skills). With --check, fail when they are stale.

Usage: `booster init [--path PATH] [--dir DIR] [--check]`

| Option | Meaning | Default |
| --- | --- | --- |
| `--path=VALUE` | Path to the application. | `.` |
| `--dir=VALUE` | Skills directory (default: /.agents/skills). |  |
| `--check` | Change nothing; exit 1 when a playbook is missing or out of date. |  |
| `--silent` | Do not output any message |  |

### `booster plan` [#](https://booster.apps.wayne.edu/docs/reference/commands.html#booster-plan)

Show the ordered hops from the app to a supported version. Changes nothing.

Usage: `booster plan [--path PATH] [--format FORMAT] [--policy POLICY] [--today TODAY] [--goal GOAL] [--from-php FROM-PHP] [--to-php TO-PHP] [--from-laravel FROM-LARAVEL] [--to-laravel [TO-LARAVEL]] [--to-phpunit TO-PHPUNIT] [--to-cakephp TO-CAKEPHP] [--to-slim TO-SLIM] [--with-node] [--node NODE] [--sesame] [--wayneui] [--vendored] [--strict-session] [--skip SKIP] [--no-package-check] [--until UNTIL] [--only ONLY] [--no-scan]`

| Option | Meaning | Default |
| --- | --- | --- |
| `--path=VALUE` | Path to the application. | `.` |
| `--format=VALUE` | Output format (text, json). | `text` |
| `--policy=VALUE` | Path to CREED's policy.json (default: BOOSTER_POLICY, then the waynestate/creed package). |  |
| `--today=VALUE` | Override today's date (YYYY-MM-DD). |  |
| `--goal=VALUE` | Shorthand such as php-74-to-84: sets --from-php and --to-php. |  |
| `--from-php=VALUE` | The PHP version the app runs on (major.minor). |  |
| `--to-php=VALUE` | Target PHP version (default: the newest the policy supports). |  |
| `--from-laravel=VALUE` | The Laravel major the app runs on. |  |
| `--to-laravel=VALUE` | Target Laravel major (default: the newest the policy supports). Bare --to-laravel on a CakePHP or Slim app opts in to the move onto Laravel (cakephp-to-laravel, slim-to-laravel), planned last. |  |
| `--to-phpunit=VALUE` | Target PHPUnit major (default: the newest that runs on the target PHP). |  |
| `--to-cakephp=VALUE` | Target CakePHP line (default: the newest Booster supports, 5.4). |  |
| `--to-slim=VALUE` | Target Slim line (default: the newest Booster supports, 4.15). |  |
| `--with-node` | Include the Node front-end hops (Node pin, Mix to Vite, Vite major, Tailwind, TypeScript, Vue) even when you passed a target version |  |
| `--node=VALUE` | The Node major to pin (22, 24 or 26 today). Default: the Node the app's Citadel image ships, else the newest the policy supports. Implies --with-node |  |
| `--sesame` | Include the wayne-cas to SESAME swap. |  |
| `--wayneui` | Include the WayneUI 1.x to 2.x move. |  |
| `--vendored` | Include the move of hand-copied Doctrine 2, Smarty 3 and Slim 1 out of vendor/ and onto Composer. |  |
| `--strict-session` | Include the hop that turns on strict session IDs before each session_start() in a raw PHP app. |  |
| `--skip=VALUE` | Hop id to leave out (repeatable). |  |
| `--no-package-check` | Skip the Packagist checks: the plan's dependency check and a run's dependency raise (for offline use). |  |
| `--until=VALUE` | Cut the plan after this hop id: that step and everything before it stay. |  |
| `--only=VALUE` | Plan and run just this one hop id; the app must sit on the hop's starting versions. |  |
| `--no-scan` | Skip the advisory scans (PHPCompatibility and PHPStan). |  |
| `--silent` | Do not output any message |  |

### `booster replay` [#](https://booster.apps.wayne.edu/docs/reference/commands.html#booster-replay)

The replay gate on its own: init drafts booster-replay.json, record saves how the app answers now, check fails when an answer changed.

Usage: `booster replay [--path PATH] [--format FORMAT] [--file FILE] [--recording RECORDING] [--php PHP] [--image IMAGE] [--out OUT] [--no-install] [--allow-failing-baseline] [--serve-changed] [--force] [--] <action>`

| Argument | Required | Meaning |
| --- | --- | --- |
| `action` | yes | init, record or check. |

| Option | Meaning | Default |
| --- | --- | --- |
| `--path=VALUE` | Path to the application. | `.` |
| `--format=VALUE` | Output format (text, json). | `text` |
| `--file=VALUE` | The request file, relative to the app or absolute. | `booster-replay.json` |
| `--recording=VALUE` | Where record saves the answers and check reads them, relative to the app or absolute. | `booster-replay.recording.json` |
| `--php=VALUE` | The PHP version to serve the app on (default: the version the app declares). |  |
| `--image=VALUE` | Serve the app in this Docker or Podman image instead of booster-target, in the same three forms as run --image. |  |
| `--out=VALUE` | Folder for the transcripts (default: a new booster-replay-- folder in the system temp folder). |  |
| `--no-install` | Do not run composer install first; use the vendor/ the app already has. |  |
| `--allow-failing-baseline` | record only: keep a baseline whose every answer is an error (a PHP fatal, a 5xx, one error page for every path), with a warning; by default such a baseline is refused. |  |
| `--serve-changed` | check only: the hop changed how the app is served (docroot, front controller, setup); compare answers anyway, as long as the requests are the same. |  |
| `--force` | init only: overwrite an existing request file. |  |
| `--silent` | Do not output any message |  |

### `booster run` [#](https://booster.apps.wayne.edu/docs/reference/commands.html#booster-run)

Run the plan: Rector, composer.json edits and a test gate per hop. Edits the working copy only.

Usage: `booster run [--path PATH] [--format FORMAT] [--policy POLICY] [--today TODAY] [--goal GOAL] [--from-php FROM-PHP] [--to-php TO-PHP] [--from-laravel FROM-LARAVEL] [--to-laravel [TO-LARAVEL]] [--to-phpunit TO-PHPUNIT] [--to-cakephp TO-CAKEPHP] [--to-slim TO-SLIM] [--with-node] [--node NODE] [--sesame] [--wayneui] [--vendored] [--strict-session] [--skip SKIP] [--no-package-check] [--until UNTIL] [--only ONLY] [--dry-run] [--max-changes MAX-CHANGES] [--test-env TEST-ENV] [--memory-limit MEMORY-LIMIT] [--skip-gate] [--image IMAGE] [--allow-failing-baseline] [--allow-dirty] [--test-command TEST-COMMAND] [--proctor-command PROCTOR-COMMAND] [--proctor-advisory] [--replay [REPLAY]] [--replay-out REPLAY-OUT] [--moves MOVES] [--route ROUTE] [--hand] [--finish]`

| Option | Meaning | Default |
| --- | --- | --- |
| `--path=VALUE` | Path to the application. | `.` |
| `--format=VALUE` | Output format (text, json). | `text` |
| `--policy=VALUE` | Path to CREED's policy.json (default: BOOSTER_POLICY, then the waynestate/creed package). |  |
| `--today=VALUE` | Override today's date (YYYY-MM-DD). |  |
| `--goal=VALUE` | Shorthand such as php-74-to-84: sets --from-php and --to-php. |  |
| `--from-php=VALUE` | The PHP version the app runs on (major.minor). |  |
| `--to-php=VALUE` | Target PHP version (default: the newest the policy supports). |  |
| `--from-laravel=VALUE` | The Laravel major the app runs on. |  |
| `--to-laravel=VALUE` | Target Laravel major (default: the newest the policy supports). Bare --to-laravel on a CakePHP or Slim app opts in to the move onto Laravel (cakephp-to-laravel, slim-to-laravel), planned last. |  |
| `--to-phpunit=VALUE` | Target PHPUnit major (default: the newest that runs on the target PHP). |  |
| `--to-cakephp=VALUE` | Target CakePHP line (default: the newest Booster supports, 5.4). |  |
| `--to-slim=VALUE` | Target Slim line (default: the newest Booster supports, 4.15). |  |
| `--with-node` | Include the Node front-end hops (Node pin, Mix to Vite, Vite major, Tailwind, TypeScript, Vue) even when you passed a target version |  |
| `--node=VALUE` | The Node major to pin (22, 24 or 26 today). Default: the Node the app's Citadel image ships, else the newest the policy supports. Implies --with-node |  |
| `--sesame` | Include the wayne-cas to SESAME swap. |  |
| `--wayneui` | Include the WayneUI 1.x to 2.x move. |  |
| `--vendored` | Include the move of hand-copied Doctrine 2, Smarty 3 and Slim 1 out of vendor/ and onto Composer. |  |
| `--strict-session` | Include the hop that turns on strict session IDs before each session_start() in a raw PHP app. |  |
| `--skip=VALUE` | Hop id to leave out (repeatable). |  |
| `--no-package-check` | Skip the Packagist checks: the plan's dependency check and a run's dependency raise (for offline use). |  |
| `--until=VALUE` | Cut the plan after this hop id: that step and everything before it stay. |  |
| `--only=VALUE` | Plan and run just this one hop id; the app must sit on the hop's starting versions. |  |
| `--dry-run` | Show the diffs Rector would make and change nothing. |  |
| `--max-changes=VALUE` | Hard limit on files changed per hop, with no prompt (0 = no limit). Without it, a hop over 200 files asks first, or stops when not interactive. |  |
| `--test-env=VALUE` | Environment variable (KEY=VALUE) passed to the baseline and every gate container with -e; repeat it. Values never appear in the report. |  |
| `--memory-limit=VALUE` | Memory limit for the Rector process (for example 2G), or -1 for no limit. | `2G` |
| `--skip-gate` | Do not run the tests in the target image after each hop, or the PROCTOR check at the end. |  |
| `--image=VALUE` | Run the gate in this Docker or Podman image instead of building booster-target (it needs php and composer on PATH): one name for every PHP version, a {php} template such as registry/php-apache:{php}, or a map such as 8.0=foo:1,8.1=bar:2. |  |
| `--allow-failing-baseline` | Continue even when the baseline (the app's tests on its current PHP) fails; later gate failures are labeled as pre-existing. |  |
| `--allow-dirty` | Run even when the working copy has uncommitted changes. |  |
| `--test-command=VALUE` | Command that runs the app tests inside the image (default: composer test, else vendor/bin/phpunit). |  |
| `--proctor-command=VALUE` | Extra command run in the image after the tests, for example a PROCTOR check. |  |
| `--proctor-advisory` | Report the PROCTOR result but do not fail the run on it. |  |
| `--replay=VALUE` | Also gate on request replay: record how the app answers before the first hop, replay after each hop, fail on a changed answer. Takes the request file (default: booster-replay.json). |  |
| `--replay-out=VALUE` | Folder for the replay transcripts (default: a new booster-replay-- folder in the system temp folder). |  |
| `--moves=VALUE` | Strangler runs after the mount: move this many units onto Laravel this run, in move order (default 1). |  |
| `--route=VALUE` | Strangler runs after the mount: move just this unit (its id from booster-strangler.json, for example "GET /users/{id}"). |  |
| `--hand` | Strangler runs, with --route: a person ported this unit; check route:list, flip it in the route table and gate it. |  |
| `--finish` | Strangler runs, once no unit is left in legacy: delete legacy/, put back the stock front controller, move /login to Laravel. |  |
| `--silent` | Do not output any message |  |

### `booster scan` [#](https://booster.apps.wayne.edu/docs/reference/commands.html#booster-scan)

Advisory scans: show what will break on a PHP version, and what PHPStan says there. Changes nothing.

Usage: `booster scan [--path PATH] [--php PHP] [--removals] [--format FORMAT] [--phpstan]`

| Option | Meaning | Default |
| --- | --- | --- |
| `--path=VALUE` | Path to the application. | `.` |
| `--php=VALUE` | The PHP version to ask about (major.minor). |  |
| `--removals` | List uses of functions and constructs removed in PHP up to --php, instead of the PHPCompatibility scan. |  |
| `--format=VALUE` | Output format (text, json). | `text` |
| `--phpstan` | Also run the PHPStan scan (Pinstripe preset) at the same PHP version. |  |
| `--silent` | Do not output any message |  |

### Options every command accepts [#](https://booster.apps.wayne.edu/docs/reference/commands.html#options-every-command-accepts)

| Option | Meaning | Default |
| --- | --- | --- |
| `-h`, `--help` | Display help for the given command. When no command is given display help for the list command |  |
| `-q`, `--quiet` | Only errors are displayed. All other output is suppressed |  |
| \`-v | -vv | -vvv`, `--verbose\` |
| `-V`, `--version` | Display this application version |  |
| `--ansi` | Force (or disable --no-ansi) ANSI output |  |
| `--no-ansi` | Negate the "--ansi" option |  |
| `-n`, `--no-interaction` | Do not ask any interactive question |  |

A real `booster run` (not `--dry-run`) also writes a slim machine-readable hop record, `booster-hop.json`, at the app root, overwriting any earlier one; dry runs write nothing, and neither does a run refused before its first hop (a red baseline or replay baseline), so the record of a stopped hop survives for the next run's re-gate. Its keys, in order:

- `tool`: always `booster`.
- `version`: the Booster version that ran.
- `dry_run`: false, since only real runs write the file.
- `result`: `pass` or `fail`, the run report's own result.
- `started_at` and `finished_at`: UTC wall clock around the run.
- `php_from`, `php_to`, `laravel_from`, `laravel_to`: the plan's starting and target versions, null when unknown.
- `rule_packages`: the installed versions of `rector/rector` and `driftingly/rector-laravel`.
- `hops`: one entry per step, each with `step`, `hop`, `status` and `rules` (rule name to changed-file count, `{}` when none).
- `regate`: only on a rerun after a hop stopped at its gate and then left the plan: `hop` and `status` (`passed` or `gate-failed`). The next run reads it, and a `gate-failed` hop in `hops`, to know which hop to re-gate ("After a stop" in the recipes).

Booster never commits `booster-hop.json`; the developer commits it with the hop. ROLLCALL reads it from the app repo.

Example: an app moving from Laravel 8 to 13 takes the climb in parts. `booster plan --path=../my-app --until=laravel-8-to-9` keeps every hop up to and including the move to Laravel 9, and `booster run` with the same flag applies exactly those hops.

## Exit codes [#](https://booster.apps.wayne.edu/docs/reference/commands.html#exit-codes)

Exit codes: `0` pass, `1` the baseline failed, a hop was capped, errored or failed its gate, or the PROCTOR check found new findings, `2` bad usage (bad option, unreadable policy, broken `composer.json`, a target the policy does not know).
