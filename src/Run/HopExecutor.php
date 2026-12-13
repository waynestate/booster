<?php

declare(strict_types=1);

namespace Waynestate\Booster\Run;

use Composer\Semver\Semver;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Waynestate\Booster\Hop\EngineId;
use Waynestate\Booster\Hop\Hop;
use Waynestate\Booster\Hop\HopKind;
use Waynestate\Booster\Hop\HopRegistry;
use Waynestate\Booster\Hop\TrustProxiesRewriter;
use Waynestate\Booster\Node\MixBuild;
use Waynestate\Booster\Node\MixFile;
use Waynestate\Booster\Plan\PackageFetcher;
use Waynestate\Booster\Plan\Plan;
use Waynestate\Booster\Plan\PlanStep;
use Waynestate\Booster\Prepass\NewByReferenceFixer;
use Waynestate\Booster\Prepass\PrepassResult;
use Waynestate\Booster\Project\AppType;
use Waynestate\Booster\Refresh\HopDataRefresher;
use Waynestate\Booster\Replay\ReplayFile;
use Waynestate\Booster\Replay\ReplayGate;
use Waynestate\Booster\Replay\ReplayOutcome;
use Waynestate\Booster\Replay\ReplayRunner;
use Waynestate\Booster\Replay\ReplaySuggestion;
use Waynestate\Booster\Report\TextWriter;
use Waynestate\Booster\Run\Strangler\StranglerParts;
use Waynestate\Booster\Run\Strangler\StranglerStep;
use Waynestate\Booster\Run\Strangler\UnwiredStranglerParts;
use Waynestate\Booster\Scan\BehaviourScan;
use Waynestate\Booster\Scan\ComposerAuditScan;
use Waynestate\Booster\Scan\DynamicPropertiesScan;
use Waynestate\Booster\Scan\RemovalsScan;
use Waynestate\Booster\ToolError;

/**
 * Walks a plan. For each step: preview with Rector, ask or stop when the diff
 * is over the review threshold (or the --max-changes hard limit), apply, move
 * the CAS config and model traits on the SESAME hop, run the WayneUI
 * migration on the WayneUI hop, edit composer.json, then run the gate before
 * the next step. It edits the working copy only: no commits, no branches, no
 * pushes.
 */
final class HopExecutor
{
    /**
     * The gate for an app with no tests of its own: every PHP file outside
     * vendor/ and node_modules/ must still parse on the target PHP. It proves
     * the code loads, not that it works.
     */
    public const SYNTAX_CHECK_COMMAND = "find . -name '*.php' -not -path './vendor/*' -not -path './node_modules/*' -print0 | xargs -0 -r -n1 php -l > /dev/null";

    /** What a front-end hop reports once npm install has brought the lock up to its pins. */
    /** Temporary advisory unblocks one gate call may add (one package and one constraint each). */
    private const MAX_UNBLOCKS = 5;

    /** Lines of Composer's advisory list kept after the cause; the rest is a rerun away. */
    private const ADVISORY_LINES_KEPT = 5;

    private const NPM_LOCK_SYNCED = 'npm install ran in the Node container: package-lock.json and node_modules now match the pins.';

    public function __construct(
        private readonly RectorRunner $rector,
        private readonly ComposerEditor $composer,
        private readonly TargetImageRunner $gate,
        private readonly ProcessRunner $processes,
        private readonly ?NodeRunner $node = null,
        private readonly ?HopRegistry $registry = null,
        private readonly ?ProctorRunner $proctor = null,
        private readonly CasMigration $casMigration = new CasMigration(),
        private readonly WayneUiMigration $wayneUiMigration = new WayneUiMigration(),
        private readonly TrustProxiesRewriter $trustProxies = new TrustProxiesRewriter(),
        private readonly ?ReplayRunner $replayRunner = null,
        private readonly VendoredMigration $vendoredMigration = new VendoredMigration(),
        private readonly StrictSession $strictSession = new StrictSession(),
        /**
         * The framework engines by EngineId value. EngineId::Vendored falls
         * back to $vendoredMigration when the map has no entry for it.
         *
         * @var array<string, FrameworkEngine>
         */
        private readonly array $frameworkEngines = [],
        /** The other lanes' strangler parts (Step 0, the mount, the units and movers, the route table); null runs every strangler part as unwired. */
        private readonly ?StranglerParts $stranglerParts = null,
        /**
         * Packagist, for the raise a PHP hop may try when its gate fails
         * inside a dependency (DependencyRaise). Null turns the raise off
         * (--no-package-check, and the tests that do not ask for it).
         */
        private readonly ?PackageFetcher $packages = null,
    ) {}

    /** The replay runner and transcript folder this run recorded with, so a strangler gate can rebuild the gate on the rewritten request file. */
    private ?ReplayRunner $replayRunnerUsed = null;

    private ?string $replayOutDir = null;

    /** The transcript of the last replay that failed in runGate, so a raise can trace the answer's error. */
    private ?string $failedReplayTranscript = null;

    /** The replay gate for this run, once its baseline is recorded (--replay). */
    private ?ReplayGate $replayGate = null;

    /**
     * The step number of the plan's vendored-to-composer hop. The replay
     * waits for it: until the hand copies leave, the app may load a 2012
     * library that crashes on the new PHP (Doctrine 2.2's class loader did,
     * on a real app), and that is the very thing the hop fixes.
     */
    private ?int $replayFrom = null;

    /**
     * The hop that stopped the last run at its gate, when this plan has it
     * again: its step re-gates instead of skipping when it has nothing to
     * edit (see StoppedHop).
     */
    private ?string $stoppedHop = null;

    private ?RemovalsScan $removals = null;

    private ?BehaviourScan $behaviour = null;

    private ?ComposerAuditScan $composerAudit = null;

    /**
     * The locked package versions read before the first step, so the package
     * rows on the last step compare against the lock the app started with,
     * not one an earlier step already bumped past the row's major.
     *
     * @var array<string, string>
     */
    private array $startingLockedVersions = [];

    /**
     * Untracked paths the app held before the run, so undo hints name only
     * this run's creations.
     *
     * @var list<string>
     */
    private array $startingUntracked = [];

    /**
     * Whether the tree had uncommitted changes when the run started, before
     * the baseline: an app that tracks its logs or its vendor/ gets them
     * rewritten by its own tests, and the strangler's clean-tree stop sign is
     * about the tree the person handed over (attendance, 2026-11-20).
     */
    private bool $startedDirty = false;

    /**
     * True once the run has said which nested vendored directories Rector
     * left alone, so the note goes out once per run, not once per hop.
     */
    private bool $reportedVendored = false;

    /**
     * True once a Rector hop actually ran, so the run report records the
     * rector/rector version only when Rector did the work.
     */
    private bool $ranRector = false;

    private function registry(): HopRegistry
    {
        return $this->registry ?? new HopRegistry();
    }

    private ?NewByReferenceFixer $fixer = null;

    private function fixer(): NewByReferenceFixer
    {
        return $this->fixer ??= new NewByReferenceFixer();
    }

    private function removalsScanner(): RemovalsScan
    {
        return $this->removals ??= new RemovalsScan();
    }

    private function behaviourScanner(): BehaviourScan
    {
        return $this->behaviour ??= new BehaviourScan();
    }

    /**
     * The advisory audit of the app's packages, built on this run's process
     * seam so tests can feed it a canned report.
     */
    private function composerAuditScanner(): ComposerAuditScan
    {
        return $this->composerAudit ??= new ComposerAuditScan($this->processes);
    }

    public function execute(Plan $plan, RunOptions $options): RunReport
    {
        $this->reportedVendored = false;
        $this->ranRector = false;
        $path = realpath($plan->project->path);
        if ($path === false) {
            throw new ToolError(sprintf('Path "%s" does not exist.', $plan->project->path));
        }
        if (!$options->dryRun && !$options->allowDirty) {
            $this->assertCleanGitTree($path);
        }
        // Files the user already held untracked, so the undo hint never tells
        // them to delete their own work. A checked clean tree holds none, and a
        // dry run creates nothing, so only an --allow-dirty real run needs the
        // status read.
        $this->startingUntracked = !$options->dryRun && $options->allowDirty ? $this->untrackedPaths($path) : [];
        $strangles = array_filter($plan->steps, static fn(PlanStep $s): bool => HopRegistry::stranglerFramework($s->hop->id) !== null) !== [];
        $this->startedDirty = $strangles && !$options->dryRun && $options->allowDirty && $this->workingCopyDirty($path);
        // The report names the --test-env variables by key only; the values may
        // hold credentials and must never reach a report or a log.
        $testEnvKeys = array_map(
            static fn(string $pair): string => substr($pair, 0, (int) strpos($pair, '=')),
            $options->testEnv,
        );
        // composer.lock as it was before any hop, so the run can tell whether
        // the upgrade moved the production packages and what the next deploy
        // needs (CitadelDeployScript).
        $lockBefore = $options->dryRun || !is_file($path . '/composer.lock') ? null : (string) file_get_contents($path . '/composer.lock');
        // The locked versions before any hop, for the package rows above.
        $this->startingLockedVersions = BehaviourScan::lockedVersions($path);

        // The total on the closing progress line counts from here, so the
        // baseline (and the first build of a gate image) is in it.
        $started = microtime(true);
        $baseline = $this->runBaseline($plan, $path, $options);
        if ($baseline->failed() && !$options->allowFailingBaseline) {
            // The suite is red (or never ran) before Booster touches anything, so a later red
            // gate would be unprovable. Stop before the first hop and say so plainly.
            $reason = $baseline->status === BaselineResult::INSTALL_FAILED
                ? $baseline->advice ?? sprintf('composer install failed (exit %d) before the gate ran. Fix the app\'s composer.json and composer.lock, or pass --allow-failing-baseline.', $baseline->exitCode ?? -1)
                : $this->baselineFailureReason($baseline);
            $results = [];
            foreach ($plan->steps as $step) {
                $results[] = new StepResult($step->number, $step->hop->id, StepResult::NOT_RUN, [], [
                    'Not run because the baseline failed: ' . $reason,
                ]);
            }

            return new RunReport($plan, $options->dryRun, $baseline, $results, testEnvKeys: $testEnvKeys);
        }

        // A rerun after a hop stopped at its gate: that hop's edits are in
        // place (the person fixed the cause and committed), so the plan either
        // left it out or will find nothing to edit. Either way its gate was
        // never green, so it runs again here, or in its own step, and the run
        // carries on from there. Neither redone nor skipped.
        $this->stoppedHop = null;
        $regate = null;
        $stopped = $options->dryRun || $options->skipGate ? null : StoppedHop::read($path);
        if ($stopped !== null) {
            if (self::planHasHop($plan, $stopped->hopId)) {
                $this->stoppedHop = $stopped->hopId;
            } else {
                $regateStarted = microtime(true);
                $regate = $this->regateBeforeFirstStep($stopped, $path, $baseline);
                if ($options->progress !== null) {
                    ($options->progress)(sprintf('re-gate %s: %s, %d s', $stopped->hopId, $regate->passed ? 'passed' : 'failed', (int) floor(microtime(true) - $regateStarted)));
                }
                if (!$regate->passed) {
                    $results = [];
                    foreach ($plan->steps as $step) {
                        $results[] = new StepResult($step->number, $step->hop->id, StepResult::NOT_RUN, [], [sprintf(
                            'Not run because %s, the hop that stopped the last run, still fails its gate (see Re-gate above).',
                            $stopped->hopId,
                        )]);
                    }

                    return new RunReport($plan, $options->dryRun, $baseline, $results, testEnvKeys: $testEnvKeys, regate: $regate);
                }
            }
        }

        // With --replay, record how the app answers now, before the first hop
        // changes anything. A baseline that cannot be recorded stops the run
        // the way a red test baseline does: nothing could be proven later.
        $replay = $this->recordReplay($plan, $path, $options);
        $this->replayFrom = null;
        foreach ($plan->steps as $step) {
            if ($step->hop->id === HopRegistry::VENDORED_TO_COMPOSER_ID) {
                $this->replayFrom = $step->number;
                break;
            }
        }
        if ($replay !== null && $replay->failed()) {
            $results = [];
            foreach ($plan->steps as $step) {
                $results[] = new StepResult($step->number, $step->hop->id, StepResult::NOT_RUN, [], [
                    'Not run because the replay baseline could not be recorded (see Replay above).',
                ]);
            }

            return new RunReport($plan, $options->dryRun, $baseline, $results, testEnvKeys: $testEnvKeys, replay: $replay, regate: $regate);
        }
        // A gate that only parses the code (or only runs Laravel's stock
        // examples) proves little, so a run without --replay names the
        // characterization answers it could be recording instead. Advisory.
        $replaySuggestion = ReplaySuggestion::for($plan, $baseline, $path, $options->replay !== null, $options->skipGate);

        $results = [];
        // Measure the app against the CREED policy on the PHP it is on now, so
        // the final gate can tell pre-existing findings from ones the upgrade
        // introduces.
        $proctorBaseline = $this->runProctorBaseline($plan, $path, $options);
        // One line per hop to whoever passed a progress callback, so a long run
        // shows which hop it is in without touching the report on stdout.
        $progress = $options->progress;
        foreach ($plan->steps as $step) {
            $hopStarted = microtime(true);
            $result = $this->runStep($step, $path, $plan, $options, $baseline);
            // A strangler keeps its own failed units in its ledger, so it never re-gates this way.
            if ($this->stoppedHop === $step->hop->id && $result->status === StepResult::NOTHING_TO_DO && $step->hop->kind !== HopKind::Strangler) {
                // The stopped hop is back with nothing left to edit: its own
                // edits are what it would make. Its gate runs instead of the skip.
                $result = $this->regateStep($step, $path, $options, $baseline, $result);
            }
            $results[] = $result;
            if ($progress !== null) {
                $files = count($result->files);
                $progress(sprintf(
                    'hop %d/%d %s: %s, %d file%s, %d s',
                    $step->number,
                    count($plan->steps),
                    $result->hopId,
                    $result->status,
                    $files,
                    $files === 1 ? '' : 's',
                    (int) floor(microtime(true) - $hopStarted),
                ));
            }
            if ($result->failed()) {
                // Later steps assume this one worked, so they are not attempted.
                foreach ($plan->steps as $later) {
                    if ($later->number > $step->number) {
                        $results[] = new StepResult($later->number, $later->hop->id, StepResult::NOT_RUN, [], ['Not run because step ' . $step->number . ' did not finish.']);
                    }
                }
                break;
            }
        }
        if ($progress !== null) {
            $ran = 0;
            $stopped = 0;
            foreach ($results as $result) {
                if ($result->status !== StepResult::NOT_RUN) {
                    $ran++;
                }
                if ($result->failed()) {
                    $stopped = 1;
                }
            }
            $progress(sprintf(
                'run finished: %d of %d hops run, %d stopped, total %d s',
                $ran,
                count($plan->steps),
                $stopped,
                (int) floor(microtime(true) - $started),
            ));
        }

        $proctor = $this->runProctorGate($plan, $path, $options, $results);
        // With steps the final gate reads against the pre-upgrade baseline; with
        // no steps there is nothing to compare, so the single result stands alone.
        $comparison = $proctor === null || $plan->steps === [] ? null : ProctorComparison::compare($proctorBaseline, $proctor);
        // A run that stops before the final target (an EOL stop, --until or
        // --only) cannot prove the app at that target, so the PROCTOR gate
        // reports instead of blocking.
        $advisory = $options->proctorAdvisory || $plan->stopsEarly;
        // When the upgrade moved the production packages, say what the next
        // deploy needs, and on a Citadel app with no release script write the
        // once-only install script. A dry run changes no lock, so it says
        // nothing here.
        $deploy = $options->dryRun
            ? new DeployScriptResult(null, [])
            : (new CitadelDeployScript())->decide($path, $lockBefore, (new \DateTimeImmutable('now'))->format('YmdHi'));

        $floor = $this->raisedFloor($plan, $path, $options, $results);

        return new RunReport($plan, $options->dryRun, $baseline, $results, $proctor, $advisory, $comparison, testEnvKeys: $testEnvKeys, deployScript: $deploy->script, deployNotes: $deploy->lines, floorNotes: $this->floorFollowUps($plan, $path, $options, $results), parityHint: $floor === null ? null : FloorFollowUps::parityHint($path, $floor), replay: $replay, rectorVersion: $this->ranRector ? $this->rector->installedVersion() : null, replaySuggestion: $replaySuggestion, regate: $regate);
    }

    /** Whether the plan has a step for $hopId. */
    private static function planHasHop(Plan $plan, string $hopId): bool
    {
        foreach ($plan->steps as $step) {
            if ($step->hop->id === $hopId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a hop's gate builds the front end (npm ci, npm run build), so
     * re-gating it builds too.
     */
    private function hopBuildsFrontEnd(Hop $hop, string $path): bool
    {
        return $hop->buildGate || ($hop->pinNode && $this->pinBuildSkipReason($hop, $path) === null);
    }

    /**
     * Why the Node pin hop cannot build the app's front end on the pinned
     * Node, or null when it can: package.json has a build script, a lock
     * npm ci can install from, and there is a Node runner to run it in.
     */
    private function pinBuildSkipReason(Hop $hop, string $path): ?string
    {
        $packageFile = $path . '/package.json';
        $package = is_file($packageFile) ? json_decode((string) file_get_contents($packageFile), true) : null;
        $scripts = is_array($package) ? ($package['scripts'] ?? null) : null;
        if (!is_array($scripts) || !array_key_exists('build', $scripts)) {
            return 'No build script in package.json, so the front-end build was not checked.';
        }
        if (!is_file($path . '/package-lock.json') && !is_file($path . '/npm-shrinkwrap.json')) {
            return sprintf('package.json has a build script but no package-lock.json, so the front-end build was not checked (npm ci needs the lock). Build it by hand on Node %s with your package manager.', $hop->to);
        }
        if ($this->node === null) {
            return 'No Node runner is configured, so the front-end build was not checked.';
        }

        return null;
    }

    /**
     * The re-gate for a stopped hop that left the plan. The baseline already
     * ran the tests on the PHP the app is on now, which is where the stopped
     * hop landed, so that part is done; a hop whose gate builds the front end
     * builds it again here, because the baseline never builds.
     */
    private function regateBeforeFirstStep(StoppedHop $stopped, string $path, BaselineResult $baseline): RegateResult
    {
        $hop = $this->registry()->has($stopped->hopId) ? $this->registry()->get($stopped->hopId) : null;
        $lines = [sprintf(
            '%s stopped at its gate in the last run (booster-hop.json), and its edits are in place, so it is not in this plan. Its gate ran again before step 1.',
            $stopped->hopId,
        )];
        if ($hop !== null && $this->hopBuildsFrontEnd($hop, $path)) {
            $failure = $this->runBuildGate($path);
            if ($failure !== null) {
                return new RegateResult($stopped->hopId, false, [...$lines, ...self::withoutUndo($failure), 'Fix the build, commit, then run again.']);
            }
            $lines[] = 'Build gate passed: npm ci and npm run build are green in the Node container.';
        }
        if ($baseline->status === BaselineResult::PASSED) {
            $lines[] = sprintf('The baseline on PHP %s ran the tests again for it.', $baseline->php ?? '?');
        }

        return new RegateResult($stopped->hopId, true, $lines);
    }

    /**
     * The re-gate for a stopped hop that is back in the plan with nothing to
     * edit: its build gate when it has one, then its test gate on the hop's
     * PHP, against the lock as the person committed it (no composer update).
     * Green keeps "nothing to do" (the hop edited nothing this time); red
     * fails the step like any red gate.
     */
    private function regateStep(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, StepResult $skipped): StepResult
    {
        $lines = ['Re-gate: this hop stopped at its gate in the last run (booster-hop.json), and its edits are already in place, so its gate ran again instead of being skipped.'];
        $kept = array_values(array_filter($skipped->messages, static fn(string $m): bool => !str_starts_with($m, 'Nothing to do')));
        if ($this->hopBuildsFrontEnd($step->hop, $path)) {
            $failure = $this->runBuildGate($path);
            if ($failure !== null) {
                return new StepResult($step->number, $step->hop->id, StepResult::GATE_FAILED, [], [...$lines, ...self::withoutUndo($failure), ...$kept]);
            }
            $lines[] = 'Build gate passed: npm ci and npm run build are green in the Node container.';
        }
        $gate = $this->runGate($step, $path, $options, $baseline, []);
        if (!$gate->passed) {
            return new StepResult($step->number, $step->hop->id, StepResult::GATE_FAILED, [], [...$lines, ...self::withoutUndo($gate->lines), ...$kept]);
        }

        return new StepResult($step->number, $step->hop->id, StepResult::NOTHING_TO_DO, [], [
            ...$lines,
            ...$gate->lines,
            $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind)),
            ...$kept,
        ], composerAudit: $skipped->composerAudit);
    }

    /**
     * Gate lines without the "Undo with:" hint: a re-gate changed nothing,
     * so there is nothing of this run's to undo.
     *
     * @param list<string> $lines
     *
     * @return list<string>
     */
    private static function withoutUndo(array $lines): array
    {
        return array_values(array_filter($lines, static fn(string $line): bool => !str_starts_with($line, 'Undo with:')));
    }

    /**
     * The floor this run raised the app to (major.minor), or null when it did
     * not rise: a real run reads the floor composer.json states now (a
     * stopped hop's edit stays, so it counts too); a dry run takes the last
     * PHP step it previewed.
     *
     * @param list<StepResult> $results
     */
    private function raisedFloor(Plan $plan, string $path, RunOptions $options, array $results): ?string
    {
        $floor = null;
        if ($options->dryRun) {
            $steps = [];
            foreach ($plan->steps as $step) {
                $steps[$step->number] = $step;
            }
            foreach ($results as $result) {
                $step = $steps[$result->step] ?? null;
                if ($step !== null && $step->hop->kind === HopKind::Php && $result->status === StepResult::PREVIEWED && $step->phpAfter !== null) {
                    $floor = $step->phpAfter;
                }
            }
        } else {
            $floor = FloorFollowUps::composerFloor($path);
        }
        $start = $plan->project->manifestPhp;
        if ($floor === null || ($start !== null && version_compare($floor, $start, '<='))) {
            return null;
        }

        return $floor;
    }

    /**
     * The Next lines for the places that still name a PHP below the floor
     * this run raised: the CI matrix and the deploy kit's images. Nothing
     * when the floor did not rise.
     *
     * @param list<StepResult> $results
     *
     * @return list<string>
     */
    private function floorFollowUps(Plan $plan, string $path, RunOptions $options, array $results): array
    {
        $floor = $this->raisedFloor($plan, $path, $options, $results);
        if ($floor === null) {
            return [];
        }

        return FloorFollowUps::find($path, $floor);
    }

    /**
     * The PROCTOR baseline: measure the app against the CREED policy on the
     * PHP it is on now, before the first hop, so the final gate can tell
     * pre-existing findings from ones the upgrade introduces. Skipped for dry
     * runs, when the gate is skipped, or when the plan has no steps, like the
     * final run. A tool error is recorded as a tripped baseline so the final
     * gate falls back to blocking on any failure and says why.
     */
    private function runProctorBaseline(Plan $plan, string $path, RunOptions $options): ?ProctorResult
    {
        if ($options->dryRun || $options->skipGate || $plan->steps === [] || $this->proctor === null) {
            return null;
        }
        $php = $this->startingPhp($plan);
        if ($php === null) {
            return null;
        }

        try {
            return $this->proctor->run($path, $php, $plan->policyOrigin, $plan->today);
        } catch (ToolError $e) {
            return new ProctorResult(ProctorResult::TRIPPED, 2, $php, [], $e->getMessage());
        }
    }

    /**
     * The PROCTOR gate: once every step finished without failing, measure the
     * app against the CREED policy on the final PHP. With no steps there is
     * nothing to upgrade, so it runs once on the app's current PHP and stands
     * on its own. Skipped for dry runs, when the gate is skipped, or when a
     * step left the run unfinished.
     *
     * @param list<StepResult> $results
     */
    private function runProctorGate(Plan $plan, string $path, RunOptions $options, array $results): ?ProctorResult
    {
        if ($options->dryRun || $options->skipGate || $this->proctor === null) {
            return null;
        }
        foreach ($results as $result) {
            if ($result->failed() || $result->status === StepResult::NOT_RUN) {
                return null;
            }
        }
        // With no steps there is nothing to land on, so the single check runs
        // on the app's current PHP; otherwise it lands where the last step did.
        $php = $plan->steps === [] ? $this->startingPhp($plan) : ($plan->targetPhp ?? $this->startingPhp($plan));
        if ($php === null) {
            return null;
        }

        return $this->proctor->run($path, $php, $plan->policyOrigin, $plan->today);
    }

    /**
     * Runs the app's own tests on the PHP the app is on now, before the first
     * hop, so a later red gate can be told apart from a suite that was already
     * red. Skipped (not run) for a dry run or when the gate is skipped.
     */
    private function runBaseline(Plan $plan, string $path, RunOptions $options): BaselineResult
    {
        $php = $this->startingPhp($plan);
        // The scan is cheap and must happen even when the baseline itself is
        // skipped, so a dry run still names a suite that proves nothing.
        $warning = StockTests::onlyStockExamples($path)
            ? "The app's tests are only Laravel's stock examples, so the gate cannot prove anything. See \"A smoke test for WSU apps\" in the README."
            : null;
        $kind = $this->gateKind($options, $path);
        if ($options->dryRun || $options->skipGate || $php === null) {
            return new BaselineResult(BaselineResult::SKIPPED, $php, null, [], $warning, $kind);
        }

        // A mounted app (mid-strangler) is gated as its strangler steps are: the root's own
        // suite is the Laravel half's, which the mount leaves pointing at routes now under /_laravel.
        $test = self::mounted($path) ? $this->strangledTestCommand($path, $options, $kind) : ($options->testCommand ?? $this->defaultTestCommand($path));
        // The baseline can take minutes before the first hop line (the first
        // run on a machine builds the gate image), so it gets its own lines.
        $started = microtime(true);
        if ($options->progress !== null) {
            ($options->progress)(sprintf('baseline: testing the app on PHP %s before any hop (the first run on a machine also builds the gate image, which takes a few minutes)', $php));
        }
        $result = $this->gate->run($path, $php, $test, $options->proctorCommand, $options->gateImage, [], $options->testEnv);
        $outcome = TargetImageRunner::gateOutcome($result);
        $status = match (true) {
            $outcome->successful() => BaselineResult::PASSED,
            $outcome->phase === GateOutcome::PHASE_INSTALL => BaselineResult::INSTALL_FAILED,
            default => BaselineResult::FAILED,
        };
        if ($options->progress !== null) {
            ($options->progress)(sprintf('baseline: %s, %d s', $status, (int) floor(microtime(true) - $started)));
        }
        $advice = $status === BaselineResult::INSTALL_FAILED ? $this->installAdvice($plan, $path, $php, $outcome->output) : null;

        return new BaselineResult($status, $php, $outcome->exitCode, $outcome->signIn === null ? $outcome->output : [$outcome->signIn, ...$outcome->output], $warning, $kind, $advice);
    }

    /**
     * What to run when the baseline's composer install failed on the PHP it
     * starts from, for the two causes Booster can name; null otherwise, so
     * the report keeps its general advice. Both show up as Composer's "your
     * php version ... does not satisfy" lines.
     *
     * - composer.json already requires a newer PHP than --from-php. That is
     *   where a run stands after it stopped at a PHP hop's gate: the hop's
     *   composer.json edit stays, so a rerun from the old PHP can never
     *   install (found on a real app, 2026-11-09). The rerun starts from the
     *   PHP composer.json names, and that baseline checks the stopped hop.
     * - The lock holds packages whose own require.php leaves this PHP out.
     *
     * @param list<string> $output
     */
    private function installAdvice(Plan $plan, string $path, string $php, array $output): ?string
    {
        if (!str_contains(implode("\n", $output), 'your php version')) {
            return null;
        }
        $constraint = self::composerPhpConstraint($path);
        $detected = $plan->project->phpVersion;
        if ($constraint !== null && $detected !== null && version_compare($php, $detected, '<')) {
            try {
                $refused = !Semver::satisfies($php . '.99', $constraint);
            } catch (\UnexpectedValueException) {
                $refused = false;
            }
            if ($refused) {
                return sprintf(
                    'composer.json already requires php %s, which PHP %s does not meet, so the app is past %s (a run that stopped at a hop leaves that hop\'s composer.json edit in place). Run again without --from-php=%s: Booster then starts from PHP %s%s, and the baseline on %s checks the stopped hop\'s work.',
                    $constraint,
                    $php,
                    $php,
                    $php,
                    $detected,
                    $detected === $plan->project->manifestPhp ? ', as composer.json says' : '',
                    $detected,
                );
            }
        }
        $refusing = LockRefusals::find($path, $php, false);
        if ($refusing !== []) {
            return sprintf(
                'The lock holds packages that do not install on PHP %s: %s. Run composer update -W %s on PHP %s, commit composer.lock, then run again.',
                $php,
                LockRefusals::describe($refusing),
                implode(' ', array_keys($refusing)),
                $php,
            );
        }

        return null;
    }

    /** composer.json's require.php, or null when the app names none. */
    private static function composerPhpConstraint(string $path): ?string
    {
        $file = rtrim($path, '/\\') . '/composer.json';
        $raw = is_file($file) ? file_get_contents($file) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        $constraint = is_array($data) ? ($data['require']['php'] ?? null) : null;

        return is_string($constraint) && $constraint !== '' ? $constraint : null;
    }

    /**
     * The PHP the planner starts from: the first step's starting version, or the
     * manifest's when the plan has no steps.
     */
    private function startingPhp(Plan $plan): ?string
    {
        if ($plan->steps === []) {
            return $plan->project->phpVersion;
        }

        return $plan->steps[0]->phpBefore ?? $plan->project->phpVersion;
    }

    /**
     * Runs one step. For PHP hops it first lists what the language removes
     * between the hop's two versions, and for PHP and Laravel hops (plus the
     * plan's last step) the curated behaviour changes: advisories in the
     * step's messages, never a failure and never a reason to stop. When the
     * hop changed the app's composer files it then audits the packages the
     * app now declares, again advisory only: the audit never fails the step,
     * and a clean one says so in one line, as a skipped one does.
     */
    private function runStep(PlanStep $step, string $path, Plan $plan, RunOptions $options, BaselineResult $baseline): StepResult
    {
        // Scan first: the advisory must describe the app as it was before the hop rewrites it.
        $removals = $this->removalsLines($step, $path);
        $dynamic = $step->hop->kind === HopKind::Php && DynamicPropertiesScan::appliesTo($step->phpBefore, $step->phpAfter)
            ? (new TextWriter())->dynamicProperties((new DynamicPropertiesScan())->scan($path), true)
            : [];
        $behaviour = $this->behaviourLines($step, $path, $plan);
        // A dry run changes no file, so there is nothing to fingerprint and
        // nothing to audit afterwards.
        $composerBefore = $options->dryRun ? null : $this->composerFingerprint($path);
        $result = $this->runStepCore($step, $path, $plan, $options, $baseline);

        // After the hop: did it change what the app declares? Then audit the
        // packages, again advisory only. A clean audit attaches no report but
        // says "clean", so an audited hop never reads like a skipped one. A dry
        // run neither audits nor says it skipped.
        $audit = null;
        $skipAudit = false;
        $cleanAudit = false;
        if (!$options->dryRun) {
            if ($this->composerFingerprint($path) !== $composerBefore) {
                $audit = $this->composerAuditScanner()->scan($path);
                if ($audit->ok && !$audit->hasFindings()) {
                    $audit = null;
                    $cleanAudit = true;
                }
            } else {
                $skipAudit = true;
            }
        }

        $messages = [...$result->messages];
        if ($removals !== '') {
            array_unshift($messages, $removals);
        }
        // Rector has no safe fix for these, so they ride along as MANUAL
        // lines, file and line, scanned before the hop touched anything.
        $messages = [...$messages, ...$dynamic];
        if ($behaviour !== '') {
            $messages[] = $behaviour;
        }
        if ($skipAudit) {
            $messages[] = 'Composer audit: skipped (this hop changed no composer file).';
        }
        if ($cleanAudit) {
            $messages[] = 'Composer audit: clean (no advisories, no abandoned packages).';
        }

        return new StepResult($step->number, $step->hop->id, $result->status, $result->files, $messages, $result->incomplete, $result->prepass, $result->rules, $audit, $result->strangler);
    }

    /**
     * The advisory removals block for a PHP hop, or '' when the hop is not a
     * PHP hop or the app has no uses of removed functions or constructs.
     */
    private function removalsLines(PlanStep $step, string $path): string
    {
        if ($step->hop->kind !== HopKind::Php || $step->phpBefore === null || $step->phpAfter === null) {
            return '';
        }
        $result = $this->removalsScanner()->scan($path, $step->phpBefore, $step->phpAfter);
        if ($result->total === 0) {
            return '';
        }

        return implode("\n", (new TextWriter())->removals($result));
    }

    /**
     * The advisory behaviour-changes block for a PHP or Laravel hop, and for
     * the plan's last step where the package rows land, or '' when nothing
     * curated applies or the app touches none of it.
     */
    private function behaviourLines(PlanStep $step, string $path, Plan $plan): string
    {
        $isLast = $step->number === count($plan->steps);
        if ($step->hop->kind !== HopKind::Php && $step->hop->kind !== HopKind::Laravel && !$isLast) {
            return '';
        }
        $result = $this->behaviourScanner()->scan($path, $step->hop->id, BehaviourScan::composerRequire($path), $this->startingLockedVersions);
        if (!$isLast) {
            $result = $result->withoutPackages();
        }
        if ($result->entries === []) {
            return '';
        }

        return implode("\n", (new TextWriter())->behaviour($result));
    }

    private function runStepCore(PlanStep $step, string $path, Plan $plan, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        if ($hop->isManual()) {
            return new StepResult($step->number, $hop->id, StepResult::MANUAL, [], ['Follow the playbook; Booster has no automatic change for this hop.', ...$hop->notes]);
        }

        try {
            if ($hop->kind === HopKind::Node) {
                return match ($hop->id) {
                    HopRegistry::MIX_TO_VITE_ID => $this->runMixHop($step, $path, $plan, $options, $baseline),
                    HopRegistry::VITE_MAJOR_ID => $this->runViteMajorHop($step, $path, $options, $baseline),
                    HopRegistry::TAILWIND_ID => $this->runTailwindHop($step, $path, $options, $baseline),
                    HopRegistry::INERTIA_3_ID => $this->runInertiaHop($step, $path, $options, $baseline),
                    HopRegistry::TYPESCRIPT_MAJOR_ID => $this->runTypescriptMajorHop($step, $path, $options, $baseline),
                    HopRegistry::VUE_COMPAT_CODEMOD_ID => $this->runVueCompatCodemodHop($step, $path, $options),
                    default => $this->runNodeHop($step, $path, $options, $baseline),
                };
            }

            if ($hop->kind === HopKind::WayneUi) {
                return $this->runWayneUiHop($step, $path, $options, $baseline);
            }

            if ($hop->kind === HopKind::Framework) {
                return $this->runFrameworkHop($step, $path, $options, $baseline);
            }

            if ($hop->kind === HopKind::Session) {
                return $this->runSessionHop($step, $path, $options, $baseline);
            }

            if ($hop->kind === HopKind::Strangler) {
                return $this->runStranglerHop($step, $path, $plan, $options, $baseline);
            }

            // PHP hops get the new-by-reference pre-pass first: modern PHP refuses to compile
            // "$a = &new Foo();", so without the rewrite Rector never gets a parse tree and the
            // hop stops with nothing changed. The rewrite lands on the working copy, and a dry
            // run puts every original byte back.
            $prepass = $hop->kind === HopKind::Php ? $this->fixer()->fixTree($path, true) : null;
            $keepPrepass = false;
            try {
                $phpunitTarget = $hop->kind === HopKind::Phpunit ? $hop->to : null;
                $this->ranRector = true;
                $preview = $this->rector->run($hop, $path, true, $step->phpAfter ?? '', $step->laravelAfter, $phpunitTarget, $options->memoryLimit);
                [$stopErrors, $notes] = self::splitRepairedNotes($preview->errors);
                // Say once per run which nested vendored libraries Rector left alone.
                $this->noteVendoredDirs($preview, $notes);
                // Name the files Rector ran without. Not once per run: every hop
                // skipped them, so every step says so.
                $this->noteExcludedFiles($preview, $notes);
                if ($stopErrors !== []) {
                    if ($options->dryRun && $hop->kind === HopKind::Laravel && self::staleVendorErrors($stopErrors)) {
                        // The app's vendor/ still holds an older Laravel, so Rector cannot see the
                        // classes this hop's rules work on. Name that and point at the earlier hops
                        // instead of a wall of "class not found" errors; a real run must still stop.
                        // $prepass is null here: only PHP hops get the pre-pass.
                        return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [...self::prepassFiles($prepass), ...$preview->files], [sprintf(
                            "Can't preview %s yet: the app's vendor/ is from an older Laravel, so Rector cannot see the classes this hop uses. Apply the earlier Laravel hops (and composer update), then dry-run again.",
                            $hop->id,
                        ), ...$notes], true, []);
                    }

                    return new StepResult($step->number, $hop->id, StepResult::ERROR, [...self::prepassFiles($prepass), ...$preview->files], ['Rector reported errors; nothing was changed.', ...self::refusals($stopErrors), ...$notes], false, $prepass?->files() ?? []);
                }
                $wanted = $preview->changedCount() + ($prepass?->changedCount() ?? 0);
                // The per-rule breakdown only makes sense for the hops whose changes are all Rector's.
                $rules = $hop->kind === HopKind::Php || $hop->kind === HopKind::Phpunit ? $preview->rules() : [];
                // A --max-changes of 0 lifts the limit entirely; only a positive number caps.
                $overExplicitCap = $options->maxChanges !== null && $options->maxChanges > 0 && $wanted > $options->maxChanges;
                $overThreshold = $options->maxChanges === null && $wanted > $options->reviewThreshold;
                if (!$options->dryRun && $overExplicitCap) {
                    return new StepResult($step->number, $hop->id, StepResult::CAPPED, [...self::prepassFiles($prepass), ...$preview->files], [sprintf(
                        'This hop wants to change %d files and --max-changes is %d. Nothing was changed.',
                        $wanted,
                        $options->maxChanges,
                    ), ...$notes], false, $prepass?->files() ?? [], $rules);
                }
                if (!$options->dryRun && $overThreshold) {
                    $summary = self::summaryLines($prepass, $preview);
                    $apply = $options->confirm !== null && ($options->confirm)($wanted, $summary);
                    if (!$apply) {
                        // When the prompt already showed the summary, do not print it twice.
                        return new StepResult($step->number, $hop->id, StepResult::CAPPED, [...self::prepassFiles($prepass), ...$preview->files], [sprintf(
                            'This hop wants to change %d files, over the review threshold of %d. Nothing was changed. Read the per-rule summary, then run again with --max-changes=%d to apply it, or --max-changes=0 for no limit.',
                            $wanted,
                            $options->reviewThreshold,
                            $wanted,
                        ), ...($options->confirm === null ? $summary : []), ...$notes], false, $prepass?->files() ?? [], $rules);
                    }
                }
                if ($options->dryRun) {
                    // A Laravel hop previews through the app's own autoloader; without vendor/ Rector
                    // cannot see the app's classes, so the diff is a lower bound, not the whole change.
                    $incomplete = $hop->kind === HopKind::Laravel && !is_file($path . '/vendor/autoload.php');
                    $migration = $hop->kind === HopKind::Sesame ? $this->casMigration->migrate($path, true) : null;
                    $proxies = $hop->id === HopRegistry::laravelHopId('8', '9') ? $this->trustProxies->rewrite($path, true) : null;
                    [$inertiaChanges, $inertiaFiles] = $this->inertiaChangesFor($hop, $step, $plan, true);
                    $files = [...self::prepassFiles($prepass), ...$preview->files, ...($migration->files ?? []), ...($proxies->files ?? []), ...$inertiaFiles];
                    $threshold = $overThreshold ? [sprintf(
                        'Over the review threshold: this hop changes %d files (threshold %d). Read the per-rule summary below.',
                        $wanted,
                        $options->reviewThreshold,
                    ), ...self::summaryLines($prepass, $preview)] : [];
                    // A real run's gate refreshes the lock for these hops; say so now.
                    $update = $this->lockUpdatePackages($step, $path);
                    $wouldRun = $update === [] ? [] : ['would run: ' . self::lockCommand($update)];
                    if ($incomplete) {
                        $messages = [...$threshold, ...$wouldRun, sprintf('Preview incomplete: %s needs the app\'s vendor/ to recognize Laravel classes, and it is missing. Run composer install in the app, then dry-run again.', $hop->id), ...$inertiaChanges, ...$hop->notes, ...$notes];
                    } elseif ($files === []) {
                        // With no edits the hop's notes would read like findings in the app, so
                        // they get their own label line before the first note.
                        $general = $hop->notes === [] ? [] : ['General notes for this step (nothing found in your app, just good to know):'];
                        $messages = [...$threshold, ...$wouldRun, 'No edits needed for this step (dry run).', ...($migration->manual ?? []), ...($proxies->manual ?? []), ...$general, ...$hop->notes, ...$notes];
                    } else {
                        $messages = [...$threshold, ...$wouldRun, ...($migration->changes ?? []), ...($proxies->changes ?? []), ...$inertiaChanges, ...($migration->manual ?? []), ...($proxies->manual ?? []), ...$hop->notes, ...$notes];
                    }

                    return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, $files, $messages, $incomplete, $prepass?->files() ?? [], $rules);
                }

                $keepPrepass = true;
                $applied = $this->rector->run($hop, $path, false, $step->phpAfter ?? '', $step->laravelAfter, $phpunitTarget, $options->memoryLimit);
                $messages = $this->composer->apply($hop, $path);
                [$appliedErrors, $appliedNotes] = self::splitRepairedNotes($applied->errors);
                foreach ($appliedNotes as $note) {
                    if (!in_array($note, $notes, true)) {
                        $notes[] = $note;
                    }
                }
                if ($appliedErrors !== []) {
                    return new StepResult($step->number, $hop->id, StepResult::ERROR, [...self::prepassFiles($prepass), ...$applied->files], ['Rector reported errors while applying.', ...self::refusals($appliedErrors), ...$notes], false, $prepass?->files() ?? []);
                }
                if ($hop->kind === HopKind::Laravel || $hop->kind === HopKind::Sesame) {
                    // Rector rewrites code but does not tidy imports, so a rename
                    // leaves a dead `use` behind. Clean the files this hop changed.
                    $importsRemoved = 0;
                    $importFiles = 0;
                    foreach ($applied->files as $entry) {
                        $file = $entry['file'];
                        if (!str_ends_with($file, '.php')) {
                            continue;
                        }
                        $absolute = str_starts_with($file, '/') || preg_match('#^[A-Za-z]:/#', $file) === 1 ? $file : $path . '/' . $file;
                        $removed = UnusedImports::cleanFile($absolute);
                        if ($removed > 0) {
                            $importsRemoved += $removed;
                            $importFiles++;
                        }
                    }
                    if ($importsRemoved > 0) {
                        $messages[] = sprintf(
                            'Removed %d unused import%s from %d file%s after the Rector pass.',
                            $importsRemoved,
                            $importsRemoved === 1 ? '' : 's',
                            $importFiles,
                            $importFiles === 1 ? '' : 's',
                        );
                    }
                }
                // The CAS config and model traits move only after Rector succeeded,
                // because they assume the class renames are in place.
                $migration = $hop->kind === HopKind::Sesame ? $this->casMigration->migrate($path, false) : null;
                $proxies = $hop->id === HopRegistry::laravelHopId('8', '9') ? $this->trustProxies->rewrite($path, false) : null;
                [$inertiaChanges, $inertiaFiles] = $this->inertiaChangesFor($hop, $step, $plan, false);
                $files = [...self::prepassFiles($prepass), ...$applied->files, ...($migration->files ?? []), ...($proxies->files ?? []), ...$inertiaFiles];
                // A lock that cannot install on the hop's PHP is work for the
                // gate even when no file changed.
                $lockRefuses = $hop->kind === HopKind::Php && $step->phpAfter !== null && LockRefusals::find($path, $step->phpAfter) !== [];
                if (($prepass?->changedCount() ?? 0) === 0 && $applied->changedCount() === 0 && $messages === [] && ($migration->changes ?? []) === [] && ($proxies->changes ?? []) === [] && $inertiaChanges === [] && !$lockRefuses) {
                    // Nothing changed, so there is nothing for the gate to prove; skip it.
                    return new StepResult($step->number, $hop->id, StepResult::NOTHING_TO_DO, [], [
                        'Nothing to do: Rector changed no files and composer.json already allows the target, so the gate was skipped.',
                        ...($migration->manual ?? []),
                        ...($proxies->manual ?? []),
                        ...$hop->notes,
                        ...$notes,
                    ]);
                }

                if (!$options->skipGate) {
                    // Read before the gate: once the lock is refreshed, the
                    // packages that refused the new PHP are gone from it.
                    $update = $this->lockUpdatePackages($step, $path);
                    $lockReason = $this->lockRefusalReason($step, $path);
                    $gate = $this->runGate($step, $path, $options, $baseline, $update);
                    $raised = [];
                    if (!$gate->passed && $hop->kind === HopKind::Php) {
                        [$gate, $raised] = $this->raiseWhenProven($step, $path, $options, $baseline, $gate);
                    }
                    if (!$gate->passed) {
                        $why = $lockReason === null ? [] : [sprintf('The gate ran %s because %s.', self::lockCommand($update), $lockReason)];

                        return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$messages, ...($migration->changes ?? []), ...($proxies->changes ?? []), ...$inertiaChanges, ...($migration->manual ?? []), ...($proxies->manual ?? []), ...$why, ...$gate->lines, ...$raised, ...$notes], false, $prepass?->files() ?? []);
                    }
                    $messages = [...$messages, ...$gate->lines, ...$raised];
                    $messages[] = $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind));
                    if ($update !== []) {
                        $messages[] = $lockReason === null
                            ? sprintf('The gate refreshed composer.lock (%s).', self::lockCommand($update))
                            : sprintf('The gate refreshed composer.lock (%s): %s.', self::lockCommand($update), $lockReason);
                    }
                    $unblocked = $this->composer->temporaryUnblocks($path);
                    $addedHere = array_filter($gate->lines, static fn(string $line): bool => str_contains($line, 'Booster added a temporary, scoped unblock')) !== [];
                    if ($unblocked !== [] && !$addedHere && $step->number === count($plan->steps) && !$plan->stopsEarly) {
                        // The final target, with an unblock an earlier step
                        // (or run) needed: try to move the lock off the
                        // blocked releases and drop the unblock, so a run
                        // that needed one on an old PHP still lands.
                        $cleared = $this->clearUnblocks($step, $path, $options, $baseline, $unblocked);
                        $messages = [...$messages, ...$cleared];
                        $unblocked = $this->composer->temporaryUnblocks($path);
                    }
                    if ($unblocked !== []) {
                        // The unblock is temporary by name: the final target
                        // ships without it, so the last step of the full plan
                        // fails until it is out of composer.json. A plan that
                        // stops early never reaches that target, so its last
                        // step only warns.
                        $finding = sprintf(
                            'composer.json still has Booster\'s temporary advisory unblock for %s (config.policy.advisories.ignore).',
                            implode(', ', $unblocked),
                        );
                        if ($step->number === count($plan->steps) && !$plan->stopsEarly) {
                            return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$messages, $finding . ' Remove it before release; Booster fails the final target while it is there.', ...($migration->changes ?? []), ...($proxies->changes ?? []), ...$inertiaChanges, ...($migration->manual ?? []), ...($proxies->manual ?? []), ...$notes], false, $prepass?->files() ?? []);
                        }
                        $messages[] = $finding;
                    }
                } else {
                    $messages[] = 'Gate skipped. Run the tests on PHP ' . ($step->phpAfter ?? '?') . ' before the next step.';
                }

                return new StepResult($step->number, $hop->id, StepResult::APPLIED, $files, [...$messages, ...($migration->changes ?? []), ...($proxies->changes ?? []), ...$inertiaChanges, ...($migration->manual ?? []), ...($proxies->manual ?? []), ...$hop->notes, ...$notes], false, $prepass?->files() ?? []);
            } finally {
                if ($prepass !== null && !$keepPrepass) {
                    $prepass->restore();
                }
            }
        } catch (ToolError $e) {
            return new StepResult($step->number, $hop->id, StepResult::ERROR, [], [$e->getMessage()]);
        }
    }

    /**
     * Pre-pass fixes as StepResult file entries, so they show in the per-step
     * file list and count as changed files.
     *
     * @return list<array{file: string, diff: string}>
     */
    private static function prepassFiles(?PrepassResult $prepass): array
    {
        if ($prepass === null) {
            return [];
        }

        return array_map(static fn(array $fix): array => [
            'file' => $fix['file'],
            'diff' => sprintf('pre-pass: %d new-by-reference rewrite%s', $fix['rewrites'], $fix['rewrites'] === 1 ? '' : 's'),
        ], $prepass->files());
    }

    /**
     * The per-rule summary for an over-threshold hop: the pre-pass total first
     * when it changed files, then one line per rule, biggest first with ties
     * broken by name. At most 15 rules are listed; the rest collapse into one
     * line, so a hop with hundreds of rules still fits on the screen.
     *
     * @return list<string>
     */
    private static function summaryLines(?PrepassResult $prepass, RectorResult $preview): array
    {
        $lines = [];
        $prepassCount = $prepass?->changedCount() ?? 0;
        if ($prepassCount > 0) {
            $lines[] = sprintf('  new-by-reference pre-pass: %d files', $prepassCount);
        }
        $items = [];
        foreach ($preview->rules() as $name => $count) {
            $items[] = [$count, $name];
        }
        usort($items, static fn(array $a, array $b): int => $b[0] <=> $a[0] ?: strcmp($a[1], $b[1]));
        $shown = 0;
        foreach ($items as [$count, $name]) {
            if ($shown === 15) {
                $lines[] = sprintf('  and %d more rules', count($items) - 15);

                break;
            }
            $lines[] = sprintf('  %s: %d files', $name, $count);
            $shown++;
        }

        return $lines;
    }

    /**
     * Turns Rector parse errors into named refusals: the file (and the line,
     * when the message carries one) is named, and the reader is told that a
     * person is needed. Every other error passes through untouched.
     *
     * @param list<string> $errors
     *
     * @return list<string>
     */
    private static function refusals(array $errors): array
    {
        $out = [];
        foreach ($errors as $error) {
            $out[] = self::refusal($error) ?? $error;
        }

        return $out;
    }

    /**
     * One refusal for a parse error Rector reports as "Syntax error ..." or
     * "Invalid numeric literal": Booster cannot repair those by tooling, so
     * the file needs a person.
     */
    private static function refusal(string $error): ?string
    {
        foreach (['Syntax error', 'Invalid numeric literal'] as $phrase) {
            $at = strpos($error, $phrase);
            if ($at === false) {
                continue;
            }
            $message = substr($error, $at);
            $file = $at >= 2 && substr($error, $at - 2, 2) === ': ' ? substr($error, 0, $at - 2) : null;
            $where = '';
            if ($file !== null) {
                $where = preg_match('/line (\d+)/i', $message, $m) === 1 ? $file . ' line ' . $m[1] : $file;
            }

            return ($where !== '' ? $where . ': ' : '') . '"' . $message . '" cannot be repaired by tooling, so Booster stops here and the file needs a person.';
        }

        return null;
    }

    /**
     * Splits Rector errors into the ones that must stop the run and the
     * informational notes (the UTF-8 repair note). A note never stops a run;
     * it is shown in the step's messages wherever the step ends.
     *
     * @param list<string> $errors
     *
     * @return array{0: list<string>, 1: list<string>} stopping errors, then notes
     */
    private static function splitRepairedNotes(array $errors): array
    {
        $stopping = [];
        $notes = [];
        foreach ($errors as $error) {
            if (str_starts_with($error, RectorResult::REPAIRED_UTF8_NOTE)) {
                $notes[] = $error;
            } else {
                $stopping[] = $error;
            }
        }

        return [$stopping, $notes];
    }

    /**
     * Appends the once-per-run note naming the nested vendored directories
     * Rector was told to leave alone, so the report says which ones were
     * skipped. It lands in $notes, so whichever way the step ends (previewed,
     * applied, or an error after the Rector run) the message goes out exactly
     * once per run.
     *
     * @param list<string> $notes
     */
    private function noteVendoredDirs(RectorResult $result, array &$notes): void
    {
        if ($result->skippedDirs === [] || $this->reportedVendored) {
            return;
        }
        $this->reportedVendored = true;
        $dirs = $result->skippedDirs;
        $notes[] = 'Left alone (vendored libraries, never rewritten): ' . implode(', ', array_slice($dirs, 0, 10)) . (count($dirs) > 10 ? ' and ' . (count($dirs) - 10) . ' more' : '') . '.';
    }

    /**
     * Appends one manual-work line per file Rector was run without (not valid
     * UTF-8, or a class it could not resolve). Unlike the vendored note this is
     * not once per run: every hop skipped the files, so every step names them.
     * At most 20 files are named; the rest collapse into one line.
     *
     * @param list<string> $notes
     */
    private function noteExcludedFiles(RectorResult $result, array &$notes): void
    {
        if ($result->excluded === []) {
            return;
        }
        $allUtf8 = true;
        foreach ($result->excluded as $entry) {
            if ($entry['reason'] !== 'not valid UTF-8') {
                $allUtf8 = false;

                break;
            }
        }
        foreach (array_slice($result->excluded, 0, 20) as $entry) {
            if ($entry['reason'] === 'not valid UTF-8') {
                $notes[] = 'MANUAL: ' . $entry['file'] . ' is not valid UTF-8, so Rector was run without it. Convert it to UTF-8, then upgrade it by hand.';

                continue;
            }
            $notes[] = 'MANUAL: ' . $entry['file'] . ': ' . $entry['reason'] . '. Rector was run without it, so upgrade it by hand.';
        }
        if (count($result->excluded) > 20) {
            $notes[] = $allUtf8
                ? 'MANUAL: and ' . (count($result->excluded) - 20) . ' more files that are not valid UTF-8.'
                : 'MANUAL: and ' . (count($result->excluded) - 20) . ' more files that Rector was run without.';
        }
    }

    /**
     * True when at least 90% of the Rector errors are PHPStan failing to find
     * an Illuminate class ("Class Illuminate\... was not found"). That wall is
     * the signature of a Laravel hop previewing against a vendor/ that still
     * holds an older Laravel, not a problem in the app's own code.
     *
     * @param list<string> $errors
     */
    private static function staleVendorErrors(array $errors): bool
    {
        if ($errors === []) {
            return false;
        }
        $matched = 0;
        foreach ($errors as $error) {
            if (preg_match('/Class\s+Illuminate(?:\\\\[A-Za-z0-9_]+)+\s+was not found/', $error) === 1) {
                $matched++;
            }
        }

        return $matched * 10 >= count($errors) * 9;
    }

    /**
     * The packages the gate must refresh in the lock for this step. Laravel
     * and PHPUnit hops raise a package requirement in composer.json, so a
     * plain `composer install` would hold the old lock (or fail on its stale
     * content hash); the gate instead runs `composer update -W` for those
     * packages, and because the app is mounted at /app the refreshed lock
     * lands in the app itself. A Laravel hop also refreshes each companion
     * package the app actually lists, so the lock moves with composer.json.
     * PHP hops only move the platform requirement, but that still changes
     * composer.json, so a locked app gets `composer update --lock`, which
     * moves no package but rewrites the lock's content hash (and its
     * platform-overrides). Without it every hop left "The lock file is not
     * up to date" behind (a real 2012 app, 2026-11-09). An app that pins
     * config.platform.php needs it outright: the lock keeps the old pin and
     * `composer install` refuses the raised require.php (found on WELD,
     * 2026-11-06; every Sourdough app pins it). Mission control re-reads the
     * flight plan after every burn.
     *
     * Either way, when locked packages' own require.php leaves out the hop's
     * PHP, the lock cannot install there at all, so the gate runs `composer
     * update -W` for just those packages (inside composer.json's constraints)
     * and the lock follows the app up one PHP at a time. Found on a real 2012
     * app (2026-11-09): vendored-to-composer resolved its first lock on 7.4,
     * and the 8.0 hop's plain install refused symfony/service-contracts
     * v1.1.2 every time.
     *
     * @return list<string>
     */
    private function lockUpdatePackages(PlanStep $step, string $path): array
    {
        $hop = $step->hop;
        if ($hop->kind === HopKind::Php) {
            $refusing = $step->phpAfter === null ? [] : array_keys(LockRefusals::find($path, $step->phpAfter));
            if ($refusing !== []) {
                return $refusing;
            }

            return is_file(rtrim($path, '/\\') . '/composer.json') && is_file(rtrim($path, '/\\') . '/composer.lock')
                ? [TargetImageRunner::LOCK_REFRESH]
                : [];
        }
        if ($hop->kind !== HopKind::Laravel && $hop->kind !== HopKind::Phpunit) {
            return [];
        }
        $packages = array_keys($hop->composerSet);
        foreach (array_keys($hop->composerSetIfPresent) as $package) {
            if (self::appListsPackage($path, $package)) {
                $packages[] = $package;
            }
        }
        // A locked package that leans on PHPUnit or its parts (prophecy, a
        // PHPStan extension with a conflict) is not one -W moves: name it, so
        // it can move inside its own constraint with PHPUnit.
        if ($hop->kind === HopKind::Phpunit && $step->phpunitAfter !== null) {
            foreach (LockRefusals::phpunitDependents($path, $step->phpunitAfter) as $package) {
                if (!in_array($package, $packages, true)) {
                    $packages[] = $package;
                }
            }
        }

        return $packages;
    }

    /**
     * Why a PHP hop's gate updates locked packages, for the report: "the lock
     * held symfony/service-contracts v1.1.2, which needs php ^7.1.3, not PHP
     * 8.0". Null when nothing in the lock refuses the hop's PHP.
     */
    private function lockRefusalReason(PlanStep $step, string $path): ?string
    {
        if ($step->hop->kind !== HopKind::Php || $step->phpAfter === null) {
            return null;
        }
        $refusing = LockRefusals::find($path, $step->phpAfter);
        if ($refusing === []) {
            return null;
        }
        $held = [];
        $broken = [];
        foreach ($refusing as $name => $package) {
            if (isset($package['reason'])) {
                $broken[] = sprintf('the lock held %s %s, which allows PHP %s but misbehaves on it: %s', $name, $package['version'], $step->phpAfter, $package['reason']);
            } else {
                $held[] = sprintf('%s %s, which needs php %s', $name, $package['version'], $package['constraint']);
            }
        }
        if ($held !== []) {
            array_unshift($broken, sprintf('the lock held %s, not PHP %s', implode(', and ', $held), $step->phpAfter));
        }

        return implode('; ', $broken);
    }

    /**
     * The Composer command the gate runs for a non-empty update list, as the
     * person would type it: `composer update --lock` for a lock refresh,
     * `composer update -W <packages>` otherwise.
     *
     * @param list<string> $update
     */
    private static function lockCommand(array $update): string
    {
        return $update === [TargetImageRunner::LOCK_REFRESH]
            ? 'composer update --lock'
            : 'composer update -W ' . implode(' ', $update);
    }

    /**
     * True when a step of the plan runs the build gate (npm ci, npm run
     * build): a front-end hop, or the Node pin hop on an app with a build
     * script.
     */
    private function planBuildsFrontEnd(Plan $plan, string $path): bool
    {
        foreach ($plan->steps as $step) {
            if ($this->hopBuildsFrontEnd($step->hop, $path)) {
                return true;
            }
        }

        return false;
    }


    /**
     * True when the app's composer.json lists $package in require or
     * require-dev. A missing or unreadable manifest means no, so the hop
     * falls back to refreshing only its own set.
     */
    private static function appListsPackage(string $path, string $package): bool
    {
        $file = rtrim($path, '/\\') . '/composer.json';
        if (!is_file($file)) {
            return false;
        }
        $raw = file_get_contents($file);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data)) {
            return false;
        }

        return isset($data['require'][$package]) || isset($data['require-dev'][$package]);
    }

    /**
     * The step's whole gate: the test gate first, then, when the run records
     * a replay baseline (--replay), the replay on the hop's PHP. A changed
     * answer fails the hop like a red test and leaves the changes in place.
     *
     * @param list<string>|null $update packages for composer update -W; the
     *        hop's composer set by default, or the hop's own list when it
     *        changes packages outside that set
     * @param list<string>      $signInChanges request paths whose sign-in hand-off the step changed on purpose (the strangler's Step 0)
     */
    private function runGate(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, ?array $update = null, array $signInChanges = []): GateReport
    {
        $this->failedReplayTranscript = null;
        $gate = $this->runTestGate($step, $path, $options, $baseline, $update);
        if (!$gate->passed || $this->replayGate === null || $this->replayGate->recording() === null) {
            return $gate;
        }
        $php = $step->phpAfter ?? '';
        if ($this->replayFrom !== null && $step->number < $this->replayFrom) {
            return new GateReport(true, [...$gate->lines, sprintf(
                'Replay deferred to step %d (%s): the app still loads its hand-copied libraries, which may not run on PHP %s. The answers are compared once Composer\'s releases are in.',
                $this->replayFrom,
                HopRegistry::VENDORED_TO_COMPOSER_ID,
                $php,
            )]);
        }
        // CakePHP 5's helpers print some markup differently; the preset hides only that.
        $presetLine = $step->hop->id === HopRegistry::CAKEPHP_46_TO_5_ID ? $this->replayGate->addPreset('cakephp') : null;
        try {
            // Only Step 0 passes sign-in changes: the hand-off to sign-in it moved onto SESAME on purpose.
            $outcome = $this->replayGate->check($php, sprintf('step-%d-%s-php%s', $step->number, $step->hop->id, $php), signInChanges: $signInChanges);
        } catch (ToolError $e) {
            return new GateReport(false, [...$gate->lines, 'Replay could not run: ' . $e->getMessage(), $this->undoHint($path)]);
        }
        if ($outcome->failed()) {
            $this->failedReplayTranscript = $outcome->transcript;

            return new GateReport(false, [
                ...$gate->lines,
                ...($presetLine === null ? [] : [$presetLine]),
                ...$outcome->lines,
                'The tests (or syntax check) passed, but an answer changed. The working copy keeps the changes so you can read them.',
                $this->undoHint($path),
            ]);
        }

        return new GateReport(true, [...$gate->lines, ...($presetLine === null ? [] : [$presetLine]), ...$outcome->lines]);
    }

    /**
     * "Raise when proven" (Adam, 2026-11-20): a PHP hop's gate failed, and
     * the failure (the gate output, or the failed replay's transcript and
     * its PHP error log) names a file under vendor/<vendor>/<package>/ of a
     * direct dependency that already sits on the newest release its
     * constraint allows, while a newer major installs on the new PHP. Booster
     * widens the constraint to "<old> || ^<next>", runs the whole gate again
     * with composer update -W for that package, and keeps the raise only
     * when that gate passes, with a MANUAL line for the review a new major
     * needs. Otherwise composer.json and composer.lock go back as the first
     * gate left them and the step fails as before, naming what was tried.
     * One raise per hop at most, never for a package a framework or PHPUnit
     * hop owns (DependencyRaise::NEVER_RAISED).
     *
     * @return array{0: GateReport, 1: list<string>} the gate to report, then the lines about the raise
     */
    private function raiseWhenProven(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, GateReport $failed): array
    {
        $php = $step->phpAfter;
        if ($this->packages === null || $php === null) {
            return [$failed, []];
        }
        $text = implode("\n", $failed->lines);
        $transcript = $this->failedReplayTranscript;
        if ($transcript !== null) {
            foreach ([$transcript, (string) preg_replace('/\.txt$/', '.php-errors.txt', $transcript)] as $file) {
                if (is_file($file)) {
                    $text .= "\n" . (string) file_get_contents($file);
                }
            }
        }
        $candidate = (new DependencyRaise($this->packages))->candidate($path, $php, $text);
        if ($candidate === null) {
            return [$failed, []];
        }
        $package = $candidate['package'];
        $files = [];
        foreach (['composer.json', 'composer.lock'] as $name) {
            $file = rtrim($path, '/\\') . '/' . $name;
            $files[$file] = is_file($file) ? file_get_contents($file) : false;
        }
        $tried = sprintf(
            'The gate failed inside %s on PHP %s, and %s is the newest release its constraint %s allows, so Booster raised it: composer.json asks for %s, then composer update -W %s.',
            $package,
            $php,
            $candidate['installed'],
            $candidate['constraint'],
            $candidate['widened'],
            $package,
        );
        try {
            DependencyRaise::widen($path, $candidate);
        } catch (ToolError $e) {
            return [$failed, ['Could not raise ' . $package . ': ' . $e->getMessage()]];
        }
        $gate = $this->runGate($step, $path, $options, $baseline, [$package]);
        if ($gate->passed) {
            return [$gate, [$tried, sprintf(
                'MANUAL: %s moved from %s.x to %s.x (locked %s) and the gate passed again. A new major can change behavior the tests and replay do not cover: read its upgrade notes before release%s.',
                $package,
                $candidate['oldMajor'],
                $candidate['newMajor'],
                ltrim(self::lockedVersions($path)[$package] ?? '?', 'v'),
                $candidate['notes'] === null ? '' : ' (' . $candidate['notes'] . ')',
            )]];
        }
        foreach ($files as $file => $content) {
            if ($content !== false) {
                file_put_contents($file, $content);
            }
        }

        return [$failed, [$tried . sprintf(
            ' The gate still failed with %s %s.x, so composer.json and composer.lock were put back (run composer install before the next try).',
            $package,
            $candidate['newMajor'],
        )]];
    }

    /**
     * On the final target, drops Booster's temporary advisory unblocks and
     * runs the step's whole gate again with `composer update -W` for those
     * packages, which can now move past the blocked releases on the new PHP.
     * Found on a Slim 3 fleet app (2026-11-20): Twig had to be unblocked on PHP 7.4,
     * where every release it could install is flagged, and the final target
     * failed on the leftover entry although PHP 8.5 installs a fixed Twig.
     * When the gate passes and nothing was unblocked again, the entry is
     * gone; otherwise composer.json and composer.lock are put back and the
     * caller fails the target as before.
     *
     * @param list<string> $unblocked
     *
     * @return list<string>
     */
    private function clearUnblocks(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, array $unblocked): array
    {
        $files = [];
        foreach (['composer.json', 'composer.lock'] as $name) {
            $file = rtrim($path, '/\\') . '/' . $name;
            $files[$file] = is_file($file) ? file_get_contents($file) : false;
        }
        try {
            $this->composer->dropTemporaryUnblocks($path);
        } catch (ToolError $e) {
            return ['Could not drop the temporary advisory unblock: ' . $e->getMessage()];
        }
        $gate = $this->runGate($step, $path, $options, $baseline, $unblocked);
        if ($gate->passed && $this->composer->temporaryUnblocks($path) === []) {
            $locked = self::lockedVersions($path);

            return [sprintf(
                'Removed Booster\'s temporary advisory unblock for %s: composer update -W %s moved the lock to %s on PHP %s, and the gate passed again without it.',
                implode(', ', $unblocked),
                implode(' ', $unblocked),
                implode(', ', array_map(static fn(string $package): string => $package . ' ' . ($locked[$package] ?? '(not in the lock)'), $unblocked)),
                $step->phpAfter ?? '?',
            )];
        }
        foreach ($files as $file => $content) {
            if ($content !== false) {
                file_put_contents($file, $content);
            }
        }

        return [sprintf(
            'Tried composer update -W %s without the unblock on PHP %s; it still needs it, so composer.json and composer.lock were put back (run composer install before the next try).',
            implode(' ', $unblocked),
            $step->phpAfter ?? '?',
        )];
    }

    /**
     * Records the replay baseline on the PHP the app starts from, right after
     * the test baseline (which installed vendor/). Null without --replay; a
     * dry run records nothing and says so.
     */
    private function recordReplay(Plan $plan, string $path, RunOptions $options): ?ReplayOutcome
    {
        $this->replayGate = null;
        $file = $options->replay;
        if ($file === null) {
            return null;
        }
        $name = basename($file->path);
        if ($options->dryRun || $options->skipGate) {
            return new ReplayOutcome(ReplayOutcome::SKIPPED, null, [sprintf('Replay: SKIPPED (no requests sent in a dry run). A real run records how the app answers the requests in %s before the first hop, and replays them after each one.', $name)], $name);
        }
        $php = $this->startingPhp($plan);
        if ($php === null) {
            return new ReplayOutcome(ReplayOutcome::FAILED, null, ['Replay baseline could not be recorded: Booster could not tell which PHP the app runs on. Pass --from-php.'], $name);
        }
        // A hop with a build gate rebuilds public/build, so the pages it serves
        // afterwards name the built assets. Record the baseline on a built front
        // end too, or every page differs from a baseline that served no build
        // or a test stub manifest (found on WELD, 2026-11-06).
        $built = null;
        if ($this->node !== null && $this->planBuildsFrontEnd($plan, $path)) {
            $buildFailure = $this->runBuildGate($path);
            if ($buildFailure !== null) {
                return new ReplayOutcome(ReplayOutcome::FAILED, $php, [
                    'Replay baseline could not be recorded: the front end does not build before any change, and a later hop rebuilds it.',
                    ...array_slice($buildFailure, 0, 2),
                ], $name);
            }
            $built = 'Replay: built the front end first (npm ci, npm run build), because a later hop rebuilds it.';
        }
        $runner = $this->replayRunner ?? new ReplayRunner($this->gate, $this->processes);
        $this->replayRunnerUsed = $runner;
        $this->replayOutDir = $options->replayOut ?? ReplayGate::defaultOutDir($path);
        $this->replayGate = new ReplayGate($runner, $file, $path, $this->replayOutDir, $options->gateImage);

        try {
            $outcome = $this->replayGate->record($php, false, $options->allowFailingBaseline);
            if ($built !== null) {
                $outcome = new ReplayOutcome($outcome->status, $outcome->php, [$built, ...$outcome->lines], $outcome->file, $outcome->outDir, $outcome->transcript, $outcome->requests, $outcome->differences);
            }
        } catch (ToolError $e) {
            $outcome = new ReplayOutcome(ReplayOutcome::FAILED, $php, ['Replay baseline could not be recorded: ' . $e->getMessage()], $name);
        }
        if ($outcome->failed()) {
            $this->replayGate = null;
        }

        return $outcome;
    }

    /**
     * Runs the step's test gate. When Composer 2.10's policy blocking refuses the
     * tagged releases the lock update needs, it writes the temporary advisory
     * unblock into composer.json and runs the same gate again, once per newly
     * named package and constraint (at most MAX_UNBLOCKS; a refusal already
     * handled ends it), never wider than that package and constraint. The same unblock answers the quiet variant of the same
     * refusal: with dev stability allowed, Composer does not fail the install
     * phase at all, it locks the branch instead, so the refreshed lock is read
     * back and a branch version behind a tagged range is treated like the
     * block.
     *
     * @param list<string>|null $update packages for composer update -W; the
     *        hop's composer set by default, or the hop's own list when it
     *        changes packages outside that set
     */
    private function runTestGate(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, ?array $update = null): GateReport
    {
        if (!$this->testsDeferred($step, $baseline->gateKind)) {
            return $this->runTestGateWith($step, $path, $options, $baseline, $update, $options->testCommand ?? $this->defaultTestCommand($path));
        }
        // Before vendored-to-composer the app still loads its hand copies,
        // and a 2012 Slim dies on PHP 7 before a single test runs: a real
        // app's test gate would have stopped the run at hop 1, three hops
        // before the hop that fixes it. Those steps get the syntax check;
        // the tests take over from the move on, like the replay does.
        $gate = $this->runTestGateWith($step, $path, $options, $baseline, $update, self::SYNTAX_CHECK_COMMAND);

        return new GateReport($gate->passed, [sprintf(
            'Tests deferred to step %d (%s): the app still loads its hand-copied libraries, which may not run on PHP %s. This step ran the syntax check; the tests run from that step on.',
            (int) $this->replayFrom,
            HopRegistry::VENDORED_TO_COMPOSER_ID,
            $step->phpAfter ?? '?',
        ), ...$gate->lines]);
    }

    /**
     * True when this step runs before the vendored move and the run's gate
     * is a test suite, so the step gets the syntax check instead.
     */
    private function testsDeferred(PlanStep $step, string $gateKind): bool
    {
        return $this->replayFrom !== null && $step->number < $this->replayFrom && $gateKind !== BaselineResult::GATE_SYNTAX;
    }

    /**
     * The gate kind a step's closing line names: the syntax check on a step
     * whose tests were deferred, the run's own gate otherwise.
     */
    private function stepGateKind(PlanStep $step, string $gateKind): string
    {
        return $this->testsDeferred($step, $gateKind) ? BaselineResult::GATE_SYNTAX : $gateKind;
    }

    /**
     * @param list<string>|null $update
     */
    private function runTestGateWith(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, ?array $update, string $test): GateReport
    {
        $php = $step->phpAfter ?? '';
        $update = $update ?? $this->lockUpdatePackages($step, $path);
        $unblock = [];
        $result = $this->gate->run($path, $php, $test, $options->proctorCommand, $options->gateImage, $update, $options->testEnv);
        $outcome = TargetImageRunner::gateOutcome($result);
        if (!$outcome->successful() && $outcome->phase === GateOutcome::PHASE_INSTALL && $update !== []) {
            // One package and one constraint per unblock, at most MAX_UNBLOCKS in a gate
            // call: Composer names the next refused package only once the first is allowed
            // (Laravel 10 needs laravel/framework, then nesbot/carbon). A refusal already
            // handled stops the loop, so an unblock that did not help is not repeated.
            $handled = [];
            while (count($handled) < self::MAX_UNBLOCKS) {
                $fresh = array_filter(
                    self::advisoryBlocks($outcome->output),
                    static fn(array $block): bool => !isset($handled[$block['package'] . ' ' . $block['constraint']]),
                );
                if ($fresh === []) {
                    break;
                }
                foreach ($fresh as $blocked) {
                    if (count($handled) >= self::MAX_UNBLOCKS) {
                        break;
                    }
                    $handled[$blocked['package'] . ' ' . $blocked['constraint']] = true;
                    $unblock[] = sprintf(
                        'Composer refused tagged %s %s for known security advisories; Booster added a temporary, scoped unblock (config.policy.advisories.ignore). Remove it before release; Booster fails the final target while it is there.',
                        $blocked['package'],
                        $blocked['constraint'],
                    );
                    try {
                        $unblock = [...$unblock, ...$this->composer->advisoryUnblock($path, $blocked['package'], $blocked['constraint'], $blocked['ids'])];
                    } catch (ToolError $e) {
                        $unblock[] = 'Could not write the advisory unblock: ' . $e->getMessage();
                        break 2;
                    }
                }
                // The ignores are in composer.json now, so the same command may
                // load the blocked releases (or name the next package it refuses).
                $result = $this->gate->run($path, $php, $test, $options->proctorCommand, $options->gateImage, $update, $options->testEnv);
                $outcome = TargetImageRunner::gateOutcome($result);
                if ($outcome->successful() || $outcome->phase !== GateOutcome::PHASE_INSTALL) {
                    break;
                }
            }
        }
        if ($update !== [] && $outcome->phase === GateOutcome::PHASE_TESTS) {
            $dev = self::devFallback($step, $path);
            if ($dev !== null) {
                $unblock[] = sprintf(
                    'Composer locked %s to %s although the hop asks for %s: the tagged releases were refused for known security advisories; Booster added a temporary, scoped unblock (config.policy.advisories.ignore). Remove it before release; Booster fails the final target while it is there.',
                    $dev['package'],
                    $dev['version'],
                    $dev['constraint'],
                );
                try {
                    $unblock = [...$unblock, ...$this->composer->advisoryUnblock($path, $dev['package'], $dev['constraint'], [])];
                } catch (ToolError $e) {
                    $unblock[] = 'Could not write the advisory unblock: ' . $e->getMessage();
                }
                // The ignore is in composer.json now, so the same command may
                // load the tagged releases.
                $result = $this->gate->run($path, $php, $test, $options->proctorCommand, $options->gateImage, $update, $options->testEnv);
                $outcome = TargetImageRunner::gateOutcome($result);
                $still = self::devFallback($step, $path);
                if ($still !== null) {
                    // The unblock did not bring the tags back: fail where the
                    // lock was written, naming what the lock still carries.
                    $messages = [sprintf(
                        'Gate failed: composer update -W %s still resolves %s to %s after the unblock; the tagged releases are not loadable.',
                        implode(' ', $update),
                        $still['package'],
                        $still['version'],
                    )];
                    $messages[] = 'This step changed composer.json and composer.lock.';
                    $messages[] = $this->undoHint($path);

                    return new GateReport(false, [...$unblock, ...$messages]);
                }
                $unblock[] = sprintf(
                    '%s now resolves to the tagged release %s.',
                    $dev['package'],
                    self::lockedVersions($path)[$dev['package']] ?? 'a tag',
                );
            }
        }
        if ($outcome->successful()) {
            return new GateReport(true, [...$unblock, ...$outcome->notes]);
        }

        // A Composer-phase failure is never reported as the test command
        // exiting N: the tests never ran, so only the Composer phase is named.
        $what = match (true) {
            $outcome->phase !== GateOutcome::PHASE_INSTALL => sprintf('"%s" exited %d', $test, $outcome->exitCode),
            $update === [] => sprintf('composer install failed (exit %d)', $outcome->exitCode),
            $update === [TargetImageRunner::LOCK_REFRESH] => sprintf('%s failed (exit %d)', self::lockCommand($update), $outcome->exitCode),
            default => sprintf('composer update -W %s failed (exit %d)', implode(' ', $update), $outcome->exitCode),
        };
        $refused = $outcome->phase === GateOutcome::PHASE_INSTALL ? self::advisoryBlocks($outcome->output) : [];
        $output = $outcome->output;
        $cause = [];
        if ($refused !== []) {
            // The cause leads: Composer's advisory list can run to dozens of lines
            // and buried the one package that matters.
            $cause = array_map(static fn(array $block): string => sprintf(
                'Composer refused %1$s %2$s for known security advisories, and Booster could not get past it. To allow it for this upgrade, add to composer.json: "config": {"policy": {"advisories": {"ignore": {"%1$s": [{"constraint": "%2$s", "reason": "temporary, for the upgrade", "on-audit": false}]}}}}, then remove the entry once the app is off those releases.',
                $block['package'],
                $block['constraint'],
            ), $refused);
            if (count($output) > self::ADVISORY_LINES_KEPT) {
                $rest = count($output) - self::ADVISORY_LINES_KEPT;
                $output = [
                    ...array_slice($output, 0, self::ADVISORY_LINES_KEPT),
                    sprintf('(%d more lines of Composer\'s output; run the same composer command by hand to see them all.)', $rest),
                ];
            }
        }
        // A sign-in failure or a refused package is the cause, so its plain-words line leads the whole report.
        $lead = [...($outcome->signIn === null ? [] : [$outcome->signIn]), ...$cause];
        $messages = [
            sprintf('Gate failed: %s on PHP %s. The working copy keeps the changes so you can read them.', $what, $php),
            ...$output,
        ];
        if ($update !== []) {
            // Both files are named so the undo line below reads as covering both.
            $messages[] = 'This step changed composer.json and composer.lock.';
        }
        $messages[] = $this->undoHint($path);
        if ($baseline->status === BaselineResult::FAILED) {
            $messages[] = 'The baseline was already failing, so this gate failure may predate the upgrade.';
        } elseif ($baseline->status === BaselineResult::INSTALL_FAILED) {
            $messages[] = 'No baseline to compare against: the baseline\'s composer install failed, so this gate failure cannot be attributed.';
        }

        return new GateReport(false, [...$lead, ...$unblock, ...$messages]);
    }

    /**
     * Reads Composer 2.10's advisory blocks out of a failed install phase: each
     * package whose tagged releases were not loaded, the constraint the
     * requirer asks for, and the advisory IDs Composer named. The requirer is
     * the root ("Root composer.json requires B ^x"), a locked package ("A v1
     * requires B ^x") or a range of one ("A[v10.17.0, ..., v10.50.5] require B
     * ^x -> found B[...]"). Several refused packages in one output are all
     * returned, in order, one entry per package and constraint. Empty when the
     * failure is something else (a stale lock, a platform mismatch, ...).
     *
     * @param list<string> $output
     *
     * @return list<array{package: string, constraint: string, ids: list<string>}>
     */
    private static function advisoryBlocks(array $output): array
    {
        $text = implode("\n", $output);
        if (preg_match_all('#^[^\n]*?\brequires? ([A-Za-z0-9_./~-]+) (\S+?),? (?:-> )?found [^\n]*?affected by security advisories(?: \(([^)]*)\))?#m', $text, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }
        $blocks = [];
        foreach ($matches as $m) {
            $ids = [];
            if (isset($m[3]) && preg_match_all('/"([^"]+)"/', $m[3], $found) > 0) {
                $ids = $found[1];
            }
            $blocks[$m[1] . ' ' . $m[2]] ??= ['package' => $m[1], 'constraint' => $m[2], 'ids' => $ids];
        }

        return array_values($blocks);
    }

    /**
     * The package-to-version map of the app's lock file, across packages and
     * packages-dev (PHPUnit lives in the dev section). Empty when the lock is
     * missing or unreadable.
     *
     * @return array<string, string>
     */
    private static function lockedVersions(string $path): array
    {
        $lockFile = rtrim($path, '/\\') . '/composer.lock';
        if (!is_file($lockFile)) {
            return [];
        }
        $lock = json_decode((string) file_get_contents($lockFile), true);
        if (!is_array($lock)) {
            return [];
        }
        $locked = [];
        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array) ($lock[$section] ?? []) as $package) {
                if (is_array($package) && isset($package['name'], $package['version'])) {
                    $locked[(string) $package['name']] = (string) $package['version'];
                }
            }
        }

        return $locked;
    }

    /**
     * A silent dev fallback out of the refreshed lock: a package the hop set
     * to a tagged range that Composer locked to a branch version anyway,
     * because every tagged release matching the range was refused for security
     * advisories and dev stability was allowed. Null when every hop-set
     * package resolved to a tag (or is absent from the lock).
     *
     * @return array{package: string, constraint: string, version: string}|null
     */
    private static function devFallback(PlanStep $step, string $path): ?array
    {
        $locked = self::lockedVersions($path);
        foreach ($step->hop->composerSet as $package => $constraint) {
            if (str_contains($constraint, '-dev') || str_starts_with($constraint, 'dev-')) {
                continue; // The hop asked for a branch; a dev lock is what it wanted.
            }
            $version = $locked[$package] ?? null;
            if ($version !== null && (str_ends_with($version, '-dev') || str_starts_with($version, 'dev-'))) {
                return ['package' => $package, 'constraint' => $constraint, 'version' => $version];
            }
        }

        return null;
    }

    /**
     * A Node hop edits package.json and .nvmrc instead of running Rector. The
     * build gate (when the hop asks for one) runs npm ci and npm run build in
     * a node container; otherwise the usual test gate applies.
     */
    private function runNodeHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        if ($options->dryRun) {
            $phrases = self::nodeChangePhrases($hop);

            $build = [];
            if ($hop->pinNode && !$hop->buildGate) {
                $reason = $this->pinBuildSkipReason($hop, $path);
                $build[] = $reason === null
                    ? sprintf('A real run then builds the front end (npm ci, npm run build) in the node:%s container, to prove it still builds on the pinned Node.', $hop->to)
                    : $reason;
            }

            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], [
                $phrases === [] ? 'Dry run: would edit package.json.' : 'Dry run: would ' . self::joinPhrases($phrases) . '.',
                ...$build,
                ...$hop->notes,
            ]);
        }

        [$changes, $files] = $this->applyNodeChanges($hop, $path);
        if ($changes === []) {
            $phrases = self::nodeAlreadyPhrases($hop);

            return new StepResult($step->number, $hop->id, StepResult::NOTHING_TO_DO, [], [
                $phrases === [] ? 'Nothing to do: package.json already matches the hop, so the gate was skipped.' : 'Nothing to do: ' . self::joinPhrases($phrases) . ', so the gate was skipped.',
                ...$hop->notes,
            ]);
        }

        if ($hop->buildGate) {
            $failure = $this->runBuildGate($path);
            if ($failure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$failure]);
            }
            $changes[] = 'Build gate passed: npm ci and npm run build are green in the Node container.';
        } elseif (!$options->skipGate) {
            // The pin changes the Node every later front-end step runs on, so
            // prove the front end still builds there before the PHP tests:
            // a pin that only edits two files proves nothing on its own.
            if ($hop->pinNode) {
                $reason = $this->pinBuildSkipReason($hop, $path);
                if ($reason === null) {
                    $failure = $this->runBuildGate($path);
                    if ($failure !== null) {
                        return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [
                            ...$changes,
                            ...$failure,
                            sprintf('The front end does not build on Node %s. Fix the build (often a dependency that needs a newer release for this Node), commit, then run again: the rerun builds it again before it carries on.', $hop->to),
                        ]);
                    }
                    $changes[] = sprintf('Build gate passed: npm ci and npm run build are green in the node:%s container.', $hop->to);
                } else {
                    $changes[] = $reason;
                }
            }
            $gate = $this->runGate($step, $path, $options, $baseline);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$gate->lines]);
            }
            $changes = [...$changes, ...$gate->lines, $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind))];
        } else {
            $changes[] = 'Gate skipped. Run the tests on PHP ' . ($step->phpAfter ?? '?')
                . ($hop->pinNode && $this->pinBuildSkipReason($hop, $path) === null ? sprintf(', and npm ci and npm run build on Node %s,', $hop->to) : '')
                . ' before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $files, [...$changes, ...$hop->notes]);
    }

    /**
     * The WayneUI 1.x to 2.x hop. It has no Rector sets, so the migration
     * engine does the work instead: the composer swap lands first, then the
     * engine rewrites the one-to-one items and lists the context dependent
     * rest as manual lines. The test gate still runs after a real run, like
     * every other hop.
     */
    private function runWayneUiHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        if ($options->dryRun) {
            $migration = $this->wayneUiMigration->migrate($path, true);
            $general = $hop->notes === [] ? [] : ['General notes for this step (nothing found in your app, just good to know):'];
            $messages = $migration->files === []
                ? ['No edits needed for this step (dry run).', ...$migration->manual, ...$general, ...$hop->notes]
                : [...$migration->changes, $migration->summary(), ...$migration->manual, ...$hop->notes];

            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, $migration->files, $messages);
        }

        $messages = $this->composer->apply($hop, $path);
        $migration = $this->wayneUiMigration->migrate($path, false);
        if ($messages === [] && $migration->changedCount() === 0) {
            // Nothing changed, so there is nothing for the gate to prove; skip it.
            return new StepResult($step->number, $hop->id, StepResult::NOTHING_TO_DO, [], [
                'Nothing to do: the migration changed no files and composer.json already allows the target, so the gate was skipped.',
                ...$migration->manual,
                ...$hop->notes,
            ]);
        }

        if (!$options->skipGate) {
            $gate = $this->runGate($step, $path, $options, $baseline);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $migration->files, [...$messages, ...$migration->changes, $migration->summary(), ...$migration->manual, ...$gate->lines]);
            }
            $messages = [...$messages, ...$gate->lines, $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind))];
        } else {
            $messages[] = 'Gate skipped. Run the tests on PHP ' . ($step->phpAfter ?? '?') . ' before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $migration->files, [...$messages, ...$migration->changes, $migration->summary(), ...$migration->manual, ...$hop->notes]);
    }

    /**
     * A framework hop. The engine the hop names does the work (a hop built
     * without one runs VendoredMigration, the vendored-to-composer engine:
     * the hand copies leave vendor/, composer.json asks for the maintained
     * releases, and the require lines load Composer's autoloader). The gate
     * then installs the packages on the hop's PHP (an app with no lock gets
     * its first composer.lock from that install) and runs the app's tests or
     * the syntax check; with --replay the replay proves the pages answer the
     * same.
     */
    private function runFrameworkHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        $engineId = $hop->engine ?? EngineId::Vendored;
        $engine = $this->frameworkEngine($engineId);
        if ($engine === null) {
            return new StepResult($step->number, $hop->id, StepResult::ERROR, [], [
                sprintf('No engine is registered for the %s hop engine, so nothing changed.', $engineId->value),
            ]);
        }
        $php = $step->phpAfter ?? $step->phpBefore ?? '';
        $hadLock = is_file($path . '/composer.lock');
        $migration = $engine->migrate($path, $options->dryRun, $php, $hop);
        if ($migration->refused()) {
            return new StepResult($step->number, $hop->id, StepResult::ERROR, [], [
                'Refused: Booster will not guess past a stop sign, so nothing changed.',
                ...array_map(static fn(string $reason): string => 'Stop sign: ' . $reason, $migration->refusals),
            ]);
        }
        if ($options->dryRun) {
            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, $migration->files, [...$migration->changes, ...$migration->manual]);
        }

        $messages = $migration->changes;
        if (!$options->skipGate) {
            // An app that already had a lock moves it for the new packages
            // only; a brand-new composer.json has no lock, so the plain
            // install resolves the packages on this PHP and writes one.
            $update = $hadLock && $migration->packages !== [] ? $migration->packages : [];
            $gate = $this->runGate($step, $path, $options, $baseline, $update);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $migration->files, [...$messages, ...$migration->manual, ...$gate->lines]);
            }
            $messages = [...$messages, ...$gate->lines, $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind))];
        } else {
            $messages[] = sprintf('Gate skipped. Run composer install and the tests on PHP %s before the next step.', $php);
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $migration->files, [...$messages, ...$migration->manual]);
    }

    /** The engine registered for $id; the vendored engine is always there. */
    private function frameworkEngine(EngineId $id): ?FrameworkEngine
    {
        return $this->frameworkEngines[$id->value]
            ?? ($id === EngineId::Vendored ? $this->vendoredMigration : null);
    }

    /**
     * The session-strict-mode hop. StrictSession does the work: a guarded
     * ini_set() line before each session_start() statement. No Composer file
     * changes, so the gate is a plain install and the app's tests (or the
     * syntax check); with --replay, the replay shows the pages still answer
     * the same. An app with nothing left to cover skips the gate.
     */
    private function runSessionHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        $migration = $this->strictSession->migrate($path, $options->dryRun);
        if ($migration->refused()) {
            return new StepResult($step->number, $hop->id, StepResult::ERROR, [], [
                'Refused: strict mode would change how this app hands out session IDs, so nothing changed.',
                ...array_map(static fn(string $reason): string => 'Stop sign: ' . $reason, $migration->refusals),
            ]);
        }
        if ($migration->files === []) {
            return new StepResult($step->number, $hop->id, StepResult::NOTHING_TO_DO, [], [...$migration->notes, 'The gate was skipped: nothing changed.']);
        }
        if ($options->dryRun) {
            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, $migration->files, [...$migration->changes, ...$migration->notes, ...$migration->manual]);
        }

        $messages = [...$migration->changes, ...$migration->notes];
        if (!$options->skipGate) {
            $gate = $this->runGate($step, $path, $options, $baseline);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $migration->files, [...$messages, ...$migration->manual, ...$gate->lines]);
            }
            $messages = [...$messages, ...$gate->lines, $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind))];
        } else {
            $messages[] = 'Gate skipped. Run the tests on PHP ' . ($step->phpAfter ?? '?') . ' before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $migration->files, [...$messages, ...$migration->manual]);
    }

    /**
     * The gate command on a mounted app: every PHP file outside the two
     * vendor folders still parses (the root's syntax check would walk into
     * legacy/vendor/), then, while legacy/ exists, the legacy half's own
     * suite (or the person's --test-command) from inside legacy/.
     */
    /** Where the --hand check's route:list --json lands in the app for a moment (read, then removed). */
    private const ROUTE_LIST_FILE = '.booster-route-list.json';

    public const STRANGLER_SYNTAX_COMMAND = "find . -name '*.php' -not -path '*/vendor/*' -not -path '*/node_modules/*' -not -path './storage/*' -print0 | xargs -0 -r -n1 php -l > /dev/null";

    /** Whether the app is mid-strangler: the ledger at the root and the legacy half in legacy/. */
    private static function mounted(string $path): bool
    {
        return is_file($path . '/' . \Waynestate\Booster\Strangler\Ledger::FILE) && is_dir($path . '/legacy');
    }

    /** The strangler's gate command: the syntax check over both roots, then, while legacy/ exists, the legacy suite from inside it. */
    private function strangledTestCommand(string $path, RunOptions $options, string $gateKind): string
    {
        $test = self::STRANGLER_SYNTAX_COMMAND;
        if (is_dir($path . '/legacy') && ($options->testCommand !== null || $gateKind === BaselineResult::GATE_TESTS)) {
            $test .= ' && (cd legacy && ' . ($options->testCommand ?? $this->defaultTestCommand($path . '/legacy')) . ')';
        }

        return $test;
    }

    /**
     * A strangler hop (cakephp-to-laravel, slim-to-laravel): StranglerStep
     * walks run 1 (Step 0, the mount) or a later run (moves, a hand flip,
     * the finish) and calls back here for the gates, route:list and git.
     * A strangler that follows other steps in the same run waits: the mount
     * moves the whole tree, so those steps are committed first.
     */
    private function runStranglerHop(PlanStep $step, string $path, Plan $plan, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        $framework = (string) HopRegistry::stranglerFramework($hop->id);
        $next = sprintf('%s run --path=%s --only %s --replay', \Waynestate\Booster\Console\Invocation::program(), \Waynestate\Booster\Console\Invocation::pathArg($plan->project->path), $hop->id);
        // The mount's stop sign reads the tree as the run found it: the baseline's own
        // writes to tracked files (logs, .phpunit.result.cache) are not the person's changes.
        $dirty = fn(): bool => $this->startedDirty;
        if ($step->number > 1 && !$options->dryRun && $this->workingCopyDirty($path)) {
            return new StepResult($step->number, $hop->id, StepResult::NOT_RUN, [], [
                sprintf('Held: the steps before this one changed the app in this run, and the move onto Laravel starts from a clean tree (the mount moves the whole app into legacy/). Review and commit them, then run: %s', $next),
            ]);
        }
        $targets = $this->registry()->frameworkTargets($framework);
        $newestMajor = $targets === [] ? '?' : explode('.', $targets[count($targets) - 1])[0];
        $require = self::composerRequires($path);
        $changedPackages = static function () use ($path, $require): array {
            $now = self::composerRequires($path);
            $changed = [];
            foreach ($now as $package => $constraint) {
                if (($require[$package] ?? null) !== $constraint) {
                    $changed[] = $package;
                }
            }

            return $changed;
        };
        $strangler = new StranglerStep(
            $this->stranglerParts ?? new UnwiredStranglerParts(),
            // Step 0 rewrites serve.env in the request file (SESAME's replay settings), so its gate reads the file again, as the mount's does.
            fn(array $signInChanges): GateReport => $options->skipGate ? new GateReport(true, ['Gate skipped.']) : $this->stranglerGate($step, $path, $options, $baseline, true, $changedPackages(), $signInChanges),
            fn(bool $serveChanged, array $step0Changes = []): GateReport => $options->skipGate ? new GateReport(true, ['Gate skipped.']) : $this->stranglerGate($step, $path, $options, $baseline, $serveChanged, $serveChanged ? [] : $changedPackages(), null, $step0Changes),
            $dirty,
            fn(): array|string => $this->laravelRouteList($path, $step->phpAfter ?? '', $options),
            static fn(): string => (new \DateTimeImmutable('now'))->format(DATE_ATOM),
            fn(): ?array => $this->replayGate?->recording()?->answers,
            fn(array $packages): ?string => $this->stranglerComposerUpdate($path, $step->phpAfter ?? '', $options, $packages),
        );

        return $strangler->run($step, $path, $options, $plan->project->frameworkVersion, $newestMajor, $next);
    }

    /**
     * The gate on a mounted tree: the syntax check over both roots and the
     * legacy half's own tests, then the replay on the request file as the
     * mount rewrote it (docroot public, setup in legacy/), compared with this
     * run's baseline. $serveChanged is the mount's and the finish's: the
     * baseline was served another way, and the transcript names the change.
     *
     * Step 0 passes $signInChanges (SignInResult->replayChanges): it runs
     * before the mount, so the gate is the app's own (its tests, or the
     * syntax check), and the replay reads the request file Step 0 rewrote
     * (serve.env), accepting the sign-in hand-off it moved on purpose.
     *
     * The mount passes $step0Changes when Step 0 ran in the same run: the
     * recording predates it, so the replay accepts the same sign-in changes.
     *
     * @param list<string> $update
     * @param list<string> $signInChanges
     * @param list<string> $step0Changes
     */
    private function stranglerGate(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, bool $serveChanged, array $update, ?array $signInChanges = null, array $step0Changes = []): GateReport
    {
        $gate = $signInChanges !== null
            ? $this->runTestGate($step, $path, $options, $baseline, $update)
            : $this->runTestGateWith($step, $path, $options, $baseline, $update, $this->strangledTestCommand($path, $options, $baseline->gateKind));
        // A package Step 0 or a move added may need a shared package (psr/http-message 2) that a
        // locked package holds at its old major; `-W` never moves the packages that require it.
        // Name those once more, inside composer.json's constraints (a Slim 3 fleet app: SESAME 0.10 next to
        // slim/http 1.3 and slim/psr7 1.6, 2026-11-20).
        // Each failed update can name one more shared package, so this goes a few rounds.
        $named = [];
        for ($round = 0; $round < 4 && !$gate->passed && $update !== []; $round++) {
            $held = self::heldByLock($path, $gate->lines, [...$update, ...$named]);
            if ($held === []) {
                break;
            }
            $named = [...$named, ...$held];
            $gate = $signInChanges !== null
                ? $this->runTestGate($step, $path, $options, $baseline, [...$update, ...$named])
                : $this->runTestGateWith($step, $path, $options, $baseline, [...$update, ...$named], $this->strangledTestCommand($path, $options, $baseline->gateKind));
        }
        $raised = [];
        if (!$gate->passed && $update !== [] && $this->packages !== null && $step->phpAfter !== null) {
            [$gate, $raised] = $this->raiseRootHolder($step, $path, $options, $baseline, $gate, $update, $named, $signInChanges !== null);
        }
        if ($raised !== []) {
            $gate = new GateReport($gate->passed, [...$raised, ...$gate->lines]);
        }
        if ($named !== []) {
            sort($named);
            $gate = new GateReport($gate->passed, [
                sprintf('composer update named %s too: %s held a package the new requirement needs at its locked major; they moved only inside composer.json\'s constraints.', implode(', ', $named), count($named) === 1 ? 'it' : 'they'),
                ...$gate->lines,
            ]);
        }
        if (!$gate->passed) {
            return $gate;
        }
        $recording = $this->replayGate?->recording();
        if ($options->replay === null || $recording === null || $this->replayRunnerUsed === null || $this->replayOutDir === null) {
            return new GateReport(false, [...$gate->lines, 'The strangler requires the replay, and this run has no replay baseline to compare with.']);
        }
        $php = $step->phpAfter ?? '';
        try {
            // The mount rewrote the serve section on disk; read it again.
            $file = ReplayFile::load($options->replay->path);
            $replay = new ReplayGate($this->replayRunnerUsed, $file, $path, $this->replayOutDir, $options->gateImage);
            $replay->useRecording($recording, $file->path, $serveChanged);
            $outcome = $replay->check($php, sprintf('step-%d-%s-php%s', $step->number, $step->hop->id, $php), serveChanged: $serveChanged, signInChanges: $signInChanges ?? $step0Changes);
        } catch (ToolError $e) {
            return new GateReport(false, [...$gate->lines, 'Replay could not run: ' . $e->getMessage(), $this->undoHint($path)]);
        }
        if ($outcome->failed()) {
            return new GateReport(false, [
                ...$gate->lines,
                ...$outcome->lines,
                'The syntax check (and the legacy tests) passed, but an answer changed. The working copy keeps the changes so you can read them.',
                $this->undoHint($path),
            ]);
        }

        return new GateReport(true, [...$gate->lines, ...$outcome->lines]);
    }

    /**
     * A strangler gate's composer update still fails after the held packages
     * were named: a package the app requires directly holds the shared one
     * (DependencyRaise::rootHolder). Widen it to its next major, run the gate
     * again, keep it only when that passes (with a MANUAL line), else put
     * composer.json and composer.lock back as the failed gate left them.
     *
     * @param list<string> $update the packages the step added
     * @param list<string> $named  the held packages named after them (moved only inside their constraints)
     *
     * @return array{0: GateReport, 1: list<string>}
     */
    private function raiseRootHolder(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline, GateReport $failed, array $update, array $named, bool $stepZero): array
    {
        $php = (string) $step->phpAfter;
        $candidate = $this->packages === null ? null : (new DependencyRaise($this->packages))->rootHolder($path, $php, implode("\n", $failed->lines), $update);
        if ($candidate === null) {
            return [$failed, []];
        }
        $update = array_values(array_unique([...$update, ...$named]));
        $package = $candidate['package'];
        $files = [];
        foreach (['composer.json', 'composer.lock'] as $name) {
            $file = rtrim($path, '/\\') . '/' . $name;
            $files[$file] = is_file($file) ? file_get_contents($file) : false;
        }
        $tried = sprintf('%s (locked %s) holds a package the new requirement needs at another major, and no release inside its constraint %s fits, so Booster raised it: composer.json asks for %s.', $package, $candidate['installed'], $candidate['constraint'], $candidate['widened']);
        try {
            DependencyRaise::widen($path, $candidate);
        } catch (ToolError $e) {
            return [$failed, ['Could not raise ' . $package . ': ' . $e->getMessage()]];
        }
        $gate = $stepZero
            ? $this->runTestGate($step, $path, $options, $baseline, array_values(array_unique([...$update, $package])))
            : $this->runTestGateWith($step, $path, $options, $baseline, array_values(array_unique([...$update, $package])), $this->strangledTestCommand($path, $options, $baseline->gateKind));
        if ($gate->passed) {
            return [$gate, [$tried, sprintf(
                'MANUAL: %s moved from %s.x to %s.x (locked %s), and the update and the app\'s own check passed with it. A new major can change behavior the tests and replay do not cover: read its upgrade notes before release%s.',
                $package,
                $candidate['oldMajor'],
                $candidate['newMajor'],
                ltrim(self::lockedVersionOf($path, $package) ?? '?', 'v'),
                $candidate['notes'] === null ? '' : ' (' . $candidate['notes'] . ')',
            )]];
        }
        foreach ($files as $file => $content) {
            if ($content !== false) {
                file_put_contents($file, $content);
            }
        }

        return [$failed, [$tried . ' The gate still failed with it, so composer.json and composer.lock are back as before the raise.']];
    }

    private static function lockedVersionOf(string $path, string $package): ?string
    {
        $lock = json_decode((string) @file_get_contents(rtrim($path, '/\\') . '/composer.lock'), true);
        foreach (['packages', 'packages-dev'] as $section) {
            foreach (is_array($lock[$section] ?? null) ? $lock[$section] : [] as $entry) {
                if (is_array($entry) && strtolower((string) ($entry['name'] ?? '')) === $package && is_string($entry['version'] ?? null)) {
                    return $entry['version'];
                }
            }
        }

        return null;
    }

    /**
     * The locked packages to name in a second composer update: Composer's
     * "found <package>[...] but these were not loaded" names a package the
     * new requirement needs at another major, and these are the locked
     * packages that require it, not already in $update. Empty when the gate
     * did not fail that way or there is no readable lock.
     *
     * @param list<string> $lines  the failed gate's lines
     * @param list<string> $update the packages already named
     *
     * @return list<string>
     */
    public static function heldByLock(string $path, array $lines, array $update): array
    {
        $blocked = [];
        foreach ($lines as $line) {
            if (preg_match_all('#found ([a-z0-9][a-z0-9_.-]*/[a-z0-9][a-z0-9_.-]*)\[[^\]]*\] but these were not loaded#i', $line, $m) > 0) {
                foreach ($m[1] as $name) {
                    $blocked[strtolower($name)] = true;
                }
            }
        }
        $lockFile = rtrim($path, '/\\') . '/composer.lock';
        if ($blocked === [] || !is_file($lockFile)) {
            return [];
        }
        $lock = json_decode((string) file_get_contents($lockFile), true);
        $held = [];
        foreach (['packages', 'packages-dev'] as $section) {
            foreach (is_array($lock[$section] ?? null) ? $lock[$section] : [] as $package) {
                if (!is_array($package) || !is_string($package['name'] ?? null) || in_array($package['name'], $update, true)) {
                    continue;
                }
                $requires = array_map('strtolower', array_keys(is_array($package['require'] ?? null) ? $package['require'] : []));
                if (array_intersect($requires, array_keys($blocked)) !== [] && !isset($blocked[strtolower($package['name'])])) {
                    $held[] = $package['name'];
                }
            }
        }
        sort($held);

        return array_values(array_unique($held));
    }

    private static function removeFile(string $file): void
    {
        if (is_file($file)) {
            unlink($file);
        }
    }

    /**
     * Laravel's routes as `php artisan route:list --json` prints them in the
     * gate image, or why they could not be read. The --hand move checks the
     * ported route is there before it flips the route table.
     *
     * @return list<array{methods: list<string>, uri: string}>|string
     */
    private function laravelRouteList(string $path, string $php, RunOptions $options): array|string
    {
        // The gate script keeps a passing command's output in its own log, so
        // the JSON goes to a file in the app (mounted at /app) and is read here;
        // the braces keep the script's own redirect from taking it back.
        $file = self::ROUTE_LIST_FILE;
        self::removeFile($path . '/' . $file);
        $result = $this->gate->run($path, $php, '{ php artisan route:list --json > ' . $file . '; }', null, $options->gateImage, [], $options->testEnv);
        $out = is_file($path . '/' . $file) ? (string) file_get_contents($path . '/' . $file) : '';
        self::removeFile($path . '/' . $file);
        if (!$result->successful() || trim($out) === '') {
            $tail = array_slice(array_values(array_filter(explode("\n", trim($result->stderr . "\n" . $result->stdout . "\n" . $out)), static fn(string $l): bool => trim($l) !== '' && !str_starts_with($l, 'BOOSTER_GATE_'))), -3);

            return sprintf('php artisan route:list exited %d%s', $result->exitCode, $tail === [] ? '.' : ': ' . implode(' / ', $tail));
        }
        $json = json_decode(trim($out), true);
        if (!is_array($json)) {
            return 'php artisan route:list --json did not print JSON.';
        }
        $routes = [];
        foreach ($json as $route) {
            if (!is_array($route) || !is_string($route['uri'] ?? null) || !is_string($route['method'] ?? null)) {
                continue;
            }
            $routes[] = ['methods' => array_values(array_filter(explode('|', strtoupper($route['method'])))), 'uri' => $route['uri']];
        }

        return $routes;
    }

    /**
     * composer update -W for the packages a strangler move added to the
     * Laravel root, in the gate image with the Composer cache, before the
     * gate. Returns null when it passed, else Composer's first error line.
     *
     * @param list<string> $packages
     */
    private function stranglerComposerUpdate(string $path, string $php, RunOptions $options, array $packages): ?string
    {
        $outcome = TargetImageRunner::gateOutcome($this->gate->run($path, $php, 'true', null, $options->gateImage, $packages, $options->testEnv));
        if ($outcome->successful()) {
            return null;
        }

        return self::composerErrorLine($outcome->output) ?? sprintf('composer exited %d with no output.', $outcome->exitCode);
    }

    /**
     * The first line of Composer output that says what went wrong: a
     * Problem line, an error, or a requirement it could not meet.
     *
     * @param list<string> $output
     */
    public static function composerErrorLine(array $output): ?string
    {
        $lines = array_values(array_filter(array_map('trim', $output), static fn(string $line): bool => $line !== ''));
        // "Problem 1" says nothing by itself; the line under it is the reason, and it beats the generic lines.
        foreach ($lines as $i => $line) {
            if (preg_match('/^Problem \d+$/', $line) === 1 && isset($lines[$i + 1])) {
                return $line . ': ' . ltrim($lines[$i + 1], '- ');
            }
        }
        foreach ($lines as $line) {
            if (preg_match('/(\berror\b|Your requirements could not be resolved|could not be found|requires .+ but|\[[A-Za-z\\\\]*Exception\])/i', $line) === 1) {
                return $line;
            }
        }

        return $lines[0] ?? null;
    }

    /** Whether the app's working copy has uncommitted changes; a folder git cannot read counts as dirty. */
    private function workingCopyDirty(string $path): bool
    {
        $status = $this->processes->run(['git', '-C', $path, 'status', '--porcelain'], null, [], 60);

        return !$status->successful() || trim($status->stdout) !== '';
    }

    /**
     * The app's composer.json require and require-dev constraints, so a
     * strangler gate can update just the packages a part added or changed.
     *
     * @return array<string, string>
     */
    private static function composerRequires(string $path): array
    {
        $data = is_file($path . '/composer.json') ? json_decode((string) file_get_contents($path . '/composer.json'), true) : null;
        $all = [];
        foreach (['require', 'require-dev'] as $section) {
            if (is_array($data) && is_array($data[$section] ?? null)) {
                foreach ($data[$section] as $package => $constraint) {
                    if (is_string($constraint) && str_contains((string) $package, '/')) {
                        $all[(string) $package] = $constraint;
                    }
                }
            }
        }

        return $all;
    }

    /**
     * The Mix to Vite hop. It converts the simple shape of webpack.mix.js:
     * write vite.config.js, swap laravel-mix for vite and laravel-vite-plugin
     * in package.json, rename MIX_ keys to VITE_ in .env.example, rewrite
     * Blade mix() tags where the mapping is unambiguous, delete
     * webpack.mix.js. A production-only mix.version() block is dropped with a
     * note, because Vite hashes production assets by default. Anything else
     * outside the simple shape is refused with a message that names the
     * offending call.
     */
    private function runMixHop(PlanStep $step, string $path, Plan $plan, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        $mixFile = $path . '/' . MixFile::FILE;
        if (!is_file($mixFile)) {
            throw new ToolError(sprintf('%s is missing, so there is nothing to convert.', MixFile::FILE));
        }

        try {
            $build = MixFile::parse((string) file_get_contents($mixFile));
        } catch (ToolError $e) {
            return $options->dryRun
                ? new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], ['Dry run: ' . $e->getMessage(), ...$hop->notes])
                : new StepResult($step->number, $hop->id, StepResult::ERROR, [], [$e->getMessage(), ...$hop->notes]);
        }

        if ($build->vue && $plan->project->vueMajor === '2') {
            $message = sprintf(
                'Refusing to convert %s: the front end uses Vue 2, but @vitejs/plugin-vue is Vue 3 only. Move to Vue 3 first with the vue-2-to-3 hop, then run this hop again.',
                MixFile::FILE,
            );

            return $options->dryRun
                ? new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], ['Dry run: ' . $message, ...$hop->notes])
                : new StepResult($step->number, $hop->id, StepResult::ERROR, [], [$message, ...$hop->notes]);
        }

        if ($options->dryRun) {
            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], [
                sprintf(
                    'Dry run: would convert %s (%d entries%s) to Vite: write vite.config.js, swap laravel-mix for vite and laravel-vite-plugin in package.json, rename MIX_ keys in .env.example, rewrite Blade mix() tags where the mapping is unambiguous, delete %s.',
                    MixFile::FILE,
                    count($build->entries),
                    $build->vue ? ' plus Vue' : '',
                    MixFile::FILE,
                ),
                ...$build->notes,
                ...$this->bladeNotes($path, $build),
                ...$hop->notes,
            ]);
        }

        [$changes, $files] = $this->applyMixToVite($path, $build);
        $changes = [...$changes, ...$build->notes, ...$this->bladeNotes($path, $build), ...$this->withoutMixNotes($path)];

        if (!$options->skipGate) {
            $failure = $this->runBuildGate($path);
            if ($failure === null && !is_file($path . '/public/build/manifest.json')) {
                $failure = ['Build gate failed: npm run build finished but public/build/manifest.json is missing. Vite writes it when the build succeeds, so check the build output.'];
            }
            if ($failure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$failure]);
            }
            $changes[] = 'Build gate passed: npm ci and npm run build are green in the Node container, and public/build/manifest.json exists.';
            $gate = $this->runGate($step, $path, $options, $baseline);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$gate->lines]);
            }
            $changes = [...$changes, ...$gate->lines, $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind))];
        } else {
            $changes[] = 'Gate skipped. Run the tests on PHP ' . ($step->phpAfter ?? '?') . ' before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $files, [...$changes, ...$hop->notes]);
    }

    /**
     * The Vue compat codemod hop. It runs vue-upgrade-tool over the app's
     * front end in the Node container, keeps every manual item the tool lists
     * as a hop message, and gates on the app's build (plus its tests, when the
     * app defines an npm test script). The tool expects @vue/compat in
     * package.json, so the hop refuses to run before the vue-27-to-compat hop
     * has landed.
     */
    private function runVueCompatCodemodHop(PlanStep $step, string $path, RunOptions $options): StepResult
    {
        $hop = $step->hop;
        $version = $this->registry()->vueUpgradeToolVersion();

        if (!$this->packageHasCompat($path)) {
            $message = 'Refusing to run the codemod: package.json does not list @vue/compat, so the app needs vue-27-to-compat first. Run that hop, then run this hop again.';

            return $options->dryRun
                ? new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], ['Dry run: ' . $message, ...$hop->notes])
                : new StepResult($step->number, $hop->id, StepResult::ERROR, [], [$message, ...$hop->notes]);
        }

        if ($options->dryRun) {
            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], [
                sprintf('Dry run: would run npx --yes vue-upgrade-tool@%s --files src/**/* in the Node container and gate on the build.', $version),
                ...$hop->notes,
            ]);
        }

        if ($this->node === null) {
            return new StepResult($step->number, $hop->id, StepResult::ERROR, [], ['The codemod needs a Node runner, but this Booster has none configured.', ...$hop->notes]);
        }

        $result = $this->node->run($path, ['npx', '--yes', 'vue-upgrade-tool@' . $version, '--files', 'src/**/*']);
        if (!$result->successful()) {
            return new StepResult($step->number, $hop->id, StepResult::ERROR, [], [
                sprintf('vue-upgrade-tool exited %d in the Node container. The working copy keeps any changes it made, so read them before continuing.', $result->exitCode),
                trim($result->stdout . "\n" . $result->stderr),
                $this->undoHint($path),
                ...$hop->notes,
            ]);
        }

        [$items, $total, $recognized] = self::parseCodemodOutput($result);
        $changes = $recognized
            ? [sprintf('vue-upgrade-tool@%s ran in the Node container; %d manual item(s) remain.', $version, $total)]
            : ['codemod ran; manual items could not be counted, see the tool output'];

        if (!$options->skipGate) {
            $failure = $this->runFrontEndGate($path);
            if ($failure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, [], [...$changes, ...$items, ...$failure]);
            }
            $changes[] = $recognized
                ? sprintf('Build gate passed: npm ci and npm run build are green in the Node container, and %d manual item(s) remain from the codemod.', $total)
                : 'Build gate passed: npm ci and npm run build are green in the Node container.';
        } else {
            $changes[] = 'Gate skipped. Run the tests on PHP ' . ($step->phpAfter ?? '?') . ' before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, [], [...$changes, ...$items, ...$hop->notes]);
    }

    /** Whether the app's package.json lists @vue/compat, the precondition the codemod needs. */
    private function packageHasCompat(string $path): bool
    {
        $packageFile = $path . '/package.json';
        if (!is_file($packageFile)) {
            return false;
        }
        $package = json_decode((string) file_get_contents($packageFile), true);
        if (!is_array($package)) {
            return false;
        }
        foreach (['dependencies', 'devDependencies'] as $section) {
            $list = $package[$section] ?? null;
            if (is_array($list) && array_key_exists('@vue/compat', $list)) {
                return true;
            }
        }

        return false;
    }

    /** The raw codemod output kept in hop messages is trimmed to this many bytes. */
    private const CODEMOD_OUTPUT_CAP = 4000;

    /**
     * The codemod output, turned into hop messages. A line that starts with a
     * file path and a colon is one of the tool's manual items and gets a
     * "Manual item" prefix; anything else (banners, summaries) is kept
     * verbatim so nothing the tool says is lost, but only the file lines
     * count as manual items. The messages are capped at 20 lines, the rest
     * counted.
     *
     * When the output is non-empty but holds no manual item, its shape is not
     * recognised: the hop must not fail on that, so the whole output is kept
     * as one message (trimmed to CODEMOD_OUTPUT_CAP) and flagged uncountable.
     *
     * @return array{0: list<string>, 1: int, 2: bool} the capped messages, the manual item count, and whether the output was recognised
     */
    private static function parseCodemodOutput(ProcessResult $result): array
    {
        $raw = trim($result->stdout . "\n" . $result->stderr);
        if ($raw === '') {
            return [[], 0, true];
        }
        $lines = preg_split('/\R/', $raw) ?: [];
        $items = [];
        $manual = 0;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^[\w.@\-\/]+\.\w{1,8}:\s/i', $line) === 1) {
                $manual++;
                $items[] = 'Manual item: ' . $line;
            } else {
                $items[] = $line;
            }
        }
        if ($manual === 0) {
            if (strlen($raw) > self::CODEMOD_OUTPUT_CAP) {
                $raw = mb_strcut($raw, 0, self::CODEMOD_OUTPUT_CAP, 'UTF-8') . '...';
            }

            return [[$raw], 0, false];
        }
        if (count($items) > 20) {
            $items = [...array_slice($items, 0, 20), sprintf('and %d more', count($items) - 20)];
        }

        return [$items, $manual, true];
    }

    /**
     * The front-end gate for the codemod hop: npm ci, npm run build, and npm
     * test when the app defines that script.
     *
     * @return list<string>|null failure messages, or null when the gate passed
     */
    private function runFrontEndGate(string $path): ?array
    {
        if ($this->node === null) {
            return ['The build gate needs a Node runner, but this Booster has none configured.'];
        }
        $argvs = [['npm', 'ci'], ['npm', 'run', 'build']];
        if ($this->hasNpmTestScript($path)) {
            $argvs[] = ['npm', 'test'];
        }
        foreach ($argvs as $argv) {
            $result = $this->node->run($path, $argv);
            if (!$result->successful()) {
                return [
                    sprintf('Build gate failed: "%s" exited %d in the Node container. The working copy keeps the changes so you can read them.', implode(' ', $argv), $result->exitCode),
                    trim($result->stdout . "\n" . $result->stderr),
                    $this->undoHint($path),
                ];
            }
        }

        return null;
    }

    /** Whether the app's package.json defines an npm test script. */
    private function hasNpmTestScript(string $path): bool
    {
        $packageFile = $path . '/package.json';
        if (!is_file($packageFile)) {
            return false;
        }
        $package = json_decode((string) file_get_contents($packageFile), true);
        $scripts = is_array($package) ? ($package['scripts'] ?? null) : null;

        return is_array($scripts) && array_key_exists('test', $scripts);
    }

    /**
     * The Tailwind 3 to 4 hop. It runs the official @tailwindcss/upgrade tool
     * in the Node container, then normalizes package.json itself: the tool
     * rewrites the CSS and the config, Booster owns the dependency pins.
     */
    private function runTailwindHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        if ($this->node === null) {
            throw new ToolError('The Tailwind hop needs a Node runner, but this Booster has none configured.');
        }
        $toolVersion = $this->registry()->tailwindUpgradeVersion();
        $package = '@tailwindcss/upgrade@' . $toolVersion;
        if ($options->dryRun) {
            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], [
                sprintf('Dry run: would run npx -y %s --force in the Node container, then normalize package.json (pin tailwindcss to %s, add the matching Vite or PostCSS plugin, remove autoprefixer and postcss-import).', $package, $this->registry()->tailwindVersion()),
                ...$hop->notes,
            ]);
        }

        // --force: the tool refuses a dirty tree, and its check needs git, which the
        // slim Node image lacks. Booster started from a clean tree and never commits,
        // so earlier hops' edits are expected here and the undo line covers them all.
        $tool = $this->node->run($path, ['npx', '-y', $package, '--force']);
        if (!$tool->successful()) {
            $output = trim($tool->stdout . "\n" . $tool->stderr);
            $messages = [sprintf('The Tailwind upgrade tool failed: "npx -y %s --force" exited %d. The working copy keeps whatever it wrote, so you can read it.', $package, $tool->exitCode)];
            if (self::onlyNpmNotices($output)) {
                $messages[] = sprintf(
                    'The tool printed nothing, which usually means npx could not install it in the Node container. Try it by hand: docker run --rm -v "<app>:/app" -w /app %s npx -y %s --force',
                    NodeRunner::imageTag((int) $this->registry()->nodePinTarget()),
                    $package,
                );
            }
            if ($output !== '') {
                $messages[] = $output;
            }
            $messages[] = $this->undoHint($path);

            return new StepResult($step->number, $hop->id, StepResult::ERROR, [], $messages);
        }

        [$changes, $files] = $this->applyTailwindPackages($path);
        if ($this->usesVite($path)) {
            [$viteChanges, $viteFiles] = $this->wireTailwindVitePlugin($path);
            $changes = [...$changes, ...$viteChanges];
            $files = [...$files, ...$viteFiles];
        }
        if ($changes === []) {
            $changes[] = 'The upgrade tool ran, but package.json already matched the Tailwind 4 pins.';
        } else {
            // The tool installed its own pins; Booster's edits came after, so the
            // lock must catch up before the build gate's npm ci can pass.
            $syncFailure = $this->syncNpmLock($this->node, $path, $peerNotes);
            if ($syncFailure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::ERROR, $files, [...$changes, ...$syncFailure]);
            }
            $changes = [...$changes, self::NPM_LOCK_SYNCED, ...$peerNotes];
        }

        if (!$options->skipGate) {
            $buildFailure = $this->runBuildGate($path);
            if ($buildFailure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$buildFailure]);
            }
            $gate = $this->runGate($step, $path, $options, $baseline);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$gate->lines]);
            }
            $changes = [...$changes, ...$gate->lines, 'Gate passed: npm ci, npm run build and the tests are green.'];
        } else {
            $changes[] = 'Gate skipped. Run npm ci, npm run build and the tests before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $files, [...$changes, ...$hop->notes]);
    }

    /**
     * The Vite major hop. It pins vite wherever it sits and raises the
     * Laravel and Vue plugin pins the app already carries to the majors in
     * the data file, then runs npm install in the Node container so the lock
     * and node_modules catch up.
     */
    private function runViteMajorHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        if ($this->node === null) {
            throw new ToolError('The Vite major hop needs a Node runner, but this Booster has none configured.');
        }
        [$changes, $files] = $this->applyViteMajorPackages($path, $options->dryRun);
        if ($options->dryRun) {
            if ($changes === []) {
                $changes[] = 'Dry run: nothing to pin: package.json already matches the Vite pins.';
            }
            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, $files, [...$changes, ...$hop->notes]);
        }

        if ($changes === []) {
            return new StepResult($step->number, $hop->id, StepResult::NOTHING_TO_DO, [], [
                'Nothing to do: package.json already matches the Vite pins, so the gate was skipped.',
                ...$hop->notes,
            ]);
        }

        $syncFailure = $this->syncNpmLock($this->node, $path, $peerNotes);
        if ($syncFailure !== null) {
            return new StepResult($step->number, $hop->id, StepResult::ERROR, $files, $syncFailure);
        }
        $changes = [...$changes, self::NPM_LOCK_SYNCED, ...$peerNotes];

        if (!$options->skipGate) {
            $buildFailure = $this->runBuildGate($path);
            if ($buildFailure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$buildFailure]);
            }
            $gate = $this->runGate($step, $path, $options, $baseline);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$gate->lines]);
            }
            $changes = [...$changes, ...$gate->lines, 'Gate passed: npm ci, npm run build and the tests are green.'];
        } else {
            $changes[] = 'Gate skipped. Run npm ci, npm run build and the tests before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $files, [...$changes, ...$hop->notes]);
    }

    /**
     * The TypeScript major hop. It pins typescript (and vue-tsc, when the app
     * has it) to the majors in the hop data, then gates on the build and the
     * tests like the Tailwind hop; the type check is a person's job.
     */
    private function runTypescriptMajorHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        if ($this->node === null) {
            throw new ToolError('The TypeScript hop needs a Node runner, but this Booster has none configured.');
        }
        $typescript = $this->registry()->typescriptVersion();
        if ($options->dryRun) {
            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, [], [
                sprintf('Dry run: would pin typescript to %s in package.json (and vue-tsc to %s when the app has it), raise %s when the app lists an older one, then gate on the build and the tests.', $typescript, $this->registry()->vueTscVersion(), implode(', ', array_map(static fn(string $name, string $pin): string => $name . ' to ' . $pin, array_keys($this->registry()->typescriptCompanionPins()), $this->registry()->typescriptCompanionPins()))),
                ...$hop->notes,
            ]);
        }

        [$changes, $files] = $this->applyTypescriptPackages($path);
        if ($changes === []) {
            $changes[] = 'package.json already matched the TypeScript pins.';
        } else {
            $syncFailure = $this->syncNpmLock($this->node, $path, $peerNotes);
            if ($syncFailure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::ERROR, $files, [...$changes, ...$syncFailure]);
            }
            $changes = [...$changes, self::NPM_LOCK_SYNCED, ...$peerNotes];
        }

        if (!$options->skipGate) {
            $buildFailure = $this->runBuildGate($path);
            if ($buildFailure !== null) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$buildFailure]);
            }
            $gate = $this->runGate($step, $path, $options, $baseline);
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$gate->lines]);
            }
            $changes = [...$changes, ...$gate->lines, 'Gate passed: npm ci, npm run build and the tests are green.'];
        } else {
            $changes[] = 'Gate skipped. Run npm ci, npm run build and the tests before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $files, [...$changes, ...$hop->notes]);
    }

    /**
     * Pins vite wherever it sits and raises the Laravel and Vue plugin pins
     * the app already carries, reporting each change. A constraint that
     * already floors at or above the target stays; in a dry run nothing is
     * written and each pin is reported as what it would be.
     *
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>} what changed and which files
     */
    private function applyViteMajorPackages(string $path, bool $dryRun): array
    {
        $changes = [];
        $files = [];
        $packageFile = $path . '/package.json';
        if (!is_file($packageFile)) {
            return [$changes, $files];
        }
        $package = json_decode((string) file_get_contents($packageFile), true);
        if (!is_array($package)) {
            throw new ToolError(sprintf('package.json is not valid JSON: %s', $packageFile));
        }
        $registry = $this->registry();
        $pins = [
            'vite' => $registry->viteVersion(),
            'laravel-vite-plugin' => $registry->laravelVitePluginVersion(),
            '@vitejs/plugin-vue' => $registry->vuePluginVersion(),
        ];
        $edited = false;
        foreach (['dependencies', 'devDependencies'] as $section) {
            if (!is_array($package[$section] ?? null)) {
                continue;
            }
            foreach ($pins as $name => $pin) {
                $current = $package[$section][$name] ?? null;
                if (!is_string($current) || self::atOrAboveFloor($current, $pin)) {
                    continue;
                }
                if ($dryRun) {
                    $changes[] = sprintf('Dry run: would set package.json %s %s to %s.', $section, $name, $pin);
                } else {
                    $package[$section][$name] = $pin;
                    $changes[] = sprintf('package.json: %s %s to %s.', $section, $name, $pin);
                    $edited = true;
                }
                $files[] = ['file' => 'package.json', 'diff' => $name . ' to ' . $pin];
            }
        }
        if (!$dryRun && $edited) {
            file_put_contents($packageFile, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }

        return [$changes, $files];
    }

    /**
     * Writes the Vite shape into the app.
     *
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>} what changed and which files
     */
    private function applyMixToVite(string $path, MixBuild $build): array
    {
        $changes = [];
        $files = [];
        $mixFile = $path . '/' . MixFile::FILE;

        $config = $this->viteConfig($build);
        $configFile = $path . '/vite.config.js';
        if (!is_file($configFile) || (string) file_get_contents($configFile) !== $config) {
            file_put_contents($configFile, $config);
            $changes[] = 'vite.config.js: written with the laravel-vite-plugin inputs from ' . MixFile::FILE . ($build->vue ? ' plus @vitejs/plugin-vue' : '') . '.';
            $files[] = ['file' => 'vite.config.js', 'diff' => 'written'];
        }

        $packageFile = $path . '/package.json';
        if (is_file($packageFile)) {
            $package = json_decode((string) file_get_contents($packageFile), true);
            if (!is_array($package)) {
                throw new ToolError(sprintf('package.json is not valid JSON: %s', $packageFile));
            }
            $edited = false;
            foreach (['dependencies', 'devDependencies'] as $section) {
                if (is_array($package[$section] ?? null) && array_key_exists('laravel-mix', $package[$section])) {
                    unset($package[$section]['laravel-mix']);
                    $changes[] = 'package.json: removed laravel-mix from ' . $section . '.';
                    $edited = true;
                }
            }
            $registry = $this->registry();
            foreach ([
                'vite' => $registry->viteVersion(),
                'laravel-vite-plugin' => $registry->laravelVitePluginVersion(),
            ] as $name => $version) {
                if (($package['devDependencies'][$name] ?? null) !== $version) {
                    $package['devDependencies'][$name] = $version;
                    $changes[] = 'package.json: devDependencies ' . $name . ' to ' . $version . '.';
                    $edited = true;
                }
            }
            if ($build->vue && ($package['devDependencies']['@vitejs/plugin-vue'] ?? null) !== $registry->vuePluginVersion()) {
                $package['devDependencies']['@vitejs/plugin-vue'] = $registry->vuePluginVersion();
                $changes[] = 'package.json: devDependencies @vitejs/plugin-vue to ' . $registry->vuePluginVersion() . '.';
                $edited = true;
            }
            foreach (['dev' => 'vite', 'build' => 'vite build'] as $script => $command) {
                if (($package['scripts'][$script] ?? null) !== $command) {
                    $package['scripts'][$script] = $command;
                    $changes[] = 'package.json: scripts.' . $script . ' to ' . $command . '.';
                    $edited = true;
                }
            }
            if (($package['type'] ?? null) !== 'module') {
                $package['type'] = 'module';
                $changes[] = 'package.json: type to module.';
                $edited = true;
            }
            if ($edited) {
                file_put_contents($packageFile, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                $files[] = ['file' => 'package.json', 'diff' => 'swapped laravel-mix for vite and laravel-vite-plugin'];
            }
        }

        $envFile = $path . '/.env.example';
        if (is_file($envFile)) {
            $lines = explode("\n", (string) file_get_contents($envFile));
            $renamed = 0;
            foreach ($lines as $i => $line) {
                if (str_starts_with($line, 'MIX_')) {
                    $lines[$i] = 'VITE_' . substr($line, 4);
                    $renamed++;
                }
            }
            if ($renamed > 0) {
                file_put_contents($envFile, implode("\n", $lines));
                $changes[] = '.env.example: renamed ' . $renamed . ' MIX_ key' . ($renamed === 1 ? '' : 's') . ' to VITE_.';
                $files[] = ['file' => '.env.example', 'diff' => 'MIX_ keys to VITE_'];
            }
        }

        $this->rewriteBlade($path, $build, $changes, $files);

        unlink($mixFile);
        $changes[] = MixFile::FILE . ': deleted.';
        $files[] = ['file' => MixFile::FILE, 'diff' => 'deleted'];

        return [$changes, $files];
    }

    /**
     * Rewrites Blade mix() script and link tags into one @vite([...]) line per
     * layout, but only when every referenced asset maps to a Mix entry. A file
     * that cannot be moved cleanly is left untouched and earns a manual note.
     *
     * @param list<string>                           $changes
     * @param list<array{file: string, diff: string}> $files
     */
    private function rewriteBlade(string $path, MixBuild $build, array &$changes, array &$files): void
    {
        $map = $build->outputMap();
        foreach ($this->bladeFiles($path . '/resources/views') as $file) {
            $content = (string) file_get_contents($file);
            $tagRefs = self::mixTagRefs($content);
            if ($tagRefs === []) {
                continue;
            }
            // Files that cannot be moved cleanly are left untouched here;
            // bladeNotes() reports them once, in the step result.
            $bareRefs = self::bareMixRefs($content);
            $unmapped = array_values(array_diff($tagRefs, array_keys($map)));
            if ($unmapped !== [] || $bareRefs !== []) {
                continue;
            }
            $inputs = [];
            foreach ($tagRefs as $ref) {
                $input = $map[$ref];
                if (!in_array($input, $inputs, true)) {
                    $inputs[] = $input;
                }
            }
            $directive = '@vite([' . implode(', ', array_map(static fn(string $input): string => "'" . $input . "'", $inputs)) . '])';
            $first = true;
            $rewritten = preg_replace_callback(self::MIX_TAG, static function (array $m) use (&$first, $directive): string {
                if (!$first) {
                    return '';
                }
                $first = false;
                // Groups 1 to 8 are guaranteed by MIX_TAG; PHPStan cannot see
                // through the pattern, so the lookups default to empty.
                $isScript = ($m[2] ?? '') !== '';

                return ($isScript ? ($m[1] ?? '') : ($m[5] ?? '')) . $directive . ($isScript ? ($m[4] ?? '') : ($m[8] ?? ''));
            }, $content);
            if ($rewritten === null || $rewritten === $content) {
                $changes[] = sprintf('%s: Booster could not rewrite the mix() tags; move them by hand.', $this->relative($path, $file));

                continue;
            }
            file_put_contents($file, $rewritten);
            $changes[] = $this->relative($path, $file) . ': mix() tags replaced with ' . $directive . '.';
            $files[] = ['file' => $this->relative($path, $file), 'diff' => 'mix() tags to @vite'];
        }
    }

    /**
     * Manual notes about Blade files Booster will not touch: references with no
     * matching Mix entry, or mix() calls that are not plain script or link tags.
     *
     * @return list<string>
     */
    private function bladeNotes(string $path, MixBuild $build): array
    {
        $map = $build->outputMap();
        $notes = [];
        foreach ($this->bladeFiles($path . '/resources/views') as $file) {
            $content = (string) file_get_contents($file);
            $tagRefs = self::mixTagRefs($content);
            if ($tagRefs === []) {
                continue;
            }
            $bareRefs = self::bareMixRefs($content);
            $unmapped = array_values(array_diff($tagRefs, array_keys($map)));
            if ($unmapped === [] && $bareRefs === []) {
                continue;
            }
            $reason = $unmapped !== [] ? 'references an asset with no matching entry in ' . MixFile::FILE : 'has a mix() call that is not a plain script or link tag';
            $notes[] = sprintf('%s: mix(%s) %s; move it by hand.', $this->relative($path, $file), implode("', '", $tagRefs), $reason);
        }

        return $notes;
    }

    /**
     * Files that still call withoutMix(); the helper becomes withoutVite() and
     * Booster does not rename it on your behalf.
     *
     * @return list<string>
     */
    private function withoutMixNotes(string $path): array
    {
        $notes = [];
        foreach ($this->withoutMixFiles($path) as $file) {
            $notes[] = $file . ': replace withoutMix() with withoutVite() by hand.';
        }

        return $notes;
    }

    /**
     * @return list<string>
     */
    private function withoutMixFiles(string $path): array
    {
        $hits = [];
        foreach ($this->phpFiles($path) as $relative => $absolute) {
            if (str_contains((string) file_get_contents($absolute), 'withoutMix(')) {
                $hits[] = $relative;
            }
        }
        sort($hits);

        return $hits;
    }

    /**
     * The vite.config.js the hop writes: the Mix entries as laravel-vite-plugin
     * inputs, plus the Vue plugin when the Mix file compiled components.
     */
    private function viteConfig(MixBuild $build): string
    {
        $imports = "import { defineConfig } from 'vite';\nimport laravel from 'laravel-vite-plugin';\n";
        $plugins = ['        laravel({', '            input: [', ...array_map(static fn(string $input): string => "                '" . $input . "'", $build->inputs()), '            ]', '            refresh: true', '        })'];
        if ($build->vue) {
            $imports .= "import vue from '@vitejs/plugin-vue';\n";
            $plugins[] = '        vue()';
        }
        $body = [];
        foreach ($plugins as $i => $line) {
            $body[] = $line . ($i < count($plugins) - 1 ? ',' : '');
        }

        return $imports
            . "\n"
            . "export default defineConfig({\n    plugins: [\n"
            . implode("\n", $body)
            . "\n    ],\n});\n";
    }

    /**
     * Every mix() reference inside a script or link tag, in document order.
     *
     * @return list<string>
     */
    private static function mixTagRefs(string $content): array
    {
        $refs = [];
        if (preg_match_all(self::MIX_TAG, $content, $matches, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($matches[0] as $i => $match) {
                $refs[] = [$match[1], $matches[2][$i][1] === -1 ? $matches[7][$i][0] : $matches[3][$i][0]];
            }
        }
        sort($refs);

        return array_map(static fn(array $ref): string => $ref[1], $refs);
    }

    /**
     * mix() references that sit outside any script or link tag.
     *
     * @return list<string>
     */
    private static function bareMixRefs(string $content): array
    {
        $ranges = [];
        if (preg_match_all(self::MIX_TAG, $content, $matches, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($matches[0] as $match) {
                $ranges[] = [$match[1], $match[1] + strlen($match[0])];
            }
        }
        $bare = [];
        if (preg_match_all('/\{\{\s*mix\(\s*([\'"])([^\'"]+)\1\s*\)\s*\}\}/', $content, $calls, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($calls[0] as $i => $call) {
                $inside = false;
                foreach ($ranges as [$start, $end]) {
                    if ($call[1] >= $start && $call[1] < $end) {
                        $inside = true;

                        break;
                    }
                }
                if (!$inside) {
                    $bare[] = $calls[2][$i][0];
                }
            }
        }

        return $bare;
    }

    /**
     * @return list<string> absolute paths, sorted
     */
    private function bladeFiles(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    /**
     * PHP files outside vendor/, node_modules/, public/ and storage/.
     *
     * @return array<string, string> relative path to absolute path
     */
    private function phpFiles(string $path): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $relative = $this->relative($path, $file->getPathname());
            foreach (['.git/', 'vendor/', 'node_modules/', 'public/', 'storage/', 'bootstrap/cache/'] as $skip) {
                if (str_starts_with($relative, $skip)) {
                    continue 2;
                }
            }
            $files[$relative] = $file->getPathname();
        }

        return $files;
    }

    private function relative(string $base, string $file): string
    {
        $base = str_replace('\\', '/', rtrim($base, '/\\'));
        $file = str_replace('\\', '/', $file);

        return substr($file, strlen($base) + 1);
    }

    /**
     * A script tag whose src is a Blade mix() call, or a link tag whose href
     * is one. Groups 1 to 4 belong to the script branch (indent, quote, asset
     * reference, trailing newline); groups 5 to 8 are the same for the link
     * branch. The quote group can never be empty when its branch matched, so
     * it doubles as the branch discriminator. The lookbehind keeps data-src
     * and data-href out.
     */
    private const MIX_TAG = '/(^[ \t]*)<script\b[^>]*(?<![\w-])src="\{\{\s*mix\(\s*(\x27|\x22)([^\x27\x22]+)\2\s*\)\s*\}\}"[^>]*>\s*<\/script>[ \t]*(\r?\n)?|(^[ \t]*)<link\b[^>]*(?<![\w-])href="\{\{\s*mix\(\s*(\x27|\x22)([^\x27\x22]+)\6\s*\)\s*\}\}"[^>]*>[ \t]*(\r?\n)?/m';

    /**
     * Applies the hop's package.json values and .nvmrc pin.
     *
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>} what changed and which files
     */
    private function applyNodeChanges(Hop $hop, string $path): array
    {
        $changes = [];
        $files = [];
        $packageFile = $path . '/package.json';

        if (is_file($packageFile)) {
            $package = json_decode((string) file_get_contents($packageFile), true);
            if (!is_array($package)) {
                throw new ToolError(sprintf('package.json is not valid JSON: %s', $packageFile));
            }
            $edited = false;
            foreach ($hop->npmSet as $key => $value) {
                if (self::getNested($package, $key) !== $value) {
                    $package = self::setNested($package, $key, $value);
                    $changes[] = 'package.json: ' . $key . ' to ' . $value;
                    $files[] = ['file' => 'package.json', 'diff' => $key . ' to ' . $value];
                    $edited = true;
                }
            }
            foreach ($hop->npmSetIfPresent as $key => $value) {
                [$section, $name] = self::splitDependencyKey($key);
                if ($section === null || !array_key_exists($name, $package[$section] ?? [])) {
                    continue;
                }
                if (self::getNested($package, $key) !== $value) {
                    $package = self::setNested($package, $key, $value);
                    $changes[] = 'package.json: ' . $key . ' to ' . $value;
                    $files[] = ['file' => 'package.json', 'diff' => $key . ' to ' . $value];
                    $edited = true;
                }
            }
            foreach ($hop->npmRemove as $name) {
                foreach (['dependencies', 'devDependencies'] as $section) {
                    if (is_array($package[$section] ?? null) && array_key_exists($name, $package[$section])) {
                        unset($package[$section][$name]);
                        $changes[] = 'package.json: removed ' . $name . ' from ' . $section;
                        $files[] = ['file' => 'package.json', 'diff' => 'removed ' . $name . ' from ' . $section];
                        $edited = true;
                    }
                }
            }
            if ($edited) {
                file_put_contents($packageFile, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            }
        }

        if ($hop->pinNode) {
            $nvmrc = $path . '/.nvmrc';
            if (!is_file($nvmrc) || trim((string) file_get_contents($nvmrc)) !== $hop->to) {
                file_put_contents($nvmrc, $hop->to . "\n");
                $changes[] = '.nvmrc: ' . $hop->to;
                $files[] = ['file' => '.nvmrc', 'diff' => 'pins ' . $hop->to];
            }
        }

        return [$changes, $files];
    }

    /**
     * Normalizes package.json for Tailwind 4 after the upgrade tool ran: pin
     * tailwindcss wherever it sits, add the Vite or PostCSS plugin, remove
     * autoprefixer and postcss-import, which Tailwind 4 folds in.
     *
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>} what changed and which files
     */
    private function applyTailwindPackages(string $path): array
    {
        $changes = [];
        $files = [];
        $packageFile = $path . '/package.json';
        $package = json_decode((string) file_get_contents($packageFile), true);
        if (!is_array($package)) {
            throw new ToolError(sprintf('package.json is not valid JSON: %s', $packageFile));
        }
        $pin = $this->registry()->tailwindVersion();
        $edited = false;
        foreach (['dependencies', 'devDependencies'] as $section) {
            if (!is_array($package[$section] ?? null)) {
                continue;
            }
            if (array_key_exists('tailwindcss', $package[$section]) && $package[$section]['tailwindcss'] !== $pin) {
                $package[$section]['tailwindcss'] = $pin;
                $changes[] = 'package.json: ' . $section . ' tailwindcss to ' . $pin . '.';
                $edited = true;
            }
            foreach (['autoprefixer', 'postcss-import'] as $obsolete) {
                if (array_key_exists($obsolete, $package[$section])) {
                    unset($package[$section][$obsolete]);
                    $changes[] = 'package.json: removed ' . $obsolete . ' from ' . $section . ', which Tailwind 4 folds in.';
                    $edited = true;
                }
            }
        }
        if (!array_key_exists('tailwindcss', $package['dependencies'] ?? []) && !array_key_exists('tailwindcss', $package['devDependencies'] ?? [])) {
            $package['devDependencies']['tailwindcss'] = $pin;
            $changes[] = 'package.json: devDependencies tailwindcss to ' . $pin . '.';
            $edited = true;
        }
        $plugin = $this->usesVite($path) ? '@tailwindcss/vite' : '@tailwindcss/postcss';
        if (($package['devDependencies'][$plugin] ?? null) !== $pin) {
            $package['devDependencies'][$plugin] = $pin;
            $changes[] = 'package.json: devDependencies ' . $plugin . ' to ' . $pin . '.';
            $edited = true;
        }
        if ($edited) {
            file_put_contents($packageFile, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $files[] = ['file' => 'package.json', 'diff' => 'pinned tailwindcss to ' . $pin . ' and added ' . $plugin];
        }

        return [$changes, $files];
    }

    /**
     * Normalizes package.json for the TypeScript major: pin typescript
     * wherever it sits, and vue-tsc to its pin when the app lists it. A fresh
     * add is a human decision, so nothing is installed that was not there.
     *
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>} what changed and which files
     */
    private function applyTypescriptPackages(string $path): array
    {
        $changes = [];
        $files = [];
        $packageFile = $path . '/package.json';
        $package = json_decode((string) file_get_contents($packageFile), true);
        if (!is_array($package)) {
            throw new ToolError(sprintf('package.json is not valid JSON: %s', $packageFile));
        }
        $typescript = $this->registry()->typescriptVersion();
        $vueTsc = $this->registry()->vueTscVersion();
        $edited = false;
        $vueTscPinned = false;
        $companions = [];
        foreach (['dependencies', 'devDependencies'] as $section) {
            if (!is_array($package[$section] ?? null)) {
                continue;
            }
            if (array_key_exists('typescript', $package[$section]) && $package[$section]['typescript'] !== $typescript) {
                $package[$section]['typescript'] = $typescript;
                $changes[] = 'package.json: ' . $section . ' typescript to ' . $typescript . '.';
                $edited = true;
            }
            if (array_key_exists('vue-tsc', $package[$section]) && $package[$section]['vue-tsc'] !== $vueTsc) {
                $package[$section]['vue-tsc'] = $vueTsc;
                $changes[] = 'package.json: ' . $section . ' vue-tsc to ' . $vueTsc . '.';
                $edited = true;
                $vueTscPinned = true;
            }
            // Companions whose older releases refuse the new vue-tsc as a peer:
            // npm install only warns once, and the next hop's install fails.
            foreach ($this->registry()->typescriptCompanionPins() as $name => $pin) {
                $current = $package[$section][$name] ?? null;
                if (is_string($current) && HopDataRefresher::floorsBelow($current, $pin)) {
                    $package[$section][$name] = $pin;
                    $changes[] = 'package.json: ' . $section . ' ' . $name . ' to ' . $pin . ' (older releases refuse the new vue-tsc as a peer).';
                    $edited = true;
                    $companions[] = $name . ' to ' . $pin;
                }
            }
        }
        if ($edited) {
            file_put_contents($packageFile, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            $diff = 'pinned typescript to ' . $typescript;
            if ($vueTscPinned) {
                $diff .= ' and vue-tsc to ' . $vueTsc;
            }
            if ($companions !== []) {
                $diff .= ', raised ' . implode(', ', $companions);
            }
            $files[] = ['file' => 'package.json', 'diff' => $diff];
        }

        return [$changes, $files];
    }

    /**
     * Wires the @tailwindcss/vite plugin into the Vite config when Tailwind 3
     * was fed through an inline css.postcss block there, the way the Laravel
     * starter kits of early 2025 did it; the upgrade tool only migrates
     * postcss.config files, so the build would still import tailwindcss and
     * autoprefixer as PostCSS plugins (found on a real app, 2026-11-06).
     *
     * Only that exact shape is rewritten: the imports of tailwindcss (and
     * autoprefixer), and a css block holding nothing but those PostCSS
     * plugins. Anything else that still imports them gets a MANUAL line.
     *
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>} what changed and which files
     */
    private function wireTailwindVitePlugin(string $path): array
    {
        $name = null;
        foreach (['vite.config.ts', 'vite.config.js', 'vite.config.mts', 'vite.config.mjs'] as $candidate) {
            if (is_file($path . '/' . $candidate)) {
                $name = $candidate;
                break;
            }
        }
        if ($name === null) {
            return [[], []];
        }
        $source = (string) file_get_contents($path . '/' . $name);
        if (str_contains($source, '@tailwindcss/vite')) {
            return [[], []];
        }
        $importsTailwind = preg_match('/^import\s+(\w+)\s+from\s+([\'"])tailwindcss\2;?[ \t]*\r?\n/m', $source, $tw) === 1;
        $importsPrefixer = preg_match('/^import\s+(\w+)\s+from\s+([\'"])autoprefixer\2;?[ \t]*\r?\n/m', $source, $ap) === 1;
        if (!$importsTailwind && !$importsPrefixer) {
            return [[], []];
        }
        $manual = [sprintf('MANUAL: %s still imports tailwindcss or autoprefixer as PostCSS plugins; replace them with the tailwindcss() plugin from @tailwindcss/vite in its plugins list.', $name)];
        if (!$importsTailwind) {
            return [$manual, []];
        }
        $plugins = preg_quote($tw[1], '/') . ($importsPrefixer ? '(?:\s*,\s*' . preg_quote($ap[1], '/') . ')?' : '');
        $cssBlock = '/\r?\n[ \t]*css:\s*\{\s*postcss:\s*\{\s*plugins:\s*\[\s*' . $plugins . '\s*,?\s*\]\s*,?\s*\}\s*,?\s*\}\s*,?(?=\s*\r?\n)/';
        if (preg_match_all($cssBlock, $source) !== 1) {
            return [$manual, []];
        }
        $rewritten = (string) preg_replace($cssBlock, '', $source, 1);
        if (preg_match('/\bplugins:\s*\[([ \t]*\r?\n([ \t]*))?/', $rewritten, $open, PREG_OFFSET_CAPTURE) !== 1) {
            return [$manual, []];
        }
        $indent = isset($open[2]) ? $open[2][0] : '';
        $at = $open[0][1] + strlen($open[0][0]);
        $insert = isset($open[2]) ? $tw[1] . "(),\n" . $indent : $tw[1] . '(), ';
        $rewritten = substr($rewritten, 0, $at) . $insert . substr($rewritten, $at);
        $rewritten = str_replace($tw[0], 'import ' . $tw[1] . ' from ' . $tw[2] . '@tailwindcss/vite' . $tw[2] . ";\n", $rewritten);
        if ($importsPrefixer) {
            $rewritten = str_replace($ap[0], '', $rewritten);
        }
        file_put_contents($path . '/' . $name, $rewritten);

        return [
            [sprintf('%s: the Tailwind PostCSS block became the %s() plugin from @tailwindcss/vite.', $name, $tw[1])],
            [['file' => $name, 'diff' => 'moved Tailwind from css.postcss to the @tailwindcss/vite plugin']],
        ];
    }

    /**
     * The app builds with Vite: a vite.config.js or vite.config.ts exists, or
     * package.json depends on vite. Decides which Tailwind 4 plugin to pin.
     */
    private function usesVite(string $path): bool
    {
        if (is_file($path . '/vite.config.js') || is_file($path . '/vite.config.ts')) {
            return true;
        }
        $package = json_decode((string) file_get_contents($path . '/package.json'), true);
        if (!is_array($package)) {
            return false;
        }
        foreach (['dependencies', 'devDependencies'] as $section) {
            if (array_key_exists('vite', $package[$section] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The Inertia constraint raises a Laravel hop performs for an Inertia/Vue
     * app, or empty when the hop or the app does not qualify.
     *
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>}
     */
    private function inertiaChangesFor(Hop $hop, PlanStep $step, Plan $plan, bool $dryRun): array
    {
        if ($hop->kind !== HopKind::Laravel || $plan->project->type !== AppType::LaravelInertiaVue || $step->laravelAfter === null) {
            return [[], []];
        }

        return $this->applyInertiaChanges($plan->project->path, $this->registry()->inertiaChanges($step->laravelAfter), $dryRun);
    }

    /**
     * Raises the Inertia constraints an app already carries toward $wanted.
     * Only packages the app has are touched: a Vue 2 app never gains
     * @inertiajs/vue3, and a fresh add is a human decision.
     *
     * @param array{composer: array<string, string>, npm: array<string, string>} $wanted
     * @return array{0: list<string>, 1: list<array{file: string, diff: string}>}
     */
    private function applyInertiaChanges(string $path, array $wanted, bool $dryRun): array
    {
        $changes = [];
        $files = [];

        $composerFile = $path . '/composer.json';
        if (is_file($composerFile)) {
            $composer = json_decode((string) file_get_contents($composerFile), true);
            if (is_array($composer)) {
                $edited = false;
                foreach ($wanted['composer'] as $package => $target) {
                    $current = $composer['require'][$package] ?? null;
                    if (!is_string($current) || self::atOrAboveFloor($current, $target)) {
                        continue;
                    }
                    if ($dryRun) {
                        $changes[] = sprintf('Dry run: would set %s to %s in require.', $package, $target);
                    } else {
                        $composer['require'][$package] = $target;
                        $changes[] = sprintf('Set %s to %s in require.', $package, $target);
                        $edited = true;
                    }
                    $files[] = ['file' => 'composer.json', 'diff' => $package . ' to ' . $target];
                }
                if ($edited) {
                    file_put_contents($composerFile, json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                }
            }
        }

        $packageFile = $path . '/package.json';
        if (is_file($packageFile)) {
            $package = json_decode((string) file_get_contents($packageFile), true);
            if (is_array($package)) {
                $edited = false;
                foreach ($wanted['npm'] as $name => $target) {
                    $section = array_key_exists($name, $package['dependencies'] ?? []) ? 'dependencies' : 'devDependencies';
                    $current = $package[$section][$name] ?? null;
                    if (!is_string($current) || self::atOrAboveFloor($current, $target)) {
                        continue;
                    }
                    if ($dryRun) {
                        $changes[] = sprintf('Dry run: would set package.json %s %s to %s.', $section, $name, $target);
                    } else {
                        $package[$section][$name] = $target;
                        $changes[] = sprintf('package.json: %s %s to %s.', $section, $name, $target);
                        $edited = true;
                    }
                    $files[] = ['file' => 'package.json', 'diff' => $name . ' to ' . $target];
                }
                if ($edited) {
                    file_put_contents($packageFile, json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
                }
            }
        }

        return [$changes, $files];
    }

    /**
     * The Inertia 2 to 3 hop. It pins both Inertia packages at 3, installs
     * the new front end with npm ci, and lets the composer gate prove the app
     * still loads; the upgrade guide's breaking changes stay manual lines in
     * the hop's notes.
     */
    private function runInertiaHop(PlanStep $step, string $path, RunOptions $options, BaselineResult $baseline): StepResult
    {
        $hop = $step->hop;
        [$changes, $files] = $this->applyInertiaChanges($path, $this->registry()->inertiaChangesNext(), $options->dryRun);

        if ($options->dryRun) {
            if ($files === []) {
                $changes[] = 'Dry run: nothing to change; the Inertia constraints already floor at 3.';
            } else {
                $installs = [];
                if (self::fileTouched($files, 'package.json')) {
                    $installs[] = 'npm install';
                }
                if (self::fileTouched($files, 'composer.json')) {
                    $installs[] = 'composer update -W inertiajs/inertia-laravel';
                }
                $changes[] = 'Dry run: would install the new Inertia versions (' . implode(', ', $installs) . ').';
            }

            return new StepResult($step->number, $hop->id, StepResult::PREVIEWED, $files, [...$changes, ...$hop->notes]);
        }

        if ($files === []) {
            return new StepResult($step->number, $hop->id, StepResult::NOTHING_TO_DO, [], [
                'Nothing to do: the Inertia constraints already floor at 3, so the gate was skipped.',
                ...$hop->notes,
            ]);
        }

        if (self::fileTouched($files, 'package.json')) {
            if ($this->node === null) {
                $changes[] = 'No Node runner configured, so npm install did not run; run it yourself before relying on the front end.';
            } else {
                // npm install, not npm ci: the lock still names Inertia 2, and
                // npm ci refuses a lock that disagrees with package.json.
                $syncFailure = $this->syncNpmLock($this->node, $path, $peerNotes);
                if ($syncFailure !== null) {
                    return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$syncFailure]);
                }
                $changes = [...$changes, self::NPM_LOCK_SYNCED, ...$peerNotes];
            }
        }

        if (!$options->skipGate) {
            // The client moved a major (ESM only, removed APIs, a new page
            // payload), so the front end must build before the tests count;
            // otherwise public/build keeps the Inertia 2 client while the
            // server prints the Inertia 3 page (found on WELD, 2026-11-06).
            if ($this->node !== null && self::fileTouched($files, 'package.json')) {
                $buildFailure = $this->runBuildGate($path);
                if ($buildFailure !== null) {
                    return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$buildFailure]);
                }
                $changes[] = 'Build gate passed: npm ci and npm run build are green with the Inertia 3 client.';
            }
            $gate = $this->runGate($step, $path, $options, $baseline, $this->inertiaUpdatePackages($path));
            if (!$gate->passed) {
                return new StepResult($step->number, $hop->id, StepResult::GATE_FAILED, $files, [...$changes, ...$gate->lines]);
            }
            $changes = [...$changes, ...$gate->lines, $this->gatePassedLine($step->phpAfter, $this->stepGateKind($step, $baseline->gateKind))];
        } else {
            $changes[] = 'Gate skipped. Run the tests on PHP ' . ($step->phpAfter ?? '?') . ' before the next step.';
        }

        return new StepResult($step->number, $hop->id, StepResult::APPLIED, $files, [...$changes, ...$hop->notes]);
    }

    /**
     * The packages the Inertia 3 hop must refresh in the lock: the
     * inertia-laravel pin when the app requires it, empty otherwise so a
     * plain install keeps the unchanged lock honest.
     *
     * @return list<string>
     */
    private function inertiaUpdatePackages(string $path): array
    {
        $composerFile = $path . '/composer.json';
        if (!is_file($composerFile)) {
            return [];
        }
        $composer = json_decode((string) file_get_contents($composerFile), true);
        if (is_array($composer) && array_key_exists('inertiajs/inertia-laravel', $composer['require'] ?? [])) {
            return ['inertiajs/inertia-laravel'];
        }

        return [];
    }

    /**
     * Whether $files names $file among the files a change touched.
     *
     * @param list<array{file: string, diff: string}> $files
     */
    private static function fileTouched(array $files, string $name): bool
    {
        foreach ($files as $entry) {
            if ($entry['file'] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when $constraint already floors at or above the floor of $target,
     * so raising it would only narrow the range. A constraint with no usable
     * floor ("*" or unparseable) is raised, the way ComposerEditor treats it.
     */
    private static function atOrAboveFloor(string $current, string $target): bool
    {
        $floor = HopDataRefresher::lowestMajor($current);
        $targetFloor = HopDataRefresher::lowestMajor($target);
        if ($floor === null || $targetFloor === null) {
            return false;
        }

        return version_compare($floor, $targetFloor, '>=');
    }

    /**
     * @return list<string>|null failure messages, or null when the build passed
     */
    private function runBuildGate(string $path): ?array
    {
        if ($this->node === null) {
            return ['The build gate needs a Node runner, but this Booster has none configured.'];
        }
        foreach ([['npm', 'ci'], ['npm', 'run', 'build']] as $argv) {
            $result = $this->node->run($path, $argv);
            if (!$result->successful()) {
                return [
                    sprintf('Build gate failed: "%s" exited %d in the Node container. The working copy keeps the changes so you can read them.', implode(' ', $argv), $result->exitCode),
                    trim($result->stdout . "\n" . $result->stderr),
                    $this->undoHint($path),
                ];
            }
        }

        return null;
    }

    /**
     * What a node hop will change, in the order it changes it: set values,
     * set-if-present values, removals, then the .nvmrc pin.
     *
     * @return list<string>
     */
    private static function nodeChangePhrases(Hop $hop): array
    {
        $phrases = [];
        foreach ($hop->npmSet as $key => $value) {
            $phrases[] = 'set ' . self::npmName($key) . ' to ' . $value . ' in package.json';
        }
        foreach ($hop->npmSetIfPresent as $key => $value) {
            $phrases[] = 'set ' . self::npmName($key) . ' to ' . $value . ' in package.json if it is listed';
        }
        foreach ($hop->npmRemove as $name) {
            $phrases[] = 'remove ' . $name . ' from package.json';
        }
        if ($hop->pinNode) {
            $phrases[] = 'write .nvmrc with ' . $hop->to;
        }

        return $phrases;
    }

    /**
     * Why a node hop has nothing left to do: the set values already match,
     * the removed packages are absent, and the .nvmrc already pins.
     *
     * @return list<string>
     */
    private static function nodeAlreadyPhrases(Hop $hop): array
    {
        $phrases = [];
        if ($hop->npmSet !== []) {
            $parts = [];
            foreach ($hop->npmSet as $key => $value) {
                $parts[] = self::npmName($key) . ' to ' . $value;
            }
            $phrases[] = 'package.json already sets ' . implode(', ', $parts);
        }
        if ($hop->npmRemove !== []) {
            $phrases[] = 'package.json does not list ' . implode(', ', $hop->npmRemove);
        }
        if ($hop->pinNode) {
            $phrases[] = '.nvmrc already pins ' . $hop->to;
        }

        return $phrases;
    }

    /**
     * Join human phrases with commas and a final "and", the way a person
     * would read them out loud.
     *
     * @param list<string> $phrases
     */
    private static function joinPhrases(array $phrases): string
    {
        $count = count($phrases);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return $phrases[0];
        }
        if ($count === 2) {
            return $phrases[0] . ' and ' . $phrases[1];
        }

        return implode(', ', array_slice($phrases, 0, -1)) . ' and ' . $phrases[$count - 1];
    }

    /**
     * The package name behind a dot-path: "dependencies.vue" is "vue", while
     * "engines.node" stays "engines.node".
     */
    private static function npmName(string $key): string
    {
        [, $name] = self::splitDependencyKey($key);

        return $name;
    }

    /**
     * Split a dependency dot-path into its section and package name. A path
     * that is not a dependencies or devDependencies entry comes back with a
     * null section and the whole key as the name.
     *
     * @return array{0: ?string, 1: string}
     */
    private static function splitDependencyKey(string $key): array
    {
        foreach (['dependencies', 'devDependencies'] as $section) {
            $prefix = $section . '.';
            if (str_starts_with($key, $prefix)) {
                return [$section, substr($key, strlen($prefix))];
            }
        }

        return [null, $key];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return mixed
     */
    private static function getNested(array $data, string $dotPath): mixed
    {
        $current = $data;
        foreach (explode('.', $dotPath) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }

        return $current;
    }

    /**
     * @param array<string, mixed> $data
     * @param mixed                $value
     *
     * @return array<string, mixed>
     */
    private static function setNested(array $data, string $dotPath, mixed $value): array
    {
        $parts = explode('.', $dotPath);
        $target = &$data;
        foreach ($parts as $i => $part) {
            if ($i === count($parts) - 1) {
                $target[$part] = $value;
                break;
            }
            if (!isset($target[$part]) || !is_array($target[$part])) {
                $target[$part] = [];
            }
            $target = &$target[$part];
        }

        return $data;
    }

    /**
     * What runs in the gate when the user passed no --test-command. The app's
     * own suite wins: a composer "test" script, then PHPUnit or Pest when the
     * app declares one (a config file or a require line). An app with neither
     * gets the built-in syntax check instead of a missing vendor/bin/phpunit.
     */
    private function defaultTestCommand(string $path): string
    {
        $composer = is_file($path . '/composer.json') ? json_decode((string) file_get_contents($path . '/composer.json'), true) : null;
        $scripts = is_array($composer) && is_array($composer['scripts'] ?? null) ? $composer['scripts'] : [];
        if (array_key_exists('test', $scripts)) {
            return 'composer test';
        }
        foreach (['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'] as $config) {
            if (is_file($path . '/' . $config)) {
                return 'vendor/bin/phpunit';
            }
        }
        $packages = [];
        if (is_array($composer)) {
            foreach (['require-dev', 'require'] as $section) {
                if (is_array($composer[$section] ?? null)) {
                    $packages = [...$packages, ...array_keys($composer[$section])];
                }
            }
        }
        foreach (['phpunit/phpunit', 'pestphp/pest'] as $package) {
            if (in_array($package, $packages, true)) {
                return 'vendor/bin/phpunit';
            }
        }

        return self::SYNTAX_CHECK_COMMAND;
    }

    /**
     * Which gate this run uses, so the report can name it: the user's
     * --test-command, the app's own suite, or the built-in syntax check for
     * an app with no tests.
     */
    private function gateKind(RunOptions $options, string $path): string
    {
        if ($options->testCommand !== null) {
            return BaselineResult::GATE_CUSTOM;
        }
        // Mid-strangler, the app's own suite is the legacy half's.
        $suite = self::mounted($path) ? $path . '/legacy' : $path;

        return $this->defaultTestCommand($suite) === self::SYNTAX_CHECK_COMMAND
            ? BaselineResult::GATE_SYNTAX
            : BaselineResult::GATE_TESTS;
    }

    /**
     * The step's closing line for a green gate, named by what the gate ran.
     */
    private function gatePassedLine(?string $phpAfter, string $gateKind): string
    {
        $php = $phpAfter ?? '?';

        return match ($gateKind) {
            BaselineResult::GATE_SYNTAX => 'Gate passed: syntax check is clean on PHP ' . $php . '.',
            BaselineResult::GATE_CUSTOM => 'Gate passed: your test command passed on PHP ' . $php . '.',
            default => 'Gate passed: tests are green on PHP ' . $php . '.',
        };
    }

    /**
     * Why a red baseline stops the run, named by what the baseline ran.
     */
    private function baselineFailureReason(BaselineResult $baseline): string
    {
        if ($baseline->gateKind === BaselineResult::GATE_SYNTAX) {
            return sprintf('a PHP file does not parse on PHP %s before any change. Fix it or pass --allow-failing-baseline.', $baseline->php ?? '?');
        }

        return "the app's tests fail before any change. Fix them or pass --allow-failing-baseline.";
    }

    /**
     * The undo line for a failed step. "git checkout ." restores changed
     * tracked files; files this run created are untracked and survive that, so
     * when the working tree holds any they are named for "git clean" too. Only
     * paths absent from the start-of-run status are named, so a user's own
     * untracked files (--allow-dirty) stay out of the clean list. A directory
     * untracked at start keeps its single "dir/" entry when it gains files, so
     * it stays out too: name nothing you cannot prove this run created.
     *
     * Booster commits nothing between steps, so the line undoes the whole run,
     * passed steps included, and it says so (proof runs, 2026-11-20). The clean
     * paths are relative to the app folder, so they are right for an app that
     * sits below its git root too.
     */
    private function undoHint(string $path): string
    {
        $whole = 'This undoes everything this run changed, including earlier steps; commit after each passed step to keep them.';
        $created = array_values(array_diff($this->untrackedPaths($path), $this->startingUntracked));
        if ($created === []) {
            return 'Undo with: git checkout . (inside the app). ' . $whole;
        }

        return 'Undo with: git checkout . && git clean -fd -- ' . implode(' ', $created) . ' (inside the app). Run it in the app folder (the paths are relative to it). ' . $whole;
    }

    /**
     * Runs npm install in the Node container after Booster edited package.json,
     * so package-lock.json catches up before any npm ci (found on a real app,
     * 2026-11-06: npm ci refuses a lock that disagrees with package.json).
     *
     * When npm had to override a peer dependency to get there, $peerNotes gets
     * a MANUAL line per conflict: npm only warns this once, and the next plain
     * npm install refuses the same tree with ERESOLVE (also found 2026-11-06).
     *
     * @param list<string>|null $peerNotes set to the peer-override lines (empty when there were none)
     *
     * @param-out list<string> $peerNotes
     *
     * @return list<string>|null failure lines, or null when the install passed
     */
    private function syncNpmLock(NodeRunner $node, string $path, ?array &$peerNotes = null): ?array
    {
        $peerNotes = [];
        $install = $node->run($path, ['npm', 'install']);
        if ($install->successful()) {
            $peerNotes = self::peerOverrideNotes($install->stdout . "\n" . $install->stderr);

            return null;
        }

        return [
            sprintf('npm install failed: it exited %d in the Node container. The working copy keeps the pins, so you can read them.', $install->exitCode),
            trim($install->stdout . "\n" . $install->stderr),
            $this->undoHint($path),
        ];
    }

    /**
     * One MANUAL line per distinct peer conflict npm overrode during an
     * install ("npm warn ERESOLVE overriding peer dependency", then a
     * "peer[Optional] <wanted> from <package>" line).
     *
     * @return list<string>
     */
    private static function peerOverrideNotes(string $output): array
    {
        if (!str_contains($output, 'ERESOLVE overriding peer dependency')) {
            return [];
        }
        preg_match_all('/^npm warn\s+peer(?:Optional)?\s+(\S+)\s+from\s+(\S+)\s*$/m', $output, $matches, PREG_SET_ORDER);
        $notes = [];
        foreach ($matches as $match) {
            $notes[$match[2] . ' ' . $match[1]] = sprintf(
                'MANUAL: npm install had to override a peer dependency: %s asks for %s. The build passed, but the next plain npm install refuses this tree (ERESOLVE); raise %s to a release that accepts the new version.',
                $match[2],
                $match[1],
                self::npmPackageName($match[2]),
            );
        }
        if ($notes === []) {
            $notes[] = 'MANUAL: npm install had to override a peer dependency (ERESOLVE). The build passed, but the next plain npm install may refuse this tree; run it and raise the package that asks for the old version.';
        }

        return array_values($notes);
    }

    /** "prettier-plugin-organize-imports@4.1.0" or "@scope/name@1.2.3" to the bare package name. */
    private static function npmPackageName(string $spec): string
    {
        $at = strrpos($spec, '@');

        return $at > 0 ? substr($spec, 0, $at) : $spec;
    }

    /**
     * True when a tool's output is empty or only npm's own notices, which is how
     * npx looks when it never managed to install the package it was asked for.
     */
    private static function onlyNpmNotices(string $output): bool
    {
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && !str_starts_with($line, 'npm notice')) {
                return false;
            }
        }

        return true;
    }

    /**
     * The fingerprint of the app's composer files, so a step can tell whether
     * it changed what the app declares. Each entry is the file's md5, or null
     * when the file is absent or unreadable.
     *
     * @return array{json: ?string, lock: ?string}
     */
    private function composerFingerprint(string $path): array
    {
        return [
            'json' => self::fileFingerprint($path . '/composer.json'),
            'lock' => self::fileFingerprint($path . '/composer.lock'),
        ];
    }

    /** The md5 of one file, or null when it is absent or unreadable. */
    private static function fileFingerprint(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $hash = md5_file($file);

        return $hash === false ? null : $hash;
    }

    /**
     * The app's untracked paths from one git status, relative to the app
     * folder. Porcelain prints paths from the git root, so for an app in a
     * subfolder of its repository the folder's own prefix is stripped, and a
     * path outside the app gets one "../" per level.
     *
     * @return list<string>
     */
    private function untrackedPaths(string $path): array
    {
        $status = $this->processes->run(['git', '-C', $path, 'status', '--porcelain'], null, [], 60);
        $prefix = self::appPrefixInRepo($path);
        $paths = [];
        foreach (explode("\n", trim($status->stdout)) as $line) {
            if (str_starts_with($line, '?? ') && strlen($line) > 3) {
                $paths[] = self::relativeToApp(trim(substr($line, 3), '"'), $prefix);
            }
        }

        return $paths;
    }

    /**
     * The app folder's path inside its git repository with a trailing slash
     * ("src/"), or '' when the app is the repository root or no .git (a
     * folder, or the file a worktree or submodule has) sits above it.
     */
    private static function appPrefixInRepo(string $path): string
    {
        $app = realpath($path);
        if ($app === false) {
            return '';
        }
        $app = str_replace('\\', '/', $app);
        $dir = $app;
        while (!file_exists($dir . '/.git')) {
            $parent = dirname($dir);
            if ($parent === $dir) {
                return '';
            }
            $dir = $parent;
        }
        if ($dir === $app) {
            return '';
        }

        return ltrim(substr($app, strlen(rtrim($dir, '/'))), '/') . '/';
    }

    /** A porcelain path (from the git root) as seen from the app folder whose prefix is $prefix. */
    private static function relativeToApp(string $repoPath, string $prefix): string
    {
        if ($prefix === '') {
            return $repoPath;
        }
        if (str_starts_with($repoPath, $prefix)) {
            $inside = substr($repoPath, strlen($prefix));

            return $inside === '' ? './' : $inside;
        }

        return str_repeat('../', substr_count($prefix, '/')) . $repoPath;
    }

    private function assertCleanGitTree(string $path): void
    {
        $status = $this->processes->run(['git', '-C', $path, 'status', '--porcelain'], null, [], 60);
        if (!$status->successful()) {
            throw new ToolError('The app is not a git working copy (or git is missing), so Booster cannot make the change reversible. Put it under git, or pass --allow-dirty.');
        }
        if (trim($status->stdout) !== '') {
            throw new ToolError('The working copy has uncommitted changes. Commit or stash them so the upgrade diff stands alone, or pass --allow-dirty.');
        }
    }
}
