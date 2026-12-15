<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessPackageSatis;
use App\Models\Package;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    /**
     * Which ref of a push event to build, or null to build nothing. Tags are built; branches only when listed in
     * PACKAGE_BUILD_BRANCHES. Works for GitHub "push" and GitLab "Push Hook" / "Tag Push Hook" payloads.
     */
    public static function refToBuild(array $hookJson): ?string
    {
        $ref = $hookJson['ref'] ?? null;
        if (!is_string($ref) || !str_starts_with($ref, 'refs/')) {
            return null; // not a push (ping, create, release, ...)
        }
        if (!empty($hookJson['deleted']) || (($hookJson['after'] ?? '') === str_repeat('0', 40))) {
            return null; // a deleted branch or tag
        }
        if (str_starts_with($ref, 'refs/tags/')) {
            return $ref;
        }
        if (str_starts_with($ref, 'refs/heads/') && in_array(substr($ref, 11), config('packages.build_branches', []), true)) {
            return $ref;
        }

        return null;
    }

    public function index(Request $request)
    {
        $hookJson = $request->json()->all();

        $ref = self::refToBuild($hookJson);
        if ($ref === null) {
            $branches = config('packages.build_branches', []);

            return ['success' => true, 'build' => false, 'reason' => 'only pushed tags'
                . ($branches ? ' and pushes to ' . implode(', ', $branches) : '') . ' are built'];
        }


        $repoUrl = '';


        if (isset($hookJson['repository']['html_url'])) {
            $repoUrl = $hookJson['repository']['html_url'];
        }
//        if (isset($hookJson['repository']['url'])) {
//            $repoUrl = $hookJson['repository']['url'];
//        } elseif (isset($hookJson['project']['web_url'])) {
//            $repoUrl = $hookJson['project']['web_url'];
//        } elseif (isset($hookJson['html_url'])) {
//            $repoUrl = $hookJson['html_url'];
//        }
//        return ['url' => $repoUrl];
//        // Gitlab
        if ($repoUrl) {
            $findPackage = Package::where('repository_url', $repoUrl)
                ->orWhere('repository_url', 'LIKE' . '%' . $repoUrl . '%')
                ->first();
            if ($findPackage != null) {
                dispatch(new ProcessPackageSatis($findPackage->id, $findPackage->name, $ref));
                return ['success' => true, 'build' => $ref];
            }
        }

        // Github webhook
        if (isset($hookJson['repository']['full_name'])) {
            $findPackage = Package::where('name', $hookJson['repository']['full_name'])->first();
            if ($findPackage != null) {
                dispatch(new ProcessPackageSatis($findPackage->id, $findPackage->name, $ref));
                return ['success' => true, 'build' => $ref];
            }
        }

        return abort('404', 'Project not found');

    }
}
