#!/usr/bin/env bash
#
# Updates the development host: this checkout first, then every module submodule on its branch, then the
# dependencies, the caches and the local database.
#
# This repository is where Laraplate is developed and tested. It is not an installation: an application that
# runs Laraplate has the modules in vendor/ and updates with
#     composer update "getlaraplate/*" && php artisan migrate
#
# The host is pulled before the modules because its composer.json and config/ must match them: a module
# checkout newer than the host's files breaks Composer and the boot.

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

die() {
    printf 'Error: %s\n' "$*" >&2
    exit 1
}

if [ -n "$(git status --porcelain --ignore-submodules=all)" ]; then
    die "the host has uncommitted changes. Commit or move them, then run this again. Nothing was updated."
fi
git symbolic-ref --short -q HEAD >/dev/null || die "the host is not on a branch. Check one out, then run this again. Nothing was updated."

echo "Updating the host"
before=$(git describe --tags --abbrev=0 HEAD 2>/dev/null || echo "no tag")
git pull --ff-only || die "git pull of the host failed. Nothing else was updated."
after=$(git describe --tags --abbrev=0 HEAD 2>/dev/null || echo "no tag")
[ "$before" != "$after" ] && echo "from $before to $after"
echo ""

git submodule sync --quiet

# The default branch of submodule $1: its .gitmodules branch, else the remote's HEAD.
module_branch() {
    local branch
    branch=$(git config -f .gitmodules --get "submodule.$1.branch" || true)
    if [ -z "$branch" ]; then
        branch=$(git -C "$1" symbolic-ref --short refs/remotes/origin/HEAD 2>/dev/null | sed 's#^origin/##' || true)
    fi
    printf '%s\n' "$branch"
}

# The list comes on descriptor 3, so a git command that reads its input cannot swallow it.
while read -r -u 3 status path; do
    if [ "${status:0:1}" = "-" ]; then
        echo "Initialising $path"
        git submodule update --init -- "$path"
        pushurl=$(git config -f .gitmodules --get "submodule.$path.pushurl" || true)
        [ -n "$pushurl" ] && git -C "$path" config remote.origin.pushurl "$pushurl"
    fi

    # A module left on a commit (a fresh clone, a submodule update) goes back to its branch, so the pull has one.
    if ! git -C "$path" symbolic-ref -q HEAD >/dev/null; then
        branch=$(module_branch "$path")
        [ -n "$branch" ] || die "$path is not on a branch and has no default branch to switch to."
        git -C "$path" switch --quiet "$branch"
    fi

    echo "Updating $path ($(git -C "$path" symbolic-ref --short HEAD))"
    before=$(git -C "$path" describe --tags --abbrev=0 HEAD 2>/dev/null || echo "no tag")
    git -C "$path" pull --ff-only || die "git pull of $path failed. The modules after it were not updated."
    after=$(git -C "$path" describe --tags --abbrev=0 HEAD 2>/dev/null || echo "no tag")
    [ "$before" != "$after" ] && echo "from $before to $after"
    echo ""
done 3< <(git submodule status | awk '{ print substr($1, 1, 1), $2 }')

# Composer disables plugins for root unless told otherwise, and without the merge plugin the modules'
# requirements fall out of the lock.
if [ "$(id -u)" = "0" ]; then
    export COMPOSER_ALLOW_SUPERUSER=1
fi

read -r -p "Update the dependencies beyond composer.lock and package-lock.json? (y/N): " choice || choice=""

if [[ "$choice" =~ ^[Yy]$ ]]; then
    composer update --ignore-platform-req=ext-oci8
    npm update
else
    composer install --ignore-platform-req=ext-oci8
    npm install
fi

# A cached configuration can name classes that moved, and then artisan cannot boot to clear it. The test suite
# refuses to run with a cached configuration, so the host never keeps one.
rm -f bootstrap/cache/config.php bootstrap/cache/events.php bootstrap/cache/routes-*.php
php artisan optimize:clear

php artisan migrate
php artisan db:seed

if command -v supervisorctl &>/dev/null; then
    supervisorctl reload
    php artisan horizon:restart
fi
