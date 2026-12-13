<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Composer\Semver\Semver;
use Waynestate\Booster\Hop\HopRegistry;
use Waynestate\Booster\Packaging\RunScratch;
use Waynestate\Booster\Run\RectorRunner;
use Waynestate\Booster\Run\SymfonyProcessRunner;

/**
 * Runs the real Rector, from Booster's own vendor, on a tiny app. Every other
 * Rector test uses the fake runner, which is why 1.8.0 and 1.8.1 shipped with
 * Rector 2.8.1 next to PHPStan 2.3.4: the two load different copies of
 * phpdoc-parser in one process, and Rector died on the first closure it met
 * ("CallableTypeNode::__construct(): Argument #1 ($identifier) must be of type
 * IdentifierTypeNode, FullyQualifiedNameNode given"). If a dependency update
 * splits the pair again, this test fails before a release does.
 *
 * Booster boosts the app, and this test boosts Booster's confidence.
 */
final class RectorRealProcessTest extends TestCase
{
    public function test_real_rector_rewrites_a_tiny_app_with_closures_and_reports_no_errors(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', '{"name": "fixture/tiny", "require": {"php": "^7.4"}}' . "\n");
        mkdir($app . '/src');
        // A closure passed to array_map is the shape that tripped the phpdoc-parser
        // clash; strpos() !== false is something the PHP 8.0 set really rewrites.
        $source = <<<'PHP'
            <?php

            function shout(array $names): array
            {
                return array_map(function ($name) {
                    return strtoupper($name);
                }, $names);
            }

            function hasAt(string $email): bool
            {
                return strpos($email, '@') !== false;
            }

            PHP;
        file_put_contents($app . '/src/helpers.php', $source);

        $result = (new RectorRunner(new SymfonyProcessRunner()))
            ->run((new HopRegistry())->get('php-74-to-80'), $app, true, '8.0');

        self::assertSame([], $result->errors, 'Real Rector reported errors: ' . implode("\n", $result->errors));
        self::assertSame(['src/helpers.php'], array_column($result->files, 'file'));
        self::assertStringContainsString('str_contains($email, \'@\')', $result->files[0]['diff']);
        self::assertSame($source, file_get_contents($app . '/src/helpers.php'), 'A dry run must not write the file.');
    }

    public function test_real_rector_survives_a_type_alias_tag_in_a_vendored_class(): void
    {
        // Rector feeds the whole app path (vendor included) to PHPStan's static
        // reflection, so a @phpstan-type tag in any vendored class docblock is
        // parsed during the hop. With Rector 2.8.5 next to PHPStan 2.4.0 the
        // pair split again: Rector's nested phpdoc-parser 2.4.1 predates
        // TypeAliasTagValueNode::$templateTypes, which PHPStan 2.4.0's
        // resolveTypeAliasTags() now reads, and the hop died on the first tagged
        // class it met: array_values(): Argument #1 ($array) must be of type
        // array, null given (line 425). Monolog 2.x's Logger carries such tags,
        // so every app with monolog in vendor hit it on the raw PHP 7.4 hop.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', '{"name": "fixture/alias", "require": {"php": "^7.4"}}' . "\n");
        mkdir($app . '/src');
        $source = <<<'PHP'
            <?php

            namespace Fixture\Alias;

            use Monolog\Logger;

            class Greeting
            {
                private Logger $logger;

                public function __construct(Logger $logger)
                {
                    $this->logger = $logger;
                }

                public function greet(string $name): string
                {
                    return $name;
                }
            }

            PHP;
        file_put_contents($app . '/src/Greeting.php', $source);
        // A minimal stand-in for Monolog 2.x's Logger, whose real class docblock
        // carries @phpstan-type tags. One tag is all the resolver needs to die.
        mkdir($app . '/vendor/monolog/monolog/src/Monolog', 0775, true);
        file_put_contents($app . '/vendor/monolog/monolog/src/Monolog/Logger.php', <<<'PHP'
            <?php

            namespace Monolog;

            /**
             * @phpstan-type Level 100|200
             */
            class Logger
            {
                public function info(string $message): void
                {
                }
            }

            PHP);

        $result = (new RectorRunner(new SymfonyProcessRunner()))
            ->run((new HopRegistry())->get('php-74-to-80'), $app, true, '8.0');

        self::assertSame([], $result->errors, 'Real Rector reported errors: ' . implode("\n", $result->errors));
    }

    public function test_real_rector_keeps_phpstans_container_cache_in_this_runs_scratch_directory(): void
    {
        // 1.8.2 left it in sys_get_temp_dir(), where the second phar run found a
        // container pointing into the first run's deleted phar copy and died.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', '{"name": "fixture/tiny", "require": {"php": "^7.4"}}' . "\n");
        file_put_contents($app . '/a.php', "<?php\n\nfunction a(string \$s): bool\n{\n    return strpos(\$s, 'x') !== false;\n}\n");

        $result = (new RectorRunner(new SymfonyProcessRunner()))
            ->run((new HopRegistry())->get('php-74-to-80'), $app, true, '8.0');

        self::assertSame([], $result->errors, 'Real Rector reported errors: ' . implode("\n", $result->errors));
        $built = glob(RunScratch::dir('rector-container') . '/cache/PHPStan/*') ?: [];
        self::assertNotSame([], $built, "PHPStan's container must be cached in the run scratch directory, not in the shared temp directory.");
    }

    public function test_real_rector_leaves_a_loose_switch_on_a_query_string_alone(): void
    {
        // The demo app's report sorting: $get['order'][0]['column'] is the string
        // "1" from the query string. case 1: matches it; the match arm 1 => does
        // not, so ChangeSwitchToMatchRector would silently send every request to
        // default. Booster must not write that.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', '{"name": "fixture/tiny", "require": {"php": "^7.4"}}' . "\n");
        $source = <<<'PHP'
            <?php

            function orderColumn(array $get): string
            {
                switch ($get['order'][0]['column']) {
                    case 0:
                        $column = 'name';
                        break;
                    case 1:
                        $column = 'date';
                        break;
                    default:
                        $column = '';
                }

                return $column;
            }

            PHP;
        file_put_contents($app . '/report.php', $source);

        $result = (new RectorRunner(new SymfonyProcessRunner()))
            ->run((new HopRegistry())->get('php-74-to-80'), $app, true, '8.0');

        self::assertSame([], $result->errors, 'Real Rector reported errors: ' . implode("\n", $result->errors));
        foreach ($result->files as $file) {
            self::assertStringNotContainsString('match (', $file['diff'], 'A loose switch must never become a strict match.');
        }
        self::assertArrayNotHasKey('ChangeSwitchToMatchRector', $result->rules);
    }

    public function test_composer_json_keeps_phpstan_below_two_four_while_rector_stays_on_two_eight(): void
    {
        // The real-process tests above only pass while Rector and PHPStan stay
        // paired: Rector 2.8.x nests phpdoc-parser 2.4.1, whose
        // TypeAliasTagValueNode predates the $templateTypes property that
        // PHPStan 2.4.0's resolveTypeAliasTags() reads, so one @phpstan-type
        // tag in a vendored class docblock kills the hop ("array_values():
        // Argument #1 ($array) must be of type array, null given"). The old
        // ^2.1 constraint let the pair drift apart once already, and this
        // guard says who moves whom: lift the pin only together with a Rector
        // release built against the newer PHPStan, not by accident.
        $root = dirname(__DIR__);
        self::assertFileExists($root . '/composer.json');
        $require = json_decode((string) file_get_contents($root . '/composer.json'), true)['require'];

        self::assertTrue(
            Semver::satisfies('2.3.7', $require['phpstan/phpstan']),
            'composer.json must still allow a PHPStan 2.3.x beside Rector 2.8.x: ' . $require['phpstan/phpstan'],
        );
        self::assertFalse(
            Semver::satisfies('2.4.0', $require['phpstan/phpstan']),
            'PHPStan must stay below 2.4 while rector/rector is on ~2.8: ' . $require['phpstan/phpstan'],
        );
        self::assertTrue(
            Semver::satisfies('2.8.5', $require['rector/rector']),
            'rector/rector must stay on 2.8.x to match the pinned PHPStan: ' . $require['rector/rector'],
        );
        self::assertFalse(
            Semver::satisfies('2.9.0', $require['rector/rector']),
            'Moving Rector off 2.8 means moving PHPStan with it: ' . $require['rector/rector'],
        );
    }
}
