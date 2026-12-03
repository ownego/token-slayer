<?php

use App\Http\Controllers\Auth\SlackController;
use App\Http\Controllers\AvatarProxyController;
use App\Http\Controllers\CustomCharacterController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\SlayerWheelController;
use App\Services\Client\ReleaseArtifacts;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    if (auth()->check()) {
        return redirect()->route('battlefield');
    }

    return view('welcome');
});

Route::get('/auth/slack', [SlackController::class, 'redirect'])->name('slack.login');
Route::get('/auth/slack/callback', [SlackController::class, 'callback']);

Route::get('/guide', fn () => view('guide', [
    'namespace' => config('app.hook_namespace'),
]))->middleware('auth')->name('guide');

Route::get('/setup', fn () => view('setup'))->middleware('auth')->name('setup');

Route::get('/update', fn () => view('update'))->middleware('auth')->name('update');

Route::get('/admin/usage', fn () => view('admin-usage'))
    ->middleware(['auth', 'can:view_usage_analytics'])
    ->name('admin.usage');

// The Filament panel moved from /admin to the friendlier /dashboard. Keep the
// old URLs alive (bookmarks, Slack notification deep links) — registered after
// /admin/usage so that route still wins.
Route::get('/admin/{path?}', function (?string $path = null) {
    $query = request()->getQueryString();

    return redirect('/dashboard'.($path === null ? '' : '/'.$path).($query === null ? '' : '?'.$query));
})->where('path', '.*');

// Served from ReleaseArtifacts so the bytes handed out are byte-for-byte the
// ones whose sha256 the ingest response publishes. Rendering a second copy here
// would let a release landing between the two renders publish a digest for
// bytes nobody received, and every client would then refuse to update.
Route::get('/install', fn (ReleaseArtifacts $artifacts) => response(
    $artifacts->body('install-script') ?? abort(503, 'The installer is temporarily unavailable. Try again shortly.'),
    200,
    ['Content-Type' => 'text/x-shellscript; charset=utf-8'],
))->name('install-script');

// Native-Windows PowerShell installer. Mirrors /install; `installUrl` points at
// itself so `token-slayer update` on Windows re-fetches the PowerShell script.
Route::get('/install.ps1', fn (ReleaseArtifacts $artifacts) => response(
    $artifacts->body('install-script-ps1') ?? abort(503, 'The installer is temporarily unavailable. Try again shortly.'),
    200,
    ['Content-Type' => 'text/plain; charset=utf-8'],
))->name('install-script-ps1');

Route::get('/dist/slayer_cli-latest.whl', SlayerWheelController::class)
    ->middleware('hook.token')
    ->name('slayer-wheel');

Route::get('/install-cowork', fn () => response(
    view('cowork-install-script', [
        'baseUrl' => url('/api/events').'?provider=cowork',
        'namespace' => config('app.hook_namespace'),
        'watcherUrl' => route('cowork-watcher'),
    ])->render(),
    200,
    ['Content-Type' => 'text/x-shellscript; charset=utf-8'],
))->name('cowork-install-script');

Route::get('/cowork-watcher.py', fn () => response(
    view('cowork-watcher', [
        'eventsUrl' => url('/api/events').'?provider=cowork',
        'namespace' => config('app.hook_namespace'),
    ])->render(),
    200,
    ['Content-Type' => 'text/x-python; charset=utf-8'],
))->name('cowork-watcher');

Route::get('/tracker.user.js', fn () => response(
    view('userscript', [
        'eventsUrl' => url('/api/events').'?provider=claude-ai',
        'appUrl' => url('/'),
        'appHost' => parse_url(url('/'), PHP_URL_HOST),
    ])->render(),
    200,
    ['Content-Type' => 'text/javascript; charset=utf-8'],
))->name('userscript');

// Team pages are for the team only: a Slack login first. The IDE plugins
// still get in — EstablishIdeSession (web group) signs their one-time
// `?_t=` session URL in before this `auth` runs.
Route::middleware('auth')->group(function (): void {
    Route::get('/battlefield', fn () => view('battlefield'))->name('battlefield');

    // A one-time "open the fighter sheet" request: flashed for the next request only, so a reload shows the arena.
    // `editor` opens the Character tab's editor; `editor_tab` says which: the Forge under the Fighter sub-tab (the
    // default) or the Minions sub-tab, which is the minion editor itself.
    Route::get('/battlefield/open/{target}', function (string $target) {
        $request = ['tab' => 'character', 'editor' => $target !== 'character'];
        if ($target === 'minions') {
            $request['editor_tab'] = 'minions';
        }

        return redirect()->route('battlefield')->with('open_sheet', $request);
    })->whereIn('target', ['character', 'editor', 'minions'])->name('battlefield.open-sheet');

    // withTrashed: history and leaderboards keep showing a removed user's face.
    Route::get('/avatars/{user}', AvatarProxyController::class)->name('avatar')->withTrashed();

    Route::get('/history', [HistoryController::class, 'index'])->name('history');

    Route::get('/character', CustomCharacterController::class)->name('custom-character');
});
