<?php

declare(strict_types=1);

namespace AlexHackney\Doppler\Credentials;

use AlexHackney\Doppler\Exceptions\TokenNotFound;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * An Infisical Universal Auth client id and client secret, with where they came from.
 *
 * Redacted the same way Credential is: __toString and __debugInfo never carry the secret,
 * and reading it takes an explicit reveal(). The secret is also held in a
 * SensitiveParameterValue, because var_export() ignores __debugInfo and would otherwise
 * print a private property, and because that wrapper refuses to be serialised.
 *
 * Two sources, in order:
 *
 *   1. the pair of process environment variables, read with getenv(), never env()
 *   2. a JSON file, {"client_id": "...", "client_secret": "..."}, mode 0600
 */
final class InfisicalIdentity
{
    public const DEFAULT_FILE = '/etc/infisical/identity.json';

    public const DEFAULT_ID_VAR = 'INFISICAL_UNIVERSAL_AUTH_CLIENT_ID';

    public const DEFAULT_SECRET_VAR = 'INFISICAL_UNIVERSAL_AUTH_CLIENT_SECRET';

    private readonly SensitiveParameterValue $clientSecret;

    /**
     * @param  string  $clientId  An identifier rather than a secret, but still masked in output.
     * @param  string  $clientSecret  The raw secret. Never print this.
     * @param  string  $source  Human-readable origin, e.g. a file path.
     */
    public function __construct(
        private readonly string $clientId,
        #[SensitiveParameter]
        string $clientSecret,
        public readonly string $source,
    ) {
        $this->clientSecret = new SensitiveParameterValue($clientSecret);
    }

    /**
     * Resolve the identity described by the package config, environment first.
     *
     * @param  array<string, mixed>  $config
     *
     * @throws TokenNotFound
     */
    public static function resolve(array $config): self
    {
        [$idVar, $secretVar] = self::variableNames($config);

        $fromEnvironment = self::fromEnvironment($idVar, $secretVar);

        if ($fromEnvironment !== null) {
            return $fromEnvironment;
        }

        return self::fromFile(self::filePath($config), [
            sprintf('the %s and %s process environment variables (not set)', $idVar, $secretVar),
        ]);
    }

    /**
     * Whether the config or the process environment points at an Infisical identity.
     *
     * The default file path is deliberately not probed. No driver needs an identity yet,
     * so an install that never asked for one must not reach into /etc: the answer would
     * depend on the host, and open_basedir turns the probe into an exception.
     *
     * @param  array<string, mixed>  $config
     */
    public static function isConfigured(array $config): bool
    {
        [$idVar, $secretVar] = self::variableNames($config);

        return self::read($idVar) !== null
            || self::read($secretVar) !== null
            || self::configuredFile($config) !== null;
    }

    /**
     * The identity file named in the config, or null when the config names none.
     *
     * @param  array<string, mixed>  $config
     */
    public static function configuredFile(array $config): ?string
    {
        return self::setting($config, 'identity_file');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function filePath(array $config): string
    {
        return self::configuredFile($config) ?? self::DEFAULT_FILE;
    }

    /**
     * Read the pair from the real process environment.
     *
     * Null when neither is set. Half a pair is refused rather than skipped: falling
     * through to the file would silently use a different identity from the one the
     * operator was in the middle of supplying.
     *
     * @throws TokenNotFound
     */
    public static function fromEnvironment(
        string $idVar = self::DEFAULT_ID_VAR,
        string $secretVar = self::DEFAULT_SECRET_VAR,
    ): ?self {
        $clientId = self::read($idVar);
        $clientSecret = self::read($secretVar);

        if ($clientId === null && $clientSecret === null) {
            return null;
        }

        if ($clientId === null || $clientSecret === null) {
            throw self::unusable(sprintf(
                '%s is set but %s is not set. Both are needed, so set both or neither.',
                $clientId === null ? $secretVar : $idVar,
                $clientId === null ? $idVar : $secretVar,
            ));
        }

        return new self(
            clientId: $clientId,
            clientSecret: $clientSecret,
            source: sprintf('the %s and %s process environment variables', $idVar, $secretVar),
        );
    }

    /**
     * Read the identity file.
     *
     * Refused when group or others can read it. The check is skipped on Windows, where
     * PHP cannot set or see POSIX modes and every file reports 0666.
     *
     * @param  list<string>  $alreadyTried  Sources consulted before this one, for the message.
     *
     * @throws TokenNotFound
     */
    public static function fromFile(string $path, array $alreadyTried = []): self
    {
        $contents = self::readPrivateFile($path, $alreadyTried);

        $decoded = json_decode($contents, true);
        $clientId = is_array($decoded) ? ($decoded['client_id'] ?? null) : null;
        $clientSecret = is_array($decoded) ? ($decoded['client_secret'] ?? null) : null;

        if (
            ! is_string($clientId) || trim($clientId) === ''
            || ! is_string($clientSecret) || trim($clientSecret) === ''
        ) {
            // The contents are never quoted: a malformed file may still hold the secret.
            throw self::unusable(sprintf(
                '%s is not a JSON object with non-empty "client_id" and "client_secret" strings.',
                $path,
            ), $alreadyTried);
        }

        return new self(trim($clientId), trim($clientSecret), $path);
    }

    /**
     * The contents of a regular file that only its owner can read.
     *
     * The mode is checked on the open handle and the contents come from that same handle,
     * so a file swapped in after the check is never read. The type is checked on the path
     * first, without opening it, because opening a FIFO blocks.
     *
     * @param  list<string>  $alreadyTried
     *
     * @throws TokenNotFound
     */
    private static function readPrivateFile(string $path, array $alreadyTried): string
    {
        clearstatcache(true, $path);

        if (! file_exists($path)) {
            throw self::unusable($path.' (does not exist)', $alreadyTried);
        }

        if (! is_file($path)) {
            throw self::unusable($path.' (is not a regular file)', $alreadyTried);
        }

        $unreadable = $path.' (exists, but is not readable by the current user)';
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw self::unusable($unreadable, $alreadyTried);
        }

        try {
            $stat = fstat($handle);

            if ($stat === false) {
                throw self::unusable($path.' (could not be inspected, so it was not used)', $alreadyTried);
            }

            if (($stat['mode'] & 0170000) !== 0100000) {
                throw self::unusable($path.' (is not a regular file)', $alreadyTried);
            }

            if (PHP_OS_FAMILY !== 'Windows' && ($stat['mode'] & 0077) !== 0) {
                throw self::unusable(sprintf(
                    '%s is readable by group or others, so it was not used. Run: chmod 600 %s',
                    $path,
                    $path,
                ), $alreadyTried);
            }

            $contents = @stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if ($contents === false) {
            throw self::unusable($unreadable, $alreadyTried);
        }

        return $contents;
    }

    public function clientId(): string
    {
        return $this->clientId;
    }

    /**
     * The raw client secret. Only the login request should call this.
     */
    public function reveal(): string
    {
        /** @var string $secret The constructor wraps a string. */
        $secret = $this->clientSecret->getValue();

        return $secret;
    }

    /**
     * The last four characters of the client id. Nothing at all of the secret.
     */
    public function redacted(): string
    {
        return sprintf('client id %s, client secret ********', $this->maskedClientId());
    }

    public function __toString(): string
    {
        return $this->redacted();
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'clientId' => $this->maskedClientId(),
            'clientSecret' => '********',
            'source' => $this->source,
        ];
    }

    private function maskedClientId(): string
    {
        return strlen($this->clientId) <= 8 ? '****' : '****'.substr($this->clientId, -4);
    }

    /**
     * @param  list<string>  $alreadyTried
     */
    private static function unusable(string $reason, array $alreadyTried = []): TokenNotFound
    {
        $attempted = [...$alreadyTried, $reason];

        return new TokenNotFound(
            "No Infisical identity could be resolved.\n\nTried, in order:\n  - ".implode("\n  - ", $attempted),
            $attempted,
        );
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: string, 1: string}
     */
    private static function variableNames(array $config): array
    {
        return [
            self::setting($config, 'client_id_env') ?? self::DEFAULT_ID_VAR,
            self::setting($config, 'client_secret_env') ?? self::DEFAULT_SECRET_VAR,
        ];
    }

    /**
     * A non-empty string from the infisical block of the config, or null.
     *
     * @param  array<string, mixed>  $config
     */
    private static function setting(array $config, string $key): ?string
    {
        $value = data_get($config, 'infisical.'.$key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function read(string $variable): ?string
    {
        $value = getenv($variable);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
