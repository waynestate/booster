<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Symfony\Component\Console\Tester\ApplicationTester;
use Waynestate\Booster\Console\BoosterApplication;
use Waynestate\Booster\Replay\ReplayFile;
use Waynestate\Booster\Replay\ReplayRunner;
use Waynestate\Booster\Run\CacheMount;
use Waynestate\Booster\Run\CakeUpgradeRunner;
use Waynestate\Booster\Run\ContainerEngine;
use Waynestate\Booster\Run\NodeRunner;
use Waynestate\Booster\Run\ProcessResult;
use Waynestate\Booster\Run\TargetImageRunner;
use Waynestate\Booster\ToolError;

/**
 * What the runners put on the command line for each engine: Docker keeps the
 * arrays it always had, rootless Podman adds the uid mapping and the SELinux
 * switch, and every image name carries its registry.
 */
final class PodmanGateTest extends TestCase
{
    private const DOCKER_DIR = __DIR__ . '/../docker';

    private const IMAGE = 'booster-target:8.4-abc';

    private function engine(string $kind): ContainerEngine
    {
        $fake = new FakeProcessRunner(static function (array $command) use ($kind): ProcessResult {
            if ($command[0] === 'docker' && $command[1] === 'info') {
                return $kind === 'shim' ? new ProcessResult(0, "true\n", '') : new ProcessResult(1, '', 'no Host field');
            }
            if ($command[0] === 'docker' && $kind === 'podman-only') {
                return new ProcessResult(127, '', 'docker: command not found');
            }
            if ($command[0] === 'podman') {
                return new ProcessResult(0, ($kind === 'rootful' ? 'false' : 'true') . "\n", '');
            }

            return $kind === 'rootful' ? new ProcessResult(127, '', '') : new ProcessResult(0, '', '');
        });
        $engine = new ContainerEngine($fake);
        $engine->resolve();

        return $engine;
    }

    private function fake(): FakeProcessRunner
    {
        return new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(0, '', ''));
    }

    public function test_the_gate_on_docker_has_the_arguments_it_always_had(): void
    {
        $runner = new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('docker'));

        self::assertSame(
            ['docker', 'run', '--rm', '-v', '/srv/app:/app', '-w', '/app', '-e', 'COMPOSER_HOME=/tmp/composer', '-e', 'HOME=/tmp', '-e', 'COMPOSER_PROCESS_TIMEOUT=0', '--user', '1000:1000', self::IMAGE, 'sh', '-c', 'true'],
            $runner->runCommand('/srv/app', '8.4', 'true', 1000, 1000, self::IMAGE),
        );
    }

    public function test_the_gate_on_rootless_podman_keeps_the_uid_and_turns_selinux_labels_off(): void
    {
        $runner = new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('podman-only'));

        self::assertSame(
            ['podman', 'run', '--rm', '--security-opt', 'label=disable', '-v', '/srv/app:/app', '-w', '/app', '-e', 'COMPOSER_HOME=/tmp/composer', '-e', 'HOME=/tmp', '-e', 'COMPOSER_PROCESS_TIMEOUT=0', '--userns=keep-id', '--user', '1000:1000', self::IMAGE, 'sh', '-c', 'true'],
            $runner->runCommand('/srv/app', '8.4', 'true', 1000, 1000, self::IMAGE),
        );
    }

    public function test_the_podman_docker_shim_gets_the_podman_arguments_under_its_own_name(): void
    {
        $command = (new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('shim')))->runCommand('/srv/app', '8.4', 'true', 1000, 1000, self::IMAGE);

        self::assertSame(['docker', 'run', '--rm', '--security-opt', 'label=disable'], array_slice($command, 0, 5));
        self::assertContains('--userns=keep-id', $command);
    }

    public function test_a_container_without_the_uid_needs_no_mapping_on_rootless_podman(): void
    {
        $command = (new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('podman-only')))->runCommand('/srv/app', '8.4', 'true', null, null, self::IMAGE);

        self::assertNotContains('--userns=keep-id', $command);
        self::assertNotContains('--user', $command);
    }

    public function test_rootful_podman_labels_off_but_maps_nothing(): void
    {
        $command = (new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('rootful')))->runCommand('/srv/app', '8.4', 'true', 1000, 1000, self::IMAGE);

        self::assertSame(['podman', 'run', '--rm', '--security-opt', 'label=disable'], array_slice($command, 0, 5));
        self::assertNotContains('--userns=keep-id', $command);
        self::assertContains('1000:1000', $command);
    }

    public function test_the_cache_volume_folder_is_made_with_the_same_mapping_on_rootless_podman(): void
    {
        $cache = CacheMount::parse(CacheMount::COMPOSER, 'stack-composer-cache');
        $podman = new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('podman-only'), $cache);
        $docker = new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('docker'), $cache);
        $script = 'mkdir -p /tmp/composer-cache/booster-uid-1000 && chown 1000:1000 /tmp/composer-cache/booster-uid-1000';

        self::assertSame(
            ['podman', 'run', '--rm', '--userns=keep-id', '--user', '0:0', '-v', 'stack-composer-cache:/tmp/composer-cache', self::IMAGE, 'sh', '-c', $script],
            $podman->cacheDirCommand(self::IMAGE, 1000, 1000),
        );
        self::assertSame(
            ['docker', 'run', '--rm', '--user', '0:0', '-v', 'stack-composer-cache:/tmp/composer-cache', self::IMAGE, 'sh', '-c', $script],
            $docker->cacheDirCommand(self::IMAGE, 1000, 1000),
        );
    }

    public function test_the_gate_with_a_cache_volume_on_rootless_podman_runs_as_the_person_inside_the_volume_folder(): void
    {
        $cache = CacheMount::parse(CacheMount::COMPOSER, 'stack-composer-cache');
        $command = (new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('podman-only'), $cache))->runCommand('/srv/app', '8.4', 'true', 1000, 1000, self::IMAGE);

        self::assertContains('COMPOSER_CACHE_DIR=/tmp/composer-cache/booster-uid-1000', $command);
        self::assertSame(['--userns=keep-id', '--user', '1000:1000'], array_slice($command, array_search('--userns=keep-id', $command, true), 3));
    }

    public function test_prepare_image_probes_the_engine_once_and_runs_the_build_with_its_binary(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'docker') {
                return new ProcessResult(127, '', 'docker: command not found');
            }

            return new ProcessResult($command[1] === 'image' ? 1 : 0, "true\n", '');
        });
        $runner = new TargetImageRunner($fake, self::DOCKER_DIR);

        $runner->prepareImage('8.4');
        $runner->prepareImage('8.4');

        self::assertSame(['podman', 'build', '--build-arg', 'PHP_VERSION=8.4'], array_slice($fake->commandsContaining('build')[0], 0, 4));
        self::assertCount(1, array_filter($fake->calls, static fn(array $c): bool => $c['command'][0] === 'podman' && $c['command'][1] === 'info'));
    }

    public function test_with_no_engine_the_gate_cannot_run_and_the_error_offers_skip_gate(): void
    {
        $runner = new TargetImageRunner(new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(127, '', 'not found')), self::DOCKER_DIR);

        try {
            $runner->prepareImage('8.4');
            self::fail('A missing engine was not reported.');
        } catch (ToolError $e) {
            self::assertStringContainsString('Neither Docker nor Podman is available, so the target-image gate cannot run.', $e->getMessage());
            self::assertStringContainsString('--skip-gate', $e->getMessage());
        }
    }

    public function test_a_typed_image_that_cannot_be_pulled_on_podman_gets_the_full_name_hint(): void
    {
        $fake = new FakeProcessRunner(static function (array $command): ProcessResult {
            if ($command[0] === 'docker') {
                return new ProcessResult(127, '', '');
            }

            return new ProcessResult(in_array('info', $command, true) ? 0 : 1, "true\n", '');
        });
        $runner = new TargetImageRunner($fake, self::DOCKER_DIR);

        try {
            $runner->prepareImage('8.4', \Waynestate\Booster\Run\GateImage::fromOption('php:8.5-cli'));
            self::fail('A failed pull was not reported.');
        } catch (ToolError $e) {
            self::assertStringContainsString('php:8.5-cli was not found locally and could not be pulled.', $e->getMessage());
            self::assertStringContainsString('give the full name, for example docker.io/library/php:8.5-cli', $e->getMessage());
        }
    }

    public function test_the_cakephp_upgrade_container_on_each_engine(): void
    {
        $podman = new CakeUpgradeRunner($this->fake(), $this->engine('podman-only'));
        $docker = new CakeUpgradeRunner($this->fake(), $this->engine('docker'));
        $tag = CakeUpgradeRunner::imageTag();
        $rector = ['bin/cake', 'upgrade', 'rector', '--rules', 'cakephp45', '--autoload', CakeUpgradeRunner::APP_AUTOLOAD, '/app/src'];

        self::assertSame(
            ['podman', 'run', '--rm', '--security-opt', 'label=disable', '-v', '/srv/app:/app', '-v', '/srv/app/vendor:/app/vendor:ro', $tag, ...$rector],
            $podman->rectorCommand('/srv/app', 'cakephp45', 'src', '/srv/app/vendor'),
        );
        self::assertSame(
            ['docker', 'run', '--rm', '-v', '/srv/app:/app', '-v', '/srv/app/vendor:/app/vendor:ro', $tag, ...$rector],
            $docker->rectorCommand('/srv/app', 'cakephp45', 'src', '/srv/app/vendor'),
        );
        self::assertSame(
            ['podman', 'run', '--rm', '--security-opt', 'label=disable', '-v', '/srv/app:/app', $tag, 'bin/cake', 'upgrade', 'file_rename', 'templates', '/app'],
            $podman->fileRenameCommand('/srv/app', 'templates'),
        );
    }

    public function test_the_node_container_on_each_engine(): void
    {
        $image = 'docker.io/library/node:24-bookworm-slim';

        self::assertSame(
            ['podman', 'run', '--rm', '--security-opt', 'label=disable', '-v', '/srv/app:/app', '-w', '/app', $image, 'npm', 'ci'],
            (new NodeRunner($this->fake(), 24, $this->engine('podman-only')))->runCommand('/srv/app', ['npm', 'ci']),
        );
        self::assertSame(
            ['docker', 'run', '--rm', '-v', '/srv/app:/app', '-w', '/app', $image, 'npm', 'ci'],
            (new NodeRunner($this->fake(), 24, $this->engine('docker')))->runCommand('/srv/app', ['npm', 'ci']),
        );
    }

    public function test_the_replay_container_on_each_engine(): void
    {
        $file = ReplayFile::load(__DIR__ . '/fixtures/replay-app/booster-replay.json');
        $podman = new ReplayRunner(new TargetImageRunner($this->fake(), self::DOCKER_DIR), $this->fake(), $this->engine('podman-only'));
        $docker = new ReplayRunner(new TargetImageRunner($this->fake(), self::DOCKER_DIR), $this->fake(), $this->engine('docker'));

        $onPodman = $podman->runCommand('/srv/app', '/tmp/scratch', self::IMAGE, $file, null, 1000, 1000);
        $onDocker = $docker->runCommand('/srv/app', '/tmp/scratch', self::IMAGE, $file, null, 1000, 1000);

        self::assertSame(['podman', 'run', '--rm', '--security-opt', 'label=disable', '--network', 'none', '-v', '/srv/app:/app'], array_slice($onPodman, 0, 9));
        self::assertSame(['--userns=keep-id', '--user', '1000:1000', self::IMAGE], array_slice($onPodman, -7, 4));
        self::assertSame(['docker', 'run', '--rm', '--network', 'none', '-v', '/srv/app:/app'], array_slice($onDocker, 0, 7));
        self::assertSame(['--user', '1000:1000', self::IMAGE], array_slice($onDocker, -6, 3));
    }

    public function test_the_replay_runner_uses_the_engine_of_its_gate_unless_given_one(): void
    {
        $gate = new TargetImageRunner($this->fake(), self::DOCKER_DIR, $this->engine('podman-only'));
        $file = ReplayFile::load(__DIR__ . '/fixtures/replay-app/booster-replay.json');

        $command = (new ReplayRunner($gate, $this->fake()))->runCommand('/srv/app', '/tmp/scratch', self::IMAGE, $file);

        self::assertSame(['podman', 'run', '--rm', '--security-opt', 'label=disable'], array_slice($command, 0, 5));
    }

    public function test_every_image_the_recipes_name_carries_its_registry(): void
    {
        $files = array_merge(glob(self::DOCKER_DIR . '/Dockerfile') ?: [], glob(self::DOCKER_DIR . '/*/Dockerfile') ?: []);
        self::assertGreaterThanOrEqual(2, count($files));
        foreach ($files as $file) {
            $stages = [];
            foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
                if (preg_match('/^FROM\s+(?:--\S+\s+)*(\S+)(?:\s+AS\s+(\S+))?/i', $line, $m) === 1) {
                    if (!in_array($m[1], $stages, true)) {
                        self::assertStringStartsWith('docker.io/', $m[1], basename(dirname($file)) . '/Dockerfile: FROM ' . $m[1] . ' has no registry, so Debian\'s Podman cannot resolve it.');
                    }
                    if (isset($m[2])) {
                        $stages[] = $m[2];
                    }
                }
                if (preg_match('/^COPY\s+--from=(\S+)/', $line, $m) === 1 && !in_array($m[1], $stages, true)) {
                    self::assertStringStartsWith('docker.io/', $m[1], 'COPY --from=' . $m[1] . ' names an image with no registry.');
                }
            }
        }
        self::assertStringStartsWith('docker.io/library/', NodeRunner::imageTag(24));
    }

    public function test_plan_and_a_dry_run_start_no_engine(): void
    {
        $fake = new FakeProcessRunner(static fn(): ProcessResult => new ProcessResult(2, (string) json_encode(['file_diffs' => []]), ''));
        $example = dirname(__DIR__) . '/examples/raw-php';

        foreach ([
            ['command' => 'plan', '--path' => $example, '--today' => self::TODAY, '--no-scan' => true, '--no-package-check' => true],
            ['command' => 'run', '--path' => $example, '--today' => self::TODAY, '--dry-run' => true, '--goal' => 'php-74-to-84', '--no-package-check' => true],
        ] as $input) {
            $app = new BoosterApplication($fake);
            $app->setAutoExit(false);
            (new ApplicationTester($app))->run($input, ['capture_stderr_separately' => true]);
        }

        $engines = array_filter($fake->calls, static fn(array $c): bool => in_array($c['command'][0], ['docker', 'podman'], true));
        self::assertSame([], array_values($engines), 'plan and run --dry-run must not probe or start a container engine');
        self::assertNotSame([], $fake->calls, 'the dry run did call its tools, so the check above looked at something');
    }
}
