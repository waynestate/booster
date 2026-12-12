<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Symfony\Component\Console\Tester\ApplicationTester;
use Waynestate\Booster\Console\BoosterApplication;
use Waynestate\Booster\Policy\PolicyLocator;
use Waynestate\Booster\Run\ProcessResult;
use Waynestate\Booster\Scan\WayneAuthScan;

final class CliTest extends TestCase
{
    /**
     * @param array<string, mixed> $input
     * @param list<string>         $inputs answers fed to an interactive run, one per prompt
     *
     * @return array{int, string, string} exit code, standard output, standard error
     */
    private function boosterStreams(array $input, ?FakeProcessRunner $fake = null, bool $interactive = false, array $inputs = []): array
    {
        $app = new BoosterApplication($fake);
        $app->setAutoExit(false);
        $tester = new ApplicationTester($app);
        if ($inputs !== []) {
            $tester->setInputs($inputs);
        }
        $exit = $tester->run($input, ['capture_stderr_separately' => true, 'interactive' => $interactive]);

        return [$exit, $tester->getDisplay(), $tester->getErrorOutput()];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $inputs answers fed to an interactive run, one per prompt
     *
     * @return array{int, string}
     */
    private function booster(array $input, ?FakeProcessRunner $fake = null, bool $interactive = false, array $inputs = []): array
    {
        [$exit, $display, $error] = $this->boosterStreams($input, $fake, $interactive, $inputs);

        return [$exit, $display . $error];
    }

    /** A FakeProcessRunner whose discovery finds PHPCompatibility and whose scan reports a clean app. */
    private function cleanPhpcsFake(): FakeProcessRunner
    {
        return $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''));
    }

    /**
     * A FakeProcessRunner that answers both discovery probes (phpcs -i,
     * phpstan --version) and hands the real scans to $phpcs and $phpstan.
     */
    private function dualFake(callable $phpcs, callable $phpstan): FakeProcessRunner
    {
        return new FakeProcessRunner(static function (array $command) use ($phpcs, $phpstan): ProcessResult {
            if (in_array('-i', $command, true)) {
                return new ProcessResult(0, self::PHPCOMPAT_STANDARDS, '');
            }
            if (in_array('--version', $command, true)) {
                return new ProcessResult(0, "PHPStan - PHP Static Analysis Tool 2.3.5\n", '');
            }
            if (in_array('analyse', $command, true)) {
                return $phpstan();
            }

            return $phpcs();
        });
    }

    /**
     * @param array<string, mixed> $files
     *
     * @return array<string, mixed>
     */
    private function phpstanReport(array $files): array
    {
        return ['totals' => ['errors' => 1, 'file_errors' => 1], 'files' => $files, 'errors' => []];
    }

    /** A FakeProcessRunner whose Rector preview changes 201 files, so a hop is over the review threshold. */
    private function thresholdFake(): FakeProcessRunner
    {
        return new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git' || $command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (($command[2] ?? '') === 'check') {
                return new ProcessResult(0, '{"result":"pass","findings":[]}', '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => self::bigFileDiffs(201)]), '');
        });
    }

    /**
     * @return list<array{file: string, diff: string}>
     */
    private static function bigFileDiffs(int $count): array
    {
        $files = [];
        for ($i = 0; $i < $count; $i++) {
            $files[] = ['file' => sprintf('/x/src/F%03d.php', $i), 'diff' => 'd'];
        }

        return $files;
    }

    public function test_plan_prints_the_hops_in_order(): void
    {
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84'], $this->cleanPhpcsFake());

        self::assertSame(0, $exit);
        self::assertStringContainsString('1. php-74-to-80', $out);
        self::assertStringContainsString('5. php-83-to-84', $out);
        self::assertStringNotContainsString('php-84-to-85', $out);
        // Automatic steps drop the gate id and say in plain words where the tests run.
        self::assertStringNotContainsString('[target-image-tests]', $out);
        self::assertStringContainsString("1. php-74-to-80\n   Move PHP 7.4 code to PHP 8.0.\n   After this step your tests run in a container.", $out);
        self::assertStringContainsString('PHPCompatibility check for PHP 8.0: no findings.', $out);
    }

    public function test_plan_labels_manual_steps_in_plain_words(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', json_encode([
            'require' => ['php' => '^7.4'],
            'require-dev' => ['phpunit/phpunit' => '^8.0'],
        ]));

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--no-scan' => true, '--no-package-check' => true]);

        self::assertSame(0, $exit);
        // The manual hop is marked in plain words, not with its internal gate id.
        self::assertStringContainsString('phpunit-to-9-manual  [manual: you do this one by hand]', $out);
        self::assertStringNotContainsString('[manual-review]', $out);
        self::assertStringNotContainsString('[target-image-tests]', $out);
    }

    public function test_plan_until_cuts_the_printed_plan(): void
    {
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--until' => 'php-80-to-81'], $this->cleanPhpcsFake());

        self::assertSame(0, $exit);
        self::assertStringContainsString('1. php-74-to-80', $out);
        self::assertStringContainsString('2. php-80-to-81', $out);
        self::assertStringNotContainsString('php-81-to-82', $out);
        self::assertStringContainsString('PHP: 7.4 -> 8.1', $out);
    }

    public function test_plan_only_prints_a_single_step(): void
    {
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--only' => 'php-74-to-80'], $this->cleanPhpcsFake());

        self::assertSame(0, $exit);
        self::assertStringContainsString('1. php-74-to-80', $out);
        self::assertStringNotContainsString('php-80-to-81', $out);
        self::assertStringContainsString('PHP: 7.4 -> 8.0', $out);
    }

    public function test_plan_refuses_until_and_only_together(): void
    {
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--until' => 'php-80-to-81', '--only' => 'php-74-to-80']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('not both', $out);
    }

    public function test_plan_json_is_machine_readable(): void
    {
        // Laravel 13 runs to PHP 8.5, so pin the PHP target; the test is about the JSON shape.
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('laravel-blade'), '--today' => self::TODAY, '--to-php' => '8.5', '--format' => 'json'], $this->cleanPhpcsFake());
        $data = json_decode($out, true);

        self::assertSame(0, $exit);
        self::assertSame('laravel-blade', $data['project']['app_type']);
        self::assertSame('phpunit-10-to-11', $data['steps'][0]['hop']['id']);
        // The example requires no third-party packages, so the check finds
        // nothing to say, but the key must be present.
        self::assertSame([], $data['package_checks']);
        self::assertSame(PolicyLocator::defaultOrigin(), $data['policy']);
        self::assertSame('ok', $data['php_compat']['status']);
        self::assertSame('8.3', $data['php_compat']['test_version']);
    }

    public function test_plan_no_package_check_skips_the_dependency_check(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', json_encode([
            'require' => ['php' => '^8.3', 'laravel/framework' => '^12.0', 'acme/not-on-packagist' => '^1.0'],
        ]));

        // Laravel 13 runs to PHP 8.5, so pin the PHP target; the test is about the skipped check.
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--to-php' => '8.5', '--no-scan' => true, '--no-package-check' => true, '--format' => 'json']);
        $data = json_decode($out, true);

        self::assertSame(0, $exit);
        self::assertSame([], $data['package_checks']);
    }

    public function test_the_policy_option_replaces_the_creed_package_policy(): void
    {
        $policy = $this->tempDir() . '/policy.json';
        $json = json_decode((string) file_get_contents(PolicyLocator::defaultPath()), true);
        // Retire the two newest lines so the modified policy's newest target is 8.4.
        $json['components']['php']['versions']['8.5']['security_until'] = '2020-01-01';
        $json['components']['php']['versions']['8.5']['active_until'] = '2020-01-01';
        $json['components']['php']['versions']['8.6']['security_until'] = '2020-01-01';
        $json['components']['php']['versions']['8.6']['active_until'] = '2020-01-01';
        file_put_contents($policy, json_encode($json));

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--policy' => $policy, '--format' => 'json'], $this->cleanPhpcsFake());
        $data = json_decode($out, true);

        self::assertSame(0, $exit);
        self::assertSame('8.4', $data['target_php']);
        self::assertSame($policy, $data['policy']);
    }

    public function test_a_missing_policy_file_is_exit_2(): void
    {
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--policy' => '/nonexistent/policy.json']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('does not exist', $out);
    }

    public function test_plan_shows_the_phpcompat_findings(): void
    {
        $app = $this->example('raw-php');
        $json = [
            'totals' => ['errors' => 1, 'warnings' => 0, 'fixable' => 0],
            'files' => [
                $app . '/src/Legacy.php' => [
                    'errors' => 1,
                    'warnings' => 0,
                    'messages' => [['message' => 'Function each() is deprecated since PHP 7.2 and removed since PHP 8.0; Use a foreach loop or ArrayIterator instead', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 12, 'column' => 9]],
                ],
            ],
        ];
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--today' => self::TODAY, '--goal' => 'php-74-to-84'], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPCompatibility check for PHP 8.0: 1 error, 0 warnings.', $out);
        self::assertStringContainsString('src/Legacy.php:12 [error] Function each()', $out);
    }

    public function test_plan_no_scan_skips_the_scan(): void
    {
        $fake = $this->cleanPhpcsFake();

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--no-scan' => true], $fake);

        self::assertSame(0, $exit);
        self::assertStringNotContainsString('PHPCompatibility check for PHP', $out);
        self::assertSame([], $fake->calls);
    }

    public function test_plan_with_no_steps_says_there_is_nothing_to_run(): void
    {
        // The app sits on the newest line the policy supports, so the plan has no steps.
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', json_encode(['require' => ['php' => '^8.6']]));

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--no-scan' => true, '--no-package-check' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Nothing was changed. Your app is already at the target, so there is nothing to run.', $out);
        self::assertStringNotContainsString('Preview the edits', $out);
    }

    public function test_plan_footer_points_at_the_dry_run_and_names_manual_steps(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', json_encode([
            'require' => ['php' => '^7.4'],
            'require-dev' => ['phpunit/phpunit' => '^8.0'],
        ]));

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--no-scan' => true, '--no-package-check' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('phpunit-to-9-manual', $out);
        self::assertStringContainsString('Nothing was changed. The numbered list above is the order Booster would do things; "PHPCompatibility check" and "PHPStan" are advice', $out);
        self::assertStringContainsString('for you to read, not errors.', $out);
        self::assertStringContainsString('Booster does every numbered step above when you run it. Steps marked [manual: you do this one by hand] are yours to do by hand.', $out);
        // The plan flags ride along, so both lines run the plan just shown.
        self::assertStringContainsString('Preview the edits: php bin/booster run --path=' . $dir . ' --today=' . self::TODAY . ' --goal=php-74-to-84 --no-package-check --dry-run', $out);
        self::assertStringContainsString('(The real run needs Docker or Podman, and your app committed in git: php bin/booster run --path=' . $dir . ' --today=' . self::TODAY . ' --goal=php-74-to-84 --no-package-check)', $out);
    }

    public function test_plan_survives_a_broken_scan(): void
    {
        // Discovery succeeds (the standard is present) but the scan itself
        // fails; the plan must survive that.
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(3, '', 'ERROR: the standard does not exist'));

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84'], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('1. php-74-to-80', $out);
        self::assertStringContainsString('PHPCompatibility scan: could not run', $out);
        self::assertStringContainsString('the standard does not exist', $out);
    }

    public function test_plan_survives_a_missing_standard(): void
    {
        // No candidate phpcs carries PHPCompatibility (they run, but the
        // installer plugin never registered the standard), so discovery gives
        // up before any scan runs. The plan must still print and exit as if
        // the scan had never happened.
        $fake = new FakeProcessRunner(static fn(array $command): ProcessResult => in_array('-i', $command, true)
            ? new ProcessResult(0, "The installed standards are PEAR, PSR1, PSR2, PSR12, Squiz, Zend\n", '')
            : new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''));

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84'], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('1. php-74-to-80', $out);
        self::assertStringContainsString('PHPCompatibility scan: could not run', $out);
        self::assertStringContainsString("PHPCompatibility is not registered. Booster ships the tool with its dependencies; reinstall Booster's dependencies with: composer install in Booster's folder, or download the PHAR again", $out);
    }

    public function test_scan_prints_the_findings_and_exits_0(): void
    {
        $app = $this->example('raw-php');
        $json = [
            'totals' => ['errors' => 1, 'warnings' => 1, 'fixable' => 0],
            'files' => [
                $app . '/src/Legacy.php' => [
                    'errors' => 1,
                    'warnings' => 1,
                    'messages' => [
                        ['message' => 'Function create_function() is deprecated since PHP 7.2 and removed since PHP 8.0; Use an anonymous function instead', 'source' => 'PHPCompatibility.FunctionUse.RemovedFunctions.create_functionDeprecatedRemoved', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 20, 'column' => 12],
                        ['message' => 'Using ${var} in strings is deprecated since PHP 8.2, use {$var} instead. Found: ${name}', 'source' => 'PHPCompatibility.TextStrings.RemovedDollarBraceStringEmbeds.DeprecatedVariableSyntax', 'severity' => 5, 'fixable' => false, 'type' => 'WARNING', 'line' => 26, 'column' => 9],
                    ],
                ],
            ],
        ];
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $app, '--php' => '8.0'], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPCompatibility check for PHP 8.0: 1 error, 1 warning.', $out);
        self::assertStringContainsString('src/Legacy.php:20 [error] Function create_function()', $out);
        self::assertStringContainsString('src/Legacy.php:26 [warning] Using ${var}', $out);
    }

    public function test_scan_ends_with_the_hints_footer(): void
    {
        $app = $this->example('raw-php');
        $json = [
            'totals' => ['errors' => 1, 'warnings' => 0, 'fixable' => 0],
            'files' => [
                $app . '/src/Legacy.php' => [
                    'errors' => 1,
                    'warnings' => 0,
                    'messages' => [['message' => 'm', 'source' => 's', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 3, 'column' => 1]],
                ],
            ],
        ];
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $app, '--php' => '8.0'], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Nothing was changed. These are hints, not failures: scan exits with success even when it lists problems.', $out);
        self::assertStringContainsString('Next: php bin/booster plan --path=' . $app . '    (to see the steps that fix them)', $out);
    }

    public function test_scan_json_reports_the_full_result(): void
    {
        $app = $this->example('raw-php');
        $json = [
            'totals' => ['errors' => 1, 'warnings' => 0, 'fixable' => 0],
            'files' => [
                $app . '/src/Legacy.php' => [
                    'errors' => 1,
                    'warnings' => 0,
                    'messages' => [['message' => 'm', 'source' => 's', 'severity' => 5, 'fixable' => false, 'type' => 'ERROR', 'line' => 3, 'column' => 1]],
                ],
            ],
        ];
        $fake = $this->phpcsFake(static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($json), ''));

        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $app, '--php' => '8.1', '--format' => 'json'], $fake);
        $data = json_decode($out, true);

        self::assertSame(0, $exit);
        self::assertSame('ok', $data['status']);
        self::assertSame('8.1', $data['test_version']);
        self::assertSame(1, $data['errors']);
        self::assertSame('src/Legacy.php', $data['findings'][0]['file']);
    }

    public function test_scan_requires_a_known_php_version(): void
    {
        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $this->example('raw-php'), '--php' => 'banana']);
        self::assertSame(2, $exit);
        self::assertStringContainsString('not a PHP version Booster knows', $out);

        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $this->example('raw-php')]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('--php', $out);
    }

    public function test_scan_phpstan_flag_adds_the_phpstan_section(): void
    {
        $app = $this->example('raw-php');
        $report = $this->phpstanReport([
            $app . '/src/Legacy.php' => [
                'errors' => 1,
                'messages' => [['message' => 'Function each() does not exist.', 'line' => 12, 'ignorable' => true, 'identifier' => 'function.notFound']],
            ],
        ]);
        $fake = $this->dualFake(
            static fn(): ProcessResult => new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''),
            static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($report), ''),
        );

        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $app, '--php' => '8.4', '--phpstan' => true], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPCompatibility check for PHP 8.4: no findings.', $out);
        self::assertStringContainsString('PHPStan on PHP 8.4: 1 finding (code quality hints, not upgrade blockers).', $out);
        self::assertStringContainsString('src/Legacy.php:12 [function.notFound] Function each()', $out);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function phpstanMessages(int $count): array
    {
        $messages = [];
        for ($i = 1; $i <= $count; $i++) {
            $messages[] = ['message' => sprintf('Finding %d.', $i), 'line' => $i, 'ignorable' => true, 'identifier' => 'function.notFound'];
        }

        return $messages;
    }

    public function test_plan_shows_only_the_first_five_phpstan_findings(): void
    {
        $app = $this->example('raw-php');
        $report = $this->phpstanReport([
            $app . '/src/Legacy.php' => [
                'errors' => 54,
                'messages' => self::phpstanMessages(54),
            ],
        ]);
        $fake = $this->dualFake(
            static fn(): ProcessResult => new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''),
            static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($report), ''),
        );

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--today' => self::TODAY, '--goal' => 'php-74-to-84'], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPStan on PHP 8.4: 54 findings (code quality hints, not upgrade blockers).', $out);
        self::assertStringContainsString('src/Legacy.php:1 [function.notFound] Finding 1.', $out);
        self::assertStringContainsString('src/Legacy.php:5 [function.notFound] Finding 5.', $out);
        self::assertStringNotContainsString('src/Legacy.php:6 [function.notFound] Finding 6.', $out);
        self::assertStringContainsString('   (49 more; run `booster scan --phpstan` to see all)', $out);
    }

    public function test_scan_lists_phpstan_findings_up_to_the_cap(): void
    {
        $app = $this->example('raw-php');
        $report = $this->phpstanReport([
            $app . '/src/Legacy.php' => [
                'errors' => 54,
                'messages' => self::phpstanMessages(54),
            ],
        ]);
        $fake = $this->dualFake(
            static fn(): ProcessResult => new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''),
            static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($report), ''),
        );

        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $app, '--php' => '8.4', '--phpstan' => true], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPStan on PHP 8.4: 54 findings (code quality hints, not upgrade blockers).', $out);
        self::assertStringContainsString('src/Legacy.php:20 [function.notFound] Finding 20.', $out);
        self::assertStringNotContainsString('src/Legacy.php:21 [function.notFound] Finding 21.', $out);
        self::assertStringContainsString('   (34 more findings...)', $out);
    }

    public function test_scan_without_the_flag_stays_phpcompat_only(): void
    {
        $fake = $this->dualFake(
            static fn(): ProcessResult => new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''),
            static fn(): ProcessResult => new ProcessResult(1, '{"totals":{"errors":9,"file_errors":9},"files":{},"errors":[]}', ''),
        );

        [$exit, $out] = $this->booster(['command' => 'scan', '--path' => $this->example('raw-php'), '--php' => '8.4'], $fake);

        self::assertSame(0, $exit);
        self::assertStringNotContainsString('PHPStan', $out);
        self::assertCount(0, $fake->commandsContaining('analyse'));
    }

    public function test_plan_ends_with_the_phpstan_scan_at_the_destination(): void
    {
        $app = $this->example('raw-php');
        $report = $this->phpstanReport([
            $app . '/src/Legacy.php' => [
                'errors' => 1,
                'messages' => [['message' => 'Function each() does not exist.', 'line' => 12, 'ignorable' => true, 'identifier' => 'function.notFound']],
            ],
        ]);
        $fake = $this->dualFake(
            static fn(): ProcessResult => new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''),
            static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($report), ''),
        );

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--today' => self::TODAY, '--goal' => 'php-74-to-84'], $fake);

        self::assertSame(0, $exit);
        // The PHPCompatibility scan asks about the first wall (8.0); the
        // PHPStan scan asks about where the plan lands (8.4).
        self::assertStringContainsString('PHPCompatibility check for PHP 8.0: no findings.', $out);
        self::assertStringContainsString('PHPStan on PHP 8.4: 1 finding (code quality hints, not upgrade blockers).', $out);
        self::assertStringContainsString('src/Legacy.php:12 [function.notFound] Function each()', $out);
    }

    public function test_plan_json_carries_the_phpstan_result(): void
    {
        $app = $this->example('raw-php');
        $report = $this->phpstanReport([
            $app . '/src/Legacy.php' => [
                'errors' => 1,
                'messages' => [['message' => 'Function each() does not exist.', 'line' => 12, 'ignorable' => true, 'identifier' => 'function.notFound']],
            ],
        ]);
        $fake = $this->dualFake(
            static fn(): ProcessResult => new ProcessResult(0, '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', ''),
            static fn(): ProcessResult => new ProcessResult(1, (string) json_encode($report), ''),
        );

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--format' => 'json'], $fake);
        $data = json_decode($out, true);

        self::assertSame(0, $exit);
        self::assertSame('ok', $data['phpstan']['status']);
        self::assertSame('8.4', $data['phpstan']['test_version']);
        self::assertSame(1, $data['phpstan']['errors']);
        self::assertSame('src/Legacy.php', $data['phpstan']['findings'][0]['file']);
    }

    public function test_scan_against_the_broken_fixture_finds_removed_and_deprecated_uses(): void
    {
        // End-to-end against the real phpcs: proves the wiring, the ignore
        // pattern and the JSON parsing. At 8.3 the removed functions are still
        // reported and the ${var} string syntax shows its 8.2 deprecation.
        [$exit, $out] = $this->booster([
            'command' => 'scan',
            '--path' => dirname(__DIR__) . '/tests/fixtures/phpcompat/broken',
            '--php' => '8.3',
        ]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPCompatibility check for PHP 8.3: 2 errors, 1 warning.', $out);
        self::assertStringContainsString('broken.php:10 [error] Function each()', $out);
        self::assertStringContainsString('broken.php:20 [error] Function create_function()', $out);
        self::assertStringContainsString('broken.php:26 [warning] Using ${var}', $out);
        self::assertStringNotContainsString('junk.php', $out);
    }

    public function test_scan_against_the_clean_fixture_has_no_findings(): void
    {
        [$exit, $out] = $this->booster([
            'command' => 'scan',
            '--path' => dirname(__DIR__) . '/tests/fixtures/phpcompat/clean',
            '--php' => '8.5',
        ]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPCompatibility check for PHP 8.5: no findings.', $out);
    }

    public function test_scan_phpstan_against_the_broken_fixture_finds_removed_functions(): void
    {
        // End-to-end against the real PHPStan and the real Pinstripe preset:
        // proves the binary discovery, the temporary configuration and the
        // JSON parsing. At 8.3 the removed functions are gone, and the junk
        // file under vendor/ stays out of the report.
        [$exit, $out] = $this->booster([
            'command' => 'scan',
            '--path' => dirname(__DIR__) . '/tests/fixtures/phpcompat/broken',
            '--php' => '8.3',
            '--phpstan' => true,
        ]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPStan on PHP 8.3:', $out);
        self::assertStringContainsString('broken.php:10 [function.notFound]', $out);
        self::assertStringContainsString('broken.php:20 [function.notFound]', $out);
        self::assertStringNotContainsString('junk.php', $out);
    }

    public function test_scan_phpstan_against_the_clean_fixture_is_quiet(): void
    {
        [$exit, $out] = $this->booster([
            'command' => 'scan',
            '--path' => dirname(__DIR__) . '/tests/fixtures/phpcompat/clean',
            '--php' => '8.5',
            '--phpstan' => true,
        ]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PHPStan on PHP 8.5: no findings.', $out);
    }

    public function test_bad_options_are_exit_2(): void
    {
        foreach ([
            ['--format' => 'xml'],
            ['--today' => 'yesterday'],
            ['--goal' => 'nonsense'],
            ['--to-php' => '9.9'],
            ['--node' => 'lts'],
            ['--node' => '18'],
        ] as $bad) {
            [$exit] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, ...$bad]);
            self::assertSame(2, $exit, json_encode($bad));
        }
    }

    public function test_node_picks_the_pin_and_the_plan_says_why(): void
    {
        $app = $this->example('vue-spa');
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--today' => self::TODAY, '--no-scan' => true, '--no-package-check' => true]);

        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('node-pin-24 (pins Node 26)', $out);
        self::assertStringContainsString("Node 26, the newest the policy supports. Booster cannot see which Node the app's deploy image ships", $out);

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--today' => self::TODAY, '--no-scan' => true, '--no-package-check' => true, '--to-php' => '8.4', '--node' => '22']);

        self::assertSame(0, $exit, $out);
        self::assertStringContainsString('node-pin-24 (pins Node 22)', $out);
        self::assertStringContainsString('Pin the app to Node 22: set engines.node in package.json and write .nvmrc. Node 22, as --node asked.', $out);
        // --node implies --with-node, and the Next lines keep it.
        self::assertStringContainsString('--to-php=8.4 --node=22 --no-package-check --dry-run', $out);
    }

    public function test_an_unknown_command_is_exit_2(): void
    {
        [$exit, $out] = $this->booster(['command' => 'upgrade-everything']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('not defined', $out);
    }

    public function test_help_without_a_command_prints_the_overview(): void
    {
        foreach (['--help', '-h'] as $flag) {
            [$exit, $out] = $this->booster([$flag => true]);

            self::assertSame(0, $exit, $flag);
            self::assertStringStartsWith('Booster moves an app to a supported PHP or Laravel version, one step at a time. Nothing is committed for you.', $out, $flag);
            self::assertStringContainsString('plan', $out, $flag);
        }
    }

    public function test_plan_help_still_shows_its_own_options(): void
    {
        [$exit, $out] = $this->booster(['command' => 'plan', '--help' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('--path', $out);
    }

    public function test_hops_lists_every_hop_and_marks_playbooks(): void
    {
        [$exit, $out] = $this->booster(['command' => 'hops']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('php-74-to-80', $out);
        self::assertStringContainsString('node-pin-24', $out);
        self::assertStringContainsString('vue-2-to-3', $out);
        self::assertStringContainsString('vue-26-to-27', $out);
        self::assertStringContainsString('vue-27-to-compat', $out);
        self::assertStringContainsString('vue-compat-codemod', $out);
        self::assertStringContainsString('tailwind-3-to-4', $out);
        self::assertStringContainsString('inertia-2-to-3', $out);
        self::assertStringContainsString('vite-major', $out);
        self::assertStringContainsString('typescript-major', $out);
        self::assertStringContainsString('phpunit-to-9-manual', $out);
        self::assertStringContainsString('wayneui-1-to-2', $out);
        self::assertStringContainsString('vendored-to-composer', $out);
        self::assertStringContainsString('session-strict-mode', $out);
        self::assertStringContainsString('[playbook]', $out);

        [, $json] = $this->booster(['command' => 'hops', '--format' => 'json']);
        $hops = json_decode($json, true)['hops'];
        self::assertCount(45, $hops);
        $byId = [];
        foreach ($hops as $hop) {
            $byId[$hop['id']] = $hop;
        }
        self::assertFalse($byId['node-pin-24']['manual']);
        self::assertFalse($byId['vue-27-to-compat']['manual']);
        self::assertFalse($byId['vue-compat-codemod']['manual']);
        self::assertFalse($byId['tailwind-3-to-4']['manual']);
        self::assertFalse($byId['inertia-2-to-3']['manual']);
        self::assertFalse($byId['vite-major']['manual']);
        self::assertFalse($byId['typescript-major']['manual']);
        self::assertFalse($byId['wayneui-1-to-2']['manual']);
        self::assertTrue($byId['vue-2-to-3']['manual']);
        self::assertTrue($byId['phpunit-to-9-manual']['manual']);
        self::assertSame(['vue-26-to-27', 'vue-27-to-compat', 'vue-compat-codemod'], $byId['vue-2-to-3']['alias_of']);
    }

    public function test_hops_ends_with_the_usage_footer(): void
    {
        [$exit, $out] = $this->booster(['command' => 'hops']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('These are every step Booster knows; `plan` picks the ones your app needs.', $out);
        self::assertStringContainsString('Use an id with --until=<id>, --only=<id> or --skip=<id>. [playbook] steps are done by hand, not by Booster.', $out);
    }

    public function test_detect_names_the_permutation(): void
    {
        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $this->example('laravel-inertia-vue')]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('laravel-inertia-vue', $out);
    }

    public function test_detect_ends_with_the_next_step_footer(): void
    {
        $app = $this->example('laravel-inertia-vue');

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $app]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Nothing was changed. This is what Booster read from composer.json and package.json; "php" is the lowest PHP version', $out);
        self::assertStringContainsString('composer.json allows, not what your server runs (if it is wrong, add --from-php=X.Y to plan).', $out);
        self::assertStringContainsString('Next: php bin/booster plan --path=' . $app, $out);
    }

    public function test_detect_shows_boost_yes_or_no(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', '{"require":{"php":"^8.3","laravel/framework":"^11.0","laravel/boost":"^1.0"}}');

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $dir]);
        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/^boost\s+yes$/m', $out);

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $this->example('raw-php')]);
        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/^boost\s+no$/m', $out);

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $dir, '--format' => 'json']);
        self::assertSame(0, $exit);
        self::assertTrue(json_decode($out, true)['boost']);
    }

    public function test_detect_says_when_vendor_is_not_installed_and_json_carries_the_key(): void
    {
        $app = $this->example('laravel-inertia-vue');

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $app]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('vendor/ is not installed. Run composer install in the app before plan and run --dry-run: without it their previews miss edits.', $out);
        self::assertDoesNotMatchRegularExpression('/^vendor_missing/m', $out);

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $app, '--format' => 'json']);
        self::assertSame(0, $exit);
        self::assertTrue(json_decode($out, true)['vendor_missing']);
    }

    public function test_detect_explains_the_yes_no_keys_before_the_next_step(): void
    {
        $app = $this->example('laravel-inertia-vue');

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $app]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Keys: composer_json = composer.json found, framework = CakePHP or Slim and its major.minor, read from composer.lock (else composer.json), mix_file = webpack.mix.js found, wayne_cas = the cit-web-infra/wayne-cas package, wayne_auth = the old Wayne Auth sign-in in the app\'s own code, wayneui_1 = the cit-web-infra/wayne-ui package, boost = the laravel/boost package, helmet = the waynestate/helmet package.', $out);
        self::assertLessThan(strpos($out, 'Next: '), strpos($out, 'Keys: '), 'the Keys line comes before the Next line');
    }

    public function test_detect_and_plan_raise_the_wayne_auth_stop_sign(): void
    {
        $app = __DIR__ . '/fixtures/wayne-auth-2012';

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $app]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Warning: Stop sign: the app signs people in through Wayne Auth (config/config.ini.example:2 points at the Wayne Auth server (sso_host);', $out);
        self::assertMatchesRegularExpression('/^wayne_auth\s+yes$/m', $out);
        self::assertLessThan(strpos($out, 'app_type'), strpos($out, 'Stop sign:'), 'the stop sign comes before the keys');

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--from-php' => '5.6', '--no-scan' => true, '--no-package-check' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Warning: Stop sign: the app signs people in through Wayne Auth', $out);
        self::assertStringContainsString(WayneAuthScan::GUIDE, $out);

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $this->example('raw-php')]);
        self::assertMatchesRegularExpression('/^wayne_auth\s+no$/m', $out);
        self::assertStringNotContainsString('Stop sign', $out);
    }

    public function test_detect_expands_a_leading_tilde_in_path(): void
    {
        $home = $this->tempDir();
        mkdir($home . '/app', 0775, true);
        file_put_contents($home . '/app/composer.json', json_encode(['require' => ['php' => '^8.3']]));

        $previousHome = getenv('HOME');
        putenv('HOME=' . $home);
        try {
            [$exit, $out] = $this->booster(['command' => 'detect', '--path' => '~/app']);

            self::assertSame(0, $exit);
            self::assertMatchesRegularExpression('/^app_type\s+raw-php$/m', $out);
        } finally {
            if ($previousHome === false) {
                putenv('HOME');
            } else {
                putenv('HOME=' . $previousHome);
            }
        }
    }

    public function test_detect_reports_a_missing_tilde_path_as_not_a_directory(): void
    {
        $home = $this->tempDir();

        $previousHome = getenv('HOME');
        putenv('HOME=' . $home);
        try {
            [$exit, $out] = $this->booster(['command' => 'detect', '--path' => '~/nope']);

            self::assertSame(2, $exit);
            self::assertStringContainsString('is not a directory', $out);
            self::assertStringContainsString($home . '/nope', $out);
        } finally {
            if ($previousHome === false) {
                putenv('HOME');
            } else {
                putenv('HOME=' . $previousHome);
            }
        }
    }

    public function test_plan_reports_laravel_boost_only_when_it_is_there(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/composer.json', json_encode([
            'require' => ['php' => '^8.3', 'laravel/framework' => '^11.0', 'laravel/boost' => '^1.0'],
            'require-dev' => ['phpunit/phpunit' => '^11.0'],
        ]));

        // laravel/boost is a real package, so the dependency check would reach
        // for it; these plans are about the boost report, not the wire. Laravel 13
        // runs to PHP 8.5, so every plan pins --to-php 8.5.
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--to-php' => '8.5', '--no-scan' => true, '--no-package-check' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Laravel Boost found: the playbooks include Boost prompts.', $out);

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('laravel-blade'), '--today' => self::TODAY, '--to-php' => '8.5', '--no-scan' => true]);
        self::assertSame(0, $exit);
        self::assertStringNotContainsString('Laravel Boost found', $out);

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--to-php' => '8.5', '--no-scan' => true, '--no-package-check' => true, '--format' => 'json']);
        self::assertSame(0, $exit);
        self::assertTrue(json_decode($out, true)['project']['boost']);

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('laravel-blade'), '--today' => self::TODAY, '--to-php' => '8.5', '--no-scan' => true, '--format' => 'json']);
        self::assertSame(0, $exit);
        self::assertFalse(json_decode($out, true)['project']['boost']);
    }

    public function test_run_dry_run_prints_the_rector_diff_and_exits_0(): void
    {
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode([
            'file_diffs' => [['file' => '/x/src/Legacy.php', 'diff' => "-old\n+new"]],
        ]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('dry run (nothing was changed)', $out);
        self::assertStringContainsString('+new', $out);
    }

    public function test_run_dry_run_over_an_explicit_max_changes_is_still_previewed(): void
    {
        // A dry run is never capped, even over an explicit --max-changes.
        $files = array_fill(0, 3, ['file' => '/x/a.php', 'diff' => 'd']);
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode(['file_diffs' => $files]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--max-changes' => '2', '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('PREVIEWED', $out);
        self::assertStringNotContainsString('CAPPED', $out);
    }

    public function test_run_exits_1_when_a_hop_is_capped_by_an_explicit_max_changes(): void
    {
        $files = array_fill(0, 3, ['file' => '/x/a.php', 'diff' => 'd']);
        $fake = new FakeProcessRunner(static function (array $command) use ($files): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => $files]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--max-changes' => '2', '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(1, $exit);
        self::assertStringContainsString('CAPPED', $out);
        self::assertStringContainsString('--max-changes is 2', $out);
    }

    public function test_run_exits_non_zero_and_says_so_when_the_gate_image_cannot_be_built(): void
    {
        // 1.8.2 on a PHP 5.5 app: "Could not build booster-target..." and exit 0.
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker' && in_array('inspect', $command, true)) {
                return new ProcessResult(1, '', 'No such image');
            }
            if ($command[0] === 'docker' && in_array('build', $command, true)) {
                return new ProcessResult(1, '', 'E: Failed to fetch http://deb.debian.org/debian/dists/jessie/main');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '27.0.0', '');
            }

            return new ProcessResult(2, '{"file_diffs": [], "errors": []}', '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--no-interaction' => true,
        ], $fake);

        self::assertNotSame(0, $exit, $out);
        self::assertStringContainsString('Could not build booster-target:7.4', $out);
        self::assertStringContainsString('--skip-gate', $out);
    }

    public function test_run_exits_1_when_a_hop_is_over_the_review_threshold_and_not_interactive(): void
    {
        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--goal' => 'php-83-to-84',
        ], $this->thresholdFake());

        self::assertSame(1, $exit);
        self::assertStringContainsString('CAPPED', $out);
        self::assertStringContainsString('over the review threshold of 200', $out);
        self::assertStringContainsString('--max-changes=201', $out);
        self::assertStringNotContainsString('Apply this hop?', $out);
    }

    public function test_run_asks_before_an_over_threshold_hop_and_stops_when_the_person_says_no(): void
    {
        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--goal' => 'php-83-to-84',
        ], $this->thresholdFake(), true, ['no']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('Apply this hop?', $out);
        self::assertStringContainsString('CAPPED', $out);
    }

    public function test_run_applies_an_over_threshold_hop_when_the_person_says_yes(): void
    {
        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-83-to-84',
        ], $this->thresholdFake(), true, ['yes']);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Apply this hop?', $out);
        self::assertStringContainsString('APPLIED', $out);
    }

    public function test_run_json_over_the_threshold_stops_without_prompting(): void
    {
        [$exit, $stdout, $stderr] = $this->boosterStreams([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--format' => 'json', '--goal' => 'php-83-to-84',
        ], $this->thresholdFake(), true, ['yes']);

        self::assertSame(1, $exit);
        self::assertStringNotContainsString('Apply this hop?', $stdout . $stderr);
        $data = json_decode($stdout, true);
        self::assertSame('capped', $data['results'][0]['status']);
    }

    public function test_dry_run_reports_unique_files_and_a_closing_line(): void
    {
        $files = [['file' => '/x/src/A.php', 'diff' => 'd'], ['file' => '/x/src/B.php', 'diff' => 'd']];
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode(['file_diffs' => $files]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Unique files across hops: 2', $out);
        self::assertStringContainsString('Dry run: these changes were previewed, none were applied.', $out);
    }

    public function test_dry_run_with_no_changes_reports_no_unique_files(): void
    {
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode(['file_diffs' => []]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringNotContainsString('Unique files across hops', $out);
        self::assertStringNotContainsString('these changes were previewed', $out);
    }

    public function test_a_passing_dry_run_says_no_tests_ran(): void
    {
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode([
            'file_diffs' => [['file' => '/x/src/Legacy.php', 'diff' => "-old\n+new"]],
        ]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/^RESULT: PASS \(previewed, no tests ran\)$/m', $out);
        self::assertStringNotContainsString('Review with `git diff`', $out);
    }

    public function test_a_passing_real_run_keeps_the_plain_result_line(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        $dir = $this->copyExample('raw-php');
        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/^RESULT: PASS$/m', $out);
        self::assertStringNotContainsString('previewed, no tests ran', $out);
        self::assertStringContainsString('Booster edited your files but made no commit. Next: review with `git -C ' . $dir . ' diff`.', $out);
        self::assertStringContainsString('Also read the notes under each step ("Behavior changes to check", manual lines) and run your own checks.', $out);
        self::assertStringContainsString('When you are happy, commit.', $out);
        self::assertStringContainsString('Booster never commits or pushes.', $out);
    }

    public function test_run_writes_a_hop_record_that_rollcall_can_read(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        $dir = $this->copyExample('raw-php');
        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        $file = $dir . '/booster-hop.json';
        self::assertFileExists($file);
        $json = (string) file_get_contents($file);
        self::assertStringNotContainsString('"files"', $json);
        $record = json_decode($json, true);
        self::assertIsArray($record);
        self::assertSame('booster', $record['tool']);
        self::assertFalse($record['dry_run']);
        self::assertContains($record['result'], ['pass', 'fail']);
        self::assertSame(BoosterApplication::VERSION, $record['version']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $record['started_at']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $record['finished_at']);
        // The run cannot finish before it started (PHPUnit's first argument is the limit).
        self::assertLessThanOrEqual($record['finished_at'], $record['started_at']);
        self::assertIsList($record['hops']);
        self::assertNotEmpty($record['hops']);
        foreach ($record['hops'] as $hop) {
            self::assertArrayHasKey('step', $hop);
            self::assertArrayHasKey('hop', $hop);
            self::assertArrayHasKey('status', $hop);
            self::assertArrayHasKey('rules', $hop);
        }
        self::assertStringContainsString('Hop record: booster-hop.json (commit it with the hop).', $out);
    }

    public function test_a_dry_run_writes_no_hop_record(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        $dir = $this->copyExample('raw-php');
        // A real run against the example source leaves a record there; start from a clean app.
        @unlink($dir . '/booster-hop.json');
        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $dir, '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertFileDoesNotExist($dir . '/booster-hop.json');
        self::assertStringNotContainsString('Hop record:', $out);
    }

    public function test_a_passing_real_run_that_changes_nothing_says_nothing_changed(): void
    {
        $dir = $this->copyExample('raw-php');
        // The app already allows the target PHP, so the hop has nothing to do.
        $composer = json_decode((string) file_get_contents($dir . '/composer.json'), true);
        $composer['require']['php'] = '^8.0';
        file_put_contents($dir . '/composer.json', (string) json_encode($composer));

        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-80',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('NOTHING-TO-DO', $out);
        self::assertStringContainsString('Nothing was changed.', $out);
        self::assertStringNotContainsString('Booster edited your files', $out);
    }

    public function test_a_passing_dry_run_ends_with_the_next_step_footer(): void
    {
        $app = $this->example('raw-php');
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode([
            'file_diffs' => [['file' => '/x/src/Legacy.php', 'diff' => "-old\n+new"]],
        ]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $app, '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Dry run: these changes were previewed, none were applied.', $out);
        self::assertStringContainsString('Nothing was changed. RESULT: PASS means the preview worked; no tests ran.', $out);
        self::assertStringContainsString('Next, if the edits look right: php bin/booster run --path=' . $app, $out);
        self::assertStringContainsString('(It needs Docker or Podman and a clean git folder. Commit or stash first.)', $out);
    }

    public function test_the_dry_run_next_line_keeps_the_flags_the_run_needs(): void
    {
        $app = $this->example('raw-php');
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode([
            'file_diffs' => [['file' => '/x/src/Legacy.php', 'diff' => "-old\n+new"]],
        ]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $app, '--today' => self::TODAY, '--dry-run' => true, '--from-php' => '7.4', '--to-php' => '8.4',
            '--vendored' => true, '--skip' => ['php-80-to-81'], '--test-command' => 'php tests/run.php', '--allow-dirty' => true, '--test-env' => ['APP_KEY=secret-value'],
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString(
            'Next, if the edits look right: php bin/booster run --path=' . $app . ' --today=' . self::TODAY . ' --from-php=7.4 --to-php=8.4 --vendored --skip=php-80-to-81 --test-command="php tests/run.php"' . "\n",
            $out,
        );
        self::assertStringNotContainsString('secret-value', $out);
        // The env stays behind, and the footer says so, naming keys only.
        self::assertStringContainsString('(Add your --test-env again (APP_KEY): the line above leaves it out, because its values may be secrets.)', $out);
    }

    public function test_the_plan_footer_keeps_the_plan_flags(): void
    {
        $app = __DIR__ . '/fixtures/vendored-2012';

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $app, '--from-php' => '5.6', '--vendored' => true, '--no-scan' => true, '--no-package-check' => true]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Preview the edits: php bin/booster run --path=' . $app . ' --from-php=5.6 --vendored --no-package-check --dry-run', $out);
        self::assertStringContainsString('your app committed in git: php bin/booster run --path=' . $app . ' --from-php=5.6 --vendored --no-package-check)', $out);
    }

    public function test_detect_with_no_php_prints_a_plan_line_that_works(): void
    {
        $app = __DIR__ . '/fixtures/vendored-2012';

        [$exit, $out] = $this->booster(['command' => 'detect', '--path' => $app]);

        self::assertSame(0, $exit);
        self::assertStringContainsString('There is no composer.json to say which PHP the app needs, so plan needs --from-php', $out);
        self::assertSame(1, preg_match('/^Next: php bin\/booster (plan .*)$/m', $out, $m));
        self::assertStringContainsString('--from-php=5.6', $m[1]);

        // The printed line, as typed: it plans instead of stopping at exit 2.
        [$planExit] = $this->booster(['command' => 'plan', '--path' => $app, '--from-php' => '5.6', '--no-scan' => true, '--no-package-check' => true]);
        self::assertSame(0, $planExit);
    }

    public function test_the_step_that_crosses_php_8_2_names_dynamic_properties_in_plan_and_run(): void
    {
        $dir = $this->copyExample('raw-php');
        file_put_contents($dir . '/src/Account.php', "<?php\n\nnamespace Example;\n\nclass Account\n{\n    public function __construct(string \$name)\n    {\n        \$this->name = \$name;\n    }\n}\n");
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode(['file_diffs' => []]), ''));

        [, $plan] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--no-scan' => true, '--no-package-check' => true]);
        [, $json] = $this->booster(['command' => 'plan', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--no-scan' => true, '--no-package-check' => true, '--format' => 'json']);
        [, $run] = $this->booster(['command' => 'run', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--dry-run' => true, '--no-package-check' => true], $fake);

        self::assertSame(1, preg_match('/php-81-to-82.*?(?=\n\d+\.|\n\n)/s', $plan, $step), $plan);
        self::assertStringContainsString("   Dynamic properties (deprecated in PHP 8.2): 1 found. Booster does not change them; declare each one in its class, or mark the class #[\\AllowDynamicProperties]:\n     src/Account.php:9 Example\\Account::\$name", $step[0]);
        self::assertSame(1, substr_count($plan, 'Dynamic properties'), 'Only the step that crosses 8.2 asks.');
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame('php-81-to-82', $decoded['dynamic_properties']['hop']);
        self::assertSame([['file' => 'src/Account.php', 'line' => 9, 'class' => 'Example\\Account', 'property' => 'name']], $decoded['dynamic_properties']['findings']);
        self::assertStringContainsString('MANUAL: src/Account.php:9 Example\\Account::$name is a dynamic property, deprecated in PHP 8.2', $run);
    }

    public function test_detect_names_the_hand_copied_libraries_and_plans_their_move(): void
    {
        $app = __DIR__ . '/fixtures/vendored-2012';

        [, $out] = $this->booster(['command' => 'detect', '--path' => $app]);
        [, $json] = $this->booster(['command' => 'detect', '--path' => $app, '--format' => 'json']);
        [, $plain] = $this->booster(['command' => 'detect', '--path' => $this->example('raw-php')]);

        self::assertStringContainsString(implode("\n", [
            'Hand-copied libraries (committed into a vendor folder, no Composer behind them):',
            '  - Doctrine 2.2.2 (vendor/Doctrine)',
            '  - Slim 1.6.0 (vendor/Slim)',
            '  - Smarty 3.1.8 (vendor/Smarty)',
            'Booster can move Doctrine, Slim and Smarty onto Composer, so the line below adds --vendored.',
        ]), $out);
        self::assertSame(1, preg_match('/^Next: php bin\/booster plan .* --from-php=5\.6 --vendored$/m', $out), $out);
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame(['name' => 'Smarty', 'path' => 'vendor/Smarty', 'version' => '3.1.8', 'replace_with' => 'smarty/smarty'], $decoded['hand_copied_libraries'][2]);
        self::assertStringNotContainsString('Hand-copied', $plain);
        self::assertStringNotContainsString('--vendored', $plain);
    }

    public function test_a_dry_run_that_previews_nothing_only_says_nothing_changed(): void
    {
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode(['file_diffs' => []]), ''));

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        self::assertStringContainsString('Nothing was changed.', $out);
        self::assertStringNotContainsString('these changes were previewed', $out);
        self::assertStringNotContainsString('Next, if the edits look right', $out);
    }

    public function test_a_failed_real_run_names_the_step_it_stopped_at(): void
    {
        $files = array_fill(0, 3, ['file' => '/x/a.php', 'diff' => 'd']);
        $fake = new FakeProcessRunner(static function (array $command) use ($files): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => $files]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--max-changes' => '2', '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(1, $exit);
        self::assertStringContainsString('The upgrade stopped at step 1 (php-74-to-80). Steps after it were not run. Changes so far are still in your folder.', $out);
        self::assertStringContainsString('Read the failure above, then either fix it by hand or undo with the "Undo with:" line under that step.', $out);
        self::assertStringContainsString('Booster made no commit.', $out);
        self::assertStringNotContainsString('The upgrade did not start', $out);
    }

    public function test_a_baseline_failure_says_the_upgrade_never_started(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker' && ($command[1] ?? '') === 'run') {
                return new ProcessResult(1, 'FAILURES!', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(1, $exit);
        self::assertStringContainsString('The upgrade did not start: the app failed its check before any change. Fix that first, then run again. Booster changed none of your code.', $out);
        self::assertStringNotContainsString('The upgrade stopped at step', $out);
    }

    /**
     * Bug 8 (proof run 2026-11-20): a run refused at the baseline said
     * "Nothing was changed" but left booster-hop.json, plus the composer.lock
     * and vendor/ its composer install made in an app that had neither, and
     * the record overwrote the one a stopped hop had left for the re-gate.
     */
    public function test_a_run_refused_at_the_baseline_writes_no_record_and_names_what_composer_left(): void
    {
        $dir = $this->copyExample('raw-php');
        $stopped = (string) json_encode(['tool' => 'booster', 'result' => 'fail', 'hops' => [['step' => 1, 'hop' => 'php-74-to-80', 'status' => 'gate_failed', 'rules' => []]]]);
        file_put_contents($dir . '/booster-hop.json', $stopped);
        $fake = new FakeProcessRunner(static function (array $command) use ($dir): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker' && ($command[1] ?? '') === 'run') {
                // The baseline's composer install, then red tests.
                @mkdir($dir . '/vendor');
                file_put_contents($dir . '/composer.lock', '{}');

                return new ProcessResult(1, 'FAILURES!', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $dir, '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(1, $exit);
        self::assertStringContainsString('Booster changed none of your code.', $out);
        self::assertStringNotContainsString('Nothing was changed', $out);
        self::assertStringNotContainsString('Hop record:', $out);
        self::assertSame($stopped, file_get_contents($dir . '/booster-hop.json'));
        self::assertStringContainsString("Left in the folder by the baseline's composer install: composer.lock and vendor/. They are not your code: delete them, or keep them for the next run.", $out);
    }

    public function test_the_file_count_is_singular_for_one_file(): void
    {
        $one = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode([
            'file_diffs' => [['file' => '/x/src/A.php', 'diff' => 'd']],
        ]), ''));

        [, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $one);

        self::assertStringContainsString('PREVIEWED (1 file)', $out);
        self::assertStringNotContainsString('(1 files)', $out);

        $two = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode([
            'file_diffs' => [['file' => '/x/src/A.php', 'diff' => 'd'], ['file' => '/x/src/B.php', 'diff' => 'd']],
        ]), ''));

        [, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $two);

        self::assertStringContainsString('PREVIEWED (2 files)', $out);
    }

    public function test_run_rejects_a_bad_cap(): void
    {
        [$exit] = $this->booster(['command' => 'run', '--path' => $this->example('raw-php'), '--max-changes' => 'lots']);

        self::assertSame(2, $exit);
    }

    public function test_run_rejects_a_bad_memory_limit(): void
    {
        [$exit, $out] = $this->booster(['command' => 'run', '--path' => $this->example('raw-php'), '--memory-limit' => 'lots']);

        self::assertSame(2, $exit);
        self::assertStringContainsString('--memory-limit', $out);
        self::assertStringContainsString('lots', $out);
    }

    public function test_run_passes_the_memory_limit_to_rector(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--memory-limit' => '4G', '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        $rectorCalls = array_values(array_filter($fake->calls, static fn(array $c): bool => in_array('process', $c['command'], true)));
        self::assertNotEmpty($rectorCalls);
        foreach ($rectorCalls as $call) {
            self::assertContains('--memory-limit=4G', $call['command']);
        }
    }

    public function test_run_rejects_a_bad_test_env(): void
    {
        foreach (['no-equals', '1BAD=x', '=value'] as $bad) {
            [$exit, $out] = $this->booster(['command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--test-env' => $bad]);

            self::assertSame(2, $exit);
            self::assertStringContainsString('--test-env', $out);
            self::assertStringContainsString($bad, $out);
        }
    }

    public function test_run_passes_test_env_to_the_gate_and_reports_keys_only(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $stdout, $stderr] = $this->boosterStreams([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--format' => 'json', '--goal' => 'php-74-to-84',
            '--test-env' => ['DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:'],
        ], $fake);
        $data = json_decode($stdout, true);

        self::assertSame(0, $exit);
        self::assertSame(['DB_CONNECTION', 'DB_DATABASE'], $data['test_env']);
        // Every docker run (the baseline and each gate) carries each variable on its own -e.
        $dockerRuns = array_values(array_filter($fake->calls, static fn(array $c): bool => ($c['command'][0] ?? '') === 'docker' && ($c['command'][1] ?? '') === 'run'));
        self::assertNotEmpty($dockerRuns);
        foreach ($dockerRuns as $call) {
            foreach (['DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:'] as $pair) {
                $i = array_search($pair, $call['command'], true);
                self::assertNotFalse($i);
                self::assertSame('-e', $call['command'][$i - 1]);
            }
        }
        // The values never reach the report; only the keys do.
        self::assertStringNotContainsString('sqlite', $stdout . $stderr);
        self::assertStringNotContainsString(':memory:', $stdout . $stderr);
    }

    public function test_run_text_report_names_test_env_keys_but_not_values(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84',
            '--test-env' => ['DB_CONNECTION=sqlite', 'DB_DATABASE=:memory:'],
        ], $fake);

        self::assertStringContainsString('Test environment: DB_CONNECTION, DB_DATABASE (values are not shown).', $out);
        self::assertStringNotContainsString('sqlite', $out);
        self::assertStringNotContainsString(':memory:', $out);
    }

    public function test_run_json_contains_the_baseline_object(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $stdout] = $this->boosterStreams([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--format' => 'json', '--goal' => 'php-74-to-84',
        ], $fake);
        $data = json_decode($stdout, true);

        self::assertSame(0, $exit);
        self::assertArrayHasKey('baseline', $data);
        self::assertSame('passed', $data['baseline']['status']);
        self::assertSame('7.4', $data['baseline']['php']);
        self::assertSame(0, $data['baseline']['exit_code']);
    }

    public function test_run_json_keeps_stdout_valid_json_with_progress_on_stderr(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                return new ProcessResult(0, self::proctorFixture('pass-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [['file' => '/x/src/A.php', 'diff' => 'd']], 'errors' => []]), '');
        });

        [$exit, $stdout, $stderr] = $this->boosterStreams([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--format' => 'json', '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(0, $exit);
        $data = json_decode($stdout, true);
        self::assertIsArray($data);
        // The progress lines go to standard error, never into the JSON on stdout.
        self::assertStringNotContainsString('hop ', $stdout);
        self::assertStringNotContainsString('run finished:', $stdout);
        self::assertMatchesRegularExpression('/^hop 1\/5 [a-z0-9-]+: [a-z-]+, \d+ files?, \d+ s$/m', $stderr);
        self::assertMatchesRegularExpression('/^run finished: 5 of 5 hops run, 0 stopped, total \d+ s$/m', $stderr);
    }

    public function test_a_failing_proctor_gate_exits_1_and_advisory_keeps_it_zero(): void
    {
        $proctorCalls = 0;
        $fake = new FakeProcessRunner(static function (array $command) use (&$proctorCalls): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                // The odd calls are the baselines on the starting PHP (clean); the even calls are the final gates, which find new failures.
                $proctorCalls++;
                $fixture = $proctorCalls % 2 === 1 ? 'pass-report.json' : 'fail-report.json';
                $exit = $proctorCalls % 2 === 1 ? 0 : 1;

                return new ProcessResult($exit, self::proctorFixture($fixture), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fake);
        self::assertSame(1, $exit);
        self::assertStringContainsString('PROCTOR: FAIL', $out);
        self::assertStringContainsString('New:', $out);
        self::assertStringContainsString('[php-floor]', $out);
        self::assertStringContainsString('RESULT: FAIL', $out);

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84', '--proctor-advisory' => true,
        ], $fake);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Advisory only', $out);
        self::assertStringContainsString('RESULT: PASS', $out);
    }

    public function test_preexisting_proctor_findings_do_not_fail_the_run(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            if (self::isProctorCommand($command)) {
                // Baseline and final gate see the same failing findings: they predate the upgrade.
                return new ProcessResult(1, self::proctorFixture('fail-report.json'), '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fake);
        self::assertSame(0, $exit);
        self::assertStringContainsString('PROCTOR: no new findings on PHP 8.4 (2 already present before the upgrade; advisory).', $out);
        self::assertStringContainsString('Already present (not blocking):', $out);
        self::assertStringNotContainsString('New:', $out);
        self::assertStringContainsString('RESULT: PASS', $out);
    }

    public function test_run_exits_1_when_the_baseline_fails(): void
    {
        $dockerRuns = 0;
        $fake = new FakeProcessRunner(static function (array $command) use (&$dockerRuns): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker' && ($command[1] ?? '') === 'run') {
                // The first docker run is the baseline; make it fail.
                $exit = $dockerRuns === 0 ? 1 : 0;
                $dockerRuns++;

                return new ProcessResult($exit, $exit !== 0 ? 'FAILURES!' : '', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }

            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit, $out] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertSame(1, $exit);
        self::assertStringContainsString('Baseline: FAIL', $out);
        self::assertStringContainsString('--allow-failing-baseline', $out);
    }

    public function test_baseline_missing_build_artifact_message(): void
    {
        // Baseline fails with manifest missing message
        $fakeWithManifest = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker' && ($command[1] ?? '') === 'run') {
                return new ProcessResult(1, "Mix manifest not found at: /app/public/mix-manifest.json\nSome other line", '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit1, $out1] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fakeWithManifest);
        self::assertSame(1, $exit1);
        self::assertStringContainsString('The output names a missing build artifact', $out1);

        // Baseline fails without manifest mention
        $fakeWithoutManifest = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'git') {
                return new ProcessResult(0, '', '');
            }
            if ($command[0] === 'docker' && ($command[1] ?? '') === 'run') {
                return new ProcessResult(1, 'FAILURES!', '');
            }
            if ($command[0] === 'docker') {
                return new ProcessResult(0, '', '');
            }
            return new ProcessResult(2, (string) json_encode(['file_diffs' => [], 'errors' => []]), '');
        });

        [$exit2, $out2] = $this->booster([
            'command' => 'run', '--path' => $this->copyExample('raw-php'), '--today' => self::TODAY, '--goal' => 'php-74-to-84',
        ], $fakeWithoutManifest);
        self::assertSame(1, $exit2);
        self::assertStringNotContainsString('The output names a missing build artifact', $out2);
    }

    public function test_hostile_file_names_cannot_inject_terminal_escapes(): void
    {
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode([
            'file_diffs' => [['file' => "/x/src/\e[2Jevil.php", 'diff' => "+\e]0;owned\x07 ok"]],
        ]), ''));

        [, $out] = $this->booster([
            'command' => 'run', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84',
        ], $fake);

        self::assertStringNotContainsString("\e", $out);
        self::assertStringNotContainsString("\x07", $out);
    }

    public function test_init_writes_playbooks_and_check_passes_then_fails_when_stale(): void
    {
        $dir = $this->tempDir();

        [$exit] = $this->booster(['command' => 'init', '--path' => $dir]);
        self::assertSame(0, $exit);
        self::assertFileExists($dir . '/.agents/skills/booster/SKILL.md');
        self::assertFileExists($dir . '/.agents/skills/booster-php-74-to-80/SKILL.md');

        [$exit, $out] = $this->booster(['command' => 'init', '--path' => $dir, '--check' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('current', $out);

        file_put_contents($dir . '/.agents/skills/booster-php-74-to-80/SKILL.md', 'edited by hand');
        [$exit, $out] = $this->booster(['command' => 'init', '--path' => $dir, '--check' => true]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('stale: booster-php-74-to-80/SKILL.md', $out);
    }

    public function test_init_footer_points_at_committing_the_skills(): void
    {
        $dir = $this->tempDir();

        [$exit, $out] = $this->booster(['command' => 'init', '--path' => $dir]);

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/Wrote \d+ playbooks \(one for each step Booster knows, plus a general one\), \d+ changed\./', $out);
        self::assertStringContainsString('Wrote files into ' . $dir . '/.agents/skills. They are instructions for AI coding tools and are not needed to run Booster yourself.', $out);
        self::assertStringContainsString('Next: commit them (git add ' . $dir . '/.agents/skills && git commit), so a real run starts from a clean folder.', $out);

        [$exit, $out] = $this->booster(['command' => 'init', '--path' => $dir, '--check' => true]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('Playbooks are current.', $out);
        self::assertStringContainsString('Nothing was changed.', $out);
    }

    public function test_init_check_changes_nothing(): void
    {
        $dir = $this->tempDir();
        [$exit] = $this->booster(['command' => 'init', '--path' => $dir, '--check' => true]);

        self::assertSame(1, $exit);
        self::assertDirectoryDoesNotExist($dir . '/.agents');
    }

    public function test_the_committed_playbooks_are_current(): void
    {
        [$exit, $out] = $this->booster(['command' => 'init', '--path' => dirname(__DIR__), '--check' => true]);

        self::assertSame(0, $exit, $out);
    }

    public function test_cli_accepts_to_cakephp_and_to_slim(): void
    {
        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--to-cakephp' => '5', '--no-scan' => true, '--no-package-check' => true]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('--to-cakephp needs a CakePHP app, but no CakePHP or Slim framework was detected.', $out);

        [$exit, $out] = $this->booster(['command' => 'plan', '--path' => $this->example('raw-php'), '--today' => self::TODAY, '--to-slim' => '4', '--no-scan' => true, '--no-package-check' => true]);
        self::assertSame(2, $exit);
        self::assertStringContainsString('--to-slim needs a Slim app, but no CakePHP or Slim framework was detected.', $out);
    }
}
