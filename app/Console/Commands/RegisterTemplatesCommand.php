<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Package;
use App\Models\Team;
use App\Models\TeamPackage;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Register the Microweber per-template GitHub repos
 * (github.com/<org>/<Name>-<channel>, e.g. microweber-templates/Events-v3)
 * as packages served by this package server.
 *
 * Each template becomes a `Package` whose `package_json` is a Composer-v1
 * version map (`{ "<name>": { "<version>": { ...dist... } } }`) with a `dist`
 * that points directly at the GitHub source archive zip — no local satis
 * build / dist hosting is required for a public template. The packages are
 * attached (visible) to a `Team` whose `domain` the server matches the
 * incoming request host against (PackagesJsonController@index), so
 *
 *     GET http://<team.domain>/packages.json
 *
 * lists them. A Microweber client (or the virtualmin plugin) then reads the
 * dist url and downloads the template.
 *
 * Idempotent: re-running updates the existing Package/TeamPackage rows.
 */
class RegisterTemplatesCommand extends Command
{
    protected $signature = 'microweber:register-templates
                            {--domain=127.0.0.1 : Team.domain the server matches the request host against}
                            {--team=templates : Team slug}
                            {--org=microweber-templates : GitHub org}
                            {--channel=v3 : Repo suffix (<Name>-<channel>)}
                            {--templates= : Comma-separated template names; default = the built-in set}
                            {--owner-email=admin@admin.com : Owner user to create/use if none exists}';

    protected $description = 'Register the microweber-templates/<Name>-v3 repos as packages served by this server';

    /** Default template set (the 31 -v3 repos). */
    private const DEFAULT_TEMPLATES = [
        'Art', 'Barbershop', 'Beauty', 'Big', 'Biolinks', 'Burger', 'CarServices',
        'Coffeeshop', 'Conference', 'Events', 'Fitpower', 'Freelancer', 'HomeRestoration',
        'Hospital', 'HumanResources', 'MobileApp', 'Nomad', 'NotaryServices', 'Office',
        'OnlineLearning', 'Photographer', 'Portfolio', 'Pricing', 'ProteinStore', 'Resume',
        'School', 'Simple', 'Tattoo', 'WebDesigner', 'Yoga', 'Yummy',
    ];

    public function handle(): int
    {
        $domain = trim((string) $this->option('domain'));
        $teamSlug = trim((string) $this->option('team')) ?: 'templates';
        $org = trim((string) $this->option('org')) ?: 'microweber-templates';
        $channel = trim((string) $this->option('channel')) ?: 'v3';

        $names = $this->option('templates')
            ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('templates')))))
            : self::DEFAULT_TEMPLATES;

        $owner = $this->resolveOwner((string) $this->option('owner-email'));
        $team = $this->resolveTeam($teamSlug, $domain, $owner);

        $this->info("Registering ".count($names)." templates for team '{$team->slug}' (domain: {$team->domain}) …");

        $registered = 0;
        $failed = [];

        foreach ($names as $name) {
            $repo = "{$name}-{$channel}";
            $meta = $this->fetchTemplateMeta($org, $repo);

            if ($meta === null) {
                $this->warn("  ✗ {$repo}: could not read composer.json (skipped)");
                $failed[] = $name;

                continue;
            }

            $packageJson = $this->buildPackageJson($org, $repo, $meta);

            $package = Package::where('name', $meta['name'])->first() ?: new Package();
            $package->name = $meta['name'];
            $package->type = 'microweber-template';
            $package->target_dir = $meta['target_dir'];
            $package->description = $meta['description'];
            $package->repository_url = "https://github.com/{$org}/{$repo}.git";
            $package->preview_url = $meta['preview_url'];
            $package->screenshot = $meta['screenshot'];
            $package->version = $meta['version'];
            $package->last_version = $meta['version'];
            $package->package_json = json_encode($packageJson, JSON_UNESCAPED_SLASHES);
            $package->clone_status = Package::CLONE_STATUS_SUCCESS;
            $package->is_cloned = 1;
            $package->user_id = $owner->id;
            $package->team_owner_id = $team->id;
            $package->save();

            $teamPackage = TeamPackage::where('team_id', $team->id)
                ->where('package_id', $package->id)
                ->first() ?: new TeamPackage();
            $teamPackage->team_id = $team->id;
            $teamPackage->package_id = $package->id;
            $teamPackage->is_visible = 1;
            $teamPackage->is_paid = 0;
            $teamPackage->position = $registered;
            $teamPackage->save();

            $this->line("  ✓ {$meta['name']}  →  {$meta['target_dir']}  (branch {$meta['branch']})");
            $registered++;
        }

        $this->newLine();
        $this->info("Done: {$registered} registered".(count($failed) ? ', '.count($failed).' skipped ('.implode(', ', $failed).')' : '').'.');
        $this->line("Serve URL (match Host): http://{$team->domain}/packages.json");
        $this->line("Serve URL (by slug):    /packages/{$team->slug}/packages.json");

        return self::SUCCESS;
    }

    private function resolveOwner(string $email): User
    {
        $owner = User::where('email', $email)->first() ?: User::first();
        if ($owner) {
            return $owner;
        }

        $owner = new User();
        $owner->name = 'Templates Admin';
        $owner->email = $email;
        $owner->password = Hash::make(Str::random(24));
        $owner->save();
        $this->line("Created owner user {$email}.");

        return $owner;
    }

    private function resolveTeam(string $slug, string $domain, User $owner): Team
    {
        $team = Team::where('slug', $slug)->first() ?: new Team();
        $team->name = $team->name ?: 'Templates';
        $team->slug = $slug;
        $team->domain = $domain;
        $team->user_id = $team->user_id ?: $owner->id;
        $team->personal_team = false;
        $team->is_private = $team->is_private ?? false;
        $team->save();

        return $team;
    }

    /**
     * Read a template repo's composer.json (branch main, then master) and
     * normalise the fields we need. Returns null if neither branch resolves.
     *
     * @return array{name:string,target_dir:string,description:string,preview_url:string,screenshot:string,version:string,branch:string}|null
     */
    private function fetchTemplateMeta(string $org, string $repo): ?array
    {
        foreach (['main', 'master'] as $branch) {
            $raw = @file_get_contents("https://raw.githubusercontent.com/{$org}/{$repo}/{$branch}/composer.json");
            if ($raw === false || $raw === '') {
                continue;
            }

            $composer = json_decode($raw, true);
            if (! is_array($composer) || empty($composer['name'])) {
                continue;
            }

            $extra = $composer['extra'] ?? [];
            $targetDir = $extra['target-dir'] ?? Str::studly(explode('/', $composer['name'])[1] ?? $repo);

            return [
                'name' => $composer['name'],
                'target_dir' => $targetDir,
                'description' => (string) ($composer['description'] ?? ''),
                'preview_url' => (string) ($extra['preview_url'] ?? ''),
                'screenshot' => (string) ($extra['_meta']['screenshot'] ?? "https://raw.githubusercontent.com/{$org}/{$repo}/{$branch}/screenshot.png"),
                'version' => '1.0.0',
                'branch' => $branch,
            ];
        }

        return null;
    }

    /**
     * Build the Composer-v1 version map stored in Package.package_json.
     */
    private function buildPackageJson(string $org, string $repo, array $meta): array
    {
        $branch = $meta['branch'];

        return [
            $meta['name'] => [
                $meta['version'] => [
                    'name' => $meta['name'],
                    'version' => $meta['version'],
                    'type' => 'microweber-template',
                    'description' => $meta['description'],
                    'dist' => [
                        'type' => 'zip',
                        'url' => "https://github.com/{$org}/{$repo}/archive/refs/heads/{$branch}.zip",
                        'reference' => $branch,
                        'shasum' => '',
                    ],
                    'source' => [
                        'type' => 'git',
                        'url' => "https://github.com/{$org}/{$repo}.git",
                        'reference' => $branch,
                    ],
                    'require' => [],
                    'extra' => [
                        'target-dir' => $meta['target_dir'],
                        'preview_url' => $meta['preview_url'],
                        '_meta' => [
                            'screenshot' => $meta['screenshot'],
                        ],
                    ],
                ],
            ],
        ];
    }
}
