#!/usr/bin/env bash
#
# fresh-app build: a stock Laravel 13 application with Laraplate installed from this checkout.
#
# Usage: scripts/fresh-app/build.sh <target-dir> [--own-user | --existing-db=<sqlite-file>]
#
# Creates the application in <target-dir>, which must not exist yet, adds one Composer path repository per
# Modules/* of this checkout with "symlink": false, so every module is copied into vendor/getlaraplate/ as a
# consumer gets it, requires Core and the seven modules, then runs laraplate:install without interaction.
#
# The database is the one the environment names, as for any Laravel application: DB_CONNECTION, DB_HOST and the
# other DB_* variables win over the .env of the skeleton. On `oracle`, `db2` or `db2_luw` the build also requires
# the driver package the host requires, and copies the connection from Core's config/database.php into the
# application's own file, as the install's notice asks: the module activator opens the default connection before
# Core's configuration is merged.
#
# --own-user                    before the install, gives App\Models\User a cast of its own, publishes
#                               config/auth.php and inserts two users with the same name, as an application that
#                               already has users would.
# --existing-db=<sqlite-file>   installs on a copy of <sqlite-file>, a database the development host migrated
#                               (scripts/fresh-app/host-database.sh makes one): the copy becomes the application's
#                               database/database.sqlite before Laraplate is required. <sqlite-file> is left as it
#                               was, for checks.php to compare with. Needs DB_CONNECTION sqlite and no DB_DATABASE.
#
# Then run: php scripts/fresh-app/checks.php <target-dir> [--own-user | --existing-db=<sqlite-file>]

# The PHP code passed to php -r and tinker is single-quoted on purpose: the shell must not expand its variables.
# shellcheck disable=SC2016

set -euo pipefail

usage() {
    echo "Usage: $0 <target-dir> [--own-user | --existing-db=<sqlite-file>]" >&2
    exit 2
}

[[ $# -ge 1 && $# -le 2 ]] || usage

target=$1
own_user=false
existing_db=''

if [[ $# -eq 2 ]]; then
    case $2 in
        --own-user) own_user=true ;;
        --existing-db=?*) existing_db=${2#--existing-db=} ;;
        *) usage ;;
    esac
fi

if [[ -e $target ]]; then
    echo "$target already exists: give a new directory." >&2
    exit 2
fi

connection=${DB_CONNECTION:-sqlite}

if [[ -n $existing_db ]]; then
    if [[ ! -f $existing_db ]]; then
        echo "No database at $existing_db." >&2
        exit 2
    fi

    if [[ $connection != sqlite || -n ${DB_DATABASE:-} || -n ${DB_URL:-} ]]; then
        echo "--existing-db installs on the application's database/database.sqlite: unset DB_DATABASE and DB_URL, and use DB_CONNECTION=sqlite." >&2
        exit 2
    fi

    existing_db=$(cd "$(dirname "$existing_db")" && pwd)/$(basename "$existing_db")
fi

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
support=$root/scripts/fresh-app/support.php
packages=()

step() {
    printf '\n==> %s\n' "$*"
}

# The version constraint the host's composer.json gives a package, so the application requires what the host tests.
host_constraint() {
    php -r '$require = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)["require"];
        isset($require[$argv[2]]) || exit(1);
        echo $require[$argv[2]];' "$root/composer.json" "$1"
}

step "composer create-project laravel/laravel:^13 $target"
composer create-project --no-interaction --no-progress --prefer-dist 'laravel/laravel:^13' "$target"
cd "$target"

if [[ -n $existing_db ]]; then
    step "The application's database is a copy of $existing_db"
    cp "$existing_db" database/database.sqlite
fi

step "Path repositories, copied into vendor/"
for module in "$root"/Modules/*/; do
    module=${module%/}
    package=$(php -r 'echo json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)["name"];' "$module/composer.json")
    composer config "repositories.${package#getlaraplate/}" \
        "$(php -r 'require $argv[1]; echo FreshApp\path_repository($argv[2]);' "$support" "$module")"
    packages+=("$package:@dev")
    echo "  $package from $module"
done

case $connection in
    oracle)
        step "The Oracle driver the host requires"
        packages+=("yajra/laravel-oci8:$(host_constraint yajra/laravel-oci8)")
        ;;
    db2 | db2_luw)
        step "The Db2 driver fork the host requires, from its Git repository"
        composer config repositories.laravel-db2 \
            "$(php -r 'foreach (json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)["repositories"] ?? [] as $repository) {
                if (str_contains($repository["url"] ?? "", "laravel-db2")) { echo json_encode($repository, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES); exit(0); }
            } exit(1);' "$root/composer.json")"
        packages+=("easi-power/laravel-db2:$(host_constraint easi-power/laravel-db2)")
        ;;
esac

# Core needs php-http/discovery. nwidart/laravel-modules brings wikimedia/composer-merge-plugin, which a consumer
# denies: no plugin code runs. Without a decision on each, a non-interactive require stops.
composer config allow-plugins.php-http/discovery true
composer config allow-plugins.wikimedia/composer-merge-plugin false

if [[ $own_user == true ]]; then
    step "An application with its own User, a published config/auth.php and two users"
    php <<'PHP'
<?php
$file = 'app/Models/User.php';
$source = (string) file_get_contents($file);
$patched = str_replace("'password' => 'hashed',\n", "'password' => 'hashed',\n            'newsletter_opt_in' => 'boolean',\n", $source, $count);

if ($count !== 1) {
    fwrite(STDERR, "The casts() of {$file} no longer looks like the skeleton's.\n");
    exit(1);
}

file_put_contents($file, $patched);
PHP
    php artisan config:publish auth --force --no-interaction
    php artisan tinker --no-interaction --execute '
        $now = now();
        foreach (["ada.one@example.com", "ada.two@example.com"] as $email) {
            DB::table("users")->insert(["name" => "Ada Lovelace", "email" => $email, "password" => Hash::make("secret"), "created_at" => $now, "updated_at" => $now]);
        }
        echo DB::table("users")->count(), " users\n";
    '
fi

step "composer require ${packages[*]}"
composer require --no-interaction --no-progress "${packages[@]}"

case $connection in
    oracle | db2 | db2_luw)
        step "Declare the $connection connection in config/database.php"
        php -r 'require $argv[1]; require $argv[2];
            echo FreshApp\declare_connection($argv[3], $argv[4], $argv[5]) ? "  copied from Core\n" : "  already declared\n";' \
            vendor/autoload.php "$support" config/database.php vendor/getlaraplate/laracore/config/database.php "$connection"
        ;;
esac

step "php artisan laraplate:install"
php artisan laraplate:install --no-interaction --modules=ai,cms,crm,erp,mes,sao,shop --migrate --patch-user

step "Built $target"
