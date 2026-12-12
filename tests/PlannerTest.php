<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use DateTimeImmutable;
use Waynestate\Booster\Hop\HopKind;
use Waynestate\Booster\Hop\HopRegistry;
use Waynestate\Booster\Plan\Plan;
use Waynestate\Booster\Plan\PlanOptions;
use Waynestate\Booster\Plan\Planner;
use Waynestate\Booster\Plan\PlanStep;
use Waynestate\Booster\Policy\Policy;
use Waynestate\Booster\Policy\PolicyLocator;
use Waynestate\Booster\Project\AppType;
use Waynestate\Booster\Project\Project;
use Waynestate\Booster\Project\ProjectDetector;
use Waynestate\Booster\Report\TextWriter;
use Waynestate\Booster\ToolError;

final class PlannerTest extends TestCase
{
    private function plan(string $example, PlanOptions $options = new PlanOptions()): Plan
    {
        $project = (new ProjectDetector())->detect($this->example($example));

        return (new Planner($this->policy(), new HopRegistry()))->plan($project, $options, $this->today());
    }

    /**
     * @return list<string>
     */
    private function ids(Plan $plan): array
    {
        return array_map(static fn($s): string => $s->hop->id, $plan->steps);
    }

    /**
     * Copies an example into a temp dir, merges $composer into its composer.json, and plans the result.
     *
     * @param array<string, mixed> $composer
     */
    private function planWithComposer(string $example, array $composer, PlanOptions $options = new PlanOptions()): Plan
    {
        $dir = $this->copyExample($example);
        $file = $dir . '/composer.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data = array_replace_recursive($data, $composer);
        file_put_contents($file, (string) json_encode($data));

        $project = (new ProjectDetector())->detect($dir);

        return (new Planner($this->policy(), new HopRegistry()))->plan($project, $options, $this->today());
    }

    /** Plans a bare CakePHP or Slim app: an empty temp dir carrying only the given framework and PHP. */
    private function frameworkPlan(string $framework, ?string $frameworkVersion, string $phpVersion, ?string $toPhp = null, ?PlanOptions $options = null, ?string $phpunit = null): Plan
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: $phpVersion,
            laravelMajor: null,
            phpunitMajor: $phpunit,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: $framework,
            frameworkVersion: $frameworkVersion,
        );

        return (new Planner($this->policy(), new HopRegistry()))->plan($project, $options ?? new PlanOptions(toPhp: $toPhp), $this->today());
    }

    /** A policy like the frozen fixture, plus one extra version per component. */
    private function policyWith(array $extra): Policy
    {
        $json = json_decode((string) file_get_contents(self::POLICY_FIXTURE), true);
        self::assertIsArray($json);
        foreach ($extra as $component => $versions) {
            $json['components'][$component]['versions'] = array_replace($json['components'][$component]['versions'], $versions);
        }
        $file = $this->tempDir() . '/policy.json';
        file_put_contents($file, (string) json_encode($json));

        return PolicyLocator::locate($file, null);
    }

    public function test_php_74_to_84_lists_each_minor_step_with_its_gate(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(toPhp: '8.4'));

        self::assertSame(['php-74-to-80', 'php-80-to-81', 'php-81-to-82', 'php-82-to-83', 'php-83-to-84'], $this->ids($plan));
        foreach ($plan->steps as $step) {
            self::assertSame(['target-image-tests'], $step->gates);
        }
        self::assertSame('8.4', $plan->steps[4]->phpAfter);
        self::assertTrue($plan->steps[0]->hop->extraReview);
    }

    public function test_default_target_is_the_newest_php_the_policy_supports(): void
    {
        $plan = $this->plan('raw-php');

        self::assertSame('8.5', $plan->targetPhp);
        self::assertSame('php-84-to-85', $this->ids($plan)[5]);
    }

    public function test_a_raw_php_app_gets_no_laravel_hops(): void
    {
        foreach ($this->ids($this->plan('raw-php')) as $id) {
            self::assertStringStartsNotWith('laravel-', $id);
        }
    }

    private const HELMET_NOTE = 'HELMET sets trusted proxies, security headers and session defaults for WSU apps: composer require waynestate/helmet';

    public function test_the_laravel_9_hop_suggests_helmet_when_the_app_has_none(): void
    {
        $plan = $this->planWithComposer('laravel-blade', ['require' => ['php' => '^8.0', 'laravel/framework' => '^8.0']], new PlanOptions(fromLaravel: '8'));

        self::assertContains('laravel-8-to-9', $this->ids($plan));
        self::assertContains(self::HELMET_NOTE, $plan->warnings);
    }

    public function test_the_helmet_note_stays_quiet_when_the_app_already_requires_helmet(): void
    {
        $plan = $this->planWithComposer('laravel-blade', ['require' => ['php' => '^8.0', 'laravel/framework' => '^8.0', 'waynestate/helmet' => '^1.0']], new PlanOptions(fromLaravel: '8'));

        self::assertContains('laravel-8-to-9', $this->ids($plan));
        self::assertNotContains(self::HELMET_NOTE, $plan->warnings);
    }

    public function test_a_plan_without_the_laravel_9_hop_says_nothing_about_helmet(): void
    {
        $plan = $this->plan('laravel-blade');

        self::assertNotContains('laravel-8-to-9', $this->ids($plan));
        self::assertNotContains(self::HELMET_NOTE, $plan->warnings);
    }

    public function test_the_lock_floor_warning_plans_from_the_lock_floor(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', '{"require":{"php":"^7.3|^8.0"}}');
        file_put_contents($dir . '/composer.lock', (string) json_encode([
            'packages' => [
                ['name' => 'acme/floor-pkg', 'version' => '1.0.0', 'require' => ['php' => '>=8.0']],
                ['name' => 'acme/ceiling-pkg', 'version' => '1.0.0', 'require' => ['php' => '<8.1']],
            ],
        ]));

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(), $this->today());

        self::assertSame('8.0', $plan->project->phpVersion);
        self::assertSame('php-80-to-81', $plan->steps[0]->hop->id);
        self::assertContains(
            'composer.json allows PHP 7.3, but the lock needs PHP 8.0 or newer (acme/floor-pkg requires >=8.0). Planning from PHP 8.0.',
            $plan->warnings,
        );
        // The first hop lands exactly on the exclusive ceiling, where the
        // lock can no longer install without an update.
        self::assertContains(
            'The lock also needs PHP below 8.1 (acme/ceiling-pkg requires <8.1); the first PHP hop\'s gate updates the locked packages that stop it (composer update -W, inside composer.json\'s constraints).',
            $plan->warnings,
        );
    }

    public function test_a_lock_floor_above_the_manifest_is_a_finding_not_a_block_on_the_node_pin(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', (string) json_encode([
            'require' => ['php' => '^8.2', 'acme/db-driver' => '^1.0'],
        ]));
        file_put_contents($dir . '/composer.lock', (string) json_encode([
            'packages' => [
                ['name' => 'acme/db-driver', 'version' => '1.4.0', 'require' => ['php' => '>=8.4']],
            ],
        ]));
        file_put_contents($dir . '/package.json', '{"name": "example"}');

        $fetcher = new FixturePackageFetcher([
            'https://repo.packagist.org/p2/acme/db-driver.json' => [
                'minified' => 'composer/2.0',
                'packages' => [
                    'acme/db-driver' => [
                        ['name' => 'acme/db-driver', 'version' => '1.5.0', 'type' => 'library', 'require' => ['php' => '^8.5']],
                    ],
                ],
            ],
        ]);

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($this->policy(), new HopRegistry(), $fetcher))
            ->plan($project, new PlanOptions(toPhp: '8.4', withNode: true), $this->today());

        // The lock floor lifts the plan's starting point ...
        self::assertSame('8.4', $plan->project->phpVersion);
        self::assertContains(
            'composer.json allows PHP 8.2, but the lock needs PHP 8.4 or newer (acme/db-driver requires >=8.4). Planning from PHP 8.4.',
            $plan->warnings,
        );
        // ... and with the target pinned at 8.4 the only hop left is the Node
        // pin. The driver's newest release needs PHP 8.5, which the plan never
        // reaches: that is a finding about where the plan starts, not a block
        // on the Node hop, which moves nothing in PHP.
        self::assertSame(['node-pin-24'], $this->ids($plan));
        self::assertNull($plan->packageChecks[0]->blocks);
        self::assertContains(
            'acme/db-driver 1.5.0 needs PHP 8.5 or newer, but the plan ends at PHP 8.4.',
            $plan->warnings,
        );
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('block node-pin-24', $warning);
        }
    }

    public function test_the_lock_ceiling_warns_when_the_first_php_hop_leaves_its_range(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', '{"require":{"php":"^8.1"}}');
        file_put_contents($dir . '/composer.lock', (string) json_encode([
            'packages' => [
                ['name' => 'acme/floor-pkg', 'version' => '1.0.0', 'require' => ['php' => '>=8.0']],
                ['name' => 'acme/ceiling-pkg', 'version' => '1.0.0', 'require' => ['php' => '<8.1']],
            ],
        ]));

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(), $this->today());

        // The manifest floor (8.1) is at or above the lock floor (8.0), so the
        // baseline stays put and no floor warning appears; the first hop
        // (8.1 to 8.2) leaves the lock's below-8.1 range.
        self::assertSame('8.1', $plan->project->phpVersion);
        foreach ($plan->warnings as $warning) {
            self::assertStringStartsNotWith('composer.json allows PHP', $warning);
        }
        self::assertContains(
            'The lock also needs PHP below 8.1 (acme/ceiling-pkg requires <8.1); the first PHP hop\'s gate updates the locked packages that stop it (composer update -W, inside composer.json\'s constraints).',
            $plan->warnings,
        );
    }

    public function test_laravel_and_php_hops_are_interleaved_inside_the_support_overlap(): void
    {
        $plan = $this->plan('laravel-blade');

        // Laravel 10 on PHP 8.2 with PHPUnit 10: Laravel 11 wants PHPUnit 11, so that hop goes
        // first; Laravel 11 and 12 run on 8.2, but 13 needs 8.3 first; PHPUnit 12 waits for 8.3
        // and 13 for 8.4.
        self::assertSame(
            ['phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13', 'php-83-to-84', 'phpunit-12-to-13', 'php-84-to-85'],
            $this->ids($plan),
        );
        self::assertSame('13', $plan->targetLaravel);
        self::assertSame('13', $plan->targetPhpunit);
    }

    public function test_a_laravel_58_app_climbs_through_the_old_laravel_majors(): void
    {
        $plan = $this->planWithComposer(
            'laravel-blade',
            ['require' => ['php' => '>=7.1', 'laravel/framework' => '^5.8']],
        );

        // Each old major raises the PHP floor: 6 and 7 want 7.2, 8 wants 7.3,
        // 9 wants 8.0 and 10 wants 8.1, so PHP hops slip in between the
        // Laravel hops until the pair is supported.
        self::assertSame(
            ['php-71-to-72', 'laravel-5.8-to-6', 'laravel-6-to-7', 'php-72-to-73', 'laravel-7-to-8', 'php-73-to-74', 'php-74-to-80', 'laravel-8-to-9', 'php-80-to-81', 'laravel-9-to-10', 'php-81-to-82', 'phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13', 'php-83-to-84', 'phpunit-12-to-13', 'php-84-to-85'],
            $this->ids($plan),
        );
        self::assertSame('13', $plan->targetLaravel);
    }

    public function test_a_laravel_6_app_starts_one_major_higher(): void
    {
        $plan = $this->planWithComposer(
            'laravel-blade',
            ['require' => ['php' => '>=7.2', 'laravel/framework' => '^6.0']],
        );

        // On PHP 7.2 the first Laravel hop is already free: 6 to 7.
        self::assertSame(
            ['laravel-6-to-7', 'php-72-to-73', 'laravel-7-to-8', 'php-73-to-74', 'php-74-to-80', 'laravel-8-to-9', 'php-80-to-81', 'laravel-9-to-10', 'php-81-to-82', 'phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13', 'php-83-to-84', 'phpunit-12-to-13', 'php-84-to-85'],
            $this->ids($plan),
        );
    }

    public function test_phpunit_below_9_gets_a_manual_step_before_the_first_php_8_hop(): void
    {
        $plan = $this->planWithComposer(
            'laravel-blade',
            [
                'require' => ['php' => '>=7.3', 'laravel/framework' => '^6.0'],
                'require-dev' => ['phpunit/phpunit' => '^7.5'],
            ],
            new PlanOptions(toPhp: '8.4'),
        );

        // PHPUnit 7 cannot run on PHP 8, so the plan carries the manual move to
        // 9 just before the first hop that targets PHP 8.0; from there the
        // normal PHPUnit hops take over.
        self::assertSame(
            ['laravel-6-to-7', 'laravel-7-to-8', 'php-73-to-74', 'phpunit-to-9-manual', 'php-74-to-80', 'laravel-8-to-9', 'php-80-to-81', 'phpunit-9-to-10', 'laravel-9-to-10', 'php-81-to-82', 'phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13', 'php-83-to-84', 'phpunit-12-to-13'],
            $this->ids($plan),
        );
        self::assertCount(1, array_keys($this->ids($plan), 'phpunit-to-9-manual'));
    }

    public function test_an_old_app_never_rests_on_a_pair_laravel_does_not_support(): void
    {
        $plan = $this->plan('laravel-blade', new PlanOptions(fromPhp: '8.1', fromLaravel: '9', toPhp: '8.3', toLaravel: '13'));
        $registry = new HopRegistry();

        foreach ($plan->steps as $step) {
            self::assertTrue($registry->laravelSupportsPhp((string) $step->laravelAfter, (string) $step->phpAfter), $step->hop->id);
        }
        self::assertSame(
            ['laravel-9-to-10', 'php-81-to-82', 'phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13'],
            $this->ids($plan),
        );
    }

    public function test_a_phpunit_9_app_plans_up_to_the_newest_major_its_target_php_runs(): void
    {
        $plan = $this->planWithComposer(
            'raw-php',
            ['require-dev' => ['phpunit/phpunit' => '^9.0']],
            new PlanOptions(toPhp: '8.4'),
        );

        // Target PHP 8.4 runs PHPUnit 13 (floor 8.4), so the plan walks 9 to 13; each
        // PHPUnit hop lands only once a PHP hop has raised the floor high enough.
        self::assertSame(
            ['php-74-to-80', 'php-80-to-81', 'phpunit-9-to-10', 'php-81-to-82', 'phpunit-10-to-11', 'php-82-to-83', 'phpunit-11-to-12', 'php-83-to-84', 'phpunit-12-to-13'],
            $this->ids($plan),
        );
        self::assertSame('13', $plan->targetPhpunit);
    }

    public function test_to_phpunit_stops_the_phpunit_hops_where_asked(): void
    {
        $plan = $this->planWithComposer(
            'raw-php',
            ['require-dev' => ['phpunit/phpunit' => '^9.0']],
            new PlanOptions(toPhp: '8.4', toPhpunit: '11'),
        );

        self::assertSame(
            ['php-74-to-80', 'php-80-to-81', 'phpunit-9-to-10', 'php-81-to-82', 'phpunit-10-to-11', 'php-82-to-83', 'php-83-to-84'],
            $this->ids($plan),
        );
        self::assertSame('11', $plan->targetPhpunit);
    }

    public function test_an_app_already_on_the_newest_phpunit_major_plans_no_phpunit_hop(): void
    {
        $plan = $this->planWithComposer(
            'raw-php',
            ['require' => ['php' => '^8.3'], 'require-dev' => ['phpunit/phpunit' => '^13.0']],
            new PlanOptions(toPhp: '8.4'),
        );

        self::assertSame(['php-83-to-84'], $this->ids($plan));
        foreach ($this->ids($plan) as $id) {
            self::assertStringStartsNotWith('phpunit-', $id);
        }
        self::assertSame('13', $plan->targetPhpunit);
    }

    public function test_a_laravel_target_above_the_apps_phpunit_plans_phpunit_hops_in_laravel_then_phpunit_then_php_order(): void
    {
        $plan = $this->plan('laravel-blade', new PlanOptions(toPhp: '8.4', toLaravel: '13', toPhpunit: '10'));

        // Laravel 13 ships PHPUnit 12, above the app's PHPUnit 10, so the requested
        // target of 10 is raised to 12. Today's order tries a Laravel hop first at
        // every step, then a PHPUnit hop, then a PHP hop.
        self::assertSame('12', $plan->targetPhpunit);
        self::assertSame(
            ['phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13', 'php-83-to-84'],
            $this->ids($plan),
        );
    }

    public function test_the_vue_2_hop_appears_only_for_vue_2_apps(): void
    {
        self::assertContains(HopRegistry::VUE_27_TO_COMPAT_ID, $this->ids($this->plan('vue-spa')));
        self::assertContains(HopRegistry::VUE_COMPAT_CODEMOD_ID, $this->ids($this->plan('vue-spa')));
        self::assertNotContains(HopRegistry::VUE_26_TO_27_ID, $this->ids($this->plan('laravel-inertia-vue')));
        self::assertNotContains(HopRegistry::VUE_27_TO_COMPAT_ID, $this->ids($this->plan('laravel-inertia-vue')));
        self::assertNotContains(HopRegistry::VUE_COMPAT_CODEMOD_ID, $this->ids($this->plan('laravel-inertia-vue')));
    }

    public function test_the_staged_hops_are_automated_and_the_playbook_stays_manual(): void
    {
        $plan = $this->plan('vue-spa');
        $last = $plan->steps[count($plan->steps) - 1];

        self::assertSame(HopRegistry::VUE_COMPAT_CODEMOD_ID, $last->hop->id);
        self::assertFalse($last->hop->isManual());
        self::assertSame([Planner::GATE_TESTS], $last->gates);

        $playbook = (new HopRegistry())->get(HopRegistry::VUE_2_TO_3_ID);
        self::assertTrue($playbook->isManual());
        self::assertSame([HopRegistry::VUE_26_TO_27_ID, HopRegistry::VUE_27_TO_COMPAT_ID, HopRegistry::VUE_COMPAT_CODEMOD_ID], $playbook->aliasOf);
    }

    public function test_apps_with_a_package_json_get_the_node_pin_and_others_do_not(): void
    {
        self::assertContains(HopRegistry::NODE_PIN_ID, $this->ids($this->plan('vue-spa')));
        self::assertContains(HopRegistry::NODE_PIN_ID, $this->ids($this->plan('laravel-blade-vue')));
        self::assertNotContains(HopRegistry::NODE_PIN_ID, $this->ids($this->plan('raw-php')));
        self::assertNotContains(HopRegistry::NODE_PIN_ID, $this->ids($this->plan('laravel-blade')));
    }

    public function test_the_node_pin_comes_after_the_php_hops_and_before_the_vue_playbook(): void
    {
        $ids = $this->ids($this->plan('vue-spa'));
        $pin = array_search(HopRegistry::NODE_PIN_ID, $ids, true);

        self::assertIsInt($pin);
        self::assertStringStartsWith('php-', $ids[$pin - 1]);
        self::assertSame(HopRegistry::VUE_27_TO_COMPAT_ID, $ids[$pin + 1]);
    }

    public function test_a_vue_2_7_app_gets_the_compat_and_codemod_hops(): void
    {
        $vueIds = array_values(array_filter($this->ids($this->plan('vue-spa')), static fn(string $i): bool => str_starts_with($i, 'vue-')));

        self::assertSame([HopRegistry::VUE_27_TO_COMPAT_ID, HopRegistry::VUE_COMPAT_CODEMOD_ID], $vueIds);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function vueTwoConstraintsBelow27(): array
    {
        return ['explicit 2.6' => ['^2.6.14'], 'bare caret 2' => ['^2']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('vueTwoConstraintsBelow27')]
    public function test_a_vue_2_app_below_2_7_gets_all_three_staged_hops_in_order(string $constraint): void
    {
        $dir = $this->copyExample('vue-spa');
        $file = $dir . '/package.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data['dependencies']['vue'] = $constraint;
        file_put_contents($file, (string) json_encode($data));
        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(fromPhp: '8.3', toPhp: '8.3', withNode: true), $this->today());
        $vueIds = array_values(array_filter($this->ids($plan), static fn(string $i): bool => str_starts_with($i, 'vue-')));

        self::assertSame([HopRegistry::VUE_26_TO_27_ID, HopRegistry::VUE_27_TO_COMPAT_ID, HopRegistry::VUE_COMPAT_CODEMOD_ID], $vueIds);
    }

    public function test_skipping_the_playbook_skips_the_staged_hops(): void
    {
        $plan = $this->plan('vue-spa', new PlanOptions(skip: [HopRegistry::VUE_2_TO_3_ID]));
        $ids = $this->ids($plan);

        self::assertNotContains(HopRegistry::VUE_26_TO_27_ID, $ids);
        self::assertNotContains(HopRegistry::VUE_27_TO_COMPAT_ID, $ids);
        self::assertNotContains(HopRegistry::VUE_COMPAT_CODEMOD_ID, $ids);
        self::assertContains(HopRegistry::NODE_PIN_ID, $ids);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nodeEngineFloorsAtOrAboveTheTarget(): array
    {
        $target = (new HopRegistry())->nodePinTarget();

        return ['plain floor' => ['>=' . $target], 'caret' => ['^' . $target], 'wildcard' => [$target . '.x'], 'higher floor' => ['>=' . ((int) $target + 2)]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nodeEngineFloorsAtOrAboveTheTarget')]
    public function test_an_app_already_pinned_to_the_target_or_newer_gets_no_node_pin(string $engine): void
    {
        $dir = $this->copyExample('vue-spa');
        $file = $dir . '/package.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data['engines']['node'] = $engine;
        file_put_contents($file, (string) json_encode($data));

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(), $this->today());

        self::assertNotContains(HopRegistry::NODE_PIN_ID, $this->ids($plan));
    }

    public function test_sesame_swap_is_opt_in_and_goes_last(): void
    {
        $without = $this->plan('laravel-wayne-cas');
        self::assertNotContains('cas-to-sesame', $this->ids($without));
        self::assertStringContainsString('--sesame', implode(' ', $without->warnings));

        $with = $this->plan('laravel-wayne-cas', new PlanOptions(sesame: true));
        $ids = $this->ids($with);
        self::assertSame('cas-to-sesame', $ids[count($ids) - 1]);
    }

    public function test_sesame_without_wayne_cas_is_skipped_with_a_warning(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(sesame: true));

        self::assertNotContains('cas-to-sesame', $this->ids($plan));
        self::assertStringContainsString('wayne-cas', implode(' ', $plan->warnings));
    }

    public function test_sesame_swap_goes_before_the_laravel_11_hop(): void
    {
        $plan = $this->planWithComposer(
            'laravel-wayne-cas',
            ['require' => ['php' => '^8.1', 'laravel/framework' => '^9.0']],
            new PlanOptions(sesame: true, toPhp: '8.4', toLaravel: '12'),
        );

        // The swap needs PHP 8.3, so the PHP hops reach 8.3 first and the swap
        // lands right before the hop from Laravel 10 to 11.
        self::assertSame(
            ['laravel-9-to-10', 'php-81-to-82', 'php-82-to-83', 'cas-to-sesame', 'laravel-10-to-11', 'laravel-11-to-12', 'php-83-to-84'],
            $this->ids($plan),
        );
    }

    public function test_sesame_swap_still_goes_last_when_the_plan_never_passes_laravel_10(): void
    {
        // In the frozen policy Laravel 10 is past security support, so this
        // test extends its dates: the point is a plan whose Laravel hops stop
        // at 10, which keeps the old end-of-plan placement for the swap.
        $policy = $this->policyWith([
            'laravel' => ['10' => ['active_until' => '2026-12-31', 'security_until' => '2027-12-31']],
        ]);
        $dir = $this->copyExample('laravel-wayne-cas');
        $file = $dir . '/composer.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data = array_replace_recursive($data, ['require' => ['php' => '^8.3', 'laravel/framework' => '^10.0']]);
        file_put_contents($file, (string) json_encode($data));

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($policy, new HopRegistry()))->plan($project, new PlanOptions(sesame: true, toPhp: '8.3', toLaravel: '10'), $this->today());

        $ids = $this->ids($plan);
        self::assertSame('cas-to-sesame', $ids[count($ids) - 1]);
        self::assertCount(1, array_keys($ids, 'cas-to-sesame'));
    }

    public function test_wayneui_move_is_opt_in_and_goes_last(): void
    {
        $without = $this->planWithComposer('laravel-blade', ['require' => ['cit-web-infra/wayne-ui' => '^1.0']]);
        self::assertNotContains('wayneui-1-to-2', $this->ids($without));
        self::assertStringContainsString('--wayneui', implode(' ', $without->warnings));

        $with = $this->planWithComposer('laravel-blade', ['require' => ['cit-web-infra/wayne-ui' => '^1.0']], new PlanOptions(wayneui: true));
        $ids = $this->ids($with);
        self::assertSame('wayneui-1-to-2', $ids[count($ids) - 1]);
        self::assertCount(1, array_keys($ids, 'wayneui-1-to-2'));
    }

    public function test_wayneui_move_sits_after_the_last_laravel_hop_and_before_the_first_vue_hop(): void
    {
        // A Laravel app that also carries a Vue 2 front end and WayneUI 1.x.
        // The default plan climbs to the policy top (Laravel 13 here), so the
        // WayneUI move lands and the Vue hops stay in the plan.
        $dir = $this->copyExample('laravel-blade-vue');
        $package = json_decode((string) file_get_contents($dir . '/package.json'), true);
        self::assertIsArray($package);
        $package['dependencies']['vue'] = '^2.7.16';
        file_put_contents($dir . '/package.json', (string) json_encode($package));

        $composer = json_decode((string) file_get_contents($dir . '/composer.json'), true);
        self::assertIsArray($composer);
        $composer['require']['cit-web-infra/wayne-ui'] = '^1.0';
        file_put_contents($dir . '/composer.json', (string) json_encode($composer));

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(wayneui: true), $this->today());
        $ids = $this->ids($plan);

        // Guard against a vacuous pass: the plan must really carry a Laravel
        // hop and a Vue hop for the ordering claim to mean anything.
        $laravelHops = array_filter($ids, static fn(string $id): bool => str_starts_with($id, 'laravel-') && str_contains($id, '-to-'));
        $vueHops = array_filter($ids, static fn(string $id): bool => str_starts_with($id, 'vue-'));
        self::assertNotSame([], $laravelHops, 'Expected at least one Laravel hop in the plan.');
        self::assertNotSame([], $vueHops, 'Expected at least one Vue hop in the plan.');
        self::assertContains('wayneui-1-to-2', $ids);

        $wayneui = array_search('wayneui-1-to-2', $ids, true);
        self::assertIsInt($wayneui);
        foreach ($laravelHops as $i => $id) {
            self::assertGreaterThan($i, $wayneui, "wayneui-1-to-2 should sit after {$id}.");
        }
        $firstVue = (int) array_key_first($vueHops);
        self::assertLessThan($firstVue, $wayneui, 'wayneui-1-to-2 should sit before the first Vue hop.');
    }

    /** @return list<array{string, string}> */
    public static function wayneuiLaravelTargets(): array
    {
        return [['11', '8.4'], ['12', '8.5']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('wayneuiLaravelTargets')]
    public function test_wayneui_move_plans_at_the_end_when_the_plan_reaches_laravel_11_or_newer(string $toLaravel, string $toPhp): void
    {
        $plan = $this->planWithComposer('laravel-blade', ['require' => ['cit-web-infra/wayne-ui' => '^1.0']], new PlanOptions(wayneui: true, toPhp: $toPhp, toLaravel: $toLaravel));
        $ids = $this->ids($plan);

        self::assertSame('wayneui-1-to-2', $ids[count($ids) - 1]);
        self::assertCount(1, array_keys($ids, 'wayneui-1-to-2'));
    }

    public function test_wayneui_move_is_left_out_when_the_plan_ends_below_laravel_11(): void
    {
        $plan = $this->planWithComposer('laravel-blade', ['require' => ['cit-web-infra/wayne-ui' => '^1.0']], new PlanOptions(wayneui: true, toPhp: '8.3', toLaravel: '10'));

        self::assertNotContains('wayneui-1-to-2', $this->ids($plan));
        self::assertContains(
            'WayneUI 2.x needs Laravel 11 or newer; the WayneUI move was left out because the plan ends below that.',
            $plan->warnings,
        );
    }

    public function test_wayneui_move_without_the_package_is_skipped_with_a_warning(): void
    {
        $plan = $this->plan('laravel-blade', new PlanOptions(wayneui: true));

        self::assertNotContains('wayneui-1-to-2', $this->ids($plan));
        self::assertContains(
            'Asked for the WayneUI move, but composer.json does not require cit-web-infra/wayne-ui; skipped.',
            $plan->warnings,
        );
    }

    public function test_only_and_until_select_the_wayneui_hop_like_any_other(): void
    {
        $composer = [
            'require' => ['php' => '^8.4', 'laravel/framework' => '^12.0', 'cit-web-infra/wayne-ui' => '^1.0'],
            'require-dev' => ['phpunit/phpunit' => '^11.0'],
        ];

        $only = $this->planWithComposer('laravel-blade', $composer, new PlanOptions(wayneui: true, toPhp: '8.4', toLaravel: '12', toPhpunit: '11', only: 'wayneui-1-to-2'));
        self::assertSame(['wayneui-1-to-2'], $this->ids($only));

        $until = $this->planWithComposer('laravel-blade', $composer, new PlanOptions(wayneui: true, toPhp: '8.4', toLaravel: '12', toPhpunit: '11', until: 'wayneui-1-to-2'));
        self::assertSame(['wayneui-1-to-2'], $this->ids($until));
    }

    public function test_an_eol_target_plans_with_a_warning_and_stops_early(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(toPhp: '8.1'));

        self::assertSame(['php-74-to-80', 'php-80-to-81'], $this->ids($plan));
        self::assertSame('8.1', $plan->targetPhp);
        self::assertTrue($plan->stopsEarly);
        self::assertContains(
            'PHP 8.1 is past security support since 2025-12-31. Use it only as a stop on the way up.',
            $plan->warnings,
        );
    }

    public function test_an_eol_laravel_target_plans_with_a_warning_and_stops_early(): void
    {
        // Laravel 10 does not run on the default target PHP 8.5, so the plan
        // also stops its PHP hops where Laravel 10 still runs.
        $plan = $this->plan('laravel-blade', new PlanOptions(toPhp: '8.3', toLaravel: '10'));

        self::assertSame('8.3', $plan->targetPhp);
        self::assertSame('10', $plan->targetLaravel);
        self::assertTrue($plan->stopsEarly);
        self::assertContains(
            'Laravel 10 is past security support since 2025-02-04. Use it only as a stop on the way up.',
            $plan->warnings,
        );
    }

    public function test_a_security_only_target_is_allowed_with_a_warning(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(toPhp: '8.3'));

        self::assertStringContainsString('security fixes', implode(' ', $plan->warnings));
    }

    public function test_a_target_ahead_of_the_policy_is_treated_as_current_with_a_warning(): void
    {
        $file = $this->tempDir() . '/ahead.json';
        file_put_contents($file, (string) json_encode([
            'schema_version' => 1,
            'components' => [
                'php' => [
                    'versions' => [
                        '8.1' => ['active_until' => '2023-11-23', 'security_until' => '2024-12-31'],
                        '8.2' => ['active_until' => '2024-12-31', 'security_until' => '2026-12-31'],
                        '8.3' => ['active_until' => '2025-12-31', 'security_until' => '2027-12-31'],
                    ],
                ],
            ],
            'rules' => ['eol_grace_days' => 90],
        ]));
        $project = (new ProjectDetector())->detect($this->example('raw-php'));
        $planner = new Planner(PolicyLocator::locate($file, null), new HopRegistry());

        $plan = $planner->plan($project, new PlanOptions(fromPhp: '8.1', toPhp: '8.4'), $this->today());

        self::assertSame('8.4', $plan->targetPhp);
        self::assertSame(['PHP 8.4 is newer than CREED\'s policy; treated as current.'], $plan->warnings);
    }

    public function test_a_php_laravel_target_pair_that_cannot_exist_is_refused(): void
    {
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('does not run on PHP');
        $this->plan('laravel-blade', new PlanOptions(toPhp: '8.2', toLaravel: '13'));
    }

    /** The frozen fixture policy with PHP 8.6 active, like the policy CREED ships today. */
    private function policyWithPhp86(): Policy
    {
        return $this->policyWith(['php' => ['8.6' => ['active_until' => '2028-12-31', 'security_until' => '2030-12-31']]]);
    }

    /** A copy of the shipped hop data whose laravel_php[$laravel] is [$low, $high]. */
    private function hopData(string $laravel, string $low, string $high): string
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../data/versions.json'), true);
        self::assertIsArray($data);
        $data['laravel_php'][$laravel] = [$low, $high];
        $file = $this->tempDir() . '/versions.json';
        file_put_contents($file, (string) json_encode($data));

        return $file;
    }

    public function test_the_default_plan_stops_at_the_newest_php_the_target_laravel_runs_on(): void
    {
        // The policy supports PHP 8.6 but Laravel 13 lists 8.3 to 8.5: the
        // default target stops at 8.5 instead of refusing the pair nobody asked for.
        $policy = $this->policyWithPhp86();
        $dataFile = $this->hopData('13', '8.3', '8.5');
        $project = (new ProjectDetector())->detect($this->example('laravel-blade'));
        $plan = (new Planner($policy, new HopRegistry($dataFile)))->plan($project, new PlanOptions(), $this->today());

        self::assertSame('8.5', $plan->targetPhp);
        self::assertSame('13', $plan->targetLaravel);
        self::assertSame(
            ['phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13', 'php-83-to-84', 'phpunit-12-to-13', 'php-84-to-85'],
            $this->ids($plan),
        );
        self::assertContains('Laravel 13 does not list PHP 8.6 yet, so the plan stops at PHP 8.5.', $plan->warnings);
    }

    public function test_an_explicit_to_php_the_target_laravel_does_not_run_on_is_still_refused(): void
    {
        $policy = $this->policyWithPhp86();
        $dataFile = $this->hopData('13', '8.3', '8.5');
        $project = (new ProjectDetector())->detect($this->example('laravel-blade'));

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('does not run on PHP');
        (new Planner($policy, new HopRegistry($dataFile)))->plan($project, new PlanOptions(toPhp: '8.6'), $this->today());
    }

    public function test_the_default_plan_reaches_php_8_6_once_laravel_13_lists_it(): void
    {
        $policy = $this->policyWithPhp86();
        $dataFile = $this->hopData('13', '8.3', '8.6');
        $project = (new ProjectDetector())->detect($this->example('laravel-blade'));
        $plan = (new Planner($policy, new HopRegistry($dataFile)))->plan($project, new PlanOptions(), $this->today());

        self::assertSame('8.6', $plan->targetPhp);
        self::assertSame('13', $plan->targetLaravel);
        self::assertSame([], array_filter($plan->warnings, static fn(string $w): bool => str_contains($w, 'does not list PHP')));
    }

    public function test_an_app_already_above_the_laravel_ceiling_keeps_its_php(): void
    {
        // The app runs a PHP newer than any the target Laravel lists: it stays
        // where it is (the plan moves only Laravel) instead of throwing.
        $policy = $this->policyWithPhp86();
        $dataFile = $this->hopData('13', '8.3', '8.5');
        $dir = $this->copyExample('laravel-blade');
        $file = $dir . '/composer.json';
        $composer = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($composer);
        $composer['require']['php'] = '^8.6';
        $composer['require']['laravel/framework'] = '^13.0';
        file_put_contents($file, (string) json_encode($composer));

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($policy, new HopRegistry($dataFile)))->plan($project, new PlanOptions(), $this->today());

        self::assertSame('8.6', $plan->targetPhp);
        self::assertContains('Laravel 13 does not list PHP 8.6 yet; the app stays on PHP 8.6.', $plan->warnings);
    }

    public function test_every_example_plans_against_the_shipped_policy_and_data(): void
    {
        // The test that would have caught the 8.6 default: every example plans
        // with no options against the policy and hop data the package ships,
        // on today's real date.
        $policy = PolicyLocator::locate(null, null);
        $examples = dirname(__DIR__) . '/examples';
        $planned = 0;
        foreach (scandir($examples) ?: [] as $name) {
            if ($name === '.' || $name === '..' || !is_dir("$examples/$name")) {
                continue;
            }
            if (!is_file("$examples/$name/composer.json")) {
                continue;
            }
            $project = (new ProjectDetector())->detect("$examples/$name");
            $plan = (new Planner($policy, new HopRegistry()))->plan($project, new PlanOptions(), new DateTimeImmutable());
            self::assertIsArray($this->ids($plan));
            $planned++;
        }
        self::assertGreaterThanOrEqual(4, $planned, 'At least four examples should have been planned.');
    }

    public function test_an_unknown_laravel_is_named_as_such_not_as_a_bad_pair(): void
    {
        $policy = $this->policyWithPhp86();
        $dataFile = $this->hopData('13', '8.3', '8.5');
        $project = (new ProjectDetector())->detect($this->example('laravel-blade'));

        foreach ([new PlanOptions(toLaravel: 'foo'), new PlanOptions(toPhp: '8.5', toLaravel: 'foo')] as $options) {
            try {
                (new Planner($policy, new HopRegistry($dataFile)))->plan($project, $options, $this->today());
                self::fail('Expected a ToolError.');
            } catch (ToolError $e) {
                self::assertStringContainsString('Laravel foo is not a version the policy supports. Pick one of:', $e->getMessage());
            }
        }
    }

    public function test_planning_stops_with_a_warning_when_rector_has_no_ruleset_for_the_target(): void
    {
        // The data knows Laravel 14 the way a refreshed file would, but rector-laravel ships no
        // LARAVEL_140 set, so the plan must stop at 13 with a warning instead of failing.
        $data = json_decode((string) file_get_contents(__DIR__ . '/../data/versions.json'), true);
        self::assertIsArray($data);
        $data['laravel'][] = '14';
        $data['laravel_php']['14'] = ['8.4', '8.6'];
        $data['laravel_phpunit']['14'] = '13';
        $dataFile = $this->tempDir() . '/versions.json';
        file_put_contents($dataFile, (string) json_encode($data));

        $policy = $this->policyWith([
            'laravel' => ['14' => ['active_until' => '2028-09-01', 'security_until' => '2029-03-01']],
        ]);
        $project = (new ProjectDetector())->detect($this->example('laravel-blade'));
        $plan = (new Planner($policy, new HopRegistry($dataFile)))->plan($project, new PlanOptions(toLaravel: '14'), $this->today());

        self::assertSame(
            ['phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12', 'php-82-to-83', 'phpunit-11-to-12', 'laravel-12-to-13', 'php-83-to-84', 'phpunit-12-to-13', 'php-84-to-85'],
            $this->ids($plan),
        );
        self::assertStringContainsString('no hop for Laravel 14', implode(' ', $plan->warnings));
    }

    public function test_going_backwards_is_refused(): void
    {
        // A target below the app's current PHP is refused, whatever its
        // support state, so use two versions the policy still supports.
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('Target PHP 8.3 is older than the current PHP 8.4.');
        $this->plan('raw-php', new PlanOptions(fromPhp: '8.4', toPhp: '8.3'));
    }

    public function test_unknown_php_versions_are_refused(): void
    {
        $this->expectException(ToolError::class);
        $this->plan('raw-php', new PlanOptions(fromPhp: '9.9'));
    }

    public function test_an_app_already_at_the_target_has_no_steps(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(fromPhp: '8.5', toPhp: '8.5'));

        self::assertSame([], $plan->steps);
        self::assertStringContainsString('Nothing to do', implode(' ', $plan->warnings));
    }

    public function test_an_app_already_at_the_php_target_still_gets_the_node_pin(): void
    {
        $plan = $this->plan('laravel-inertia-vue', new PlanOptions(fromPhp: '8.5', toPhp: '8.5', fromLaravel: '13', toLaravel: '13', withNode: true));

        self::assertSame([HopRegistry::NODE_PIN_ID, HopRegistry::INERTIA_3_ID], $this->ids($plan));
    }

    public function test_bound_targets_leave_out_the_node_hops_with_a_warning(): void
    {
        $plan = $this->plan('vue-spa', new PlanOptions(fromPhp: '8.3', toPhp: '8.3'));
        $ids = $this->ids($plan);

        self::assertNotContains(HopRegistry::NODE_PIN_ID, $ids);
        self::assertNotContains(HopRegistry::VUE_27_TO_COMPAT_ID, $ids);
        self::assertNotContains(HopRegistry::VUE_COMPAT_CODEMOD_ID, $ids);
        self::assertSame([
            'PHP 8.3 only gets security fixes now; a newer version is a better place to stop.',
            'Node front-end hops were left out because you passed a target version: node-pin-24, vue-27-to-compat, vue-compat-codemod. Add --with-node to include them.',
            'Nothing to do: the app is already at the target.',
        ], $plan->warnings);
    }

    public function test_with_node_brings_the_node_hops_back(): void
    {
        $plan = $this->plan('vue-spa', new PlanOptions(fromPhp: '8.3', toPhp: '8.3', withNode: true));

        self::assertSame([HopRegistry::NODE_PIN_ID, HopRegistry::VUE_27_TO_COMPAT_ID, HopRegistry::VUE_COMPAT_CODEMOD_ID], $this->ids($plan));
        self::assertSame(['PHP 8.3 only gets security fixes now; a newer version is a better place to stop.'], $plan->warnings);
    }

    public function test_no_bound_flags_keep_the_node_hops(): void
    {
        $plan = $this->plan('vue-spa');
        $ids = $this->ids($plan);

        self::assertContains(HopRegistry::NODE_PIN_ID, $ids);
        self::assertContains(HopRegistry::VUE_27_TO_COMPAT_ID, $ids);
        self::assertContains(HopRegistry::VUE_COMPAT_CODEMOD_ID, $ids);
        self::assertSame([], array_filter($plan->warnings, static fn(string $w): bool => str_contains($w, '--with-node')));
    }

    public function test_bound_targets_on_an_app_without_a_front_end_earn_no_node_warning(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(toPhp: '8.4'));

        self::assertSame(['php-74-to-80', 'php-80-to-81', 'php-81-to-82', 'php-82-to-83', 'php-83-to-84'], $this->ids($plan));
        self::assertSame([], array_filter($plan->warnings, static fn(string $w): bool => str_contains($w, '--with-node')));
    }

    public function test_an_unknown_php_floor_asks_for_from_php(): void
    {
        $project = (new ProjectDetector())->detect($this->tempDir());

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('--from-php');
        (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(), $this->today());
    }

    public function test_an_unknown_composer_php_floor_blames_composer_json_not_the_flag(): void
    {
        try {
            $this->planWithComposer('raw-php', ['require' => ['php' => '>=5.4']]);
            self::fail('Planning a PHP 5.4 app was refused.');
        } catch (ToolError $e) {
            // The refusal names the source it read the version from, not a flag
            // the developer never passed.
            self::assertStringContainsString('composer.json "5.4"', $e->getMessage());
            self::assertStringNotContainsString('--from-php', $e->getMessage());
        }
    }

    public function test_a_php_55_app_walks_every_hop_to_the_policy_top(): void
    {
        $plan = $this->planWithComposer(
            'raw-php',
            ['require' => ['php' => '>=5.5']],
            new PlanOptions(toPhp: '8.5'),
        );

        // The oldest floor the registry knows: the plan walks every adjacent
        // PHP hop from 5.5 to the policy top and nothing else.
        self::assertSame(
            ['php-55-to-56', 'php-56-to-70', 'php-70-to-71', 'php-71-to-72', 'php-72-to-73', 'php-73-to-74', 'php-74-to-80', 'php-80-to-81', 'php-81-to-82', 'php-82-to-83', 'php-83-to-84', 'php-84-to-85'],
            $this->ids($plan),
        );
    }

    public function test_skip_removes_a_hop_and_renumbers(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(skip: ['php-80-to-81']));

        self::assertNotContains('php-80-to-81', $this->ids($plan));
        self::assertSame(range(1, count($plan->steps)), array_map(static fn($s): int => $s->number, $plan->steps));
    }

    public function test_skip_of_an_unknown_hop_is_refused(): void
    {
        $this->expectException(ToolError::class);
        $this->plan('raw-php', new PlanOptions(skip: ['php-99-to-100']));
    }

    public function test_until_cuts_the_plan_after_the_named_step(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(until: 'php-81-to-82'));

        self::assertSame(['php-74-to-80', 'php-80-to-81', 'php-81-to-82'], $this->ids($plan));
        self::assertSame('8.2', $plan->targetPhp);
        self::assertSame(3, $plan->steps[2]->number);
        self::assertTrue($plan->stopsEarly);
    }

    public function test_until_on_the_last_step_keeps_the_whole_plan(): void
    {
        $full = $this->plan('raw-php');
        $cut = $this->plan('raw-php', new PlanOptions(until: 'php-84-to-85'));

        self::assertSame($this->ids($full), $this->ids($cut));
        self::assertSame('8.5', $cut->targetPhp);
        // The cut lands on the final target, so the run does not stop early.
        self::assertFalse($cut->stopsEarly);
    }

    public function test_until_cuts_a_laravel_plan_midway_and_moves_the_targets(): void
    {
        $plan = $this->plan('laravel-blade', new PlanOptions(until: 'laravel-11-to-12'));

        self::assertSame(['phpunit-10-to-11', 'laravel-10-to-11', 'laravel-11-to-12'], $this->ids($plan));
        self::assertSame('8.2', $plan->targetPhp);
        self::assertSame('12', $plan->targetLaravel);
        self::assertSame('11', $plan->targetPhpunit);
    }

    public function test_until_with_an_id_not_in_the_plan_is_an_error_listing_the_steps(): void
    {
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('--until "php-99-to-100" is not a step in the plan. The plan\'s step ids are: php-74-to-80, php-80-to-81, php-81-to-82, php-82-to-83, php-83-to-84, php-84-to-85.');
        $this->plan('raw-php', new PlanOptions(until: 'php-99-to-100'));
    }

    public function test_until_on_an_empty_plan_is_an_error(): void
    {
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('--until "php-84-to-85" is not a step in the plan. The plan has no steps.');
        $this->plan('raw-php', new PlanOptions(fromPhp: '8.5', toPhp: '8.5', until: 'php-84-to-85'));
    }

    public function test_only_keeps_just_the_first_step(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(only: 'php-74-to-80'));

        self::assertSame(['php-74-to-80'], $this->ids($plan));
        self::assertSame(1, $plan->steps[0]->number);
        self::assertSame('8.0', $plan->targetPhp);
        self::assertTrue($plan->stopsEarly);
    }

    public function test_only_a_later_step_is_refused_naming_what_the_app_is_on(): void
    {
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('--only "php-80-to-81": it starts from PHP 8.0, but the app is on PHP 7.4.');
        $this->plan('raw-php', new PlanOptions(only: 'php-80-to-81'));
    }

    public function test_only_refuses_a_laravel_hop_the_app_is_not_ready_for(): void
    {
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('--only "laravel-12-to-13": it starts from PHP 8.3 and Laravel 12 and PHPUnit 12, but the app is on PHP 8.2 and Laravel 10 and PHPUnit 10.');
        $this->plan('laravel-blade', new PlanOptions(only: 'laravel-12-to-13'));
    }

    public function test_only_runs_a_single_laravel_hop_when_the_app_sits_on_it(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $file = $dir . '/composer.json';
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);
        $data['require']['php'] = '^8.3';
        unset($data['require-dev']['phpunit/phpunit']);
        file_put_contents($file, (string) json_encode($data));

        $project = (new ProjectDetector())->detect($dir);
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(only: 'laravel-10-to-11'), $this->today());

        self::assertSame(['laravel-10-to-11'], $this->ids($plan));
        self::assertSame('8.3', $plan->targetPhp);
        self::assertSame('11', $plan->targetLaravel);
        self::assertNull($plan->targetPhpunit);
        // --only cut the plan down from its full length, so the run stops early.
        self::assertTrue($plan->stopsEarly);
    }

    public function test_only_of_the_whole_plan_does_not_stop_early(): void
    {
        $plan = $this->plan('raw-php', new PlanOptions(fromPhp: '8.4', only: 'php-84-to-85'));

        self::assertSame(['php-84-to-85'], $this->ids($plan));
        // The full plan is the one step --only keeps, so nothing was cut.
        self::assertFalse($plan->stopsEarly);
    }

    public function test_only_and_until_together_are_refused(): void
    {
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('Pass either --until or --only, not both.');
        $this->plan('raw-php', new PlanOptions(until: 'php-80-to-81', only: 'php-74-to-80'));
    }

    public function test_the_plan_follows_the_policy_date(): void
    {
        $project = (new ProjectDetector())->detect($this->example('raw-php'));
        $planner = new Planner($this->policy(), new HopRegistry());

        // In 2030 PHP 8.3 is past security support, so asking for it plans a
        // stop on the way up with a warning instead of refusing.
        $plan = $planner->plan($project, new PlanOptions(toPhp: '8.3'), new \DateTimeImmutable('2030-01-01'));

        self::assertSame('8.3', $plan->targetPhp);
        self::assertTrue($plan->stopsEarly);
        self::assertContains(
            'PHP 8.3 is past security support since 2027-12-31. Use it only as a stop on the way up.',
            $plan->warnings,
        );
    }

    /** Plans the 2012 fixture app (hand-copied Doctrine 2, Smarty 3 and Slim 1, no composer.json). */
    private function planVendored(PlanOptions $options, ?callable $edit = null): Plan
    {
        $dir = $this->tempDir();
        $from = __DIR__ . '/fixtures/vendored-2012';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $target = $dir . substr($file->getPathname(), strlen($from));
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0775, true);
            }
            copy($file->getPathname(), $target);
        }
        if ($edit !== null) {
            $edit($dir);
        }

        return (new Planner($this->policy(), new HopRegistry()))->plan((new ProjectDetector())->detect($dir), $options, $this->today());
    }

    public function test_the_vendored_move_lands_right_after_the_php_hop_that_reaches_its_floor(): void
    {
        $plan = $this->planVendored(new PlanOptions(fromPhp: '5.6', toPhp: '8.1', vendored: true));

        self::assertSame(['php-56-to-70', 'php-70-to-71', 'php-71-to-72', 'php-72-to-73', 'php-73-to-74', 'vendored-to-composer', 'php-74-to-80', 'php-80-to-81'], $this->ids($plan));
        $step = $plan->steps[5];
        self::assertSame(['7.4', '7.4'], [$step->phpBefore, $step->phpAfter]);
        self::assertSame(['target-image-tests'], $step->gates);
        self::assertFalse($step->hop->isManual());
    }

    public function test_the_vendored_move_goes_first_when_the_app_already_runs_on_its_floor(): void
    {
        $plan = $this->planVendored(new PlanOptions(fromPhp: '7.4', toPhp: '8.0', vendored: true));

        self::assertSame(['vendored-to-composer', 'php-74-to-80'], $this->ids($plan));
    }

    public function test_without_vendored_the_plan_suggests_the_flag(): void
    {
        $plan = $this->planVendored(new PlanOptions(fromPhp: '7.4', toPhp: '8.0'));

        self::assertSame(['php-74-to-80'], $this->ids($plan));
        self::assertContains('The app hand-copied Doctrine, Slim and Smarty into vendor/. Add --vendored to plan the move to Composer.', $plan->warnings);
    }

    public function test_the_vendored_move_is_left_out_when_the_plan_ends_below_its_floor(): void
    {
        $plan = $this->planVendored(new PlanOptions(fromPhp: '5.6', toPhp: '7.3', vendored: true));

        self::assertNotContains('vendored-to-composer', $this->ids($plan));
        self::assertContains('Moving Doctrine 2.2.2, Slim 1.6.0 and Smarty 3.1.8 to Composer needs PHP 7.4 or newer; the vendored move was left out because the plan ends below that.', $plan->warnings);
    }

    public function test_a_stop_sign_leaves_the_vendored_move_out_and_names_it(): void
    {
        $plan = $this->planVendored(new PlanOptions(fromPhp: '7.4', toPhp: '8.0', vendored: true), static function (string $dir): void {
            file_put_contents($dir . '/hooks.php', "<?php\n\$app->hook('slim.before', function () {});\n");
        });

        self::assertSame(['php-74-to-80'], $this->ids($plan));
        self::assertContains('The vendored-to-composer hop was left out: Booster will not guess past this stop sign. Fix it and plan again:', $plan->warnings);
        self::assertContains("Stop sign: hooks.php:2 calls \$app->hook(), which the Slim 1 bridge does not carry: \$app->hook('slim.before', function () {});", $plan->warnings);
    }

    public function test_the_vendored_move_can_be_skipped_and_says_so_when_nothing_is_there(): void
    {
        $skipped = $this->planVendored(new PlanOptions(fromPhp: '7.4', toPhp: '8.0', vendored: true, skip: ['vendored-to-composer']));
        self::assertSame(['php-74-to-80'], $this->ids($skipped));

        $plan = $this->plan('raw-php', new PlanOptions(toPhp: '8.0', vendored: true));
        self::assertContains('Asked for the vendored move, but found no hand-copied Doctrine 2, Smarty 3 or Slim 1 under vendor/; skipped.', $plan->warnings);
    }

    public function test_a_cakephp_43_app_stays_on_the_php_its_line_runs_on(): void
    {
        // With the 4.6 hop skipped, PHP climbs only to the 4.3 line's ceiling
        // and holds there. (Without --skip the hop is deferred to PHP 7.4; see
        // test_cakephp_43_on_73_plans_php_74_then_the_4_6_hop.)
        $plan = $this->frameworkPlan('cakephp', '4.3', '7.3', options: new PlanOptions(toPhp: '8.5', skip: [HopRegistry::CAKEPHP_4_TO_46_ID]));

        self::assertSame(['php-73-to-74', 'php-74-to-80', 'php-80-to-81'], $this->ids($plan));
        self::assertTrue($plan->stopsEarly);
        self::assertSame([
            'CakePHP 4.3 runs on PHP 7.2 to 8.1, so PHP stays at 8.1 until the cakephp-4-to-4.6 hop runs; see docs/guides/framework-hops.md.',
        ], $plan->warnings);
    }

    public function test_a_cakephp_45_app_climbs_to_its_lines_ceiling_and_stops(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.5', '8.1', options: new PlanOptions(toPhp: '8.5', skip: [HopRegistry::CAKEPHP_4_TO_46_ID]));

        self::assertSame(['php-81-to-82', 'php-82-to-83'], $this->ids($plan));
        self::assertTrue($plan->stopsEarly);
        self::assertContains('CakePHP 4.5 runs on PHP 7.4 to 8.3, so PHP stays at 8.3 until the cakephp-4-to-4.6 hop runs; see docs/guides/framework-hops.md.', $plan->warnings);
        self::assertSame('4.5', $plan->steps[0]->frameworkBefore);
        self::assertSame('4.5', $plan->steps[0]->frameworkAfter);
        self::assertSame('4.5', $plan->steps[0]->toArray()['framework_before']);
    }

    public function test_a_slim_app_above_its_lines_ceiling_warns_about_the_pair_and_holds(): void
    {
        $plan = $this->frameworkPlan('slim', '3.12', '7.4', options: new PlanOptions(toPhp: '8.5', skip: [HopRegistry::SLIM_3_TO_4_ID]));

        self::assertSame([], $this->ids($plan));
        self::assertTrue($plan->stopsEarly);
        self::assertContains('Slim 3.12 does not list PHP 7.4 (it runs on 5.5 to 7.3); the plan assumes the app really runs on that pair.', $plan->warnings);
        self::assertContains('Slim 3.12 runs on PHP 5.5 to 7.3, so PHP stays at 7.4 until the slim-3-to-4 hop runs; see docs/guides/framework-hops.md.', $plan->warnings);
    }

    public function test_an_unknown_cakephp_line_plans_no_php_hop_and_names_the_tables_span(): void
    {
        $plan = $this->frameworkPlan('cakephp', '2.10', '8.1', '8.5');

        self::assertSame([], $this->ids($plan));
        self::assertTrue($plan->stopsEarly);
        self::assertContains('Booster does not know CakePHP 2.10 (it knows 3.10 to 5.4), so it plans no PHP hop for this app; see docs/guides/framework-hops.md.', $plan->warnings);
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('runs on PHP', $warning);
        }
    }

    public function test_a_framework_line_that_reaches_the_target_plans_every_php_hop(): void
    {
        $slim = $this->frameworkPlan('slim', '4.15', '8.3', '8.5');
        self::assertSame(['php-83-to-84', 'php-84-to-85'], $this->ids($slim));
        self::assertFalse($slim->stopsEarly);
        self::assertSame([], $slim->warnings);

        $cake = $this->frameworkPlan('cakephp', '5.4', '8.2', '8.5');
        self::assertSame(['php-82-to-83', 'php-83-to-84', 'php-84-to-85'], $this->ids($cake));
        self::assertFalse($cake->stopsEarly);
        self::assertSame([], $cake->warnings);
    }

    public function test_a_plan_step_carries_the_framework_line_in_its_array(): void
    {
        $step = new PlanStep(1, (new HopRegistry())->get('php-81-to-82'), '8.1', '8.2', null, null, null, null, ['target-image-tests'], '4.3', '4.3');
        $array = $step->toArray();

        self::assertSame('4.3', $array['framework_before']);
        self::assertSame('4.3', $array['framework_after']);
    }

    public function test_a_plan_step_without_a_framework_keeps_its_array_shape(): void
    {
        $step = new PlanStep(1, (new HopRegistry())->get('php-81-to-82'), '8.1', '8.2', null, null, null, null, ['target-image-tests']);
        $array = $step->toArray();

        self::assertArrayNotHasKey('framework_before', $array);
        self::assertArrayNotHasKey('framework_after', $array);
    }

    public function test_to_cakephp_resolves_major_only_input(): void
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.1',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: 'cakephp',
            frameworkVersion: '4.5',
        );
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(toCakephp: '5'), $this->today());

        self::assertSame('5.4', $plan->frameworkTarget);
    }

    public function test_to_cakephp_rejects_a_slim_app(): void
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.3',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: 'slim',
            frameworkVersion: '4.15',
        );

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('--to-cakephp needs a CakePHP app, but this app is Slim.');
        (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(toCakephp: '5'), $this->today());
    }

    public function test_to_cakephp_rejects_an_unknown_line(): void
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.1',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: 'cakephp',
            frameworkVersion: '4.5',
        );

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('CakePHP 6 is outside what Booster can plan (it plans to 4.6 or 5.4).');
        (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(toCakephp: '6'), $this->today());
    }

    public function test_to_cakephp_older_than_current_errors(): void
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.2',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: 'cakephp',
            frameworkVersion: '5.4',
        );

        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('Target CakePHP 4.6 is older than the current CakePHP 5.4.');
        (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(toCakephp: '4.6'), $this->today());
    }

    public function test_to_slim_defaults_to_the_newest_line(): void
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.3',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: 'slim',
            frameworkVersion: '3.12',
        );
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(), $this->today());

        self::assertSame('4.15', $plan->frameworkTarget);
    }

    public function test_framework_target_is_in_plan_json_only_for_framework_apps(): void
    {
        $frameworkProject = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.3',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: 'slim',
            frameworkVersion: '4.15',
        );
        $frameworkPlan = (new Planner($this->policy(), new HopRegistry()))->plan($frameworkProject, new PlanOptions(), $this->today());
        $frameworkArray = $frameworkPlan->toArray();
        self::assertArrayHasKey('framework_target', $frameworkArray);
        self::assertSame('4.15', $frameworkArray['framework_target']);

        $plainPlan = $this->plan('raw-php');
        $plainArray = $plainPlan->toArray();
        self::assertArrayNotHasKey('framework_target', $plainArray);
    }

    public function test_unknown_framework_holds_php_hops(): void
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.1',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: 'laravel-ish',
            frameworkVersion: null,
        );
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(toPhp: '8.5'), $this->today());

        self::assertSame([], $this->ids($plan));
        self::assertTrue($plan->stopsEarly);
        self::assertContains(
            'Booster has no hops for the laravel-ish framework yet, so it plans no PHP hop for this app; see docs/guides/framework-hops.md.',
            $plan->warnings,
        );
    }

    public function test_no_framework_keeps_planning_php_hops(): void
    {
        $project = new Project(
            path: $this->tempDir(),
            hasComposer: true,
            phpVersion: '8.1',
            laravelMajor: null,
            phpunitMajor: null,
            vueMajor: null,
            type: AppType::RawPhp,
            usesWayneCas: false,
            hasTestScript: false,
            framework: null,
            frameworkVersion: null,
        );
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan($project, new PlanOptions(toPhp: '8.5'), $this->today());

        self::assertNotSame([], $this->ids($plan));
        self::assertStringStartsWith('php-', $this->ids($plan)[0]);
    }

    /**
     * Each step as "hop php-before>php-after fw-before>fw-after", so a
     * framework plan reads in one line per step.
     *
     * @return list<string>
     */
    private function frameworkCourse(Plan $plan): array
    {
        return array_map(
            static fn(PlanStep $s): string => sprintf('%s %s>%s %s>%s', $s->hop->id, $s->phpBefore, $s->phpAfter, $s->frameworkBefore, $s->frameworkAfter),
            $plan->steps,
        );
    }

    public function test_cakephp_43_on_81_plans_4_6_then_php_8_2_then_5_4_then_php_8_5(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.3', '8.1', '8.5');

        self::assertSame([
            'cakephp-4-to-4.6 8.1>8.1 4.3>4.6',
            'php-81-to-82 8.1>8.2 4.6>4.6',
            'cakephp-4.6-to-5 8.2>8.2 4.6>5.4',
            'php-82-to-83 8.2>8.3 5.4>5.4',
            'php-83-to-84 8.3>8.4 5.4>5.4',
            'php-84-to-85 8.4>8.5 5.4>5.4',
        ], $this->frameworkCourse($plan));
        self::assertSame('5.4', $plan->frameworkTarget);
        self::assertFalse($plan->stopsEarly);
        self::assertSame([], $plan->warnings);
    }

    // CAKE-2: CakePHP 4's TestCase cannot load on PHPUnit 10 (assertDirectoryDoesNotExist is final there).
    public function test_cakephp_4_on_phpunit_9_holds_phpunit_until_the_5_step_moves_it_to_11(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.4', '8.1', '8.5', phpunit: '9');

        self::assertSame([
            'cakephp-4-to-4.6', 'php-81-to-82', 'cakephp-4.6-to-5', 'php-82-to-83',
            'phpunit-11-to-12', 'php-83-to-84', 'phpunit-12-to-13', 'php-84-to-85',
        ], $this->ids($plan));
        self::assertNotContains('phpunit-9-to-10', $this->ids($plan));
        self::assertNotContains('phpunit-10-to-11', $this->ids($plan));
        $five = $plan->steps[2];
        self::assertSame(['9', '11'], [$five->phpunitBefore, $five->phpunitAfter]);
    }

    public function test_cakephp_4_staying_on_4_keeps_phpunit_9_and_says_why(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.5', '8.1', options: new PlanOptions(toPhp: '8.5', toCakephp: '4'), phpunit: '9');

        self::assertSame(['cakephp-4-to-4.6', 'php-81-to-82', 'php-82-to-83', 'php-83-to-84', 'php-84-to-85'], $this->ids($plan));
        self::assertContains('CakePHP 4.5 tests run on PHPUnit 9 at most, so PHPUnit stays on 9 until the move to CakePHP 5.', $plan->warnings);
    }

    public function test_cakephp_45_on_81_to_cakephp_4_stops_on_4_6(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.5', '8.1', options: new PlanOptions(toPhp: '8.5', toCakephp: '4'));

        self::assertSame('4.6', $plan->frameworkTarget);
        self::assertSame(['cakephp-4-to-4.6', 'php-81-to-82', 'php-82-to-83', 'php-83-to-84', 'php-84-to-85'], $this->ids($plan));
        self::assertNotContains(HopRegistry::CAKEPHP_46_TO_5_ID, $this->ids($plan));
        self::assertSame('4.6', $plan->steps[count($plan->steps) - 1]->frameworkAfter);
        self::assertSame(['Stopping on CakePHP 4.6 as asked; it still runs on PHP 8.5, but 4.x is end of life, so plan the 5 step soon.'], $plan->warnings);
    }

    public function test_cakephp_46_on_83_plans_the_5_hop_immediately(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.6', '8.3', '8.5');

        self::assertSame([
            'cakephp-4.6-to-5 8.3>8.3 4.6>5.4',
            'php-83-to-84 8.3>8.4 5.4>5.4',
            'php-84-to-85 8.4>8.5 5.4>5.4',
        ], $this->frameworkCourse($plan));
        self::assertSame([Planner::GATE_TESTS], $plan->steps[0]->gates);
        self::assertSame([], $plan->warnings);
    }

    public function test_cakephp_5_hop_waits_for_php_8_2(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.6', '8.0', '8.5');

        self::assertSame([
            'php-80-to-81 8.0>8.1 4.6>4.6',
            'php-81-to-82 8.1>8.2 4.6>4.6',
            'cakephp-4.6-to-5 8.2>8.2 4.6>5.4',
            'php-82-to-83 8.2>8.3 5.4>5.4',
            'php-83-to-84 8.3>8.4 5.4>5.4',
            'php-84-to-85 8.4>8.5 5.4>5.4',
        ], $this->frameworkCourse($plan));
    }

    public function test_cakephp_5_hop_is_dropped_when_target_php_is_below_8_2(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.6', '8.0', '8.1');

        self::assertSame(['php-80-to-81'], $this->ids($plan));
        self::assertContains('CakePHP 5.4 needs PHP 8.2 or newer, so the CakePHP 5 step is not planned.', $plan->warnings);
        self::assertSame('4.6', $plan->steps[0]->frameworkAfter);
    }

    public function test_slim_312_on_74_plans_the_slim_hop_then_php_8_5(): void
    {
        $plan = $this->frameworkPlan('slim', '3.12', '7.4', '8.5');

        self::assertSame([
            'slim-3-to-4 7.4>7.4 3.12>4.15',
            'php-74-to-80 7.4>8.0 4.15>4.15',
            'php-80-to-81 8.0>8.1 4.15>4.15',
            'php-81-to-82 8.1>8.2 4.15>4.15',
            'php-82-to-83 8.2>8.3 4.15>4.15',
            'php-83-to-84 8.3>8.4 4.15>4.15',
            'php-84-to-85 8.4>8.5 4.15>4.15',
        ], $this->frameworkCourse($plan));
        self::assertFalse($plan->stopsEarly);
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('PHP stays at', $warning);
        }
    }

    public function test_a_slim_3_app_with_no_psr4_entry_gets_the_stop_sign_in_the_plan(): void
    {
        // Bug 1 (proof run 2026-11-20): the official Slim 3 skeleton has only
        // autoload-dev, so the hop refused at run time while plan said nothing.
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', (string) json_encode([
            'require' => ['php' => '>=5.6', 'slim/slim' => '^3.1', 'slim/php-view' => '^2.0', 'monolog/monolog' => '^1.17'],
            'require-dev' => ['phpunit/phpunit' => '>=5.0'],
            'autoload-dev' => ['psr-4' => ['Tests\\' => 'tests/']],
        ]));
        $project = new Project(path: $dir, hasComposer: true, phpVersion: '7.4', laravelMajor: null, phpunitMajor: null, vueMajor: null, type: AppType::RawPhp, usesWayneCas: false, hasTestScript: false, framework: 'slim', frameworkVersion: '3.12');
        $planner = new Planner($this->policy(), new HopRegistry());

        $plan = $planner->plan($project, new PlanOptions(toPhp: '8.5'), $this->today());

        self::assertContains(HopRegistry::SLIM_3_TO_4_ID, $this->ids($plan));
        self::assertContains('Stop sign: The app has no PSR-4 autoload entry to put the Slim 4 glue in. The slim-3-to-4 step will stop there. Add one to composer.json first (for example "autoload": {"psr-4": {"App\\\\": "src/"}}), run composer dump-autoload and commit.', $plan->warnings);

        // With the one-line fix a developer makes, the warning is gone.
        file_put_contents($dir . '/composer.json', (string) json_encode(['require' => ['slim/slim' => '^3.1'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]]));
        $fixed = $planner->plan($project, new PlanOptions(toPhp: '8.5'), $this->today());
        self::assertSame([], preg_grep('/PSR-4/', $fixed->warnings));

        // A plan that never reaches the Slim hop does not warn about it.
        file_put_contents($dir . '/composer.json', (string) json_encode(['require' => ['slim/slim' => '^3.1']]));
        $held = $planner->plan($project, new PlanOptions(toPhp: '8.5', skip: [HopRegistry::SLIM_3_TO_4_ID]), $this->today());
        self::assertSame([], preg_grep('/PSR-4/', $held->warnings));
    }

    public function test_slim_312_on_73_moves_php_to_7_4_first(): void
    {
        $plan = $this->frameworkPlan('slim', '3.12', '7.3', '8.0');

        self::assertSame([
            'php-73-to-74 7.3>7.4 3.12>3.12',
            'slim-3-to-4 7.4>7.4 3.12>4.15',
            'php-74-to-80 7.4>8.0 4.15>4.15',
        ], $this->frameworkCourse($plan));
    }

    public function test_slim_to_3_13_is_refused(): void
    {
        $this->expectException(ToolError::class);
        $this->expectExceptionMessage('--to-slim 3.13 is not supported yet: Booster moves Slim 3 apps to Slim 4.15.');
        $this->frameworkPlan('slim', '3.12', '7.3', options: new PlanOptions(toPhp: '8.0', toSlim: '3.13'));
    }

    public function test_cakephp_3_still_gets_the_no_hop_yet_warning(): void
    {
        $plan = $this->frameworkPlan('cakephp', '3.10', '7.4', '8.5');

        self::assertSame([], $this->ids($plan));
        self::assertTrue($plan->stopsEarly);
        self::assertContains('CakePHP 3.10 runs on PHP 5.6 to 7.4, so PHP stays at 7.4. Booster has no CakePHP hop yet; see docs/guides/framework-hops.md.', $plan->warnings);
    }

    public function test_a_slim_4_minor_says_the_move_to_4_15_is_by_hand(): void
    {
        // The slim-3-to-4 hop exists, so "Booster has no Slim hop yet" was
        // untrue for a Slim 4 app below 4.15 (proof run, 2026-11-20).
        $plan = $this->frameworkPlan('slim', '4.10', '8.1', '8.5');

        self::assertSame([], $this->ids($plan));
        self::assertTrue($plan->stopsEarly);
        self::assertContains("Slim 4.10 runs on PHP 7.4 to 8.1, so PHP stays at 8.1. Booster's slim-3-to-4 hop moves Slim 3 only; there is no hop from Slim 4.10 to 4.15, so move Slim to 4.15 by hand; see docs/guides/framework-hops.md.", $plan->warnings);
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('no Slim hop', $warning);
        }
    }

    public function test_an_unlocked_framework_constraint_plans_on_the_line_composer_installs(): void
    {
        // The public slim-skeleton 4.5.0 asks for slim/slim ^4.10 with no
        // lock. Composer installs 4.15 there, which runs on PHP 8.5, but the
        // plan read the floor (4.10, up to PHP 8.1) and a --to-php 8.5 run
        // stopped at 8.1 (2026-11-20).
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', (string) json_encode(['require' => ['php' => '^7.4 || ^8.0', 'slim/slim' => '^4.10']]));
        $plan = (new Planner($this->policy(), new HopRegistry()))->plan((new ProjectDetector())->detect($dir), new PlanOptions(toPhp: '8.5'), $this->today());

        self::assertSame(['php-74-to-80', 'php-80-to-81', 'php-81-to-82', 'php-82-to-83', 'php-83-to-84', 'php-84-to-85'], $this->ids($plan));
        self::assertFalse($plan->stopsEarly);
        self::assertSame('4.15', $plan->steps[0]->frameworkBefore);
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('PHP stays at', $warning);
        }

        // A lock says what is installed, so a locked 4.10 still holds at 8.1.
        file_put_contents($dir . '/composer.lock', (string) json_encode(['packages' => [['name' => 'slim/slim', 'version' => '4.10.0']]]));
        $locked = (new Planner($this->policy(), new HopRegistry()))->plan((new ProjectDetector())->detect($dir), new PlanOptions(toPhp: '8.5'), $this->today());
        self::assertSame(['php-74-to-80', 'php-80-to-81'], $this->ids($locked));
        self::assertTrue($locked->stopsEarly);

        // A constraint that pins the minor keeps its line.
        file_put_contents($dir . '/composer.json', (string) json_encode(['require' => ['php' => '^7.4 || ^8.0', 'slim/slim' => '4.10.*']]));
        unlink($dir . '/composer.lock');
        $pinned = (new Planner($this->policy(), new HopRegistry()))->plan((new ProjectDetector())->detect($dir), new PlanOptions(toPhp: '8.5'), $this->today());
        self::assertSame('4.10', $pinned->steps[0]->frameworkBefore);
        self::assertTrue($pinned->stopsEarly);
    }

    public function test_a_dependency_that_refuses_the_next_phpunit_holds_phpunit_there(): void
    {
        // slim-skeleton 4.5.0's phpstan-prophecy ^1.0.0: had every 1.x
        // release conflicted with PHPUnit 12, the phpunit-11-to-12 step
        // could only have failed its composer update (2026-11-20).
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', (string) json_encode([
            'require' => ['php' => '^8.3'],
            'require-dev' => ['phpunit/phpunit' => '^11.0', 'acme/phpstan-ext' => '^1.0'],
        ]));
        $document = static fn(array $conflicts): array => [
            'packages' => ['acme/phpstan-ext' => array_map(
                static fn(string $version, string $conflict): array => ['name' => 'acme/phpstan-ext', 'version' => $version, 'conflict' => ['phpunit/phpunit' => $conflict]],
                array_keys($conflicts),
                array_values($conflicts),
            )],
        ];
        $url = 'https://repo.packagist.org/p2/acme/phpstan-ext.json';
        $plan = function (array $conflicts, PlanOptions $options) use ($dir, $document, $url): Plan {
            $fetcher = new FixturePackageFetcher([$url => $document($conflicts)]);

            return (new Planner($this->policy(), new HopRegistry(), $fetcher))->plan((new ProjectDetector())->detect($dir), $options, $this->today());
        };

        $held = $plan(['2.0.0' => '>=14.0.0', '1.0.2' => '<6.0.0 || >=12.0.0', '1.0.1' => '>=10.0.0'], new PlanOptions(toPhp: '8.5'));
        self::assertSame(['php-83-to-84', 'php-84-to-85'], $this->ids($held));
        self::assertSame('11', $held->targetPhpunit);
        self::assertContains('acme/phpstan-ext ^1.0 holds PHPUnit at 11: no release that constraint allows installs next to PHPUnit 12 (the newest, 1.0.2, conflicts with phpunit/phpunit <6.0.0 || >=12.0.0). Raise acme/phpstan-ext in composer.json to a release that does, then run again.', $held->warnings);

        // Asked for by name, the step stays, with the reason it will fail.
        $asked = $plan(['1.0.2' => '<6.0.0 || >=12.0.0'], new PlanOptions(toPhp: '8.5', toPhpunit: '12'));
        self::assertContains('phpunit-11-to-12', $this->ids($asked));
        self::assertContains('acme/phpstan-ext ^1.0 allows PHPUnit 11 at most (the newest, 1.0.2, conflicts with phpunit/phpunit <6.0.0 || >=12.0.0), so the PHPUnit 12 step fails its composer update unless you raise acme/phpstan-ext first.', $asked->warnings);

        // One allowed release is enough: the gate's update can move to it.
        $free = $plan(['1.0.2' => '<6.0.0 || >=12.0.0', '1.0.0' => '<6.0.0,>=10.0.0'], new PlanOptions(toPhp: '8.5'));
        self::assertSame(['phpunit-11-to-12', 'php-83-to-84', 'phpunit-12-to-13', 'php-84-to-85'], $this->ids($free));
        self::assertSame('13', $free->targetPhpunit);
    }

    public function test_framework_hold_warning_is_gone_when_a_hop_exists(): void
    {
        // On main before the framework hops, CakePHP 4.5 on 8.1 held at 8.3
        // with "Booster has no CakePHP hop yet".
        foreach ([['cakephp', '4.5', '8.1'], ['slim', '3.12', '7.4'], ['cakephp', '4.6', '8.0']] as [$framework, $line, $php]) {
            $plan = $this->frameworkPlan($framework, $line, $php, '8.5');

            self::assertFalse($plan->stopsEarly, $framework . ' ' . $line);
            foreach ($plan->warnings as $warning) {
                self::assertStringNotContainsString('hop yet', $warning);
                self::assertStringNotContainsString('PHP stays at', $warning);
            }
            self::assertSame('php-84-to-85', $this->ids($plan)[count($plan->steps) - 1]);
        }
    }

    public function test_skip_drops_the_cakephp_5_hop(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.6', '8.3', options: new PlanOptions(toPhp: '8.5', skip: [HopRegistry::CAKEPHP_46_TO_5_ID]));

        self::assertSame([
            'php-83-to-84 8.3>8.4 4.6>4.6',
            'php-84-to-85 8.4>8.5 4.6>4.6',
        ], $this->frameworkCourse($plan));

        // --until stops the CakePHP 4.3 course after the 4.6 hop.
        $until = $this->frameworkPlan('cakephp', '4.3', '8.1', options: new PlanOptions(toPhp: '8.5', until: HopRegistry::CAKEPHP_4_TO_46_ID));
        self::assertSame(['cakephp-4-to-4.6'], $this->ids($until));
        self::assertTrue($until->stopsEarly);
    }

    public function test_php_steps_after_the_hop_carry_the_new_framework_line(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.5', '8.1', '8.5');

        $frameworkSteps = array_values(array_filter($plan->steps, static fn(PlanStep $s): bool => $s->hop->kind === HopKind::Framework));
        self::assertCount(2, $frameworkSteps);
        foreach ($frameworkSteps as $step) {
            self::assertSame($step->phpBefore, $step->phpAfter, 'a framework hop leaves PHP where it is');
            self::assertNotSame($step->frameworkBefore, $step->frameworkAfter);
        }
        self::assertSame(['4.5', '4.6'], [$frameworkSteps[0]->frameworkBefore, $frameworkSteps[0]->frameworkAfter]);
        self::assertSame(['4.6', '5.4'], [$frameworkSteps[1]->frameworkBefore, $frameworkSteps[1]->frameworkAfter]);

        $line = '4.5';
        foreach ($plan->steps as $step) {
            self::assertSame($line, $step->frameworkBefore, $step->hop->id);
            $line = (string) $step->frameworkAfter;
        }
        self::assertSame('5.4', $line);
        $array = $plan->steps[1]->toArray();
        self::assertSame(['4.6', '4.6'], [$array['framework_before'], $array['framework_after']]);
    }

    public function test_cakephp_43_on_73_plans_php_74_then_the_4_6_hop(): void
    {
        // CakePHP 4.6 needs PHP 7.4, and 4.3 runs up to 8.1, so the hop is
        // deferred until the PHP hop that lands on 7.4, not dropped.
        $plan = $this->frameworkPlan('cakephp', '4.3', '7.3', '8.5');

        self::assertSame([
            'php-73-to-74 7.3>7.4 4.3>4.3',
            'cakephp-4-to-4.6 7.4>7.4 4.3>4.6',
        ], array_slice($this->frameworkCourse($plan), 0, 2));
        self::assertSame('php-74-to-80 7.4>8.0 4.6>4.6', $this->frameworkCourse($plan)[2]);
        foreach ($plan->warnings as $warning) {
            self::assertStringNotContainsString('move PHP first', $warning);
            self::assertStringNotContainsString('PHP stays at', $warning);
        }
    }

    public function test_cakephp_43_on_73_reaches_5_4_and_php_8_5(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.3', '7.3', '8.5');

        self::assertSame([
            'php-73-to-74 7.3>7.4 4.3>4.3',
            'cakephp-4-to-4.6 7.4>7.4 4.3>4.6',
            'php-74-to-80 7.4>8.0 4.6>4.6',
            'php-80-to-81 8.0>8.1 4.6>4.6',
            'php-81-to-82 8.1>8.2 4.6>4.6',
            'cakephp-4.6-to-5 8.2>8.2 4.6>5.4',
            'php-82-to-83 8.2>8.3 5.4>5.4',
            'php-83-to-84 8.3>8.4 5.4>5.4',
            'php-84-to-85 8.4>8.5 5.4>5.4',
        ], $this->frameworkCourse($plan));
        self::assertSame('5.4', $plan->frameworkTarget);
        self::assertFalse($plan->stopsEarly);
        self::assertSame([], $plan->warnings);
    }

    public function test_cakephp_hop_is_still_dropped_when_target_php_is_below_7_4(): void
    {
        // The plan ends on PHP 7.3, below the 4.6 floor: no deferral, the
        // hop is left out with the old warning.
        $plan = $this->frameworkPlan('cakephp', '4.3', '7.2', '7.3');

        self::assertSame(['php-72-to-73'], $this->ids($plan));
        self::assertNotContains(HopRegistry::CAKEPHP_4_TO_46_ID, $this->ids($plan));
        self::assertContains('CakePHP 4.6 does not run on PHP 7.2; move PHP first.', $plan->warnings);
        self::assertSame('4.3', $plan->steps[0]->frameworkAfter);
    }

    public function test_cakephp_4_6_hop_deferred_still_respects_skip(): void
    {
        $plan = $this->frameworkPlan('cakephp', '4.3', '7.3', options: new PlanOptions(toPhp: '8.5', skip: [HopRegistry::CAKEPHP_4_TO_46_ID]));

        self::assertNotContains(HopRegistry::CAKEPHP_4_TO_46_ID, $this->ids($plan));
        self::assertNotContains(HopRegistry::CAKEPHP_46_TO_5_ID, $this->ids($plan));
        self::assertSame('php-80-to-81', $this->ids($plan)[count($plan->steps) - 1]);
        foreach ($plan->steps as $step) {
            self::assertSame('4.3', $step->frameworkAfter, $step->hop->id);
        }
        self::assertTrue($plan->stopsEarly);
        self::assertNotContains('CakePHP 4.6 does not run on PHP 7.3; move PHP first.', $plan->warnings);
    }

    public function test_a_fresh_raw_app_hears_its_hops_can_wait(): void
    {
        // A brand-new Sourdough raw app: PHP 8.3 and PHPUnit 11. The fixture
        // policy supports PHP 8.3 to 2027-12-31, so every hop stays in the
        // plan and the header says they can wait. Fresh dough proofs slowly.
        $plan = $this->planWithComposer('raw-php', ['require' => ['php' => '^8.3'], 'require-dev' => ['phpunit/phpunit' => '^11.5']]);
        $note = 'Optional for now: PHP 8.3 is supported until 2027-12-31, so the PHP and PHPUnit hops can wait until then.';

        self::assertContains('php-83-to-84', $this->ids($plan));
        self::assertContains('php-84-to-85', $this->ids($plan));
        self::assertContains('phpunit-12-to-13', $this->ids($plan));
        self::assertSame($note, $plan->hopsOptional);
        self::assertSame($note, $plan->toArray()['hops_optional']);
        self::assertStringContainsString(
            "  policy: {$plan->policyOrigin} (today {$plan->today})\n  {$note}\n",
            (new TextWriter())->plan($plan),
        );
    }

    public function test_a_laravel_app_waits_only_as_long_as_its_earliest_support_end(): void
    {
        // PHP 8.3 runs to 2027-12-31 but Laravel 12 only to 2027-02-24: the
        // hops can wait until the earlier date, not the later one.
        $plan = $this->plan('laravel-blade-vue');

        self::assertSame(
            'Optional for now: PHP 8.3 is supported until 2027-12-31 and Laravel 12 is supported until 2027-02-24, so the PHP and Laravel hops can wait until 2027-02-24.',
            $plan->hopsOptional,
        );
    }

    public function test_an_unsupported_current_version_gets_no_optional_note(): void
    {
        // PHP 7.4 is long past security support in the fixture policy: the
        // hops stand as they always did, no note.
        $plan = $this->plan('raw-php');

        self::assertSame('7.4', $plan->fromPhp);
        self::assertNotEmpty($plan->steps);
        self::assertNull($plan->hopsOptional);
        self::assertArrayNotHasKey('hops_optional', $plan->toArray());
        self::assertStringNotContainsString('Optional for now', (new TextWriter())->plan($plan));

        // PHP 8.2 is still supported on the test date, but Laravel 10 is not:
        // one unsupported line is enough to make the hops due, so no note.
        $plan = $this->plan('laravel-blade');

        self::assertSame('8.2', $plan->fromPhp);
        self::assertNull($plan->hopsOptional);
    }
}
