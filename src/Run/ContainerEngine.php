<?php

declare(strict_types=1);

namespace Waynestate\Booster\Run;

use Waynestate\Booster\ToolError;

/**
 * Which container engine runs the gate: Docker, or Podman (rootless or not).
 * One instance is made per command and shared by every runner, and the
 * answer is probed once and only when a container is first needed, so `plan`,
 * `detect` and `run --dry-run` never start an engine.
 *
 * BOOSTER_ENGINE=docker|podman picks one by hand. Without it Docker wins when
 * it answers (what a Docker user sees today), then Podman. A `docker` command
 * that is really Podman (Debian's podman-docker package installs one) is read
 * as Podman: `docker info --format {{.Host.Security.Rootless}}` is a template
 * only Podman has, so it prints true or false there and fails on a real
 * Docker, which has no Host field in its info. That is one sure test, and it
 * also answers whether the engine is rootless.
 *
 * Until it has been probed, the engine reads as Docker, so a runner that only
 * builds an argument array (a test, a printed command) starts nothing.
 */
final class ContainerEngine
{
    public const ENV = 'BOOSTER_ENGINE';

    /** The registry every image name carries, because Debian's Podman has no unqualified-search registries. */
    public const LIBRARY = 'docker.io/library/';

    private const ROOTLESS_PROBE = '{{.Host.Security.Rootless}}';

    private ?string $binary = null;

    private bool $podman = false;

    private bool $rootless = false;

    /**
     * @param ?string $requested the BOOSTER_ENGINE value, or null to choose by what answers
     */
    public function __construct(
        private readonly ProcessRunner $processes,
        private readonly ?string $requested = null,
    ) {}

    /** The engine the environment variable asks for. */
    public static function fromEnvironment(ProcessRunner $processes): self
    {
        $value = getenv(self::ENV);

        return new self($processes, $value === false ? null : $value);
    }

    /** The command to run: what was probed, or `docker` before any probe. */
    public function binary(): string
    {
        return $this->binary ?? 'docker';
    }

    public function isPodman(): bool
    {
        return $this->podman;
    }

    /** Rootless Podman: the one engine where the person's uid needs a mapping. */
    public function isRootless(): bool
    {
        return $this->podman && $this->rootless;
    }

    /** The engine's own name, for messages. */
    public function name(): string
    {
        return $this->podman ? 'Podman' : 'Docker';
    }

    /**
     * Probes once and returns the command to run.
     *
     * @throws ToolError when no engine answers
     */
    public function resolve(): string
    {
        if ($this->binary !== null) {
            return $this->binary;
        }

        $requested = $this->requested === null ? '' : strtolower(trim($this->requested));
        if ($requested !== '' && !in_array($requested, ['docker', 'podman'], true)) {
            throw new ToolError(sprintf('%s=%s is not an engine Booster knows. Use %s=docker or %s=podman, or unset it to use whichever answers.', self::ENV, $this->requested, self::ENV, self::ENV));
        }

        if ($requested === 'podman') {
            if (!$this->probePodman()) {
                throw new ToolError(sprintf('%s=podman, but `podman info` did not answer, so the target-image gate cannot run. Start Podman (on macOS and Windows: `podman machine start`), or unset %s, or pass --skip-gate and run the tests yourself.', self::ENV, self::ENV));
            }

            return $this->binary();
        }
        if ($this->probeDocker()) {
            return $this->binary();
        }
        if ($requested === 'docker') {
            throw new ToolError(sprintf('%s=docker, but `docker version` did not answer, so the target-image gate cannot run. Start Docker, or unset %s to let Booster try Podman, or pass --skip-gate and run the tests yourself.', self::ENV, self::ENV));
        }
        if ($this->probePodman()) {
            return $this->binary();
        }

        throw new ToolError('Neither Docker nor Podman is available, so the target-image gate cannot run. Start one of them (Docker, or Podman: on macOS and Windows `podman machine start`), or pass --skip-gate and run the tests yourself.');
    }

    /**
     * Docker answers `version`; a shim that is Podman in disguise answers it
     * too, so one more question tells them apart.
     */
    private function probeDocker(): bool
    {
        if (!$this->processes->run(['docker', 'version', '--format', '{{.Server.Version}}'], null, [], 30)->successful()) {
            return false;
        }
        $info = $this->processes->run(['docker', 'info', '--format', self::ROOTLESS_PROBE], null, [], 30);
        $answer = trim($info->stdout);
        $this->binary = 'docker';
        if ($info->successful() && in_array($answer, ['true', 'false'], true)) {
            $this->podman = true;
            $this->rootless = $answer === 'true';
        }

        return true;
    }

    private function probePodman(): bool
    {
        $info = $this->processes->run(['podman', 'info', '--format', self::ROOTLESS_PROBE], null, [], 60);
        if (!$info->successful()) {
            return false;
        }
        $this->binary = 'podman';
        $this->podman = true;
        $this->rootless = trim($info->stdout) === 'true';

        return true;
    }

    /**
     * What a container that mounts a host folder needs on this engine: on
     * Podman, SELinux labelling off (Fedora and RHEL block an unlabelled
     * mount; `:z` and `:Z` would relabel the person's own files instead).
     * Nothing on Docker.
     *
     * @return list<string>
     */
    public function mountArgs(): array
    {
        return $this->podman ? ['--security-opt', 'label=disable'] : [];
    }

    /**
     * The flags that run a container as the person's own uid. Rootless Podman
     * maps that number to a sub-uid unless told to keep it, so the mounted
     * app would belong to somebody else; `--userns=keep-id` keeps the number
     * the same person inside and out.
     *
     * @return list<string>
     */
    public function userArgs(int $uid, int $gid): array
    {
        return [...($this->isRootless() ? ['--userns=keep-id'] : []), '--user', $uid . ':' . $gid];
    }

    /**
     * The line added to the error when an image the person typed does not
     * resolve on Podman, which has no short-name registries to search.
     */
    public function shortNameHint(): string
    {
        return $this->podman ? "\nPodman has no default registry for short image names: give the full name, for example docker.io/library/php:8.5-cli." : '';
    }
}
