<?php

declare(strict_types=1);

namespace Waynestate\Booster\Run;

use stdClass;

/**
 * The gate container's sign-in to git.wayne.edu, for the one thing that needs
 * it: Composer fetching the app's private packages (every Sourdough app
 * requires Playbook from there). The person is signed in on their own
 * computer; the container is not, so `composer update` stopped on "could not
 * read Username".
 *
 * The rules follow Parity's composerauth.go:
 * - an app needs a sign-in only when composer.lock (else composer.json's
 *   repositories) has an https source or dist on exactly git.wayne.edu; a
 *   look-alike host and an http address do not count, and then nothing is
 *   asked and nothing is passed;
 * - the sign-in comes from `git credential fill` (never approved or
 *   rejected, never a prompt, ten seconds at most), or from the person's own
 *   COMPOSER_AUTH, which is extended and never replaced.
 *
 * The value (COMPOSER_AUTH JSON) lives only in this object and in the
 * environment of the container engine's process. It is never an argument,
 * and redact() is the last guard on anything the gate prints.
 */
final class GitSignIn
{
    public const HOST = 'git.wayne.edu';

    public const ENV = 'COMPOSER_AUTH';

    private const GIT_ENV = ['GIT_TERMINAL_PROMPT' => '0', 'GCM_INTERACTIVE' => 'never', 'GIT_ASKPASS' => '', 'SSH_ASKPASS' => ''];

    /** What Composer and git print when git.wayne.edu would not let them in. */
    private const FAILURE = '/could not read Username for \'https:\/\/git\.wayne\.edu|terminal prompts disabled|Authentication failed|Invalid credentials|HTTP Basic: Access denied|The requested URL returned error: 40[134]|\b401 Unauthorized|\b403 Forbidden/i';

    private const SSH_FAILURE = '/Permission denied \(publickey|Host key verification failed|Could not read from remote repository/i';

    /**
     * What was decided per app folder, so git is asked once per command.
     *
     * @var array<string, array{needs: bool, auth: ?string, from: string, timedOut: bool, invalid: bool, urls: list<string>, ssh: list<string>}>
     */
    private array $apps = [];

    /**
     * Every secret handed out so far, for redact().
     *
     * @var list<string>
     */
    private array $secrets = [];

    /** @var array<string, true> the apps whose unusable-COMPOSER_AUTH line was already given */
    private array $noted = [];

    /**
     * @param ?string $personsAuth the person's own COMPOSER_AUTH (null or empty: none)
     */
    public function __construct(
        private readonly ProcessRunner $processes,
        private readonly ?string $personsAuth = null,
    ) {}

    public static function fromEnvironment(ProcessRunner $processes): self
    {
        $value = getenv(self::ENV);

        return new self($processes, $value === false ? null : $value);
    }

    /**
     * The COMPOSER_AUTH JSON for this app's gate containers, or null when the
     * app needs none (or none could be found).
     */
    public function auth(string $appPath): ?string
    {
        return $this->decide($appPath)['auth'];
    }

    /** One line when the person's COMPOSER_AUTH is not usable JSON and went through unchanged; it never shows the value. */
    public function note(string $appPath): ?string
    {
        $app = $this->decide($appPath);
        if (!$app['invalid'] || isset($this->noted[$appPath])) {
            return null;
        }
        $this->noted[$appPath] = true;

        return 'Your COMPOSER_AUTH is not a JSON object, so Booster passed it to the gate unchanged and added no git.wayne.edu sign-in.';
    }

    /**
     * The plain-words line for a gate whose Composer failed on a git.wayne.edu
     * sign-in or an ssh address, or null when it failed on something else.
     * $text is the gate's output (already redacted).
     */
    public function explain(string $appPath, string $text): ?string
    {
        $app = $this->decide($appPath);
        $ssh = $app['ssh'];
        if ($app['needs'] && preg_match(self::FAILURE, $text) === 1) {
            $repo = $app['urls'][0] ?? 'https://' . self::HOST . '/<group>/<repository>';
            $fix = sprintf('Fix: run `git ls-remote %s HEAD` once on your own computer (it signs you in and git remembers it), then run Booster again; or set COMPOSER_AUTH. Never put a token in the repository.', $repo);
            if ($app['auth'] === null) {
                $why = $app['timedOut'] ? 'git did not answer within ten seconds when Booster asked it for one' : 'Booster found no sign-in to it in git on this computer';

                return sprintf('Composer could not sign in to %s: the gate container has no sign-in of its own, and %s. %s', self::HOST, $why, $fix);
            }
            $source = $app['from'] === 'composer-auth' ? 'your COMPOSER_AUTH' : "git's stored sign-in";

            return sprintf('Composer could not sign in to %s: Booster passed it %s, and %s refused it (a changed or expired token is the usual cause). %s', self::HOST, $source, self::HOST, $fix);
        }
        if ($ssh !== [] && preg_match(self::SSH_FAILURE, $text) === 1) {
            return sprintf('Composer could not fetch %s from %s over ssh: the gate container has no ssh key. The https address works with your sign-in: change the repository to https://%s/<group>/<repository>.', $ssh[0], self::HOST, self::HOST);
        }

        return null;
    }

    /** Replaces every secret this object handed out with [redacted], in its raw, JSON-escaped and URL-encoded forms. */
    public function redact(string $text): string
    {
        foreach ($this->secrets as $secret) {
            $forms = [
                $secret,
                substr((string) json_encode($secret, JSON_UNESCAPED_UNICODE), 1, -1),
                substr((string) json_encode($secret, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1),
                rawurlencode($secret),
                urlencode($secret),
            ];
            foreach (array_unique($forms) as $form) {
                if ($form !== '') {
                    $text = str_replace($form, '[redacted]', $text);
                }
            }
        }

        return $text;
    }

    /**
     * @return array{needs: bool, auth: ?string, from: string, timedOut: bool, invalid: bool, urls: list<string>, ssh: list<string>}
     */
    private function decide(string $appPath): array
    {
        if (isset($this->apps[$appPath])) {
            return $this->apps[$appPath];
        }
        [$urls, $paths, $ssh] = $this->sources($appPath);
        $app = ['needs' => $urls !== [], 'auth' => null, 'from' => 'none', 'timedOut' => false, 'invalid' => false, 'urls' => $urls, 'ssh' => $ssh];
        if ($urls !== []) {
            $app = $this->sign($appPath, $paths, $app);
        }

        return $this->apps[$appPath] = $app;
    }

    /**
     * @param list<string>                                                                                                                                       $paths
     * @param array{needs: bool, auth: ?string, from: string, timedOut: bool, invalid: bool, urls: list<string>, ssh: list<string>} $app
     *
     * @return array{needs: bool, auth: ?string, from: string, timedOut: bool, invalid: bool, urls: list<string>, ssh: list<string>}
     */
    private function sign(string $appPath, array $paths, array $app): array
    {
        $own = $this->personsAuth === null ? '' : trim($this->personsAuth);
        $base = null;
        if ($own !== '') {
            $base = json_decode($own);
            if (!$base instanceof stdClass) {
                // Passed as it is; the value is a secret even when it is broken, so it is redacted too.
                $this->remember($own);
                $app['auth'] = $this->personsAuth;
                $app['from'] = 'composer-auth';
                $app['invalid'] = true;

                return $app;
            }
            $this->collect($base);
            $basic = $base->{'http-basic'} ?? null;
            if ($basic !== null && !$basic instanceof stdClass) {
                $this->remember($own);
                $app['auth'] = $own;
                $app['from'] = 'composer-auth';
                $app['invalid'] = true;

                return $app;
            }
            if ($basic !== null) {
                foreach (array_keys(get_object_vars($basic)) as $host) {
                    if (strtolower((string) $host) === self::HOST) {
                        $app['auth'] = $own;
                        $app['from'] = 'composer-auth';

                        return $app;
                    }
                }
            }
        }

        [$user, $pass, $timedOut] = $this->ask($appPath, $paths);
        $app['timedOut'] = $timedOut;
        if ($user === null || $pass === null) {
            // The person's own COMPOSER_AUTH still goes through, with nothing added.
            if ($base !== null) {
                $app['auth'] = $own;
                $app['from'] = 'composer-auth';
            }

            return $app;
        }
        $this->remember($pass);
        $base ??= new stdClass();
        $basic = $base->{'http-basic'} ?? new stdClass();
        $basic->{self::HOST} = (object) ['username' => $user, 'password' => $pass];
        $base->{'http-basic'} = $basic;
        $app['auth'] = (string) json_encode($base, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $app['from'] = 'git';

        return $app;
    }

    /**
     * Asks git's credential helpers, the way a `git clone` would, for each
     * repository path until one answers. Nothing is approved or rejected.
     *
     * @param list<string> $paths
     *
     * @return array{?string, ?string, bool} user, password, whether git hung
     */
    private function ask(string $appPath, array $paths): array
    {
        if (!$this->processes instanceof InputProcessRunner) {
            return [null, null, false];
        }
        $timedOut = false;
        foreach ($paths as $path) {
            $input = "protocol=https\nhost=" . self::HOST . "\npath=" . $path . "\n\n";
            $result = $this->processes->runWithInput(['git', 'credential', 'fill'], $input, is_dir($appPath) ? $appPath : null, self::GIT_ENV, 10);
            if ($result->exitCode === 124) {
                $timedOut = true;
                continue;
            }
            if (!$result->successful()) {
                continue;
            }
            $user = null;
            $pass = null;
            foreach (preg_split('/\R/', $result->stdout) ?: [] as $line) {
                if (str_starts_with($line, 'username=')) {
                    $user = substr($line, 9);
                } elseif (str_starts_with($line, 'password=')) {
                    $pass = substr($line, 9);
                }
            }
            if ($user !== null && $user !== '' && $pass !== null && $pass !== '') {
                return [$user, $pass, false];
            }
        }

        return [null, null, $timedOut];
    }

    /**
     * The https addresses on exactly git.wayne.edu (from composer.lock's
     * sources and dists, else composer.json's repositories), their repository
     * paths without the leading slash (what a per-repository stored sign-in is
     * matched on), and the ssh addresses on that host.
     *
     * @return array{list<string>, list<string>, list<string>}
     */
    private function sources(string $appPath): array
    {
        $candidates = [];
        $lock = @file_get_contents($appPath . '/composer.lock');
        $data = $lock === false ? null : json_decode($lock, true);
        if (is_array($data)) {
            foreach ([...(array) ($data['packages'] ?? []), ...(array) ($data['packages-dev'] ?? [])] as $package) {
                foreach (['source', 'dist'] as $kind) {
                    if (is_array($package) && is_array($package[$kind] ?? null) && is_string($package[$kind]['url'] ?? null)) {
                        $candidates[] = $package[$kind]['url'];
                    }
                }
            }
        } else {
            $json = @file_get_contents($appPath . '/composer.json');
            $data = $json === false ? null : json_decode($json, true);
            if (is_array($data) && is_array($data['repositories'] ?? null)) {
                foreach ($data['repositories'] as $repository) {
                    if (is_array($repository) && is_string($repository['url'] ?? null)) {
                        $candidates[] = $repository['url'];
                    }
                }
            }
        }

        $urls = [];
        $paths = [];
        $ssh = [];
        foreach ($candidates as $candidate) {
            if (preg_match('#^(?:ssh://)?[A-Za-z0-9_.-]+@' . preg_quote(self::HOST, '#') . '[:/]#i', $candidate) === 1) {
                $ssh[] = self::bare($candidate);
                continue;
            }
            $parts = parse_url($candidate);
            if ($parts === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || strtolower((string) ($parts['host'] ?? '')) !== self::HOST) {
                continue;
            }
            $path = ltrim((string) ($parts['path'] ?? ''), '/');
            if (in_array($path, $paths, true)) {
                continue;
            }
            $paths[] = $path;
            // The address goes into a message, so a sign-in embedded in it is dropped.
            $urls[] = 'https://' . self::HOST . '/' . $path;
        }

        return [$urls, $paths, array_values(array_unique($ssh))];
    }

    private static function bare(string $address): string
    {
        return (string) preg_replace('#^(ssh://)?[^@/]*:[^@/]*@#', '$1', $address);
    }

    private function remember(string $secret): void
    {
        if (strlen($secret) >= 4 && !in_array($secret, $this->secrets, true)) {
            $this->secrets[] = $secret;
        }
    }

    /** Every secret string in the person's own COMPOSER_AUTH (passwords and tokens, not user names), so redact() covers them too. */
    private function collect(stdClass $auth): void
    {
        foreach (get_object_vars($auth) as $section => $value) {
            $this->leaves($value, $section === 'http-basic');
        }
    }

    private function leaves(mixed $value, bool $basic, ?string $key = null): void
    {
        if (is_string($value)) {
            if (!($basic && $key === 'username')) {
                $this->remember($value);
            }

            return;
        }
        if (is_object($value) || is_array($value)) {
            foreach ((array) $value as $k => $v) {
                $this->leaves($v, $basic, (string) $k);
            }
        }
    }
}
