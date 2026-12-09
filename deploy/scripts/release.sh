#!/usr/bin/env bash
# scripts/release.sh: the idempotent release script (Squire S9 to S23).
#
# Runs from the first-release hook (deployments/001-first-release.sh) and from the Quick Update post-script.
# Safe to run twice: every step repeats with the same result (S10).
#
#   Quick Update post-script in the Citadel dashboard:  user `citadel`, script `./scripts/release.sh`
#
# Steps: preconditions, composer install from the lock file without dev packages, composer audit (report),
# PROCTOR's deploy gate, frontend install and build, Laravel migrate, optimize and the restart of the long-lived
# processes, an Oracle connection check (report only), an opcache report, and a smoke test of /up.
# A Laravel release also checks its environment before anything installs: APP_KEY must be set, APP_DEBUG must be false in production, and an APP_ENV that is not production stops the release (since Squire 0.13.1, D-133; Sourdough practice 4.14).
# PROCTOR runs `proctor gate` (or `proctor check` on a PROCTOR without the gate): a go or no-go for this commit,
# ratcheted against the verdict of the last release that went on, so only a new failure blocks. The verdict is kept in
# SQUIRE_PROCTOR_RECORD_DIR. By default a no-go is a report here, never a stop: a failing post-script cannot undo a
# Quick Update, because the new commit is already live (S20). With SQUIRE_PROCTOR=enforce a no-go stops the release
# before the frontend build and the migrations: the first release never comes up healthy, and a Quick Update keeps the
# new commit checked out, so fix the findings and re-run. The squire holds the gate; the proctor says who may pass.
#
# Configuration is environment variables, all optional, or the same names in ./.env.squire in the app root. On Citadel
# add that file as a configuration file (the configuration-files step after the wizard; the wizard has no environment
# field) and keep it out of git. A variable already in the environment wins over the file. Every option is below.
#   SQUIRE_APP_DIR=                  app root (default: the parent of this script's directory)
#   SQUIRE_FRAMEWORK=auto            auto | laravel | raw
#   SQUIRE_ALLOW_ROOT=0              1 allows running as root (S19)
#   SQUIRE_REQUIRE_ENV=auto          1 requires a .env file, 0 does not (auto: yes for Laravel)
#   SQUIRE_WRITABLE_DIRS=            directories to create (default: storage and bootstrap/cache for Laravel)
#   SQUIRE_COMPOSER_AUDIT=report     report | fail | skip
#   SQUIRE_NPM=auto                  auto | skip
#   SQUIRE_NPM_IGNORE_SCRIPTS=1      1 runs the installer with --ignore-scripts (S57)
#   SQUIRE_NPM_REBUILD=              packages (space-separated) whose install scripts run after the install
#   SQUIRE_NPM_BUILD_SCRIPT=build    the package.json script to run after install
#   SQUIRE_CACHE_DIR=.cache/squire   where Composer and npm keep their download caches between releases (off: their defaults)
#   SQUIRE_MIGRATE=1                 Laravel: run `migrate --force`
#   SQUIRE_BACKUP=0                Laravel: before migrate, dump the database with mysqldump (DB_HOST, DB_PORT, DB_DATABASE and DB_USERNAME from the environment)
#   SQUIRE_BACKUP_DIR=              folder for the pre-migrate dumps (default: storage/squire/backups)
#   SQUIRE_MAINTENANCE=0           Laravel: while backup and migrate run, take the site down (--retry=60) and bring it back up after
#   SQUIRE_ARTISAN_OPTIMIZE=1        Laravel: run `optimize` after the environment is in place (S16)
#   SQUIRE_ARTISAN_RESTART=1         Laravel: tell queue workers and schedule:work to restart on the new code (reload, or queue:restart and schedule:interrupt)
#   SQUIRE_PROCTOR=auto              auto | skip | enforce (report only by default; enforce stops the release on a no-go)
#   SQUIRE_PROCTOR_BIN=              path to proctor (default: vendor/bin/proctor, then `proctor` on PATH)
#   SQUIRE_PROCTOR_FETCH=1           1 installs the PROCTOR version composer.lock pins (dev) when none is found; 0 does not
#   SQUIRE_PROCTOR_POLICY=           path to the CREED policy.json (when unset: the one CREED ships, if installed; otherwise PROCTOR's own default)
#   SQUIRE_PROCTOR_RECORD_DIR=storage/squire  where the gate's verdict (proctor-gate.json) and baseline are kept
#   SQUIRE_PHP_RUNTIME=auto          auto | skip | X.Y.Z   the PHP version the gate grades (auto: the php that runs this script)
#   SQUIRE_SMOKE=1                   1 requests the health URL at the end and fails if it is not 200 (S21)
#   SQUIRE_SMOKE_URL=                full URL (default: http://127.0.0.1:80/up for Laravel, /up.php for raw PHP)
#   SQUIRE_SMOKE_RETRIES=5           attempts
#   SQUIRE_SMOKE_DELAY=2             seconds between attempts
#   SQUIRE_SECRETS_DIR=/run/secrets  a folder of secret files; each file named like a variable becomes one
#
# A release script that is not idempotent is just a rehearsal that happens to ship.
set -euo pipefail
set -o errtrace

SQUIRE_STEP_NO=0
SQUIRE_STEP_NAME="start"
SQUIRE_STARTED_AT="$(date +%s)"
# Internal state for the maintenance-mode EXIT trap: down ran, up has not yet run.
SQUIRE_MAINTENANCE_DOWN=0
SQUIRE_MAINTENANCE_UP=0

step() {
    SQUIRE_STEP_NO=$((SQUIRE_STEP_NO + 1))
    SQUIRE_STEP_NAME="$*"
    printf '[squire] ==> step %d: %s\n' "$SQUIRE_STEP_NO" "$SQUIRE_STEP_NAME"
}

note() {
    printf '[squire]     %s\n' "$*"
}

warn() {
    printf '[squire] WARNING: %s\n' "$*" >&2
}

fail() {
    printf '[squire] FAILED at step %d (%s): %s\n' "$SQUIRE_STEP_NO" "$SQUIRE_STEP_NAME" "$*" >&2
    exit 1
}

on_error() {
    printf '[squire] FAILED at step %d (%s): exit code %s, line %s\n' \
        "$SQUIRE_STEP_NO" "$SQUIRE_STEP_NAME" "$1" "$2" >&2
}
trap 'on_error $? $LINENO' ERR

# Maintenance mode composes with the ERR trap instead of replacing it: when migrate or the backup fails, the ERR trap
# reports the failure and this trap brings the site back up, so a failed release never leaves it down. The original
# exit status stands; nothing in here may exit.
on_exit() {
    if [ "$SQUIRE_MAINTENANCE_DOWN" = "1" ] && [ "$SQUIRE_MAINTENANCE_UP" = "0" ]; then
        note "bringing the site back up (php artisan up)"
        php artisan up || warn "php artisan up failed; the site may still be down"
    fi
}
trap on_exit EXIT

# squire-secrets: begin
# Secrets arrive as files at run time, never in an image layer. Each regular file in SQUIRE_SECRETS_DIR
# (default /run/secrets, where Docker, Compose and Kubernetes mount them) whose name is an environment variable name
# becomes that variable, with one trailing line ending trimmed. A variable the environment already sets wins. Only names
# are ever printed, never values. This block is the same in scripts/release.sh and the fallback entrypoint.
squire_load_secrets() {
    local dir="${SQUIRE_SECRETS_DIR:-/run/secrets}" file name value loaded=""
    [ -d "$dir" ] || return 0
    for file in "$dir"/*; do
        [ -f "$file" ] || continue
        name="${file##*/}"
        case "$name" in
            '' | [!A-Za-z_]* | *[!A-Za-z0-9_]*) continue ;;
            PATH | HOME | IFS | ENV | BASH_ENV | SHELL | SHELLOPTS | PS4 | LD_* | SQUIRE_SECRETS_DIR) continue ;;
        esac
        # The name holds only letters, digits and underscores, so this eval only tests whether it is already set.
        if eval "[ \"\${$name+set}\" = set ]"; then
            continue
        fi
        if [ ! -r "$file" ]; then
            printf '[squire] WARNING: secret %s in %s is not readable by this user; skipped\n' "$name" "$dir" >&2
            continue
        fi
        value="$(cat "$file"; printf x)"
        value="${value%x}"
        value="${value%$'\n'}"
        value="${value%$'\r'}"
        export "$name=$value"
        loaded="$loaded $name"
    done
    if [ -n "$loaded" ]; then
        printf '[squire] secrets from %s:%s\n' "$dir" "$loaded" >&2
    fi
    return 0
}
# squire-secrets: end

# --- pre-migrate backup ----------------------------------------------------------------------------------------------

# SQUIRE_BACKUP=1: a mysqldump of the database before migrate runs, so a bad migration can be rolled back. The
# password reaches mysqldump only through MYSQL_PWD, never on the command line and never printed. A missing
# mysqldump, a missing DB variable or a non-zero exit stops the release before migrate, with the partial file
# removed. Only the path and size of the dump are printed.
squire_backup_database() {
    local dir="${SQUIRE_BACKUP_DIR:-storage/squire/backups}" host port database user password file status old_umask
    host="${DB_HOST:-}"
    port="${DB_PORT:-3306}"
    database="${DB_DATABASE:-}"
    user="${DB_USERNAME:-}"
    password="${DB_PASSWORD:-}"
    if [ -z "$host" ] || [ -z "$database" ] || [ -z "$user" ]; then
        fail "SQUIRE_BACKUP=1 needs DB_HOST, DB_DATABASE and DB_USERNAME in the environment"
    fi
    if ! command -v mysqldump >/dev/null 2>&1; then
        fail "mysqldump not found on PATH; cannot take the pre-migrate backup"
    fi
    file="$dir/pre-migrate-$(date -u +%Y%m%dT%H%M%SZ)-$$.sql"
    old_umask="$(umask)"
    umask 077
    mkdir -p "$dir"
    chmod 700 "$dir"
    status=0
    if [ -n "$password" ]; then
        MYSQL_PWD="$password" mysqldump --host="$host" --port="$port" --user="$user" "$database" >"$file" || status=$?
    else
        mysqldump --host="$host" --port="$port" --user="$user" "$database" >"$file" || status=$?
    fi
    umask "$old_umask"
    if [ "$status" -ne 0 ]; then
        rm -f "$file"
        fail "mysqldump exited $status; the pre-migrate backup was not taken and the release stops before migrate"
    fi
    chmod 600 "$file"
    note "pre-migrate backup: $file ($(wc -c <"$file") bytes)"
}

# --- composer credentials --------------------------------------------------------------------------------------------

# Private packages need credentials at composer install time. A COMPOSER_AUTH already in the environment always wins.
# Otherwise: $SQUIRE_SECRETS_DIR/composer-auth.json as-is, or github-oauth-token wrapped as github-oauth JSON. Only
# the file name is ever printed, never the value.
squire_load_composer_auth() {
    local dir="${SQUIRE_SECRETS_DIR:-/run/secrets}" file token
    if [ -n "${COMPOSER_AUTH+x}" ]; then
        return 0
    fi
    file="$dir/composer-auth.json"
    if [ -f "$file" ] && [ -r "$file" ]; then
        COMPOSER_AUTH="$(cat "$file"; printf x)"
        export COMPOSER_AUTH
        COMPOSER_AUTH="${COMPOSER_AUTH%x}"
        COMPOSER_AUTH="${COMPOSER_AUTH%$'\n'}"
        note "composer credentials from $file"
        return 0
    fi
    file="$dir/github-oauth-token"
    if [ -f "$file" ] && [ -r "$file" ]; then
        token="$(cat "$file"; printf x)"
        token="${token%x}"
        token="${token%$'\n'}"
        token="${token%$'\r'}"
        if [[ "$token" =~ ^[A-Za-z0-9_.-]+$ ]]; then
            export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$token\"}}"
            note "composer credentials from $file"
        else
            warn "skipping $file: the token holds characters outside [A-Za-z0-9_.-]"
        fi
    fi
    return 0
}

# --- settings file --------------------------------------------------------------------------------------------------

# Citadel has no environment field, so release options reach this script as a configuration file it writes into the
# source tree (./.env.squire, kept out of git). The file is parsed, never sourced: KEY=VALUE lines only, no expansion,
# no command substitution, and only the release options below are taken. A value already in the environment wins.
squire_load_settings() {
    [ -f "$1" ] || return 0
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%"$(printf '\r')"}"
        case "$line" in
            '' | '#'* | *=*) ;;
            *) continue ;;
        esac
        key="${line%%=*}"
        value="${line#*=}"
        case "$key" in
            SQUIRE_FRAMEWORK | SQUIRE_ALLOW_ROOT | SQUIRE_REQUIRE_ENV | SQUIRE_WRITABLE_DIRS | \
                SQUIRE_COMPOSER_AUDIT | SQUIRE_NPM | SQUIRE_NPM_IGNORE_SCRIPTS | SQUIRE_NPM_REBUILD | SQUIRE_NPM_BUILD_SCRIPT | SQUIRE_CACHE_DIR | \
                SQUIRE_MIGRATE | SQUIRE_BACKUP | SQUIRE_BACKUP_DIR | SQUIRE_MAINTENANCE | SQUIRE_ARTISAN_OPTIMIZE | SQUIRE_ARTISAN_RESTART | SQUIRE_PROCTOR | SQUIRE_PROCTOR_BIN | SQUIRE_PROCTOR_FETCH | \
                SQUIRE_PROCTOR_POLICY | SQUIRE_PROCTOR_RECORD_DIR | SQUIRE_PHP_RUNTIME | SQUIRE_SMOKE | SQUIRE_SMOKE_URL | SQUIRE_SMOKE_RETRIES | SQUIRE_SMOKE_DELAY | \
                SQUIRE_SECRETS_DIR) ;;
            *) continue ;;
        esac
        # The key is one of the names above, so this eval only tests whether that variable is already set.
        if eval "[ \"\${$key+set}\" = set ]"; then
            continue
        fi
        case "$value" in
            \"*\") value="${value#\"}"; value="${value%\"}" ;;
            \'*\') value="${value#\'}"; value="${value%\'}" ;;
        esac
        export "$key=$value"
    done <"$1"
}

: "${SQUIRE_APP_DIR:=}"
if [ -z "$SQUIRE_APP_DIR" ]; then
    SQUIRE_APP_DIR="$(cd "$(dirname "$0")/.." && pwd)"
fi
cd "$SQUIRE_APP_DIR"
squire_load_settings ./.env.squire
# su -l resets the environment the entrypoint built, so the release reads the mounted secrets itself.
squire_load_secrets

: "${SQUIRE_FRAMEWORK:=auto}"
: "${SQUIRE_ALLOW_ROOT:=0}"
: "${SQUIRE_REQUIRE_ENV:=auto}"
: "${SQUIRE_WRITABLE_DIRS:=}"
: "${SQUIRE_COMPOSER_AUDIT:=report}"
: "${SQUIRE_NPM:=auto}"
: "${SQUIRE_NPM_IGNORE_SCRIPTS:=1}"
: "${SQUIRE_NPM_REBUILD:=}"
: "${SQUIRE_NPM_BUILD_SCRIPT:=build}"
: "${SQUIRE_CACHE_DIR:=.cache/squire}"
: "${SQUIRE_MIGRATE:=1}"
: "${SQUIRE_BACKUP:=0}"
: "${SQUIRE_MAINTENANCE:=0}"
: "${SQUIRE_ARTISAN_OPTIMIZE:=1}"
: "${SQUIRE_ARTISAN_RESTART:=1}"
: "${SQUIRE_PROCTOR:=auto}"
: "${SQUIRE_PROCTOR_BIN:=}"
: "${SQUIRE_PROCTOR_FETCH:=1}"
: "${SQUIRE_PROCTOR_POLICY:=}"
: "${SQUIRE_PROCTOR_RECORD_DIR:=storage/squire}"
: "${SQUIRE_PHP_RUNTIME:=auto}"
: "${SQUIRE_SMOKE:=1}"
: "${SQUIRE_SMOKE_URL:=}"
: "${SQUIRE_SMOKE_RETRIES:=5}"
: "${SQUIRE_SMOKE_DELAY:=2}"

# --- helpers --------------------------------------------------------------------------------------------------------

# Print the HTTP status of a URL, or 000 when nothing answers. curl first, then PHP, which the image always has.
http_status() {
    local url="$1" host_header="${2:-}"
    if command -v curl >/dev/null 2>&1; then
        local -a args=(--silent --output /dev/null --max-time 10 --write-out '%{http_code}')
        if [ -n "$host_header" ]; then
            args+=(--header "Host: ${host_header}")
        fi
        curl "${args[@]}" "$url" || true
    else
        # shellcheck disable=SC2016  # the PHP program is single-quoted on purpose
        php -r '
            $context = stream_context_create(["http" => ["timeout" => 10, "ignore_errors" => true,
                "header" => $argv[2] === "" ? "" : "Host: " . $argv[2]]]);
            @file_get_contents($argv[1], false, $context);
            preg_match("#^HTTP/\S+\s+(\d{3})#", $http_response_header[0] ?? "", $m);
            echo $m[1] ?? "000";
        ' -- "$url" "$host_header"
    fi
}

# Read one variable for the environment guard: the process environment wins when it is set (it already holds the
# mounted secrets), otherwise the first KEY=value line in ./.env, parsed the way squire_load_settings parses
# ./.env.squire: never sourced, no expansion, one pair of surrounding single or double quotes stripped, a trailing
# CR stripped. Prints nothing when the variable is nowhere to be found.
squire_env_value() {
    local name="$1" line value
    if [ -n "${!name+x}" ]; then
        printf '%s' "${!name}"
        return 0
    fi
    [ -f ./.env ] || return 0
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%"$(printf '\r')"}"
        case "$line" in
            '' | '#'* | *=*) ;;
            *) continue ;;
        esac
        [ "${line%%=*}" = "$name" ] || continue
        value="${line#*=}"
        case "$value" in
            \"*\") value="${value#\"}"; value="${value%\"}" ;;
            \'*\') value="${value#\'}"; value="${value%\'}" ;;
        esac
        printf '%s' "$value"
        return 0
    done <./.env
    return 0
}

# --- start ----------------------------------------------------------------------------------------------------------

echo "[squire] release starting in $SQUIRE_APP_DIR at $(date -u '+%Y-%m-%dT%H:%M:%SZ')"

step "check preconditions"
if [ "$(id -u)" -eq 0 ] && [ "$SQUIRE_ALLOW_ROOT" != "1" ]; then
    fail "refusing to run as root: files it creates could not be written by the web process (set SQUIRE_ALLOW_ROOT=1 to override)"
fi
[ -f composer.json ] || fail "composer.json not found in $SQUIRE_APP_DIR"
[ -f composer.lock ] || fail "composer.lock not found; commit it, the lock file is the release (S13)"
command -v php >/dev/null 2>&1 || fail "php not found on PATH"
command -v composer >/dev/null 2>&1 || fail "composer not found on PATH"

framework="$SQUIRE_FRAMEWORK"
if [ "$framework" = "auto" ]; then
    if [ -f artisan ]; then framework="laravel"; else framework="raw"; fi
fi
case "$framework" in
    laravel | raw) ;;
    *) fail "SQUIRE_FRAMEWORK must be auto, laravel or raw; got '$framework'" ;;
esac
case "$SQUIRE_ARTISAN_RESTART" in
    0 | 1) ;;
    *) fail "SQUIRE_ARTISAN_RESTART must be 0 or 1; got '$SQUIRE_ARTISAN_RESTART'" ;;
esac
case "$SQUIRE_BACKUP" in
    0 | 1) ;;
    *) fail "SQUIRE_BACKUP must be 0 or 1; got '$SQUIRE_BACKUP'" ;;
esac
case "$SQUIRE_MAINTENANCE" in
    0 | 1) ;;
    *) fail "SQUIRE_MAINTENANCE must be 0 or 1; got '$SQUIRE_MAINTENANCE'" ;;
esac
note "framework: $framework"

require_env="$SQUIRE_REQUIRE_ENV"
if [ "$require_env" = "auto" ]; then
    if [ "$framework" = "laravel" ]; then require_env=1; else require_env=0; fi
fi
if [ "$require_env" = "1" ] && [ ! -f .env ]; then
    fail ".env not found; create it from .env.example in the Citadel dashboard before the first release"
fi
if [ "$require_env" = "1" ]; then
    # Sourdough practice 4.14: the environment a Laravel release is about to cache into config must be sane.
    app_key="$(squire_env_value APP_KEY)"
    if [ -z "$app_key" ]; then
        fail "APP_KEY is not set; set it in .env or as a masked variable in the Citadel dashboard before releasing"
    fi
    app_env="$(squire_env_value APP_ENV)"
    if [ -n "$app_env" ] && [ "$app_env" != "production" ]; then
        fail "APP_ENV is '$app_env', not production. Set APP_ENV=production in the Citadel dashboard (pre-production too); a release stops on any other value since Squire 0.13.1 (D-133)."
    fi
    app_debug="$(squire_env_value APP_DEBUG)"
    case "$app_debug" in
        true | True | TRUE | 1 | '(true)')
            if [ -z "$app_env" ] || [ "$app_env" = "production" ]; then
                fail "APP_DEBUG must be false in production (got '$app_debug')"
            fi
            ;;
    esac
fi

if [ -z "$SQUIRE_SMOKE_URL" ]; then
    if [ "$framework" = "laravel" ]; then
        SQUIRE_SMOKE_URL="http://127.0.0.1:80/up"
    else
        SQUIRE_SMOKE_URL="http://127.0.0.1:80/up.php"
    fi
fi

step "create writable directories"
writable="$SQUIRE_WRITABLE_DIRS"
if [ -z "$writable" ] && [ "$framework" = "laravel" ]; then
    writable="storage bootstrap/cache"
fi
for dir in $writable; do
    mkdir -p "$dir"
    note "ready: $dir"
done

step "package download caches"
if [ "$SQUIRE_CACHE_DIR" = "off" ]; then
    note "skipped (SQUIRE_CACHE_DIR=off)"
else
    # The app folder survives a Citadel Update, the container home does not, so the caches live there by default; an
    # absolute path is used as is. A value the host set wins.
    case "$SQUIRE_CACHE_DIR" in
        /*) ;;
        *) SQUIRE_CACHE_DIR="$SQUIRE_APP_DIR/$SQUIRE_CACHE_DIR" ;;
    esac
    mkdir -p "$SQUIRE_CACHE_DIR/composer" "$SQUIRE_CACHE_DIR/npm"
    # Each only when missing, so a rerun leaves them alone.
    [ -f "$SQUIRE_CACHE_DIR/.gitignore" ] || printf '%s\n' '*' >"$SQUIRE_CACHE_DIR/.gitignore"
    [ -f "$SQUIRE_CACHE_DIR/.htaccess" ] || printf '%s\n' 'Require all denied' >"$SQUIRE_CACHE_DIR/.htaccess"
    : "${COMPOSER_CACHE_DIR:=$SQUIRE_CACHE_DIR/composer}"
    export COMPOSER_CACHE_DIR
    : "${npm_config_cache:=$SQUIRE_CACHE_DIR/npm}"
    export npm_config_cache
    note "composer cache: $COMPOSER_CACHE_DIR"
    note "npm cache: $npm_config_cache"
fi

# After the secrets are loaded and before composer runs: credentials for private packages, when the app provides them.
squire_load_composer_auth

step "composer install from the lock file, without dev packages"
export COMPOSER_NO_INTERACTION=1
# Composer is installed or updated at every container start, so its version moves. Log it (S58).
composer --version
composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist

step "composer audit"
case "$SQUIRE_COMPOSER_AUDIT" in
    skip) note "skipped (SQUIRE_COMPOSER_AUDIT=skip)" ;;
    fail) composer audit --locked --no-interaction ;;
    report)
        audit_status=0
        composer audit --locked --no-interaction || audit_status=$?
        if [ "$audit_status" -ne 0 ]; then
            warn "composer audit exited $audit_status (report only; set SQUIRE_COMPOSER_AUDIT=fail to stop the release)"
        fi
        ;;
    *) fail "SQUIRE_COMPOSER_AUDIT must be report, fail or skip; got '$SQUIRE_COMPOSER_AUDIT'" ;;
esac

# PROCTOR runs before the frontend build and the migrations, so an enforced no-go stops the release before it touches
# the database. With a PROCTOR that has `proctor gate`, the step asks the deploy gate (ADR-0006) for a go or no-go,
# ratcheted against the verdict of the last release that went on; an older PROCTOR gets `proctor check`, as before.
proctor_mode="$SQUIRE_PROCTOR"
case "$proctor_mode" in
    auto | skip | enforce) ;;
    *) fail "SQUIRE_PROCTOR must be auto, skip or enforce; got '$proctor_mode'" ;;
esac
case "$SQUIRE_PROCTOR_FETCH" in
    0 | 1) ;;
    *) fail "SQUIRE_PROCTOR_FETCH must be 0 or 1; got '$SQUIRE_PROCTOR_FETCH'" ;;
esac
if [ "$proctor_mode" = "enforce" ]; then
    step "PROCTOR gate (enforced, a no-go stops the release)"
else
    step "PROCTOR gate (report only, never stops the release)"
fi
proctor_bin="$SQUIRE_PROCTOR_BIN"
if [ "$proctor_mode" = "skip" ]; then
    note "skipped (SQUIRE_PROCTOR=skip)"
else
    if [ -z "$proctor_bin" ]; then
        if [ -x vendor/bin/proctor ]; then
            proctor_bin="vendor/bin/proctor"
        elif command -v proctor >/dev/null 2>&1; then
            proctor_bin="proctor"
        fi
    fi
    if [ "$proctor_mode" = "enforce" ] && [ -n "$SQUIRE_PROCTOR_BIN" ] && [ ! -x "$SQUIRE_PROCTOR_BIN" ]; then
        fail "SQUIRE_PROCTOR_BIN is not an executable file: $SQUIRE_PROCTOR_BIN"
    fi
    if [ -z "$proctor_bin" ]; then
        # PROCTOR is a dev dependency, so --no-dev leaves it out of vendor/. When composer.lock pins it under
        # packages-dev, install that exact version into the release's download cache and run it from there.
        if [ "$SQUIRE_PROCTOR_FETCH" = "0" ]; then
            note "proctor fetch skipped (SQUIRE_PROCTOR_FETCH=0)"
        elif [ "$SQUIRE_CACHE_DIR" = "off" ]; then
            note "proctor fetch skipped (SQUIRE_CACHE_DIR=off, so there is nowhere to keep it)"
        else
            # shellcheck disable=SC2016  # the PHP program is single-quoted on purpose
            proctor_version="$(php -r '$lock = json_decode((string) @file_get_contents($argv[1]), true); foreach (($lock["packages-dev"] ?? []) as $package) { if (($package["name"] ?? "") === "waynestate/proctor") { echo $package["version"] ?? ""; break; } }' -- composer.lock 2>/dev/null || true)"
            if [[ "$proctor_version" =~ ^v?[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
                proctor_dir="$SQUIRE_CACHE_DIR/proctor/$proctor_version"
                if [ -x "$proctor_dir/bin/proctor" ]; then
                    proctor_bin="$proctor_dir/bin/proctor"
                    note "proctor $proctor_version from the release cache (composer.lock pins it as a dev package)"
                else
                    rm -rf "$proctor_dir"
                    fetch_status=0
                    composer create-project waynestate/proctor "$proctor_dir" "$proctor_version" --no-dev --no-scripts --no-plugins --no-interaction --no-progress --prefer-dist || fetch_status=$?
                    if [ "$fetch_status" -eq 0 ] && [ -f "$proctor_dir/bin/proctor" ]; then
                        proctor_bin="$proctor_dir/bin/proctor"
                        note "proctor $proctor_version fetched into the release cache (composer.lock pins it as a dev package; --no-dev left it out)"
                    else
                        # Leave nothing behind, so the next release retries the fetch.
                        rm -rf "$proctor_dir"
                        if [ "$proctor_mode" = "enforce" ]; then
                            fail "could not fetch proctor $proctor_version (composer create-project exit $fetch_status); set SQUIRE_PROCTOR_BIN or SQUIRE_PROCTOR_FETCH=0"
                        fi
                        warn "could not fetch proctor $proctor_version (composer create-project exit $fetch_status); the release goes on without the gate"
                    fi
                fi
            fi
        fi
    fi
    if [ -z "$proctor_bin" ]; then
        if [ "$proctor_mode" = "enforce" ]; then
            fail "proctor not found (it is a dev dependency, so --no-dev leaves it out); set SQUIRE_PROCTOR_BIN to use it here"
        fi
        note "proctor not found (it is a dev dependency, so --no-dev leaves it out); set SQUIRE_PROCTOR_BIN to use it here"
    else
        # An explicit policy wins. When none is set, the policy CREED ships is used when it is installed; otherwise
        # PROCTOR runs on its own default policy. A missing CREED file never stops the release.
        policy_args=()
        if [ -n "$SQUIRE_PROCTOR_POLICY" ]; then
            policy_args=(--policy "$SQUIRE_PROCTOR_POLICY")
        elif [ -f vendor/waynestate/creed/policy/policy.json ]; then
            policy_args=(--policy vendor/waynestate/creed/policy/policy.json)
        else
            printf '%s\n' 'squire: CREED policy not installed; PROCTOR uses its own default policy'
        fi

        if "$proctor_bin" gate --help >/dev/null 2>&1; then
            # The verdict of every gated release is kept in the record folder; the verdict of the last release that
            # went on is the next baseline, so a failure already live is held and only a new one blocks.
            record_dir="$SQUIRE_PROCTOR_RECORD_DIR"
            mkdir -p "$record_dir"
            [ -f "$record_dir/.gitignore" ] || printf '%s\n' '*' >"$record_dir/.gitignore"
            verdict_file="$record_dir/proctor-gate.json"
            baseline_file="$record_dir/proctor-gate-baseline.json"
            gate_args=(gate --path . ${policy_args[@]+"${policy_args[@]}"} --record "$verdict_file")
            # The php that runs this script is the one serving the app, so by default the gate grades it for the
            # unpatched check; SQUIRE_PHP_RUNTIME names another version or skips the grade.
            case "$SQUIRE_PHP_RUNTIME" in
                auto)
                    php_version="$(php -r 'echo PHP_VERSION;' 2>/dev/null || true)"
                    php_version="${php_version%%[!0-9.]*}"
                    if [[ "$php_version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
                        gate_args+=(--php-runtime "$php_version")
                        note "gate: grading PHP $php_version"
                    else
                        note "gate: could not read the PHP version, runtime not graded"
                    fi
                    ;;
                skip)
                    note "gate: SQUIRE_PHP_RUNTIME=skip, runtime not graded"
                    ;;
                *)
                    if [[ "$SQUIRE_PHP_RUNTIME" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
                        gate_args+=(--php-runtime "$SQUIRE_PHP_RUNTIME")
                        note "gate: grading PHP $SQUIRE_PHP_RUNTIME"
                    else
                        note "gate: SQUIRE_PHP_RUNTIME is not X.Y.Z, runtime not graded"
                    fi
                    ;;
            esac
            if [ -f "$baseline_file" ]; then
                gate_args+=(--baseline "$baseline_file")
                note "baseline: $baseline_file (the verdict of the last release that went on)"
            else
                note "no baseline yet: this is the first gated release, so every failure blocks"
            fi
            proctor_status=0
            "$proctor_bin" "${gate_args[@]}" || proctor_status=$?
            [ -f "$verdict_file" ] && note "verdict recorded in $verdict_file"
            case "$proctor_status" in
                0)
                    note "proctor gate: go"
                    if [ -f "$verdict_file" ]; then cp "$verdict_file" "$baseline_file"; fi
                    ;;
                1)
                    if [ "$proctor_mode" = "enforce" ]; then
                        fail "proctor gate: no-go (exit 1). The release stops before the frontend build and the migrations. Fix the BLOCK lines above, or record a dated override in policy-overrides.json, then re-run"
                    fi
                    warn "proctor gate: no-go (exit 1); the release goes on (report only; set SQUIRE_PROCTOR=enforce to stop it). Fix the BLOCK lines above in CI"
                    # The commit goes live anyway, so its verdict is the baseline the next release is measured against.
                    if [ -f "$verdict_file" ]; then cp "$verdict_file" "$baseline_file"; fi
                    ;;
                *)
                    if [ "$proctor_mode" = "enforce" ]; then
                        fail "proctor gate could not decide (exit $proctor_status)"
                    fi
                    warn "proctor gate could not decide (exit $proctor_status); the release goes on"
                    ;;
            esac
        else
            proctor_version="$("$proctor_bin" --version 2>/dev/null | head -n 1 || true)"
            warn "this PROCTOR (${proctor_version:-version unknown}) has no \`proctor gate\`, so the release runs \`proctor check\` instead, with no ratchet. Update waynestate/proctor to a release that has the gate"
            proctor_status=0
            "$proctor_bin" check --path . ${policy_args[@]+"${policy_args[@]}"} || proctor_status=$?
            case "$proctor_status" in
                0) note "proctor: pass" ;;
                1)
                    if [ "$proctor_mode" = "enforce" ]; then
                        fail "proctor reported failures (exit 1)"
                    fi
                    warn "proctor reported failures (exit 1); the release goes on, fix them in CI"
                    ;;
                *)
                    if [ "$proctor_mode" = "enforce" ]; then
                        fail "proctor itself failed (exit $proctor_status)"
                    fi
                    warn "proctor itself failed (exit $proctor_status); the release goes on"
                    ;;
            esac
        fi
    fi
fi

step "frontend install and build"
if [ "$SQUIRE_NPM" = "skip" ] || [ ! -f package.json ]; then
    note "skipped (no package.json, or SQUIRE_NPM=skip)"
else
    ignore_flag=""
    if [ "$SQUIRE_NPM_IGNORE_SCRIPTS" = "1" ]; then
        ignore_flag="--ignore-scripts"
    fi
    # The escape hatch for a package that needs its install script: name it, and only it runs its scripts.
    # read -a splits on spaces without expanding globs, and each word must look like an npm package name.
    rebuild=()
    read -r -a rebuild_words <<<"$SQUIRE_NPM_REBUILD" || true
    for package in "${rebuild_words[@]}"; do
        case "$package" in
            [!a-z0-9@]* | *[!a-z0-9@/._-]* | *..* | ?*@* | @*/*/* | [!@]*/* | @ | @/* | */)
                fail "SQUIRE_NPM_REBUILD takes package names separated by spaces; got '$package'" ;;
        esac
        rebuild+=("$package")
    done
    if [ -f package-lock.json ]; then
        command -v npm >/dev/null 2>&1 || fail "package-lock.json found but npm is not on PATH"
        npm_version="$(npm --version)"
        printf '%s\n' "$npm_version"
        # min-release-age in .npmrc holds back versions younger than its days when a lock file is written; npm reads it
        # from 11.10 on. npm ci installs the lock exactly either way, so the release itself never picks a new version.
        npm_major="${npm_version%%.*}"
        npm_minor="${npm_version#*.}"
        npm_minor="${npm_minor%%.*}"
        npm_reads_age=0
        case "$npm_major$npm_minor" in
            '' | *[!0-9]*) ;;
            *) npm_reads_age=$((npm_major > 11 || (npm_major == 11 && npm_minor >= 10))) ;;
        esac
        if [ "$npm_reads_age" = "0" ] && [ -f .npmrc ] && grep -q '^min-release-age' .npmrc; then
            note "npm $npm_version ignores min-release-age in .npmrc (npm 11.10 or later reads it); the lock file still decides what installs"
        fi
        # shellcheck disable=SC2086  # the flag is empty or one word
        # --prefer-offline takes the lock file's versions from the cache when they are already there; the audit is
        # Composer's and PROCTOR's job here.
        npm ci --prefer-offline --no-audit --no-fund $ignore_flag
        if [ "${#rebuild[@]}" -gt 0 ]; then
            note "running install scripts for: ${rebuild[*]}"
            npm rebuild --ignore-scripts=false "${rebuild[@]}"
        fi
        run_build=(npm run "$SQUIRE_NPM_BUILD_SCRIPT")
    elif [ -f pnpm-lock.yaml ]; then
        command -v corepack >/dev/null 2>&1 || fail "pnpm-lock.yaml found but corepack is not on PATH"
        # shellcheck disable=SC2086  # the flag is empty or one word
        corepack pnpm install --frozen-lockfile $ignore_flag
        if [ "${#rebuild[@]}" -gt 0 ]; then
            # pnpm 10 also runs a dependency's build only when package.json lists it in pnpm.onlyBuiltDependencies.
            note "running install scripts for: ${rebuild[*]}"
            corepack pnpm rebuild "${rebuild[@]}"
        fi
        run_build=(corepack pnpm run "$SQUIRE_NPM_BUILD_SCRIPT")
    elif [ -f yarn.lock ]; then
        command -v corepack >/dev/null 2>&1 || fail "yarn.lock found but corepack is not on PATH"
        # Two Yarns share the file name. Yarn 2 and later (Berry) write a __metadata: block and need package.json to
        # name them in packageManager, or corepack hands the lock to Yarn 1, which cannot read it. Yarn 1 (Classic) is
        # corepack's default and has no rebuild of named packages, so npm rebuilds those in its node_modules.
        if grep -q '^__metadata:' yarn.lock; then
            grep -q '"packageManager"[[:space:]]*:[[:space:]]*"yarn@' package.json \
                || fail "yarn.lock is from Yarn 2 or later, but package.json has no \"packageManager\": \"yarn@...\" line; add one (corepack use yarn@4) so corepack runs that Yarn"
            yarn_skip=""
            if [ -n "$ignore_flag" ]; then
                yarn_skip="--mode=skip-build"
            fi
            # shellcheck disable=SC2086  # the flag is empty or one word
            corepack yarn install --immutable $yarn_skip
            if [ "${#rebuild[@]}" -gt 0 ]; then
                note "running install scripts for: ${rebuild[*]}"
                corepack yarn rebuild "${rebuild[@]}"
            fi
        else
            # shellcheck disable=SC2086  # the flag is empty or one word
            corepack yarn install --frozen-lockfile --non-interactive $ignore_flag
            if [ "${#rebuild[@]}" -gt 0 ]; then
                command -v npm >/dev/null 2>&1 || fail "SQUIRE_NPM_REBUILD with Yarn 1 needs npm on PATH to rebuild the named packages"
                note "running install scripts for: ${rebuild[*]}"
                npm rebuild --ignore-scripts=false "${rebuild[@]}"
            fi
        fi
        run_build=(corepack yarn run "$SQUIRE_NPM_BUILD_SCRIPT")
    else
        fail "package.json has no package-lock.json, pnpm-lock.yaml or yarn.lock; commit a lock file, or set SQUIRE_NPM=skip if the built assets are committed"
    fi
    if grep -q "\"${SQUIRE_NPM_BUILD_SCRIPT}\"[[:space:]]*:" package.json; then
        "${run_build[@]}"
    else
        note "no \"${SQUIRE_NPM_BUILD_SCRIPT}\" script in package.json; nothing to build"
    fi
fi

if [ "$framework" = "laravel" ]; then
    step "laravel migrate"
    if [ "$SQUIRE_MIGRATE" = "1" ]; then
        if [ "$SQUIRE_MAINTENANCE" = "1" ]; then
            note "taking the site down (php artisan down --retry=60)"
            php artisan down --retry=60
            SQUIRE_MAINTENANCE_DOWN=1
        fi
        if [ "$SQUIRE_BACKUP" = "1" ]; then
            squire_backup_database
        fi
        php artisan migrate --force
        if [ "$SQUIRE_MAINTENANCE" = "1" ]; then
            note "bringing the site back up (php artisan up)"
            php artisan up
            SQUIRE_MAINTENANCE_UP=1
        fi
    else
        note "skipped (SQUIRE_MIGRATE=0)"
    fi

    step "laravel optimize"
    if [ "$SQUIRE_ARTISAN_OPTIMIZE" = "1" ]; then
        # After this the config is cached and .env is no longer read, so env() works only inside config/ (S16).
        php artisan optimize
    else
        note "skipped (SQUIRE_ARTISAN_OPTIMIZE=0)"
    fi

    step "laravel restart long-lived processes"
    if [ "$SQUIRE_ARTISAN_RESTART" = "0" ]; then
        note "skipped (SQUIRE_ARTISAN_RESTART=0)"
    elif php artisan reload --help >/dev/null 2>&1; then
        # A queue worker and a running schedule:work keep the old code in memory until they are told to stop. reload
        # tells them (and any other long-lived services) to exit after their current work, and the supervisor starts
        # them again on the new code.
        restart_status=0
        php artisan reload || restart_status=$?
        if [ "$restart_status" -ne 0 ]; then
            warn "php artisan reload exited $restart_status (report only; the release goes on)"
        fi
    else
        # Older Laravel has no reload: run the two commands it knows, each when its own --help answers.
        found_restart_command=0
        if php artisan queue:restart --help >/dev/null 2>&1; then
            found_restart_command=1
            restart_status=0
            php artisan queue:restart || restart_status=$?
            if [ "$restart_status" -ne 0 ]; then
                warn "php artisan queue:restart exited $restart_status (report only; the release goes on)"
            fi
        fi
        if php artisan schedule:interrupt --help >/dev/null 2>&1; then
            found_restart_command=1
            restart_status=0
            php artisan schedule:interrupt || restart_status=$?
            if [ "$restart_status" -ne 0 ]; then
                warn "php artisan schedule:interrupt exited $restart_status (report only; the release goes on)"
            fi
        fi
        if [ "$found_restart_command" -eq 0 ]; then
            note "this Laravel has no restart commands (no reload, queue:restart or schedule:interrupt); nothing to restart"
        fi
    fi
fi

step "check Oracle (never fails the release)"
if [ -f oracle-check.php ]; then
    # Like the PROCTOR report above, a finding is logged and the release goes on: the check is never a gate.
    php oracle-check.php || true
else
    note "skipped (no oracle-check.php in the app root; the app does not use Oracle)"
fi

step "check opcache (never fails the release)"
# Apache keeps the PHP it compiled. The kit's php.ini checks files again every 2 seconds (SQUIRE_OPCACHE_VALIDATE=1, the
# default wherever code is pulled in place); with 0, for an image that bakes its code in, it never looks at them
# again, so a release that changed files in place is not served until Apache restarts. Say so in the log.
# shellcheck disable=SC2016  # the PHP program is single-quoted on purpose
opcache_state="$(php -r 'if (!extension_loaded("Zend OPcache")) { echo "off"; } elseif (ini_get("opcache.validate_timestamps")) { echo "checks"; } else { echo "frozen"; }' 2>/dev/null || true)"
case "$opcache_state" in
    off) note "opcache is not loaded in this image" ;;
    checks) note "opcache.validate_timestamps=1: the web server sees changed files by itself (within opcache.revalidate_freq seconds)" ;;
    frozen)
        if [ "$SQUIRE_SMOKE" = "1" ]; then
            warn "opcache.validate_timestamps=0: Apache keeps serving the PHP it compiled before this release until it restarts; restart it, or set SQUIRE_OPCACHE_VALIDATE=1 where releases change files in place"
        else
            note "opcache.validate_timestamps=0: fine here, Apache starts after this hook and compiles this release"
        fi
        ;;
    *) note "could not read the opcache settings" ;;
esac

step "smoke test the health endpoint"
if [ "$SQUIRE_SMOKE" != "1" ]; then
    note "skipped (SQUIRE_SMOKE=0; Apache is not running inside the first-release hook)"
else
    smoke_host="${CITADEL_SERVER_NAME:-}"
    attempt=1
    status="000"
    while [ "$attempt" -le "$SQUIRE_SMOKE_RETRIES" ]; do
        status="$(http_status "$SQUIRE_SMOKE_URL" "$smoke_host")"
        note "attempt $attempt of $SQUIRE_SMOKE_RETRIES: $SQUIRE_SMOKE_URL -> HTTP $status"
        if [ "$status" = "200" ]; then
            break
        fi
        attempt=$((attempt + 1))
        if [ "$attempt" -le "$SQUIRE_SMOKE_RETRIES" ]; then
            sleep "$SQUIRE_SMOKE_DELAY"
        fi
    done
    [ "$status" = "200" ] || fail "$SQUIRE_SMOKE_URL answered HTTP $status, expected 200"
fi

echo "[squire] release ok in $(($(date +%s) - SQUIRE_STARTED_AT))s"
