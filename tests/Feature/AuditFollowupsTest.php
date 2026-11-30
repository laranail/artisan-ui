<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Simtabi\Laranail\ArtisanUI\Core\Exceptions\CommandBusy;
use Simtabi\Laranail\ArtisanUI\Core\Discovery\CommandRegistry;
use Simtabi\Laranail\ArtisanUI\Core\Execution\CommandExecutor;
use Simtabi\Laranail\ArtisanUI\Core\Validation\ValidatedInput;

/**
 * Regressions for the 2026-11-30 audit of this session's own fixes.
 */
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
