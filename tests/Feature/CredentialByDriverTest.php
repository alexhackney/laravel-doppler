<?php

declare(strict_types=1);

use AlexHackney\Doppler\Contracts\Doppler;
use AlexHackney\Doppler\Credentials\Credential;
use AlexHackney\Doppler\Credentials\InfisicalIdentity;
use AlexHackney\Doppler\Exceptions\SourceUnavailable;
use AlexHackney\Doppler\Exceptions\TokenNotFound;
use AlexHackney\Doppler\Snapshot\SnapshotStore;
use AlexHackney\Doppler\Support\ExitCode;
use AlexHackney\Doppler\SyncOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

const DRIVER_TOKEN = 'dp.st.prd.abcdefghijklmnop';
const DRIVER_PASSPHRASE = 'dummy-fallback-passphrase';
const IDENTITY_SECRET = 'zzCANARYclientSECRETzz';
const IDENTITY_ID = 'dummy-client-id';
const ID_VAR = 'DOPPLER_TEST_INFISICAL_ID';
const SECRET_VAR = 'DOPPLER_TEST_INFISICAL_SECRET';

beforeEach(function () {
    $this->target = $this->path('.env');
    $this->snapshot = $this->path('snapshot.enc');
    $this->identityFile = $this->path('identity.json');

    $this->originalEnvToken = getenv('DOPPLER_TOKEN');
    $this->hadServerToken = array_key_exists('DOPPLER_TOKEN', $_SERVER);
    $this->originalServerToken = $_SERVER['DOPPLER_TOKEN'] ?? null;

    putenv('DOPPLER_TOKEN');
    unset($_SERVER['DOPPLER_TOKEN']);
    putenv(ID_VAR);
    putenv(SECRET_VAR);

    config()->set('doppler.driver', 'api');
    config()->set('doppler.token.files', [$this->path('missing.token')]);
    config()->set('doppler.target.path', $this->target);
    config()->set('doppler.api.base_url', 'https://api.doppler.test/v3');
    config()->set('doppler.api.retries', 0);
    config()->set('doppler.hooks', []);
    config()->set('doppler.preserve', []);
    config()->set('doppler.fallback.enabled', false);
    config()->set('doppler.fallback.path', $this->snapshot);
    config()->set('doppler.fallback.passphrase', null);
    config()->set('doppler.infisical', [
        'client_id_env' => ID_VAR,
        'client_secret_env' => SECRET_VAR,
    ]);
});

afterEach(function () {
    putenv(ID_VAR);
    putenv(SECRET_VAR);
    ini_restore('zend.exception_ignore_args');

    putenv($this->originalEnvToken === false ? 'DOPPLER_TOKEN' : 'DOPPLER_TOKEN='.$this->originalEnvToken);

    if ($this->hadServerToken) {
        $_SERVER['DOPPLER_TOKEN'] = $this->originalServerToken;
    } else {
        unset($_SERVER['DOPPLER_TOKEN']);
    }
});

/**
 * @param  array<string, mixed>  $arguments
 * @return array{0: int, 1: string}
 */
function runForDriver(string $command, array $arguments = []): array
{
    $exitCode = Artisan::call($command, $arguments);

    return [$exitCode, Artisan::output()];
}

function driverToken(): Credential
{
    return Credential::make(DRIVER_TOKEN, 'test');
}

function identityJson(string $id = IDENTITY_ID, string $secret = IDENTITY_SECRET): string
{
    return json_encode(['client_id' => $id, 'client_secret' => $secret], JSON_THROW_ON_ERROR);
}

/**
 * Every ordinary way an object ends up in a log, a dump or a report.
 */
function renderEveryWay(object $value): string
{
    ob_start();
    var_dump($value);
    $dumped = (string) ob_get_clean();

    return implode("\n", [
        $dumped,
        print_r($value, true),
        var_export($value, true),
        json_encode($value, JSON_THROW_ON_ERROR),
        $value instanceof Stringable ? (string) $value : '',
        sprintf('log line: %s', $value instanceof Stringable ? $value : ''),
    ]);
}

describe('--fallback-only and the fallback passphrase', function () {
    it('renders a passphrase snapshot with no Doppler token anywhere', function () {
        (new SnapshotStore($this->snapshot, DRIVER_PASSPHRASE))->write(['APP_KEY' => 'offline'], driverToken());
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);
        Http::fake();

        [$exit, $output] = runForDriver('env:sync', ['--fallback-only' => true]);

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($this->read($this->target))->toBe("APP_KEY='offline'\n");
        Http::assertNothingSent();
    });

    it('still needs the token when there is no passphrase, and says so', function () {
        (new SnapshotStore($this->snapshot))->write(['APP_KEY' => 'offline'], driverToken());

        [$exit, $output] = runForDriver('env:sync', ['--fallback-only' => true]);

        expect($exit)->toBe(ExitCode::NoToken->value);
        expect($output)->toContain('No Doppler token could be resolved');
        expect(file_exists($this->target))->toBeFalse();
    });

    it('takes the snapshot key from the passphrase, not from the token that was present', function () {
        // Written through the manager with a real token on disk, then the token is removed.
        $token = $this->file('.token', DRIVER_TOKEN);
        config()->set('doppler.token.files', [$token]);
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);
        Http::fake(['*' => Http::response(['APP_KEY' => 'written-with-token'])]);

        [$written] = runForDriver('env:sync', ['--write-fallback' => true]);
        unlink($token);
        unlink($this->target);

        [$exit, $output] = runForDriver('env:sync', ['--fallback-only' => true]);

        expect($written)->toBe(ExitCode::Success->value);
        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($this->read($this->target))->toBe("APP_KEY='written-with-token'\n");
    });

    it('decrypts nothing with a wrong passphrase', function () {
        (new SnapshotStore($this->snapshot, DRIVER_PASSPHRASE))->write(['APP_KEY' => 'offline'], driverToken());
        config()->set('doppler.fallback.passphrase', 'a-different-passphrase');

        [$exit, $output] = runForDriver('env:sync', ['--fallback-only' => true]);

        expect($exit)->toBe(ExitCode::SourceUnavailable->value, $output);
        expect(file_exists($this->target))->toBeFalse();
    });

    it('does not consult a --token-file it has no use for', function () {
        (new SnapshotStore($this->snapshot, DRIVER_PASSPHRASE))->write(['APP_KEY' => 'offline'], driverToken());
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        [$exit, $output] = runForDriver('env:sync', [
            '--fallback-only' => true,
            '--token-file' => $this->path('nope.token'),
        ]);

        expect($exit)->toBe(ExitCode::Success->value, $output);
    });

    it('needs no token for the snapshot driver, from config or from --driver', function (bool $fromConfig) {
        (new SnapshotStore($this->snapshot, DRIVER_PASSPHRASE))->write(['APP_KEY' => 'offline'], driverToken());
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        if ($fromConfig) {
            config()->set('doppler.driver', 'snapshot');
        }

        $options = new SyncOptions(driver: $fromConfig ? null : 'snapshot');

        expect(app(Doppler::class)->secrets($options))->toBe(['APP_KEY' => 'offline']);

        [$exit, $output] = runForDriver('env:sync', $fromConfig ? [] : ['--driver' => 'snapshot']);

        expect($exit)->toBe(ExitCode::Success->value, $output);
    })->with([true, false]);

    it('still needs the token for api and cli, passphrase or not', function (string $driver) {
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        expect(fn () => app(Doppler::class)->secrets(new SyncOptions(driver: $driver)))
            ->toThrow(TokenNotFound::class);
    })->with(['api', 'cli']);
});

describe('the automatic snapshot fallback', function () {
    it('works with a token present, as before', function () {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        config()->set('doppler.fallback.enabled', true);
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);
        (new SnapshotStore($this->snapshot, DRIVER_PASSPHRASE))->write(['APP_KEY' => 'from-snapshot'], driverToken());
        Http::fake(['*' => Http::response([], 500)]);

        [$exit, $output] = runForDriver('env:sync');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($this->read($this->target))->toBe("APP_KEY='from-snapshot'\n");
    });

    it('does not look the token up a second time to read a passphrase snapshot', function () {
        $token = $this->file('.token', DRIVER_TOKEN);
        config()->set('doppler.token.files', [$token]);
        config()->set('doppler.fallback.enabled', true);
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);
        (new SnapshotStore($this->snapshot, DRIVER_PASSPHRASE))->write(['APP_KEY' => 'from-snapshot'], driverToken());

        // The token disappears between the failed fetch and the fallback.
        Http::fake(['*' => function () use ($token) {
            unlink($token);

            return Http::response([], 500);
        }]);

        [$exit, $output] = runForDriver('env:sync');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($this->read($this->target))->toBe("APP_KEY='from-snapshot'\n");
    });
});

describe('env:snapshot', function () {
    it('writes a passphrase snapshot, resolving the token once for the fetch only', function () {
        $token = $this->file('.token', DRIVER_TOKEN);
        config()->set('doppler.token.files', [$token]);
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        // Gone by the time anything could ask for it a second time.
        Http::fake(['*' => function () use ($token) {
            unlink($token);

            return Http::response(['APP_KEY' => 'snapped']);
        }]);

        [$written, $writeOutput] = runForDriver('env:snapshot');
        [$exit, $output] = runForDriver('env:sync', ['--fallback-only' => true]);

        expect($written)->toBe(ExitCode::Success->value, $writeOutput);
        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($this->read($this->target))->toBe("APP_KEY='snapped'\n");
    });

    it('needs no token at all when the source is the passphrase snapshot', function () {
        (new SnapshotStore($this->snapshot, DRIVER_PASSPHRASE))->write(['APP_KEY' => 'offline'], driverToken());
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        [$exit, $output] = runForDriver('env:snapshot', ['--driver' => 'snapshot']);

        expect($exit)->toBe(ExitCode::Success->value, $output);
    });

    it('never writes the stand-in when the fallback block is not an array', function (object $fallback) {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        config()->set('doppler.fallback', $fallback);
        Http::fake(['*' => Http::response(['APP_KEY' => 'snapped'])]);

        [$exit, $output] = runForDriver('env:snapshot', ['--fallback' => $this->snapshot]);

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect((new SnapshotStore($this->snapshot))->read(driverToken()))->toBe(['APP_KEY' => 'snapped']);
    })->with([
        'plain object' => fn () => (object) ['passphrase' => DRIVER_PASSPHRASE],
        'array access' => fn () => collect(['passphrase' => DRIVER_PASSPHRASE]),
    ]);

    it('still derives the key from the token when there is no passphrase', function () {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        Http::fake(['*' => Http::response(['APP_KEY' => 'snapped'])]);

        [$exit, $output] = runForDriver('env:snapshot');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect((new SnapshotStore($this->snapshot))->read(driverToken()))->toBe(['APP_KEY' => 'snapped']);
        expect(fn () => (new SnapshotStore($this->snapshot))->read(Credential::make('dp.st.prd.zzzzzzzzzzzz', 'test')))
            ->toThrow(SourceUnavailable::class);
    });
});

describe('InfisicalIdentity', function () {
    it('reveals the exact secret passed to the constructor', function (string $secret) {
        $identity = new InfisicalIdentity(IDENTITY_ID, $secret, 'test');

        expect($identity->reveal())->toBe($secret);
    })->with([
        'zero' => '0',
        'surrounding spaces' => ' dummy-secret ',
    ]);

    it('resolves from a 0600 file', function () {
        $this->file('identity.json', identityJson());
        chmod($this->identityFile, 0600);

        $identity = InfisicalIdentity::resolve(['infisical' => [
            'identity_file' => $this->identityFile,
            'client_id_env' => ID_VAR,
            'client_secret_env' => SECRET_VAR,
        ]]);

        expect($identity->clientId())->toBe(IDENTITY_ID)
            ->and($identity->reveal())->toBe(IDENTITY_SECRET)
            ->and($identity->source)->toBe($this->identityFile);
    });

    it('resolves from the process environment, which wins over a file', function () {
        $this->file('identity.json', identityJson('file-id', 'file-secret'));
        chmod($this->identityFile, 0600);
        putenv(ID_VAR.'='.IDENTITY_ID);
        putenv(SECRET_VAR.'='.IDENTITY_SECRET."\n");

        $identity = InfisicalIdentity::resolve(['infisical' => [
            'identity_file' => $this->identityFile,
            'client_id_env' => ID_VAR,
            'client_secret_env' => SECRET_VAR,
        ]]);

        expect($identity->clientId())->toBe(IDENTITY_ID)
            ->and($identity->reveal())->toBe(IDENTITY_SECRET)
            ->and($identity->source)->toContain(ID_VAR)
            ->and($identity->source)->toContain(SECRET_VAR);
    });

    it('reads getenv(), so a value only in $_ENV is not picked up', function () {
        $_ENV[ID_VAR] = IDENTITY_ID;
        $_ENV[SECRET_VAR] = IDENTITY_SECRET;

        try {
            expect(fn () => InfisicalIdentity::resolve(['infisical' => [
                'identity_file' => $this->identityFile,
                'client_id_env' => ID_VAR,
                'client_secret_env' => SECRET_VAR,
            ]]))->toThrow(TokenNotFound::class);
        } finally {
            unset($_ENV[ID_VAR], $_ENV[SECRET_VAR]);
        }
    });

    it('has documented defaults for the path and the variable names', function () {
        expect(InfisicalIdentity::DEFAULT_FILE)->toBe('/etc/infisical/identity.json')
            ->and(InfisicalIdentity::DEFAULT_ID_VAR)->toBe('INFISICAL_UNIVERSAL_AUTH_CLIENT_ID')
            ->and(InfisicalIdentity::DEFAULT_SECRET_VAR)->toBe('INFISICAL_UNIVERSAL_AUTH_CLIENT_SECRET');
    });

    it('refuses a group or world readable file, naming the path and the fix', function (int $mode) {
        $this->file('identity.json', identityJson());
        chmod($this->identityFile, $mode);

        expect(fn () => InfisicalIdentity::fromFile($this->identityFile))
            ->toThrow(TokenNotFound::class, $this->identityFile.' is readable by group or others');
        expect(fn () => InfisicalIdentity::fromFile($this->identityFile))
            ->toThrow(TokenNotFound::class, 'chmod 600');
    })->with([0644, 0640, 0604])->skipOnWindows();

    it('says so when the file exists but cannot be read', function () {
        $this->file('identity.json', identityJson());
        chmod($this->identityFile, 0000);

        expect(fn () => InfisicalIdentity::fromFile($this->identityFile))
            ->toThrow(TokenNotFound::class, 'is not readable by the current user');
    })->skipOnWindows()->skip(
        fn () => function_exists('posix_geteuid') && posix_geteuid() === 0,
        'root reads mode 0000 files',
    );

    it('says a directory is not a regular file, rather than missing', function () {
        mkdir($this->identityFile, 0700);

        expect(fn () => InfisicalIdentity::fromFile($this->identityFile))
            ->toThrow(TokenNotFound::class, $this->identityFile.' (is not a regular file)');
    });

    it('names everything it tried when there is no file and no variables', function () {
        try {
            InfisicalIdentity::resolve(['infisical' => [
                'identity_file' => $this->identityFile,
                'client_id_env' => ID_VAR,
                'client_secret_env' => SECRET_VAR,
            ]]);
            $this->fail('expected TokenNotFound');
        } catch (TokenNotFound $e) {
            expect($e->getMessage())
                ->toContain(ID_VAR)
                ->toContain(SECRET_VAR)
                ->toContain($this->identityFile.' (does not exist)');
        }
    });

    it('refuses half an environment pair instead of falling back to the file', function () {
        $this->file('identity.json', identityJson());
        chmod($this->identityFile, 0600);
        putenv(ID_VAR.'='.IDENTITY_ID);

        expect(fn () => InfisicalIdentity::resolve(['infisical' => [
            'identity_file' => $this->identityFile,
            'client_id_env' => ID_VAR,
            'client_secret_env' => SECRET_VAR,
        ]]))->toThrow(TokenNotFound::class, SECRET_VAR.' is not set');
    });

    it('refuses a file that is not the expected JSON, without quoting it', function (string $contents) {
        $this->file('identity.json', $contents);
        chmod($this->identityFile, 0600);
        ini_set('zend.exception_ignore_args', '0');

        try {
            InfisicalIdentity::fromFile($this->identityFile);
            $this->fail('expected TokenNotFound');
        } catch (TokenNotFound $e) {
            expect($e->getMessage())->toContain($this->identityFile)->toContain('client_secret');
            expect((string) $e)->not->toContain(IDENTITY_SECRET);

            // Only the class's own frames. The runner's frames hold this dataset.
            $frames = array_filter(
                $e->getTrace(),
                fn (array $frame): bool => ($frame['class'] ?? '') === InfisicalIdentity::class,
            );

            expect($frames)->not->toBeEmpty();
            expect(print_r($frames, true))->not->toContain(IDENTITY_SECRET);
        }
    })->with([
        'not json' => IDENTITY_SECRET,
        'no id' => '{"client_secret":"'.IDENTITY_SECRET.'"}',
        'blank id' => '{"client_id":"  ","client_secret":"'.IDENTITY_SECRET.'"}',
        'non-string secret' => '{"client_id":"a","client_secret":["'.IDENTITY_SECRET.'"]}',
    ]);
});

describe('InfisicalIdentity redaction', function () {
    it('never renders the client secret', function () {
        $identity = new InfisicalIdentity(IDENTITY_ID, IDENTITY_SECRET, 'test');
        $rendered = renderEveryWay($identity).$identity->redacted();

        expect($rendered)->not->toContain(IDENTITY_SECRET)
            ->and($rendered)->not->toContain('CANARY')
            ->and($identity->redacted())->toContain('t-id');
    });

    it('cannot be serialised with the secret inside', function () {
        $identity = new InfisicalIdentity(IDENTITY_ID, IDENTITY_SECRET, 'test');

        expect(fn () => serialize($identity))->toThrow(Exception::class);
    });

    it('stays out of an exception trace', function () {
        ini_set('zend.exception_ignore_args', '0');

        $throw = function (InfisicalIdentity $identity): never {
            throw new RuntimeException('failed for '.$identity);
        };

        try {
            $throw(new InfisicalIdentity(IDENTITY_ID, IDENTITY_SECRET, 'test'));
        } catch (RuntimeException $e) {
            expect((string) $e)->not->toContain('CANARY');

            // Frame 0 received the identity. The masked value proves its args were kept.
            expect(print_r($e->getTrace()[0], true))->toContain('********')->not->toContain('CANARY');
            expect(var_export($e->getTrace()[0]['args'] ?? [], true))->not->toContain('CANARY');
        }
    });
});

describe('env:doctor by driver', function () {
    it('is healthy with no token when the snapshot driver has a passphrase', function () {
        config()->set('doppler.driver', 'snapshot');
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($output)->toContain('not needed')
            ->not->toContain('No token could be resolved')
            ->not->toContain(DRIVER_PASSPHRASE);
    });

    it('still demands a token from the snapshot driver without a passphrase', function () {
        config()->set('doppler.driver', 'snapshot');

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::ValidationFailed->value);
        expect($output)->toContain('No token could be resolved');
    });

    it('still demands a token from api and cli, passphrase or not', function (string $driver) {
        config()->set('doppler.driver', $driver);
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::ValidationFailed->value);
        expect($output)->toContain('No token could be resolved')->not->toContain('not needed');
    })->with(['api', 'cli']);

    it('demands a token when the fallback block is not an array, as the store has no passphrase', function () {
        config()->set('doppler.driver', 'snapshot');
        config()->set('doppler.fallback', (object) ['passphrase' => DRIVER_PASSPHRASE]);

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::ValidationFailed->value, $output);
        expect($output)->toContain('No token could be resolved')->not->toContain('not needed');
    });

    it('still warns about a token file it does not need', function () {
        mkdir($this->path('.git'));
        $token = $this->file('.token', DRIVER_TOKEN);
        chmod($token, 0644);
        config()->set('doppler.token.files', [$token]);
        config()->set('doppler.driver', 'snapshot');
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($output)->toContain('not needed')
            ->toContain($token.' is readable by group or others')
            ->toContain('(your Doppler token)')
            ->toContain('env:doctor --fix')
            ->not->toContain(DRIVER_TOKEN);
    })->skipOnWindows();

    it('says nothing about Infisical when no identity is configured', function () {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        config()->set('doppler.infisical.identity_file', null);

        [, $output] = runForDriver('env:doctor');

        expect($output)->toContain('dp.st.****mnop')->not->toContain('Infisical');
    });

    it('counts an identity as configured only from config or the environment', function () {
        $config = ['infisical' => ['client_id_env' => ID_VAR, 'client_secret_env' => SECRET_VAR]];

        expect(InfisicalIdentity::isConfigured($config))->toBeFalse();

        putenv(SECRET_VAR.'='.IDENTITY_SECRET);
        expect(InfisicalIdentity::isConfigured($config))->toBeTrue();
        putenv(SECRET_VAR);

        putenv(ID_VAR.'='.IDENTITY_ID);
        expect(InfisicalIdentity::isConfigured($config))->toBeTrue();
        putenv(ID_VAR);

        $config['infisical']['identity_file'] = $this->identityFile;
        expect(InfisicalIdentity::isConfigured($config))->toBeTrue();
    });

    it('shows a configured identity file redacted, with its source', function () {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        chmod($this->path('.token'), 0600);
        config()->set('doppler.infisical.identity_file', $this->file('identity.json', identityJson()));
        chmod($this->identityFile, 0600);
        Http::fake();

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($output)->toContain('Infisical identity')
            ->toContain('****t-id')
            ->toContain($this->identityFile)
            ->not->toContain('CANARY')
            ->not->toContain('readable by group or others');
        Http::assertNothingSent();
    });

    it('shows an identity taken from the environment without printing it', function () {
        config()->set('doppler.driver', 'snapshot');
        config()->set('doppler.fallback.passphrase', DRIVER_PASSPHRASE);
        putenv(ID_VAR.'='.IDENTITY_ID);
        putenv(SECRET_VAR.'='.IDENTITY_SECRET);

        [, $output] = runForDriver('env:doctor');

        expect($output)->toContain('****t-id')->toContain(SECRET_VAR)->not->toContain('CANARY');
    });

    it('warns about a group readable identity file, without failing a driver that does not use it', function () {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        chmod($this->path('.token'), 0600);
        config()->set('doppler.infisical.identity_file', $this->file('identity.json', identityJson()));
        chmod($this->identityFile, 0644);

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($output)->toContain($this->identityFile.' is readable by group or others')
            ->not->toContain('CANARY');
    })->skipOnWindows();

    it('checks a configured identity file even when the environment wins', function () {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        chmod($this->path('.token'), 0600);
        config()->set('doppler.infisical.identity_file', $this->file('identity.json', identityJson()));
        chmod($this->identityFile, 0644);
        putenv(ID_VAR.'='.IDENTITY_ID);
        putenv(SECRET_VAR.'='.IDENTITY_SECRET);

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($output)->toContain($this->identityFile.' is readable by group or others')
            ->not->toContain('CANARY');
    })->skipOnWindows();

    it('warns when the identity file is in a git work tree and not ignored', function () {
        mkdir($this->path('.git'));
        $this->file('.gitignore', ".token\n");
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        config()->set('doppler.infisical.identity_file', $this->file('identity.json', identityJson()));
        chmod($this->identityFile, 0600);

        [, $output] = runForDriver('env:doctor');

        expect($output)->toContain('your Infisical identity')->toContain('is not ignored by');
    });

    it('reports a configured identity file that is missing', function () {
        config()->set('doppler.token.files', [$this->file('.token', DRIVER_TOKEN)]);
        config()->set('doppler.infisical.identity_file', $this->identityFile);

        [$exit, $output] = runForDriver('env:doctor');

        expect($exit)->toBe(ExitCode::Success->value, $output);
        expect($output)->toContain('(does not exist)');
    });
});
