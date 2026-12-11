<?php

declare(strict_types=1);

namespace Simtabi\Laranail\ArtisanUI\Commands;

use Throwable;
use SplFileInfo;
use FilesystemIterator;
use Illuminate\Log\Logger;
use Psr\Log\LoggerInterface;
use Illuminate\Log\LogManager;
use Monolog\Logger as Monolog;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;
use Monolog\Handler\StreamHandler;
use Illuminate\Console\ConfirmableTrait;
use Simtabi\Laranail\ArtisanUI\Enums\AuditDriver;
use Illuminate\Contracts\Cache\Repository as Cache;
use Simtabi\Laranail\Console\Tools\Commands\Command;
use Simtabi\Laranail\ArtisanUI\Core\Support\ArtisanUIConfig;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Simtabi\Laranail\ArtisanUI\Commands\Concerns\FilePathGuard;
use Simtabi\Laranail\Console\Tools\Commands\Concerns\SupportsNamespacedNames;

/**
 * Unified, security-hardened maintenance/cleanup command.
 *
 * Replaces the legacy `Laravel\Commands\TidyCommand`, which deleted files under
 * `sys_get_temp_dir()` and other roots with no containment check (a symlink in a
 * swept dir could redirect a delete anywhere) and ran `migrate:fresh` as part of
 * `all`. This rewrite:
 *
 *  - confines EVERY file deletion to `storage_path()` (resolved real path) with
 *    {@see FilePathGuard} + a realpath-containment check that rejects `..` and
 *    symlink escapes;
 *  - keeps the destructive `db` action (`migrate:fresh`) OUT of `all`, gated
 *    behind --force AND the production-safety `confirmToProceed()`, and a no-op
 *    under --dry-run;
 *  - refuses an unfiltered sweep of the roots that hold user files — see
 *    {@see USER_DATA_ACTIONS} and {@see maySweepUnfiltered()};
 *  - injects its collaborators (no facades in the core logic).
 *
 * The containment guard answers "can this delete something outside
 * `storage_path()`", which is not the same question as "should this delete
 * this". Every root swept by the `storage` action is inside storage and passes
 * containment; they are also where user uploads live.
 *
 * Moved from `laranail/toolkit`, where it was `laranail::toolkit.tidy`
 * (`Simtabi\Laranail\Toolkit\Commands\Tidy`); toolkit removed it in laranail/toolkit#43.
 * The behaviour is unchanged. Only the collaborators were substituted:
 * toolkit's cache and logger contracts became the framework's cache
 * `Repository` and PSR-3 `LoggerInterface`, and its file service's
 * `formatFileSize()` is a private method here.
 *
 * In the panel it is classified destructive (see `RiskClassifier`): it
 * deletes files, and its `db` action runs `migrate:fresh`.
 */
final class TidyCommand extends Command
{
    use ConfirmableTrait;
    use FilePathGuard;
    use SupportsNamespacedNames;

    /** Storage-relative roots swept by each file-deleting action. */
    private const array ROOTS = [
        'logs'    => ['logs'],
        'temp'    => ['app/temp', 'app/tmp', 'framework/cache/data'],
        'storage' => ['app/public', 'app/uploads', 'app/exports'],
    ];

    /**
     * Actions whose roots hold data the application cannot regenerate.
     *
     * `logs` and `temp` sweep log files and `framework/cache/data` — losing
     * those costs nothing, which is the whole point of the command. `storage`
     * sweeps `app/public` (the disk behind `storage:link`), `app/uploads` and
     * `app/exports`: user uploads. With no `--days`/`--size` every file matched,
     * and `--force` skipped the prompt, so `tidy storage --force` — and
     * `tidy all --force`, which used to sweep the same roots — deleted every
     * file a user had ever uploaded, in one non-interactive command with a name
     * that reads like housekeeping.
     *
     * @var list<string>
     */
    private const array USER_DATA_ACTIONS = ['storage'];

    protected $signature = 'laranail::artisan-ui.tidy
        {action? : What to tidy (cache|logs|temp|storage|db|all) — defaults to all}
        {--days= : Only delete files older than this many days}
        {--size= : Only delete files larger than this many MB}
        {--seed : (db) also run db:seed after migrate:fresh}
        {--optimize : (cache) also run optimize:clear}
        {--dry-run : Show what would be removed without deleting anything}
        {--unfiltered : (storage) sweep user files with no age/size filter — refused in production}
        {--force : Skip confirmation prompts (required for the db action)}';

    protected $description = 'Unified, path-confined maintenance: cache|logs|temp|storage|db|all';

    private int $filesProcessed = 0;

    private int $spaceFreed = 0;

    private int $auditLogsKept = 0;

    /** @var list<array{dir: string, name: string, ext: string}>|null */
    private ?array $auditLogTargets = null;

    public function __construct(
        private readonly Cache $cache,
        private readonly LoggerInterface $log,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $argument = $this->argument('action');
        $action = is_string($argument) && $argument !== '' ? $argument : 'all';

        // Wire SIGTERM/SIGINT graceful-stop handlers (no-op without ext-pcntl)
        // so the file sweep can stop between files on Ctrl-C. Time the whole run
        // so the completion summary carries a real execution-time figure.
        $this->services->signals()->setupSignalHandling();
        $this->services->performance()->startTimer();
        $this->services->metadata()->addMany([
            'action'  => $action,
            'dry_run' => $this->isDryRun(),
        ]);

        $invalid = $this->invalidFilter();

        if ($invalid !== null) {
            $this->consoleWriter()->error($invalid);
            $this->logSummary(self::FAILURE);

            return self::FAILURE;
        }

        $result = match ($action) {
            'cache'                   => $this->tidyCache(),
            'logs', 'temp', 'storage' => $this->tidyFiles($action),
            'db'                      => $this->tidyDatabase(),
            'all'                     => $this->tidyAll(),
            default                   => $this->invalidAction($action),
        };

        $this->logSummary($result);

        return $result;
    }

    /**
     * Record a structured completion summary (files processed, bytes freed,
     * execution time) via the logger service after every run.
     */
    private function logSummary(int $exitCode): void
    {
        $performance = $this->services->performance();
        $performance->endTimer();

        $this->services->metadata()->addMany([
            'files_processed' => $this->filesProcessed,
            'space_freed'     => $this->services->display()->formatBytes($this->spaceFreed),
        ]);

        $this->services->logger()->logCompletion($exitCode, [
            'execution_time' => $performance->getFormattedExecutionTime(),
        ], $this->services->metadata()->all());
    }

    // -----------------------------------------------------------------------
    // cache
    // -----------------------------------------------------------------------

    private function tidyCache(): int
    {
        $writer = $this->consoleWriter();

        if ($this->isDryRun()) {
            $writer->info('[dry-run] Would flush the application cache' . ($this->boolOption('optimize') ? ' and run optimize:clear' : '') . '.');

            return self::SUCCESS;
        }

        if (! $this->confirmAction('Flush the application cache?')) {
            return self::SUCCESS;
        }

        $this->cache->forget('__laranail_tidy_probe__');

        try {
            // Flush via the framework's own command so every store/driver is
            // honoured; the injected cache repo is exercised above for DI parity.
            if (! $this->callSucceeded('cache:clear')) {
                return self::FAILURE;
            }
        } catch (Throwable $e) {
            $this->log->error('Cache flush failed during tidy', ['error' => $e->getMessage()]);
            $writer->error('Cache flush failed: ' . $e->getMessage());

            return self::FAILURE;
        }

        if ($this->boolOption('optimize') && ! $this->callSucceeded('optimize:clear')) {
            return self::FAILURE;
        }

        $writer->success('Cache tidied.');

        return self::SUCCESS;
    }

    // -----------------------------------------------------------------------
    // logs / temp / storage (path-confined deletion)
    // -----------------------------------------------------------------------

    private function tidyFiles(string $action, bool $confirm = true): int
    {
        $this->filesProcessed = 0;
        $this->spaceFreed = 0;
        $this->auditLogsKept = 0;

        $base = realpath(storage_path());

        if ($base === false) {
            $this->consoleWriter()->error('storage_path() does not resolve — nothing to tidy.');

            return self::FAILURE;
        }

        if (! $this->maySweepUnfiltered($action)) {
            return self::FAILURE;
        }

        // The `all` action confirms once up front, so its per-root sweeps skip
        // the prompt (passing $confirm = false) to avoid re-asking per action.
        if ($confirm && ! $this->isDryRun() && ! $this->confirmAction("Clean {$action} files under storage?")) {
            return self::SUCCESS;
        }

        $signals = $this->services->signals();

        // Close the log handles before deleting the files behind them (AUI-13, below).
        if (! $this->isDryRun() && in_array('logs', self::ROOTS[$action], true)) {
            $this->releaseLogHandles();
        }

        foreach (self::ROOTS[$action] as $relative) {
            // Stop sweeping further roots if a termination signal arrived.
            // shouldKeepRunning() defaults true (and without pcntl), so a normal
            // run sweeps every root.
            if (! $signals->shouldKeepRunning()) {
                break;
            }

            $this->sweep($base, $relative);
        }

        if ($this->auditLogsKept > 0) {
            $this->consoleWriter()->line(sprintf('Kept %d audit log file(s): the panel records its runs there.', $this->auditLogsKept));
        }

        $verb = $this->isDryRun() ? 'Would free' : 'Freed';
        $this->consoleWriter()->success(sprintf(
            '%s: %d file(s), %s%s.',
            $this->isDryRun() ? '[dry-run] ' . $verb : $verb,
            $this->filesProcessed,
            $this->formatFileSize($this->spaceFreed),
            $this->isDryRun() ? ' (nothing deleted)' : '',
        ));

        return self::SUCCESS;
    }

    /**
     * Sweep one storage-relative directory, deleting (or previewing) the files
     * that pass the age/size filters. Each candidate is realpath-resolved and
     * proven to sit inside the swept root before any delete — a `..` path or a
     * symlink pointing outside storage is skipped, never followed.
     */
    private function sweep(string $base, string $relative): void
    {
        if (! $this->isSafePath($relative)) {
            return;
        }

        $root = realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative));

        if ($root === false || ! is_dir($root) || ! $this->isWithin($root, $base)) {
            return;
        }

        $cutoff = $this->ageCutoff();
        $minBytes = $this->minBytes();

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        $signals = $this->services->signals();

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            // Signal-safe sweep: stop deleting mid-directory on Ctrl-C/SIGTERM.
            // Defaults true (and without pcntl), so a normal run is unaffected.
            if (! $signals->shouldKeepRunning()) {
                break;
            }

            if (! $file->isFile()) {
                continue;
            }

            $real = realpath($file->getPathname());

            // Containment re-check on the resolved path: a symlink that escapes
            // the swept root is never deleted.
            if ($real === false || ! $this->isWithin($real, $root)) {
                continue;
            }

            if (str_ends_with($file->getFilename(), '.gitignore')) {
                continue;
            }

            if ($this->isAuditLogFile($real)) {
                $this->auditLogsKept++;

                continue;
            }

            $size = $file->getSize();

            if (! $this->matchesFilters($real, $size, $cutoff, $minBytes)) {
                continue;
            }

            $this->filesProcessed++;

            if ($this->isDryRun()) {
                $this->consoleWriter()->line("  <fg=gray>would delete</> {$real}");

                continue;
            }

            if (@unlink($real)) {
                $this->spaceFreed += $size;
            }
        }
    }

    private function matchesFilters(string $path, int $size, ?int $cutoff, ?int $minBytes): bool
    {
        // With no filters, every (non-gitignore) file qualifies.
        if ($cutoff === null && $minBytes === null) {
            return true;
        }

        // Each supplied filter must pass — with both `--days` and `--size` a file
        // must be older AND larger, so a huge but fresh file is not swept.
        if ($cutoff !== null) {
            $mtime = @filemtime($path);

            if ($mtime === false || $mtime >= $cutoff) {
                return false;
            }
        }

        if ($minBytes !== null && $size < $minBytes) {
            return false;
        }

        return true;
    }

    // -----------------------------------------------------------------------
    // db (migrate:fresh — excluded from all, hard-gated)
    // -----------------------------------------------------------------------

    private function tidyDatabase(): int
    {
        $writer = $this->consoleWriter();

        if ($this->isDryRun()) {
            $writer->info('[dry-run] Would run migrate:fresh' . ($this->boolOption('seed') ? ' --seed' : '') . ' (skipped in dry-run).');

            return self::SUCCESS;
        }

        if (! $this->boolOption('force')) {
            $writer->error('The db action runs migrate:fresh and DROPS ALL TABLES — re-run with --force.');

            return self::FAILURE;
        }

        // Production-safety prompt (no-op when --force is honoured outside prod).
        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        if (! $this->callSucceeded('migrate:fresh', ['--force' => true])) {
            return self::FAILURE;
        }

        if ($this->boolOption('seed') && ! $this->callSucceeded('db:seed', ['--force' => true])) {
            return self::FAILURE;
        }

        $writer->success('Database refreshed.');

        return self::SUCCESS;
    }

    // -----------------------------------------------------------------------
    // all (cache + file roots; NEVER db)
    // -----------------------------------------------------------------------

    /**
     * `all` sweeps the regenerable roots unconditionally and the user-file
     * roots only when scoped.
     *
     * Skipping rather than refusing, because `logs` and `temp` are what `all`
     * is for and failing the whole run over `storage` would make the useful
     * part unreachable. The skip is printed — an omission this consequential
     * should not be inferred from a file count.
     */
    private function tidyAll(): int
    {
        if (! $this->isDryRun() && ! $this->confirmAction('Tidy cache, logs, temp and storage? (the db action is excluded.)')) {
            return self::SUCCESS;
        }

        // A failed flush does not stop the file sweeps, which are what `all` is for, but the run
        // reports failure so the panel does not record it as succeeded.
        $cacheFlushed = $this->tidyCacheQuietly();

        $signals = $this->services->signals();
        $skipped = [];

        foreach (['logs', 'temp', 'storage'] as $action) {
            if (! $signals->shouldKeepRunning()) {
                break;
            }

            if (in_array($action, self::USER_DATA_ACTIONS, true) && ! $this->maySweepUnfiltered($action)) {
                $skipped[] = $action;

                continue;
            }

            $this->tidyFiles($action, confirm: false);
        }

        $summary = sprintf(
            '%s (db excluded — run the db action explicitly)%s.',
            $cacheFlushed ? 'All tidied' : 'Files tidied, but the cache flush failed',
            $skipped === [] ? '' : ', ' . implode(' and ', $skipped) . ' skipped',
        );

        if (! $cacheFlushed) {
            $this->consoleWriter()->error($summary);

            return self::FAILURE;
        }

        $this->consoleWriter()->success($summary);

        return self::SUCCESS;
    }

    private function tidyCacheQuietly(): bool
    {
        if ($this->isDryRun()) {
            $this->consoleWriter()->info('[dry-run] Would flush the application cache.');

            return true;
        }

        try {
            return $this->callSucceeded('cache:clear');
        } catch (Throwable $e) {
            $this->log->error('Cache flush failed during tidy all', ['error' => $e->getMessage()]);
            $this->consoleWriter()->error('Cache flush failed: ' . $e->getMessage());

            return false;
        }
    }

    // -----------------------------------------------------------------------
    // filters / helpers
    // -----------------------------------------------------------------------

    /**
     * The value of a numeric filter option, or null when it filters nothing.
     *
     * Zero filters nothing: `--days=0` matches every file older than now, and
     * `--size=0` every file of at least 0 MB. Both used to count as a filter,
     * which let `tidy storage --days=0 --force` past the user-file gate and the
     * production refusal (AUI-01). A zero is therefore no filter at all, so the
     * gate sees the sweep for what it is. A value that is not a whole number is
     * rejected up front by {@see invalidFilter()} and never reaches here.
     */
    private function filterValue(string $option): ?int
    {
        $value = $this->option($option);

        if (! is_string($value) || trim($value) === '' || preg_match('/^\d+$/', trim($value)) !== 1) {
            return null;
        }

        $number = (int) trim($value);

        return $number > 0 ? $number : null;
    }

    /**
     * An error message when `--days` or `--size` is not a whole number, else null.
     */
    private function invalidFilter(): ?string
    {
        foreach (['days', 'size'] as $option) {
            $value = $this->option($option);

            if (is_string($value) && trim($value) !== '' && preg_match('/^\d+$/', trim($value)) !== 1) {
                return "--{$option} must be a whole number of " . ($option === 'days' ? 'days' : 'MB') . ", got [{$value}].";
            }
        }

        return null;
    }

    private function ageCutoff(): ?int
    {
        $days = $this->filterValue('days');

        return $days === null ? null : time() - ($days * 86400);
    }

    private function minBytes(): ?int
    {
        $size = $this->filterValue('size');

        return $size === null ? null : $size * 1024 * 1024;
    }

    private function isDryRun(): bool
    {
        return $this->boolOption('dry-run');
    }

    /**
     * Refuse an unfiltered sweep of the roots that hold user files.
     *
     * `--force` is habitual — it is in every CI invocation and most of this
     * command's own test suite — so it cannot be what stands between a
     * maintenance command and every user upload. The gate is therefore a flag
     * that exists for nothing else and cannot be typed by muscle memory.
     *
     * A filter makes the sweep intentional on its own: `--days=30` deletes what
     * is stale, `--size=100` what is oversized, and both together only what is
     * stale AND oversized. Those pass unchanged. What is refused is the
     * no-filter case, which matches every file in `app/public`.
     *
     * In production the acknowledgement is not offered at all. There is no
     * legitimate reason to empty a production public disk through a housekeeping
     * command, and `--force` bypasses Laravel's own `confirmToProceed()` by
     * design, so a prompt would not have been a gate either.
     */
    private function maySweepUnfiltered(string $action): bool
    {
        if (! in_array($action, self::USER_DATA_ACTIONS, true)) {
            return true;
        }

        if ($this->ageCutoff() !== null || $this->minBytes() !== null) {
            return true;
        }

        $roots = implode(', ', array_map(
            static fn (string $relative): string => "storage/{$relative}",
            self::ROOTS[$action],
        ));

        $writer = $this->consoleWriter();

        if ($this->getLaravel()->environment('production')) {
            $writer->error("Refusing to sweep {$roots} unfiltered in production — these hold user files.");
            $writer->line('  Pass <fg=yellow>--days=</> or <fg=yellow>--size=</> to delete only what is stale or oversized.');

            return false;
        }

        if (! $this->boolOption('unfiltered')) {
            $writer->error("Refusing to sweep {$roots} with no filter — these hold user files, and every one would match.");
            $writer->line('  Pass <fg=yellow>--days=30</> or <fg=yellow>--size=100</> to scope it,');
            $writer->line('  or <fg=yellow>--unfiltered</> to delete all of it anyway (never in production).');

            return false;
        }

        return true;
    }

    /**
     * Whether a file is one the panel's audit trail is written to (AUI-07).
     *
     * The `log` audit driver writes to a log channel, the default one unless configured, and the
     * `database` driver falls back to it when its table is gone. That channel is usually a file
     * under storage/logs, so `tidy logs` (and the "Delete old logs" quick action) erased the record
     * of who ran what. The files are kept: a `single` channel's path, a `daily` channel's
     * `name-YYYY-MM-DD.ext` rotations, and either behind a `stack`.
     */
    /**
     * Close the framework's open log handles before the sweep deletes the files behind them.
     *
     * AUI-13. Two defects with one cause: `LogManager` memoises a channel the first time it is
     * resolved, so the handler — and its open file handle — outlives any later change to
     * `logging.channels.*`.
     *
     * The first defect is cross-platform and is the one that can lose a record.
     * {@see resolveAuditLogTargets()} decides what to protect by reading the *configuration*,
     * while the logger writes to the channel it resolved *earlier*. Where those disagree — a
     * long-running worker or an Octane container whose config was changed at runtime — the
     * command protects a path nothing writes to and sweeps the file the audit trail is actually
     * going to.
     *
     * The second is Windows-only and is why this was found. POSIX lets a file be unlinked while a
     * handle is open: the handle keeps writing to the unlinked inode and nothing fails. Windows
     * instead leaves the *name* in a delete-pending state, and every subsequent open of that name
     * fails with `Permission denied` — so after `tidy logs`, writing a log line throws
     * `UnexpectedValueException` ("could not be opened in append mode") for the remaining life of
     * the process, not just in a test.
     *
     * Forgetting the resolved channels closes the handles, so the sweep deletes a file nothing
     * holds, and the next write re-resolves from the configuration this command just read.
     */
    private function releaseLogHandles(): void
    {
        $log = $this->getLaravel()->make('log');

        // A test (or a host application) may bind something else entirely to `log`; only the
        // framework's manager knows which channels it has resolved.
        if (! $log instanceof LogManager) {
            return;
        }

        foreach ($log->getChannels() as $name => $channel) {
            // Forgetting drops the manager's reference, which closes the stream only when the
            // last reference goes. Anything else still holding that Logger -- a resolved facade,
            // a recorder, a processor -- keeps the file open, so the handler is closed outright
            // rather than left to refcounting.
            $monolog = $channel instanceof Logger ? $channel->getLogger() : null;

            if ($monolog instanceof Monolog) {
                foreach ($monolog->getHandlers() as $handler) {
                    if ($handler instanceof StreamHandler) {
                        $handler->close();
                    }
                }
            }

            $log->forgetChannel((string) $name);
        }
    }

    private function isAuditLogFile(string $real): bool
    {
        $this->auditLogTargets ??= $this->resolveAuditLogTargets();

        foreach ($this->auditLogTargets as $target) {
            if (dirname($real) !== $target['dir']) {
                continue;
            }

            $basename = basename($real);
            $suffix = $target['ext'] === '' ? '' : '.' . $target['ext'];

            if ($basename === $target['name'] . $suffix
                || preg_match('/^' . preg_quote($target['name'], '/') . '-\d{4}-\d{2}-\d{2}' . preg_quote($suffix, '/') . '$/', $basename) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{dir: string, name: string, ext: string}>
     */
    private function resolveAuditLogTargets(): array
    {
        $config = $this->getLaravel()->make(ConfigRepository::class);
        // The recorder's own accessors, so tidy protects exactly the channel runs are written to:
        // an empty channel means the default one, and the driver may be an enum case.
        $artisanUi = $this->getLaravel()->make(ArtisanUIConfig::class);

        // The audit trail's channel, unless auditing is off, and the channel access denials go to
        // (`log_channel`), when one is set: both are records an operator relies on after the fact.
        $channels = [];

        if ($artisanUi->auditDriver() !== AuditDriver::None) {
            $channels[] = $artisanUi->auditChannel() ?? $config->get('logging.default');
        }

        $channels[] = $artisanUi->logChannel();

        $targets = [];
        $pending = array_values(array_filter($channels, is_string(...)));
        $seen = [];

        while ($pending !== []) {
            $name = array_shift($pending);

            if (isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            $settings = $config->get("logging.channels.{$name}");

            if (! is_array($settings)) {
                continue;
            }

            if (($settings['driver'] ?? null) === 'stack') {
                foreach ((array) ($settings['channels'] ?? []) as $child) {
                    if (is_string($child)) {
                        $pending[] = $child;
                    }
                }

                continue;
            }

            $path = $settings['path'] ?? null;

            if (! is_string($path) || $path === '') {
                continue;
            }

            $dir = realpath(dirname($path));

            if ($dir !== false) {
                $targets[] = [
                    'dir'  => $dir,
                    'name' => pathinfo($path, PATHINFO_FILENAME),
                    'ext'  => pathinfo($path, PATHINFO_EXTENSION),
                ];
            }
        }

        // The emergency log is the record of last resort: Laravel writes there when resolving a
        // channel throws, which is exactly the moment something has gone wrong enough to want a
        // record of it. Sweeping it deletes the reason logging failed, and on Windows it also
        // leaves that file name delete-pending, so every later write to it fails for the rest of
        // the process. It is not necessarily a configured channel -- `createEmergencyLogger()`
        // falls back to storage/logs/laravel.log -- so the fallback is named here as well.
        $emergency = $config->get('logging.channels.emergency.path');
        $emergency = is_string($emergency) && $emergency !== ''
            ? $emergency
            : storage_path('logs/laravel.log');

        $dir = realpath(dirname($emergency));

        if ($dir !== false) {
            $targets[] = [
                'dir'  => $dir,
                'name' => pathinfo($emergency, PATHINFO_FILENAME),
                'ext'  => pathinfo($emergency, PATHINFO_EXTENSION),
            ];
        }

        return $targets;
    }

    /**
     * Run a nested command and report whether it exited 0. Its exit code used to be ignored,
     * so a migrate:fresh that failed still printed "Database refreshed." and returned success,
     * and the panel recorded the run as succeeded (AUI-08).
     *
     * @param array<string, mixed> $arguments
     */
    private function callSucceeded(string $command, array $arguments = []): bool
    {
        $code = $this->call($command, $arguments);

        if ($code !== self::SUCCESS) {
            $this->consoleWriter()->error("{$command} failed (exit code {$code}); stopping.");

            return false;
        }

        return true;
    }

    private function boolOption(string $key): bool
    {
        return $this->option($key) === true;
    }

    private function confirmAction(string $message): bool
    {
        if ($this->boolOption('force')) {
            return true;
        }

        // Routed through the interaction service: Laravel Prompts on a TTY, and
        // the default (false) in non-interactive mode — a piped/CI run never
        // silently proceeds with a destructive delete.
        return $this->services->interaction()->confirmAction($message, false);
    }

    private function isWithin(string $path, string $root): bool
    {
        $root = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return $path === rtrim($root, DIRECTORY_SEPARATOR) || str_starts_with($path, $root);
    }

    /**
     * Human-readable byte count, as toolkit's `FileService::formatFileSize()`
     * printed it, so the summary line reads exactly as it did there.
     */
    private function formatFileSize(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $size = (float) $bytes;
        $i = 0;

        for (; $size >= 1024 && $i < count($units) - 1; $i++) {
            $size /= 1024;
        }

        return round($size, $precision) . ' ' . $units[$i];
    }

    private function invalidAction(string $action): int
    {
        $this->consoleWriter()->error("Invalid action [{$action}]. Available: cache, logs, temp, storage, db, all.");

        return self::FAILURE;
    }
}
