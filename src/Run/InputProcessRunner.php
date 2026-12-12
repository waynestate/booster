<?php

declare(strict_types=1);

namespace Waynestate\Booster\Run;

/**
 * A process runner that can also feed the command's standard input. It is a
 * separate interface so every existing ProcessRunner (and every test fake)
 * keeps working: only the code that asks git for a sign-in needs it, and it
 * finds no sign-in when the runner cannot do this.
 */
interface InputProcessRunner extends ProcessRunner
{
    /**
     * @param list<string>          $command
     * @param array<string, string> $env     extra environment variables
     */
    public function runWithInput(array $command, ?string $input, ?string $cwd = null, array $env = [], int $timeoutSeconds = 10): ProcessResult;
}
