<?php

namespace App\Jobs;

use App\Helpers\PackageVersions;
use App\Helpers\RepositoryMediaProcessHelper;
use App\Helpers\SatisHelper;
use App\Models\Credential;
use App\Models\Package;
use App\Helpers\RepositoryPathHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Symplify\GitWrapper\GitWrapper;

class ProcessPackageSatisRsync implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $packageId;
    public $packageName;
    public $satisRepositoryOutputPath;
    public $packageBuildZip;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($params)
    {
        $this->packageId = $params['packageId'];
        $this->packageName = $params['packageName'];
        $this->satisRepositoryOutputPath = $params['satisRepositoryOutputPath'];

        if (isset($params['packageBuildZip'])) {
            $this->packageBuildZip = $params['packageBuildZip'];
        }
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $packageModel = Package::where('id', $this->packageId)->first();

        if ($this->packageBuildZip) {

            $zip = new \ZipArchive();
            if ($zip->open($this->packageBuildZip) === TRUE) {
                $zip->extractTo($this->satisRepositoryOutputPath);
                $zip->close();
            } else {
                $packageModel->clone_log = "Can't open the build zip file.";
                $packageModel->clone_status = Package::CLONE_STATUS_FAILED;
                return $packageModel->save();
            }
        }

        $outputPublicDist = public_path() . '/dist/';
        if (!is_dir($outputPublicDist)) {
            mkdir($outputPublicDist, 0755, true);
        }

        $outputPublicMeta = public_path() . '/meta/';
        if (!is_dir($outputPublicMeta)) {
            mkdir($outputPublicMeta, 0755, true);
        }

        $packageJson = file_get_contents($this->satisRepositoryOutputPath.'/packages.json');
        $packageJson = json_decode($packageJson, true);
        $built = (is_array($packageJson) && is_array($packageJson['packages'] ?? null)) ? $packageJson['packages'] : [];

        // A build may hold only the pushed tag: merge it into the versions built before, then keep the newest
        // PACKAGE_KEEP_VERSIONS tagged versions (and the dev branches).
        $existing = json_decode((string) $packageModel->package_json, true);
        $packageJson['packages'] = PackageVersions::trim(
            PackageVersions::merge(is_array($existing) ? $existing : [], $built),
            PackageVersions::keep()
        );
        $this->dropUnkeptOutput($packageJson['packages']);

        $latestVersion = SatisHelper::getLatestVersionFromPackage($packageJson['packages']);
        $latestVersionMetaData = SatisHelper::getMetaDataFromPackageVersion($latestVersion);

        if (!empty($latestVersionMetaData)) {
            foreach ($latestVersionMetaData as $metaData=>$metaDataValue) {
                $packageModel->$metaData = $metaDataValue;
            }
        }

        $packageModel->package_json = json_encode($packageJson['packages'],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);

        shell_exec("rsync -a ".$this->satisRepositoryOutputPath."/dist/ $outputPublicDist");
        shell_exec("rsync -a ".$this->satisRepositoryOutputPath."/meta/ $outputPublicMeta");

        rmdir_recursive($this->satisRepositoryOutputPath, false);
        if ($this->packageBuildZip) {
            @unlink($this->packageBuildZip);
        }

    //    $packageModel->debug_count = $packageModel->debug_count + 1;
        $packageModel->clone_status = Package::CLONE_STATUS_SUCCESS;
        $packageModel->is_cloned = 1;
        $packageModel->save();

        // Remove the versions no longer kept from public/dist and public/meta.
        PackageVersions::prune(array_keys($packageJson['packages']), false, function ($line) {
            Log::info('[package-versions] ' . $line);
        });
    }

    /** Deletes the built zips and meta folders of versions that are not kept, so they are never copied to public. */
    protected function dropUnkeptOutput(array $packages)
    {
        $output = rtrim($this->satisRepositoryOutputPath, '/');
        $keep = ['dist' => [], 'meta' => []];
        foreach (PackageVersions::referencedPaths($packages, $output) as $paths) {
            $keep['dist'] = array_merge($keep['dist'], $paths['dist']);
            $keep['meta'] = array_merge($keep['meta'], $paths['meta']);
        }
        $keepDist = array_flip($keep['dist']);
        $keepMeta = array_flip($keep['meta']);

        if (is_dir($output . '/dist')) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($output . '/dist', \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if ($file->isFile() && !isset($keepDist[$file->getPathname()])) {
                    @unlink($file->getPathname());
                }
            }
        }
        if (!empty($keepMeta)) {
            foreach (glob($output . '/meta/*/*', GLOB_ONLYDIR) ?: [] as $folder) {
                if (!isset($keepMeta[$folder])) {
                    rmdir_recursive($folder, false);
                }
            }
        }
    }

   /* public function failed($error)
    {
        $packageModel = Package::where('id', $this->packageId)->first();

        $packageModel->clone_log = $error->getMessage();
        $packageModel->clone_status = Package::CLONE_STATUS_FAILED;
        $packageModel->is_cloned = 0;
        $packageModel->save();
    }*/
}
