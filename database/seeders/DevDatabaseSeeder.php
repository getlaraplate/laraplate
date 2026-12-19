<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;

final class DevDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach ($this->seederClasses() as $seeder_class) {
            $this->call($seeder_class);
        }
    }

    /**
     * The Dev*.php seeders of every module, in module priority order, that exist as classes, named under the
     * namespace root each module declares.
     *
     * @return list<string>
     */
    public function seederClasses(): array
    {
        $classes = [];
        $resolver = resolve(IModuleNamespaceResolver::class);

        foreach (modules(prioritySort: true) as $module) {
            $seeder_relative_path = config('modules.paths.generator.seeder.path');
            $seeders_path = module_path(
                $module,
                is_string($seeder_relative_path) ? $seeder_relative_path : 'database/seeders',
            );
            $seeders = glob("{$seeders_path}/Dev*.php") ?: [];

            foreach ($seeders as $seeder) {
                $basename = basename($seeder, '.php');
                $seeder_class = $resolver->classIn($module, 'Database\\Seeders\\' . $basename);

                if (! class_exists($seeder_class)) {
                    continue;
                }

                $classes[] = $seeder_class;
            }
        }

        return $classes;
    }
}
