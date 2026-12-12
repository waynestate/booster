<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Waynestate\Booster\Packaging\PharFiles;
use Waynestate\Booster\Run\ProcessResult;
use Waynestate\Booster\Run\SymfonyProcessRunner;
use Waynestate\Booster\Scan\Finding;
use Waynestate\Booster\Scan\PhpCompatScan;

final class PhpCompatScanTest extends TestCase
{
    /**
     * @param array<string, mixed> $files
     *
     * @return array<string, mixed>
     */
    private function phpcsJson(array $files): array
    {
        return ['totals' => ['errors' => 0, 'warnings' => 0, 'fixable' => 0], 'files' => $files];
    }

    public function test_a_finding_is_parsed_relative_to_the_app(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([
            $app . '/broken.php' => [
                'errors' => 1,
                'warnings' => 1,
                'messages' => [
                    ['message' => 'Function each() is deprecated since PHP 7.2 and removed since PHP 8.0; Use a foreach loop or ArrayIterator instead', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 10, 'column' => 12],
                    ['message' => 'Using ${var} in strings is deprecated since PHP 8.2, use {$var} instead. Found: ${name}', 'source' => 'PHPCompatibility.TextStrings.RemovedDollarBraceStringEmbeds.DeprecatedVariableSyntax', 'severity' => 5, 'fixable' => false, 'type' => 'WARNING', 'line' => 26, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.0');

        self::assertTrue($scan->ok);
        self::assertSame('8.0', $scan->testVersion);
        self::assertSame(1, $scan->errorCount());
        self::assertSame(1, $scan->warningCount());
        self::assertSame('broken.php', $scan->findings[0]->file);
        self::assertSame(10, $scan->findings[0]->line);
        self::assertSame('error', $scan->findings[0]->severity);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved', $scan->findings[0]->source);
        self::assertSame('warning', $scan->findings[1]->severity);
    }

    public function test_the_command_asks_for_the_exact_target_version(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(0, (string) json_encode($json), ''));

        (new PhpCompatScan($fake))->scan($app, '8.4');

        // The first process call is the `phpcs -i` discovery check; the scan
        // itself is the one that carries --standard=PHPCompatibility.
        $scanCommands = $fake->commandsContaining('--standard=PHPCompatibility');
        self::assertCount(1, $scanCommands);
        $command = $scanCommands[0];
        self::assertContains('--standard=PHPCompatibility', $command);
        $i = array_search('--runtime-set', $command, true);
        self::assertFalse($i === false);
        self::assertSame('testVersion', $command[$i + 1]);
        self::assertSame('8.4', $command[$i + 2]);
        self::assertContains('--report=json', $command);
        self::assertContains('--extensions=php,inc', $command);
        self::assertContains('--ignore=(?:^|/)(?:vendor|node_modules|storage)(?:/|\z)', $command);
    }

    public function test_boosters_own_phpcs_gets_the_installed_paths_flag(): void
    {
        // The app has no phpcs of its own, so discovery lands on Booster's
        // vendor/bin/phpcs (present once Booster's dependencies are
        // installed). Both the -i probe and the scan must point phpcs at the
        // bundled standard with --runtime-set installed_paths.
        $app = $this->tempDir();
        $json = $this->phpcsJson([]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(0, (string) json_encode($json), ''));

        (new PhpCompatScan($fake))->scan($app, '8.0');

        $own = PharFiles::path('vendor') . '/bin/phpcs';
        self::assertContains($own, $fake->calls[0]['command']);
        $expected = PharFiles::path('vendor') . '/phpcompatibility/php-compatibility';
        $commands = array_merge($fake->commandsContaining('-i'), $fake->commandsContaining('--standard=PHPCompatibility'));
        self::assertCount(2, $commands);
        foreach ($commands as $command) {
            $i = array_search('installed_paths', $command, true);
            self::assertFalse($i === false);
            self::assertSame('--runtime-set', $command[$i - 1]);
            self::assertSame($expected, $command[$i + 1]);
        }
    }

    public function test_the_app_and_path_launchers_get_no_installed_paths_flag(): void
    {
        $json = $this->phpcsJson([]);
        $clean = static fn(): ProcessResult => new ProcessResult(0, (string) json_encode($json), '');
        $own = PharFiles::path('vendor') . '/bin/phpcs';

        // The app's own phpcs wins discovery: neither its -i probe nor the
        // scan may carry the flag.
        $app = $this->tempDir();
        mkdir($app . '/vendor/bin', 0775, true);
        file_put_contents($app . '/vendor/bin/phpcs', '');
        $appFake = $this->phpcsFake($clean);

        (new PhpCompatScan($appFake))->scan($app, '8.0');

        self::assertContains($app . '/vendor/bin/phpcs', $appFake->calls[0]['command']);
        self::assertCount(0, $appFake->commandsContaining('installed_paths'));

        // With Booster's own phpcs unable to run, discovery falls through to
        // phpcs on the PATH. The probe of Booster's own copy keeps the flag
        // (it is Booster's launcher); the PATH launcher's probe and scan must
        // not carry it.
        $bare = $this->tempDir();
        $pathFake = new FakeProcessRunner(static function (array $command) use ($clean, $own): ProcessResult {
            if (in_array('-i', $command, true)) {
                if (in_array($own, $command, true)) {
                    return new ProcessResult(1, '', 'could not run');
                }

                return new ProcessResult(0, self::PHPCOMPAT_STANDARDS, '');
            }

            return $clean();
        });

        (new PhpCompatScan($pathFake))->scan($bare, '8.0');

        self::assertContains('phpcs', $pathFake->calls[1]['command']);
        self::assertContains('installed_paths', $pathFake->calls[0]['command']);
        self::assertNotContains('installed_paths', $pathFake->calls[1]['command']);
        self::assertNotContains('installed_paths', $pathFake->calls[2]['command']);
    }

    public function test_a_clean_app_has_no_findings(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(0, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.5');

        self::assertTrue($scan->ok);
        self::assertSame([], $scan->findings);
        self::assertSame(0, $scan->errorCount());
        self::assertSame(0, $scan->warningCount());
    }

    public function test_a_missing_binary_is_reported_not_thrown(): void
    {
        // The real runner against a path that does not exist. phpcs runs under
        // Booster's own PHP, so a missing binary is PHP's "Could not open
        // input file" (exit 1, no JSON): the scan turns that into a scan error
        // instead of an exception.
        $scan = (new PhpCompatScan(new SymfonyProcessRunner(), '/nonexistent/phpcs'))->scan('/srv/app', '8.0');

        self::assertFalse($scan->ok);
        self::assertStringContainsString('without a JSON report', (string) $scan->error);
        self::assertStringContainsString('/nonexistent/phpcs', (string) $scan->error);
    }

    public function test_a_running_phpcs_without_the_standard_points_at_reinstalling_boosters_dependencies(): void
    {
        $app = $this->tempDir();
        // The app's own phpcs is present: it runs, but its standard list
        // lacks PHPCompatibility, as does every other candidate's.
        mkdir($app . '/vendor/bin', 0775, true);
        file_put_contents($app . '/vendor/bin/phpcs', '');
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(0, "The installed standards are PEAR, PSR1, PSR2, PSR12, Squiz, Zend\n", ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.0');

        self::assertFalse($scan->ok);
        self::assertSame("PHPCompatibility is not registered. Booster ships the tool with its dependencies; reinstall Booster's dependencies with: composer install in Booster's folder, or download the PHAR again", (string) $scan->error);
    }

    public function test_no_running_phpcs_points_at_reinstalling_boosters_dependencies(): void
    {
        $app = $this->tempDir();
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(1, '', 'phpcs: command not found'));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.0');

        self::assertFalse($scan->ok);
        self::assertSame("PHP compatibility scan skipped: no PHP_CodeSniffer carrying PHPCompatibility could run. Booster ships the tool; reinstall Booster's dependencies with: composer install in Booster's folder, or download the PHAR again", (string) $scan->error);
    }

    public function test_a_crash_without_json_is_a_scan_error(): void
    {
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(4, '', 'segfault'));

        $scan = (new PhpCompatScan($fake, '/bin/true'))->scan('/srv/app', '8.0');

        self::assertFalse($scan->ok);
        self::assertStringContainsString('exited 4', (string) $scan->error);
    }

    public function test_internal_no_code_found_is_dropped_from_findings(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([
            $app . '/include.html' => [
                'errors' => 1,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'No code found in this file', 'source' => 'Internal.NoCodeFound', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 1, 'column' => 1],
                ],
            ],
            $app . '/broken.php' => [
                'errors' => 1,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function each() is deprecated since PHP 7.2 and removed since PHP 8.0; Use a foreach loop or ArrayIterator instead', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 10, 'column' => 12],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.0');

        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('broken.php', $scan->findings[0]->file);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved', $scan->findings[0]->source);
    }

    public function test_the_result_serialises_for_json_output(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([
            $app . '/a.php' => [
                'errors' => 1,
                'warnings' => 0,
                'messages' => [['message' => 'm', 'source' => 's', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 3, 'column' => 1]],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $array = (new PhpCompatScan($fake))->scan($app, '8.1')->toArray();

        self::assertSame('ok', $array['status']);
        self::assertSame('8.1', $array['test_version']);
        self::assertNull($array['error']);
        self::assertSame(1, $array['errors']);
        self::assertSame(0, $array['warnings']);
        self::assertSame('a.php', $array['findings'][0]['file']);
        self::assertSame(3, $array['findings'][0]['line']);
    }

    public function test_oci8_declaration_edge_cases(): void
    {
        $makeJson = function (string $app): array {
            return $this->phpcsJson([
                $app . '/oracle-check.php' => [
                    'errors' => 2,
                    'warnings' => 0,
                    'messages' => [
                        ['message' => 'Function oci_error() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_errorRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 181, 'column' => 9],
                        ['message' => 'Function mysql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 200, 'column' => 9],
                    ],
                ],
            ]);
        };

        // require-dev declares oci8 too.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['require-dev' => ['ext-oci8' => '*']]));
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($makeJson($app)), ''));
        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');
        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', $scan->findings[0]->source);

        // Invalid JSON behaves exactly as today: oci finding kept.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', '{not json');
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($makeJson($app)), ''));
        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');
        self::assertTrue($scan->ok);
        self::assertCount(2, $scan->findings);

        // ext-oci8 in a section that is not a declaration does not declare it: oci finding kept.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['scripts' => ['ext-oci8' => '*']]));
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($makeJson($app)), ''));
        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');
        self::assertTrue($scan->ok);
        self::assertCount(2, $scan->findings);

        // The key alone declares it, even with a null value.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['config' => ['platform' => ['ext-oci8' => null]]]));
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($makeJson($app)), ''));
        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');
        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);

        // Match is case insensitive, and only the exact removed-since pattern drops.
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['require' => ['ext-oci8' => '*']]));
        $json = $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 3,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function OCI_ERROR() is removed since PHP 8.4', 'source' => 's1', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 1, 'column' => 1],
                    ['message' => 'Function oci_fetch_all() is deprecated since PHP 5.5 and removed since PHP 8.4', 'source' => 's2', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 2, 'column' => 1],
                    ['message' => 'The function oci_error() is removed since PHP 8.4', 'source' => 's3', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 3, 'column' => 1],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));
        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');
        self::assertTrue($scan->ok);
        self::assertCount(2, $scan->findings);
        self::assertSame('s2', $scan->findings[0]->source);
        self::assertSame('s3', $scan->findings[1]->source);

        // Dropping findings changes nothing about the result shape.
        $array = $scan->toArray();
        self::assertSame(['status', 'test_version', 'error', 'errors', 'warnings', 'findings', 'hints'], array_keys($array));
        self::assertSame('ok', $array['status']);
        self::assertSame('8.4', $array['test_version']);
        self::assertNull($array['error']);
        self::assertSame(2, $array['errors']);
        self::assertSame(0, $array['warnings']);
        self::assertSame([
            'Left out 1 "oci_*() and OCI_* removed since PHP 8.4" finding: the app declares ext-oci8 in composer.json, and the PECL extension provides the functions.',
        ], $array['hints']);
    }

    public function test_config_platform_ext_oci8_drops_oci_removed_findings(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode([
            'name' => 'wayne/oracle-check',
            'config' => ['platform' => ['php' => '8.3.0', 'ext-oci8' => '8.4']],
        ]));
        $json = $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 2,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function oci_error() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_errorRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 181, 'column' => 9],
                    ['message' => 'Function mysql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 200, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('oracle-check.php', $scan->findings[0]->file);
        self::assertSame(200, $scan->findings[0]->line);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', $scan->findings[0]->source);
    }

    public function test_require_ext_oci8_drops_oci_removed_findings(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode([
            'name' => 'wayne/oracle-check',
            'require' => ['php' => '^8.3', 'ext-oci8' => '*'],
        ]));
        $json = $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 2,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function oci_error() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_errorRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 181, 'column' => 9],
                    ['message' => 'Function mysql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 200, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('oracle-check.php', $scan->findings[0]->file);
        self::assertSame(200, $scan->findings[0]->line);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', $scan->findings[0]->source);
    }

    public function test_suggest_ext_oci8_drops_oci_removed_findings_and_says_so(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode([
            'name' => 'wayne/oracle-check',
            'require' => ['php' => '^8.3'],
            'suggest' => ['ext-oci8' => 'Oracle support'],
        ]));
        $json = $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 2,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function oci_error() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_errorRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 181, 'column' => 9],
                    ['message' => 'Function mysql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 200, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('oracle-check.php', $scan->findings[0]->file);
        self::assertSame(200, $scan->findings[0]->line);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', $scan->findings[0]->source);
        self::assertSame([
            'Left out 1 "oci_*() and OCI_* removed since PHP 8.4" finding: the app declares ext-oci8 in composer.json, and the PECL extension provides the functions.',
        ], $scan->hints);
    }

    public function test_without_ext_oci8_the_oci_removed_finding_is_kept(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 2,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function oci_error() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_errorRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 181, 'column' => 9],
                    ['message' => 'Function mysql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 200, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(2, $scan->findings);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.oci_errorRemoved', $scan->findings[0]->source);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', $scan->findings[1]->source);
    }

    /**
     * One oci function PHP 8.4 moved to PECL, one the oci8 extension itself
     * dropped in PHP 8.0, and a mysql call, the way phpcs reports them.
     *
     * @return array<string, mixed>
     */
    private function ociJson(string $app): array
    {
        return $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 3,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function oci_connect() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 10, 'column' => 9],
                    ['message' => 'Function oci_internal_debug() is removed since PHP 8.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_internal_debugRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 20, 'column' => 9],
                    ['message' => 'Function mysql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 30, 'column' => 9],
                ],
            ],
        ]);
    }

    /**
     * The Oracle findings a fresh Sourdough app draws: one oci function PHP
     * 8.4 moved to PECL and the two oci8 constants it moved with it, the way
     * phpcs reports them.
     *
     * @return array<string, mixed>
     */
    private function ociConstantsJson(string $app): array
    {
        return $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 3,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function oci_connect() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 10, 'column' => 9],
                    ['message' => 'The constant "OCI_FETCHSTATEMENT_BY_ROW" is removed since PHP 8.4', 'source' => 'PHPCompatibility.Constants.RemovedConstants.oci_fetchstatement_by_rowRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 40, 'column' => 9],
                    ['message' => 'The constant "OCI_ASSOC" is removed since PHP 8.4', 'source' => 'PHPCompatibility.Constants.RemovedConstants.oci_assocRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 50, 'column' => 9],
                ],
            ],
        ]);
    }

    /**
     * @return array{list<string>, list<string>} "line:source" of each finding the scan kept, and its hints
     */
    private function ociScan(string $app): array
    {
        return $this->runOciScan($app, $this->ociJson($app));
    }

    /**
     * @return array{list<string>, list<string>} "line:source" of each finding the scan kept, and its hints
     */
    private function ociConstantsScan(string $app): array
    {
        return $this->runOciScan($app, $this->ociConstantsJson($app));
    }

    /**
     * @param array<string, mixed> $json
     *
     * @return array{list<string>, list<string>} "line:source" of each finding the scan kept, and its hints
     */
    private function runOciScan(string $app, array $json): array
    {
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));
        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');
        self::assertTrue($scan->ok);

        return [array_map(static fn(Finding $finding): string => $finding->line . ':' . $finding->source, $scan->findings), $scan->hints];
    }

    public function test_a_citadel_kit_leaves_out_the_oci_moved_to_pecl_findings_and_says_so(): void
    {
        $kits = [
            // What a fresh Sourdough app carries: Squire's mirror of Citadel's Dockerfile.
            '.squire/Dockerfile' => "# BASE_IMAGE is the real Citadel image (citadel/php-apache:8.6r1)\nARG BASE_IMAGE\nFROM \${BASE_IMAGE}\n",
            '.env.squire.example' => "SQUIRE_BASE_IMAGE=citadel/php-apache:8.4r5\n",
            '.env.squire' => "SQUIRE_BASE_IMAGE=citadel/php-apache:8.4r5\n",
            'docker-compose.squire.yml' => "SQUIRE_BASE_IMAGE=citadel/php-apache:8.4r5\n",
            'parity.json' => '{"version": 1, "image": "citadel/php-apache:8.5r3"}',
        ];
        foreach ($kits as $kitFile => $content) {
            $app = $this->tempDir();
            if (!is_dir(dirname($app . '/' . $kitFile))) {
                mkdir(dirname($app . '/' . $kitFile), 0775, true);
            }
            file_put_contents($app . '/' . $kitFile, $content);

            [$kept, $hints] = $this->ociScan($app);

            self::assertSame([
                '20:PHPCompatibility.FunctionUse.RemovedFunctions.oci_internal_debugRemoved',
                '30:PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved',
            ], $kept, $kitFile);
            self::assertSame([
                'Left out 1 "oci_*() and OCI_* removed since PHP 8.4" finding: the app deploys on Citadel (citadel/php-apache in ' . $kitFile . '), and Citadel\'s PHP images install oci8 from PECL.',
            ], $hints, $kitFile);
        }
    }

    public function test_a_kit_on_another_image_keeps_the_oci_findings_and_explains_them(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/.env.squire.example', "SQUIRE_BASE_IMAGE=php:8.4-apache\n");

        [$kept, $hints] = $this->ociScan($app);

        self::assertCount(3, $kept);
        self::assertCount(1, $hints);
        self::assertStringStartsWith('The oci_*() and OCI_* lines mean PHP 8.4 moved oci8 out of its own download and into PECL', $hints[0]);
        self::assertStringContainsString('Declare ext-oci8 in composer.json', $hints[0]);
    }

    public function test_declaring_ext_oci8_leaves_out_only_the_moved_functions_and_says_so(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['require' => ['ext-oci8' => '*']]));
        file_put_contents($app . '/.env.squire.example', "SQUIRE_BASE_IMAGE=citadel/php-apache:8.4r5\n");

        [$kept, $hints] = $this->ociScan($app);

        // The function oci8 itself dropped in 8.0 is gone from PECL too: it stays.
        self::assertSame([
            '20:PHPCompatibility.FunctionUse.RemovedFunctions.oci_internal_debugRemoved',
            '30:PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved',
        ], $kept);
        // Both reasons hold here; the declaration is the more direct one.
        self::assertSame([
            'Left out 1 "oci_*() and OCI_* removed since PHP 8.4" finding: the app declares ext-oci8 in composer.json, and the PECL extension provides the functions.',
        ], $hints);
    }

    public function test_a_citadel_kit_leaves_out_the_oci_constants_too(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/.env.squire.example', "SQUIRE_BASE_IMAGE=citadel/php-apache:8.4r5\n");

        [$kept, $hints] = $this->ociConstantsScan($app);

        self::assertSame([], $kept);
        self::assertSame([
            'Left out 3 "oci_*() and OCI_* removed since PHP 8.4" findings: the app deploys on Citadel (citadel/php-apache in .env.squire.example), and Citadel\'s PHP images install oci8 from PECL.',
        ], $hints);
    }

    public function test_without_a_kit_or_ext_oci8_the_oci_function_and_constant_findings_stay(): void
    {
        $app = $this->tempDir();

        [$kept, $hints] = $this->ociConstantsScan($app);

        self::assertCount(3, $kept);
        self::assertContains('10:PHPCompatibility.FunctionUse.RemovedFunctions.oci_connectRemoved', $kept);
        self::assertContains('40:PHPCompatibility.Constants.RemovedConstants.oci_fetchstatement_by_rowRemoved', $kept);
        self::assertContains('50:PHPCompatibility.Constants.RemovedConstants.oci_assocRemoved', $kept);
        self::assertCount(1, $hints);
        self::assertStringStartsWith('The oci_*() and OCI_* lines mean', $hints[0]);
    }

    public function test_an_oci_constant_removed_before_php_8_4_stays_even_with_ext_oci8(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['require' => ['ext-oci8' => '*']]));
        $json = $this->phpcsJson([
            $app . '/oracle-check.php' => [
                'errors' => 2,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'The constant "OCI_DEFAULT" is removed since PHP 8.0', 'source' => 'PHPCompatibility.Constants.RemovedConstants.oci_defaultRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 40, 'column' => 9],
                    ['message' => 'Function oci_error() is removed since PHP 8.4', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.oci_errorRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 50, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('PHPCompatibility.Constants.RemovedConstants.oci_defaultRemoved', $scan->findings[0]->source);
        self::assertSame([
            'Left out 1 "oci_*() and OCI_* removed since PHP 8.4" finding: the app declares ext-oci8 in composer.json, and the PECL extension provides the functions.',
        ], $scan->hints);
    }

    public function test_an_app_without_oci_calls_gets_no_oci_hint(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([
            $app . '/legacy.php' => [
                'errors' => 1,
                'warnings' => 0,
                'messages' => [
                    ['message' => 'Function mysql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mysql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 3, 'column' => 1],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertCount(1, $scan->findings);
        self::assertSame([], $scan->hints);
    }

    public function test_oracle_removed_extension_finding_is_dropped_but_mysql_stays(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([
            $app . '/index.php' => [
                'errors' => 2,
                'warnings' => 0,
                'messages' => [
                    ['message' => "Extension 'oracle' is removed since PHP 5.1; use oci8 or pdo_oci instead", 'source' => 'PHPCompatibility.Extensions.RemovedExtensions.oracleRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 120, 'column' => 9],
                    ['message' => "Extension 'mysql' is removed since PHP 7.0; use mysqli instead", 'source' => 'PHPCompatibility.Extensions.RemovedExtensions.mysqlRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 200, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('index.php', $scan->findings[0]->file);
        self::assertSame(200, $scan->findings[0]->line);
        self::assertSame('PHPCompatibility.Extensions.RemovedExtensions.mysqlRemoved', $scan->findings[0]->source);
        self::assertSame(1, $scan->errorCount());
        self::assertSame(0, $scan->warningCount());
        foreach ($scan->findings as $finding) {
            self::assertNotSame('PHPCompatibility.Extensions.RemovedExtensions.oracleRemoved', $finding->source);
        }
    }

    public function test_oracle_source_matching_is_case_insensitive_and_prefix_based(): void
    {
        $app = $this->tempDir();
        $json = $this->phpcsJson([
            $app . '/index.php' => [
                'errors' => 5,
                'warnings' => 0,
                'messages' => [
                    ['message' => "Extension 'oracle' is removed since PHP 5.1; use oci8 or pdo_oci instead", 'source' => 'phpcompatibility.extensions.removedextensions.oracleremoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 1, 'column' => 9],
                    ['message' => "Extension 'oracle' is removed since PHP 5.1; use oci8 or pdo_oci instead", 'source' => 'PHPCOMPATIBILITY.EXTENSIONS.REMOVEDEXTENSIONS.ORACLEREMOVED', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 2, 'column' => 9],
                    ['message' => "Extension 'mysql' is removed since PHP 7.0; use mysqli instead", 'source' => 'PHPCompatibility.Extensions.RemovedExtensions.mysqlRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 3, 'column' => 9],
                    ['message' => 'Function mssql_connect() is removed since PHP 7.0', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.mssql_connectRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 4, 'column' => 9],
                    ['message' => 'Something without a source', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 5, 'column' => 9],
                ],
            ],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(3, $scan->findings);
        self::assertSame('PHPCompatibility.Extensions.RemovedExtensions.mysqlRemoved', $scan->findings[0]->source);
        self::assertSame('PHPCompatibility.FunctionUse.RemovedFunctions.mssql_connectRemoved', $scan->findings[1]->source);
        self::assertSame('', $scan->findings[2]->source);
        self::assertSame(3, $scan->errorCount());
        self::assertSame(0, $scan->warningCount());
    }

    /**
     * phpcs output for a Pest test file and a helper outside tests/, each
     * using $this in a closure, plus one real finding in the test file.
     *
     * @return array<string, mixed>
     */
    private function pestJson(string $app): array
    {
        $thisOutside = static fn(int $line): array => ['message' => 'Closures / anonymous functions only have access to $this if used within a class or when bound to an object using bindTo(). Please verify.', 'source' => 'PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundOutsideClass', 'severity' => 5, 'fixable' => false, 'type' => 'WARNING', 'line' => $line, 'column' => 5];

        return $this->phpcsJson([
            $app . '/tests/Feature/AccessTest.php' => [
                'errors' => 1,
                'warnings' => 2,
                'messages' => [
                    $thisOutside(14),
                    $thisOutside(24),
                    ['message' => 'Function each() is deprecated since PHP 7.2 and removed since PHP 8.0; Use a foreach loop or ArrayIterator instead', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 30, 'column' => 9],
                ],
            ],
            $app . '/app/helpers.php' => [
                'errors' => 0,
                'warnings' => 1,
                'messages' => [$thisOutside(7)],
            ],
        ]);
    }

    public function test_a_pest_app_drops_bound_this_warnings_in_its_tests_only(): void
    {
        foreach (['require-dev', 'require'] as $section) {
            $app = $this->tempDir();
            file_put_contents($app . '/composer.json', (string) json_encode([$section => ['pestphp/pest' => '^4.0']]));
            $json = $this->pestJson($app);
            $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

            $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

            self::assertTrue($scan->ok);
            $kept = array_map(static fn($f): string => $f->file . ':' . $f->line, $scan->findings);
            self::assertSame(['tests/Feature/AccessTest.php:30', 'app/helpers.php:7'], $kept, 'Pest in ' . $section . ': only the bound-$this warnings under tests/ go');
        }
    }

    public function test_a_laravel_app_drops_the_bound_this_warning_in_routes_console_only(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['require' => ['laravel/framework' => '^13.0']]));
        $thisOutside = static fn(int $line): array => ['message' => 'Closures / anonymous functions only have access to $this if used within a class or when bound to an object using bindTo(). Please verify.', 'source' => 'PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundOutsideClass', 'severity' => 5, 'fixable' => false, 'type' => 'WARNING', 'line' => $line, 'column' => 5];
        $json = $this->phpcsJson([
            $app . '/routes/console.php' => ['errors' => 0, 'warnings' => 1, 'messages' => [$thisOutside(7)]],
            $app . '/routes/web.php' => ['errors' => 0, 'warnings' => 1, 'messages' => [$thisOutside(9)]],
        ]);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(1, $scan->findings);
        self::assertSame('routes/web.php', $scan->findings[0]->file);
    }

    public function test_without_pest_the_bound_this_warnings_stay(): void
    {
        $app = $this->tempDir();
        file_put_contents($app . '/composer.json', (string) json_encode(['require-dev' => ['phpunit/phpunit' => '^12.0']]));
        $json = $this->pestJson($app);
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        $scan = (new PhpCompatScan($fake))->scan($app, '8.4');

        self::assertTrue($scan->ok);
        self::assertCount(4, $scan->findings);
        self::assertSame(3, $scan->warningCount());
    }
}
