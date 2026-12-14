---
title: "Proof | Booster docs"
description: "Proof runs against real Wayne State applications are on the private site proof.apps.wayne.edu/booster behind a Wayne State employee sign-in; the Real output page is public."
url: https://booster.apps.wayne.edu/docs/reference/proof.html
llms: https://booster.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# Proof [#](https://booster.apps.wayne.edu/docs/reference/proof.html#proof)

This page says how Booster is proven: what `composer ci` checks, where the proof against real Wayne State applications lives, and how the Real output page is refreshed.

## Last run [#](https://booster.apps.wayne.edu/docs/reference/proof.html#last-run)

| Check | Command | Result |
| --- | --- | --- |
| Manifest | `composer validate --strict` | run `composer ci` to refresh |
| Tests | `phpunit` | run `composer ci` to refresh |
| Style | `pint --test` | run `composer ci` to refresh |
| Static analysis | `phpstan analyse --memory-limit=1G` | run `composer ci` to refresh |
| Audit | `composer audit` | run `composer ci` to refresh |
| Hop data freshness | `php bin/refresh-hop-data.php --check` | run `composer ci` to refresh |
| Agent-ready files | `php bin/agent-ready.php --check` | run `composer ci` to refresh |
| Real output page | `php bin/build-proof.php --check` | run `composer ci` to refresh |
| Docs site | `php bin/docs-site.php --check` | run `composer ci` to refresh |

That is every step of `composer ci` in [composer.json](https://github.com/waynestate/booster/blob/main/composer.json), in order. The table carries no date, commit or count, because none of them is measured here: run `composer ci` to refresh it. Nothing needs PHP on the host; the [Checks](https://booster.apps.wayne.edu/docs/checks.html) page has the Docker command.

## What ran [#](https://booster.apps.wayne.edu/docs/reference/proof.html#what-ran)

`composer ci` runs the nine steps in the table above, in that order, in one container. A run passes when every step exits 0.

1. Manifest: `composer validate --strict`
2. Tests: `phpunit`
3. Style: `pint --test`
4. Static analysis: `phpstan analyse --memory-limit=1G`
5. Audit: `composer audit`
6. Hop data freshness: `php bin/refresh-hop-data.php --check`
7. Agent-ready files: `php bin/agent-ready.php --check`
8. Real output page: `php bin/build-proof.php --check`
9. Docs site: `php bin/docs-site.php --check`

## Results [#](https://booster.apps.wayne.edu/docs/reference/proof.html#results)

Without a fresh run, the repository itself shows two things. The Real output page is captured from the real tool on each example app, and the captures are committed under `site/proof-data/` as `*.plan.txt` and `*.run.txt` for the six example apps: `laravel-blade`, `laravel-blade-vue`, `laravel-inertia-vue`, `laravel-wayne-cas`, `raw-php` and `vue-spa`. The two written-up runs against real Wayne State applications are already described below in [Proof against real Wayne State applications](https://booster.apps.wayne.edu/docs/reference/proof.html#proof-against-real-wayne-state-applications). This page carries no date, commit or count, because none of them is measured here; the Last run table says the same.

## The Real output page [#](https://booster.apps.wayne.edu/docs/reference/proof.html#the-real-output-page)

The [Real output page](https://booster.apps.wayne.edu/proof.html) is public. It shows `booster plan` and `booster run --dry-run` on each example app, captured from the real tool. To refresh it:

```sh
composer proof:capture
composer proof
```

`composer proof:capture` re-runs Booster on every example app and re-captures `site/proof-data/`; it needs Docker. `composer proof` rebuilds `site/proof.html` from the capture. `composer ci` runs `php bin/build-proof.php --check` and fails on a stale page or a version mismatch with `site/proof-data/meta.json`.

## Proof against real Wayne State applications [#](https://booster.apps.wayne.edu/docs/reference/proof.html#proof-against-real-wayne-state-applications)

Proof runs against real Wayne State applications are on a private site, [proof.apps.wayne.edu/booster](https://proof.apps.wayne.edu/booster/), behind a Wayne State employee sign-in. Two written-up runs stand behind the hops:

- The first full run with the gate on took a Laravel 12 app from PHP 8.2 to 8.4 in two hops, each gated by the app's 197-test suite; it is written up in [research/booster-e2e-gate.md](https://github.com/waynestate/booster/blob/main/research/booster-e2e-gate.md).
- The front-end hops (`vite-major`, `tailwind-3-to-4`, `typescript-major`, `inertia-2-to-3`) were proven on 2026-11-06 on a Laravel 12 app generated from the public Laravel Vue starter kit, with every gate on: the first pass found four bugs, each fixed with a test, and the upgraded app then built, passed its tests on PHP 8.5 and registered a user in a browser. The private proof site has the hop-by-hop table.

## Accessibility and secret scanning [#](https://booster.apps.wayne.edu/docs/reference/proof.html#accessibility-and-secret-scanning)

- **Accessibility.** The site's accessibility gate is Preflight's own checker, vendored into `tools/a11y/check.mjs` from Preflight 0.15.0 and pinned by `tests/A11yCheckerPinTest.php`, so a local run checks exactly what CI checks: axe-core 4.14.1 in a real Chromium, every page under `site/` in light and dark at 320 and 1280 px, plus the WCAG 1.4.10 reflow check, all at WCAG 2.2 AA. It runs in Docker, with no host browser: `sh scripts/a11y.sh` on Linux, macOS and Git Bash, or `scripts\a11y.ps1` on Windows PowerShell.
- **Secret scanning.** Every release runs a secrets scan of the history and checks that nothing internal (server names, people, app names, IDs) is in the tree. Booster itself reads no secrets and talks to no Citadel host.

## What this does not prove [#](https://booster.apps.wayne.edu/docs/reference/proof.html#what-this-does-not-prove)

- **The end-to-end run used a scratch app.** The first full run with the gate on ([research/booster-e2e-gate.md](https://github.com/waynestate/booster/blob/main/research/booster-e2e-gate.md)) ran on a public scratch app, a throwaway copy cloned fresh, bounded to two PHP hops; its scope decision says the proof is the mechanism, not the distance.
- **A signed-in run of a swapped app is still open.** The `cas-to-sesame` hop finishes the job on a real app's shape, but a signed-in run of the swapped app is what the proof sandbox cannot do ([OPEN_QUESTIONS.md](https://github.com/waynestate/booster/blob/main/OPEN_QUESTIONS.md)).
- **The Rector pilot numbers need a re-run on the current release.** The measured runs were on 2026-10-28 and 2026-11-01 over 95 Wayne State units, and their aggregates are on the private proof site ([OPEN_QUESTIONS.md](https://github.com/waynestate/booster/blob/main/OPEN_QUESTIONS.md)).
- **There is no PHP 8.6 hop yet.** The 8.5-to-8.6 hop follows once the frameworks support 8.6 (CHANGELOG 1.20.0).
- **The proof runs live on a private site.** They sit behind a Wayne State employee sign-in at [proof.apps.wayne.edu/booster](https://proof.apps.wayne.edu/booster/), so their results cannot be reproduced from this repository.
- **The database floor is not checked.** Which PHP and Laravel pairs the shared MySQL 5.6 server allows is still open (question 8 in [OPEN_QUESTIONS.md](https://github.com/waynestate/booster/blob/main/OPEN_QUESTIONS.md)); Booster does not look at the database, so Parity runs the upgraded app against MySQL 5.6 locally before a deploy.

## Run it on your own repositories [#](https://booster.apps.wayne.edu/docs/reference/proof.html#run-it-on-your-own-repositories)

On a clone of this repository, `composer ci` runs every check in the Last run table, and `composer proof:capture` plus `composer proof` re-capture and rebuild the Real output page (both need Docker). To see what Booster would do to one of your applications, point it at the app's folder:

Linux / macOS

```sh
composer ci
composer proof:capture
composer proof
php bin/booster plan --path=/path/to/app
php bin/booster run --path=/path/to/app --dry-run
```

Windows

```powershell
composer ci
composer proof:capture
composer proof
php bin\booster plan --path=C:\path\to\app
php bin\booster run --path=C:\path\to\app --dry-run
```

`booster plan` changes nothing and shows the ordered hops; `booster run --dry-run` previews the diffs without touching the tree. See [Commands](https://booster.apps.wayne.edu/docs/reference/commands.html) for every option.

## Related [#](https://booster.apps.wayne.edu/docs/reference/proof.html#related)

- [Checks](https://booster.apps.wayne.edu/docs/checks.html)
- [Commands](https://booster.apps.wayne.edu/docs/reference/commands.html)
- [Configuration](https://booster.apps.wayne.edu/docs/reference/configuration.html)
