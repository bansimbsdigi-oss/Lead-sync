#!/usr/bin/env bash
#
# Lead Sync: update the app on the server (run over SSH from the app folder).
#
#   bash deploy.sh              pull the latest code and update
#   bash deploy.sh --no-pull    update with the code that is already here
#                               (after uploading files, or to go back: see below)
#
# Going back to the previous version (printed at the start of every deploy):
#   git reset --hard <previous commit> && bash deploy.sh --no-pull
# New database columns stay; older code ignores them.
#
# On Hostinger the `php` command can be a different version than the website
# uses. If `php -v` is not 8.4.1+, run e.g.:  PHP=/opt/alt/php84/usr/bin/php bash deploy.sh
# Composer is found on the PATH, or set COMPOSER_BIN=/path/to/composer.phar
#
# No maintenance mode on purpose: "artisan down" answers webhooks with 503,
# and landing page tools may not retry, so leads would be lost.

set -euo pipefail
cd "$(dirname "$0")"

PHP="${PHP:-php}"
PULL=1
[ "${1:-}" = "--no-pull" ] && PULL=0
STEP="checking Composer and PHP"
# Not called COMPOSER: Composer itself reads that variable as the name of composer.json.
COMPOSER_BIN="${COMPOSER_BIN:-$(command -v composer || true)}"

if [ -z "$COMPOSER_BIN" ] || [ ! -f "$COMPOSER_BIN" ]; then
    echo "Composer not found. Install it, or run: COMPOSER_BIN=/path/to/composer.phar bash deploy.sh" >&2
    exit 1
fi

# Run Composer with the chosen PHP. A shell-script wrapper (some hosts) can't be
# given to PHP, so it is run as it is.
composer_run() {
    if head -n 1 "$COMPOSER_BIN" | grep -qE '^#!.*(sh|bash)$'; then
        "$COMPOSER_BIN" "$@"
    else
        "$PHP" "$COMPOSER_BIN" "$@"
    fi
}

echo "==> PHP: $($PHP -r 'echo PHP_VERSION;')"

# The installed packages need PHP 8.4.1+. Stop before touching anything.
if ! $PHP -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);'; then
    echo "PHP 8.4.1 or newer is needed. Run e.g.: PHP=/opt/alt/php84/usr/bin/php bash deploy.sh" >&2
    exit 1
fi

PREVIOUS=""

# If anything fails, say where and how to go back. An EXIT trap, so failures
# inside functions (composer_run) reach it too. Nothing is undone automatically
# after the database has been touched.
FINISHED=0
on_exit() {
    [ "$FINISHED" = 1 ] && return
    echo "" >&2
    echo "!! DEPLOY FAILED at step: $STEP" >&2
    if [ -n "$PREVIOUS" ]; then
        echo "!! Previous version: $PREVIOUS" >&2
        echo "!! To go back to it: git reset --hard $PREVIOUS && bash deploy.sh --no-pull" >&2
    fi
}
trap on_exit EXIT

if [ -d .git ]; then
    STEP="reading the current version"
    PREVIOUS="$(git rev-parse HEAD)"
    echo "==> Current version: $PREVIOUS (to go back: git reset --hard $PREVIOUS && bash deploy.sh --no-pull)"
fi

if [ -d .git ] && [ "$PULL" = 1 ]; then
    STEP="pulling the latest code"
    echo "==> Pulling the latest code"
    git pull --ff-only

    # Before anything is installed: can this server run the new version?
    # If not, put the old code back (nothing else has changed yet).
    STEP="checking PHP and its extensions"
    if ! composer_run check-platform-reqs --no-dev --lock >/dev/null 2>&1; then
        composer_run check-platform-reqs --no-dev --lock || true
        echo "!! This server's PHP is missing something the new version needs (see above). Going back to $PREVIOUS." >&2
        git reset --hard "$PREVIOUS"
        FINISHED=1 # already put back, so no failure message
        exit 1
    fi
fi

# The new code is in place now: it must not run with the old cached settings and
# routes while the steps below run. (Deleted as files, so it works even before the
# new packages are installed. "optimize:clear" would also empty the app's cache.)
STEP="clearing old cached settings"
rm -f bootstrap/cache/config.php bootstrap/cache/routes-*.php bootstrap/cache/events.php
rm -rf bootstrap/cache/filament

STEP="installing PHP packages"
echo "==> Installing PHP packages"
composer_run install --no-dev --optimize-autoloader --no-interaction --no-progress

STEP="updating the database"
echo "==> Updating the database"
$PHP artisan migrate --force

STEP="caching config, routes, views and the admin panel"
echo "==> Caching config, routes, views and the admin panel"
$PHP artisan optimize
$PHP artisan filament:optimize

STEP="restarting queue workers"
echo "==> Telling queue workers to restart with the new code"
$PHP artisan queue:restart

STEP="checking the setup"
echo "==> Checking the setup"
if ! $PHP artisan leadsync:check; then
    echo "" >&2
    echo "Deployed, but the setup check found problems (see above). The new code is live; fix the listed items." >&2
    FINISHED=1 # every step worked: no go-back advice
    exit 1
fi
FINISHED=1
echo "==> Done."
