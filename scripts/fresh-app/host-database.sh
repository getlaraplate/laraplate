#!/usr/bin/env bash
#
# fresh-app host database: a SQLite database the development host has migrated, for build.sh --existing-db.
#
# Usage: scripts/fresh-app/host-database.sh <sqlite-file>
#
# Runs `php artisan migrate --force` of this checkout on <sqlite-file>, which must not exist yet, then creates two
# users with the same name through the application's User model, so that each gets its username from the users
# observer as on a live host. The checkout needs `composer install` and an APP_KEY. The other settings come from the
# environment; the database settings are forced here, so the run never reaches the database of .env.
#
# Then run: scripts/fresh-app/build.sh <target-dir> --existing-db=<sqlite-file>

# The PHP code passed to php -r and tinker is single-quoted on purpose: the shell must not expand its variables.
# shellcheck disable=SC2016

set -euo pipefail

[[ $# -eq 1 ]] || { echo "Usage: $0 <sqlite-file>" >&2; exit 2; }

if [[ -e $1 ]]; then
    echo "$1 already exists: give a new file." >&2
    exit 2
fi

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)

if [[ -e $root/bootstrap/cache/config.php ]]; then
    echo "$root/bootstrap/cache/config.php exists: a cached configuration ignores the database set here. Run php artisan config:clear first." >&2
    exit 2
fi

mkdir -p "$(dirname "$1")"
database=$(cd "$(dirname "$1")" && pwd)/$(basename "$1")
touch "$database"

export DB_CONNECTION=sqlite DB_DATABASE=$database DB_URL=

cd "$root"

printf '\n==> php artisan migrate --force on %s\n' "$database"
php artisan migrate --force --no-interaction

printf '\n==> Two users named Grace Hopper\n'
php artisan tinker --no-interaction --execute '
    foreach (["grace.one@example.com", "grace.two@example.com"] as $email) {
        $user = App\Models\User::query()->create(["name" => "Grace Hopper", "email" => $email, "password" => "secret"]);
        echo $user->email, " => ", $user->username, "\n";
    }
'
