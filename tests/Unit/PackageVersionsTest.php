<?php

namespace Tests\Unit;

use App\Helpers\PackageVersions;
use App\Http\Controllers\WebhookController;
use App\Jobs\ProcessPackageSatis;
use Tests\TestCase;

class PackageVersionsTest extends TestCase
{
    private function v($name, $version, $zip = null)
    {
        return ['name' => $name, 'version' => $version, 'dist' => ['url' => "https://example.com/dist/{$name}/" . ($zip ?: str_replace('/', '-', $name) . "-{$version}-abc.zip")]];
    }

    public function test_trim_keeps_newest_tagged_versions_and_dev_branches()
    {
        $n = 'microweber-templates/big';
        $packages = [$n => [
            '1.9' => $this->v($n, '1.9'), '1.10' => $this->v($n, '1.10'), '2.0' => $this->v($n, '2.0'),
            'v1.2' => $this->v($n, 'v1.2'), 'dev-master' => $this->v($n, 'dev-master'), '3.x-dev' => $this->v($n, '3.x-dev'),
        ]];
        $kept = PackageVersions::trim($packages, 3);
        $this->assertEqualsCanonicalizing(['2.0', '1.10', '1.9', 'dev-master', '3.x-dev'], array_keys($kept[$n]));
        $this->assertSame($packages, PackageVersions::trim($packages, 0));
    }

    public function test_merge_adds_and_replaces_versions()
    {
        $n = 'a/b';
        $merged = PackageVersions::merge([$n => ['1.0' => $this->v($n, '1.0'), '1.1' => $this->v($n, '1.1', 'old.zip')]],
            [$n => ['1.1' => $this->v($n, '1.1', 'new.zip'), '1.2' => $this->v($n, '1.2')]]);
        $this->assertSame(['1.0', '1.1', '1.2'], array_keys($merged[$n]));
        $this->assertStringEndsWith('new.zip', $merged[$n]['1.1']['dist']['url']);
        $this->assertSame([$n => ['1.0' => $this->v($n, '1.0')]], PackageVersions::merge([$n => ['1.0' => $this->v($n, '1.0')]], []));
    }

    public function test_referenced_paths_match_the_disk_layout()
    {
        $paths = PackageVersions::referencedPaths(['a/b' => ['12.6' => $this->v('a/b', '12.6', 'a-b-12.6-0ea9ef.zip')]], '/srv/public');
        $this->assertSame(['/srv/public/dist/a/b/a-b-12.6-0ea9ef.zip'], $paths['a/b']['dist']);
        $this->assertSame(['/srv/public/meta/a-b/126'], $paths['a/b']['meta']);
    }

    public function test_webhook_builds_only_tags()
    {
        config(['packages.build_branches' => []]);
        $this->assertSame('refs/tags/1.2.3', WebhookController::refToBuild(['ref' => 'refs/tags/1.2.3']));
        $this->assertNull(WebhookController::refToBuild(['ref' => 'refs/heads/main']));
        $this->assertNull(WebhookController::refToBuild(['ref' => 'refs/tags/1.2.3', 'deleted' => true]));
        $this->assertNull(WebhookController::refToBuild(['zen' => 'ping']));
        config(['packages.build_branches' => ['main']]);
        $this->assertSame('refs/heads/main', WebhookController::refToBuild(['ref' => 'refs/heads/main']));
    }

    public function test_satis_constraint_for_a_ref()
    {
        $this->assertSame('1.2.3', (new ProcessPackageSatis(1, 'a/b', 'refs/tags/1.2.3'))->refConstraint());
        $this->assertSame('v2.0', (new ProcessPackageSatis(1, 'a/b', 'refs/tags/v2.0'))->refConstraint());
        $this->assertNull((new ProcessPackageSatis(1, 'a/b', 'refs/tags/latest'))->refConstraint());
        $this->assertSame('dev-main', (new ProcessPackageSatis(1, 'a/b', 'refs/heads/main'))->refConstraint());
        $this->assertNull((new ProcessPackageSatis(1, 'a/b', 'refs/heads/2.x'))->refConstraint());
        $this->assertNull((new ProcessPackageSatis(1, 'a/b'))->refConstraint());
    }
}
