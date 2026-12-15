<?php

namespace App\Console\Commands;

use App\Helpers\PackageVersions;
use App\Models\Package;
use Illuminate\Console\Command;

class DeleteOldPackageFiles extends Command
{
    protected $signature = 'package-builder:delete-old-package-files
                            {--keep= : tagged versions to keep per package (default: PACKAGE_KEEP_VERSIONS)}
                            {--dry-run : only list what would be removed}';

    protected $description = 'Keep only the newest N versions of each package: trims packages.json and deletes the other versions\' files in public/dist and public/meta';

    public function handle()
    {
        $keep = $this->option('keep') !== null ? (int) $this->option('keep') : PackageVersions::keep();
        $dryRun = (bool) $this->option('dry-run');
        if ($keep <= 0) {
            $this->info('Keeping every version (keep = 0): nothing to do.');
            return 0;
        }
        $this->info(($dryRun ? '[dry run] ' : '') . "Keeping the newest {$keep} tagged versions of each package (and its dev branches).");

        $names = [];
        $trimmedJsons = [];
        $trimmedVersions = 0;
        foreach (Package::whereNotNull('package_json')->get() as $package) {
            $json = json_decode((string) $package->package_json, true);
            if (!is_array($json) || empty($json)) {
                continue;
            }
            $trimmed = PackageVersions::trim($json, $keep);
            $trimmedJsons[$package->id] = $trimmed;
            foreach ($json as $name => $versions) {
                $names[] = $name;
                $removed = array_diff(array_keys((array) $versions), array_keys((array) ($trimmed[$name] ?? [])));
                if ($removed) {
                    $trimmedVersions += count($removed);
                    $this->line("{$name} (package #{$package->id}): drop " . implode(', ', $removed));
                }
            }
            if (!$dryRun && $trimmed !== $json) {
                $package->package_json = json_encode($trimmed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                $package->save();
            }
        }

        $result = PackageVersions::prune($names, $dryRun, function ($line) {
            $this->line($line);
        }, $trimmedJsons);

        $this->info(sprintf('%s%d versions dropped from packages.json, %d files/folders %s, %.1f GB.',
            $dryRun ? '[dry run] ' : '', $trimmedVersions, count($result['paths']), $dryRun ? 'to delete' : 'deleted',
            $result['bytes'] / 1024 / 1024 / 1024));

        return 0;
    }
}
