<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Waynestate\Booster\Run\InputProcessRunner;
use Waynestate\Booster\Run\ProcessResult;

/**
 * Records every command and answers from a handler, so no test starts Docker,
 * git or Rector.
 */
final class FakeProcessRunner implements InputProcessRunner
{
    /** The clean composer audit report, what a real audit prints with no findings. */
    public const CLEAN_AUDIT_JSON = '{"advisories": [], "abandoned": [], "filter": []}';

    /** @var list<array{command: list<string>, cwd: ?string, env: array<string, string>, input?: string}> */
    public array $calls = [];

    /**
     * The canned answer for the advisory composer audit, so a test seeds one
     * report for every audit in the run instead of branching in its handler.
     * Null answers clean: a hop that changed no composer file never reaches
     * it, and a real run without findings stays silent either way.
     */
    public ?ProcessResult $auditResponse = null;

    /**
     * The canned answer for the pre-hop Rector config validation. Null answers
     * clean (exit 0), so a test that does not seed it lets the run proceed to
     * the hops; a test that seeds a failure makes the run stop at the door.
     */
    public ?ProcessResult $rectorValidateResponse = null;

    /**
     * @param callable(list<string>, array<string, string>, ?string): ProcessResult $handler
     */
    public function __construct(private $handler) {}

    public function run(array $command, ?string $cwd = null, array $env = [], int $timeoutSeconds = 600): ProcessResult
    {
        $this->calls[] = ['command' => $command, 'cwd' => $cwd, 'env' => $env];
        if (self::isComposerAudit($command)) {
            return $this->auditResponse ??= new ProcessResult(0, self::CLEAN_AUDIT_JSON, '');
        }
        if (self::isRectorValidate($command)) {
            return $this->rectorValidateResponse ??= new ProcessResult(0, '', '');
        }

        return ($this->handler)($command, $env, $cwd);
    }

    public function runWithInput(array $command, ?string $input, ?string $cwd = null, array $env = [], int $timeoutSeconds = 10): ProcessResult
    {
        $this->calls[] = ['command' => $command, 'cwd' => $cwd, 'env' => $env, 'input' => (string) $input];

        return ($this->handler)($command, $env, $cwd);
    }

    /** Whether $command is the advisory composer audit (composer audit ...). */
    public static function isComposerAudit(array $command): bool
    {
        return ($command[0] ?? '') === 'composer' && ($command[1] ?? '') === 'audit';
    }

    /** Whether $command is the pre-hop Rector config validation (rector validate-config). */
    public static function isRectorValidate(array $command): bool
    {
        return in_array('validate-config', $command, true);
    }

    /**
     * @return list<list<string>> the commands whose first word (after any path) contains $needle
     */
    public function commandsContaining(string $needle): array
    {
        $out = [];
        foreach ($this->calls as $call) {
            if (in_array($needle, $call['command'], true)) {
                $out[] = $call['command'];
            }
        }

        return $out;
    }

    /**
     * The full recorded calls (command, cwd and env) whose command contains
     * $needle, so a test can read the environment of the Rector process call
     * without assuming it is the first call the runner made.
     *
     * @return list<array{command: list<string>, cwd: ?string, env: array<string, string>}>
     */
    public function callsWith(string $needle): array
    {
        $out = [];
        foreach ($this->calls as $call) {
            if (in_array($needle, $call['command'], true)) {
                $out[] = $call;
            }
        }

        return $out;
    }
}
