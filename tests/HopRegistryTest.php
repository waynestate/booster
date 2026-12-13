<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;
use Waynestate\Booster\Hop\EngineId;
use Waynestate\Booster\Hop\HopKind;
use Waynestate\Booster\Hop\HopRegistry;
use Waynestate\Booster\Run\CakeUpgradeRunner;
use Waynestate\Booster\Run\ProcessResult;
use Waynestate\Booster\ToolError;

final class HopRegistryTest extends PhpUnitTestCase
{
    public function test_every_rector_set_a_hop_names_exists_in_the_installed_packages(): void
    {
        $runner = new CakeUpgradeRunner(new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(0, '', '')));
        foreach ((new HopRegistry())->all() as $hop) {
            foreach ($hop->rectorSets as $constant) {
                if ($hop->engine === EngineId::CakeUpgrade) {
                    // A CakePHP hop's sets are cakephp/upgrade rule set names,
                    // run by its engine in the tool's own container, not
                    // Booster's Rector: the runner refuses a malformed name.
                    $command = $runner->rectorCommand('/srv/app', $constant, 'src', '/srv/app/vendor');
                    self::assertSame($constant, $command[array_search('--rules', $command, true) + 1], $hop->id);

                    continue;
                }
                self::assertNull($hop->engine, $hop->id . ' names Rector sets, but its engine does not read them');
                self::assertTrue(defined($constant), $hop->id . ' names a Rector set that does not exist: ' . $constant);
                self::assertFileExists((string) constant($constant), $hop->id);
            }
        }
    }

    public function test_class_renames_point_at_distinct_names(): void
    {
        $hop = (new HopRegistry())->get('cas-to-sesame');

        self::assertNotSame([], $hop->classRenames);
        foreach ($hop->classRenames as $from => $to) {
            self::assertNotSame($from, $to);
            self::assertStringStartsWith('Waynestate\\Sesame\\', $to);
        }
    }

    public function test_the_sesame_hop_pins_the_released_constraint_and_drops_the_cas_package(): void
    {
        $hop = (new HopRegistry())->get('cas-to-sesame');

        self::assertSame(['waynestate/sesame' => '^0.8'], $hop->composerSet);
        self::assertSame(['cit-web-infra/wayne-cas'], $hop->composerRemove);
        self::assertStringNotContainsString('stub', $hop->summary);
    }

    public function test_the_wayneui_hop_moves_to_the_released_2x_constraint_and_is_not_manual(): void
    {
        $hop = (new HopRegistry())->get(HopRegistry::WAYNEUI_1_TO_2_ID);

        self::assertSame(HopKind::WayneUi, $hop->kind);
        self::assertSame('1', $hop->from);
        self::assertSame('2', $hop->to);
        self::assertSame(['waynestate/wayne-ui' => '^2.0'], $hop->composerSet);
        self::assertSame(['cit-web-infra/wayne-ui'], $hop->composerRemove);
        self::assertSame([], $hop->rectorSets);
        self::assertSame([], $hop->links);
        self::assertFalse($hop->isManual());
    }

    public function test_php_hops_cover_every_adjacent_pair_once(): void
    {
        $registry = new HopRegistry();
        $chain = $registry->phpChain();

        for ($i = 0; $i < count($chain) - 1; $i++) {
            $hop = $registry->get(HopRegistry::phpHopId($chain[$i], $chain[$i + 1]));
            self::assertSame(HopKind::Php, $hop->kind);
            self::assertSame($chain[$i], $hop->from);
            self::assertSame($chain[$i + 1], $hop->to);
        }
    }

    public function test_laravel_hop_uses_the_set_for_its_target_version(): void
    {
        $hop = (new HopRegistry())->get('laravel-12-to-13');

        self::assertSame(['RectorLaravel\Set\LaravelSetList::LARAVEL_130'], $hop->rectorSets);
        self::assertSame(['laravel/framework' => '^13.0'], $hop->composerSet);
    }

    public function test_the_laravel_13_hop_pins_the_companion_packages_its_major_pairs_with(): void
    {
        $hop = (new HopRegistry())->get('laravel-12-to-13');

        self::assertSame(['laravel/boost' => '^2.0', 'laravel/tinker' => '^3.0', 'spatie/laravel-ignition' => '^2.11'], $hop->composerSetIfPresent);
    }

    /**
     * laravel.com/docs/11.x/upgrade, "Composer Dependencies", plus the stock
     * Laravel 10 skeleton's nunomaduro/collision ^7.0, which holds termwind at 1.x.
     */
    public function test_the_laravel_11_hop_raises_the_packages_its_upgrade_guide_names(): void
    {
        $pins = (new HopRegistry())->get('laravel-10-to-11')->composerSetIfPresent;

        self::assertSame('^8.1', $pins['nunomaduro/collision']);
        self::assertSame('^4.0', $pins['laravel/sanctum']);
        self::assertSame('^5.0', $pins['laravel/telescope']);
        self::assertSame('^3.4', $pins['livewire/livewire']);
        self::assertSame('^12.0', $pins['laravel/passport']);
        self::assertCount(12, $pins);
    }

    public function test_other_laravel_hops_pin_no_companion_packages(): void
    {
        foreach ((new HopRegistry())->all() as $candidate) {
            if ($candidate->kind !== HopKind::Laravel || in_array($candidate->id, ['laravel-10-to-11', 'laravel-12-to-13'], true)) {
                continue;
            }
            self::assertSame([], $candidate->composerSetIfPresent, $candidate->id);
        }
    }

    /** Found on WELD, 2026-11-06: Pest 4 holds PHPUnit at 12, so the hop to 13 never resolved. */
    public function test_each_phpunit_hop_pins_the_pest_major_it_pairs_with(): void
    {
        $registry = new HopRegistry();

        self::assertSame(['pestphp/pest' => '^2.0', 'pestphp/pest-plugin-laravel' => '^2.0'], $registry->get('phpunit-9-to-10')->composerSetIfPresent);
        self::assertSame(['pestphp/pest' => '^3.0', 'pestphp/pest-plugin-laravel' => '^3.0'], $registry->get('phpunit-10-to-11')->composerSetIfPresent);
        self::assertSame(['pestphp/pest' => '^4.0', 'pestphp/pest-plugin-laravel' => '^4.0'], $registry->get('phpunit-11-to-12')->composerSetIfPresent);
        self::assertSame(['pestphp/pest' => '^5.0', 'pestphp/pest-plugin-laravel' => '^5.0'], $registry->get('phpunit-12-to-13')->composerSetIfPresent);
        self::assertSame([], $registry->phpunitCompanionPins('9'));
    }

    public function test_the_laravel_9_hop_drops_fideloper_proxy(): void
    {
        $hop = (new HopRegistry())->get('laravel-8-to-9');

        self::assertSame(['fideloper/proxy'], $hop->composerRemove);
    }

    public function test_other_laravel_hops_drop_nothing(): void
    {
        foreach ((new HopRegistry())->all() as $candidate) {
            if ($candidate->kind !== HopKind::Laravel || $candidate->id === 'laravel-8-to-9') {
                continue;
            }
            self::assertSame([], $candidate->composerRemove, $candidate->id);
        }
    }

    public function test_a_laravel_major_without_a_rector_ruleset_gets_no_hop(): void
    {
        $data = json_decode((string) file_get_contents(__DIR__ . '/../data/versions.json'), true);
        self::assertIsArray($data);
        $data['laravel'][] = '14';
        $file = sys_get_temp_dir() . '/booster-hop-registry-test-' . getmypid() . '.json';
        file_put_contents($file, (string) json_encode($data));

        try {
            $registry = new HopRegistry($file);

            self::assertSame(['5.8', '6', '7', '8', '9', '10', '11', '12', '13', '14'], $registry->laravelChain());
            self::assertTrue($registry->has('laravel-12-to-13'));
            self::assertFalse($registry->has('laravel-13-to-14'), 'rector-laravel ships no LARAVEL_140 set yet.');
        } finally {
            unlink($file);
        }
    }

    public function test_the_node_pin_hop_pins_engines_node_and_is_not_manual(): void
    {
        $registry = new HopRegistry();
        $hop = $registry->get(HopRegistry::NODE_PIN_ID);

        self::assertSame(HopKind::Node, $hop->kind);
        self::assertSame('any', $hop->from);
        self::assertSame($registry->nodePinTarget(), $hop->to);
        self::assertSame(['engines.node' => '>=' . $registry->nodePinTarget()], $hop->npmSet);
        self::assertFalse($hop->buildGate);
        self::assertFalse($hop->isManual());
    }

    public function test_the_registry_exposes_the_tailwind_hop(): void
    {
        $registry = new HopRegistry();
        $hop = $registry->get(HopRegistry::TAILWIND_ID);

        self::assertSame(HopKind::Node, $hop->kind);
        self::assertSame('3', $hop->from);
        self::assertSame('4', $hop->to);
        self::assertTrue($hop->buildGate);
        self::assertFalse($hop->isManual());
        self::assertSame('4.3.3', $registry->tailwindUpgradeVersion());
        self::assertSame('^4.1', $registry->tailwindVersion());
        self::assertContains('https://tailwindcss.com/docs/upgrade-guide', $hop->links);
    }

    public function test_inertia_changes_pin_both_packages_from_laravel_11_up(): void
    {
        $registry = new HopRegistry();
        foreach (['11', '12', '13'] as $major) {
            self::assertSame(
                ['composer' => ['inertiajs/inertia-laravel' => '^2.0'], 'npm' => ['@inertiajs/vue3' => '^2.0'], 'notes' => []],
                $registry->inertiaChanges($major),
                $major,
            );
        }
    }

    public function test_inertia_changes_below_laravel_11_pin_nothing_and_note_the_gap(): void
    {
        $changes = (new HopRegistry())->inertiaChanges('10');

        self::assertSame([], $changes['composer']);
        self::assertSame([], $changes['npm']);
        self::assertCount(1, $changes['notes']);
        self::assertStringContainsString('Laravel 10', $changes['notes'][0]);
    }

    public function test_the_laravel_hops_carry_the_inertia_note_only_where_they_pin_nothing(): void
    {
        $registry = new HopRegistry();
        $oldNotes = $registry->get(HopRegistry::laravelHopId('9', '10'))->notes;
        $newNotes = $registry->get(HopRegistry::laravelHopId('12', '13'))->notes;

        self::assertContains('Inertia: Booster pins no inertia-laravel or @inertiajs/vue3 constraint for Laravel 10; check the Inertia docs for the versions that support it.', $oldNotes);
        foreach ($newNotes as $note) {
            self::assertStringStartsNotWith('Inertia:', $note);
        }
    }

    public function test_the_php_80_hop_asks_for_extra_review(): void
    {
        self::assertTrue((new HopRegistry())->get('php-74-to-80')->extraReview);
        self::assertFalse((new HopRegistry())->get('php-80-to-81')->extraReview);
    }

    public function test_laravel_support_table(): void
    {
        $registry = new HopRegistry();

        self::assertTrue($registry->laravelSupportsPhp('12', '8.5'));
        self::assertFalse($registry->laravelSupportsPhp('13', '8.2'));
        self::assertTrue($registry->laravelSupportsPhp('7', '8.0'));
        self::assertFalse($registry->laravelSupportsPhp('7', '8.1'));
    }

    public function test_cakephp_and_slim_php_support_tables(): void
    {
        $registry = new HopRegistry();

        self::assertTrue($registry->frameworkSupportsPhp('cakephp', '4.5', '8.3'));
        self::assertFalse($registry->frameworkSupportsPhp('cakephp', '4.5', '8.4'));
        self::assertTrue($registry->frameworkSupportsPhp('cakephp', '4.6', '8.5'));
        self::assertFalse($registry->frameworkSupportsPhp('cakephp', '5.4', '8.1'));
        self::assertTrue($registry->frameworkSupportsPhp('slim', '3.12', '7.3'));
        self::assertFalse($registry->frameworkSupportsPhp('slim', '3.12', '7.4'));
        self::assertTrue($registry->frameworkSupportsPhp('slim', '3.13', '8.5'));
        self::assertFalse($registry->frameworkSupportsPhp('slim', '3.13', '8.0'));

        self::assertSame(['7.4', '8.3'], $registry->frameworkPhpRange('cakephp', '4.5'));
        self::assertSame(['8.1', '8.5'], $registry->frameworkPhpRange('slim', '3.13'));
        self::assertNull($registry->frameworkPhpRange('cakephp', '2.10'));
        self::assertNull($registry->frameworkPhpRange('laminas', '4.6'));
        self::assertFalse($registry->frameworkSupportsPhp('cakephp', '2.10', '8.1'));
        self::assertFalse($registry->frameworkSupportsPhp('laminas', '4.6', '8.1'));
    }

    public function test_cakephp_and_slim_targets_and_companion_pins(): void
    {
        $registry = new HopRegistry();

        self::assertSame(['4.6', '5.4'], $registry->frameworkTargets('cakephp'));
        self::assertSame(['3.13', '4.15'], $registry->frameworkTargets('slim'));
        self::assertSame([], $registry->frameworkTargets('laminas'));
        self::assertSame([
            'cakephp/migrations' => '^5.0',
            'cakephp/bake' => '^3.6',
            'cakephp/debug_kit' => '^5.2',
            'cakephp/plugin-installer' => '^2.0',
            'cakephp/authentication' => '^3.3',
            'cakephp/authorization' => '^3.5',
            'cakephp/chronos' => '^3.3',
            'friendsofcake/bootstrap-ui' => '^5.1',
            'friendsofcake/cakephp-csvview' => '^5.0',
            'cakephp/cakephp-codesniffer' => '^5.2',
        ], $registry->frameworkCompanionPins('cakephp', '5.4'));
        self::assertSame([
            'slim/psr7' => '^1.6',
            'slim/http' => '^1.0',
            'slim/twig-view' => '^3.4',
            'dflydev/fig-cookies' => '^3.0',
        ], $registry->frameworkCompanionPins('slim', '4.15'));
        self::assertSame([], $registry->frameworkCompanionPins('slim', '3.13'));
        self::assertSame([], $registry->frameworkCompanionPins('laminas', '4.6'));
    }

    public function test_neighbours(): void
    {
        $registry = new HopRegistry();

        self::assertSame('5.6', $registry->nextPhp('5.5'));
        self::assertSame('8.0', $registry->nextPhp('7.4'));
        self::assertSame('8.6', $registry->nextPhp('8.5'));
        self::assertNull($registry->nextPhp('8.6'));
        self::assertNull($registry->nextPhp('4.0'));
        self::assertSame('6', $registry->nextLaravel('5.8'));
        self::assertSame('13', $registry->nextLaravel('12'));
        self::assertNull($registry->nextLaravel('13'));
    }

    public function test_the_laravel_58_floor_hop_uses_the_laravel_60_set(): void
    {
        $hop = (new HopRegistry())->get('laravel-5.8-to-6');

        self::assertSame(HopKind::Laravel, $hop->kind);
        self::assertSame('5.8', $hop->from);
        self::assertSame('6', $hop->to);
        self::assertSame(['RectorLaravel\Set\LaravelSetList::LARAVEL_60'], $hop->rectorSets);
        self::assertSame(['laravel/framework' => '^6.0'], $hop->composerSet);
    }

    public function test_phpunit_hop_id(): void
    {
        self::assertSame('phpunit-9-to-10', HopRegistry::phpunitHopId('9', '10'));
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function phpunitChainNeighbours(): array
    {
        $chain = (new HopRegistry())->phpunitChain();
        $cases = [];
        foreach ($chain as $i => $major) {
            $cases['phpunit ' . $major] = [$major, $chain[$i + 1] ?? null];
        }
        $cases['unknown major'] = ['8', null];

        return $cases;
    }

    #[DataProvider('phpunitChainNeighbours')]
    public function test_next_phpunit_walks_the_chain_and_returns_null_at_the_end(string $from, ?string $expected): void
    {
        self::assertSame($expected, (new HopRegistry())->nextPhpunit($from));
    }

    public function test_phpunit_hops_cover_every_adjacent_pair_once(): void
    {
        $registry = new HopRegistry();
        $chain = $registry->phpunitChain();

        for ($i = 0; $i < count($chain) - 1; $i++) {
            $hop = $registry->get(HopRegistry::phpunitHopId($chain[$i], $chain[$i + 1]));
            self::assertSame(HopKind::Phpunit, $hop->kind);
            self::assertSame($chain[$i], $hop->from);
            self::assertSame($chain[$i + 1], $hop->to);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function phpunitMajors(): array
    {
        $cases = [];
        foreach ((new HopRegistry())->phpunitChain() as $major) {
            $cases['phpunit ' . $major] = [$major];
        }

        return $cases;
    }

    #[DataProvider('phpunitMajors')]
    public function test_every_major_in_the_phpunit_chain_has_a_php_floor(string $major): void
    {
        $registry = new HopRegistry();

        self::assertArrayHasKey($major, $registry->phpunitPhp());
        self::assertIsString($registry->phpunitPhp()[$major]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function laravelPhpunitFloors(): array
    {
        $cases = [];
        foreach ((new HopRegistry())->laravelPhpunit() as $laravel => $floor) {
            $cases['laravel ' . $laravel] = [(string) $laravel, (string) $floor];
        }

        return $cases;
    }

    #[DataProvider('laravelPhpunitFloors')]
    public function test_every_laravel_phpunit_floor_is_in_the_chain_or_below_its_floor(string $laravel, string $floor): void
    {
        // Old Laravel majors ship older PHPUnit than the chain plans: those
        // floors sit below the chain's floor instead of inside it.
        $chain = (new HopRegistry())->phpunitChain();

        self::assertTrue(
            in_array($floor, $chain, true) || version_compare($floor, $chain[0], '<'),
            sprintf('Laravel %s ships PHPUnit %s, which is neither in the chain nor below its floor.', $laravel, $floor),
        );
    }

    public function test_unknown_hop_is_a_tool_error(): void
    {
        $this->expectException(ToolError::class);
        (new HopRegistry())->get('php-1-to-2');
    }

    public function test_missing_data_file_is_a_tool_error(): void
    {
        $this->expectException(ToolError::class);
        new HopRegistry(__DIR__ . '/fixtures/no-such-versions.json');
    }
}
