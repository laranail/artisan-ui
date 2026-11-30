<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Artisan;
use Simtabi\Laranail\ArtisanUI\Enums\CommandRisk;
use Simtabi\Laranail\ArtisanUI\Core\Output\SecretRedactor;
use Simtabi\Laranail\ArtisanUI\Core\Policy\RiskClassifier;
use Simtabi\Laranail\ArtisanUI\Core\Exceptions\CommandBusy;
use Simtabi\Laranail\Package\Tools\Testing\TestCredentials;
use Simtabi\Laranail\ArtisanUI\Core\Policy\CommandAuthorizer;
use Simtabi\Laranail\ArtisanUI\Core\Discovery\CommandRegistry;
use Simtabi\Laranail\ArtisanUI\Core\Execution\CommandExecutor;
use Simtabi\Laranail\ArtisanUI\Core\Validation\ValidatedInput;
use Simtabi\Laranail\ArtisanUI\Core\Discovery\CommandDefinition;

/**
 * Regressions for the 2026-11-30 audit of this session's own fixes.
 */
function followupDefinition(string $name): CommandDefinition
{
    return new CommandDefinition($name, '', '', '', false, [], [], []);
}

/**
 * @return array<string, mixed>
 */
function followupDoctorCheck(string $name): array
{
    Artisan::call('laranail::artisan-ui.doctor', ['--json' => true]);

    return collect(json_decode(Artisan::output(), true)['checks'])->firstWhere('name', $name);
}

beforeEach(function (): void {
    config()->set('logging.default', 'null');
});

// R-1 was half done: the panel asked for confirmation on `cache:clear --locks`, but the executor
// still locked by name, so the run did not wait for the shared destructive lock and could flush
// it under a running `migrate:fresh`.
it('takes the shared destructive lock for a run its flags make destructive', function (): void {
    $held = Cache::lock('laranail-artisan-ui:run:*destructive*', 60);
    expect($held->get())->toBeTrue('the precondition: a destructive run holds the lock');

    $command = app(CommandRegistry::class)->find('cache:clear');

    expect(fn () => app(CommandExecutor::class)->execute($command, new ValidatedInput([], ['locks' => true])))
        ->toThrow(CommandBusy::class);

    $held->release();
});

it('lets a tidy preview run while a destructive run holds the lock', function (): void {
    $held = Cache::lock('laranail-artisan-ui:run:*destructive*', 60);
    expect($held->get())->toBeTrue();

    $command = app(CommandRegistry::class)->find('laranail::artisan-ui.tidy');
    $execution = app(CommandExecutor::class)->execute($command, new ValidatedInput(['action' => 'cache'], ['dry-run' => true]));

    expect($execution)->not->toBeNull();

    $held->release();
});

// AUI-08 left one path: a cache flush that throws was logged and tidy still reported success.
it('fails tidy when the cache flush fails', function (string $action): void {
    Artisan::command('cache:clear', static function (): never {
        throw new RuntimeException('store unreachable');
    });

    $this->artisan('laranail::artisan-ui.tidy', ['action' => $action, '--force' => true])
        ->assertExitCode(1);
})->with(['cache', 'all']);

// AUI-07 protected the audit channel only; denied requests go to log_channel, which tidy deleted.
it('keeps the file access denials are written to when tidying logs', function (): void {
    config()->set('laranail.artisan-ui.audit.driver', 'none');
    config()->set('laranail.artisan-ui.log_channel', 'security');
    config()->set('logging.channels.security', ['driver' => 'single', 'path' => storage_path('logs/security.log')]);

    $denials = tidyStorageFile('logs/security.log', 'access denied');
    $other = tidyStorageFile('logs/worker.log', 'noise');

    $this->artisan('laranail::artisan-ui.tidy', ['action' => 'logs', '--force' => true])
        ->assertExitCode(0);

    expect($denials)->toBeFile('the access-denied log was deleted')
        ->and($other)->not->toBeFile();
});

// P1: installers and schema:dump moved to Destructive, which dropped them out of the writes-files
// environment rule, so they ran in production with only a password.
it('keeps destructive commands that write files to the writes-files environments', function (string $command): void {
    Gate::define('laranail-artisan-ui.run', static fn (): bool => true);
    config()->set('laranail.artisan-ui.risk.writes_files_environments', ['local']);

    $decision = app(CommandAuthorizer::class)->inspect(new GenericUser(['id' => 1]), followupDefinition($command), new ValidatedInput);

    expect($decision->allowed)->toBeFalse()
        ->and($decision->reason)->toBe('writes_files_environment');
})->with(['schema:dump', 'breeze:install', 'laranail::artisan-ui.install']);

it('still allows those commands where files may be written', function (): void {
    Gate::define('laranail-artisan-ui.run', static fn (): bool => true);
    config()->set('laranail.artisan-ui.risk.writes_files_environments', ['testing']);

    expect(app(CommandAuthorizer::class)->inspect(new GenericUser(['id' => 1]), followupDefinition('schema:dump'), new ValidatedInput)->allowed)
        ->toBeTrue();
});

// P2: output was scrubbed only of values found in the environment and config.
it('scrubs the values typed into secret-named fields from the run output', function (): void {
    $redactor = app(SecretRedactor::class);
    $typed = TestCredentials::secret('typed');
    $input = new ValidatedInput([], ['key' => $typed, 'cipher' => 'AES-256-CBC']);

    $scrubbed = $redactor->scrub("Encrypted with {$typed}.", false, $redactor->inputSecrets($input));

    expect($scrubbed)->not->toContain($typed)
        ->and($redactor->inputSecrets($input))->toBe([$typed]);
});

it('scrubs a secret-labelled two-column line and a printed application key', function (): void {
    $redactor = app(SecretRedactor::class);
    $value = TestCredentials::secret('column');
    $appKey = 'base64:' . base64_encode(random_bytes(32));

    expect($redactor->scrub("  Key ................................ {$value}"))->not->toContain($value)
        ->and($redactor->scrub('  Cipher ............................. AES-256-CBC'))->toContain('AES-256-CBC')
        ->and($redactor->scrub($appKey . "\n"))->not->toContain(substr($appKey, 7));
});

// P3: commands that never finish hold a worker; dusk can refresh the database like `test`.
it('classifies long-running and test-suite commands', function (string $command, CommandRisk $risk): void {
    expect(app(RiskClassifier::class)->classify($command))->toBe($risk);
})->with([
    ['inertia:start-ssr', CommandRisk::Forbidden],
    ['horizon:work', CommandRisk::Forbidden],
    ['horizon:supervisor', CommandRisk::Forbidden],
    ['dusk', CommandRisk::Destructive],
    ['dusk:fails', CommandRisk::Destructive],
]);

// P4: a migrate:fresh on the audit connection drops the runs table, and History then threw.
it('renders History without its table instead of failing', function (): void {
    allowEverything();
    $this->actingAs($this->makeUser());
    config()->set('laranail.artisan-ui.audit.driver', 'database');

    expect(Schema::hasTable('laranail_artisan_ui_runs'))->toBeFalse('the precondition: no runs table');

    $this->get(route('laranail-artisan-ui.history'))->assertOk()->assertSee('History is unavailable');
});

// P5: the array store's locks and rate limits live in one PHP process.
it('warns when the cache store keeps locks in one process', function (string $store): void {
    config()->set('cache.default', $store);

    expect(followupDoctorCheck('Run locks')['status'])->toBe('warn');
})->with(['array', 'null']);
