<?php

declare(strict_types=1);

namespace Waynestate\Booster\Plan;

use Composer\Semver\VersionParser;
use DateTimeImmutable;
use Waynestate\Booster\Hop\Hop;
use Waynestate\Booster\Hop\HopKind;
use Waynestate\Booster\Hop\HopRegistry;
use Waynestate\Booster\Packaging\PharFiles;
use Waynestate\Booster\Policy\Policy;
use Waynestate\Booster\Policy\PolicyException;
use Waynestate\Booster\Project\Project;
use Waynestate\Booster\Refresh\HopDataRefresher;
use Waynestate\Booster\Run\Strangler\StranglerStopSigns;
use Waynestate\Booster\Run\StrictSession;
use Waynestate\Booster\Run\Slim\SlimUpgradeMigration;
use Waynestate\Booster\Run\VendoredMigration;
use Waynestate\Booster\Scan\VendoredLibraries;
use Waynestate\Booster\Scan\WayneAuthScan;
use Waynestate\Booster\Strangler\Ledger;
use Waynestate\Booster\ToolError;
use Waynestate\Creed\State;

/**
 * Orders the hops. The rules, all from the best-practices guide:
 *  - one PHP minor or one Laravel major per step;
 *  - the app only ever sits on a PHP and Laravel pair that Laravel supports;
 *  - the target must be a version the policy knows; a target past security
 *    support is allowed as a stop on the way up, with a warning.
 */
final class Planner
{
    public const GATE_TESTS = 'target-image-tests';

    public const GATE_MANUAL = 'manual-review';

    /**
     * The CakePHP and Slim hops, each with the framework it moves, in the
     * order a plan takes them.
     */
    private const FRAMEWORK_HOPS = [
        HopRegistry::CAKEPHP_4_TO_46_ID => 'cakephp',
        HopRegistry::CAKEPHP_46_TO_5_ID => 'cakephp',
        HopRegistry::SLIM_3_TO_4_ID => 'slim',
    ];

    /**
     * Framework hops that go at the app's current PHP and never pull PHP past
     * the current line's ceiling: every CakePHP 4.x line already runs on a
     * PHP 4.6 runs on, so an app below that floor (4.3 on PHP 7.3) moves PHP
     * up to it inside its own line first, and the hop follows right after.
     */
    private const FRAMEWORK_HOPS_AT_CURRENT_PHP = [HopRegistry::CAKEPHP_4_TO_46_ID];

    /**
     * The PHPUnit majors a framework's test classes run on, by framework and
     * major line: [newest PHPUnit the line runs, PHPUnit its next major
     * needs]. CakePHP 4's TestCase overrides assertions PHPUnit 10 made
     * final, so a CakePHP 4 app stays on PHPUnit 9 until the CakePHP 5 hop,
     * which moves PHPUnit to 11 in the same Composer update (CakePHP 5.4's
     * test suite needs 11).
     */
    private const FRAMEWORK_PHPUNIT = ['cakephp' => ['4' => ['9', '11']]];

    public function __construct(
        private readonly Policy $policy,
        private readonly HopRegistry $registry,
        private readonly ?PackageFetcher $packages = null,
        private readonly ?WayneCasReachability $casReachability = null,
        private readonly VendoredMigration $vendoredMigration = new VendoredMigration(),
        private readonly StrictSession $strictSession = new StrictSession(),
    ) {}

    public function plan(Project $project, PlanOptions $options, DateTimeImmutable $today): Plan
    {
        // A strangler in progress owns the app until its finish step: the
        // root is Laravel now and the old app sits in legacy/, so the plan is
        // the strangler step alone (design section 1).
        $ledger = Ledger::load($project->path);
        if ($ledger !== null) {
            return $this->stranglerInProgress($project, $ledger, $options, $today);
        }

        $warnings = [];

        $fromPhp = $options->fromPhp ?? $project->phpVersion;
        if ($fromPhp === null) {
            throw new ToolError(
                $project->hasComposer
                    ? 'composer.json has no usable "php" constraint. Pass --from-php=<major.minor>.'
                    : 'No composer.json found. Pass --from-php=<major.minor> to say which PHP the app runs on.',
            );
        }
        $fromPhp = $this->normalisePhp($fromPhp, $options->fromPhp !== null ? '--from-php' : 'composer.json');

        $fromLaravel = null;
        if ($project->type->isLaravel()) {
            $fromLaravel = $options->fromLaravel ?? $project->laravelMajor;
            if ($fromLaravel === null) {
                throw new ToolError('Could not read the Laravel version from composer.json. Pass --from-laravel=<major>.');
            }
            $laravelChain = $this->registry->laravelChain();
            if (!in_array($fromLaravel, $laravelChain, true)) {
                throw new ToolError(sprintf('Laravel %s is outside what Booster can plan (%s to %s).', $fromLaravel, $laravelChain[0], $laravelChain[count($laravelChain) - 1]));
            }
            if (!$this->registry->laravelSupportsPhp($fromLaravel, $fromPhp)) {
                $warnings[] = sprintf('Laravel %s does not list PHP %s; the plan assumes the app really runs on that pair.', $fromLaravel, $fromPhp);
            }
        }

        // A CakePHP or Slim app's PHP hops stop where its framework line
        // stops running: a hop past the line's ceiling would break the app.
        // The framework hops (below, in the loop) move the line itself, and
        // the PHP hops after one follow the new line's range; a line with no
        // hop (CakePHP 3, Slim 2) stays held at its ceiling.
        // A line the hop data does not know stops the PHP hops entirely,
        // naming the table's span so the user sees what Booster covers.
        $framework = $project->framework;
        $frameworkName = match ($framework) {
            'cakephp' => 'CakePHP',
            'slim' => 'Slim',
            default => null,
        };
        $frameworkLine = $framework !== null ? $this->installedLine($project, $framework, $fromPhp) : null;
        $frameworkRange = null;
        if ($framework !== null && $frameworkLine !== null) {
            $frameworkRange = $this->registry->frameworkPhpRange($framework, $frameworkLine);
        }
        if ($frameworkName !== null && $frameworkRange === null) {
            [$tableLow, $tableHigh] = $this->frameworkTableBounds($framework);
            $warnings[] = sprintf(
                'Booster does not know %s %s (it knows %s to %s), so it plans no PHP hop for this app; see docs/guides/framework-hops.md.',
                $frameworkName,
                $frameworkLine ?? 'unknown',
                $tableLow,
                $tableHigh,
            );
        } elseif ($framework !== null && $frameworkName === null && $frameworkRange === null) {
            $warnings[] = sprintf(
                'Booster has no hops for the %s framework yet, so it plans no PHP hop for this app; see docs/guides/framework-hops.md.',
                $framework,
            );
        } elseif ($frameworkName !== null && version_compare($fromPhp, $frameworkRange[1], '>')) {
            $warnings[] = sprintf(
                '%s %s does not list PHP %s (it runs on %s to %s); the plan assumes the app really runs on that pair.',
                $frameworkName,
                $frameworkLine,
                $fromPhp,
                $frameworkRange[0],
                $frameworkRange[1],
            );
        }

        $supportedPhp = $this->policy->supported('php', $today);
        $toPhp = $options->toPhp !== null ? $this->normalisePhp($options->toPhp, '--to-php') : $this->highest($supportedPhp, 'php');

        $eolTarget = $this->assertTarget('php', $toPhp, $today, $warnings);

        $toLaravel = null;
        $ceilingWarning = null;
        if ($fromLaravel !== null) {
            $toLaravel = $options->toLaravel ?? $this->highest($this->policy->supported('laravel', $today), 'laravel');
            // Validated before the pair check, so an unknown Laravel is named as
            // such instead of as a bad pair. Its warnings follow the PHP ones.
            $laravelWarnings = [];
            $eolTarget = $this->assertTarget('laravel', $toLaravel, $today, $laravelWarnings) || $eolTarget;
            array_push($warnings, ...$laravelWarnings);
            if (version_compare($toLaravel, $fromLaravel, '<')) {
                throw new ToolError(sprintf('Target Laravel %s is older than the current Laravel %s.', $toLaravel, $fromLaravel));
            }
            if (!$this->registry->laravelSupportsPhp($toLaravel, $toPhp)) {
                // The default target is the newest PHP the policy supports, but the
                // target Laravel does not list it yet: stop at the newest PHP it does
                // list, never below where the app runs today. An explicit --to-php is
                // still refused.
                $ceiling = null;
                $stays = false;
                if ($options->toPhp === null) {
                    foreach ($supportedPhp as $php) {
                        if (version_compare($php, $fromPhp, '>=') && $this->registry->laravelSupportsPhp($toLaravel, $php)) {
                            $ceiling = $php;
                        }
                    }
                    if ($ceiling === null && in_array($fromPhp, $supportedPhp, true)) {
                        // The app already runs a PHP the target Laravel does not list:
                        // it stays where it is and moves only Laravel.
                        $ceiling = $fromPhp;
                        $stays = true;
                    }
                }
                if ($ceiling === null) {
                    throw new ToolError(sprintf('Laravel %s does not run on PHP %s. Pick a PHP and Laravel pair that Laravel supports.', $toLaravel, $toPhp));
                }
                $newest = $this->highest($supportedPhp, 'php');
                $toPhp = $ceiling;
                $ceilingWarning = $stays
                    ? sprintf('Laravel %s does not list PHP %s yet; the app stays on PHP %s.', $toLaravel, $newest, $toPhp)
                    : sprintf('Laravel %s does not list PHP %s yet, so the plan stops at PHP %s.', $toLaravel, $newest, $toPhp);
            }
        }
        if ($ceilingWarning !== null) {
            $warnings[] = $ceilingWarning;
        }
        if (version_compare($toPhp, $fromPhp, '<')) {
            throw new ToolError(sprintf('Target PHP %s is older than the current PHP %s.', $toPhp, $fromPhp));
        }

        // Resolve the framework target line: the flag wins, else the newest
        // line Booster offers. A flag for the wrong framework (or none) is
        // refused before any version arithmetic.
        $frameworkTarget = null;
        if ($options->toCakephp !== null || $options->toSlim !== null) {
            if ($framework === null) {
                $flag = $options->toCakephp !== null ? '--to-cakephp' : '--to-slim';
                $wanted = $options->toCakephp !== null ? 'CakePHP' : 'Slim';
                throw new ToolError(sprintf('%s needs a %s app, but no CakePHP or Slim framework was detected.', $flag, $wanted));
            }
            if ($options->toCakephp !== null && $framework !== 'cakephp') {
                throw new ToolError(sprintf('--to-cakephp needs a CakePHP app, but this app is %s.', $frameworkName ?? $framework));
            }
            if ($options->toSlim !== null && $framework !== 'slim') {
                throw new ToolError(sprintf('--to-slim needs a Slim app, but this app is %s.', $frameworkName ?? $framework));
            }
        }
        if ($framework !== null && $frameworkName !== null) {
            $targets = $this->registry->frameworkTargets($framework);
            $input = $options->toCakephp ?? $options->toSlim;
            if ($input !== null) {
                if (preg_match('/^\d+$/', $input)) {
                    $resolved = null;
                    foreach ($targets as $t) {
                        if (explode('.', $t)[0] === $input) {
                            $resolved = $t;
                        }
                    }
                    if ($resolved === null) {
                        throw new ToolError(sprintf('%s %s is outside what Booster can plan (it plans to %s).', $frameworkName, $input, implode(' or ', $targets)));
                    }
                    $frameworkTarget = $resolved;
                } else {
                    if (!in_array($input, $targets, true)) {
                        throw new ToolError(sprintf('%s %s is outside what Booster can plan (it plans to %s).', $frameworkName, $input, implode(' or ', $targets)));
                    }
                    $frameworkTarget = $input;
                }
                if ($frameworkLine !== null && version_compare($frameworkTarget, $frameworkLine, '<')) {
                    throw new ToolError(sprintf('Target %s %s is older than the current %s %s.', $frameworkName, $frameworkTarget, $frameworkName, $frameworkLine));
                }
            } else {
                $frameworkTarget = $targets[count($targets) - 1];
            }
            // Slim 3.13 runs on PHP 8, but there is no hop that lands on it
            // yet: the one Slim hop goes from 3 to the newest 4.x.
            if ($framework === 'slim' && version_compare($frameworkTarget, '4.0', '<')) {
                throw new ToolError(sprintf('--to-slim %s is not supported yet: Booster moves Slim 3 apps to Slim %s.', $frameworkTarget, $targets[count($targets) - 1]));
            }
        }

        $fromPhpunit = $project->phpunitMajor;
        $toPhpunit = null;
        $phpunitSetByFramework = false;
        $packageCompat = $this->packages !== null ? new PackageCompat($this->packages, $this->registry) : null;
        $phpunitChain = $this->registry->phpunitChain();
        $phpunitBeforeManual = $fromPhpunit;
        $phpunitManualPending = false;
        if ($fromPhpunit !== null) {
            if (!in_array($fromPhpunit, $phpunitChain, true)) {
                if (version_compare($fromPhpunit, $phpunitChain[0], '<')) {
                    // PHPUnit 7 and 8 do not run on PHP 8, so the plan carries a
                    // manual move to 9 instead of skipping the PHPUnit hops.
                    $phpunitManualPending = true;
                    $fromPhpunit = $phpunitChain[0];
                } else {
                    throw new ToolError(sprintf('PHPUnit %s is outside what Booster can plan (%s to %s).', $fromPhpunit, $phpunitChain[0], $phpunitChain[count($phpunitChain) - 1]));
                }
            }
        }
        if ($fromPhpunit !== null) {
            $toPhpunit = $options->toPhpunit ?? $this->newestPhpunitForPhp($toPhp);
            if (!in_array($toPhpunit, $phpunitChain, true)) {
                throw new ToolError(sprintf('--to-phpunit "%s" is not a PHPUnit version Booster knows (use a major from %s to %s).', $toPhpunit, $phpunitChain[0], $phpunitChain[count($phpunitChain) - 1]));
            }
            $laravelFloor = $toLaravel !== null ? ($this->registry->laravelPhpunit()[$toLaravel] ?? null) : null;
            if ($laravelFloor !== null && version_compare($toPhpunit, $laravelFloor, '<')) {
                $toPhpunit = $laravelFloor;
            }
            // A framework line whose tests cap PHPUnit (CakePHP 4 at 9): a
            // plan that stays on the line stops PHPUnit there, and one that
            // crosses to the next major lands on the PHPUnit that major needs.
            $frameworkPhpunit = self::frameworkPhpunit($framework, $frameworkLine);
            if ($frameworkPhpunit !== null && $frameworkTarget !== null) {
                $crosses = (int) explode('.', $frameworkTarget)[0] > (int) explode('.', (string) $frameworkLine)[0];
                if (!$crosses && version_compare($toPhpunit, $frameworkPhpunit[0], '>')) {
                    $toPhpunit = version_compare($fromPhpunit, $frameworkPhpunit[0], '>') ? $fromPhpunit : $frameworkPhpunit[0];
                    $warnings[] = sprintf('%s %s tests run on PHPUnit %s at most, so PHPUnit stays on %s until the move to %s %d.', $frameworkName, $frameworkLine, $frameworkPhpunit[0], $toPhpunit, $frameworkName, (int) explode('.', (string) $frameworkLine)[0] + 1);
                } elseif ($crosses && version_compare($toPhpunit, $frameworkPhpunit[1], '<')) {
                    $toPhpunit = $frameworkPhpunit[1];
                    $phpunitSetByFramework = true;
                }
            }
            // A dependency whose every allowed release refuses the next
            // PHPUnit holds PHPUnit where it is: that hop's composer update
            // could only fail. (slim-skeleton 4.5.0's phpstan-prophecy ^1.0.0
            // nearly was one: 1.0.1 and 1.0.2 conflict with PHPUnit 12, and
            // only 1.0.0 lets the update through, 2026-11-20.) Laravel and
            // framework-crossing plans are left as they are: their hops raise
            // the test stack PHPUnit follows.
            $hold = null;
            if ($fromLaravel === null && !$phpunitSetByFramework && $packageCompat !== null && !$options->noPackageCheck && version_compare($toPhpunit, $fromPhpunit, '>')) {
                $raised = [];
                foreach ($phpunitChain as $major) {
                    $raised = [...$raised, ...array_keys($this->registry->phpunitCompanionPins($major))];
                }
                $hold = $packageCompat->phpunitHold($project, $fromPhpunit, $toPhpunit, $raised);
            }
            if ($hold !== null) {
                $next = $this->registry->nextPhpunit($hold['major']) ?? $toPhpunit;
                if ($options->toPhpunit === null) {
                    $toPhpunit = $hold['major'];
                    $warnings[] = sprintf(
                        '%s %s holds PHPUnit at %s: no release that constraint allows installs next to PHPUnit %s (the newest, %s, %s). Raise %s in composer.json to a release that does, then run again.',
                        $hold['package'],
                        $hold['constraint'],
                        $hold['major'],
                        $next,
                        $hold['version'],
                        $hold['phpunit'],
                        $hold['package'],
                    );
                } else {
                    $warnings[] = sprintf(
                        '%s %s allows PHPUnit %s at most (the newest, %s, %s), so the PHPUnit %s step fails its composer update unless you raise %s first.',
                        $hold['package'],
                        $hold['constraint'],
                        $hold['major'],
                        $hold['version'],
                        $hold['phpunit'],
                        $next,
                        $hold['package'],
                    );
                }
            }
            $phpunitPhp = $this->registry->phpunitPhp();
            if (version_compare($toPhp, $phpunitPhp[$toPhpunit], '<')) {
                throw new ToolError(sprintf('PHPUnit %s needs PHP %s or newer, but the target PHP is %s.', $toPhpunit, $phpunitPhp[$toPhpunit], $toPhp));
            }
            if (version_compare($toPhpunit, $fromPhpunit, '<')) {
                throw new ToolError(sprintf('Target PHPUnit %s is older than the current PHPUnit %s.', $toPhpunit, $fromPhpunit));
            }
        }

        // The Laravel hops need vendor/, and composer cannot build it while
        // the wayne-cas repository is out of reach. Probe once, before the
        // steps are ordered: when the app requires wayne-cas, has no vendor/
        // and its repository cannot be reached, the swap to SESAME goes first
        // (it also drops the repositories entry that blocks composer). The
        // swap runs at the app's current PHP, and SESAME needs 8.3, so this
        // only applies when the app is already on 8.3 or newer; below that
        // the PHP hops go first exactly as today.
        $sesameFirstReason = null;
        if ($project->usesWayneCas
            && $this->casReachability !== null
            && !in_array('cas-to-sesame', $options->skip, true)
            && version_compare($fromPhp, '8.3', '>=')
        ) {
            $reason = $this->casReachability->unreachableReason($project->path);
            if (is_string($reason)) {
                $sesameFirstReason = $reason;
            }
        }

        // Hand-copied Doctrine 2, Smarty 3 and Slim 1 break on a new PHP, and
        // their Composer releases do not run on an old one. So with --vendored
        // the move goes in at the first PHP every recipe's release runs on:
        // the first step when the app is already there, else right after the
        // PHP hop that lands on it. A stop sign leaves the hop out entirely,
        // with the reasons, rather than plan a step that would refuse.
        $vendoredLibraries = VendoredLibraries::find($project->path);
        $vendoredFloor = null;
        if ($options->vendored && !in_array(HopRegistry::VENDORED_TO_COMPOSER_ID, $options->skip, true)) {
            $inspection = $this->vendoredMigration->inspect($project->path);
            if ($inspection->moves === [] && $inspection->refusals === []) {
                $warnings[] = 'Asked for the vendored move, but found no hand-copied Doctrine 2, Smarty 3 or Slim 1 under vendor/; skipped.';
            } elseif ($inspection->refusals !== []) {
                $warnings[] = sprintf(
                    'The %s hop was left out: Booster will not guess past %s. Fix %s and plan again:',
                    HopRegistry::VENDORED_TO_COMPOSER_ID,
                    count($inspection->refusals) === 1 ? 'this stop sign' : 'these ' . count($inspection->refusals) . ' stop signs',
                    count($inspection->refusals) === 1 ? 'it' : 'them',
                );
                foreach ($inspection->refusals as $refusal) {
                    $warnings[] = 'Stop sign: ' . $refusal;
                }
            } elseif (version_compare($toPhp, (string) $inspection->floor, '<')) {
                $warnings[] = sprintf('Moving %s to Composer needs PHP %s or newer; the vendored move was left out because the plan ends below that.', $inspection->summary(), (string) $inspection->floor);
            } else {
                $vendoredFloor = $inspection->floor;
            }
        } elseif (!$options->vendored) {
            $movable = [];
            foreach ($vendoredLibraries as $library) {
                if (VendoredMigration::floorFor($library) !== null && dirname($library->path) === 'vendor') {
                    $movable[] = $library->name;
                }
            }
            $movable = array_values(array_unique($movable));
            if ($movable !== []) {
                $last = array_pop($movable);
                $names = $movable === [] ? $last : implode(', ', $movable) . ' and ' . $last;
                $warnings[] = sprintf('The app hand-copied %s into vendor/. Add --vendored to plan the move to Composer.', $names);
            }
        }

        $steps = [];
        $php = $fromPhp;
        $laravel = $fromLaravel;
        $phpunit = $fromPhpunit;
        $sesamePlanned = false;
        $stoppedByFramework = false;
        $n = 0;
        // The framework line the app is on as the plan walks: a framework hop
        // moves it, and every step after carries the new line. Null for an
        // app with no CakePHP or Slim framework.
        $line = $framework !== null ? $frameworkLine : null;
        // Framework hops the plan decided against (with a warning), so the
        // loop does not weigh them again.
        $frameworkLeftOut = [];

        if ($this->strictSessionPlanned($project, $options, $warnings)) {
            $steps[] = $this->step(++$n, $this->registry->get(HopRegistry::SESSION_STRICT_MODE_ID), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
        }

        if ($sesameFirstReason !== null) {
            $steps[] = $this->step(++$n, $this->registry->get('cas-to-sesame'), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
            $sesamePlanned = true;
            $warnings[] = sprintf(
                'cas-to-sesame goes first: the wayne-cas repository cannot be reached (%s), so the app could not install its dependencies for the Laravel hops. The swap to SESAME runs before the other hops, so the app keeps moving and lands on SESAME.',
                $sesameFirstReason,
            );
        }

        for ($guard = 0; $guard < 64; $guard++) {
            // $toLaravel is non-null whenever $laravel is: both come from
            // $fromLaravel, $toLaravel is never changed after, and $laravel
            // is only ever reassigned to a non-null version.
            $nextLaravel = $laravel !== null && $laravel !== $toLaravel ? $this->registry->nextLaravel($laravel) : null;
            $nextPhpunit = $phpunit !== null && $toPhpunit !== null && $phpunit !== $toPhpunit ? $this->registry->nextPhpunit($phpunit) : null;
            $nextPhp = $php !== $toPhp ? $this->registry->nextPhp($php) : null;

            // A framework hop goes in at the first PHP its target line runs
            // on: first of all when the app is already there, else as soon
            // as the PHP hops reach it. While it waits, the PHP hops may
            // climb to that floor even past the current line's ceiling
            // (Slim 3.12 lists PHP 7.3; Slim 4.15 starts at 7.4).
            $waitFloor = null;
            $frameworkHop = $framework !== null && $line !== null && $frameworkTarget !== null && $frameworkRange !== null
                ? $this->frameworkHopToPlan($framework, $line, $frameworkTarget, $php, $toPhp, $options->skip, $frameworkLeftOut, $warnings)
                : null;
            if ($frameworkHop !== null) {
                $range = $this->registry->frameworkPhpRange($framework, $frameworkHop->to);
                if ($range !== null && version_compare($php, $range[0], '>=')) {
                    // Crossing a major that needs a newer PHPUnit moves PHPUnit in the same step (the hop pins it).
                    $lineFloor = self::frameworkPhpunit($framework, $line);
                    $phpunitAfter = $phpunit !== null && $lineFloor !== null
                        && explode('.', $frameworkHop->to)[0] !== explode('.', (string) $line)[0]
                        && version_compare($phpunit, $lineFloor[1], '<')
                        ? $lineFloor[1]
                        : $phpunit;
                    $steps[] = $this->step(++$n, $frameworkHop, $php, $php, $laravel, $laravel, $phpunit, $phpunitAfter, $line, $frameworkHop->to);
                    $phpunit = $phpunitAfter;
                    $line = $frameworkHop->to;
                    $frameworkRange = $range;
                    $newest = $this->registry->frameworkTargets($framework);
                    if ($frameworkTarget === $line && $this->frameworkHopFor($framework, $line, $newest[count($newest) - 1]) !== null) {
                        $warnings[] = sprintf(
                            'Stopping on %s %s as asked; it still runs on PHP %s, but %s.x is end of life, so plan the %s step soon.',
                            $frameworkName,
                            $line,
                            $range[1],
                            explode('.', $line)[0],
                            explode('.', $newest[count($newest) - 1])[0],
                        );
                    }
                    continue;
                }
                $waitFloor = $range !== null ? $range[0] : null;
            }

            // A framework app's PHP hops stop at its line's ceiling (and an
            // unknown line stops them entirely), so the next PHP is only
            // reachable when the line runs on it, or when a framework hop
            // waits for it.
            $frameworkAllowsNextPhp = $nextPhp === null
                || $framework === null
                || ($frameworkRange !== null && $this->registry->frameworkSupportsPhp($framework, (string) $line, $nextPhp))
                || ($waitFloor !== null && version_compare($nextPhp, $waitFloor, '<='));

            if ($vendoredFloor !== null && version_compare($php, $vendoredFloor, '>=')) {
                $steps[] = $this->step(++$n, $this->registry->get(HopRegistry::VENDORED_TO_COMPOSER_ID), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
                $vendoredFloor = null;
                continue;
            }

            // PHPUnit below 9 cannot run the gates on PHP 8, so the manual move
            // to 9 lands before the first step that targets PHP 8.0 or newer.
            if ($phpunitManualPending && (version_compare($php, '8.0', '>=') || ($nextPhp !== null && version_compare($nextPhp, '8.0', '>=')))) {
                $hop = $this->registry->get(HopRegistry::PHPUNIT_TO_9_MANUAL_ID);
                $steps[] = $this->step(++$n, $hop, $php, $php, $laravel, $laravel, $phpunitBeforeManual, $phpunit, $line);
                $phpunitManualPending = false;
                continue;
            }

            // The SESAME swap needs PHP 8.3, so it goes in just before the hop
            // from Laravel 10 to 11. While PHP is still below 8.3 that Laravel
            // hop waits and the PHP hops go first.
            $sesameCrossing = $options->sesame
                && $project->usesWayneCas
                && !$sesamePlanned
                && $laravel === '10'
                && $nextLaravel === '11'
                && version_compare($toPhp, '8.3', '>=');
            if ($sesameCrossing && version_compare($php, '8.3', '>=')) {
                $steps[] = $this->step(++$n, $this->registry->get('cas-to-sesame'), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
                $sesamePlanned = true;
                continue;
            }
            $holdLaravel = $sesameCrossing;

            if (!$holdLaravel && $nextLaravel !== null && $this->registry->has(HopRegistry::laravelHopId((string) $laravel, $nextLaravel)) && $this->registry->laravelSupportsPhp($nextLaravel, $php) && $this->phpunitMeetsLaravelFloor($phpunit, $nextLaravel)) {
                $hop = $this->registry->get(HopRegistry::laravelHopId((string) $laravel, $nextLaravel));
                $steps[] = $this->step(++$n, $hop, $php, $php, $laravel, $nextLaravel, $phpunit, $phpunit, $line);
                $laravel = $nextLaravel;
                continue;
            }
            $lineCap = self::frameworkPhpunit($framework, $line);
            $phpunitHeld = $nextPhpunit !== null && $lineCap !== null && version_compare($nextPhpunit, $lineCap[0], '>');
            if ($nextPhpunit !== null && !$phpunitHeld && $this->registry->has(HopRegistry::phpunitHopId($phpunit, $nextPhpunit)) && version_compare($php, $this->registry->phpunitPhp()[$nextPhpunit], '>=')) {
                $hop = $this->registry->get(HopRegistry::phpunitHopId($phpunit, $nextPhpunit));
                $steps[] = $this->step(++$n, $hop, $php, $php, $laravel, $laravel, $phpunit, $nextPhpunit, $line);
                $phpunit = $nextPhpunit;
                continue;
            }
            if ($nextPhp !== null && $this->registry->has(HopRegistry::phpHopId($php, $nextPhp)) && ($laravel === null || $this->registry->laravelSupportsPhp($laravel, $nextPhp)) && $frameworkAllowsNextPhp) {
                $hop = $this->registry->get(HopRegistry::phpHopId($php, $nextPhp));
                $steps[] = $this->step(++$n, $hop, $php, $nextPhp, $laravel, $laravel, $phpunit, $phpunit, $line);
                $php = $nextPhp;
                continue;
            }
            if ($nextLaravel !== null || $nextPhpunit !== null || $nextPhp !== null) {
                $missing = [];
                if ($nextLaravel !== null && !$this->registry->has(HopRegistry::laravelHopId((string) $laravel, $nextLaravel))) {
                    $missing[] = 'Laravel ' . $nextLaravel;
                }
                if ($nextPhpunit !== null && !$this->registry->has(HopRegistry::phpunitHopId($phpunit, $nextPhpunit))) {
                    $missing[] = 'PHPUnit ' . $nextPhpunit;
                }
                if ($nextPhp !== null && !$this->registry->has(HopRegistry::phpHopId($php, $nextPhp))) {
                    $missing[] = 'PHP ' . $nextPhp;
                }
                if ($missing !== []) {
                    $warnings[] = sprintf(
                        'Booster stops short of the target: it has no hop for %s yet because Rector ships no ruleset for it. The plan below is as far as Booster can take you today.',
                        implode(', ', $missing),
                    );
                    break;
                }
                if ($nextPhp !== null && !$frameworkAllowsNextPhp) {
                    // The framework line does not run on the next PHP, and no
                    // framework hop moves it here (none exists, or it was
                    // skipped or left out): the plan stops instead of
                    // throwing, with the hold warning after the loop.
                    $stoppedByFramework = true;
                    break;
                }
                if ($phpunitHeld && $nextPhp === null && $nextLaravel === null) {
                    // PHPUnit waits for a framework hop that is not in this
                    // plan (skipped): it stays where the line allows.
                    $stoppedByFramework = true;
                    break;
                }
                throw new ToolError(sprintf(
                    'No safe next step from PHP %s, Laravel %s and PHPUnit %s toward PHP %s, Laravel %s and PHPUnit %s.',
                    $php,
                    (string) $laravel,
                    (string) $phpunit,
                    $toPhp,
                    (string) $toLaravel,
                    (string) $toPhpunit,
                ));
            }
            break;
        }

        if ($stoppedByFramework && $frameworkRange !== null) {
            // A line with a framework hop that was skipped or left out holds
            // until that hop runs; only a line with no hop at all (CakePHP 3,
            // Slim 2) is one Booster cannot move yet. $framework and $line
            // are non-null wherever $frameworkRange is: the range is only
            // known for a framework app sitting on a known line.
            $held = $frameworkTarget !== null ? $this->frameworkHopFor($framework, $line, $frameworkTarget) : null;
            // A Slim 4 line below the target has a hop in the registry (the
            // slim-3-to-4 one), it just does not start from Slim 4, so "no
            // Slim hop" would be untrue: say the minor move is by hand.
            $slimFourMinor = $held === null && $framework === 'slim' && explode('.', $line)[0] === '4'
                && $this->registry->has(HopRegistry::SLIM_3_TO_4_ID)
                && version_compare($line, $this->registry->get(HopRegistry::SLIM_3_TO_4_ID)->to, '<');
            $warnings[] = $slimFourMinor
                ? sprintf(
                    '%s %s runs on PHP %s to %s, so PHP stays at %s. Booster\'s %s hop moves Slim 3 only; there is no hop from Slim %s to %s, so move Slim to %s by hand; see docs/guides/framework-hops.md.',
                    $frameworkName,
                    $line,
                    $frameworkRange[0],
                    $frameworkRange[1],
                    $php,
                    HopRegistry::SLIM_3_TO_4_ID,
                    $line,
                    $this->registry->get(HopRegistry::SLIM_3_TO_4_ID)->to,
                    $this->registry->get(HopRegistry::SLIM_3_TO_4_ID)->to,
                )
                : ($held !== null
                ? sprintf(
                    '%s %s runs on PHP %s to %s, so PHP stays at %s until the %s hop runs; see docs/guides/framework-hops.md.',
                    $frameworkName,
                    $line,
                    $frameworkRange[0],
                    $frameworkRange[1],
                    $php,
                    $held->id,
                )
                : sprintf(
                    '%s %s runs on PHP %s to %s, so PHP stays at %s. Booster has no %s hop yet; see docs/guides/framework-hops.md.',
                    $frameworkName,
                    $line,
                    $frameworkRange[0],
                    $frameworkRange[1],
                    $php,
                    $frameworkName,
                ));
        }

        if ($vendoredFloor !== null) {
            $warnings[] = sprintf('The vendored move needs PHP %s, and the plan stops below it; it was left out.', $vendoredFloor);
        }

        // The lock may allow a narrower PHP span than composer.json claims.
        // Say so before the hops: the floor moved the baseline, and a ceiling
        // below the first hop's landing point means that hop needs a
        // composer update to keep the lock installable.
        $lockFloorWarning = $project->lockFloorWarning();
        if ($lockFloorWarning !== null) {
            $warnings[] = $lockFloorWarning;
        }
        $firstPhpTarget = null;
        foreach ($steps as $step) {
            if ($step->hop->kind === HopKind::Php && $step->phpAfter !== null) {
                $firstPhpTarget = $step->phpAfter;
                break;
            }
        }
        $lockCeilingWarning = $project->lockCeilingWarning($firstPhpTarget);
        if ($lockCeilingWarning !== null) {
            $warnings[] = $lockCeilingWarning;
        }

        $frontEndHops = $this->frontEndHopIds($project, $laravel);
        $vueHops = $this->vueHopIds($project);
        $inertiaHops = $this->needsInertiaThree($project, $laravel, $php) ? [HopRegistry::INERTIA_3_ID] : [];
        $nodeHops = array_merge($frontEndHops, $vueHops, $inertiaHops);
        $nodeLeftOut = $nodeHops !== [] && $this->targetsBound($options) && !$options->withNode;
        if ($nodeLeftOut) {
            $warnings[] = sprintf(
                'Node front-end hops were left out because you passed a target version: %s. Add --with-node to include them.',
                implode(', ', $nodeHops),
            );
        } else {
            foreach ($frontEndHops as $id) {
                $steps[] = $this->step(++$n, $this->registry->get($id), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
            }
        }

        if ($options->sesame && !$project->usesWayneCas) {
            $warnings[] = 'Asked for the SESAME swap, but composer.json does not require cit-web-infra/wayne-cas; skipped.';
        } elseif ($options->sesame && !$sesamePlanned && version_compare($php, '8.3', '<')) {
            $warnings[] = 'SESAME needs PHP 8.3 or newer; the swap was left out because the plan ends below that.';
        } elseif ($options->sesame && !$sesamePlanned) {
            $steps[] = $this->step(++$n, $this->registry->get('cas-to-sesame'), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
        } elseif ($project->usesWayneCas && $sesameFirstReason === null) {
            $warnings[] = 'The app uses wayne-cas. Add --sesame to plan the swap to SESAME.';
        }

        if ($options->wayneui && $project->usesWayneUi1) {
            if ($laravel !== null && version_compare($laravel, '11', '>=')) {
                $steps[] = $this->step(++$n, $this->registry->get(HopRegistry::WAYNEUI_1_TO_2_ID), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
            } else {
                $warnings[] = 'WayneUI 2.x needs Laravel 11 or newer; the WayneUI move was left out because the plan ends below that.';
            }
        } elseif ($options->wayneui) {
            $warnings[] = 'Asked for the WayneUI move, but composer.json does not require cit-web-infra/wayne-ui; skipped.';
        } elseif ($project->usesWayneUi1) {
            $warnings[] = 'The app uses WayneUI 1.x. Add --wayneui to plan the move to WayneUI 2.x.';
        }

        if (!$nodeLeftOut) {
            foreach ($vueHops as $id) {
                $steps[] = $this->step(++$n, $this->registry->get($id), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
            }
            foreach ($inertiaHops as $id) {
                $steps[] = $this->step(++$n, $this->registry->get($id), $php, $php, $laravel, $laravel, $phpunit, $phpunit, $line);
            }
        }

        // The move onto Laravel goes last: after the in-family hop lands on
        // the latest major and the PHP hops reach the target (section 6).
        $stranglerHop = $this->stranglerToPlan($project, $options, $framework, $line, $php, $warnings);
        if ($stranglerHop !== null) {
            $steps[] = $this->step(++$n, $stranglerHop, $php, $php, $laravel, HopRegistry::STRANGLER_LARAVEL, $phpunit, $phpunit, $line);
        }

        $steps = $this->withoutSkipped($steps, $options->skip);
        $selected = $options->until !== null || $options->only !== null;
        $beforeSelection = count($steps);
        $steps = $this->applyStepSelection($steps, $project, $options, $fromPhp, $fromLaravel, $phpunitBeforeManual);
        $stopsEarly = $eolTarget || $stoppedByFramework || ($selected && count($steps) < $beforeSelection);
        if ($selected) {
            // The cut plan ends where its last step lands, so the report and
            // the gates agree with the steps that remain.
            $last = $steps[count($steps) - 1];
            $toPhp = $last->phpAfter;
            $toLaravel = $last->laravelAfter;
            $toPhpunit = $last->phpunitAfter;
        }

        // The 8 to 9 hop drops fideloper/proxy, and HELMET takes over trusted
        // proxies for WSU apps. Suggest it once, only while the plan still
        // carries the hop and the app does not already require HELMET.
        foreach ($steps as $step) {
            if ($step->hop->id === HopRegistry::laravelHopId('8', '9') && !$project->hasHelmet) {
                $warnings[] = 'HELMET sets trusted proxies, security headers and session defaults for WSU apps: composer require waynestate/helmet';
                break;
            }
        }

        // The Slim hop writes its glue under the app's PSR-4 autoload entry
        // and refuses an app with none (the official Slim 3 skeleton has
        // only autoload-dev): say so here, not first at run time (bug 1).
        foreach ($steps as $step) {
            if ($step->hop->id === HopRegistry::SLIM_3_TO_4_ID) {
                $composer = is_file($project->path . '/composer.json') ? json_decode((string) file_get_contents($project->path . '/composer.json'), true) : null;
                if (is_array($composer) && SlimUpgradeMigration::psr4Root($composer) === null) {
                    $warnings[] = 'Stop sign: ' . SlimUpgradeMigration::NO_PSR4 . ' The ' . HopRegistry::SLIM_3_TO_4_ID . ' step will stop there. Add one to composer.json first (for example "autoload": {"psr-4": {"App\\\\": "src/"}}), run composer dump-autoload and commit.';
                }
                break;
            }
        }

        // A plan held by the framework is not "already at the target": it
        // stops short because Booster has no framework hop yet.
        if ($steps === [] && !$stoppedByFramework) {
            $warnings[] = 'Nothing to do: the app is already at the target.';
        }

        // Wayne Auth first: every other warning is about one hop, this one is
        // about whether anybody can sign in once the first hop ships.
        $wayneAuth = WayneAuthScan::stopSign($project->wayneAuthHits, $fromPhp);
        if ($wayneAuth !== []) {
            array_unshift($warnings, implode(' ', $wayneAuth));
        }

        $packageChecks = [];
        if ($packageCompat !== null && !$options->noPackageCheck) {
            $report = $packageCompat->check($project, $steps);
            $warnings = [...$warnings, ...$report->warnings()];
            $packageChecks = $report->checks;
        }

        $hopsOptional = $this->hopsOptionalNote($steps, $fromPhp, $fromLaravel, $framework, $today);

        // The hand-copied libraries are reported by the writer as their own
        // block, so they travel on the plan without a warning entry of their
        // own.
        return new Plan($project, $today->format('Y-m-d'), $this->policy->origin(), $toPhp, $toLaravel, $toPhpunit, $steps, $warnings, $packageChecks, $stopsEarly, $vendoredLibraries, $fromPhp, $frameworkTarget, $hopsOptional);
    }

    /**
     * The header line that says the version hops can wait, or null. A brand
     * new app (Sourdough starts on PHP 8.3 and PHPUnit 11) still gets every
     * hop to the newest lines, and rightly so, but nothing is on fire: this
     * line says so, from the policy's own dates and nothing else.
     *
     * It speaks only when every version the PHP and Laravel hops move away
     * from is still supported (active or security) by the CREED policy today,
     * and names the earliest security end among them. The PHPUnit target
     * follows the PHP and Laravel targets, so PHPUnit hops ride along with
     * them. A CakePHP or Slim app gets no line: the policy has no dates for
     * those framework lines, and Booster does not guess. Every hop stays in
     * the plan either way; this is a header, not a skip.
     *
     * @param list<PlanStep> $steps
     */
    private function hopsOptionalNote(array $steps, string $fromPhp, ?string $fromLaravel, ?string $framework, DateTimeImmutable $today): ?string
    {
        if ($framework !== null) {
            return null;
        }

        $kinds = [];
        foreach ($steps as $step) {
            $kind = $step->hop->kind;
            if ($kind === HopKind::Framework || $kind === HopKind::Strangler) {
                return null;
            }
            if ($kind === HopKind::Php || $kind === HopKind::Laravel || $kind === HopKind::Phpunit) {
                $kinds[$kind->value] = true;
            }
        }
        // PHPUnit alone is not enough: the policy carries no PHPUnit dates,
        // so a plan of PHPUnit hops only gets no line.
        if (!isset($kinds['php']) && !isset($kinds['laravel'])) {
            return null;
        }

        $current = ['php' => $fromPhp];
        if ($fromLaravel !== null) {
            $current['laravel'] = $fromLaravel;
        }

        $clauses = [];
        $earliest = null;
        foreach ($current as $component => $version) {
            try {
                $state = $this->policy->stateOf($component, $version, $today);
            } catch (PolicyException) {
                return null;
            }
            if (!$state->isSupported()) {
                return null;
            }
            $until = $this->policy->securityUntil($component, $version);
            $name = $this->componentName($component) . ' ' . $version;
            if ($until instanceof DateTimeImmutable) {
                $clauses[] = sprintf('%s is supported until %s', $name, $until->format('Y-m-d'));
                if ($earliest === null || $until < $earliest) {
                    $earliest = $until;
                }
            } else {
                $clauses[] = sprintf('%s is supported', $name);
            }
        }

        $names = [];
        foreach (['php' => 'PHP', 'laravel' => 'Laravel', 'phpunit' => 'PHPUnit'] as $kind => $label) {
            if (isset($kinds[$kind])) {
                $names[] = $label;
            }
        }
        // $kinds holds php or laravel here, so $names is never empty; saying so
        // lets the types prove array_pop returns a string.
        if ($names === []) {
            return null;
        }
        $last = array_pop($names);
        $hops = $names === [] ? $last : implode(', ', $names) . ' and ' . $last;
        $wait = $earliest === null
            ? 'can wait'
            : (count($clauses) === 1 ? 'can wait until then' : 'can wait until ' . $earliest->format('Y-m-d'));

        return sprintf('Optional for now: %s, so the %s hops %s.', implode(' and ', $clauses), $hops, $wait);
    }

    /**
     * The strangler hop to put last, or null with the warning that explains
     * the no. Opt-in with --to-laravel (or --only/--until naming the hop):
     * never in the default plan, because staying on the latest CakePHP or
     * Slim is the other supported future (D-119). It needs the latest major
     * where the plan ends, PHP 8.3 or newer there (SESAME and Laravel need
     * it), and an app that is not an LTI tool (SESAME has no LTI driver yet).
     * A bare --to-laravel on a Laravel app means its newest major, as before.
     *
     * @param list<string> $warnings
     */
    private function stranglerToPlan(Project $project, PlanOptions $options, ?string $framework, ?string $line, string $php, array &$warnings): ?Hop
    {
        $named = HopRegistry::stranglerFramework((string) ($options->only ?? $options->until ?? ''));
        if (!$options->strangler && $named === null) {
            return null;
        }
        $id = HopRegistry::stranglerId($framework);
        if ($id === null) {
            if (!$project->type->isLaravel()) {
                $warnings[] = 'Asked for the move onto Laravel (--to-laravel), but this is not a CakePHP or Slim app; skipped. Booster moves CakePHP 5 and Slim 4 apps onto Laravel.';
            }

            return null;
        }
        if (in_array($id, $options->skip, true) || !$this->registry->has($id)) {
            return null;
        }
        $name = $framework === 'cakephp' ? 'CakePHP' : 'Slim';
        $targets = $this->registry->frameworkTargets((string) $framework);
        $newestMajor = $targets === [] ? null : explode('.', $targets[count($targets) - 1])[0];
        if ($line === null || $newestMajor === null || explode('.', $line)[0] !== $newestMajor) {
            $warnings[] = sprintf(
                'The move onto Laravel (%s) starts from %s %s, and this plan ends on %s %s: finish the %s %s move first; see docs/guides/cakephp-and-slim-to-laravel.md.',
                $id,
                $name,
                $newestMajor ?? '?',
                $name,
                $line ?? 'an unknown line',
                $name,
                $newestMajor ?? '?',
            );

            return null;
        }
        if (version_compare($php, StranglerStopSigns::PHP_FLOOR, '<')) {
            $warnings[] = sprintf('The move onto Laravel (%s) needs PHP %s or newer (SESAME and Laravel %s do), and this plan ends on PHP %s; it was left out. Raise --to-php.', $id, StranglerStopSigns::PHP_FLOOR, HopRegistry::STRANGLER_LARAVEL, $php);

            return null;
        }
        $lti = StranglerStopSigns::ltiPackage($project->path);
        if ($lti !== null) {
            $warnings[] = sprintf('No strangler yet for LTI apps (this app requires %s): SESAME has no LTI driver, so the Laravel half could not sign people in. See docs/guides/cakephp-and-slim-to-laravel.md.', $lti);

            return null;
        }

        return $this->registry->get($id);
    }

    /**
     * The plan for an app whose strangler is in progress (booster-strangler.json
     * at the root): the strangler step alone, on the PHP the root declares.
     * Every other hop waits for the finish step, and the warning says why and
     * how to patch the old app meanwhile.
     */
    private function stranglerInProgress(Project $project, Ledger $ledger, PlanOptions $options, DateTimeImmutable $today): Plan
    {
        $id = (string) HopRegistry::stranglerId($ledger->framework);
        $php = $options->fromPhp ?? $project->phpVersion;
        if ($php === null) {
            throw new ToolError('composer.json has no usable "php" constraint. Pass --from-php=<major.minor>.');
        }
        $php = $this->normalisePhp($php, $options->fromPhp !== null ? '--from-php' : 'composer.json');
        $counts = $ledger->counts();
        $moved = $counts[Ledger::LARAVEL] + $counts[Ledger::HAND];
        $warnings = [sprintf(
            'A move onto Laravel is in progress (%s: %d of %d unit%s on Laravel). Every other hop waits until `--finish`; to patch the old app meanwhile, run Booster on it alone with --path=<app>/legacy.',
            Ledger::FILE,
            $moved,
            count($ledger->units()),
            count($ledger->units()) === 1 ? '' : 's',
        )];
        $steps = [];
        if (in_array($id, $options->skip, true)) {
            $warnings[] = sprintf('%s was skipped, so the plan is empty while the move is in progress.', $id);
        } else {
            $laravel = $project->laravelMajor;
            $steps[] = $this->step(1, $this->registry->get($id), $php, $php, $laravel, $laravel, $project->phpunitMajor, $project->phpunitMajor, null);
            $steps = $this->applyStepSelection($steps, $project, $options, $php, $laravel, $project->phpunitMajor);
        }

        return new Plan($project, $today->format('Y-m-d'), $this->policy->origin(), $php, $project->laravelMajor, $project->phpunitMajor, $steps, $warnings, [], true, [], $php, null);
    }

    /**
     * Whether the plan carries session-strict-mode, adding the warning that
     * explains a no. Without --strict-session it only suggests the flag, and
     * only for an app that still starts sessions without strict IDs. The hop
     * goes first: it does not depend on the PHP version, so its gate proves
     * this one change on the PHP the app runs today, and the hardening lands
     * even if a later hop stalls. A stop sign leaves it out with the reasons.
     *
     * @param list<string> $warnings
     */
    private function strictSessionPlanned(Project $project, PlanOptions $options, array &$warnings): bool
    {
        $id = HopRegistry::SESSION_STRICT_MODE_ID;
        if (in_array($id, $options->skip, true)) {
            return false;
        }
        if ($project->type->isLaravel()) {
            if ($options->strictSession) {
                $warnings[] = 'Asked for strict sessions, but this is a Laravel app: Laravel runs its own session store and issues its own IDs, so PHP\'s session settings do not apply; skipped.';
            }

            return false;
        }

        $inspection = $this->strictSession->inspect($project->path);
        if (!$options->strictSession) {
            if ($inspection->appWide === null && $inspection->calls !== []) {
                $warnings[] = sprintf('The app starts PHP sessions without strict session IDs (%s). Add --strict-session to plan the hop that turns them on.', $inspection->summary());
            }

            return false;
        }
        if ($inspection->appWide !== null) {
            $warnings[] = sprintf('Asked for strict sessions, but %s; skipped.', $inspection->appWide);

            return false;
        }
        if ($inspection->refusals !== []) {
            $warnings[] = sprintf(
                'The %s hop was left out: strict mode would change how this app hands out session IDs. Check %s, then set the two options by hand where it is safe:',
                $id,
                count($inspection->refusals) === 1 ? 'this stop sign' : 'these ' . count($inspection->refusals) . ' stop signs',
            );
            foreach ($inspection->refusals as $refusal) {
                $warnings[] = 'Stop sign: ' . $refusal;
            }

            return false;
        }
        if ($inspection->calls === []) {
            $warnings[] = $inspection->covered === []
                ? 'Asked for strict sessions, but found no session_start() call outside vendor/ and node_modules/; skipped.'
                : 'Asked for strict sessions, but every session_start() call already runs with them; skipped.';

            return false;
        }

        return true;
    }

    /**
     * @param list<PlanStep> $steps
     * @param list<string>   $skip
     *
     * @return list<PlanStep>
     */
    private function withoutSkipped(array $steps, array $skip): array
    {
        $skipped = [];
        foreach ($skip as $id) {
            if (!$this->registry->has($id)) {
                throw new ToolError(sprintf('Cannot skip unknown hop "%s".', $id));
            }
            $skipped[$id] = true;
            foreach ($this->registry->get($id)->aliasOf as $aliased) {
                $skipped[$aliased] = true;
            }
        }

        $kept = [];
        foreach ($steps as $step) {
            if (!isset($skipped[$step->hop->id])) {
                $kept[] = new PlanStep(count($kept) + 1, $step->hop, $step->phpBefore, $step->phpAfter, $step->laravelBefore, $step->laravelAfter, $step->phpunitBefore, $step->phpunitAfter, $step->gates, $step->frameworkBefore, $step->frameworkAfter);
            }
        }

        return $kept;
    }

    /**
     * Applies --until and --only. --until keeps the named step and everything
     * before it. --only keeps just the named step, which must be the first
     * step of the plan, so the app really sits on its starting versions. An
     * id that is not in the plan is an error listing the step ids, like a bad
     * --skip.
     *
     * @param list<PlanStep> $steps
     *
     * @return list<PlanStep>
     */
    private function applyStepSelection(array $steps, Project $project, PlanOptions $options, string $fromPhp, ?string $fromLaravel, ?string $fromPhpunit): array
    {
        if ($options->until === null && $options->only === null) {
            return $steps;
        }
        if ($options->until !== null && $options->only !== null) {
            throw new ToolError('Pass either --until or --only, not both.');
        }
        $id = $options->only ?? $options->until;
        $flag = $options->only !== null ? 'only' : 'until';

        $index = null;
        foreach ($steps as $i => $step) {
            if ($step->hop->id === $id) {
                $index = $i;
                break;
            }
        }
        if ($index === null) {
            $ids = array_map(static fn(PlanStep $step): string => $step->hop->id, $steps);
            throw new ToolError(sprintf(
                '--%s "%s" is not a step in the plan. %s',
                $flag,
                $id,
                $ids === [] ? 'The plan has no steps.' : 'The plan\'s step ids are: ' . implode(', ', $ids) . '.',
            ));
        }

        if ($options->only === null) {
            return array_slice($steps, 0, $index + 1);
        }

        $step = $steps[$index];
        $mismatch = $this->onlyStartMismatch($step, $project, $fromPhp, $fromLaravel, $fromPhpunit);
        if ($mismatch !== null) {
            throw new ToolError(sprintf('--only "%s": %s', $id, $mismatch));
        }
        if ($index > 0) {
            throw new ToolError(sprintf(
                '--only "%s": the plan runs this hop after "%s"; run the earlier steps first.',
                $id,
                $steps[$index - 1]->hop->id,
            ));
        }

        return [new PlanStep(1, $step->hop, $step->phpBefore, $step->phpAfter, $step->laravelBefore, $step->laravelAfter, $step->phpunitBefore, $step->phpunitAfter, $step->gates, $step->frameworkBefore, $step->frameworkAfter)];
    }

    /**
     * What --only refuses: the hop's starting versions versus what the app is
     * on now. Names each dimension that differs, or null when the hop starts
     * exactly where the plan starts.
     */
    private function onlyStartMismatch(PlanStep $step, Project $project, string $fromPhp, ?string $fromLaravel, ?string $fromPhpunit): ?string
    {
        $expected = [];
        $actual = [];
        if ($step->phpBefore !== null && $step->phpBefore !== $fromPhp) {
            $expected[] = 'PHP ' . $step->phpBefore;
            $actual[] = 'PHP ' . ($project->phpVersion ?? $fromPhp);
        }
        if ($step->laravelBefore !== null && $step->laravelBefore !== $fromLaravel) {
            $expected[] = 'Laravel ' . $step->laravelBefore;
            $actual[] = 'Laravel ' . ($project->laravelMajor ?? $fromLaravel);
        }
        if ($step->phpunitBefore !== null && $step->phpunitBefore !== $fromPhpunit) {
            $expected[] = 'PHPUnit ' . $step->phpunitBefore;
            $actual[] = 'PHPUnit ' . ($project->phpunitMajor ?? $fromPhpunit);
        }
        if ($expected === []) {
            return null;
        }

        return sprintf('it starts from %s, but the app is on %s.', implode(' and ', $expected), implode(' and ', $actual));
    }

    /**
     * The Vue hops a Vue 2 app still needs, in run order: the 2.6 to 2.7 step
     * when the app sits below 2.7, then the compat build that lands on Vue 3,
     * then the codemod that rewrites what it can. The manual playbook
     * (vue-2-to-3) is never planned; it stands in for all of them and skipping
     * it skips them.
     *
     * @return list<string>
     */
    private function vueHopIds(Project $project): array
    {
        if (!$project->hasPackageJson || $project->vueMajor !== '2') {
            return [];
        }
        $ids = [HopRegistry::VUE_27_TO_COMPAT_ID, HopRegistry::VUE_COMPAT_CODEMOD_ID];
        if (version_compare($project->vueMinor ?? '2.0', '2.7', '<')) {
            array_unshift($ids, HopRegistry::VUE_26_TO_27_ID);
        }

        return $ids;
    }

    /**
     * $frameworkBefore is the CakePHP or Slim line the app is on when the step
     * starts (null for any other app); $frameworkAfter differs only on a
     * framework hop, which moves the line and leaves PHP where it is.
     */
    private function step(int $n, Hop $hop, string $phpBefore, string $phpAfter, ?string $lBefore, ?string $lAfter, ?string $puBefore, ?string $puAfter, ?string $frameworkBefore, ?string $frameworkAfter = null): PlanStep
    {
        return new PlanStep($n, $hop, $phpBefore, $phpAfter, $lBefore, $lAfter, $puBefore, $puAfter, $hop->isManual() ? [self::GATE_MANUAL] : [self::GATE_TESTS], $frameworkBefore, $frameworkAfter ?? $frameworkBefore);
    }

    /**
     * The framework hop that moves a $framework app on $line toward
     * $target, or null when none does: the hop starts from the line itself
     * ("4.6") or from its major ("4", for every line below the hop's
     * target), and the target is at or past where the hop lands.
     */
    private function frameworkHopFor(string $framework, string $line, string $target): ?Hop
    {
        foreach (self::FRAMEWORK_HOPS as $id => $hopFramework) {
            if ($hopFramework !== $framework || !$this->registry->has($id)) {
                continue;
            }
            $hop = $this->registry->get($id);
            $fromLine = $line === $hop->from
                || (!str_contains($hop->from, '.') && explode('.', $line)[0] === $hop->from && version_compare($line, $hop->to, '<'));
            if ($fromLine && version_compare($target, $hop->to, '>=')) {
                return $hop;
            }
        }

        return null;
    }

    /**
     * The framework hop the plan should weigh now, or null. A skipped hop is
     * never planned (--skip). A hop is left out, once and with a warning,
     * when the plan cannot reach a PHP its target line runs on: the target
     * PHP is below the line's floor, the app's PHP is above its ceiling, or,
     * for a hop that runs at the app's current PHP, the app is below the
     * floor today and the PHP hops cannot reach it inside the current line's
     * range. When they can, the hop is deferred: the loop plans it right
     * after the PHP hop that lands on the floor.
     *
     * @param list<string>        $skip
     * @param array<string, true> $leftOut
     * @param list<string>        $warnings
     */
    private function frameworkHopToPlan(string $framework, string $line, string $target, string $php, string $toPhp, array $skip, array &$leftOut, array &$warnings): ?Hop
    {
        $hop = $this->frameworkHopFor($framework, $line, $target);
        if ($hop === null || in_array($hop->id, $skip, true) || isset($leftOut[$hop->id])) {
            return null;
        }
        $range = $this->registry->frameworkPhpRange($framework, $hop->to);
        if ($range === null) {
            return null;
        }
        $name = $framework === 'cakephp' ? 'CakePHP' : 'Slim';
        // An app below the floor of a hop that runs at the current PHP waits
        // for it (the loop holds the hop until PHP gets there) when the PHP
        // hops can reach that floor without leaving the current line's range,
        // and the target PHP is at or above it.
        $atCurrentPhp = in_array($hop->id, self::FRAMEWORK_HOPS_AT_CURRENT_PHP, true);
        $lineRange = $this->registry->frameworkPhpRange($framework, $line);
        $deferred = $atCurrentPhp
            && version_compare($php, $range[0], '<')
            && version_compare($toPhp, $range[0], '>=')
            && $lineRange !== null
            && version_compare($range[0], $lineRange[1], '<=');
        if (version_compare($php, $range[1], '>') || ($atCurrentPhp && !$deferred && version_compare($php, $range[0], '<'))) {
            $leftOut[$hop->id] = true;
            $warnings[] = sprintf('%s %s does not run on PHP %s; move PHP first.', $name, $hop->to, $php);

            return null;
        }
        if (version_compare($toPhp, $range[0], '<')) {
            $leftOut[$hop->id] = true;
            $warnings[] = sprintf('%s %s needs PHP %s or newer, so the %s %s step is not planned.', $name, $hop->to, $range[0], $name, explode('.', $hop->to)[0]);

            return null;
        }

        return $hop;
    }

    /**
     * The framework line the app runs. A locked release says it outright.
     * Without a lock the detector can only floor the require constraint
     * ("^4.10" reads 4.10), but Composer installs the newest release the
     * constraint allows on the app's PHP, so the line is the newest one the
     * hop data knows that the constraint allows and that runs on $php. The
     * public slim-skeleton 4.5.0 requires slim/slim ^4.10 with no lock: the
     * plan held PHP at 8.1 (4.10's ceiling) while the baseline installed Slim
     * 4.15, which runs on 8.5 (2026-11-20). Falls back to the floor when no
     * known line fits.
     */
    private function installedLine(Project $project, string $framework, string $php): ?string
    {
        $floor = $project->frameworkVersion;
        $constraint = $project->frameworkConstraint;
        if ($floor === null || $constraint === null) {
            return $floor;
        }
        $parser = new VersionParser();
        try {
            $allowed = $parser->parseConstraints($constraint);
        } catch (\Throwable) {
            return $floor;
        }
        foreach (array_reverse($this->registry->frameworkLines($framework)) as $line) {
            if (version_compare($line, $floor, '<')) {
                break;
            }
            if ($this->registry->frameworkSupportsPhp($framework, $line, $php) && $allowed->matches($parser->parseConstraints($line . '.*'))) {
                return $line;
            }
        }

        return $floor;
    }

    /**
     * The lowest and highest CakePHP or Slim line in the hop data's PHP
     * tables, for the "Booster does not know" warning. The tables live in the
     * same file the registry loads, resolved the same way (checkout or phar).
     *
     * @return array{0: string, 1: string}
     */
    private function frameworkTableBounds(string $framework): array
    {
        $key = $framework === 'cakephp' ? 'cakephp_php' : 'slim_php';
        $json = json_decode((string) file_get_contents(PharFiles::path('data/versions.json')), true);
        $table = is_array($json) && isset($json[$key]) && is_array($json[$key]) ? $json[$key] : [];
        $lines = array_map(static fn(mixed $line): string => (string) $line, array_keys($table));
        usort($lines, static fn(string $a, string $b): int => version_compare($a, $b));

        return [$lines[0], $lines[count($lines) - 1]];
    }

    /**
     * @param list<string> $versions
     */
    private function highest(array $versions, string $component): string
    {
        if ($versions === []) {
            throw new ToolError(sprintf('The policy lists no supported %s version today.', $component));
        }

        return $versions[count($versions) - 1];
    }

    /**
     * The target must be a version the policy knows. A target past security
     * support is allowed as a stop on the way up, with a warning naming the
     * date the security support ended; the plan then marks itself stopsEarly
     * so the PROCTOR gate cannot block a run that never reaches the final
     * target.
     *
     * @param list<string> $warnings
     *
     * @return bool whether the target is past security support
     */
    private function assertTarget(string $component, string $version, DateTimeImmutable $today, array &$warnings): bool
    {
        try {
            $state = $this->policy->stateOf($component, $version, $today);
        } catch (PolicyException) {
            throw new ToolError(sprintf('%s %s is not a version the policy supports. Pick one of: %s.', $this->componentName($component), $version, implode(', ', $this->policy->supported($component, $today))));
        }
        if ($state === State::Eol || $state === State::EolGraceExpired) {
            $until = $this->policy->securityUntil($component, $version);
            $since = $until instanceof DateTimeImmutable ? ' since ' . $until->format('Y-m-d') : '';
            $warnings[] = sprintf('%s %s is past security support%s. Use it only as a stop on the way up.', $this->componentName($component), $version, $since);

            return true;
        }
        if ($state === State::Security) {
            $warnings[] = sprintf('%s %s only gets security fixes now; a newer version is a better place to stop.', $this->componentName($component), $version);
        }
        if ($state === State::Active && $this->policy->isAheadOfPolicy($component, $version)) {
            $warnings[] = sprintf('%s %s is newer than CREED\'s policy; treated as current.', $this->componentName($component), $version);
        }

        return false;
    }

    private function normalisePhp(string $version, string $option): string
    {
        $chain = $this->registry->phpChain();
        if (preg_match('/^\d+\.\d+$/', $version) !== 1 || !in_array($version, $chain, true)) {
            throw new ToolError(sprintf('%s "%s" is not a PHP version Booster knows (use major.minor, from %s to %s).', $option, $version, $chain[0], $chain[count($chain) - 1]));
        }

        return $version;
    }

    private function componentName(string $component): string
    {
        return $component === 'php' ? 'PHP' : ucfirst($component);
    }

    /**
     * FRAMEWORK_PHPUNIT's [ceiling, next major's floor] for a framework line,
     * or null when the line puts no limit on PHPUnit.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function frameworkPhpunit(?string $framework, ?string $line): ?array
    {
        if ($framework === null || $line === null) {
            return null;
        }

        return self::FRAMEWORK_PHPUNIT[$framework][explode('.', $line)[0]] ?? null;
    }

    private function phpunitMeetsLaravelFloor(?string $phpunit, string $laravel): bool
    {
        if ($phpunit === null) {
            return true;
        }
        $floor = $this->registry->laravelPhpunit()[$laravel] ?? null;
        if ($floor === null) {
            return true;
        }

        return version_compare($phpunit, $floor, '>=');
    }

    /**
     * The app has a webpack.mix.js and will sit on Laravel 9 or newer (the
     * first major whose upgrade guide ships Vite). The hop is added after the
     * PHP and Laravel hops, so it lands after laravel-8-to-9 and after
     * node-pin-24, which it requires.
     */
    private function needsMixToVite(Project $project, ?string $laravel): bool
    {
        if (!$project->hasPackageJson || !$project->hasMixFile || $laravel === null) {
            return false;
        }

        return version_compare($laravel, HopRegistry::VITE_LARAVEL_FLOOR, '>=');
    }

    /**
     * The app has tailwindcss in package.json and its constraint floors below
     * Tailwind 4. Offered after node-pin-24 and mix-to-vite, so the upgrade
     * tool runs on the pinned Node and sees the Vite config when Mix moved.
     */
    private function needsTailwind(Project $project): bool
    {
        if (!$project->hasPackageJson) {
            return false;
        }
        $file = $project->path . '/package.json';
        if (!is_file($file)) {
            return false;
        }
        $package = json_decode((string) file_get_contents($file), true);
        if (!is_array($package)) {
            return false;
        }
        foreach (['dependencies', 'devDependencies'] as $section) {
            $constraint = $package[$section]['tailwindcss'] ?? null;
            if (is_string($constraint)) {
                $floor = HopDataRefresher::lowestMajor($constraint);
                if ($floor !== null && version_compare($floor, '4', '<')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The app runs Inertia 2: inertiajs/inertia-laravel in composer.json or
     * @inertiajs/vue3 in package.json with a constraint that floors below 3,
     * and the plan lands on Laravel 11 or newer on PHP 8.2 or newer, where
     * Inertia 3 runs. Offered last, after every Composer and Node hop.
     */
    private function needsInertiaThree(Project $project, ?string $laravel, string $php): bool
    {
        if ($laravel === null || version_compare($laravel, '11', '<') || version_compare($php, '8.2', '<')) {
            return false;
        }

        if ($project->hasComposer && $this->constraintFloorsBelowThree($project->path . '/composer.json', 'require', 'inertiajs/inertia-laravel')) {
            return true;
        }

        if ($project->hasPackageJson && $this->constraintFloorsBelowThree($project->path . '/package.json', ['dependencies', 'devDependencies'], '@inertiajs/vue3')) {
            return true;
        }

        return false;
    }

    /**
     * Whether $packageFile lists $package under one of $sections with a
     * constraint that floors below 3. Open-ended constraints such as "*" do
     * not count: they already allow 3, so there is nothing to move.
     *
     * @param list<string>|string $sections
     */
    private function constraintFloorsBelowThree(string $packageFile, string|array $sections, string $package): bool
    {
        if (!is_file($packageFile)) {
            return false;
        }
        $data = json_decode((string) file_get_contents($packageFile), true);
        if (!is_array($data)) {
            return false;
        }
        foreach ((array) $sections as $section) {
            $constraint = $data[$section][$package] ?? null;
            if (is_string($constraint)) {
                $floor = HopDataRefresher::lowestMajor($constraint);
                if ($floor !== null && version_compare($floor, '3', '<')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The app lists vite in package.json and its constraint floors below the
     * Vite major in the hop data. Offered after node-pin-24 and mix-to-vite,
     * so the pin lands on the pinned Node and tailwind-3-to-4 sees the new
     * Vite. Never offered with mix-to-vite: a Mix app has no vite yet.
     */
    private function needsViteMajor(Project $project): bool
    {
        if (!$project->hasPackageJson) {
            return false;
        }
        $file = $project->path . '/package.json';
        if (!is_file($file)) {
            return false;
        }
        $package = json_decode((string) file_get_contents($file), true);
        if (!is_array($package)) {
            return false;
        }
        $target = HopDataRefresher::lowestMajor($this->registry->viteVersion());
        if ($target === null) {
            return false;
        }
        foreach (['dependencies', 'devDependencies'] as $section) {
            $constraint = $package[$section]['vite'] ?? null;
            if (is_string($constraint)) {
                $floor = HopDataRefresher::lowestMajor($constraint);
                if ($floor !== null && version_compare($floor, $target, '<')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The app has typescript in package.json and its constraint floors below
     * the TypeScript major in the hop data. Offered after node-pin-24,
     * mix-to-vite and tailwind-3-to-4, so the build gate runs on the pinned
     * Node against the settled front end.
     */
    private function needsTypescript(Project $project): bool
    {
        if (!$project->hasPackageJson) {
            return false;
        }
        $file = $project->path . '/package.json';
        if (!is_file($file)) {
            return false;
        }
        $package = json_decode((string) file_get_contents($file), true);
        if (!is_array($package)) {
            return false;
        }
        $target = HopDataRefresher::lowestMajor($this->registry->typescriptVersion());
        if ($target === null) {
            return false;
        }
        foreach (['dependencies', 'devDependencies'] as $section) {
            $constraint = $package[$section]['typescript'] ?? null;
            if (is_string($constraint)) {
                $floor = HopDataRefresher::lowestMajor($constraint);
                if ($floor !== null && version_compare($floor, $target, '<')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The Node front-end hops that land before the SESAME swap, in run order:
     * the Node pin, Mix to Vite, Vite major, Tailwind, TypeScript.
     *
     * @return list<string>
     */
    private function frontEndHopIds(Project $project, ?string $laravel): array
    {
        $ids = [];
        if ($this->needsNodePin($project)) {
            $ids[] = HopRegistry::NODE_PIN_ID;
        }
        $mix = $this->needsMixToVite($project, $laravel);
        if ($mix) {
            $ids[] = HopRegistry::MIX_TO_VITE_ID;
        }
        if (!$mix && $this->needsViteMajor($project)) {
            $ids[] = HopRegistry::VITE_MAJOR_ID;
        }
        if ($this->needsTailwind($project)) {
            $ids[] = HopRegistry::TAILWIND_ID;
        }
        if ($this->needsTypescript($project)) {
            $ids[] = HopRegistry::TYPESCRIPT_MAJOR_ID;
        }

        return $ids;
    }

    /** True when the caller pinned at least one starting or target version. */
    private function targetsBound(PlanOptions $options): bool
    {
        return $options->fromPhp !== null
            || $options->toPhp !== null
            || $options->fromLaravel !== null
            || $options->toLaravel !== null
            || $options->toPhpunit !== null;
    }

    /** The app has a package.json without an engines.node floor at or above the pin target. */
    private function needsNodePin(Project $project): bool
    {
        if (!$project->hasPackageJson) {
            return false;
        }

        return $project->nodeMajor === null || version_compare($project->nodeMajor, $this->registry->nodePinTarget(), '<');
    }

    private function newestPhpunitForPhp(string $php): string
    {
        $chain = $this->registry->phpunitChain();
        $phpunitPhp = $this->registry->phpunitPhp();
        $newest = $chain[0];
        foreach ($chain as $version) {
            if (version_compare($php, $phpunitPhp[$version], '>=')) {
                $newest = $version;
            }
        }

        return $newest;
    }
}
