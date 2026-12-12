# MAINTAINING: refueling the rocket

How to build, test, release and keep Booster current. Booster plans and runs upgrade hops (PHP and Laravel versions,
PHPUnit, Node pins, Mix to Vite, Vite major, old CAS clients to SESAME) on top of Rector, using CREED's policy to know
where an app must land. Rockets need fuel, and this one runs on fresh version data and working recipes.

## What Booster is and what it depends on

- `waynestate/booster` on Packagist, with the CLI `bin/booster`. A single-file phar (`build/booster.phar`) ships
  with every version tag, as a GitLab release asset and a GitHub release attachment.
- Runtime dependencies: `rector/rector`, `driftingly/rector-laravel`, `symfony/console`, `symfony/process`,
  `composer/semver`, the advisory scan tools `phpstan/phpstan`, `squizlabs/php_codesniffer` and
  `phpcompatibility/php-compatibility`, plus the stack packages `waynestate/proctor` (the check gate),
  `waynestate/creed` (the version policy) and `waynestate/pinstripe` (the PHPStan preset). Box (for the phar) lives in `tools/box/`, outside the main lock file.
- **Its policy comes from CREED.** Booster reads `policy.json` from the installed `waynestate/creed` package, so a
  new CREED release is picked up with `composer update waynestate/creed`. `--policy` and `BOOSTER_POLICY` point
  Booster at another `policy.json` at runtime.
- Some hops run tools in Docker (for example Node in `node:<lts>`), so the upgrade gate needs a Docker daemon.

## Where it lives

Development happens on git.wayne.edu (the canonical repository, [enterprise-apps/booster](https://git.wayne.edu/enterprise-apps/booster)).
This GitHub repository is a read-only push mirror of it: `main` and tags are copied automatically. Changes,
issues and merge requests go to git.wayne.edu. Nobody pushes to the mirror.

## Build and test

| Task | Windows (PowerShell) | Linux and macOS |
|---|---|---|
| Install | `composer install` | `composer install` |
| All checks (what CI runs) | `composer ci` | `composer ci` |
| Build the phar (Docker only) | `.\scripts\build-phar.ps1` | `scripts/build-phar.sh` |

With only Docker:

```
docker run --rm -v "${PWD}:/app" -w /app composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 sh -c "composer install --no-interaction && composer ci"
```

`composer ci` runs `composer validate --strict`, PHPUnit, Pint, PHPStan, `composer audit`, the hop data check, the
agent-ready check, the Real output page check and the docs site check. The phar scripts install Box in `tools/box`, build from a clean copy with `--no-dev`, and
finish with `php build/booster.phar --version`.

Composer kills any script process after 300 seconds by default; Booster's composer.json sets `config.process-timeout` to 900 so the PHPUnit run inside `composer ci` is not cut off on a slow or busy machine.

## CI

- **GitLab:** Preflight's `php-test` (PHP 8.3, 8.4, 8.5), `composer-audit`, `proctor` (the deploy gate on `deploy/`, blocking) and `a11y` (every page under `site/`, blocking) components at 0.12.0, a `composer-ci` job (it also runs `rector validate-config` on Booster's Rector config), a `wayneui-copies` job that checks the vendored WayneUI copies, the scheduled `refresh-hop-data` robot (it opens a merge request on Booster itself), and, on tags, the `phar` build and the `release` job.
- **GitHub:** `.github/workflows/ci.yml` calls Preflight's reusable workflow with `composer ci`.
- Green means `composer ci` passed on all three PHP versions on both.

## PHAR release

Every version tag builds and publishes the phar on both remotes, from one recipe: `scripts/build-phar.sh` in
no-Docker mode (`BOOSTER_PHAR_NO_DOCKER=1`), because the runners may have no Docker daemon and the Composer image
already ships PHP and Composer.

- **GitLab:** the `phar` job builds `build/booster.phar` and keeps it as an artifact forever; the `release` job
  then publishes a GitLab release for the tag with the phar attached.
- **GitHub:** the mirror carries the tag to `.github/workflows/release-phar.yml`, which builds the same phar and
  attaches it to the GitHub release, creating the release if the mirror did not.

The script verifies the phar by printing Booster's version and prints its SHA-256 checksum in the job log. Released
assets are never replaced, and the checksum file `booster.phar.sha256` is part of every release. Building locally
still works on any commit: `.\scripts\build-phar.ps1` or `scripts/build-phar.sh` (Docker only, no PHP or
Composer on the host).

## Updating the CREED policy

Whenever CREED's policy or reader changes:

```
composer update waynestate/creed
```

Then `composer ci`, and commit with the CREED release in the message. When a new Laravel or PHP line appears in
CREED, check whether Booster needs a new hop for it.

The constraint is `^0.1.8`, which covers only 0.1.x releases from 0.1.8 on. When CREED crosses a minor, the bump is a person's
job: edit `composer.json`, run the update, commit.

## Hop data (the scheduled refresh)

`data/versions.json` is recomputed from the public feeds by `bin/refresh-hop-data.php`. In scheduled GitLab
pipelines the `refresh-hop-data` job runs the hop data robot, `bin/hop-data-bot.php`:

- Nothing changed: the job does nothing.
- The file changed: the robot commits `data/versions.json` on the branch `hop-data/refresh` and pushes it with
  merge request options, so a merge request opens on Booster itself. Its title is
  `Hop data: refresh versions.json (YYYY-MM-DD)` and its body lists each changed key, old to new. When an open
  merge request already runs from that branch, the robot updates it instead of opening a second one.
- A missing environment variable fails the job before it touches anything.

The robot updates `hop-data/refresh` even when the API shows no open merge request: it reads the branch head with
git ls-remote, force-pushes only that bot branch, and pushes under a lease on the head it just read.
`BOOSTER_BOT_TOKEN` needs the `read_api` scope as well as `write_repository`, so the robot can see the open merge
request.

Set this once in the project's CI/CD variables:

| Variable | What it is |
|---|---|
| `BOOSTER_BOT_TOKEN` | The enterprise-apps group access token `hop-data-bot`, with the `api` scope for the merge request lookup and the `write_repository` scope for the push. Job logs never show it: every line the robot prints is masked. Enterprise Applications renews it. |

The robot never merges: a person reviews and merges each merge request, the first one included. To preview a run
without touching any remote: `php bin/hop-data-bot.php --dry-run`.

## Adding a hop

- Each hop has a test with a before and after fixture, and refuses inputs it cannot handle safely (for example a Mix
  file that is not simple).
- A hop never runs on a dirty working tree, and a red baseline stops `run`.
- Where a change cannot be automated safely, ship a playbook instead of a hop.

## Releasing

1. Move the lines under `## [Unreleased]` in `CHANGELOG.md` (Keep a Changelog) to a new `## [X.Y.Z] - YYYY-MM-DD`
   heading, and set `BoosterApplication::VERSION`, the `Version X.Y.` line in README.md and the `masthead__ver` and
   `Version X.Y` strings in site/index.html to the new number (`tests/VersionTest.php` fails until they agree); the
   tag build also refuses a phar whose `--version` differs from the tag. Then re-capture the Real output page
   (`composer proof:capture`, then `composer proof`): `composer ci` fails while `site/proof-data/meta.json` names
   the old version. `composer docs` takes the docs stamp from the new CHANGELOG heading.
2. `composer ci` green locally, then both pipelines green for that commit.
3. Run a secrets scan of the history and check that nothing internal (server names, people, app names, IDs) is in the
   tree.
4. Tag `X.Y.Z` (no `v`) on git.wayne.edu, with an approver. The mirror carries the tag to GitHub, and Packagist picks it up from there.
5. A release needs a maintainer's approval. Never move or delete a published tag.

## The Real output page

`site/proof.html` is generated by `php bin/build-proof.php` (`composer proof`) from the captured output in
`site/proof-data/`. On every release, and after any change to plan or dry-run output, run `composer proof:capture`
(needs Docker) and then `composer proof`. `composer ci` runs `php bin/build-proof.php --check` and fails on a stale page or
a version mismatch with `meta.json`.

## The front page

`site/` is the static front page, for `https://booster.apps.wayne.edu/` on Citadel, served through a small raw-PHP
`deploy/` layer generated with Squire.

The record card and the Commands panel are real Booster output copied by hand, so `tests/FrontPageTruthTest.php`
holds them to their sources: every scenario in `site/assets/booster.js` and the static card in `site/index.html` to
the captured plans in `site/proof-data/`, each dose's summary and version pair to the hop registry, the `hops` and
`detect` panels to the commands themselves, and the `plan` panel to its capture. When a hop is added, renamed or
re-summarized, or a re-capture changes a plan, the test names the copy to update.

## Who maintains it

The stack maintainer (a role, not a named person), Wayne State University Enterprise Applications. To reach them, open
an issue on git.wayne.edu. Internal runbook (accounts, tokens, mirrors): ask Enterprise Applications.

## The parts table in the README

The parts table in `README.md` (between the `stack-parts` markers) is generated from ADVISOR's parts list
(`generator/projects.seed.json` in ADVISOR). Never edit it by hand: change the seed in ADVISOR, then, with ADVISOR
cloned beside this repo as `../advisor`, run `composer stack-parts` and commit the README. `composer stack-parts:check` is the
same check the `stack-parts` CI job runs against the ADVISOR release it pins (1.0.3 in `.gitlab-ci.yml`); move that pin
when ADVISOR releases, and regenerate the table in the same commit.
