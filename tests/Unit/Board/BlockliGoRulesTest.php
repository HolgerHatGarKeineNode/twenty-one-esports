<?php

use App\Games\BlockliGo;
use App\Games\GameKind;
use App\Support\Board\BlockliGoRules;

/*
|--------------------------------------------------------------------------
| Blockli Go, blocks and territory on 7 x 7
|--------------------------------------------------------------------------
|
| Every rule of BlockliGoRules from a hand-made position, with the moves
| worked out by hand, then seeded random games played to their end, in the
| plain game and with the block breaker.
|
| Squares as in chess, files a-g and ranks 1-7. `d4` places a pawn,
| `c3-c5w` moves the pawn on c3 to c5 and sets a block on the west side of
| c5, `c3n` keeps the pawn on c3 and sets one on its north side, `c3-c5xw`
| breaks the block on c5's west side. Slots are named after the square
| below or left of them: `c4n` lies between c4 and c5, `b5e` between b5
| and c5.
|
*/

/**
 * A position after the setting up: four pawns a side, these blocks, and the
 * breaks each side has left (`-` in the plain game, `11` with a break each).
 *
 * @param  list<string>  $white
 * @param  list<string>  $black
 * @param  array<string, 'w'|'b'>  $walls  slot => the side that set the block
 * @param  'w'|'b'  $turn
 * @return array{pawns: array{w: list<int>, b: list<int>}, turn: 'w'|'b', walls: array<string, 'w'|'b'>, breakers: array{w: int, b: int}|null}
 */
function blockliGoPosition(array $white, array $black, array $walls = [], string $turn = 'w', string $breakers = '-'): array
{
    $entries = array_map(fn (string $slot, string $builder): string => $slot.$builder, array_keys($walls), array_values($walls));

    return (new BlockliGoRules)->deserialize(implode(',', $white).' '.implode(',', $black).' '.$turn.' '.($entries === [] ? '-' : implode(',', $entries)).' '.$breakers);
}

/**
 * The blocks of a whole line of slots, all set by one side.
 *
 * @param  list<string>  $slots
 * @return array<string, 'w'|'b'>
 */
function blockliGoBlocks(array $slots, string $builder = 'w'): array
{
    return array_fill_keys($slots, $builder);
}

/**
 * The squares the pawn on $from may end its move on, sorted as squares.
 *
 * @param  array{pawns: array{w: list<int>, b: list<int>}, turn: 'w'|'b', walls: array<string, 'w'|'b'>, breakers: array{w: int, b: int}|null}  $position
 * @return list<string>
 */
function blockliGoTargets(array $position, string $from): array
{
    $rules = new BlockliGoRules;
    $targets = [];

    foreach ($rules->legalMoves($position) as $move) {
        $path = $rules->path($move);

        if ($path[0] === $from) {
            $targets[$path[1]] = true;
        }
    }

    $targets = array_keys($targets);
    usort($targets, fn (string $a, string $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

    return $targets;
}

/**
 * The legal moves that start on $from and end on $to.
 *
 * @param  array{pawns: array{w: list<int>, b: list<int>}, turn: 'w'|'b', walls: array<string, 'w'|'b'>, breakers: array{w: int, b: int}|null}  $position
 * @return list<string>
 */
function blockliGoMovesTo(array $position, string $from, string $to): array
{
    $rules = new BlockliGoRules;

    return array_values(array_filter($rules->legalMoves($position), fn (string $move): bool => array_slice($rules->path($move), 0, 2) === [$from, $to]));
}

/* ---------- The game --------------------------------------------------------------------------------------- */

test('Blockli Go is a board game in blitz, rapid with team matches over 2 or 3 boards and one move a day, two legs a pairing', function () {
    $game = new BlockliGo;
    $rapid = $game->mode('rapid');
    $daily = $game->mode('correspondence');

    expect($game->slug())->toBe('blockli-go')
        ->and($game->name())->toBe('Blockli Go')
        ->and($game->kind())->toBe(GameKind::Board)
        ->and($game->rules())->toBeInstanceOf(BlockliGoRules::class)
        ->and($game->playsTwoLegs())->toBeTrue()
        ->and(array_keys($game->modes()))->toBe(['blitz', 'rapid', 'correspondence'])
        ->and($game->mode('blitz')?->timeControl)->toBe('300+3')
        ->and($rapid?->timeControl)->toBe('600+5')
        ->and($rapid?->boards)->toBe([2, 3])
        ->and($daily?->timeControl)->toBe('1/86400')
        ->and($daily?->boards)->toBe([])
        ->and($daily?->allowsDraws)->toBeTrue()
        ->and($game->validateResult($daily, ['result' => '1/2-1/2']))->toBe([])
        ->and($game->validateResult($daily, ['result' => '28-21']))->toBe(['result'])
        // A team match reports one result per board, as Blockli's.
        ->and($game->validateResult($rapid, ['format' => 'team', 'boards' => ['1-0', '0-1', '1/2-1/2']]))->toBe([])
        ->and($game->validateResult($rapid, ['format' => 'team', 'boards' => ['1-0']]))->toBe(['boards_not_allowed'])
        ->and($game->validateResult($rapid, ['format' => 'solo', 'result' => '0-1']))->toBe([]);

    // Its cover, in both widths and both formats, like the other games.
    $cover = $game->assets()->cover;

    expect($cover?->name)->toBe('blockli-go');

    foreach ($cover?->widths ?? [] as $width) {
        foreach (['webp', 'jpg'] as $format) {
            expect(__DIR__.'/../../../public/'.$cover?->path($width, $format))->toBeFile();
        }
    }
});

/* ---------- Setting up ------------------------------------------------------------------------------------ */

test('White starts on b2 and f6, Black on f2 and b6, no block, White to place', function () {
    $rules = new BlockliGoRules;
    $start = $rules->start();

    expect($rules->serialize($start))->toBe('b2,f6 f2,b6 w - -')
        ->and($rules->turn($start))->toBe('w')
        ->and($rules->outcome($start, [$rules->serialize($start)]))->toBeNull()
        ->and($rules->score($start))->toBe(['w' => 0, 'b' => 0]);
});

test('the sides take turns placing two more pawns on any empty square, then White moves first', function () {
    $rules = new BlockliGoRules;
    $position = $rules->start();

    expect($rules->legalMoves($position))->toHaveCount(45)
        ->and($rules->legalMoves($position))->not->toContain('b2', 'f2')
        ->and($rules->legalMoves($position))->toContain('a1', 'd4', 'g7');

    foreach (['d4' => 'b', 'd3' => 'w', 'c5' => 'b', 'e5' => 'w'] as $square => $next) {
        $position = $rules->apply($position, $square);

        expect($rules->turn($position))->toBe($next)
            ->and($position['walls'])->toBe([]);
    }

    expect($rules->serialize($position))->toBe('b2,d4,c5,f6 f2,d3,e5,b6 w - -')
        // Every move is a pawn of White's now, each with a block.
        ->and(array_values(array_unique(array_map(fn (string $move): string => $rules->path($move)[0], $rules->legalMoves($position)))))
        ->toEqualCanonicalizing(['b2', 'd4', 'c5', 'f6']);
});

/* ---------- Moving and building ----------------------------------------------------------------------------- */

test('a pawn stays or goes one or two steps up, down, left or right, and may turn after the first', function () {
    $position = blockliGoPosition(['d4', 'a1', 'b1', 'c1'], ['e7', 'f7', 'g7', 'g6']);

    expect(blockliGoTargets($position, 'd4'))->toBe(['d2', 'c3', 'd3', 'e3', 'b4', 'c4', 'd4', 'e4', 'f4', 'c5', 'd5', 'e5', 'd6'])
        // Free in the middle of the board: every target has four sides to build on.
        ->and(count(array_filter((new BlockliGoRules)->legalMoves($position), fn (string $move): bool => str_starts_with($move, 'd4'))))->toBe(13 * 4);
});

test('a block stops a step, and a pawn walks around it only within its two steps', function () {
    $position = blockliGoPosition(['d4', 'a1', 'b1', 'c1'], ['e7', 'f7', 'g7', 'g6'], ['d4n' => 'b']);

    // d5 lies behind the wall, d6 behind d5; c5 and e5 are reached round the side.
    expect(blockliGoTargets($position, 'd4'))->toBe(['d2', 'c3', 'd3', 'e3', 'b4', 'c4', 'd4', 'e4', 'f4', 'c5', 'e5'])
        // And no second block on the side that has one.
        ->and(blockliGoMovesTo($position, 'd4', 'd4'))->toBe(['d4e', 'd4s', 'd4w']);
});

test('no pawn steps onto or over another pawn, of either side', function () {
    $position = blockliGoPosition(['d4', 'c4', 'b1', 'c1'], ['d3', 'f7', 'g7', 'g6']);

    // c4 is White's own, d3 Black's: neither is a target, nor what lies only beyond them (d2, c3, b4).
    expect(blockliGoTargets($position, 'd4'))->toBe(['e3', 'd4', 'e4', 'f4', 'c5', 'd5', 'e5', 'd6']);
});

test('a block goes only on a side of the square the pawn ends on, never on the edge of the board', function () {
    $position = blockliGoPosition(['a1', 'g7', 'd4', 'c2'], ['e7', 'f7', 'g6', 'e1']);

    expect(blockliGoMovesTo($position, 'a1', 'a1'))->toBe(['a1n', 'a1e'])
        ->and(blockliGoMovesTo($position, 'g7', 'g7'))->toBe(['g7s', 'g7w'])
        ->and(blockliGoMovesTo($position, 'a1', 'a3'))->toBe(['a1-a3n', 'a1-a3e', 'a1-a3s']);
});

test('a move puts the pawn on its target and the block in its slot, set by the mover', function () {
    $rules = new BlockliGoRules;
    $position = blockliGoPosition(['b2', 'd4', 'c5', 'f6'], ['f2', 'd3', 'e5', 'b6']);

    $after = $rules->apply($position, 'c5-c7e');

    expect($rules->serialize($after))->toBe('b2,d4,f6,c7 f2,d3,e5,b6 b c7ew -')
        ->and($rules->serialize($rules->apply($after, 'd3s')))->toBe('b2,d4,f6,c7 f2,d3,e5,b6 w c7ew,d2nb -');
});

/* ---------- The end ---------------------------------------------------------------------------------------- */

test('the game ends as soon as no area holds pawns of both sides, and more squares win', function () {
    $rules = new BlockliGoRules;
    // A row of blocks between files d and e from rank 1 up to rank 6: the two halves still meet at d7 and e7.
    $position = blockliGoPosition(['a1', 'b2', 'c3', 'd6'], ['e1', 'f2', 'g3', 'e4'], blockliGoBlocks(['d1e', 'd2e', 'd3e', 'd4e', 'd5e', 'd6e']));

    expect($rules->outcome($position, []))->toBeNull()
        ->and($rules->separated($position))->toBeFalse()
        ->and($rules->score($position))->toBe(['w' => 0, 'b' => 0]);

    $over = $rules->apply($position, 'd6-d7e');

    // 28 squares on files a-d for White, 21 on e-g for Black.
    expect($rules->separated($over))->toBeTrue()
        ->and($rules->score($over))->toBe(['w' => 28, 'b' => 21])
        ->and($rules->outcome($over, []))->toBe(['result' => '1-0', 'reason' => 'territory'])
        ->and($rules->legalMoves($over))->toBe([]);
});

test('an area without a pawn scores for nobody', function () {
    $rules = new BlockliGoRules;
    // The same split, and g7 blocked off on its own with no pawn in it.
    $walls = blockliGoBlocks(['d1e', 'd2e', 'd3e', 'd4e', 'd5e', 'd6e', 'd7e', 'f7e', 'g6n']);
    $position = blockliGoPosition(['a1', 'b2', 'c3', 'd6'], ['e1', 'f2', 'g3', 'e4'], $walls);

    expect($rules->score($position))->toBe(['w' => 28, 'b' => 20])
        ->and($rules->outcome($position, []))->toBe(['result' => '1-0', 'reason' => 'territory']);
});

test('with equal squares the larger single area wins, and with that equal too the game is drawn', function () {
    $rules = new BlockliGoRules;
    // Rank 4 blocked off from both sides and empty: 21 squares below for White, 21 above for Black.
    $rows = ['a3n', 'b3n', 'c3n', 'd3n', 'e3n', 'f3n', 'g3n', 'a4n', 'b4n', 'c4n', 'd4n', 'e4n', 'f4n', 'g4n'];
    $even = blockliGoPosition(['a1', 'b2', 'e1', 'g3'], ['a7', 'c6', 'e5', 'g7'], blockliGoBlocks($rows));

    expect($rules->score($even))->toBe(['w' => 21, 'b' => 21])
        ->and($rules->outcome($even, []))->toBe(['result' => '1/2-1/2', 'reason' => 'equal_territory']);

    // White's 21 squares split into 9 and 12: still 21 each, but Black's 21 are one area.
    $split = blockliGoPosition(['a1', 'b2', 'e1', 'g3'], ['a7', 'c6', 'e5', 'g7'], blockliGoBlocks([...$rows, 'c1e', 'c2e', 'c3e']));

    expect($rules->score($split))->toBe(['w' => 21, 'b' => 21])
        ->and($rules->outcome($split, []))->toBe(['result' => '0-1', 'reason' => 'largest_area']);
});

test('no game ends while the sides still place their pawns', function () {
    $rules = new BlockliGoRules;
    $position = $rules->apply($rules->start(), 'd4');

    expect($rules->outcome($position, []))->toBeNull()
        ->and($rules->legalMoves($position))->toHaveCount(44);
});

test('every end reason has a label', function () {
    expect(array_keys((new BlockliGoRules)->reasons()))->toBe(['territory', 'largest_area', 'equal_territory']);
});

test('seeded random plain games never get stuck, set one block a move and always end', function (int $seed) {
    $rules = new BlockliGoRules;
    $position = $rules->start();
    mt_srand($seed);

    for ($ply = 1; ; $ply++) {
        $moves = $rules->legalMoves($position);

        expect($moves)->not->toBe([]);

        $walls = count($position['walls']);
        $position = $rules->apply($position, $moves[mt_rand(0, count($moves) - 1)]);
        $text = $rules->serialize($position);

        // Setting up sets nothing, every move after it one block.
        expect(count($position['walls']))->toBe($ply <= 4 ? 0 : $walls + 1)
            ->and($rules->serialize($rules->deserialize($text)))->toBe($text);

        if ($rules->outcome($position, []) !== null) {
            break;
        }
    }

    $score = $rules->score($position);

    expect($ply)->toBeLessThanOrEqual(4 + BlockliGoRules::SLOTS)
        ->and($rules->legalMoves($position))->toBe([])
        ->and($score['w'] + $score['b'])->toBeLessThanOrEqual(49);
})->with([1, 2, 3, 21, 2140]);

/* ---------- Positions as text ----------------------------------------------------------------------------- */

test('a position survives serialize and deserialize, pawns by square and blocks sorted with their builder', function () {
    $rules = new BlockliGoRules;
    $position = $rules->start();

    foreach (['d4', 'd3', 'c5', 'e5', 'c5-c7e', 'd3s', 'f6-g6s'] as $move) {
        $position = $rules->apply($position, $move);
    }

    $text = $rules->serialize($position);

    expect($text)->toBe('b2,d4,g6,c7 f2,d3,e5,b6 b c7ew,d2nb,g5nw -')
        ->and($rules->serialize($rules->deserialize($text)))->toBe($text);
});

test('deserialize refuses text that is no Blockli Go position', function (string $text) {
    (new BlockliGoRules)->deserialize($text);
})->throws(InvalidArgumentException::class)->with([
    'garbage' => ['b2 f2'],
    'no such square' => ['h1,b2 f2,b6 w - -'],
    'no such side' => ['b2,f6 f2,b6 x - -'],
    'no breakers field' => ['b2,f6 f2,b6 w -'],
    'two breaks a side' => ['a1,b1,c1,d1 a7,b7,c7,d7 w - 21'],
    'a break used while placing' => ['b2,f6 f2,b6 w - 01'],
    'one pawn twice' => ['b2,b2 f2,b6 w - -'],
    'two pawns on one square' => ['b2,f6 b2,b6 w - -'],
    'too few pawns' => ['b2 f2,b6 b - -'],
    'five pawns' => ['a1,b1,c1,d1,e1 a7,b7,c7,d7 w - -'],
    'Black ahead in placing' => ['b2,f6 f2,b6,d4 w - -'],
    'Black to place when White is' => ['b2,f6 f2,b6 b - -'],
    'a block while placing' => ['b2,f6 f2,b6 w d4nw -'],
    'a block on the top edge' => ['a1,b1,c1,d1 a7,b7,c7,d7 w g7nw -'],
    'a block on the right edge' => ['a1,b1,c1,d1 a7,b7,c7,d7 w g1ew -'],
    'the same block twice' => ['a1,b1,c1,d1 a7,b7,c7,d7 w d4nw,d4nb -'],
]);

/* ---------- Moves, clicks and the board drawing ----------------------------------------------------------- */

test('apply refuses what is no move of this game, or of this phase', function (string $position, string $move) {
    $rules = new BlockliGoRules;
    $rules->apply($rules->deserialize($position), $move);
})->throws(InvalidArgumentException::class)->with([
    'garbage' => ['b2,f6 f2,b6 w - -', 'b2b3'],
    'a move while placing' => ['b2,f6 f2,b6 w - -', 'b2-b3n'],
    'a placement after it' => ['a1,b1,c1,d1 a7,b7,c7,d7 w - -', 'd4'],
    'a pawn that is not there' => ['a1,b1,c1,d1 a7,b7,c7,d7 w - -', 'e1-e2n'],
    'the other side\'s pawn' => ['a1,b1,c1,d1 a7,b7,c7,d7 w - -', 'a7s'],
    'a block on the edge' => ['a1,b1,c1,d1 a7,b7,c7,d7 w - -', 'a1w'],
]);

test('a placement is clicked as its square, a move as start, target and block slot', function () {
    $rules = new BlockliGoRules;

    expect($rules->path('d4'))->toBe(['d4'])
        ->and($rules->path('c3n'))->toBe(['c3', 'c3', 'c3n'])
        ->and($rules->path('c3-c5n'))->toBe(['c3', 'c5', 'c5n'])
        ->and($rules->path('c3-c5e'))->toBe(['c3', 'c5', 'c5e'])
        ->and($rules->path('c3-c5s'))->toBe(['c3', 'c5', 'c4n'])
        ->and($rules->path('c3-c5w'))->toBe(['c3', 'c5', 'b5e'])
        ->and($rules->path('a1w'))->toBe([])
        ->and($rules->path('g7n'))->toBe([])
        ->and($rules->path('h1'))->toBe([]);
});

test('the notation writes the block\'s side as an arrow, as White sees the board', function () {
    $rules = new BlockliGoRules;
    $position = blockliGoPosition(['c3', 'a1', 'b1', 'c1'], ['e7', 'f7', 'g7', 'g6']);

    expect($rules->notation($rules->start(), 'd4'))->toBe('d4')
        ->and($rules->notation($position, 'c3-c5w'))->toBe('c3-c5←')
        ->and($rules->notation($position, 'c3-d4e'))->toBe('c3-d4→')
        ->and($rules->notation($position, 'c3n'))->toBe('c3↑')
        ->and($rules->notation($position, 'c3s'))->toBe('c3↓');
});

test('the view shows the 49 squares and the 84 slots, blocks, pawns and closed-off territory, and asks for the block input', function () {
    $rules = new BlockliGoRules;
    $walls = [...blockliGoBlocks(['d1e', 'd2e', 'd3e', 'd4e', 'd5e', 'd6e']), 'f7e' => 'b', 'g6n' => 'b'];
    $position = blockliGoPosition(['a1', 'b2', 'c3', 'd6'], ['e1', 'f2', 'g3', 'e4'], $walls);
    $view = $rules->view($position);
    $ids = array_column($view['points'], 'id');
    $at = array_column($view['points'], null, 'id');

    expect($view['width'])->toBe(656)
        ->and($view['height'])->toBe(656)
        ->and($view['input'])->toBe('walls')
        ->and($view['radius'])->toBe(30)
        ->and($view['breakers'])->toBeNull()
        ->and($view['lines'])->toBe([])
        ->and($view['cells'])->toHaveCount(49)
        ->and($view['cells'][0])->toBe(['x' => 0, 'y' => 576, 'size' => 80])
        ->and($view['points'])->toHaveCount(49 + BlockliGoRules::SLOTS)
        ->and(array_unique($ids))->toHaveCount(133)
        // a1 bottom left, g7 top right, the slots in the middle of the grooves.
        ->and($at['a1'])->toBe(['id' => 'a1', 'x' => 40, 'y' => 616])
        ->and($at['g7'])->toBe(['id' => 'g7', 'x' => 616, 'y' => 40])
        ->and($at['a1n'])->toBe(['id' => 'a1n', 'x' => 40, 'y' => 568])
        ->and($at['a1e'])->toBe(['id' => 'a1e', 'x' => 88, 'y' => 616]);

    $pieces = $view['pieces'];

    // The halves still meet at d7 and e7, but g7 is blocked off and empty: no territory yet, no tint.
    expect($pieces['a1'])->toBe(['side' => 'w', 'kind' => 'pawn'])
        ->and($pieces['e4'])->toBe(['side' => 'b', 'kind' => 'pawn'])
        ->and($pieces['d1e'])->toBe(['side' => 'w', 'kind' => 'wall-v'])
        ->and($pieces['g6n'])->toBe(['side' => 'b', 'kind' => 'wall-h'])
        ->and($pieces)->toHaveCount(8 + 8);

    // Closing the gap tints White's 28 squares and Black's 20; the pawns in them carry the tint too.
    $closed = $rules->view($rules->apply($position, 'd6-d7e'))['pieces'];
    $zones = fn (string $side): int => count(array_filter($closed, fn (array $piece): bool => $piece['side'] === $side && ($piece['kind'] === 'zone' || ($piece['zone'] ?? false))));

    expect($closed['d7'])->toBe(['side' => 'w', 'kind' => 'pawn', 'zone' => true])
        ->and($closed['a7'])->toBe(['side' => 'w', 'kind' => 'zone'])
        ->and($closed['g1'])->toBe(['side' => 'b', 'kind' => 'zone'])
        ->and($closed)->not->toHaveKey('g7')
        ->and($zones('w'))->toBe(28)
        ->and($zones('b'))->toBe(20);

    // Every move's path is its start square, its target square and one of the slots; no two are the same.
    $squares = array_slice($ids, 0, 49);
    $paths = array_map($rules->path(...), $rules->legalMoves($position));

    foreach ($paths as $path) {
        expect($path)->toHaveCount(3)
            ->and(in_array($path[0], $squares, true) && in_array($path[1], $squares, true))->toBeTrue()
            ->and(in_array($path[2], array_slice($ids, 49), true))->toBeTrue();
    }

    expect(array_unique(array_map(fn (array $path): string => implode(' ', $path), $paths)))->toHaveCount(count($paths));
});

/* ---------- The block breaker ---------------------------------------------------------------------------- */

test('the game is played plain or with the block breaker: one break a side, kept in the position, the plain game the picture', function () {
    $rules = new BlockliGoRules;

    expect($rules->variants())->toBe(['plain' => 'Without block breaker', 'breaker' => 'With block breaker'])
        ->and($rules->serialize($rules->start()))->toBe('b2,f6 f2,b6 w - -')
        ->and($rules->serialize($rules->startIn('plain')))->toBe('b2,f6 f2,b6 w - -')
        ->and($rules->serialize($rules->startIn('breaker')))->toBe('b2,f6 f2,b6 w - 11')
        ->and($rules->variantOf($rules->startIn('plain')))->toBe('plain')
        ->and($rules->variantOf($rules->startIn('breaker')))->toBe('breaker')
        // Both breaks used: still the variant with the block breaker.
        ->and($rules->variantOf(blockliGoPosition(['a1', 'b1', 'c1', 'd1'], ['a7', 'b7', 'c7', 'd7'], breakers: '00')))->toBe('breaker')
        ->and($rules->view($rules->startIn('breaker'))['breakers'])->toBe(['w' => 1, 'b' => 1]);
});

test('startIn refuses a variant the game does not have', function () {
    (new BlockliGoRules)->startIn('random');
})->throws(InvalidArgumentException::class);

test('with a break left, a side with a block on the square the pawn ends on may break it instead of setting one', function () {
    $rules = new BlockliGoRules;
    // White's block north of d4, Black's east of d4; White to move with its break.
    $position = blockliGoPosition(['d4', 'a1', 'b1', 'c1'], ['e7', 'f7', 'g7', 'g6'], ['d4n' => 'w', 'd4e' => 'b'], breakers: '11');

    // Staying on d4: set on the two open sides, or break either block, its own or Black's.
    expect(blockliGoMovesTo($position, 'd4', 'd4'))->toBe(['d4xn', 'd4xe', 'd4s', 'd4w'])
        ->and($rules->path('d4xn'))->toBe(['d4', 'd4', 'd4n'])
        ->and($rules->path('d4-c4xe'))->toBe(['d4', 'c4', 'c4e'])
        ->and($rules->notation($position, 'd4xe'))->toBe('d4×→')
        ->and($rules->notation($position, 'd4-d3xn'))->toBe('d4-d3×↑');

    // The break takes the block away and uses White's break; Black still has its own.
    $after = $rules->apply($position, 'd4xe');

    expect($rules->serialize($after))->toBe('a1,b1,c1,d4 g6,e7,f7,g7 b d4nw 01')
        ->and($after['walls'])->toBe(['d4n' => 'w']);

    // White has none left: a block on its pawn's square is no longer a move for White, only a side to stop at.
    $black = $rules->apply($after, 'e7s');

    expect(blockliGoMovesTo($black, 'd4', 'd4'))->toBe(['d4e', 'd4s', 'd4w']);
});

test('in the plain game there is no break, and apply refuses one', function () {
    $rules = new BlockliGoRules;
    $position = blockliGoPosition(['d4', 'a1', 'b1', 'c1'], ['e7', 'f7', 'g7', 'g6'], ['d4n' => 'w']);

    expect(array_filter($rules->legalMoves($position), fn (string $move): bool => str_contains($move, 'x')))->toBe([]);

    $rules->apply($position, 'd4xn');
})->throws(InvalidArgumentException::class);

test('apply refuses a break of an open side, and one without a break left', function (string $breakers, string $move) {
    $rules = new BlockliGoRules;
    $rules->apply(blockliGoPosition(['d4', 'a1', 'b1', 'c1'], ['e7', 'f7', 'g7', 'g6'], ['d4n' => 'w'], breakers: $breakers), $move);
})->throws(InvalidArgumentException::class)->with([
    'an open side' => ['11', 'd4xs'],
    'no break left' => ['01', 'd4xn'],
]);

test('a break joins areas and never ends a game, so a side can open an area the other side was about to close', function () {
    $rules = new BlockliGoRules;
    // Blocks between files d and e on ranks 1 to 6, and d7 east too: separated but for the break that opens d1e again.
    $blocks = blockliGoBlocks(['d1e', 'd2e', 'd3e', 'd4e', 'd5e', 'd6e']);
    $position = blockliGoPosition(['a1', 'b2', 'c3', 'd6'], ['e1', 'f2', 'g3', 'e4'], $blocks, 'b', '11');

    // Black breaks d1e from e1 (staying, the block on e1's west side): the halves are joined on rank 1 too.
    $after = $rules->apply($position, 'e1xw');

    expect($rules->outcome($after, []))->toBeNull()
        ->and($rules->separated($after))->toBeFalse()
        ->and($after['walls'])->not->toHaveKey('d1e');
});

test('seeded random games with the block breaker never get stuck, break at most once a side and always end', function (int $seed) {
    $rules = new BlockliGoRules;
    $position = $rules->startIn('breaker');
    $breaks = 0;
    mt_srand($seed);

    for ($ply = 1; ; $ply++) {
        $moves = $rules->legalMoves($position);

        expect($moves)->not->toBe([]);

        $move = $moves[mt_rand(0, count($moves) - 1)];
        $before = count($position['walls']);
        $position = $rules->apply($position, $move);
        $breaks += str_contains($move, 'x') ? 1 : 0;
        $text = $rules->serialize($position);

        expect(count($position['walls']))->toBe($ply <= 4 ? 0 : $before + (str_contains($move, 'x') ? -1 : 1))
            ->and($rules->serialize($rules->deserialize($text)))->toBe($text);

        if ($rules->outcome($position, []) !== null) {
            break;
        }
    }

    expect($breaks)->toBeLessThanOrEqual(2)
        ->and($ply)->toBeLessThanOrEqual(4 + BlockliGoRules::SLOTS + 4)
        ->and($rules->variantOf($position))->toBe('breaker')
        ->and($rules->legalMoves($position))->toBe([]);
})->with([1, 2, 3, 21, 2140]);
