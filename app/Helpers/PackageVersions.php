<?php

namespace App\Helpers;

use App\Models\Package;
use Illuminate\Support\Str;

/**
 * The version lists kept for each package (Package.package_json: [composer name => [version => version data]])
 * and the files they need in public/dist and public/meta.
 */
class PackageVersions
{
    public static function isDev(string $versionKey, array $data = []): bool
    {
        $version = (string) ($data['version'] ?? $versionKey);

        return str_starts_with($version, 'dev-') || str_ends_with($version, '-dev');
    }

    /** The newer build wins: versions in $new replace the same versions in $existing. */
    public static function merge(array $existing, array $new): array
    {
        foreach ($new as $name => $versions) {
            $existing[$name] = array_replace(is_array($existing[$name] ?? null) ? $existing[$name] : [], $versions);
        }

        return $existing;
    }

    /** Keeps the $keep newest tagged versions of each package, and every dev branch. $keep <= 0 keeps all. */
    public static function trim(array $packages, int $keep): array
    {
        if ($keep <= 0) {
            return $packages;
        }
        foreach ($packages as $name => $versions) {
            if (!is_array($versions)) {
                continue;
            }
            $tagged = [];
            $dev = [];
            foreach ($versions as $key => $data) {
                if (self::isDev((string) $key, (array) $data)) {
                    $dev[$key] = $data;
                } else {
                    $tagged[$key] = $data;
                }
            }
            uksort($tagged, function ($a, $b) use ($tagged) {
                $va = (string) ($tagged[$a]['version_normalized'] ?? $tagged[$a]['version'] ?? $a);
                $vb = (string) ($tagged[$b]['version_normalized'] ?? $tagged[$b]['version'] ?? $b);

                return version_compare(ltrim($vb, 'vV'), ltrim($va, 'vV'));
            });
            $packages[$name] = array_slice($tagged, 0, $keep, true) + $dev;
        }

        return $packages;
    }

    public static function keep(): int
    {
        return (int) config('packages.keep_versions', 3);
    }

    /**
     * The files and folders the kept versions use, per composer name:
     * ['dist' => [absolute zip paths], 'meta' => [absolute folder paths]].
     */
    public static function referencedPaths(array $packages, ?string $publicPath = null): array
    {
        $publicPath = rtrim($publicPath ?? public_path(), '/');
        $out = [];
        foreach ($packages as $name => $versions) {
            if (!is_array($versions)) {
                continue;
            }
            $out[$name] = $out[$name] ?? ['dist' => [], 'meta' => []];
            foreach ($versions as $data) {
                $path = parse_url((string) ($data['dist']['url'] ?? ''), PHP_URL_PATH);
                if ($path) {
                    $out[$name]['dist'][] = $publicPath . '/' . ltrim($path, '/');
                }
                if (isset($data['name'], $data['version'])) {
                    // As RepositoryMediaProcessHelper names them: meta/<slug of the name>/<slug of the version>
                    $out[$name]['meta'][] = $publicPath . '/meta/' . Str::slug(str_replace('/', '-', $data['name']), '-')
                        . '/' . Str::slug($data['version'], '-');
                }
            }
        }

        return $out;
    }

    /**
     * Deletes the files in public/dist/<name>/ and the folders in public/meta/<slug>/ that no kept version of these
     * packages uses. Every Package row with the same composer name counts (teams can share a package).
     * A package is skipped when none of the files its versions point to exist: the URLs do not match the disk
     * then, and deleting would remove everything.
     *
     * $packageJsons: the decoded package_json of every Package row to go by; read from the database when null.
     *
     * @return array list of deleted (or, with $dryRun, deletable) paths, and 'bytes'
     */
    public static function prune(array $names, bool $dryRun = false, ?callable $log = null, ?array $packageJsons = null): array
    {
        if ($packageJsons === null) {
            $packageJsons = [];
            foreach (Package::whereNotNull('package_json')->get(['id', 'package_json']) as $row) {
                $packageJsons[$row->id] = json_decode((string) $row->package_json, true);
            }
        }
        $log = $log ?: function ($line) {};
        $publicPath = rtrim(public_path(), '/');
        $deleted = [];
        $bytes = 0;

        foreach (array_unique($names) as $name) {
            if (!is_string($name) || !preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $name)) {
                continue;
            }
            $keepDist = [];
            $keepMeta = [];
            foreach ($packageJsons as $json) {
                if (!is_array($json) || !isset($json[$name])) {
                    continue;
                }
                $paths = self::referencedPaths([$name => $json[$name]], $publicPath)[$name];
                $keepDist = array_merge($keepDist, $paths['dist']);
                $keepMeta = array_merge($keepMeta, $paths['meta']);
            }
            $keepDist = array_flip($keepDist);
            $keepMeta = array_flip($keepMeta);

            $existing = array_filter(array_keys($keepDist), 'is_file');
            if (empty($existing)) {
                $log("skip {$name}: none of its kept versions' files are on disk");
                continue;
            }

            $distDir = $publicPath . '/dist/' . $name;
            foreach (is_dir($distDir) ? (glob($distDir . '/*') ?: []) : [] as $file) {
                if (is_file($file) && !isset($keepDist[$file])) {
                    $bytes += (int) @filesize($file);
                    $deleted[] = $file;
                    $log(($dryRun ? 'would delete ' : 'delete ') . $file);
                    if (!$dryRun) {
                        @unlink($file);
                    }
                }
            }

            $metaDir = $publicPath . '/meta/' . Str::slug(str_replace('/', '-', $name), '-');
            if (!empty($keepMeta)) {
                foreach (is_dir($metaDir) ? (glob($metaDir . '/*', GLOB_ONLYDIR) ?: []) : [] as $folder) {
                    if (!isset($keepMeta[$folder])) {
                        $size = (int) trim((string) @shell_exec('du -sb ' . escapeshellarg($folder) . ' 2>/dev/null | cut -f1'));
                        $bytes += $size;
                        $deleted[] = $folder;
                        $log(($dryRun ? 'would delete ' : 'delete ') . $folder);
                        if (!$dryRun) {
                            shell_exec('rm -rf ' . escapeshellarg($folder));
                        }
                    }
                }
            }
        }

        return ['paths' => $deleted, 'bytes' => $bytes];
    }
}
