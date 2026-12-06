<?php

/*
|--------------------------------------------------------------------------
| The confirmation card of the challenge pages (owner decision 2026-12-06)
|--------------------------------------------------------------------------
|
| With an opponent in the link, chess's challenge page and a board game's
| correspondence page open on a card with one orange button. Measured as an
| admin in German and English at 390x844 and 1920x1080: the button inside the
| first screen, no horizontal overflow, no squeezed or spilled text, console
| and answers quiet on the load and after a round trip. Chess at 390 also opens
| "Change" and the R7 line (the invite module loads lazily there), quiet too.
*/

use App\Games\NineMensMorris;
use App\Models\Admin;
use App\Models\User;
use App\Support\Board\BoardChallenges;
use App\Support\SeasonChain\TrustFacts;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Pest\Browser\Support\ComputeUrl;
use Pest\Browser\Support\Screenshot;
use Tests\Support\BrowserConsole;
use Tests\Support\BrowserLogin;
use Tests\Support\BrowserWait;
use Tests\Support\NineMensMorrisOn;
use Tests\Support\TrustedFacts;

beforeEach(function () {
    Http::fake(fn () => Http::response([]));
    config(['session.driver' => 'database', 'esports.chess.rated_queue' => true, 'esports.board_games.rated_queue' => true]);
    app()->bind(TrustFacts::class, TrustedFacts::class);

    app()->rebinding('request', function ($app): void {
        $app['session']->forgetDrivers();
        $app->forgetInstance('session.store');
        $app->forgetInstance('auth.driver');
        $app['auth']->forgetGuards();
        $app['livewire']->flushState();
    });
});

function confirmCardOpen(User $user, string $path, int $width, int $height, string $locale): mixed
{
    $page = visit(BrowserLogin::url($user))->page();
    $page->context()->addInitScript(BrowserConsole::COLLECTOR);
    $page->setViewportSize($width, $height);
    $page->goto(ComputeUrl::from(route('locale.switch', $locale, false)));
    $page->goto(ComputeUrl::from($path));
    confirmCardSettle($page);

    return $page;
}

function confirmCardSettle(mixed $page): void
{
    $page->waitForLoadState('networkidle');
    BrowserWait::until($page, '() => document.readyState === "complete" && window.Alpine !== undefined && document.fonts.status === "loaded"', 10_000);
    $page->evaluate('() => new Promise((r) => setTimeout(r, 250))');
}

/** @return list<string> */
function confirmCardLoud(mixed $page): array
{
    return array_merge(
        $page->evaluate('() => window.__errors ?? ["collector missing"]'),
        array_map(fn ($e): string => 'runner '.(is_array($e) ? ($e['message'] ?? json_encode($e)) : (string) $e), $page->javaScriptErrors()),
        $page->evaluate(BrowserConsole::BAD_RESPONSES),
    );
}

function confirmCardShot(mixed $page, string $name): void
{
    if (($dir = getenv('CONFIRM_CARD_SHOTS')) !== false && $dir !== '') {
        File::ensureDirectoryExists($dir);
        $page->screenshot(false, 'confirm-card-tmp');
        File::move(Screenshot::path('confirm-card-tmp'), $dir."/{$name}.png");
    }
}

/** The send button against the fold (the phone's tab bar taken off), overflow, filled buttons on screen. */
const CONFIRM_CARD_READ = <<<'JS'
() => {
    const probe = document.createElement('div');
    probe.style.cssText = 'position:fixed;bottom:0;height:var(--tabbar-h);width:1px;visibility:hidden';
    document.body.appendChild(probe);
    const tabbar = Math.round(probe.getBoundingClientRect().height);
    probe.remove();
    const send = [...document.querySelectorAll('[data-test=send-challenge]')].find((el) => el.checkVisibility());
    const box = send?.getBoundingClientRect();
    return {
        lang: document.documentElement.lang,
        fold: window.innerHeight - tabbar,
        send: box ? { text: send.textContent.trim(), top: Math.round(box.top), bottom: Math.round(box.bottom), height: Math.round(box.height), disabled: send.disabled } : null,
        state: document.querySelector('[data-test=challenge-state]')?.textContent.trim() ?? null,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        filled: [...document.querySelectorAll('main .rv-b, main .btn-p')].filter((el) => el.checkVisibility()).length,
    };
}
JS;

test('the challenge pages with an opponent open on the confirmation card: the one button in the first screen at 390 and 1920, German and English, as an admin, quiet before and after a round trip', function () {
    openSeason();
    NineMensMorrisOn::play();
    $viewer = User::factory()->create(['name' => 'Erdöpfökasbrot']);
    Admin::query()->create(['pubkey' => $viewer->pubkey]);
    $friend = User::factory()->create(['name' => 'Satoshis längster Gegnername']);
    $rival = User::factory()->create(['name' => 'Hal Finney Fanclub Präsident']);
    User::factory()->count(6)->create();
    // A received challenge on top of the board page: the card must still fit under it.
    app(BoardChallenges::class)->challenge($rival, $viewer, NineMensMorris::SLUG, 'white', false, 'gl hf');

    $paths = [
        'chess' => route('chess.challenge', ['to' => $friend->npub], false),
        'chess-blitz' => route('chess.challenge', ['to' => $friend->npub, 'mode' => 'blitz'], false),
        'board' => route('board.correspondence', ['board' => NineMensMorris::SLUG, 'to' => $friend->npub], false),
    ];
    $scope = ['chess' => '[data-test=chess-challenge]', 'chess-blitz' => '[data-test=chess-challenge]', 'board' => '[data-test=board-correspondence]'];
    $found = [];
    $reads = [];

    foreach ($paths as $state => $path) {
        foreach (['de', 'en'] as $locale) {
            foreach ([[390, 844], [1920, 1080]] as [$width, $height]) {
                $key = "{$state} {$locale} {$width}x{$height}";
                $page = confirmCardOpen($viewer, $path, $width, $height, $locale);
                $read = $page->evaluate(CONFIRM_CARD_READ);
                $read['squeezed'] = $page->evaluate(BrowserConsole::SQUEEZED, [$scope[$state]]);
                $read['spilled'] = $page->evaluate(BrowserConsole::SPILLED, [$scope[$state]]);
                $read['loud'] = confirmCardLoud($page);
                confirmCardShot($page, "challenge-{$state}-{$width}x{$height}-{$locale}-admin");

                // A round trip of the page component.
                $page->evaluate('() => Livewire.all().find((c) => c.name.startsWith("pages::")).$wire.$refresh()');
                confirmCardSettle($page);
                $read['loud after round trip'] = confirmCardLoud($page);
                $reads[$key] = $read;

                $problems = array_filter([
                    'lang' => $read['lang'] !== $locale ? $read['lang'] : null,
                    'overflow' => $read['overflow'] > 0 ? $read['overflow'] : null,
                    'squeezed' => $read['squeezed'] ?: null,
                    'spilled' => $read['spilled'] ?: null,
                    'send' => $read['send'] === null ? 'missing' : ($read['send']['bottom'] > $read['fold'] ? "bottom {$read['send']['bottom']} below the fold {$read['fold']}" : null),
                    'filled' => $read['filled'] !== 1 ? $read['filled'] : null,
                    'loud' => $read['loud'] ?: null,
                    'loud after round trip' => $read['loud after round trip'] ?: null,
                ]);
                if ($problems !== []) {
                    $found[$key] = $problems;
                }

                // "Change" and the R7 line opened on a phone: the folded form and the lazily loaded invite module, quiet.
                if ($state === 'chess' && $width === 390) {
                    // The lazy module loads when its placeholder scrolls into view, as it does for a player who opens the line.
                    $page->evaluate('() => { document.querySelector("[data-test=challenge-change] > summary").click(); const r7 = document.querySelector("[data-test=game-secondary]"); r7.querySelector("summary").click(); r7.scrollIntoView(); }');
                    BrowserWait::until($page, '() => document.querySelector("[data-test=invite-by-link] [data-place=challenge]") !== null', 10_000);
                    confirmCardSettle($page);
                    $open = [
                        'overflow' => $page->evaluate(CONFIRM_CARD_READ)['overflow'],
                        'squeezed' => $page->evaluate(BrowserConsole::SQUEEZED, [$scope[$state]]),
                        'loud' => confirmCardLoud($page),
                    ];
                    confirmCardShot($page, "challenge-{$state}-{$width}x{$height}-{$locale}-admin-open");
                    if (array_filter($open) !== []) {
                        $found["{$key} opened"] = array_filter($open);
                    }
                }
            }
        }
    }

    fwrite(STDERR, 'confirm card: '.json_encode(array_map(fn (array $r): array => ['send' => $r['send'], 'fold' => $r['fold'], 'state' => $r['state'], 'overflow' => $r['overflow'], 'filled' => $r['filled']], $reads), JSON_UNESCAPED_UNICODE).PHP_EOL);

    // Positive control: a thrown error and a 404 on the last page reach the same channels the checks above read.
    $page->evaluate('() => { setTimeout(() => { throw new Error("confirm card positive control"); }); fetch("/board/0"); }');
    BrowserWait::until($page, '() => window.__errors.some((e) => e.includes("confirm card positive control")) && window.__errors.some((e) => e.startsWith("404 "))', 5_000);

    expect($found)->toBe([])
        ->and($reads['chess de 390x844']['send']['text'])->toBe('Satoshis längster Gegnername herausfordern')
        ->and($reads['board en 1920x1080']['send']['text'])->toBe('Challenge Satoshis längster Gegnername');
});
