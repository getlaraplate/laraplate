#!/usr/bin/env bash
#
# fresh-app build: a stock Laravel 13 application with Laraplate installed from this checkout.
#
# Usage: scripts/fresh-app/build.sh <target-dir> [--own-user]
#
# Creates the application in <target-dir>, which must not exist yet, adds one Composer path repository per
# Modules/* of this checkout with "symlink": false, so every module is copied into vendor/getlaraplate/ as a
# consumer gets it, requires Core and the seven modules, then runs laraplate:install without interaction.
#
# --own-user  before the install, gives App\Models\User a cast of its own, publishes config/auth.php and inserts
#             two users with the same name, as an application that already has users would.
#
# Then run: php scripts/fresh-app/checks.php <target-dir> [--own-user]

set -euo pipefail

usage() {
    echo "Usage: $0 <target-dir> [--own-user]" >&2
    exit 2
}

[[ $# -ge 1 && $# -le 2 ]] || usage

target=$1
own_user=false

if [[ $# -eq 2 ]]; then
    [[ $2 == --own-user ]] || usage
    own_user=true
fi

if [[ -e $target ]]; then
    echo "$target already exists: give a new directory." >&2
    exit 2
fi

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
packages=()

step() {
    printf '\n==> %s\n' "$*"
}

step "composer create-project laravel/laravel:^13 $target"
composer create-project --no-interaction --no-progress --prefer-dist 'laravel/laravel:^13' "$target"
cd "$target"

step "Path repositories, copied into vendor/"
for module in "$root"/Modules/*/; do
    module=${module%/}
    package=$(php -r 'echo json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR)["name"];' "$module/composer.json")
    composer config "repositories.${package#getlaraplate/}" \
        "{\"type\": \"path\", \"url\": \"$module\", \"options\": {\"symlink\": false}}"
    packages+=("$package:@dev")
    echo "  $package from $module"
done

# Core needs php-http/discovery; nwidart/laravel-modules brings wikimedia/composer-merge-plugin, which stays inert
# without an extra.merge-plugin section. Without a decision on each, a non-interactive require stops.
composer config allow-plugins.php-http/discovery true
composer config allow-plugins.wikimedia/composer-merge-plugin true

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

step "php artisan laraplate:install"
php artisan laraplate:install --no-interaction --modules=ai,cms,crm,erp,mes,sao,shop --migrate --patch-user

step "Built $target"
