<?php

use App\Models\User;
use App\Support\Board\BoardGameService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Pest\Browser\Playwright\Page;
use Pest\Browser\Support\ComputeUrl;
use Pest\Browser\Support\Screenshot;
use Tests\Support\BlockliOn;
use Tests\Support\BrowserConsole;
use Tests\Support\BrowserLogin;
use Tests\Support\BrowserWait;
use Tests\Support\TestSigner;
use Tests\Support\WaitForPort;

pest()->group('browser');

/*
|--------------------------------------------------------------------------
| A long game chat scrolls up on a real page (PR #37, 2026-11-27, Pixel 6a)
|--------------------------------------------------------------------------
|
| The message list sat at the bottom by `justify-content: flex-end`, which pushed every line that did not fit above
| the top edge, out of reach of any scrolling. PR #37 only had a class-string assertion and a unit test against a
| fake element (tests/Feature/GameChatScrollTest.php); this measures the real list on a real game page, on a phone
| (the bottom sheet) and at the desktop (the panel): 40 cached NIP-17 lines (the device cache of the game chat, so
| no relay carries them and nothing leaves the machine) and, in a second game, a short chat of three lines.
|
*/

beforeEach(function () {
    Http::fake(fn () => Http::response([]));
    config(['session.driver' => 'database']);

    app()->rebinding('request', function ($app): void {
        $app['session']->forgetDrivers();
        $app->forgetInstance('session.store');
        $app->forgetInstance('auth.driver');
        $app['auth']->forgetGuards();
        $app['livewire']->flushState();
    });

    BlockliOn::play();
});

/** A cached text rumor of the game chat (what makeRumor() in resources/js/nostrChat.js builds), one line of the chat. */
function chatScrollRumor(string $from, string $to, int $game, string $text, int $at): array
{
    $tags = [['p', $to], ['match', 'board:'.$game]];
    $id = hash('sha256', json_encode([0, $from, $at, 14, $tags, $text], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return ['id' => $id, 'pubkey' => $from, 'created_at' => $at, 'kind' => 14, 'tags' => $tags, 'content' => $text];
}

/**
 * In the page: the visible message list (the sheet's or the panel's) and where its lines stand in it. The first and
 * last line are the chat's own (`li[data-from]`), not the status rows.
 */
function chatScrollMeasure(): string
{
    return <<<'JS'
        () => {
            const list = [...document.querySelectorAll('[data-test=chat-messages]')].find((el) => el.checkVisibility());
            if (!list) return null;
            const lines = [...list.querySelectorAll('li[data-from]')].filter((el) => el.checkVisibility());
            const box = list.getBoundingClientRect();
            const first = lines.at(0)?.getBoundingClientRect();
            const last = lines.at(-1)?.getBoundingClientRect();

            return {
                lines: lines.length,
                scrollHeight: list.scrollHeight, clientHeight: list.clientHeight, scrollTop: Math.round(list.scrollTop),
                fromEnd: Math.round(list.scrollHeight - list.clientHeight - list.scrollTop),
                firstTop: first ? Math.round(first.top - box.top) : null,
                lastGap: last ? Math.round(box.bottom - last.bottom) : null,
                lastBelowBox: last ? Math.round(last.bottom - box.bottom) : null,
            };
        }
        JS;
}

/** In the page: every chat line stands up to `$n`, and the list is at its end (within the follower's 32 px). */
function chatScrollSettled(int $n): string
{
    return '() => { const m = ('.chatScrollMeasure().')(); return m !== null && m.lines === '.$n.' && m.fromEnd <= 32; }';
}

/** What the page said to the console, as uncaught errors or as an answer of 400 or more (the collector and the runner's own). */
function chatScrollLoud(Page $page): array
{
    return array_merge(
        $page->evaluate('() => window.__errors ?? ["collector missing"]'),
        array_map(fn ($e): string => 'runner '.(is_array($e) ? ($e['message'] ?? json_encode($e)) : (string) $e), $page->javaScriptErrors()),
        $page->evaluate(BrowserConsole::BAD_RESPONSES),
    );
}

/** A proof screenshot of the chat, written where CHAT_SHOTS points (unset in the suite: nothing is written). */
function chatScrollShot(Page $page, string $name): void
{
    $dir = getenv('CHAT_SHOTS');

    if (! is_string($dir) || $dir === '') {
        return;
    }

    File::ensureDirectoryExists($dir);
    $page->screenshot(false, 'chat-scroll-'.$name);
    File::move(Screenshot::path('chat-scroll-'.$name), $dir.'/'.$name.'.png');
}

test('a long game chat sits at its newest line and scrolls up to its first, a short one sits at the bottom, on a phone and at the desktop, with a silent console', function () {
    $port = (int) Process::run(['php', '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];'])->output();
    $relay = Process::path(base_path())->start(['php', 'tests/Support/mini-relay.php', (string) $port]);

    try {
        WaitForPort::open('127.0.0.1', $port);
        config(['esports.chat.relays' => ['ws://127.0.0.1:'.$port]]);

        [$anna, $bert, $carla] = User::factory()->count(3)->create(['locale' => getenv('CHAT_LOCALE') ?: 'en']);
        TestSigner::forBrowser($anna);
        $game = app(BoardGameService::class)->start('blockli', $anna, $bert);
        $short = app(BoardGameService::class)->start('blockli', $anna, $carla);

        $words = ['gl hf', 'your move, take your time', 'I would not do that on the left side of the board if I were you, the next two blocks can no longer go there', 'ok', 'nice one', 'long day, I will answer tomorrow morning when I am back at my desk'];
        $at = now()->subHours(3)->getTimestamp();
        $cache = [];
        foreach (range(1, 40) as $i) {
            [$from, $to] = $i % 3 === 0 ? [$anna->pubkey, $bert->pubkey] : [$bert->pubkey, $anna->pubkey];
            $rumor = chatScrollRumor($from, $to, $game->id, sprintf('%02d %s', $i, $words[$i % count($words)]), $at + $i * 60);
            $cache[$rumor['id']] = $rumor;
        }
        foreach (range(1, 3) as $i) {
            $rumor = chatScrollRumor($i === 2 ? $anna->pubkey : $carla->pubkey, $i === 2 ? $carla->pubkey : $anna->pubkey, $short->id, "short {$i}", $at + $i * 60);
            $cache[$rumor['id']] = $rumor;
        }

        // Seeded on the real game page's load: the first navigation of the helper only logs in on a static file.
        $page = visit(BrowserLogin::url($anna))->page();
        $page->context()->addInitScript(BrowserConsole::COLLECTOR);
        $page->context()->addInitScript(TestSigner::browserStub($anna));
        $page->context()->addInitScript('localStorage.setItem('.json_encode('esports.chat.cache.game.'.$anna->pubkey).', '.json_encode(json_encode($cache)).');');

        $measured = [];

        foreach ([[390, 844], [1440, 900]] as [$width, $height]) {
            $phone = $width < 1024;
            $page->setViewportSize($width, $height);

            foreach ([[$game, 40], [$short, 3]] as [$board, $lines]) {
                $page->goto(ComputeUrl::from(route('board.show', $board, false)));
                BrowserWait::until($page, '() => document.readyState === "complete" && window.Alpine && Alpine.$data(document.querySelector("[data-test=chat]"))?.status === "live"', 10_000);
                expect(chatScrollLoud($page))->toBe([], "{$width}: console after load of board {$board->id}");

                if ($phone) {
                    $page->locator('[data-test=chat-sheet-toggle]')->click();
                    BrowserWait::until($page, '() => document.querySelector("#sheet-body")?.checkVisibility() === true', 3_000);
                }

                BrowserWait::until($page, chatScrollSettled($lines), 5_000);
                $m = $measured["{$width}-{$lines}"] = $page->evaluate(chatScrollMeasure());
                expect($m['lines'])->toBe($lines, "{$width}/{$lines}: lines");

                if ($lines === 40) {
                    expect($m['scrollHeight'])->toBeGreaterThan($m['clientHeight'], "{$width}: a long chat overflows its list")
                        // Opens at the newest line.
                        ->and($m['fromEnd'])->toBeLessThanOrEqual(32, "{$width}: not at the newest line");
                    chatScrollShot($page, $phone ? 'phone-newest' : 'desktop-newest');

                    // Scrolled all the way up: the first line stands inside the list's box, so it can be read.
                    $m = $measured["{$width}-top"] = $page->evaluate('() => { const list = [...document.querySelectorAll("[data-test=chat-messages]")].find((el) => el.checkVisibility()); list.scrollTop = 0; return ('.chatScrollMeasure().')(); }');
                    expect($m['scrollTop'])->toBe(0)
                        ->and($m['firstTop'])->toBeGreaterThanOrEqual(0, "{$width}: the first line is above the list, out of reach")
                        ->and($m['firstTop'])->toBeLessThan($m['clientHeight'] / 2);
                    chatScrollShot($page, $phone ? 'phone-top' : 'desktop-top');
                } else {
                    // Short chat: nothing to scroll, and the last line stands at the bottom of the list (its 12 px padding).
                    expect($m['scrollHeight'])->toBeLessThanOrEqual($m['clientHeight'], "{$width}: a short chat does not scroll")
                        ->and($m['lastGap'])->toBeGreaterThanOrEqual(0)
                        ->and($m['lastGap'])->toBeLessThanOrEqual(16, "{$width}: a short chat floats above the bottom");
                }

                expect(chatScrollLoud($page))->toBe([], "{$width}: console after the chat showed");
            }
        }

        // Positive control: the channel sees an uncaught error, a rejected promise and a 500, so "empty" above means quiet.
        $page->evaluate('() => { setTimeout(() => { throw new Error("chat scroll control"); }); Promise.reject(new Error("chat scroll rejected")); fetch("/__chat-scroll-missing").catch(() => {}); }');
        BrowserWait::until($page, '() => window.__errors.length >= 3', 3_000);
        expect(implode("\n", chatScrollLoud($page)))->toContain('chat scroll control')->toContain('chat scroll rejected')->toContain('404 ');

        fwrite(STDERR, "\n[chat-scroll] ".json_encode($measured)."\n");
    } finally {
        $relay->stop(1);
    }
});
