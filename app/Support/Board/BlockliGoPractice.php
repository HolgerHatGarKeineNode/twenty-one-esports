<?php

namespace App\Support\Board;

/**
 * Blockli Go practice against bots, as Blockli's and Go's: the lessons, the bots, and the rules a game the browser keeps
 * is judged by (pages/board/⚡blockli-go-practice, resources/js/blockli-go/practice.js), with the block breaker's
 * breaks left as its standing (the board counts the squares closed off from the pieces). The judging itself is
 * BoardPractice's. The bots and the tips run in the browser (resources/js/blockli-go); the server only judges.
 *
 * @phpstan-import-type Position from BlockliGoRules
 *
 * @extends BoardPractice<Position>
 *
 * @phpstan-type Lesson array{id: string, position: string, goal: 'placed'|'move'|'territory'|'shut'|'win'|'break', min?: int, max?: int, reply: 'hodler'|null, title: string, text: string, task: string, done: string, retry: string}
 */
final class BlockliGoPractice extends BoardPractice
{
    /** The most positions a page may send: a game has at most 8 placements, 84 blocks and two breaks. */
    public const HISTORY_LIMIT = 100;

    /** The longest text a position can take (eight pawns, the side, 84 blocks with their builder, the breaks). */
    private const POSITION_LENGTH = 480;

    /** The bots, weakest first; their play is resources/js/blockli-go/bots.js. */
    public const BOTS = ['hodler', 'miner', 'whale'];

    /** The start of a bot game in each variant (BlockliGoRules::VARIANTS). */
    public const STARTS = ['plain' => 'b2,f6 f2,b6 w - -', 'breaker' => 'b2,f6 f2,b6 w - 11'];

    /**
     * The lessons, in order. Each is a position (BlockliGoRules' text) with the player as White to move, what the player
     * has to do there (`goal`: place both pawns; make any move; close off at least `min` squares for White; shut a Black
     * pawn alone in an area of at most `max` squares; break a block; `win` the game), who answers the player's moves
     * (`reply`: the Hodler, or nobody, so the lesson ends with the one move), and its words.
     * tests/Feature/BlockliGoPracticeTest.php holds every lesson to its goal.
     *
     * @var list<Lesson>
     */
    public const LESSONS = [
        [
            'id' => 'place', 'position' => 'b2,f6 f2,b6 w - -', 'goal' => 'placed', 'reply' => 'hodler',
            'title' => 'Set up',
            'text' => 'You play White. Each side starts with two pawns and places two more, in turn, on any empty square. Pawns spread out claim more of the board than pawns side by side.',
            'task' => 'Tap two empty squares to place your two pawns.',
            'done' => 'All set: now every move is a pawn and a block.',
            'retry' => 'Tap an empty square to place a pawn.',
        ],
        [
            'id' => 'move', 'position' => 'b2,e3,c5,f6 f2,c3,e5,b6 w - -', 'goal' => 'move', 'reply' => null,
            'title' => 'Move, then set a block',
            'text' => 'Every move is two things. One of your pawns goes up to two steps, up, down, left or right, or stays where it is. Then it sets a block on one side of the square it stands on. Pawns never pass through blocks or other pawns.',
            'task' => 'Tap a pawn, tap where it goes, tap a side for the block.',
            'done' => 'That is every move of the game: up to two steps, then one block beside the pawn.',
            'retry' => 'Tap a pawn, where it goes, and a side for the block.',
        ],
        [
            'id' => 'close', 'position' => 'b1,e3,d5,g6 f2,g3,e5,c6 w a2nw,b2nw,c1eb,c2ew -', 'goal' => 'territory', 'min' => 6, 'reply' => null,
            'title' => 'Close off an area',
            'text' => 'The blocks split the board into areas. An area that holds only your pawns is yours: its squares count for you at the end. Your pawn on b1 stands in a corner with one gap left.',
            'task' => 'Close the gap: shut your corner off with one block.',
            'done' => 'Six squares are yours: the board tints them in your colour.',
            'retry' => 'The corner still has a gap. Find the one side where a block closes it.',
        ],
        [
            'id' => 'shut', 'position' => 'b2,d3,c5,e6 e2,f3,b6,g7 w f7eb,g5nw -', 'goal' => 'shut', 'max' => 3, 'reply' => null,
            'title' => 'Shut a pawn in',
            'text' => 'A pawn shut in a small area keeps its few squares, but it can claim nothing more of the open board. Black\'s pawn on g7 has one way out left.',
            'task' => 'Shut Black\'s pawn on g7 in with one block.',
            'done' => 'Shut in: from now on three of Black\'s pawns fight for the open board, against all four of yours.',
            'retry' => 'Black\'s pawn on g7 still has its way out. Close the gap beside it.',
        ],
        [
            'id' => 'end', 'position' => 'a1,d2,c3,b6 f2,g4,e6,f6 w d1ew,d2eb,d3ew,d5eb,d6ew,d7eb -', 'goal' => 'win', 'reply' => null,
            'title' => 'The end and the count',
            'text' => 'The game ends as soon as no area holds pawns of both sides. Then each side counts the squares of the areas that hold only its pawns, and more squares win. With equal squares, the larger single area wins. The wall down the middle has one gap left.',
            'task' => 'End the game with more squares than Black.',
            'done' => 'Over: 28 squares against 21. The side that closes the last gap often decides the count.',
            'retry' => 'The gap in the wall is still open, so the game goes on. Close it.',
        ],
        [
            'id' => 'breaker', 'position' => 'f2,c3,d5,a7 g2,e4,b5,f6 w a6nb,a7eb 11', 'goal' => 'break', 'reply' => null,
            'title' => 'The block breaker',
            'text' => 'In a game with the block breaker each side may, once in the game, break a block instead of setting one: a block on a side of the square its pawn stands on after its steps, its own or the other side\'s. Your pawn on a7 is shut in on one square.',
            'task' => 'Break a block beside your pawn on a7 and set it free.',
            'done' => 'Free again. A break only joins areas, so it never ends a game. Keep it for a moment like this one.',
            'retry' => 'That set a block. Tap your pawn on a7 twice, then one of the dashed blocks beside it.',
        ],
        [
            'id' => 'game', 'position' => 'b2,f4,a6,d6 f2,b3,f5,b6 w a6ew,b3nb,b5nw,c1eb,c2eb,c5eb,c6ew,e5nw,f1nb,f3ew,f4nw,f5nb -', 'goal' => 'win', 'reply' => 'hodler',
            'title' => 'Play it out',
            'text' => 'A few blocks are set, and most of the board is still open. The Hodler answers your moves: he takes whatever looks biggest right now. Close off your areas, keep his pawns out of the open space, and count before you close the last gap.',
            'task' => 'Win the game against the Hodler.',
            'done' => 'Won! That is the whole game. Now try the bots, with or without the block breaker.',
            'retry' => 'The Hodler counted more squares. Start again: close off your areas before he cuts into them.',
        ],
    ];

    private BlockliGoRules $rules;

    public function __construct()
    {
        parent::__construct(self::POSITION_LENGTH, self::HISTORY_LIMIT);

        $this->rules = new BlockliGoRules;
    }

    public function rules(): BlockliGoRules
    {
        return $this->rules;
    }

    /** @return array{breakers: array{w: int, b: int}|null} */
    protected function standing(mixed $position): array
    {
        return ['breakers' => $position['breakers']];
    }
}
