#!/usr/bin/env bash
#
# fresh-app host database: a database the development host has migrated and seeded, for an install on an existing
# database.
#
# Usage: scripts/fresh-app/host-database.sh <snapshot-file>
#
# Works on the database the environment names, as the host would: DB_CONNECTION, DB_HOST, DB_DATABASE and the
# other DB_* variables. On sqlite DB_DATABASE must name the file, which is created when missing, so the run never
# writes the checkout's own database/database.sqlite. The checkout needs `composer install` and an APP_KEY.
#
#  1. php artisan migrate --force and db:seed --force, as a live host is set up.
#  2. What a live database holds and an install from scratch never writes: two users with the same name, created
#     through the application's User model so the users observer gives each its username; a modules row `Acme`
#     for a module of the application's own, on and with a url; a url on the CMS row; SAO and Shop switched off,
#     as from the backoffice.
#  3. The snapshot of the database, written to <snapshot-file> (scripts/fresh-app/snapshot.php).
#
# Then build an application on the same database, with only some modules, and compare:
#   scripts/fresh-app/build.sh <target-dir> --modules=cms,sao
#   php scripts/fresh-app/checks.php <target-dir> --all --existing-db=<snapshot-file> --modules=cms,sao

# The PHP code passed to tinker is single-quoted on purpose: the shell must not expand its variables.
# shellcheck disable=SC2016

set -euo pipefail

[[ $# -eq 1 ]] || { echo "Usage: $0 <snapshot-file>" >&2; exit 2; }

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
snapshot=$1

if [[ -e $root/bootstrap/cache/config.php ]]; then
    echo "$root/bootstrap/cache/config.php exists: a cached configuration ignores the database the environment names. Run php artisan config:clear first." >&2
    exit 2
fi

if [[ ${DB_CONNECTION:-} == '' ]]; then
    echo "DB_CONNECTION is not set: name the database to migrate in the environment." >&2
    exit 2
fi

if [[ $DB_CONNECTION == sqlite ]]; then
    if [[ ${DB_DATABASE:-} == '' || ${DB_DATABASE:-} == ':memory:' ]]; then
        echo "On sqlite DB_DATABASE must name the database file." >&2
        exit 2
    fi

    mkdir -p "$(dirname "$DB_DATABASE")"
    touch "$DB_DATABASE"
fi

mkdir -p "$(dirname "$snapshot")"
snapshot=$(cd "$(dirname "$snapshot")" && pwd)/$(basename "$snapshot")

cd "$root"

printf '\n==> php artisan migrate --force on %s\n' "$DB_CONNECTION"
php artisan migrate --force --no-interaction

printf '\n==> php artisan db:seed --force\n'
php artisan db:seed --force --no-interaction

printf '\n==> Two users named Grace Hopper, a modules row of the application, a url, two modules off\n'
php artisan tinker --no-interaction --execute '
    foreach (["grace.one@example.com", "grace.two@example.com"] as $email) {
        $user = App\Models\User::query()->create(["name" => "Grace Hopper", "email" => $email, "password" => "secret"]);
        echo $user->email, " => ", $user->username, "\n";
    }

    $modules = DB::table("core_modules");
    $now = now();
    $modules->clone()->insert(["name" => "Acme", "is_active" => true, "url" => "https://acme.example.com", "created_at" => $now, "updated_at" => $now]);
    $modules->clone()->where("name", "CMS")->update(["url" => "https://cms.example.com", "updated_at" => $now]);
    $modules->clone()->whereIn("name", ["SAO", "Shop"])->update(["is_active" => false, "updated_at" => $now]);

    foreach ($modules->clone()->orderBy("name")->get() as $row) {
        echo "  ", $row->name, " ", $row->is_active ? "on" : "off", " ", $row->url ?? "-", "\n";
    }
'

printf '\n==> Snapshot of the database\n'
php scripts/fresh-app/snapshot.php "$root" "$snapshot"
