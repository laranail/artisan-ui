<?php

declare(strict_types=1);

namespace Simtabi\Laranail\ArtisanUI\Modules\WebUI\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Contracts\View\View;
use Illuminate\Database\QueryException;
use Illuminate\Contracts\Auth\Access\Gate;
use Simtabi\Laranail\ArtisanUI\Enums\Ability;
use Illuminate\Pagination\LengthAwarePaginator;
use Simtabi\Laranail\ArtisanUI\Enums\RunStatus;
use Simtabi\Laranail\ArtisanUI\Enums\AuditDriver;
use Simtabi\Laranail\ArtisanUI\Core\Policy\Decision;
use Simtabi\Laranail\ArtisanUI\Core\Audit\CommandRun;
use Simtabi\Laranail\ArtisanUI\Core\Output\AnsiFormatter;
use Simtabi\Laranail\ArtisanUI\Core\Support\ArtisanUIConfig;
use Simtabi\Laranail\ArtisanUI\Modules\WebUI\Support\ThemeView;
use Simtabi\Laranail\ArtisanUI\Modules\WebUI\Support\AccessGuard;
use Simtabi\Laranail\Package\Tools\Http\Controllers\WebController;

/**
 * Recorded runs, newest first, filterable by command and status. Only exists with the
 * database audit driver, and only for users the ViewHistory ability allows. Rerun links to
 * the command form pre-filled with the recorded (redacted) input: a masked secret has to be
 * typed again, by design.
 */
final class HistoryController extends WebController
{
    public function __invoke(
        Request $request,
        ArtisanUIConfig $config,
        Gate $gate,
        AccessGuard $guard,
        AnsiFormatter $ansi,
        ThemeView $view,
    ): View {
        if ($config->auditDriver() !== AuditDriver::Database) {
            abort(404);
        }

        if (! $gate->forUser($request->user())->allows(Ability::ViewHistory->value)) {
            $guard->deny($request, Decision::deny('gate'));
        }

        $command = $request->query('command');
        $status = RunStatus::tryFrom((string) $request->query('status', ''));
        // "Mine": the viewer's own runs, matched on type and id as RunContext records them. The
        // default stays every run the ability allows, as before (AUI-12).
        $viewer = $request->user();
        $viewerType = $viewer !== null ? $viewer::class : null;
        $userId = $viewer?->getAuthIdentifier();
        $mine = $request->query('mine') === '1' && $viewerType !== null;

        // The runs table can be gone: a `migrate:fresh` or `db:wipe` on the audit connection drops
        // it. The page then says so instead of failing, as the recorder and the prefill do.
        $unavailable = false;

        try {
            $runs = CommandRun::query()
                ->when($mine, static fn ($query) => $query
                    ->where('user_type', $viewerType)
                    ->where('user_id', is_scalar($userId) ? (string) $userId : null))
                ->when(is_string($command) && $command !== '', static fn ($query) => $query->where('command', $command))
                ->when($status instanceof RunStatus, static fn ($query) => $query->where('status', $status?->value))
                ->latest('created_at')
                ->paginate(25)
                ->withQueryString();
        } catch (QueryException) {
            $unavailable = true;
            $runs = new LengthAwarePaginator([], 0, 25);
        }

        return $view->make('history', [
            'runs'        => $runs,
            'unavailable' => $unavailable,
            'ansi'        => $ansi,
            'command'     => is_string($command) ? $command : '',
            'status'      => $status,
            'mine'        => $mine,
            'statuses'    => RunStatus::cases(),
        ]);
    }
}
