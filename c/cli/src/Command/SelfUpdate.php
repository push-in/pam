<?php

declare(strict_types=1);

namespace Pam\Cli\Command;

use Pam\Cli\Command;
use Pam\Cli\Fail;
use Pam\Cli\Io;
use Pam\Cli\Ops\Manager\Manager;
use Pam\Cli\Ship\Distribution;
use Pam\Cli\Ship\Runtime;
use Pam\Cli\Ship\Semver;
use Pam\Cli\Ship\UpdateAuthority;

/**
 * `pam self-update [vX.Y.Z] [--check] [--allow-downgrade]` (port of
 * src/self_update.rs): installs a release only after its signed update
 * manifest verifies against the build's pinned identity.
 */
final class SelfUpdate implements Command
{
    private const MAX_RELEASE_METADATA_BYTES = 1024 * 1024;
    private const MAX_UPDATE_MANIFEST_BYTES = 256 * 1024;
    private const MAX_INSTALL_ARCHIVE_BYTES = 1024 * 1024 * 1024;
    private const RELEASE_CONNECT_TIMEOUT_SECONDS = '15';
    private const RELEASE_MAX_TIME_SECONDS = '30';

    private const CURRENT = 0;
    private const UPGRADE = 1;
    private const EXPLICIT_DOWNGRADE = 2;

    private ?UpdateAuthority $authority;

    /**
     * Tests inject the authority, the installer and the installation root;
     * production uses the identities pinned into the installation, its
     * install.sh and the root of the running binary.
     */
    public function __construct(
        ?UpdateAuthority $authority = null,
        private readonly ?string $installer = null,
        private readonly ?string $installRoot = null,
    ) {
        $this->authority = $authority;
    }

    public static function names(): array
    {
        return ['self-update'];
    }

    public function run(array $args, Io $io): int
    {
        $check = false;
        $allowDowngrade = false;
        $version = null;
        foreach ($args as $argument) {
            if ($argument === '--check') {
                $check = true;
            } elseif ($argument === '--allow-downgrade') {
                $allowDowngrade = true;
            } elseif (str_starts_with($argument, '-')) {
                throw Runtime::fail("unknown self-update option: {$argument}");
            } elseif ($version === null) {
                $version = $argument;
            } else {
                throw Runtime::fail('self-update accepts at most one release version');
            }
        }
        if ($version !== null && !Semver::validRelease($version)) {
            throw Runtime::fail('release version must use vMAJOR.MINOR.PATCH');
        }
        if ($allowDowngrade && ($check || $version === null)) {
            throw Runtime::fail('--allow-downgrade requires one explicit release version');
        }
        if ($check) {
            return $this->checkLatest($version, $io);
        }
        $automaticallyDiscovered = $version === null;
        $selected = $version ?? $this->latestRelease();
        if ($automaticallyDiscovered) {
            $this->authorization($selected, true);
        }
        if ($this->transition($selected, $allowDowngrade) === self::CURRENT) {
            $io->out("PAM {$selected} is already installed.\n");
            return 0;
        }
        return $this->install($selected, $automaticallyDiscovered, $io);
    }

    private function transition(string $candidate, bool $allowDowngrade): int
    {
        if (!str_starts_with($candidate, 'v')) {
            throw Runtime::fail('release version must use canonical SemVer');
        }
        $candidateText = substr($candidate, 1);
        $parsed = Semver::parse($candidateText) ?? throw Runtime::fail('release version must use canonical SemVer');
        $currentText = Runtime::version();
        $current = Semver::parse($currentText) ?? throw Runtime::fail('the running PAM version is not valid SemVer');
        $order = Semver::compare($parsed, $current);
        if ($order === 0) {
            return self::CURRENT;
        }
        if ($order > 0) {
            return self::UPGRADE;
        }
        if ($allowDowngrade) {
            return self::EXPLICIT_DOWNGRADE;
        }
        throw Runtime::fail(
            "refusing to replace PAM v{$currentText} with older release v{$candidateText}; "
            . 'pass --allow-downgrade with that explicit version',
        );
    }

    private function checkLatest(?string $requested, Io $io): int
    {
        $automaticallyDiscovered = $requested === null;
        $latest = $requested ?? $this->latestRelease();
        $current = 'v' . Runtime::version();
        if ($automaticallyDiscovered) {
            $this->authorization($latest, true);
        }
        if ($this->transition($latest, false) === self::CURRENT) {
            $io->out("PAM {$current} is up to date.\n");
            return 0;
        }
        if (!$automaticallyDiscovered) {
            $this->authorization($latest, false);
        }
        $io->out("PAM {$latest} is available and cryptographically authorized; installed version is {$current}.\n");
        $io->out("Run `pam self-update {$latest}` to install it.\n");
        return 10;
    }

    /**
     * The latest release tag: the GitHub API first, with a token when one is
     * set (`releaseApiToken()`; anonymous calls get 60 an hour per IP), then the
     * `releases/latest` page, whose redirect names the tag without the API
     * or its rate limit. The tag is only a candidate: install and --check
     * still require its signed update manifest.
     */
    private function latestRelease(): string
    {
        $repository = self::environment('PAM_GITHUB_REPOSITORY') ?? 'push-in/pam';
        $api = self::environment('PAM_RELEASE_API_URL') ?? "https://api.github.com/repos/{$repository}/releases/latest";
        $page = self::environment('PAM_RELEASE_LATEST_URL') ?? "https://github.com/{$repository}/releases/latest";
        self::validateHttpsUrl($api, 'release API');
        self::validateHttpsUrl($page, 'latest release page');
        $lookup = self::queryReleaseApi($api);
        if ($lookup['tag'] !== null) {
            return $lookup['tag'];
        }
        $redirect = self::followLatestRedirect($page);
        if ($redirect['tag'] !== null) {
            return $redirect['tag'];
        }
        $explicit = 'or name the release: `pam self-update vX.Y.Z` (the releases are listed at '
            . "https://github.com/{$repository}/releases)";
        throw new Fail(
            "cannot find the latest PAM release: {$lookup['problem']}, and {$redirect['problem']}",
            Fail::NETWORK,
            fix: $lookup['rateLimited']
                ? 'wait for the GitHub API rate limit to reset, set '
                    . (self::isGitHubApi($api) ? 'GITHUB_TOKEN' : 'PAM_RELEASE_API_TOKEN') . ", {$explicit}"
                : "check the network connection and proxy settings, {$explicit}",
        );
    }

    /**
     * The API's `tag_name`, or why there is none. A metadata document that
     * arrives but is not valid stays a hard failure: it is not a network issue.
     *
     * @return array{tag: ?string, problem: string, rateLimited: bool}
     */
    private static function queryReleaseApi(string $url): array
    {
        $directory = self::privateDirectory();
        try {
            $headers = "{$directory}/headers";
            $arguments = ['--dump-header', $headers, '--header', 'Accept: application/vnd.github+json'];
            [$token, $variable] = self::releaseApiToken($url);
            if ($token !== null) {
                if (preg_match('/^[\x21-\x7e]{1,1024}$/', $token) !== 1) {
                    throw Runtime::fail("{$variable} is not a valid token");
                }
                // From a 0600 file, never in argv, where other users can read it.
                $authorization = "{$directory}/authorization";
                if (@file_put_contents($authorization, "Authorization: Bearer {$token}\n") === false || !@chmod($authorization, 0600)) {
                    throw Runtime::fail('cannot prepare the GitHub API request');
                }
                $arguments = [...$arguments, '--header', "@{$authorization}"];
            }
            $output = self::request($url, self::MAX_RELEASE_METADATA_BYTES, $arguments, true);
            $response = is_file($headers) ? (string) file_get_contents($headers, false, null, 0, 65536) : '';
        } finally {
            self::removeDirectory($directory);
        }
        if ($output['code'] === -1) {
            throw Runtime::fail('cannot query PAM releases with curl: No such file or directory (os error 2)');
        }
        $status = (int) substr($output['stdout'], -3);
        $body = substr($output['stdout'], 0, -3);
        if ($output['code'] !== 0 || $status === 0) {
            return ['tag' => null, 'problem' => "the release API could not be reached (curl exit status {$output['code']})", 'rateLimited' => false];
        }
        if ($status !== 200) {
            $rateLimited = $status === 429
                || ($status === 403 && preg_match('/^x-ratelimit-remaining:\s*0\s*$/mi', $response) === 1);
            return [
                'tag' => null,
                'problem' => $rateLimited
                    ? "the GitHub API rate limit is exhausted (HTTP {$status})"
                    : "the release API answered HTTP {$status}",
                'rateLimited' => $rateLimited,
            ];
        }
        if ($output['truncated'] || strlen($body) > self::MAX_RELEASE_METADATA_BYTES) {
            throw Runtime::fail('release metadata exceeds one MiB');
        }
        $metadata = json_decode($body, false, 512);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw Runtime::fail('invalid release metadata: ' . json_last_error_msg());
        }
        $tag = $metadata instanceof \stdClass && isset($metadata->tag_name) && is_string($metadata->tag_name)
            ? $metadata->tag_name
            : null;
        if ($tag === null || !Semver::validRelease($tag)) {
            throw Runtime::fail('latest release does not contain a valid SemVer tag');
        }
        return ['tag' => $tag, 'problem' => '', 'rateLimited' => false];
    }

    /**
     * The bearer token for the release API and the variable that holds it.
     * PAM_RELEASE_API_TOKEN goes to whichever API is configured (a mirror).
     * GH_TOKEN, then GITHUB_TOKEN (the order of `gh`), go only to
     * https://api.github.com: a CI that exports its GitHub token and points
     * PAM_RELEASE_API_URL at a mirror must not hand that token to the mirror.
     * An empty variable counts as unset.
     *
     * @return array{0: ?string, 1: string}
     */
    private static function releaseApiToken(string $api): array
    {
        $names = self::isGitHubApi($api)
            ? ['PAM_RELEASE_API_TOKEN', 'GH_TOKEN', 'GITHUB_TOKEN']
            : ['PAM_RELEASE_API_TOKEN'];
        foreach ($names as $name) {
            $token = self::environment($name);
            if ($token !== null && $token !== '') {
                return [$token, $name];
            }
        }
        return [null, ''];
    }

    /**
     * Whether the URL is on https://api.github.com itself. A literal prefix up
     * to the first slash of the path leaves no room for userinfo, a port or a
     * look-alike host, whatever parser reads the URL afterwards.
     */
    private static function isGitHubApi(string $url): bool
    {
        return str_starts_with($url, 'https://api.github.com/');
    }

    /**
     * The tag that `<repository>/releases/latest` redirects to
     * (`<repository>/releases/tag/vX.Y.Z`), without following it.
     *
     * @return array{tag: ?string, problem: string}
     */
    private static function followLatestRedirect(string $page): array
    {
        $output = Runtime::capture([
            'curl',
            '--proto', '=https',
            '--tlsv1.2',
            '--connect-timeout', self::RELEASE_CONNECT_TIMEOUT_SECONDS,
            '--max-time', self::RELEASE_MAX_TIME_SECONDS,
            '--silent',
            '--output', '/dev/null',
            '--write-out', '%{http_code} %{redirect_url}',
            $page,
        ], null, 8192);
        if ($output['code'] === -1) {
            throw Runtime::fail('cannot query PAM releases with curl: No such file or directory (os error 2)');
        }
        if ($output['code'] !== 0) {
            return ['tag' => null, 'problem' => "{$page} could not be reached (curl exit status {$output['code']})"];
        }
        [$status, $location] = explode(' ', trim($output['stdout']), 2) + [1 => ''];
        $prefix = preg_replace('~/latest$~', '/tag/', $page);
        if (!in_array($status, ['301', '302', '303', '307', '308'], true) || !is_string($prefix) || !str_starts_with($location, $prefix)) {
            return ['tag' => null, 'problem' => "{$page} did not redirect to a release (HTTP {$status})"];
        }
        $tag = rawurldecode(substr($location, strlen($prefix)));
        if (!Semver::validRelease($tag)) {
            return ['tag' => null, 'problem' => "{$page} did not redirect to a release tag"];
        }
        return ['tag' => $tag, 'problem' => ''];
    }

    private static function privateDirectory(): string
    {
        $base = rtrim(sys_get_temp_dir(), '/');
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $directory = "{$base}/pam-release-lookup-" . bin2hex(random_bytes(8));
            if (@mkdir($directory, 0700)) {
                return $directory;
            }
        }
        throw Runtime::fail('cannot create a private temporary directory for the release lookup');
    }

    private static function removeDirectory(string $directory): void
    {
        foreach (['headers', 'authorization'] as $name) {
            @unlink("{$directory}/{$name}");
        }
        @rmdir($directory);
    }

    private static function validateHttpsUrl(string $url, string $label): void
    {
        if (!str_starts_with($url, 'https://')) {
            throw Runtime::fail("{$label} must use HTTPS");
        }
        if (strlen($url) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            throw Runtime::fail("{$label} URL is invalid or exceeds 4 KiB");
        }
    }

    /** curl with the Rust flags; stdout bounded, stderr captured (not shown). */
    private static function download(string $url, int $maximum, string $startError): array
    {
        $output = self::request($url, $maximum, [], false);
        if ($output['code'] === -1) {
            throw Runtime::fail("{$startError}: No such file or directory (os error 2)");
        }
        return $output;
    }

    /**
     * One HTTPS GET with the Rust flags. With $status, HTTP errors do not fail
     * curl and the 3-digit status ends stdout.
     *
     * @param list<string> $arguments
     * @return array{code: int, stdout: string, stderr: string, truncated: bool}
     */
    private static function request(string $url, int $maximum, array $arguments, bool $status): array
    {
        return Runtime::capture([
            'curl',
            '--proto', '=https',
            '--proto-redir', '=https',
            '--tlsv1.2',
            '--connect-timeout', self::RELEASE_CONNECT_TIMEOUT_SECONDS,
            '--max-time', self::RELEASE_MAX_TIME_SECONDS,
            '--max-filesize', (string) $maximum,
            ...($status ? ['--write-out', '%{http_code}'] : ['--fail']),
            '--silent',
            '--show-error',
            '--location',
            ...$arguments,
            $url,
        ], null, $maximum + ($status ? 4 : 1));
    }

    /** @return array{sha256: string, bytes: int} */
    private function authorization(string $version, bool $requireFreshness): array
    {
        $this->authority ??= UpdateAuthority::pinned();
        $identities = $this->authority->identities();
        [$target, $platformCode, $architectureCode] = self::updateTarget();
        $repository = self::environment('PAM_GITHUB_REPOSITORY') ?? 'push-in/pam';
        $releaseBase = self::environment('PAM_RELEASE_BASE_URL') ?? "https://github.com/{$repository}/releases/download";
        self::validateHttpsUrl($releaseBase, 'release base');
        $url = "{$releaseBase}/{$version}/pam-{$version}-{$target}.update.json";
        self::validateHttpsUrl($url, 'update manifest');
        $output = self::download($url, self::MAX_UPDATE_MANIFEST_BYTES, 'cannot download signed PAM update manifest');
        if ($output['code'] !== 0) {
            throw Runtime::fail("signed update manifest download failed with exit status: {$output['code']}");
        }
        if ($output['truncated'] || strlen($output['stdout']) > self::MAX_UPDATE_MANIFEST_BYTES) {
            throw Runtime::fail('signed update manifest exceeds 256 KiB');
        }
        $authorization = Distribution::authorizeUpdate(
            $output['stdout'],
            $identities,
            $version,
            $platformCode,
            $architectureCode,
            $requireFreshness ? time() : null,
        );
        if ($authorization['bytes'] > self::MAX_INSTALL_ARCHIVE_BYTES) {
            throw Runtime::fail('signed update archive exceeds the installer one-GiB limit');
        }
        return $authorization;
    }

    /** @return array{0: string, 1: int, 2: int} */
    private static function updateTarget(): array
    {
        return match (Runtime::os() . ':' . Runtime::arch()) {
            'linux:x86_64' => ['linux-x86_64', 1, 1],
            'linux:aarch64' => ['linux-aarch64', 1, 2],
            'macos:x86_64' => ['macos-x86_64', 2, 1],
            'macos:aarch64' => ['macos-arm64', 2, 2],
            default => throw Runtime::fail('official PAM self-update does not support this target'),
        };
    }

    private function install(string $version, bool $requireFreshness, Io $io): int
    {
        if (Runtime::os() === 'windows') {
            throw Runtime::fail('official PAM self-update currently supports Linux releases');
        }
        $placement = $this->placement();
        $authorization = $this->authorization($version, $requireFreshness);
        $path = $this->temporaryInstaller();
        try {
            $code = Runtime::passthru(
                [$path, $version],
                null,
                ['PAM_EXPECTED_ARCHIVE_SHA256' => $authorization['sha256']] + $placement['environment'],
            );
        } catch (\Throwable $error) {
            $removed = @unlink($path);
            throw $removed ? $error : Runtime::fail(
                "{$error->getMessage()}; additionally cannot remove temporary installer: " . Runtime::osError($path),
            );
        }
        $removed = @unlink($path);
        if ($code !== 0) {
            if (!$removed) {
                throw Runtime::fail('cannot remove failed temporary installer: ' . Runtime::osError($path));
            }
            throw Runtime::fail("PAM installer failed with exit status: {$code}");
        }
        if (!$removed) {
            throw Runtime::fail('cannot remove temporary installer: ' . Runtime::osError($path));
        }
        $binDirectory = $placement['environment']['PAM_BIN_DIR'] ?? null;
        $this->reportActivation($version, $placement['root'], $placement['link'], $binDirectory, $io);
        foreach (Manager::updateNotice($binDirectory) as $line) {
            $io->out("{$line}\n");
        }
        return 0;
    }

    /**
     * Where install.sh must put the update so that the `pam` the user runs
     * moves to it. An installer layout is <PAM_INSTALL_DIR>/v<version>-<target>,
     * activated by <PAM_BIN_DIR>/pam. Without the two variables the installer
     * falls back to ~/.local, so an installation under another prefix got a
     * second copy there and kept running the old release. A variable the user
     * exported wins. Outside the installer layout (a source build, an archive
     * unpacked by hand), or when no `pam` link runs this release, the
     * installer keeps its own choice and reportActivation() says so.
     *
     * @return array{root: string, link: ?string, environment: array<string, string>}
     */
    private function placement(): array
    {
        $root = $this->installRoot ?? Runtime::installRoot();
        $link = Manager::installedLink($root . '/bin/pam-run');
        $environment = [];
        [$target] = self::updateTarget();
        if ($link !== null && basename($root) === 'v' . Runtime::version() . '-' . $target) {
            if (!self::exported('PAM_INSTALL_DIR')) {
                $environment['PAM_INSTALL_DIR'] = dirname($root);
            }
            if (!self::exported('PAM_BIN_DIR')) {
                $environment['PAM_BIN_DIR'] = dirname($link);
            }
        }
        foreach ($environment as $name => $directory) {
            if (!is_dir($directory) || !is_writable($directory)) {
                throw new Fail(
                    "cannot update PAM in place: {$directory} ({$name} of the running installation) is not writable",
                    Fail::COMMAND,
                    null,
                    "run `pam self-update` as the user that installed PAM, or export {$name} to install elsewhere",
                );
            }
        }
        return ['root' => $root, 'link' => $link, 'environment' => $environment];
    }

    /**
     * Says "complete" only when the `pam` link that runs this release now
     * runs $version: an exported PAM_BIN_DIR elsewhere, or an installation
     * that install.sh did not make, leaves that link on the old release.
     */
    private function reportActivation(string $version, string $root, ?string $link, ?string $binDirectory, Io $io): void
    {
        [$target] = self::updateTarget();
        $current = 'v' . Runtime::version();
        $activated = rtrim($binDirectory ?? Manager::activationDirectory() ?? '~/.local/bin', '/') . '/pam';
        if ($link === null) {
            $io->out(
                "PAM update complete: {$activated} runs {$version}. No `pam` link runs the release at {$root}, "
                . "so that copy stays on {$current}.\n",
            );
            return;
        }
        $resolved = realpath($link);
        if ($resolved !== false && basename(dirname($resolved, 2)) === "{$version}-{$target}") {
            $io->out("PAM update complete. The next command uses the new release.\n");
            return;
        }
        throw new Fail(
            "PAM {$version} was installed and {$activated} runs it, but {$link}, the pam that ran this update, "
            . "still runs {$current}",
            Fail::COMMAND,
            null,
            self::exported('PAM_BIN_DIR')
                ? "unset PAM_BIN_DIR and PAM_INSTALL_DIR to update {$link} in place, or put " . dirname($activated) . ' first on PATH'
                : "reinstall {$link} with install.sh (PAM_INSTALL_DIR and PAM_BIN_DIR name its directories) so that updates move it",
        );
    }

    /** A variable install.sh reads as set (`${NAME:-default}`: set and not empty). */
    private static function exported(string $name): bool
    {
        $value = getenv($name);
        return is_string($value) && $value !== '';
    }

    /** The release installer: the installation's copy, else the source checkout's. */
    private function installerSource(): string
    {
        $candidates = $this->installer !== null
            ? [$this->installer]
            : [Runtime::installRoot() . '/share/pam/install.sh', dirname(__DIR__, 4) . '/install.sh'];
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $source = @file_get_contents($candidate);
                if ($source !== false && $source !== '') {
                    return $source;
                }
            }
        }
        throw Runtime::fail('cannot locate the verified PAM installer; reinstall PAM from a verified release');
    }

    /** A private (0700) copy of the installer in the temporary directory. */
    private function temporaryInstaller(): string
    {
        $source = $this->installerSource();
        $directory = rtrim(sys_get_temp_dir(), '/');
        for ($attempt = 0; $attempt < 32; $attempt++) {
            $path = sprintf('%s/pam-self-update-%d-%d.sh', $directory, getmypid(), $attempt);
            $previous = umask(0077);
            $handle = @fopen($path, 'xb');
            umask($previous);
            if ($handle === false) {
                if (file_exists($path) || is_link($path)) {
                    continue;
                }
                throw Runtime::fail('cannot create temporary installer: ' . Runtime::osError($path));
            }
            $written = fwrite($handle, $source) === strlen($source) && fflush($handle);
            $synced = $written && (!function_exists('fsync') || fsync($handle));
            fclose($handle);
            if (!$written) {
                @unlink($path);
                throw Runtime::fail('cannot write temporary installer: write error');
            }
            if (!$synced) {
                @unlink($path);
                throw Runtime::fail('cannot sync temporary installer: I/O error');
            }
            if (!@chmod($path, 0700)) {
                @unlink($path);
                throw Runtime::fail('cannot secure temporary installer: ' . Runtime::osError($path));
            }
            return $path;
        }
        throw Runtime::fail('cannot allocate a unique temporary installer path');
    }

    /** Rust `env::var`: unset or non-UTF-8 values fall back to the default. */
    private static function environment(string $name): ?string
    {
        $value = getenv($name);
        return is_string($value) && preg_match('//u', $value) === 1 ? $value : null;
    }
}
