<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Waynestate\Booster\Hop\HopRegistry;
use Waynestate\Booster\Plan\Plan;
use Waynestate\Booster\Plan\PlanOptions;
use Waynestate\Booster\Plan\PlanStep;
use Waynestate\Booster\Plan\Planner;
use Waynestate\Booster\Project\ProjectDetector;

/**
 * The dependency check on a plan: every direct third-party requirement is
 * asked of Packagist (here: of fixtures), and the first hop its newest stable
 * release cannot reach becomes a warning. All fetches go through
 * FixturePackageFetcher, so nothing in this file touches the network.
 *
 * The four public fixtures are real Packagist p2 captures (trimmed to their
 * newest versions): fideloper/proxy caps at Laravel 9, laravelcollective/
 * remote caps at Laravel 8 and is abandoned, fzaninotto/faker is abandoned
 * with no replacement and caps at PHP 7.x, beyondcode/laravel-dump-server
 * requires only illuminate components and caps at Laravel 12.
 */
final class PackageCompatTest extends TestCase
{
    /**
     * Copies the laravel-blade example (Laravel 10, PHP 8.2, PHPUnit 10) into
     * a temp dir, merges $composer into its composer.json, and plans it with
     * $fetcher (null plans without any package check at all).
     *
     * @param array<string, mixed> $composer
     */
    private function planWith(array $composer, ?FixturePackageFetcher $fetcher, PlanOptions $options = new PlanOptions()): Plan
    {
        $dir = $this->copyExample('laravel-blade');
        $file = $dir . '/composer.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data = array_replace_recursive($data, $composer);
        file_put_contents($file, (string) json_encode($data));

        $project = (new ProjectDetector())->detect($dir);
        $planner = $fetcher === null
            ? new Planner($this->policy(), new HopRegistry())
            : new Planner($this->policy(), new HopRegistry(), $fetcher);

        return $planner->plan($project, $options, $this->today());
    }

    /**
     * @param array<string, string|array<string, mixed>> $files packagist package name => fixture file or p2 document
     */
    private function fetcher(array $files): FixturePackageFetcher
    {
        $map = [];
        foreach ($files as $package => $file) {
            $map['https://repo.packagist.org/p2/' . $package . '.json'] = $file;
        }

        return new FixturePackageFetcher($map);
    }

    /**
     * A one-version p2 document in Packagist's real list format, built inside
     * the test so constraint math can be checked without a fixture file.
     *
     * @param array<string, mixed> $require
     */
    private function document(string $name, string $version, array $require): array
    {
        return [
            'minified' => 'composer/2.0',
            'packages' => [
                $name => [
                    [
                        'name' => $name,
                        'version' => $version,
                        'type' => 'library',
                        'require' => $require,
                    ],
                ],
            ],
        ];
    }

    /** @return list<string> */
    private function stepIds(Plan $plan): array
    {
        return array_map(static fn(PlanStep $step): string => $step->hop->id, $plan->steps);
    }

    public function test_a_package_capped_below_the_target_blocks_the_first_hop_it_cannot_reach(): void
    {
        $fetcher = $this->fetcher(['fideloper/proxy' => 'fideloper-proxy.json']);
        $plan = $this->planWith(['require' => ['fideloper/proxy' => '^4.4']], $fetcher);

        self::assertSame(['https://repo.packagist.org/p2/fideloper/proxy.json'], $fetcher->fetched);
        self::assertCount(1, $plan->packageChecks);
        $check = $plan->packageChecks[0];
        self::assertSame('fideloper/proxy', $check->package);
        self::assertSame('4.4.2', $check->newest);
        // The app sits on Laravel 10, already past the package's ceiling of 9,
        // so its newest release cannot follow the plan at all: the first hop
        // into a newer Laravel major is the one it blocks, not the PHPUnit hop
        // that happens to run first. Its PHP constraint has no ceiling, so the
        // warning names the Laravel cap alone.
        self::assertSame('laravel-10-to-11', $check->blocks);
        self::assertFalse($check->abandoned);
        self::assertTrue($check->checked);
        self::assertContains(
            'fideloper/proxy 4.4.2 supports Laravel up to 9, so it blocks laravel-10-to-11. Replace or upgrade it first.',
            $plan->warnings,
        );
        self::assertSame([
            ['package' => 'fideloper/proxy', 'newest' => '4.4.2', 'blocks' => 'laravel-10-to-11', 'abandoned' => false, 'checked' => true],
        ], $plan->toArray()['package_checks']);
    }

    public function test_an_illuminate_only_package_is_judged_by_its_component_constraints(): void
    {
        $fetcher = $this->fetcher(['beyondcode/laravel-dump-server' => 'beyondcode-laravel-dump-server.json']);
        $plan = $this->planWith(['require' => ['beyondcode/laravel-dump-server' => '^2.0']], $fetcher);

        $check = $plan->packageChecks[0];
        self::assertSame('2.1.0', $check->newest);
        // Its illuminate/console, illuminate/http and illuminate/support
        // constraints all cap at Laravel 12, so the hop into 13 is the first
        // one its newest release cannot reach.
        self::assertSame('laravel-12-to-13', $check->blocks);
        self::assertContains(
            'beyondcode/laravel-dump-server 2.1.0 supports Laravel up to 12, so it blocks laravel-12-to-13. Replace or upgrade it first.',
            $plan->warnings,
        );
    }

    public function test_an_abandoned_package_warns_and_names_its_replacement(): void
    {
        $fetcher = $this->fetcher(['laravelcollective/remote' => 'laravelcollective-remote.json']);
        $plan = $this->planWith(['require' => ['laravelcollective/remote' => '^6.0']], $fetcher);

        $check = $plan->packageChecks[0];
        self::assertSame('v6.2.1', $check->newest);
        // The app sits on Laravel 10, past the package's ceiling of 8, so the
        // first hop into a newer Laravel major is the one it blocks, not the
        // PHPUnit hop that happens to run first.
        self::assertSame('laravel-10-to-11', $check->blocks);
        self::assertTrue($check->abandoned);
        self::assertSame('spatie/ssh', $check->replacement);
        self::assertContains(
            'laravelcollective/remote v6.2.1 supports Laravel up to 8, so it blocks laravel-10-to-11. Replace or upgrade it first.',
            $plan->warnings,
        );
        self::assertContains('laravelcollective/remote is abandoned (use spatie/ssh instead).', $plan->warnings);
        self::assertNotContains('Not checked: laravelcollective/remote (not on Packagist or unreachable).', $plan->warnings);
    }

    public function test_an_abandoned_package_without_a_replacement_says_so(): void
    {
        $fetcher = $this->fetcher(['fzaninotto/faker' => 'fzaninotto-faker.json']);
        $plan = $this->planWith(
            ['require-dev' => ['fzaninotto/faker' => '^1.9']],
            $fetcher,
            new PlanOptions(fromPhp: '7.4', fromLaravel: '8'),
        );

        $check = $plan->packageChecks[0];
        self::assertSame('v1.9.2', $check->newest);
        // Its PHP constraint caps at 7.x, so the first hop off PHP 7.4 is the
        // one it blocks, and the warning names the highest real minor it
        // allows.
        self::assertSame('php-74-to-80', $check->blocks);
        self::assertTrue($check->abandoned);
        self::assertNull($check->replacement);
        self::assertContains(
            'fzaninotto/faker v1.9.2 supports PHP up to 7.4, so it blocks php-74-to-80. Replace or upgrade it first.',
            $plan->warnings,
        );
        self::assertContains('fzaninotto/faker is abandoned with no replacement.', $plan->warnings);
    }

    public function test_a_constraint_flooring_above_the_major_start_does_not_block_that_major(): void
    {
        $fetcher = $this->fetcher([
            'acme/ten-point-one' => $this->document('acme/ten-point-one', '1.0.0', ['laravel/framework' => '^10.1']),
        ]);
        $plan = $this->planWith(
            ['require' => ['acme/ten-point-one' => '^1.0']],
            $fetcher,
            new PlanOptions(fromPhp: '8.1', fromLaravel: '9'),
        );

        // The plan does contain the hop into Laravel 10 ...
        self::assertContains('laravel-9-to-10', $this->stepIds($plan));
        // ... and ^10.1 allows plenty of 10.x releases, so it does not block
        // that hop: the first one the package cannot reach is the hop into 11.
        self::assertSame('laravel-10-to-11', $plan->packageChecks[0]->blocks);
    }

    public function test_a_package_capped_at_nine_blocks_the_hop_into_ten(): void
    {
        $fetcher = $this->fetcher(['fideloper/proxy' => 'fideloper-proxy.json']);
        $plan = $this->planWith(
            ['require' => ['fideloper/proxy' => '^4.4']],
            $fetcher,
            new PlanOptions(fromPhp: '8.1', fromLaravel: '9'),
        );

        // The app sits on Laravel 9, which the package still supports, but its
        // ceiling range ends at ^9.0, so the hop into 10 is the first it
        // blocks.
        self::assertContains('laravel-9-to-10', $this->stepIds($plan));
        $check = $plan->packageChecks[0];
        self::assertSame('laravel-9-to-10', $check->blocks);
        self::assertContains(
            'fideloper/proxy 4.4.2 supports Laravel up to 9, so it blocks laravel-9-to-10. Replace or upgrade it first.',
            $plan->warnings,
        );
    }

    public function test_a_php_constraint_with_a_patch_floor_does_not_block_the_minor(): void
    {
        $fetcher = $this->fetcher([
            'acme/patch-floor' => $this->document('acme/patch-floor', '1.0.0', ['php' => '>=8.2.5']),
        ]);
        $plan = $this->planWith(
            ['require' => ['acme/patch-floor' => '^1.0']],
            $fetcher,
            new PlanOptions(fromPhp: '8.1', fromLaravel: '9'),
        );

        // The plan does contain the hop into PHP 8.2 ...
        self::assertContains('php-81-to-82', $this->stepIds($plan));
        // ... and >=8.2.5 allows plenty of 8.2.x releases, so no hop is the
        // one the package blocks: every PHP destination the plan reaches is
        // fine. The app's starting PHP 8.1 is already below the floor, and no
        // hop is to blame for where the plan starts, so it is reported as its
        // own finding naming the version the plan reaches.
        self::assertNull($plan->packageChecks[0]->blocks);
        self::assertContains(
            'acme/patch-floor 1.0.0 needs PHP 8.2.5 or newer, but the plan starts from PHP 8.1; it installs once the plan reaches PHP 8.2.',
            $plan->warnings,
        );
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('so it blocks', $warning);
        }
    }

    public function test_a_package_capped_on_both_dimensions_names_both(): void
    {
        $fetcher = $this->fetcher([
            'acme/both-caps' => $this->document('acme/both-caps', '1.0.0', [
                'php' => '^7.4',
                'laravel/framework' => '^9.0',
            ]),
        ]);
        $plan = $this->planWith(
            ['require' => ['acme/both-caps' => '^1.0']],
            $fetcher,
            new PlanOptions(fromPhp: '8.1', fromLaravel: '9'),
        );

        // The first hop moves Laravel while PHP stays at 8.1, so it fails on
        // both dimensions at once, and the warning names both caps.
        self::assertSame('laravel-9-to-10', $plan->packageChecks[0]->blocks);
        self::assertContains(
            'acme/both-caps 1.0.0 supports Laravel up to 9 and PHP up to 7.4, so it blocks laravel-9-to-10. Replace or upgrade it first.',
            $plan->warnings,
        );
    }

    public function test_a_package_behind_a_vcs_repository_is_not_fetched_and_is_labelled(): void
    {
        $fetcher = $this->fetcher([]);
        $plan = $this->planWith([
            'require' => ['internal/tool' => '^1.0'],
            'repositories' => [['type' => 'git', 'url' => 'https://git.example.com/internal/tool.git']],
        ], $fetcher);

        // Packagist was tried once and nothing else: VCS repositories are not fetched.
        self::assertSame(['https://repo.packagist.org/p2/internal/tool.json'], $fetcher->fetched);
        $check = $plan->packageChecks[0];
        self::assertFalse($check->checked);
        self::assertNull($check->newest);
        self::assertNull($check->blocks);
        self::assertContains('Not checked: internal/tool (VCS repository).', $plan->warnings);
    }

    public function test_a_package_packagist_does_not_know_about_is_labelled_not_on_packagist_or_unreachable(): void
    {
        $fetcher = $this->fetcher([]);
        $plan = $this->planWith(['require' => ['acme/missing' => '^1.0']], $fetcher);

        $check = $plan->packageChecks[0];
        self::assertFalse($check->checked);
        self::assertNull($check->blocks);
        self::assertContains('Not checked: acme/missing (not on Packagist or unreachable).', $plan->warnings);
    }

    public function test_a_composer_type_repository_is_tried_after_packagist(): void
    {
        $fetcher = new FixturePackageFetcher([
            'https://packages.internal.example.com/p2/internal/pkg.json' => 'internal-pkg.json',
        ]);
        $plan = $this->planWith([
            'require' => ['internal/pkg' => '^1.0'],
            'repositories' => [['type' => 'composer', 'url' => 'https://packages.internal.example.com/']],
        ], $fetcher);

        self::assertSame([
            'https://repo.packagist.org/p2/internal/pkg.json',
            'https://packages.internal.example.com/p2/internal/pkg.json',
        ], $fetcher->fetched);
        $check = $plan->packageChecks[0];
        self::assertTrue($check->checked);
        self::assertSame('1.2.0', $check->newest);
        self::assertNull($check->blocks);
    }

    public function test_no_package_check_skips_every_fetch(): void
    {
        $fetcher = $this->fetcher(['fideloper/proxy' => 'fideloper-proxy.json']);
        $plan = $this->planWith(
            ['require' => ['fideloper/proxy' => '^4.4']],
            $fetcher,
            new PlanOptions(noPackageCheck: true),
        );

        self::assertSame([], $fetcher->fetched);
        self::assertSame([], $plan->packageChecks);
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('fideloper/', $warning);
        }
    }

    public function test_planning_without_a_fetcher_never_checks_packages(): void
    {
        $plan = $this->planWith(['require' => ['fideloper/proxy' => '^4.4']], null);

        self::assertSame([], $plan->packageChecks);
    }

    public function test_boosters_own_scan_tools_are_never_checked(): void
    {
        $fetcher = $this->fetcher([
            'waynestate/pinstripe' => $this->document('waynestate/pinstripe', '0.1.0', ['php' => '^8.3']),
        ]);
        $plan = $this->planWith(
            ['require' => ['waynestate/pinstripe' => '^0.1']],
            $fetcher,
            new PlanOptions(fromPhp: '8.0'),
        );

        self::assertSame([], $fetcher->fetched);
        self::assertSame([], $plan->packageChecks);
    }

    public function test_a_php_floor_above_the_hop_target_names_the_floor_not_the_cap(): void
    {
        $fetcher = $this->fetcher([
            'acme/needs-eight-three' => $this->document('acme/needs-eight-three', '1.0.0', ['php' => '^8.3']),
        ]);
        $plan = $this->planWith(
            ['require' => ['acme/needs-eight-three' => '^1.0']],
            $fetcher,
            new PlanOptions(fromPhp: '8.0'),
        );

        $check = $plan->packageChecks[0];
        self::assertSame('1.0.0', $check->newest);
        self::assertSame('php-80-to-81', $check->blocks);
        self::assertContains(
            'acme/needs-eight-three 1.0.0 needs PHP 8.3 or newer, so it blocks php-80-to-81. Replace or upgrade it first.',
            $plan->warnings,
        );
    }

    /**
     * The shape of the WSAM run's false alarm: the newest doctrine/orm needs
     * PHP 8.1, but the app asks for ^2.20, and 2.20 runs on 8.0.
     *
     * @param array<string, string> $require
     */
    private function planRawPhp(array $require): Plan
    {
        $dir = $this->copyExample('raw-php');
        file_put_contents($dir . '/composer.json', (string) json_encode(['require' => ['php' => '^7.4', ...$require]]));
        $fetcher = $this->fetcher(['acme/orm' => [
            'minified' => 'composer/2.0',
            'packages' => ['acme/orm' => [
                ['name' => 'acme/orm', 'version' => '3.7.6', 'require' => ['php' => '^8.1']],
                ['name' => 'acme/orm', 'version' => '3.0.0-beta1', 'require' => ['php' => '^7.4']],
                ['name' => 'acme/orm', 'version' => '2.20.6', 'require' => ['php' => '^7.1 || ^8.0']],
                ['name' => 'acme/orm', 'version' => '2.19.0', 'require' => ['php' => '^7.1']],
            ]],
        ]]);

        return (new Planner($this->policy(), new HopRegistry(), $fetcher))
            ->plan((new ProjectDetector())->detect($dir), new PlanOptions(fromPhp: '7.4', toPhp: '8.1'), $this->today());
    }

    public function test_the_apps_own_constraint_is_judged_not_the_newest_release(): void
    {
        $plan = $this->planRawPhp(['acme/orm' => '^2.20']);

        $check = $plan->packageChecks[0];
        self::assertSame('3.7.6', $check->newest, 'The JSON still names the newest release.');
        // 2.20.6 runs on 8.0 but stops below 8.1 only if its constraint says
        // so; ^7.1 || ^8.0 allows every 8.x, so nothing is blocked.
        self::assertNull($check->blocks);
        self::assertSame([], preg_grep('/^acme\/orm /', $plan->warnings));
    }

    public function test_a_range_with_no_release_that_makes_the_trip_names_its_newest_member(): void
    {
        $plan = $this->planRawPhp(['acme/orm' => '~2.19.0']);

        self::assertSame('php-74-to-80', $plan->packageChecks[0]->blocks);
        self::assertContains(
            'acme/orm 2.19.0 supports PHP up to 7.4, so it blocks php-74-to-80. Replace or upgrade it first.',
            $plan->warnings,
        );
    }

    public function test_a_constraint_with_nothing_stable_in_range_falls_back_to_the_newest_release(): void
    {
        $plan = $this->planRawPhp(['acme/orm' => 'dev-main']);

        self::assertSame('php-74-to-80', $plan->packageChecks[0]->blocks);
        self::assertContains(
            'acme/orm 3.7.6 needs PHP 8.1 or newer, so it blocks php-74-to-80. Replace or upgrade it first.',
            $plan->warnings,
        );
    }

    /** @return array<string, mixed> a two-release sanctum p2 document: 3.x for Laravel 9 and 10, 4.x from 11 on */
    private function sanctum(): array
    {
        $release = static fn(string $version, string $illuminate, string $php): array => [
            'name' => 'laravel/sanctum',
            'version' => $version,
            'type' => 'library',
            'require' => ['php' => $php, 'illuminate/support' => $illuminate],
        ];

        return ['minified' => 'composer/2.0', 'packages' => ['laravel/sanctum' => [
            $release('v4.0.0', '^11.0|^12.0|^13.0', '^8.2'),
            $release('v3.3.3', '^9.21|^10.0', '^8.0.2'),
        ]]];
    }

    public function test_a_package_the_hop_raises_itself_is_not_named_as_a_blocker(): void
    {
        $fetcher = $this->fetcher(['laravel/sanctum' => $this->sanctum()]);
        $plan = $this->planWith(['require' => ['laravel/sanctum' => '^3.3']], $fetcher);

        // Sanctum 3 stops at Laravel 10, but the Laravel 11 hop raises it to ^4.0
        // (laravel.com/docs/11.x/upgrade), which the later hops can carry.
        self::assertContains('laravel-10-to-11', $this->stepIds($plan));
        self::assertNull($plan->packageChecks[0]->blocks);
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('laravel/sanctum', $warning);
        }
    }

    public function test_a_package_pinned_to_one_exact_version_still_blocks_the_hop_that_would_raise_it(): void
    {
        $fetcher = $this->fetcher(['laravel/sanctum' => $this->sanctum()]);
        $plan = $this->planWith(['require' => ['laravel/sanctum' => '3.3.3']], $fetcher);

        self::assertSame('laravel-10-to-11', $plan->packageChecks[0]->blocks);
        $named = array_values(array_filter($plan->warnings, static fn(string $w): bool => str_contains($w, 'laravel/sanctum') && str_contains($w, 'blocks laravel-10-to-11')));
        self::assertCount(1, $named);
    }
}
