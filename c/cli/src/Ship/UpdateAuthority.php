<?php

declare(strict_types=1);

namespace Pam\Cli\Ship;

/**
 * The update-signing identities pinned into this PAM build.
 *
 * Rust compiled `PAM_UPDATE_SIGNING_IDENTITY_SHA256` and
 * `PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256` into the binary with
 * `option_env!`. The C build bakes the same build-time variables into
 * `<install>/share/pam/update-authority.json` (c/mk/cli-c.mk), next to the
 * binary and with the same ownership, so the trust root is still fixed when
 * the release is built. No runtime environment variable can change it.
 */
final class UpdateAuthority
{
    private const FILE = 'share/pam/update-authority.json';
    private const MAX_FILE_BYTES = 4096;
    private const NO_IDENTITY = 'this PAM build has no pinned update-signing identity; install from a verified release';

    /** @param list<string> $identities current identity first, then an optional successor */
    public function __construct(private readonly array $identities)
    {
    }

    /** The identities pinned into the running installation. */
    public static function pinned(): self
    {
        return self::fromFile(Runtime::installRoot() . '/' . self::FILE);
    }

    public static function fromFile(string $path): self
    {
        $stat = Files::lstat($path);
        if ($stat === null) {
            return new self([]);
        }
        $invalid = "the pinned update authority {$path} is invalid; reinstall PAM from a verified release";
        if (Files::isSymlink($stat) || !Files::isRegular($stat) || $stat['size'] > self::MAX_FILE_BYTES) {
            throw Runtime::fail($invalid);
        }
        $source = @file_get_contents($path);
        try {
            $document = $source === false ? null : Json::decode($source);
        } catch (\JsonException) {
            $document = null;
        }
        if (!$document instanceof \stdClass
            || array_keys(get_object_vars($document)) !== ['schemaVersion', 'identities']
            || $document->schemaVersion !== 1
            || !is_array($document->identities)
            || count($document->identities) > 2) {
            throw Runtime::fail($invalid);
        }
        foreach ($document->identities as $identity) {
            if (!is_string($identity) || preg_match('/^[0-9a-f]{64}$/', $identity) !== 1) {
                throw Runtime::fail($invalid);
            }
        }
        if (count($document->identities) === 2 && $document->identities[0] === $document->identities[1]) {
            throw Runtime::fail($invalid);
        }
        return new self($document->identities);
    }

    /**
     * The identities an update manifest may be signed by (Rust
     * `update_authorization`: the current identity must be 64 bytes).
     *
     * @return list<string>
     */
    public function identities(): array
    {
        $current = $this->identities[0] ?? '';
        if (strlen($current) !== 64) {
            throw Runtime::fail(self::NO_IDENTITY);
        }
        $identities = [$current];
        if (($this->identities[1] ?? '') !== '') {
            $identities[] = $this->identities[1];
        }
        return $identities;
    }
}
