<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Waynestate\Booster\Run\ContainerEngine;
use Waynestate\Booster\Run\ProcessResult;
use Waynestate\Booster\ToolError;

final class ContainerEngineTest extends TestCase
{
    /**
     * A fake machine. $docker is what a `docker` command answers (null: not
     * installed), $dockerInfo what `docker info --format {{.Host...}}` prints
     * (null: Docker's own failure, because a real Docker has no Host field),
     * $podman what `podman info` prints (null: not installed or not running).
     */
    private function machine(?bool $docker, ?string $dockerInfo, ?string $podman): FakeProcessRunner
    {
        return new FakeProcessRunner(static function (array $command) use ($docker, $dockerInfo, $podman): ProcessResult {
            if ($command[0] === 'docker') {
                if ($docker !== true) {
                    return new ProcessResult(127, '', 'docker: command not found');
                }
                if ($command[1] === 'version') {
                    return new ProcessResult(0, '29.1.2', '');
                }

                return $dockerInfo === null ? new ProcessResult(1, '', 'template: can\'t evaluate field Host') : new ProcessResult(0, $dockerInfo . "\n", '');
            }

            return $podman === null ? new ProcessResult(127, '', 'podman: command not found') : new ProcessResult(0, $podman . "\n", '');
        });
    }

    /** @param list<string> $names the programs asked, in order */
    private function asked(FakeProcessRunner $fake): array
    {
        return array_map(static fn(array $c): string => $c['command'][0] . ' ' . $c['command'][1], $fake->calls);
    }

    public function test_nothing_is_probed_until_an_engine_is_needed(): void
    {
        $fake = $this->machine(true, null, 'true');
        $engine = new ContainerEngine($fake);

        self::assertSame('docker', $engine->binary());
        self::assertFalse($engine->isPodman());
        self::assertSame([], $fake->calls);
    }

    public function test_docker_wins_when_it_answers_and_podman_is_never_asked(): void
    {
        $fake = $this->machine(true, null, 'true');
        $engine = new ContainerEngine($fake);

        self::assertSame('docker', $engine->resolve());
        self::assertSame('docker', $engine->binary());
        self::assertFalse($engine->isPodman());
        self::assertFalse($engine->isRootless());
        self::assertSame(['docker version', 'docker info'], $this->asked($fake));
        self::assertSame(['docker', 'version', '--format', '{{.Server.Version}}'], $fake->calls[0]['command']);
    }

    public function test_podman_is_used_when_only_podman_answers(): void
    {
        $fake = $this->machine(false, null, 'true');
        $engine = new ContainerEngine($fake);

        self::assertSame('podman', $engine->resolve());
        self::assertTrue($engine->isPodman());
        self::assertTrue($engine->isRootless());
        self::assertSame(['podman', 'info', '--format', '{{.Host.Security.Rootless}}'], $fake->calls[1]['command']);
    }

    public function test_rootful_podman_is_not_rootless(): void
    {
        $engine = new ContainerEngine($this->machine(false, null, 'false'));
        $engine->resolve();

        self::assertTrue($engine->isPodman());
        self::assertFalse($engine->isRootless());
    }

    public function test_a_docker_command_that_is_podman_in_disguise_is_read_as_podman(): void
    {
        // Debian's podman-docker package: `docker version` works, and so does the Podman-only info template.
        $engine = new ContainerEngine($this->machine(true, 'true', null));

        self::assertSame('docker', $engine->resolve(), 'the shim is still run by its own name');
        self::assertTrue($engine->isPodman());
        self::assertTrue($engine->isRootless());
    }

    public function test_a_rootful_podman_shim_is_podman_but_not_rootless(): void
    {
        $engine = new ContainerEngine($this->machine(true, 'false', null));
        $engine->resolve();

        self::assertTrue($engine->isPodman());
        self::assertFalse($engine->isRootless());
    }

    public function test_neither_engine_is_a_tool_error_that_says_what_to_do(): void
    {
        $engine = new ContainerEngine($this->machine(false, null, null));

        try {
            $engine->resolve();
            self::fail('No engine was reported.');
        } catch (ToolError $e) {
            self::assertStringContainsString('Neither Docker nor Podman is available, so the target-image gate cannot run.', $e->getMessage());
            self::assertStringContainsString('--skip-gate', $e->getMessage());
        }
    }

    public function test_the_environment_variable_picks_docker_and_podman_is_never_asked(): void
    {
        $fake = $this->machine(true, null, 'true');
        $engine = new ContainerEngine($fake, 'docker');

        self::assertSame('docker', $engine->resolve());
        self::assertSame([], array_filter($this->asked($fake), static fn(string $c): bool => str_starts_with($c, 'podman')));
    }

    public function test_the_environment_variable_picks_podman_even_when_docker_answers(): void
    {
        $fake = $this->machine(true, null, 'true');
        $engine = new ContainerEngine($fake, 'Podman');

        self::assertSame('podman', $engine->resolve());
        self::assertSame(['podman info'], $this->asked($fake));
    }

    public function test_the_named_engine_being_down_is_an_error_that_names_the_variable(): void
    {
        foreach (['docker' => $this->machine(false, null, 'true'), 'podman' => $this->machine(true, null, null)] as $name => $fake) {
            try {
                (new ContainerEngine($fake, $name))->resolve();
                self::fail('A down engine was reported as fine.');
            } catch (ToolError $e) {
                self::assertStringContainsString('BOOSTER_ENGINE=' . $name, $e->getMessage());
                self::assertStringContainsString('cannot run', $e->getMessage());
                self::assertStringContainsString('--skip-gate', $e->getMessage());
            }
        }
    }

    public function test_any_other_value_is_an_error_that_names_the_two(): void
    {
        $fake = $this->machine(true, null, 'true');
        try {
            (new ContainerEngine($fake, 'nerdctl'))->resolve();
            self::fail('A bad value was accepted.');
        } catch (ToolError $e) {
            self::assertStringContainsString('BOOSTER_ENGINE=nerdctl', $e->getMessage());
            self::assertStringContainsString('BOOSTER_ENGINE=docker', $e->getMessage());
            self::assertStringContainsString('BOOSTER_ENGINE=podman', $e->getMessage());
        }
        self::assertSame([], $fake->calls, 'a bad value starts nothing');
    }

    public function test_an_empty_value_means_choose_by_what_answers(): void
    {
        self::assertSame('podman', (new ContainerEngine($this->machine(false, null, 'true'), ''))->resolve());
    }

    public function test_the_answer_is_probed_once(): void
    {
        $fake = $this->machine(false, null, 'true');
        $engine = new ContainerEngine($fake);
        $engine->resolve();
        $count = count($fake->calls);
        $engine->resolve();
        $engine->resolve();

        self::assertCount($count, $fake->calls);
    }

    public function test_the_arguments_per_engine(): void
    {
        $docker = new ContainerEngine($this->machine(true, null, 'true'));
        $docker->resolve();
        self::assertSame([], $docker->mountArgs());
        self::assertSame(['--user', '1000:1000'], $docker->userArgs(1000, 1000));
        self::assertSame('', $docker->shortNameHint());

        $rootless = new ContainerEngine($this->machine(false, null, 'true'));
        $rootless->resolve();
        self::assertSame(['--security-opt', 'label=disable'], $rootless->mountArgs());
        self::assertSame(['--userns=keep-id', '--user', '1000:1000'], $rootless->userArgs(1000, 1000));
        self::assertStringContainsString('docker.io/library/php:8.5-cli', $rootless->shortNameHint());

        $rootful = new ContainerEngine($this->machine(false, null, 'false'));
        $rootful->resolve();
        self::assertSame(['--security-opt', 'label=disable'], $rootful->mountArgs());
        self::assertSame(['--user', '1000:1000'], $rootful->userArgs(1000, 1000), 'a uid means the same number inside and out on rootful Podman');
    }
}
