<?php

use App\Games\BlockliGo;
use App\Games\GameRegistry;
use App\Support\Board\BlockliGoPractice;
use App\Support\Board\BlockliGoRules;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use Tests\Support\BlockliGoOn;

/*
|--------------------------------------------------------------------------
| Blockli Go practice against bots
|--------------------------------------------------------------------------
|
| A guest finds seven lessons and three bots behind the lobby's "Learn to play", as for Blockli and Go. The game stays
| in the browser (resources/js/blockli-go/practice.js); the page only judges each move it is sent by BlockliGoRules, as
| a live game's move is judged, and stores nothing (App\Support\Board\BlockliGoPractice). Every lesson's position holds
| what its words promise. The bots and the tips are tested in node, and the engine they run on against the server's
| rules (tests/Unit/Board/BlockliGoPracticeScriptsTest.php).
|
*/

beforeEach(function () {
    BlockliGoOn::play();
});

/** The page's answer to one call, as the browser gets it. */
function blockliGoPracticeCall(string $method, mixed ...$arguments): ?array
{
    return Livewire::test('pages::board.blockli-go-practice')->call($method, ...$arguments)->effects['returns'][0] ?? null;
}

test('a guest finds the practice in the lobby and gets the lessons and the bots', function () {
    expect(route('board.blockli-go-practice', absolute: false))->toBe('/games/blockli-go/practice');

    $this->get(route('board.lobby', BlockliGo::SLUG))->assertOk()
        ->assertSee(route('board.blockli-go-practice'))->assertSee('Learn to play')->assertSee('Tutorial');

    $this->get(route('board.blockli-go-practice'))->assertOk()
        ->assertSee('Blockli Go · Practice')->assertSee('blockliGoPractice(', false)->assertSee('boardGame(boardConfig())', false)
        ->assertSee('Set up')->assertSee('The block breaker')->assertSee('Play it out')->assertSee('Hodler')->assertSee('Miner')->assertSee('Whale')
        // With or without the block breaker, before a bot game.
        ->assertSee('data-test="practice-variant"', false)->assertSee('data-test="variant-breaker"', false)
        // The game's context bar, as on its lobby and its games.
        ->assertSee('data-test="context-bar" data-game="blockli-go"', false);

    expect(fn () => blockliGoPracticeCall('config'))->toThrow(MethodNotFoundException::class);
});

test('the practice is not found while Blockli Go is off, and Blockli\'s practice is not Blockli Go\'s', function () {
    $this->get('/games/blockli-go/practice')->assertOk();

    config(['esports.board_games.games.blockli-go.enabled' => false]);
    app()->forgetInstance(GameRegistry::class);
    $this->get('/games/blockli-go/practice')->assertNotFound();
    $this->get(route('board.lobby', BlockliGo::SLUG))->assertNotFound();
});

test('the page judges a move in the position the browser holds and answers what the board needs', function () {
    $start = BlockliGoPractice::STARTS['breaker'];
    $place = blockliGoPracticeCall('play', $start, 'd4', [$start]);

    expect($place)->toMatchArray(['ok' => true, 'position' => 'b2,d4,f6 f2,b6 b - 11', 'turn' => 'b', 'outcome' => null, 'breakers' => ['w' => 1, 'b' => 1]])
        ->and($place['move'])->toBe(['move' => 'd4', 'notation' => 'd4', 'path' => ['d4']])
        ->and($place['pieces']['d4'])->toBe(['side' => 'w', 'kind' => 'pawn'])
        ->and($place['legal'])->toHaveCount(44);

    $position = 'b2,e3,c5,f6 f2,c3,e5,b6 w - -';
    $move = blockliGoPracticeCall('play', $position, 'e3-e4n', [$position]);
    expect($move)->toMatchArray(['ok' => true, 'position' => 'b2,e4,c5,f6 f2,c3,e5,b6 b e4nw -', 'breakers' => null])
        ->and($move['move'])->toBe(['move' => 'e3-e4n', 'notation' => 'e3-e4↑', 'path' => ['e3', 'e4', 'e4n']])
        ->and($move['pieces']['e4n'])->toBe(['side' => 'w', 'kind' => 'wall-h']);
});

test('the page refuses what a live game would refuse, and text that is no position', function () {
    $position = 'b2,e3,c5,f6 f2,c3,e5,b6 w - -';

    expect(blockliGoPracticeCall('play', $position, 'e3-e6n', [$position]))->toBe(['ok' => false, 'error' => 'illegal_move'])
        ->and(blockliGoPracticeCall('play', $position, 'f2-f3n', []))->toBe(['ok' => false, 'error' => 'illegal_move'])
        ->and(blockliGoPracticeCall('play', $position, ['e3n'], []))->toBe(['ok' => false, 'error' => 'illegal_move'])
        // A break without the block breaker.
        ->and(blockliGoPracticeCall('play', 'b2,e3,c5,f6 f2,c3,e5,b6 w e3nb -', 'e3xn', []))->toBe(['ok' => false, 'error' => 'illegal_move'])
        ->and(blockliGoPracticeCall('play', 'nonsense', 'e3n', []))->toBe(['ok' => false, 'error' => 'no_position'])
        ->and(blockliGoPracticeCall('play', 'b2,b2,c5,f6 f2,c3,e5,b6 w - -', 'c5n', []))->toBe(['ok' => false, 'error' => 'no_position'])
        ->and(blockliGoPracticeCall('play', $position, 'e3n', array_fill(0, BlockliGoPractice::HISTORY_LIMIT + 1, $position)))->toBe(['ok' => false, 'error' => 'no_position'])
        // Every pawn blocked off from the other side's: nothing more is played.
        ->and(blockliGoPracticeCall('play', 'a1,b2,c3,d7 e1,f2,g3,e4 b d1ew,d2ew,d3ew,d4ew,d5ew,d6eb,d7ew -', 'e1n', []))->toBe(['ok' => false, 'error' => 'game_over']);
});

test('a game ends as a live one does: once every area holds one side\'s pawns, counted by their squares', function () {
    $end = blockliGoPracticeCall('play', BlockliGoOn::ALMOST_OVER, 'd6-d7e', [BlockliGoOn::ALMOST_OVER]);

    expect($end)->toMatchArray(['ok' => true, 'outcome' => ['result' => '1-0', 'reason' => 'territory'], 'legal' => []])
        ->and(collect($end['pieces'])->filter(fn (array $piece): bool => ($piece['kind'] === 'zone' || ($piece['zone'] ?? false)) && $piece['side'] === 'w'))->toHaveCount(28);
});

test('every lesson holds what its words promise', function () {
    $rules = new BlockliGoRules;
    $lessons = collect(BlockliGoPractice::LESSONS)->keyBy('id');
    $at = fn (string $id): array => $rules->deserialize($lessons[$id]['position']);
    // The moves in a lesson's position that reach a test, sorted.
    $reaching = function (string $id, Closure $test) use ($rules, $at): array {
        $moves = array_values(array_filter($rules->legalMoves($at($id)), fn (string $move): bool => $test($rules->apply($at($id), $move), $move)));
        sort($moves);

        return $moves;
    };

    expect($lessons->keys()->all())->toBe(['place', 'move', 'close', 'shut', 'end', 'breaker', 'game']);
    foreach (BlockliGoPractice::LESSONS as $lesson) {
        // Every lesson is a position of the game, written as the rules write it, with White, the player, to move.
        expect($rules->serialize($rules->deserialize($lesson['position'])))->toBe($lesson['position'])
            ->and($rules->turn($rules->deserialize($lesson['position'])))->toBe('w')
            ->and($rules->outcome($rules->deserialize($lesson['position']), []))->toBeNull();
    }

    // Setting up: the start, every empty square a placement.
    expect($lessons['place']['position'])->toBe(BlockliGoPractice::STARTS['plain'])
        ->and($rules->legalMoves($at('place')))->toHaveCount(45);

    // Any move: the pawns are placed and nothing is closed off yet.
    expect($rules->score($at('move')))->toBe(['w' => 0, 'b' => 0])
        ->and($rules->legalMoves($at('move')))->not->toBeEmpty();

    // The corner: two moves close it, and the six squares are White's.
    expect($reaching('close', fn (array $after): bool => $rules->score($after)['w'] >= $lessons['close']['min']))->toBe(['b1-c2n', 'e3-c3s'])
        ->and($rules->score($rules->apply($at('close'), 'b1-c2n')))->toBe(['w' => 6, 'b' => 0]);

    // Black's pawn on g7 shut in alone, on one or two squares.
    expect($reaching('shut', fn (array $after): bool => $rules->score($after)['b'] > 0 && $rules->score($after)['b'] <= $lessons['shut']['max']))->toBe(['e6-f6e', 'e6-g6n']);

    // The last gap: closing it ends the game, 28 squares to 21; nothing else does.
    expect($reaching('end', fn (array $after): bool => $rules->outcome($after, []) !== null))->toBe(['c3-d4e', 'd2-d4e'])
        ->and($rules->outcome($rules->apply($at('end'), 'd2-d4e'), []))->toBe(['result' => '1-0', 'reason' => 'territory'])
        ->and($rules->score($rules->apply($at('end'), 'd2-d4e')))->toBe(['w' => 28, 'b' => 21]);

    // The block breaker: the pawn on a7 has no side free, only the two breaks beside it, and either frees it.
    expect($reaching('breaker', fn (array $after, string $move): bool => str_contains($move, 'x')))->toBe(['a7xe', 'a7xs'])
        ->and(array_values(array_filter($rules->legalMoves($at('breaker')), fn (string $move): bool => str_starts_with($move, 'a7'))))->toBe(['a7xe', 'a7xs'])
        ->and($rules->score($rules->apply($at('breaker'), 'a7xe')))->toBe(['w' => 0, 'b' => 0]);

    // The short game: still open, nothing closed off. That White wins it against the Hodler is the node test's
    // (tests/Unit/Board/BlockliGoPracticeScriptsTest.php).
    expect($rules->score($at('game')))->toBe(['w' => 0, 'b' => 0]);
});

test('every word of the practice is there in German', function () {
    $german = json_decode((string) file_get_contents(lang_path('de.json')), true, flags: JSON_THROW_ON_ERROR);
    $keys = [];

    foreach ([resource_path('views/pages/board/⚡blockli-go-practice.blade.php'), app_path('Support/Board/BlockliGoLabels.php')] as $file) {
        preg_match_all("/__\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/", (string) file_get_contents($file), $found);
        array_push($keys, ...array_map(stripslashes(...), $found[1]));
    }
    foreach (BlockliGoPractice::LESSONS as $lesson) {
        array_push($keys, $lesson['title'], $lesson['text'], $lesson['task'], $lesson['done'], $lesson['retry']);
    }

    expect(array_values(array_diff(array_unique($keys), array_keys($german))))->toBe([]);

    $this->withHeader('Accept-Language', 'de-DE,de;q=0.9')->get(route('board.blockli-go-practice'))->assertOk()
        ->assertSee('Blockli Go · Üben')->assertSee('Aufstellen')->assertSee('Der Block-Brecher')->assertSee('Wal');
});
