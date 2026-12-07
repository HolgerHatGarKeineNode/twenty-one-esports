<?php

use Illuminate\Support\Facades\Http;
use Pest\Browser\Playwright\Page;
use Pest\Browser\Support\ComputeUrl;
use Tests\Support\BlockliGoOn;
use Tests\Support\BrowserConsole;
use Tests\Support\BrowserWait;

pest()->group('browser');

/*
|--------------------------------------------------------------------------
| Blockli Go practice against bots on the league's board
|--------------------------------------------------------------------------
|
| A guest places both pawns in the first lesson (the Hodler placing in between), closes off the corner in the third
| (pawn, target, side, Confirm), breaks a block in the sixth (the pawn twice, the dashed block, a second tap), then
| starts a game against the Hodler with the block breaker: the bot answers, the tip button nudges without the move, the
| move is taken back. All on the board of a real game, with the game kept in the browser. Phone (touch) at 390, desktop
| (mouse) at 1440; console, uncaught errors and answers >= 400 stay empty, nothing runs off the side, no button under
| 44 px.
|
*/

/** Where a board point lies on the drawn board, from its top left corner (Black's board is turned). */
const BG_PRACTICE_AT = <<<'JS'
    (id) => {
        const g = Alpine.$data(document.querySelector('[data-test=board-game]'));
        const p = g.layout.points.find((q) => q.id === id);
        const box = document.querySelector('[data-test=board]').getBoundingClientRect();
        const s = box.width / g.layout.width;
        let [x, y] = [p.x, p.y];
        if (g.color === 'b') [x, y] = [g.layout.width - x, g.layout.height - y];
        return { x: x * s, y: y * s };
    }
    JS;

/** Buttons under 44 px: label and height. */
const BG_PRACTICE_LOW = <<<'JS'
    () => [...document.querySelectorAll('main button, main a.btn-p, main a.btn-s, main a.btn-w')]
        .filter((el) => el.checkVisibility() && el.getBoundingClientRect().height < 44)
        .map((el) => (el.dataset.test ?? el.tagName) + ' ' + el.getBoundingClientRect().height.toFixed(1))
    JS;

/** The board's Alpine data, for a condition on it. */
const BG_PRACTICE_BOARD = 'Alpine.$data(document.querySelector("[data-test=board-game]"))';

beforeEach(function () {
    Http::fake(fn () => Http::response([]));
    BlockliGoOn::play();
});

function blockliGoPracticePage(int $width, int $height, bool $touch): Page
{
    $visit = visit('/');
    $page = ($touch ? $visit->on()->mobile() : $visit)->page();
    $page->context()->addInitScript(BrowserConsole::COLLECTOR);
    $page->setViewportSize($width, $height);
    $page->goto(ComputeUrl::from(route('board.blockli-go-practice', absolute: false)));
    BrowserWait::until($page, '() => window.Alpine && '.BG_PRACTICE_BOARD.'?.source !== null', 8_000);

    return $page;
}

function blockliGoPracticeTap(Page $page, bool $touch, string $point): void
{
    $position = $page->evaluate(BG_PRACTICE_AT, $point);
    $board = $page->locator('[data-test=board]');
    $touch ? $board->tap(['position' => $position]) : $board->click(['position' => $position]);
}

function blockliGoPracticePress(Page $page, bool $touch, string $selector): void
{
    $touch ? $page->locator($selector)->tap() : $page->locator($selector)->click();
}

/** Until the player may move again: the Hodler has answered. */
function blockliGoPracticeMyMove(Page $page): void
{
    BrowserWait::until($page, '() => '.BG_PRACTICE_BOARD.'.canMove', 10_000);
}

function blockliGoPracticeNote(Page $page, string $words): void
{
    BrowserWait::until($page, '() => document.querySelector("[data-test=lesson-note]")?.textContent.includes('.json_encode($words).')', 8_000);
}

test('a guest learns Blockli Go on the league\'s board and plays the Hodler: place, close off, break, bot, tip, take back', function (int $width, int $height, bool $touch) {
    $page = blockliGoPracticePage($width, $height, $touch);

    // Lesson 1: a pawn on d4 (shown, then set by a second tap), the Hodler places, a second pawn set with Confirm (on d6,
    // unless the Hodler, who chooses at random among his best, took it).
    blockliGoPracticeMyMove($page);
    blockliGoPracticeTap($page, $touch, 'd4');
    blockliGoPracticeTap($page, $touch, 'd4');
    blockliGoPracticeMyMove($page);
    blockliGoPracticeTap($page, $touch, $page->evaluate('() => ["d6", "c4", "e4", "d2"].find((id) => '.BG_PRACTICE_BOARD.'.state.legal.some((option) => option.move === id))'));
    blockliGoPracticePress($page, $touch, '[data-test=confirm-move]');
    blockliGoPracticeNote($page, 'now every move is a pawn and a block');
    expect($page->evaluate('() => '.BG_PRACTICE_BOARD.'.state.moves.map((m) => m.notation)'))->toHaveCount(3)
        ->and($page->evaluate(BG_PRACTICE_LOW))->toBe([], 'lesson: buttons under 44 px');

    // Lesson 3: the pawn on b1 two steps to c2, the block on its north side; the corner is White's.
    blockliGoPracticePress($page, $touch, '[data-test=lesson-dot] >> nth=2');
    blockliGoPracticeMyMove($page);
    foreach (['b1', 'c2', 'c2n'] as $point) {
        blockliGoPracticeTap($page, $touch, $point);
    }
    expect($page->evaluate('() => '.BG_PRACTICE_BOARD.'.proposal?.move'))->toBe('b1-c2n');
    blockliGoPracticePress($page, $touch, '[data-test=confirm-move]');
    blockliGoPracticeNote($page, 'Six squares are yours');
    expect($page->locator('[data-test=territory]')->textContent())->toContain('6');

    // Lesson 6: the pawn on a7 stays, the dashed block east of it breaks (a second tap on it).
    blockliGoPracticePress($page, $touch, '[data-test=lesson-dot] >> nth=5');
    blockliGoPracticeMyMove($page);
    blockliGoPracticeTap($page, $touch, 'a7');
    blockliGoPracticeTap($page, $touch, 'a7');
    // Only breaks are left beside it: both its blocks dashed, then the one tapped shown broken.
    expect($page->evaluate('() => document.querySelectorAll("[data-break-target]").length'))->toBe(2);
    blockliGoPracticeTap($page, $touch, 'a7e');
    expect($page->evaluate('() => [document.querySelectorAll("[data-preview=break]").length, '.BG_PRACTICE_BOARD.'.proposal?.move]'))->toBe([1, 'a7xe']);
    blockliGoPracticeTap($page, $touch, 'a7e');
    blockliGoPracticeNote($page, 'Free again');

    // The Hodler with the block breaker: he places after the player, the tip button says what kind of move fits, the
    // move is taken back.
    blockliGoPracticePress($page, $touch, '[data-test=tab-bots]');
    blockliGoPracticePress($page, $touch, '[data-test=variant-breaker]');
    expect($page->evaluate(BG_PRACTICE_LOW))->toBe([], 'pick: buttons under 44 px');
    blockliGoPracticePress($page, $touch, '[data-test=bot-play]');
    blockliGoPracticeMyMove($page);
    expect($page->evaluate('() => '.BG_PRACTICE_BOARD.'.state.breakers'))->toBe(['w' => 1, 'b' => 1])
        ->and($page->locator('[data-test=breakers]')->textContent())->toContain('Block breaker left');
    blockliGoPracticeTap($page, $touch, 'd4');
    blockliGoPracticeTap($page, $touch, 'd4');
    BrowserWait::until($page, '() => '.BG_PRACTICE_BOARD.'.state.ply === 2 && '.BG_PRACTICE_BOARD.'.canMove', 10_000);
    blockliGoPracticePress($page, $touch, $touch ? '[data-test=ask-tip-phone]' : '[data-test=ask-tip]');
    BrowserWait::until($page, '() => /open|pawn/.test(document.querySelector("[data-test=tip]").textContent)', 10_000);
    expect($page->evaluate(BG_PRACTICE_LOW))->toBe([], 'game: buttons under 44 px');
    blockliGoPracticePress($page, $touch, '[data-test=undo]');
    BrowserWait::until($page, '() => '.BG_PRACTICE_BOARD.'.state.ply === 0', 5_000);

    [$scrollWidth, $clientWidth] = $page->evaluate(BrowserConsole::WIDTHS);
    expect($scrollWidth)->toBeLessThanOrEqual($clientWidth)
        ->and($page->evaluate('() => window.__errors'))->toBe([])
        ->and($page->evaluate(BrowserConsole::BAD_RESPONSES))->toBe([]);
})->with([
    'phone' => [390, 844, true],
    'desktop' => [1440, 900, false],
]);
