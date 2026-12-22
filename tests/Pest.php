<?php

declare(strict_types=1);

use Illuminate\Log\Logger;
use Illuminate\Log\LogManager;
use Monolog\Logger as Monolog;
use Illuminate\Support\Facades\Gate;
use Simtabi\Laranail\ArtisanUI\Enums\Ability;
use Simtabi\Laranail\ArtisanUI\Tests\TestCase;

uses(TestCase::class)->in('Feature', 'Unit');

/**
 * Let everyone through the panel and the run ability, as an application's admin check would.
 */
function allowEverything(): void
{
    Gate::define(Ability::Access->value, static fn (): bool => true);
    Gate::define(Ability::Run->value, static fn (): bool => true);
    Gate::define(Ability::ViewHistory->value, static fn (): bool => true);
    Gate::define(Ability::ViewEnvironment->value, static fn (): bool => true);
}

/**
 * The files a tidy test created, so they are removed whatever the command did with them.
 *
 * @return ArrayObject<int, string>
 */
function tidyCreated(): ArrayObject
{
    /** @var ArrayObject<int, string>|null $created */
    static $created = null;

    return $created ??= new ArrayObject;
}

/**
 * Remember a path for cleanup.
 */
function tidyTrack(string $path): string
{
    tidyCreated()->append($path);

    return $path;
}

/**
 * Write a file under storage_path() and remember it for cleanup.
 */
function tidyStorageFile(string $relative, string $contents = 'x'): string
{
    $path = storage_path($relative);
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $contents);

    return tidyTrack($path);
}

/**
 * Close every log handle the framework has opened, then forget the channels that held them.
 *
 * A tidy test's own cleanup unlinks files such as storage/logs/app.log, and the command under
 * test may have written to them through a channel the log manager still holds open. POSIX does
 * not mind; Windows leaves the name delete-pending until that handle is closed, and every later
 * open of it -- the next test's `file_put_contents()`, or a logger writing there -- fails with
 * "Permission denied". So the handles go first, as `tidy logs` does before it sweeps, and the
 * default channel is pointed at `null` so nothing re-opens them.
 */
function tidyReleaseLogHandles(): void
{
    if (! app()->bound('log')) {
        return;
    }

    $log = app('log');

    if (! $log instanceof LogManager) {
        return;
    }

    foreach ($log->getChannels() as $name => $channel) {
        $monolog = $channel instanceof Logger ? $channel->getLogger() : null;

        if ($monolog instanceof Monolog) {
            foreach ($monolog->getHandlers() as $handler) {
                $handler->close();
            }
        }

        $log->forgetChannel((string) $name);
    }

    // The test framework still logs after `afterEach` -- the testbench migrations, the console
    // lifecycle logger -- through the default channel, which a test may have pointed at a file. That
    // write would re-create the file this cleanup is about to unlink, and open a handle on it that
    // the next test's own sweep then unlinks, which is the delete-pending shape this function exists
    // to avoid. Those late writes go nowhere instead.
    config()->set('logging.default', 'null');
}

/**
 * Remove every file a tidy test created that the command did not.
 */
function tidyCleanUp(): void
{
    tidyReleaseLogHandles();

    foreach (tidyCreated() as $path) {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }

    tidyCreated()->exchangeArray([]);
}

/**
 * Return a file's source with comments/docblocks stripped, so assertions
 * reflect executable code (not prose that mentions a pattern).
 */
function tidyExecutableSource(string $path): string
{
    $code = '';

    foreach (token_get_all((string) file_get_contents($path)) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= $token[1];

            continue;
        }

        $code .= $token;
    }

    return $code;
}

/**
 * Compile Blade from scratch once per run: a template compiled against an earlier version of
 * a view would otherwise keep passing locally while CI (empty cache) fails.
 */
$compiled = __DIR__ . '/../vendor/orchestra/testbench-core/laravel/storage/framework/views';

if (is_dir($compiled)) {
    foreach (glob($compiled . '/*.php') ?: [] as $template) {
        @unlink($template);
    }
}
