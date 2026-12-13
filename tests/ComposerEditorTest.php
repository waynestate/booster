<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Waynestate\Booster\Hop\HopRegistry;
use Waynestate\Booster\Run\ComposerEditor;
use Waynestate\Booster\ToolError;

final class ComposerEditorTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function read(string $dir): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) file_get_contents($dir . '/composer.json'), true);
    }

    public function test_a_php_hop_raises_the_php_constraint(): void
    {
        $dir = $this->copyExample('raw-php');
        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('php-74-to-80'), $dir);

        self::assertSame(['Set php to ^8.0 in require.'], $changes);
        self::assertSame('^8.0', $this->read($dir)['require']['php']);
    }

    public function test_a_constraint_already_past_the_target_is_left_alone(): void
    {
        $dir = $this->copyExample('laravel-blade-vue');
        $before = file_get_contents($dir . '/composer.json');

        self::assertSame([], (new ComposerEditor())->apply((new HopRegistry())->get('php-74-to-80'), $dir));
        self::assertSame($before, file_get_contents($dir . '/composer.json'));
    }

    public function test_a_php_hop_adds_a_missing_php_constraint(): void
    {
        $dir = $this->copyExample('raw-php');
        $data = $this->read($dir);
        unset($data['require']['php']);
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('php-80-to-81'), $dir);

        self::assertSame(['Set php to ^8.1 in require.'], $changes);
        self::assertSame('^8.1', $this->read($dir)['require']['php']);
    }

    public function test_a_laravel_hop_raises_the_framework_and_moves_the_platform_pin(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['config']['platform']['php'] = '8.2.0';
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('laravel-10-to-11'), $dir);
        (new ComposerEditor())->apply((new HopRegistry())->get('php-82-to-83'), $dir);

        $after = $this->read($dir);
        self::assertSame('^11.0', $after['require']['laravel/framework']);
        self::assertSame('^8.3', $after['require']['php']);
        self::assertSame('8.3.0', $after['config']['platform']['php']);
    }

    public function test_the_php_84_hop_pins_the_first_released_patch_because_840_never_shipped(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['php'] = '^8.3';
        $data['config']['platform']['php'] = '8.3.0';
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('php-83-to-84'), $dir);

        // PHPUnit 13 and Symfony 8 require php >=8.4.1, so a pin of 8.4.0 stopped phpunit-12-to-13 on WELD (2026-11-06).
        self::assertContains('Set config.platform.php to 8.4.1.', $changes);
        self::assertSame('8.4.1', $this->read($dir)['config']['platform']['php']);

        (new ComposerEditor())->apply((new HopRegistry())->get('php-84-to-85'), $dir);
        self::assertSame('8.5.0', $this->read($dir)['config']['platform']['php']);
    }

    public function test_the_laravel_13_hop_raises_a_listed_companion_package_with_the_framework(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['laravel/framework'] = '^12.0';
        $data['require']['laravel/tinker'] = '^2.10';
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('laravel-12-to-13'), $dir);

        self::assertSame(
            ['Set laravel/framework to ^13.0 in require.', 'Set laravel/tinker to ^3.0 in require.'],
            $changes,
        );
        $after = $this->read($dir);
        self::assertSame('^13.0', $after['require']['laravel/framework']);
        self::assertSame('^3.0', $after['require']['laravel/tinker']);
    }

    public function test_the_phpunit_13_hop_raises_pest_with_phpunit_and_adds_nothing_else(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require-dev'] = ['phpunit/phpunit' => '^12.5', 'pestphp/pest' => '^4.0', 'pestphp/pest-plugin-laravel' => '^4.0'];
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('phpunit-12-to-13'), $dir);

        self::assertSame(
            [
                'Set phpunit/phpunit to ^13.0 in require-dev.',
                'Set pestphp/pest to ^5.0 in require-dev.',
                'Set pestphp/pest-plugin-laravel to ^5.0 in require-dev.',
            ],
            $changes,
        );

        // A PHPUnit-only app gets no Pest.
        $plain = $this->copyExample('laravel-blade');
        $data = $this->read($plain);
        $data['require-dev'] = ['phpunit/phpunit' => '^12.5'];
        file_put_contents($plain . '/composer.json', json_encode($data));
        (new ComposerEditor())->apply((new HopRegistry())->get('phpunit-12-to-13'), $plain);
        self::assertSame(['phpunit/phpunit' => '^13.0'], $this->read($plain)['require-dev']);
    }

    public function test_the_laravel_13_hop_never_adds_a_companion_package_the_app_does_not_list(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['laravel/framework'] = '^12.0';
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('laravel-12-to-13'), $dir);

        self::assertContains('Set laravel/framework to ^13.0 in require.', $changes);
        foreach ($changes as $line) {
            self::assertStringNotContainsString('laravel/tinker', $line);
        }
        $after = $this->read($dir);
        self::assertArrayNotHasKey('laravel/tinker', $after['require']);
        self::assertArrayNotHasKey('laravel/tinker', $after['require-dev'] ?? []);
    }

    public function test_the_laravel_13_hop_raises_a_companion_package_listed_in_require_dev(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['laravel/framework'] = '^12.0';
        $data['require-dev']['laravel/tinker'] = '^2.10';
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('laravel-12-to-13'), $dir);

        $after = $this->read($dir);
        self::assertSame('^3.0', $after['require-dev']['laravel/tinker']);
        self::assertArrayNotHasKey('laravel/tinker', $after['require']);
    }

    public function test_the_laravel_13_hop_does_not_narrow_a_companion_constraint_already_at_the_floor(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['laravel/framework'] = '^12.0';
        $data['require']['laravel/tinker'] = '^3.5';
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('laravel-12-to-13'), $dir);

        self::assertSame('^3.5', $this->read($dir)['require']['laravel/tinker']);
        foreach ($changes as $line) {
            self::assertStringNotContainsString('laravel/tinker', $line);
        }
    }

    public function test_the_sesame_swap_replaces_the_cas_package(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        $require = $this->read($dir)['require'];
        self::assertArrayNotHasKey('cit-web-infra/wayne-cas', $require);
        self::assertSame('^0.8', $require['waynestate/sesame']);
    }

    public function test_the_sesame_swap_drops_a_wayne_cas_repository_list_entry(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['repositories'] = [
            ['type' => 'vcs', 'url' => 'https://git.wayne.edu/cit-web-infra/wayne-cas.git'],
            ['type' => 'composer', 'url' => 'https://packages.internal.example/'],
        ];
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertContains('composer.json: removed the wayne-cas repository entry (https://git.wayne.edu/cit-web-infra/wayne-cas.git)', $changes);
        self::assertSame([['type' => 'composer', 'url' => 'https://packages.internal.example/']], $this->read($dir)['repositories']);
    }

    public function test_the_sesame_swap_drops_a_keyed_wayne_cas_repository_entry(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['repositories'] = [
            'wayne-cas' => ['type' => 'vcs', 'url' => 'git@git.wayne.edu:cit-web-infra/wayne-cas.git'],
            'internal' => ['type' => 'composer', 'url' => 'https://packages.internal.example/'],
        ];
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertContains('composer.json: removed the wayne-cas repository entry (git@git.wayne.edu:cit-web-infra/wayne-cas.git)', $changes);
        self::assertSame(['internal' => ['type' => 'composer', 'url' => 'https://packages.internal.example/']], $this->read($dir)['repositories']);
    }

    public function test_the_sesame_swap_matches_the_repository_url_case_insensitively_and_drops_an_empty_section(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['repositories'] = [['type' => 'vcs', 'url' => 'HTTPS://GIT.WAYNE.EDU/CIT-WEB-INFRA/Wayne-Cas.git']];
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertContains('composer.json: removed the wayne-cas repository entry (HTTPS://GIT.WAYNE.EDU/CIT-WEB-INFRA/Wayne-Cas.git)', $changes);
        self::assertArrayNotHasKey('repositories', $this->read($dir));
    }

    public function test_the_sesame_swap_drops_a_path_repository_pointing_at_a_wayne_cas_checkout(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['repositories'] = [
            ['type' => 'path', 'url' => '/var/www/wayne-cas', 'options' => ['symlink' => true]],
            ['type' => 'composer', 'url' => 'https://packages.internal.example/'],
        ];
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertContains('composer.json: removed the wayne-cas repository entry (/var/www/wayne-cas)', $changes);
        self::assertSame([['type' => 'composer', 'url' => 'https://packages.internal.example/']], $this->read($dir)['repositories']);
    }

    public function test_the_sesame_swap_drops_a_vcs_repository_on_the_public_mirror(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['repositories'] = [
            ['type' => 'vcs', 'url' => 'https://github.com/waynestate/wayne-cas.git'],
            ['type' => 'composer', 'url' => 'https://packages.internal.example/'],
        ];
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertContains('composer.json: removed the wayne-cas repository entry (https://github.com/waynestate/wayne-cas.git)', $changes);
        self::assertSame([['type' => 'composer', 'url' => 'https://packages.internal.example/']], $this->read($dir)['repositories']);
    }

    public function test_the_sesame_swap_keeps_a_repository_that_only_resembles_wayne_cas(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['repositories'] = [
            ['type' => 'path', 'url' => '/var/www/my-wayne-cas'],
            ['type' => 'vcs', 'url' => 'https://github.com/example/wayne-cas-tools.git'],
        ];
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertSame(
            [
                ['type' => 'path', 'url' => '/var/www/my-wayne-cas'],
                ['type' => 'vcs', 'url' => 'https://github.com/example/wayne-cas-tools.git'],
            ],
            $this->read($dir)['repositories'],
        );
    }

    public function test_the_sesame_swap_reports_no_repository_when_there_is_none(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        foreach ($changes as $line) {
            self::assertStringNotContainsString('repository', $line);
        }
    }

    public function test_the_sesame_swap_adds_guzzle_when_the_app_has_no_http_client(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertContains('composer.json: added guzzlehttp/guzzle ^7.8 (SESAME needs an HTTP client)', $changes);
        self::assertSame('^7.8', $this->read($dir)['require']['guzzlehttp/guzzle']);
    }

    public function test_the_sesame_swap_keeps_an_existing_guzzle_constraint(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['require']['guzzlehttp/guzzle'] = '^7.5';
        file_put_contents($dir . '/composer.json', json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertSame('^7.5', $this->read($dir)['require']['guzzlehttp/guzzle']);
        foreach ($changes as $line) {
            self::assertStringNotContainsString('guzzlehttp/guzzle', $line);
        }
    }

    public function test_the_sesame_swap_leaves_symfony_http_client_in_place_of_guzzle(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['require']['symfony/http-client'] = '^7.0';
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        $require = $this->read($dir)['require'];
        self::assertArrayNotHasKey('guzzlehttp/guzzle', $require);
        self::assertSame('^7.0', $require['symfony/http-client']);
    }

    public function test_the_sesame_swap_keeps_the_require_order_without_sort_packages(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        // The app's own order (php before laravel/framework) survives; the
        // swap's additions land at the end, guzzle last.
        self::assertSame(['php', 'laravel/framework', 'waynestate/sesame', 'guzzlehttp/guzzle'], array_keys($this->read($dir)['require']));
    }

    public function test_the_sesame_swap_sorts_the_require_block_when_sort_packages_is_on(): void
    {
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['config'] = ['sort-packages' => true];
        $data['require']['ext-mbstring'] = '*';
        $data['require']['lib-xml'] = '*';
        $data['require']['php-intl'] = '*';
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        // Composer's order: php first, then the php-, ext- and lib- platform
        // packages in that group order, then the rest alphabetically.
        self::assertSame(
            ['php', 'php-intl', 'ext-mbstring', 'lib-xml', 'guzzlehttp/guzzle', 'laravel/framework', 'waynestate/sesame'],
            array_keys($this->read($dir)['require']),
        );
    }

    public function test_the_sesame_swap_places_every_added_package_in_composer_order_only_when_sort_packages_is_on(): void
    {
        // Case A: sort-packages on. Every package the swap adds lands in
        // Composer order: platform packages first, then alphabetical.
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['config'] = ['sort-packages' => true];
        $data['require']['ext-mbstring'] = '*';
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertSame(
            ['php', 'ext-mbstring', 'guzzlehttp/guzzle', 'laravel/framework', 'waynestate/sesame'],
            array_keys($this->read($dir)['require']),
        );

        // Case B: sort-packages off. The app's own order is kept (the order
        // written above: php, laravel/framework, ext-mbstring) and the added
        // packages are appended, guzzle last.
        $dir = $this->copyExample('laravel-wayne-cas');
        $data = $this->read($dir);
        $data['require']['ext-mbstring'] = '*';
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('cas-to-sesame'), $dir);

        self::assertSame(
            ['php', 'laravel/framework', 'ext-mbstring', 'waynestate/sesame', 'guzzlehttp/guzzle'],
            array_keys($this->read($dir)['require']),
        );
    }

    public function test_a_php_hop_never_adds_a_laravel_requirement(): void
    {
        $dir = $this->copyExample('raw-php');
        (new ComposerEditor())->apply((new HopRegistry())->get('laravel-10-to-11'), $dir);

        self::assertArrayNotHasKey('laravel/framework', $this->read($dir)['require']);
    }

    public function test_a_laravel_hop_never_adds_a_missing_php_constraint(): void
    {
        $dir = $this->copyExample('raw-php');
        $data = $this->read($dir);
        unset($data['require']['php']);
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->apply((new HopRegistry())->get('laravel-10-to-11'), $dir);

        self::assertArrayNotHasKey('php', $this->read($dir)['require']);
    }

    public function test_no_composer_json_is_not_an_error(): void
    {
        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('php-74-to-80'), $this->tempDir());

        self::assertCount(1, $changes);
        self::assertStringContainsString('No composer.json', $changes[0]);
    }

    public function test_broken_composer_json_is_a_tool_error(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', '{nope');

        $this->expectException(ToolError::class);
        (new ComposerEditor())->apply((new HopRegistry())->get('php-74-to-80'), $dir);
    }

    public function test_a_manual_hop_changes_nothing(): void
    {
        $dir = $this->copyExample('vue-spa');
        $before = file_get_contents($dir . '/composer.json');

        self::assertSame([], (new ComposerEditor())->apply((new HopRegistry())->get('vue-2-to-3'), $dir));
        self::assertSame($before, file_get_contents($dir . '/composer.json'));
    }

    public function test_advisory_unblock_writes_a_scoped_entry(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $editor = new ComposerEditor();

        $changes = $editor->advisoryUnblock($dir, 'laravel/framework', '^13.0', ['PKSA-2026-0001', 'PKSA-2026-0002']);

        self::assertCount(1, $changes);
        self::assertStringContainsString('config.policy.advisories.ignore.laravel/framework', $changes[0]);
        self::assertStringContainsString('^13.0', $changes[0]);
        $rule = $this->read($dir)['config']['policy']['advisories']['ignore']['laravel/framework'][0];
        self::assertSame('^13.0', $rule['constraint']);
        self::assertTrue($rule['on-block']);
        self::assertFalse($rule['on-audit']);
        self::assertStringContainsString('Booster temporary unblock', $rule['reason']);
        self::assertStringContainsString('PKSA-2026-0001, PKSA-2026-0002', $rule['reason']);
    }

    public function test_advisory_unblock_without_ids_names_the_branch_fallback(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $editor = new ComposerEditor();

        $editor->advisoryUnblock($dir, 'laravel/framework', '^9.0', []);

        $rule = $this->read($dir)['config']['policy']['advisories']['ignore']['laravel/framework'][0];
        self::assertStringContainsString('Booster temporary unblock', $rule['reason']);
        self::assertStringContainsString('branch version', $rule['reason']);
        self::assertStringNotContainsString('PKSA', $rule['reason']);
    }

    public function test_temporary_unblocks_reads_back_its_own_entries(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $editor = new ComposerEditor();
        self::assertSame([], $editor->temporaryUnblocks($dir));

        $editor->advisoryUnblock($dir, 'laravel/framework', '^13.0', ['PKSA-2026-0001']);
        $editor->advisoryUnblock($dir, 'phpunit/phpunit', '^11.0', []);

        self::assertSame(['laravel/framework', 'phpunit/phpunit'], $editor->temporaryUnblocks($dir));
    }

    public function test_temporary_unblocks_still_reads_the_legacy_prefix(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['config']['policy']['advisories']['ignore'] = [
            'laravel/framework' => [[
                'constraint' => '^12.0',
                'reason' => 'BOOSTER temporary unblock: Packagist advisories PKSA-2026-0001 block the tagged releases of laravel/framework needed for the upgrade. Remove this entry once the app is off them.',
                'on-block' => true,
                'on-audit' => false,
            ]],
        ];
        file_put_contents($dir . '/composer.json', json_encode($data));

        self::assertSame(['laravel/framework'], (new ComposerEditor())->temporaryUnblocks($dir));
    }

    public function test_temporary_unblocks_ignore_foreign_entries_and_odd_shapes(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['config']['policy']['advisories']['ignore'] = [
            'doctrine/dbal' => 'legacy reason',
            'monolog/monolog' => null,
            'symfony/console' => [['constraint' => '^7.0', 'reason' => 'our own exemption', 'on-block' => true, 'on-audit' => false]],
            'laravel/framework' => [['constraint' => '^13.0', 'reason' => 'booster temporary unblock: lowercase is not ours', 'on-block' => true, 'on-audit' => false]],
        ];
        file_put_contents($dir . '/composer.json', json_encode($data));

        self::assertSame([], (new ComposerEditor())->temporaryUnblocks($dir));
    }

    public function test_temporary_unblocks_survive_a_missing_or_broken_manifest(): void
    {
        $editor = new ComposerEditor();
        self::assertSame([], $editor->temporaryUnblocks($this->tempDir()));

        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', '{nope');
        self::assertSame([], $editor->temporaryUnblocks($dir));
    }

    public function test_advisory_unblock_is_idempotent(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $editor = new ComposerEditor();
        $ids = ['PKSA-2026-0001'];

        self::assertCount(1, $editor->advisoryUnblock($dir, 'laravel/framework', '^13.0', $ids));
        $afterFirst = file_get_contents($dir . '/composer.json');
        self::assertSame([], $editor->advisoryUnblock($dir, 'laravel/framework', '^13.0', $ids));
        self::assertSame($afterFirst, file_get_contents($dir . '/composer.json'));
    }

    public function test_advisory_unblock_preserves_an_existing_map_entry(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['config']['policy']['advisories']['ignore'] = ['doctrine/dbal' => 'legacy reason'];
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->advisoryUnblock($dir, 'laravel/framework', '^13.0', ['PKSA-2026-0001']);

        $ignore = $this->read($dir)['config']['policy']['advisories']['ignore'];
        self::assertSame('legacy reason', $ignore['doctrine/dbal']);
        self::assertCount(1, $ignore['laravel/framework']);
        self::assertSame('^13.0', $ignore['laravel/framework'][0]['constraint']);
    }

    public function test_advisory_unblock_normalises_a_plain_list_of_names(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        // The other allowed shape: a plain list of package names.
        $data['config']['policy']['advisories']['ignore'] = ['monolog/monolog'];
        file_put_contents($dir . '/composer.json', json_encode($data));

        (new ComposerEditor())->advisoryUnblock($dir, 'laravel/framework', '^13.0', ['PKSA-2026-0001']);

        $ignore = $this->read($dir)['config']['policy']['advisories']['ignore'];
        self::assertNull($ignore['monolog/monolog']);
        self::assertCount(1, $ignore['laravel/framework']);
        self::assertSame('^13.0', $ignore['laravel/framework'][0]['constraint']);
    }

    public function test_drop_temporary_unblocks_keeps_the_apps_own_rules(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', (string) json_encode(['require' => ['php' => '^8.3'], 'config' => ['sort-packages' => true, 'policy' => ['advisories' => ['ignore' => ['acme/own' => [['constraint' => '^1.0', 'reason' => 'ours, reviewed']]]]]]]));
        $editor = new ComposerEditor();
        self::assertSame([], $editor->dropTemporaryUnblocks($dir));
        $editor->advisoryUnblock($dir, 'twig/twig', '^1.18|^2.0', ['PKSA-1']);
        $editor->advisoryUnblock($dir, 'twig/twig', '^3.4', ['PKSA-2']);
        $editor->advisoryUnblock($dir, 'acme/own', '^2.0', []);

        self::assertSame(['acme/own', 'twig/twig'], $editor->dropTemporaryUnblocks($dir));
        $data = json_decode((string) file_get_contents($dir . '/composer.json'), true);
        self::assertSame(['acme/own' => [['constraint' => '^1.0', 'reason' => 'ours, reviewed']]], $data['config']['policy']['advisories']['ignore']);
        self::assertSame([], $editor->temporaryUnblocks($dir));

        // With only Booster's entries, the emptied policy and config go too.
        $bare = $this->tempDir();
        file_put_contents($bare . '/composer.json', (string) json_encode(['require' => ['php' => '^8.3']]));
        $editor->advisoryUnblock($bare, 'twig/twig', '^3.4', ['PKSA-2']);
        self::assertSame(['twig/twig'], $editor->dropTemporaryUnblocks($bare));
        self::assertSame(['require' => ['php' => '^8.3']], json_decode((string) file_get_contents($bare . '/composer.json'), true));
        self::assertSame([], $editor->dropTemporaryUnblocks($this->tempDir()));
    }

    public function test_the_laravel_11_hop_raises_collision_and_sanctum_a_stock_laravel_10_app_carries(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['laravel/sanctum'] = '^3.3';
        $data['require-dev']['nunomaduro/collision'] = '^7.0';
        file_put_contents($dir . '/composer.json', (string) json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('laravel-10-to-11'), $dir);

        self::assertContains('Set nunomaduro/collision to ^8.1 in require-dev.', $changes);
        self::assertContains('Set laravel/sanctum to ^4.0 in require.', $changes);
        self::assertSame('^8.1', $this->read($dir)['require-dev']['nunomaduro/collision']);
    }

    public function test_a_companion_the_app_pinned_to_one_exact_version_is_left_alone(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['laravel/sanctum'] = '3.3.3';
        $data['require-dev']['nunomaduro/collision'] = '=7.12.0';
        file_put_contents($dir . '/composer.json', (string) json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('laravel-10-to-11'), $dir);

        self::assertNotContains('Set laravel/sanctum to ^4.0 in require.', $changes);
        self::assertSame('3.3.3', $this->read($dir)['require']['laravel/sanctum']);
        self::assertSame('=7.12.0', $this->read($dir)['require-dev']['nunomaduro/collision']);
    }

    public function test_a_companion_already_at_or_above_the_pin_is_never_lowered_or_added(): void
    {
        $dir = $this->copyExample('laravel-blade');
        $data = $this->read($dir);
        $data['require']['laravel/sanctum'] = '^4.2';
        unset($data['require']['laravel/telescope'], $data['require-dev']['laravel/telescope']);
        file_put_contents($dir . '/composer.json', (string) json_encode($data));

        $changes = (new ComposerEditor())->apply((new HopRegistry())->get('laravel-10-to-11'), $dir);

        self::assertSame('^4.2', $this->read($dir)['require']['laravel/sanctum']);
        self::assertArrayNotHasKey('laravel/telescope', $this->read($dir)['require'] + ($this->read($dir)['require-dev'] ?? []));
        self::assertNotContains('Set laravel/sanctum to ^4.0 in require.', $changes);
    }

    public function test_exact_versions_are_told_from_ranges(): void
    {
        foreach (['3.3.3', 'v3.3.3', '=3.3.3', '1.0', '2.0.0-beta1'] as $exact) {
            self::assertTrue(ComposerEditor::isExactVersion($exact), $exact);
        }
        foreach (['^3.3', '~3.3', '>=3.3', '3.*', '^3.3 || ^4.0', '3.3.3 - 3.4', '*', 'dev-main'] as $range) {
            self::assertFalse(ComposerEditor::isExactVersion($range), $range);
        }
    }
}
