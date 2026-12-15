<?php

namespace App\Jobs;


use App\Helpers\PackageManagerGitWorker;
use App\Helpers\SatisHelper;
use App\SatisPackageBuilder;
use CzProject\GitPhp\Git;
use CzProject\GitPhp\Helpers;

use App\Models\Credential;
use App\Models\Package;
use App\Helpers\RepositoryPathHelper;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ProcessPackageSatis implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 320 * 6;

    /**
     * Indicate if the job should be marked as failed on timeout.
     *
     * @var bool
     */
    public $failOnTimeout = false;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 100;

    /**
     * The maximum number of unhandled exceptions to allow before failing.
     *
     * @var int
     */
    public $maxExceptions = 6;

    /**
     * The number of seconds after which the job will no longer stay unique.
     *
     * @var int
     */
    public $uniqueFor = 60;

    /**
     * @var int
     */
    public $packageId;

    /**
     * @var string
     */
    public $packageName;

    /**
     * The git ref to build alone, e.g. refs/tags/1.2.3 or refs/heads/main (from a webhook). Null builds every
     * branch and tag of the repository.
     *
     * @var string|null
     */
    public $ref;

    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($packageId, $packageName, $ref = null)
    {
        $this->packageId = $packageId;
        $this->packageName = $packageName;
        $this->ref = $ref ?: null;
    }

    /**
     * @return string
     */
    public function uniqueId()
    {
        return 'proc-pack-satis-' . $this->packageId . ($this->ref ? '-' . $this->ref : '');
    }

    /**
     * The Composer constraint that selects only $this->ref in satis ("require"), or null to build everything.
     */
    public function refConstraint(): ?string
    {
        if (!$this->ref || !preg_match('~^refs/(tags|heads)/(.+)$~', $this->ref, $m)) {
            return null;
        }
        $name = $m[2];
        if ($m[1] === 'tags') {
            // Only tags Composer reads as versions (1.2.3, v1.2.3, 1.2.3-beta1); other tags build nothing anyway.
            return preg_match('~^v?\d+(\.\d+){0,3}(-?(alpha|beta|rc|patch|pl|p)\.?\d*)?$~i', $name) ? $name : null;
        }
        // Branches that look like versions (1.x, 2.0) are named <branch>-dev / <branch>.x-dev by Composer: build all.
        if (preg_match('~^v?\d+(\.(\d+|x))*$~i', $name)) {
            return null;
        }

        return 'dev-' . $name;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        $packageModel = Package::where('id', $this->packageId)
            ->with('credential')
            ->first();

        if ($packageModel->clone_status == Package::CLONE_STATUS_RUNNING && $this->ref && $this->job) {
            // A build of this package runs: build this ref after it instead of dropping it.
            $this->release(60);
            return;
        }

        if ($packageModel->clone_status == Package::CLONE_STATUS_RUNNING) {
            // job already running
            $packageModel->clone_log = "Already running.";
            $packageModel->save();
            return [
                'status' => 'error',
                'message' => 'Already running.'
            ];
        }

        $packageModel->clone_log = "Job is started." . ($this->ref ? ' Ref: ' . $this->ref : '');
        $packageModel->clone_status = Package::CLONE_STATUS_RUNNING;
        $packageModel->save();

      //  $isPrivateRepository = SatisHelper::checkRepositoryIsPrivate($packageModel->repository_url);
        $isPrivateRepository = true;


        $satisContent = [
            'name' => 'microweber/packages',
            'homepage' => 'https://example.com',
            'repositories' => [
                [
                    'type' => 'git',
                    'url' => $packageModel->repository_url,
                ]
            ],
            'require-all' => false,
            "archive" => [
                "directory" => "dist",
                "format" => "zip",
                "skip-dev" => false,
                //"checksum"=> false
            ],
            "config" => [
                "process-timeout" => 6000,
                "disable-tls" => true,
            ]
        ];

        $preferredInstall = 'dist';
        if ($isPrivateRepository) {
            $preferredInstall = 'source';
        }
        $satisContent['config']['properties'] = [
            "preferred-install" => [
                "*" => $preferredInstall
            ],
        ];


        if ($isPrivateRepository) {
            if ($packageModel->credential !== null) {
                if ($packageModel->credential->authentication_type == Credential::TYPE_GITLAB_TOKEN) {
                    if (isset($packageModel->credential->authentication_data['accessToken'])) {
                        $satisContent['config']['gitlab-oauth'] = [
                            $packageModel->credential->domain => $packageModel->credential->authentication_data['accessToken']
                        ];
                    }
                }
                if ($packageModel->credential->authentication_type == Credential::TYPE_GITHUB_OAUTH) {
                    if (isset($packageModel->credential->authentication_data['accessToken'])) {
                        $satisContent['config']['github-oauth'] = [
                            $packageModel->credential->domain => $packageModel->credential->authentication_data['accessToken']
                        ];
                    }
                }
            }
        }

        // Only the pushed ref: satis builds just the versions "require" names (the others stay as they are).
        $constraint = $this->refConstraint();
        if ($constraint && $packageModel->name && str_contains($packageModel->name, '/')) {
            $satisContent['require-all'] = false;
            $satisContent['require'] = [$packageModel->name => $constraint];
        }

        // Satis json
        $satisJson = json_encode($satisContent, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        $saitsRepositoryPath = RepositoryPathHelper::getRepositoriesSatisPath($packageModel->id);
        $satisFile = $saitsRepositoryPath . 'satis.json';
        file_put_contents($satisFile, $satisJson);
         try {
            $status = SatisPackageBuilder::build($satisFile);
        } catch (\Exception $e) {

            $packageModel->clone_log = $e->getMessage();
            $packageModel->clone_status = Package::CLONE_STATUS_FAILED;
            $packageModel->save();

            return false;
        }

        $packageJsonContent = file_get_contents($status['output_path'] . DIRECTORY_SEPARATOR . 'packages.json');
        $packageJsonContent = json_decode($packageJsonContent, true);

        if (empty($packageJsonContent)) {

            $packageModel->clone_log = 'Failed to open package json content';
            $packageModel->clone_status = Package::CLONE_STATUS_FAILED;
            $packageModel->save();

            throw new \Exception('Can\'t open package json content');
        }

        $packageModel->debug_count = $packageModel->debug_count + 1;

        /* if (!empty($lastVersionMetaData)) {
             foreach ($lastVersionMetaData as $metaData=>$metaDataValue) {
                 $packageModel->$metaData = $metaDataValue;
             }
         }*/

        // package_json is merged with the versions built before and trimmed in ProcessPackageSatisRsync.
        $packageModel->clone_log = 'Done!' . ($this->ref ? ' Ref: ' . $this->ref : '');
        $packageModel->clone_status = Package::CLONE_STATUS_SUCCESS;
        $packageModel->save();

//        // Maker rsync on another job
        $rsync = new ProcessPackageSatisRsync([
            'packageId' => $packageModel->id,
            'packageName' => $packageModel->name,
            'satisRepositoryOutputPath' => $status['output_path']
        ]);
        $rsync->handle();

    }

     public function failed($error)
     {
         $packageModel = Package::where('id', $this->packageId)->first();
         $packageModel->clone_log = $error->getMessage();
         $packageModel->clone_status = Package::CLONE_STATUS_FAILED;
         $packageModel->save();
     }
}
