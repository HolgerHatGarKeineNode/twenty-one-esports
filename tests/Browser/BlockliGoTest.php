<?php

use App\Enums\BoardGameStatus;
use App\Games\BlockliGo;
use App\Models\BoardQueueEntry;
use App\Models\User;
use App\Support\Board\BoardGameService;
use Illuminate\Support\Facades\Http;
use Pest\Browser\Playwright\Page;
use Pest\Browser\Support\ComputeUrl;
use Tests\Support\BlockliGoOn;
use Tests\Support\BrowserConsole;
use Tests\Support\BrowserLogin;
use Tests\Support\BrowserWait;

pest()->group('browser');

/*
|--------------------------------------------------------------------------
| Blockli Go played on the live board
|--------------------------------------------------------------------------
|
| Two players over Reverb with every way of the wall input: a placement with
| Confirm and one with a second tap, Cancel (a finger) or Escape (a mouse),
| a move of two steps with its block tapped in the square beside it, a stay
| with its block, a break with the block breaker, and the move that closes
| the last gap and ends the game on territory. Phone (touch) at 390, desktop
| (mouse) at 1440. Console, uncaught errors and answers >= 400 stay empty.
|
*/

const BLOCKLI_GO_READY = '() => window.Alpine && Alpine.$data(document.querySelector("[data-test=board-game]"))?.connection === "connected"';

/** Where a board point plus an offset in board units lies on the drawn board, from its top left corner (Black's board is turned). */
const BLOCKLI_GO_AT = <<<'JS'
    ([id, dx, dy]) => {
        const g = Alpine.$data(document.querySelector('[data-test=board-game]'));
        const p = g.layout.points.find((q) => q.id === id);
        const box = document.querySelector('[data-test=board]').getBoundingClientRect();
        const s = box.width / g.layout.width;
        let [x, y] = [p.x + dx, p.y + dy];
        if (g.color === 'b') [x, y] = [g.layout.width - x, g.layout.height - y];
        return { x: x * s, y: y * s };
    }
    JS;

/** The move begun: the points clicked, the move shown (null while none is complete) and the hint. */
const BLOCKLI_GO_INPUT = '() => { const g = Alpine.$data(document.querySelector("[data-test=board-game]")); return [g.clicks.join(" "), g.proposal?.move ?? null, g.wallHint]; }';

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

    BlockliGoOn::play();
});

function blockliGoPage(User $user, string $to, int $width, int $height, bool $touch): Page
{
    $visit = visit(BrowserLogin::url($user));
    $page = ($touch ? $visit->on()->mobile() : $visit)->page();
    $page->context()->addInitScript(BrowserConsole::COLLECTOR);
    $page->setViewportSize($width, $height);
    $page->goto(ComputeUrl::from($to));

    return $page;
}

/** A tap (touch) or a click (mouse) on the board at a point plus an offset in board units. */
function blockliGoTap(Page $page, bool $touch, string $point, int $dx = 0, int $dy = 0): void
{
    $position = $page->evaluate(BLOCKLI_GO_AT, [$point, $dx, $dy]);
    $board = $page->locator('[data-test=board]');
    $touch ? $board->tap(['position' => $position]) : $board->click(['position' => $position]);
}

function blockliGoButton(Page $page, bool $touch, string $test): void
{
    $button = $page->locator('[data-test='.$test.']');
    $touch ? $button->tap() : $button->click();
}

/** @param  list<Page>  $pages */
function blockliGoPly(array $pages, int $ply): void
{
    foreach ($pages as $page) {
        BrowserWait::until($page, '() => Alpine.$data(document.querySelector("[data-test=board-game]")).state.ply === '.$ply, 5_000);
    }
}

function blockliGoCanMove(Page $page): void
{
    BrowserWait::until($page, '() => Alpine.$data(document.querySelector("[data-test=board-game]")).canMove', 5_000);
}

/** @param  list<Page>  $pages */
function blockliGoOpen(array $pages): void
{
    foreach ($pages as $page) {
        BrowserWait::until($page, BLOCKLI_GO_READY, 10_000);
    }
}

/** The board inside the viewport and square (656 x 656), no sideways scroll, a quiet console and network. */
function blockliGoClean(Page $page, int $width, string $who): void
{
    $board = $page->evaluate('() => { const r = document.querySelector("[data-test=board]").getBoundingClientRect(); return { left: Math.round(r.left), right: Math.round(r.right), width: Math.round(r.width), height: Math.round(r.height) }; }');
    [$scrollWidth, $clientWidth] = $page->evaluate(BrowserConsole::WIDTHS);

    expect($board['left'])->toBeGreaterThanOrEqual(0)
        ->and($board['right'])->toBeLessThanOrEqual($width)
        ->and(abs($board['height'] - $board['width']))->toBeLessThanOrEqual(2)
        ->and($scrollWidth)->toBeLessThanOrEqual($clientWidth)
        ->and($page->evaluate('() => window.__errors'))->toBe([], "{$who}: console")
        ->and($page->evaluate(BrowserConsole::BAD_RESPONSES))->toBe([], "{$who}: responses");
}

test('two players place, move, stay and set blocks with every way of the wall input; clean console, no overflow', function (int $width, int $height, bool $touch) {
    expect(config('broadcasting.default'))->toBe('reverb', 'Run this through `composer test:browser`, which starts Reverb.');

    [$anna, $bert] = User::factory()->count(2)->create();
    $game = app(BoardGameService::class)->start('blockli-go', $anna, $bert, variant: 'plain');
    $path = route('board.show', $game, false);

    $white = blockliGoPage($anna, $path, $width, $height, $touch);
    $black = blockliGoPage($bert, $path, $width, $height, $touch);
    $pages = [$white, $black];
    blockliGoOpen($pages);

    // Each player sees the board from its own side: a1 bottom left for White, top right for Black.
    $corner = '() => { const b = document.querySelector("[data-test=board]").getBoundingClientRect(); const a = document.querySelector("[data-test=board] [data-point=a1]").getBoundingClientRect(); return [a.left + a.width / 2 < b.left + b.width / 2 ? "left" : "right", a.top + a.height / 2 > b.top + b.height / 2 ? "bottom" : "top"]; }';
    expect($white->evaluate($corner))->toBe(['left', 'bottom'])
        ->and($black->evaluate($corner))->toBe(['right', 'top'])
        ->and($white->locator('[data-test=wall-hint]')->innerText())->toBe('Tap an empty square to place a pawn.')
        ->and($white->locator('[data-test=territory]')->innerText())->toBe('Closed off: White 0 · Black 0 squares')
        // The plain game says so beside the board.
        ->and($white->locator('[data-test=breakers]')->innerText())->toBe('This game is played without the block breaker.');

    // Ply 1, White: a tap on d4 shows the pawn there (a ghost), nothing is sent; Confirm sends it.
    blockliGoTap($white, $touch, 'd4');
    expect($white->evaluate(BLOCKLI_GO_INPUT))->toBe(['d4', 'd4', 'Tap the square again or press Confirm.'])
        ->and($white->evaluate('() => document.querySelectorAll("[data-test=board] [data-ghost]").length'))->toBe(1)
        ->and($game->refresh()->ply)->toBe(0);
    blockliGoButton($white, $touch, 'confirm-move');
    blockliGoPly($pages, 1);

    // Ply 2, Black: two taps on d3 (Black's board is turned).
    blockliGoCanMove($black);
    blockliGoTap($black, $touch, 'd3');
    blockliGoTap($black, $touch, 'd3');
    blockliGoPly($pages, 2);

    // Ply 3, White: c5 shown, then taken back (Cancel with a finger, Escape with a mouse); then c5 again and Confirm.
    blockliGoCanMove($white);
    blockliGoTap($white, $touch, 'c5');
    expect($white->evaluate(BLOCKLI_GO_INPUT)[1])->toBe('c5');
    $touch ? blockliGoButton($white, true, 'cancel-move') : $white->locator('[data-test=board]')->press('Escape');
    expect($white->evaluate(BLOCKLI_GO_INPUT))->toBe(['', null, 'Tap an empty square to place a pawn.']);
    blockliGoTap($white, $touch, 'c5');
    blockliGoButton($white, $touch, 'confirm-move');
    blockliGoPly($pages, 3);

    // Ply 4, Black: e5, the last pawn placed.
    blockliGoCanMove($black);
    blockliGoTap($black, $touch, 'e5');
    blockliGoTap($black, $touch, 'e5');
    blockliGoPly($pages, 4);

    // Ply 5, White: c5 two steps up to c7, then a tap inside d7, the square to its right: the block on c7's right side.
    blockliGoCanMove($white);
    expect($white->locator('[data-test=wall-hint]')->innerText())->toBe('Tap one of your pawns.');
    blockliGoTap($white, $touch, 'c5');
    expect($white->evaluate(BLOCKLI_GO_INPUT))->toBe(['c5', null, 'Tap where it goes, up to two steps, or the pawn again to stay.']);
    blockliGoTap($white, $touch, 'c7');
    expect($white->evaluate(BLOCKLI_GO_INPUT))->toBe(['c5 c7', null, 'Tap the side of its square where the block goes.'])
        ->and($white->evaluate('() => document.querySelectorAll("[data-test=board] [data-slot-target]").length'))->toBe(3);
    blockliGoTap($white, $touch, 'd7', 10, 5);
    expect($white->evaluate(BLOCKLI_GO_INPUT))->toBe(['c5 c7 c7e', 'c5-c7e', 'Tap the block again or press Confirm.'])
        ->and($white->evaluate('() => document.querySelector("[data-test=board] [data-preview]")?.dataset.preview'))->toBe('wall')
        ->and($game->refresh()->ply)->toBe(4);
    blockliGoButton($white, $touch, 'confirm-move');
    blockliGoPly($pages, 5);

    // Ply 6, Black: stays on d3 (the pawn tapped twice), the block below it as White sees the board
    // (above it on Black's turned board), tapped just inside d2 and then once more to send it.
    blockliGoCanMove($black);
    blockliGoTap($black, $touch, 'd3');
    blockliGoTap($black, $touch, 'd3');
    blockliGoTap($black, $touch, 'd2', 0, -20);
    expect($black->evaluate(BLOCKLI_GO_INPUT))->toBe(['d3 d3 d2n', 'd3s', 'Tap the block again or press Confirm.']);
    blockliGoTap($black, $touch, 'd2n');
    blockliGoPly($pages, 6);

    expect($game->refresh()->moves()->pluck('notation')->all())->toBe(['d4', 'd3', 'c5', 'e5', 'c5-c7→', 'd3↓']);

    foreach (['white' => $white, 'black' => $black] as $who => $page) {
        // Both blocks on both boards, each in its builder's colour: White's upright beside c7, Black's lying under d3.
        expect($page->evaluate('() => ["c7e", "d2n", "c6n"].map((id) => document.querySelector(`[data-test=board] [data-point=${id}]`).dataset.piece)'))->toBe(['w:wall-v', 'b:wall-h', '']);
        blockliGoClean($page, $width, $who);
    }
})->with([
    'phone 390 (touch)' => [390, 844, true],
    'desktop 1440 (mouse)' => [1440, 900, false],
]);

test('the move that closes the last gap ends the game on territory: both see the result, the count and the tinted areas', function (int $width, int $height, bool $touch) {
    expect(config('broadcasting.default'))->toBe('reverb', 'Run this through `composer test:browser`, which starts Reverb.');

    [$anna, $bert] = User::factory()->count(2)->create();
    $game = BlockliGoOn::setUp(app(BoardGameService::class)->start('blockli-go', $anna, $bert, variant: 'plain'), BlockliGoOn::ALMOST_OVER);
    $path = route('board.show', $game, false);

    $white = blockliGoPage($anna, $path, $width, $height, $touch);
    $black = blockliGoPage($bert, $path, $width, $height, $touch);
    $pages = [$white, $black];
    blockliGoOpen($pages);

    // d6 one step up to d7, the block on d7's right side (tapped inside e7), a second tap on it sends the move.
    blockliGoCanMove($white);
    blockliGoTap($white, $touch, 'd6');
    blockliGoTap($white, $touch, 'd7');
    blockliGoTap($white, $touch, 'e7', 10, 5);
    expect($white->evaluate(BLOCKLI_GO_INPUT)[1])->toBe('d6-d7e');
    blockliGoTap($white, $touch, 'd7e');

    foreach ($pages as $page) {
        BrowserWait::until($page, '() => Alpine.$data(document.querySelector("[data-test=board-game]")).state.status === "finished"', 5_000);
    }

    $game->refresh();
    expect($game->status)->toBe(BoardGameStatus::Finished)
        ->and($game->result)->toBe('1-0')
        ->and($game->end_reason)->toBe('territory');

    foreach (['white' => $white, 'black' => $black] as $who => $page) {
        expect($page->evaluate('() => document.querySelector("[data-test=result]")?.innerText'))->toContain($anna->displayName().' wins')->toContain('More territory')
            ->and($page->locator('[data-test=territory]')->innerText())->toBe('Closed off: White 28 · Black 21 squares')
            // Every square belongs to one side now: 28 tinted white, 21 tinted black.
            ->and($page->evaluate('() => [...document.querySelectorAll("[data-test=board] [data-zone]")].map((z) => z.dataset.zone).sort().join("")'))->toBe(str_repeat('b', 21).str_repeat('w', 28))
            // The game is over: no wall input any more.
            ->and($page->locator('[data-test=wall-input]')->count())->toBe(0);
        blockliGoClean($page, $width, $who);
    }
})->with([
    'phone 390 (touch)' => [390, 844, true],
    'desktop 1440 (mouse)' => [1440, 900, false],
]);

test('the block breaker: a tap on a side with a block shows the break, Confirm breaks it, and the breaks left count down', function (int $width, int $height, bool $touch) {
    expect(config('broadcasting.default'))->toBe('reverb', 'Run this through `composer test:browser`, which starts Reverb.');

    [$anna, $bert] = User::factory()->count(2)->create();
    // The position just before the end, with one break a side: White may open the line of blocks again.
    $game = BlockliGoOn::setUp(app(BoardGameService::class)->start('blockli-go', $anna, $bert, variant: 'breaker'), str_replace(' -', ' 11', BlockliGoOn::ALMOST_OVER));
    $path = route('board.show', $game, false);

    $white = blockliGoPage($anna, $path, $width, $height, $touch);
    $black = blockliGoPage($bert, $path, $width, $height, $touch);
    $pages = [$white, $black];
    blockliGoOpen($pages);

    expect($white->locator('[data-test=breakers]')->innerText())->toBe('Block breaker left: White 1 · Black 1');

    // d6 one step down to d5: its right side holds White's own block, dashed as one that may be broken.
    blockliGoCanMove($white);
    blockliGoTap($white, $touch, 'd6');
    blockliGoTap($white, $touch, 'd5');
    expect($white->evaluate(BLOCKLI_GO_INPUT))->toBe(['d6 d5', null, 'Tap the side of its square where the block goes, or a dashed block to break it.'])
        ->and($white->evaluate('() => document.querySelectorAll("[data-test=board] [data-break-target]").length'))->toBe(1);

    // A tap inside e5, beside the block: the break is shown (the block dimmed and dashed), nothing is sent yet.
    blockliGoTap($white, $touch, 'e5', 10, 5);
    expect($white->evaluate(BLOCKLI_GO_INPUT))->toBe(['d6 d5 d5e', 'd6-d5xe', 'This breaks the block. Tap it again or press Confirm.'])
        ->and($white->evaluate('() => document.querySelector("[data-test=board] [data-preview]")?.dataset.preview'))->toBe('break')
        ->and($game->refresh()->ply)->toBe(0);
    blockliGoButton($white, $touch, 'confirm-move');
    blockliGoPly($pages, 1);

    expect($game->refresh()->moves()->pluck('notation')->all())->toBe(['d6-d5×→'])
        ->and(explode(' ', $game->position)[4])->toBe('01');

    foreach (['white' => $white, 'black' => $black] as $who => $page) {
        // The block is gone on both boards, and the count says so.
        expect($page->evaluate('() => document.querySelector("[data-test=board] [data-point=d5e]").dataset.piece'))->toBe('')
            ->and($page->locator('[data-test=breakers]')->innerText())->toBe('Block breaker left: White 0 · Black 1');
        blockliGoClean($page, $width, $who);
    }

    // Black's side of the line is open again too: none of White's blocks is dashed for White any more (its break is spent).
    blockliGoCanMove($black);
    expect($black->evaluate('() => Alpine.$data(document.querySelector("[data-test=board-game]")).state.legal.some((o) => o.move.includes("x"))'))->toBeTrue();
})->with([
    'phone 390 (touch)' => [390, 844, true],
    'desktop 1440 (mouse)' => [1440, 900, false],
]);

test('the lobby sends the block breaker chosen with the search; the searching card names it', function (int $width, int $height, bool $touch) {
    $anna = User::factory()->create();
    $page = blockliGoPage($anna, route('board.lobby', BlockliGo::SLUG), $width, $height, $touch);
    BrowserWait::until($page, '() => !! document.querySelector("[data-test=live-variant-breaker]") && !! window.Livewire', 10_000);

    // The league's default (a draw) is chosen; a tap changes it on the page alone, nothing is sent yet.
    $checked = '() => [...document.querySelectorAll("[data-test=live-variants] [role=radio]")].filter((b) => b.getAttribute("aria-checked") === "true").map((b) => b.dataset.test)';
    expect($page->evaluate($checked))->toBe(['live-variant-random']);
    $page->locator('[data-test=live-variant-breaker]')->click();
    expect($page->evaluate($checked))->toBe(['live-variant-breaker'])
        ->and(BoardQueueEntry::query()->count())->toBe(0);

    $page->locator('[data-test=play-blitz]')->click();
    $page->locator('[data-test=find-opponent-button]')->click();
    BrowserWait::until($page, '() => !! document.querySelector("[data-test=searching-variant]")', 10_000);

    expect(BoardQueueEntry::query()->sole()->variant)->toBe('breaker')
        ->and($page->locator('[data-test=searching-variant]')->innerText())->toBe('With block breaker');

    [$scrollWidth, $clientWidth] = $page->evaluate(BrowserConsole::WIDTHS);
    expect($scrollWidth)->toBeLessThanOrEqual($clientWidth)
        ->and($page->evaluate('() => window.__errors'))->toBe([], 'console')
        ->and($page->evaluate(BrowserConsole::BAD_RESPONSES))->toBe([], 'responses');
})->with([
    'phone 390 (touch)' => [390, 844, true],
    'desktop 1440 (mouse)' => [1440, 900, false],
]);
