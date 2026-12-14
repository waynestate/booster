---
title: "Install | Booster docs"
description: "Every route to get Booster running, from a single file to Docker only."
url: https://booster.apps.wayne.edu/docs/install.html
llms: https://booster.apps.wayne.edu/llms.txt
generator: Squire agent-ready
---

# Install [#](https://booster.apps.wayne.edu/docs/install.html#install)

This page covers every install route. Next: [Quick start](https://booster.apps.wayne.edu/docs/guides/quick-start.html).

Run Booster from inside the app you want to upgrade: `--path` defaults to `.`, so `booster plan` needs no flags. Booster needs PHP 8.3 or newer on the machine; the app it upgrades does not, because Rector runs from Booster's own `vendor/`.

## Single file (PHAR) [#](https://booster.apps.wayne.edu/docs/install.html#single-file-phar)

```sh
mkdir -p ~/bin
curl -L -o ~/bin/booster.phar https://github.com/waynestate/booster/releases/latest/download/booster.phar
curl -L -o ~/bin/booster.phar.sha256 https://github.com/waynestate/booster/releases/latest/download/booster.phar.sha256
(cd ~/bin && sha256sum -c booster.phar.sha256)   # macOS: shasum -a 256 -c
alias booster='php ~/bin/booster.phar'    # put this line in ~/.bashrc or ~/.zshrc to keep it
cd /path/to/your-app
booster detect
booster plan
booster run --dry-run
booster run
```

`detect` reads the app and prints its type and versions. `plan` lists the steps. `run --dry-run` previews the edits and changes nothing. `run` edits files and makes no commit. A real `run` also needs git, a clean git folder (commit or stash first) and Docker or Podman for its test gate (rootless Podman works, with nothing extra installed; Booster picks whichever answers, Docker first, and `BOOSTER_ENGINE=docker` or `BOOSTER_ENGINE=podman` makes the choice).

The `latest` URL always serves the newest tag; in CI, prefer a pinned tag URL (`https://github.com/waynestate/booster/releases/download/<tag>/booster.phar`, with its `booster.phar.sha256` beside it), so a new release cannot change what your pipeline downloads.

On Windows PowerShell, the same single file (`curl.exe` ships with Windows 10 and 11):

```powershell
New-Item -ItemType Directory -Force "$HOME\bin" | Out-Null
curl.exe -L -o "$HOME\bin\booster.phar" https://github.com/waynestate/booster/releases/latest/download/booster.phar
curl.exe -L -o "$HOME\bin\booster.phar.sha256" https://github.com/waynestate/booster/releases/latest/download/booster.phar.sha256
(Get-FileHash "$HOME\bin\booster.phar" -Algorithm SHA256).Hash.ToLower()   # compare with the line in booster.phar.sha256
function booster { php "$HOME\bin\booster.phar" @args }   # put this line in $PROFILE to keep it
cd C:\path\to\your-app
booster detect
booster plan
booster run --dry-run
booster run
```

## Linux, macOS and WSL (Ubuntu): clone it [#](https://booster.apps.wayne.edu/docs/install.html#linux-macos-and-wsl-ubuntu-clone-it)

```sh
sudo apt install php-cli php-xml php-mbstring php-zip php-curl unzip git composer
```

Ubuntu splits the XML extension out of `php-cli`, and Composer's dev dependencies need it: when Composer says "ext-dom is missing", run the line above. On macOS: `brew install php composer git`. Ubuntu 22.04 ships PHP 8.1, too old for Booster: add the [ondrej/php PPA](https://launchpad.net/+ppas?field.name=php&field.status=active) or use the Docker route below. Then:

```sh
git clone https://github.com/waynestate/booster.git
cd booster && composer install
bin/booster --version
```

Run Booster from its own folder with `--path` pointing at the app; never clone Booster inside an app:

```sh
bin/booster plan --path=/path/to/your-app
```

`--path` takes a path, and a leading `~` means your home folder (from `HOME`, or `USERPROFILE` on Windows). In WSL, keep Booster and the app in your Linux home folder, not under `/mnt/c` (a Windows drive is slow from Linux); a Windows folder is `/mnt/c/Users/<you>/...`, and `run` needs Docker Desktop's WSL integration switched on.

## Windows PowerShell, with PHP and Composer installed [#](https://booster.apps.wayne.edu/docs/install.html#windows-powershell-with-php-and-composer-installed)

```
git clone https://github.com/waynestate/booster.git
cd booster; composer install
php bin\booster --version
php bin\booster plan --path=..\my-app
```

## Docker only, no PHP (Windows or any OS) [#](https://booster.apps.wayne.edu/docs/install.html#docker-only-no-php-windows-or-any-os)

```sh
git clone https://github.com/waynestate/booster.git
cd booster
docker run --rm -v "${PWD}:/booster" -w /booster composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 composer install --no-interaction
docker run --rm -v "${PWD}:/booster" -v "/path/to/app:/app" -w /booster php:8.4-cli php bin/booster plan --path=/app
```

Run these from inside the booster folder.

This route can run `detect`, `plan`, `scan` and `run --dry-run`. A real `run` starts Docker or Podman and uses git from inside Booster, which the `php:8.4-cli` image lacks, so for a real run use the single-file or clone route (in WSL on Windows). When Booster itself runs in a container, pass `--skip-gate` to `run` and run the tests yourself. Node hops run `npm` in a `node:<major>` container (26 unless the plan pins another Node), so they need the same daemon but no Node installed on the machine.

Booster prints its progress lines on standard error. In Windows PowerShell they print in red, as if they were errors. They are not errors; the exit code tells you whether the run worked.

Booster is also on Packagist as `waynestate/booster`: give it its own folder, not your app's `vendor/`, because it needs PHP 8.3 even when your app doesn't. Clone it as above, or run `composer create-project waynestate/booster booster ^1.0`.

## Single-file download [#](https://booster.apps.wayne.edu/docs/install.html#single-file-download)

Booster ships as a single-file PHAR, so Preflight and apps without Composer access can run it as one file. The first route above downloads it; every version tag publishes the same `booster.phar`: the GitLab release carries it as an asset, and the GitHub release at github.com/waynestate/booster carries it as an attachment. Run it with `php booster.phar`.

You can also build it from any commit, with the script for your OS (both need Docker, and no PHP or Composer on the host):

Windows (PowerShell):

```powershell
.\scripts\build-phar.ps1
```

Linux / macOS:

```sh
scripts/build-phar.sh
```

Each script writes `build/booster.phar` and verifies it by printing Booster's version.

Every command works from the phar. `detect`, `plan`, `hops` and `init` read only what is bundled inside it. `run` copies Rector, its `config/rector.php` and `docker/` out of the phar into a temp directory first, because Rector and `docker build` are child processes that cannot be pointed at a `phar://` path; the temp directory is removed when the command exits.

## Update notice [#](https://booster.apps.wayne.edu/docs/install.html#update-notice)

After any command, Booster prints one line to standard error when a newer stable release exists, with the command that updates your install: the PHAR re-download, `git pull` for a source checkout, `composer global update` for a Composer global, or `composer update` for a project dependency (a `composer require` with the new constraint when your `composer.json` pins the package below the newest release). When the newest release is a major version up, the line also links the upgrading page.

The check asks Packagist at most once a day and caches its answer in your user cache folder, so an offline machine is not slowed down. It never changes a command's output or exit code. It is skipped on CI, with `--quiet`, and with `WAYNE_NO_UPDATE_CHECK=1`:

```sh
export WAYNE_NO_UPDATE_CHECK=1
```
