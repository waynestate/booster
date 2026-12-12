<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Waynestate\Booster\Run\ContainerEngine;
use Waynestate\Booster\Run\GitSignIn;
use Waynestate\Booster\Run\ProcessResult;
use Waynestate\Booster\Run\TargetImageRunner;

/**
 * The gate container's sign-in to git.wayne.edu: who needs it, where it comes
 * from, where it travels (an environment variable's name on the command line,
 * its value only in the process environment) and how it is kept out of every
 * output.
 */
final class GitSignInTest extends TestCase
{
    private const PASSWORD = 's3cr/et"pw+1&x';

    private const REPO = 'https://git.wayne.edu/enterprise-apps/playbook.git';

    private const IMAGE = 'booster-target:8.4-abc';

    /** An app whose composer.lock names these source and dist URLs. */
    private function app(array $urls, bool $lock = true): string
    {
        $dir = $this->tempDir();
        $packages = [];
        foreach ($urls as $i => $url) {
            $packages[] = ['name' => 'vendor/p' . $i, 'source' => ['type' => 'git', 'url' => $url, 'reference' => 'abc'], 'dist' => ['type' => 'zip', 'url' => $url, 'reference' => 'abc']];
        }
        if ($lock) {
            file_put_contents($dir . '/composer.lock', json_encode(['packages' => $packages, 'packages-dev' => []]));
        } else {
            file_put_contents($dir . '/composer.json', json_encode(['repositories' => array_map(static fn(string $u): array => ['type' => 'vcs', 'url' => $u], $urls)]));
        }

        return $dir;
    }

    /** A machine where git answers $git (null: has nothing, 124: hangs). */
    private function git(?string $git): FakeProcessRunner
    {
        return new FakeProcessRunner(static function (array $command) use ($git): ProcessResult {
            if ($command[0] === 'git') {
                if ($git === null) {
                    return new ProcessResult(1, '', 'fatal: could not read Username');
                }

                return $git === 'hang' ? new ProcessResult(124, '', 'Timed out') : new ProcessResult(0, $git, '');
            }

            return new ProcessResult(0, '', '');
        });
    }

    private function answer(): string
    {
        return "protocol=https\nhost=git.wayne.edu\nusername=oauth2\npassword=" . self::PASSWORD . "\n";
    }

    public function test_an_app_with_no_package_on_git_wayne_edu_asks_nothing_and_passes_nothing(): void
    {
        foreach ([
            ['https://packagist.org/p2/x.json'],
            ['https://git.wayne.edu.example.com/enterprise-apps/playbook.git'],
            ['http://git.wayne.edu/enterprise-apps/playbook.git'],
            ['https://evil-git.wayne.edu/enterprise-apps/playbook.git'],
        ] as $urls) {
            $fake = $this->git($this->answer());
            $signIn = new GitSignIn($fake, '{"github-oauth":{"github.com":"ghp_personal_token"}}');

            self::assertNull($signIn->auth($this->app($urls)), implode(' ', $urls));
        }
        self::assertSame([], $fake->calls, 'git was not asked');
    }

    public function test_composer_json_repositories_count_when_there_is_no_lock(): void
    {
        $fake = $this->git($this->answer());
        $auth = (new GitSignIn($fake))->auth($this->app([self::REPO], false));

        self::assertNotNull($auth);
        self::assertSame("protocol=https\nhost=git.wayne.edu\npath=enterprise-apps/playbook.git\n\n", $fake->calls[0]['input']);
    }

    public function test_git_is_asked_once_the_safe_way_and_the_answer_becomes_composer_auth(): void
    {
        $fake = $this->git($this->answer());
        $signIn = new GitSignIn($fake);
        $app = $this->app([self::REPO, self::REPO]);

        $auth = $signIn->auth($app);
        $signIn->auth($app);

        self::assertCount(1, $fake->calls, 'asked once per command, and only the one repository path');
        self::assertSame(['git', 'credential', 'fill'], $fake->calls[0]['command']);
        self::assertSame(['GIT_TERMINAL_PROMPT' => '0', 'GCM_INTERACTIVE' => 'never', 'GIT_ASKPASS' => '', 'SSH_ASKPASS' => ''], $fake->calls[0]['env']);
        self::assertSame([], $fake->commandsContaining('approve') + $fake->commandsContaining('reject'), 'nothing is ever approved or rejected');
        $decoded = json_decode((string) $auth, true);
        self::assertSame(['http-basic' => ['git.wayne.edu' => ['username' => 'oauth2', 'password' => self::PASSWORD]]], $decoded);
    }

    public function test_git_with_no_sign_in_gives_the_plain_message_naming_the_cause(): void
    {
        $app = $this->app([self::REPO]);
        $signIn = new GitSignIn($this->git(null));

        self::assertNull($signIn->auth($app));
        $line = (string) $signIn->explain($app, "Cloning failed\nfatal: could not read Username for 'https://git.wayne.edu': terminal prompts disabled");
        self::assertStringContainsString('Composer could not sign in to git.wayne.edu', $line);
        self::assertStringContainsString('found no sign-in to it in git on this computer', $line);
        self::assertStringContainsString('git ls-remote https://git.wayne.edu/enterprise-apps/playbook.git HEAD', $line);
        self::assertStringContainsString('set COMPOSER_AUTH', $line);
        self::assertStringContainsString('Never put a token in the repository', $line);
    }

    public function test_git_that_hangs_is_given_up_on_and_the_message_says_so(): void
    {
        $app = $this->app([self::REPO]);
        $fake = $this->git('hang');
        $signIn = new GitSignIn($fake);

        self::assertNull($signIn->auth($app));
        self::assertStringContainsString('did not answer within ten seconds', (string) $signIn->explain($app, 'terminal prompts disabled'));
    }

    public function test_a_sign_in_that_git_wayne_edu_refused_gets_the_other_message(): void
    {
        $app = $this->app([self::REPO]);
        $signIn = new GitSignIn($this->git($this->answer()));
        $signIn->auth($app);

        $line = (string) $signIn->explain($app, "The requested URL returned error: 401\nfailed to clone");
        self::assertStringContainsString("git's stored sign-in", $line);
        self::assertStringContainsString('refused it', $line);
        self::assertStringContainsString('git ls-remote', $line);
        self::assertStringNotContainsString(self::PASSWORD, $line);
    }

    public function test_a_failure_that_is_not_a_sign_in_gets_no_message(): void
    {
        $app = $this->app([self::REPO]);
        $signIn = new GitSignIn($this->git(null));

        self::assertNull($signIn->explain($app, 'Your requirements could not be resolved to an installable set of packages.'));
    }

    public function test_the_persons_composer_auth_is_extended_and_never_replaced(): void
    {
        $app = $this->app([self::REPO]);
        $fake = $this->git($this->answer());
        $own = '{"github-oauth":{"github.com":"ghp_personal_token"},"http-basic":{"example.com":{"username":"a","password":"b"}}}';

        $decoded = json_decode((string) (new GitSignIn($fake, $own))->auth($app), true);

        self::assertSame('ghp_personal_token', $decoded['github-oauth']['github.com']);
        self::assertSame(['username' => 'a', 'password' => 'b'], $decoded['http-basic']['example.com']);
        self::assertSame('oauth2', $decoded['http-basic']['git.wayne.edu']['username']);
    }

    public function test_an_empty_object_becomes_an_object_not_a_list(): void
    {
        $auth = (string) (new GitSignIn($this->git($this->answer()), '{}'))->auth($this->app([self::REPO]));

        self::assertStringStartsWith('{"http-basic":{"git.wayne.edu":{', $auth);
    }

    public function test_a_composer_auth_that_already_has_our_host_goes_through_untouched_and_git_is_not_asked(): void
    {
        $own = '{"http-basic":{"git.wayne.edu":{"username":"me","password":"mine-1234"}}}';
        $fake = $this->git($this->answer());

        self::assertSame($own, (new GitSignIn($fake, $own))->auth($this->app([self::REPO])));
        self::assertSame([], $fake->calls);
    }

    public function test_a_composer_auth_that_is_not_json_goes_through_unchanged_with_one_line_that_hides_it(): void
    {
        $app = $this->app([self::REPO]);
        $fake = $this->git($this->answer());
        $signIn = new GitSignIn($fake, 'not-json-secret-value');

        self::assertSame('not-json-secret-value', $signIn->auth($app));
        $note = (string) $signIn->note($app);
        self::assertStringContainsString('COMPOSER_AUTH is not a JSON object', $note);
        self::assertStringNotContainsString('not-json-secret-value', $note);
        self::assertNull($signIn->note($app), 'said once');
        self::assertSame([], $fake->calls, 'nothing is added to a value that cannot be read');
        self::assertSame('x [redacted] y', $signIn->redact('x not-json-secret-value y'));
    }

    public function test_the_persons_own_auth_with_no_sign_in_from_git_still_goes_through(): void
    {
        $own = '{"github-oauth":{"github.com":"ghp_personal_token"}}';
        $signIn = new GitSignIn($this->git(null), $own);

        self::assertSame($own, $signIn->auth($this->app([self::REPO])));
        self::assertStringContainsString('your COMPOSER_AUTH', (string) $signIn->explain($this->app([self::REPO]), 'The requested URL returned error: 403') . ' your COMPOSER_AUTH');
    }

    public function test_the_secret_is_redacted_raw_json_escaped_and_url_encoded(): void
    {
        $app = $this->app([self::REPO]);
        $signIn = new GitSignIn($this->git($this->answer()));
        $signIn->auth($app);
        $text = implode("\n", [
            'raw ' . self::PASSWORD,
            'json ' . substr(json_encode(self::PASSWORD), 1, -1),
            'json2 ' . substr(json_encode(self::PASSWORD, JSON_UNESCAPED_SLASHES), 1, -1),
            'url ' . rawurlencode(self::PASSWORD),
            'form ' . urlencode(self::PASSWORD),
            'clone https://oauth2:' . rawurlencode(self::PASSWORD) . '@git.wayne.edu/x.git',
        ]);

        $out = $signIn->redact($text);

        self::assertStringContainsString('[redacted]', $out);
        foreach ([self::PASSWORD, 's3cr\/et\"pw', 's3cr/et\"pw', 's3cr%2Fet%22pw'] as $form) {
            self::assertStringNotContainsString($form, $out);
        }
        self::assertSame(6, substr_count($out, '[redacted]'));
    }

    public function test_an_ssh_address_gets_only_a_message_about_the_missing_key(): void
    {
        $app = $this->app(['git@git.wayne.edu:enterprise-apps/playbook.git']);
        $fake = $this->git($this->answer());
        $signIn = new GitSignIn($fake);

        self::assertNull($signIn->auth($app));
        self::assertSame([], $fake->calls);
        $line = (string) $signIn->explain($app, 'git@git.wayne.edu: Permission denied (publickey).');
        self::assertStringContainsString('the gate container has no ssh key', $line);
        self::assertStringContainsString('https address works', $line);
    }

    /** @return array{command: list<string>, cwd: ?string, env: array<string, string>} the container run that holds the gate script */
    private static function gateCall(FakeProcessRunner $fake): array
    {
        foreach ($fake->calls as $call) {
            if (str_contains((string) end($call['command']), 'BOOSTER_GATE_PHASE')) {
                return $call;
            }
        }
        self::fail('the gate container was never run');
    }

    /** @return array{TargetImageRunner, FakeProcessRunner} */
    private function gate(?string $git, string $containerOutput = '', int $containerExit = 0, ?string $own = null): array
    {
        $fake = new FakeProcessRunner(static function (array $command) use ($git, $containerOutput, $containerExit): ProcessResult {
            if ($command[0] === 'git') {
                return $git === null ? new ProcessResult(1, '', '') : new ProcessResult(0, $git, '');
            }
            if (in_array('run', $command, true) && in_array('sh', $command, true)) {
                return new ProcessResult($containerExit, $containerOutput, '');
            }

            return new ProcessResult(0, '', '');
        });
        $runner = new TargetImageRunner($fake, __DIR__ . '/../docker', new ContainerEngine($fake), null, new GitSignIn($fake, $own));

        return [$runner, $fake];
    }

    public function test_the_gate_command_holds_the_name_and_never_the_value_which_rides_in_the_environment(): void
    {
        [$runner, $fake] = $this->gate($this->answer());
        $app = $this->app([self::REPO]);

        $runner->run($app, '8.4', 'true');

        $run = self::gateCall($fake);
        $position = array_search('COMPOSER_AUTH', $run['command'], true);
        self::assertNotFalse($position);
        self::assertSame('-e', $run['command'][$position - 1]);
        self::assertSame(['COMPOSER_AUTH'], array_keys($run['env']));
        self::assertSame(self::PASSWORD, json_decode($run["env"]["COMPOSER_AUTH"], true)["http-basic"]["git.wayne.edu"]["password"]);
        foreach ($fake->calls as $call) {
            self::assertStringNotContainsString(self::PASSWORD, implode(' ', $call['command']), 'no argument array holds the value');
            self::assertStringNotContainsString('s3cr', implode(' ', $call['command']));
        }
    }

    public function test_an_app_that_needs_no_sign_in_has_the_arrays_it_always_had(): void
    {
        [$runner, $fake] = $this->gate($this->answer());

        $runner->run($this->app(['https://packagist.org/x']), '8.4', 'true');

        $run = self::gateCall($fake);
        self::assertNotContains('COMPOSER_AUTH', $run['command']);
        self::assertSame([], $run['env']);
        self::assertSame([], array_filter($fake->calls, static fn(array $c): bool => $c['command'][0] === 'git'));
    }

    public function test_the_sign_in_is_unset_after_composer_and_before_the_tests_and_the_extra_command(): void
    {
        $script = TargetImageRunner::containerScript('vendor/bin/phpunit', 'vendor/bin/proctor check', []);

        $install = (int) strpos($script, 'composer install');
        $unset = strpos($script, 'unset COMPOSER_AUTH');
        self::assertNotFalse($unset);
        self::assertGreaterThan($install, $unset);
        self::assertLessThan((int) strpos($script, 'vendor/bin/phpunit >'), $unset);
        self::assertLessThan((int) strpos($script, 'vendor/bin/proctor check'), $unset);
        self::assertSame(1, substr_count($script, 'unset COMPOSER_AUTH'));
        foreach ([['x'], [TargetImageRunner::LOCK_REFRESH]] as $update) {
            $s = TargetImageRunner::containerScript('t', null, $update);
            self::assertGreaterThan((int) strpos($s, 'composer update'), (int) strpos($s, 'unset COMPOSER_AUTH'));
        }
    }

    public function test_the_script_really_unsets_it_before_the_test_command(): void
    {
        if (DIRECTORY_SEPARATOR === '\\' || !is_executable('/bin/sh')) {
            self::markTestSkipped('Needs a POSIX shell.');
        }
        $script = TargetImageRunner::containerScript('echo "auth=[${COMPOSER_AUTH:-gone}]" > /dev/stderr', null);
        $dir = $this->tempDir();
        $process = proc_open(['/bin/sh', '-c', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, ['PATH' => (string) getenv('PATH'), 'COMPOSER_AUTH' => 'secret-in-env']);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        self::assertStringNotContainsString('secret-in-env', $out);
    }

    public function test_gate_output_is_redacted_and_a_refused_sign_in_leads_the_report(): void
    {
        $leak = "fatal: could not read https://oauth2:" . rawurlencode(self::PASSWORD) . "@git.wayne.edu/x\nraw " . self::PASSWORD . "\nThe requested URL returned error: 401";
        [$runner, ] = $this->gate($this->answer(), $leak . "\nBOOSTER_GATE_PHASE=install\nBOOSTER_GATE_EXIT=2\n", 2);

        $outcome = TargetImageRunner::gateOutcome($runner->run($this->app([self::REPO]), '8.4', 'true'));

        self::assertFalse($outcome->successful());
        self::assertStringContainsString('Composer could not sign in to git.wayne.edu', (string) $outcome->signIn);
        self::assertStringContainsString('refused it', (string) $outcome->signIn);
        $all = implode("\n", [...$outcome->output, (string) $outcome->signIn]);
        self::assertStringNotContainsString('s3cr', $all);
        self::assertStringContainsString('[redacted]', $all);
    }

    public function test_with_no_sign_in_found_the_outcome_carries_the_plain_message(): void
    {
        [$runner] = $this->gate(null, "could not read Username for 'https://git.wayne.edu': terminal prompts disabled\nBOOSTER_GATE_PHASE=install\nBOOSTER_GATE_EXIT=2\n", 2);

        $outcome = TargetImageRunner::gateOutcome($runner->run($this->app([self::REPO]), '8.4', 'true'));

        self::assertStringContainsString('found no sign-in to it in git on this computer', (string) $outcome->signIn);
        self::assertSame(\Waynestate\Booster\Run\GateOutcome::PHASE_INSTALL, $outcome->phase);
    }

    public function test_an_unreadable_composer_auth_note_reaches_the_report_once_and_never_shows_the_value(): void
    {
        [$runner] = $this->gate(null, "BOOSTER_GATE_PHASE=tests\n", 0, 'broken{value');
        $app = $this->app([self::REPO]);

        $first = TargetImageRunner::gateOutcome($runner->run($app, '8.4', 'true'));
        $second = TargetImageRunner::gateOutcome($runner->run($app, '8.4', 'true'));

        self::assertCount(1, $first->notes);
        self::assertStringNotContainsString('broken{value', $first->notes[0]);
        self::assertSame([], $second->notes);
    }
}
