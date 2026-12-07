<?php

namespace App\Support\Board;

use InvalidArgumentException;

/**
 * Blockli Go, blocks and territory on 7 x 7, for the board game core. Plain
 * PHP, no framework. The league's own game, named after Blockli (its blocks)
 * and Go (its territory): a pawn moves, then sets a block beside itself,
 * until every pawn is blocked off from the other side's.
 *
 * The board: 49 squares named as in chess, files a-g and ranks 1-7. White
 * (₿) starts with pawns on b2 and f6, Black (⚡) on f2 and b6. White moves
 * first. Each side has four pawns.
 *
 * The rules:
 * - Setting up: the sides take turns placing their two other pawns on any
 *   empty square (White, Black, White, Black).
 * - Then every move is one pawn moving and one block: a pawn of the side to
 *   move goes zero, one or two steps up, down, left or right (it may turn
 *   after the first), never onto or over a pawn and never through a block.
 *   Then a block is set on one side of the square the pawn stands on: a
 *   side with no block yet and not the edge of the board.
 * - The block breaker (the variant `breaker`, chosen before the game or
 *   drawn): each side may once in the game break a block instead of setting
 *   one, a block on one side of the square its pawn stands on after moving,
 *   its own or the other side's. In the plain game (`plain`) blocks stay.
 * - An area is a set of squares connected without crossing a block. The
 *   game ends as soon as no area holds pawns of both sides.
 * - Each side scores the squares of the areas that hold only its pawns; an
 *   area without a pawn scores for nobody. More squares win. With equal
 *   squares the side with the larger single area wins; if that is equal
 *   too, the game is drawn.
 * - There is no pass and none is needed: a pawn in an area of two or more
 *   squares has an open side on its own square, so it can stay and set a
 *   block there, and while the game runs the side to move has a pawn in an
 *   area with the other side's pawns. Every move but at most two breaks sets
 *   a block, and the 84 places between the squares run out, so every game
 *   ends. A break only joins areas, so it never ends a game.
 *
 * Moves: `d4` places a pawn on d4; `c3-c5w` moves the pawn on c3 to c5 and
 * sets the block on the west side of c5; `c3n` keeps the pawn on c3 and sets
 * the block on the north side of c3 (north is towards rank 7); `c3-c5xw`
 * and `c3xn` break the block there instead. The notation writes the side as
 * an arrow as White sees the board and a break with `×`: `c3-c5←`, `c3↑`,
 * `c3-c5×←`.
 *
 * The board plays Blockli Go with its block input (`input` = `walls` in the
 * view): tap a pawn, tap where it goes (its own square to stay), tap the side
 * for the block (a side with a block breaks it), then confirm. So the path
 * of a placement is its square, the path of a move its start, its target
 * (the start again for a pawn that stays) and the block's slot. Slots are
 * named after the square below or left of them: `c4n` is the place between
 * c4 and c5, `b5e` the one between b5 and c5.
 *
 * The drawing (view): the 49 squares as cells with a point each, then the 84
 * slots in the grooves between them. Pieces: `pawn` on a square; a block on
 * its slot as `wall-h` or `wall-v` in the colour of the side that set it;
 * an empty square of an area that holds only one side's pawns as `zone` of
 * that side, and a pawn in such an area with `zone` set, so the board tints
 * the territory each side has closed off. `breakers` says how many breaks
 * each side has left, null in the plain game.
 *
 * The position is `white black turn blocks breakers`: the squares of each
 * side's pawns (comma list, by square), the side to move, the blocks (`-`,
 * or a sorted comma list of slot and builder such as `c4nw,d5eb`) and the
 * breaks each side has left (`-` in the plain game, else White's and
 * Black's as two digits, `11` at the start).
 *
 * @phpstan-type Side 'w'|'b'
 * @phpstan-type Position array{pawns: array{w: list<int>, b: list<int>}, turn: 'w'|'b', walls: array<string, 'w'|'b'>, breakers: array{w: int, b: int}|null}
 *
 * @implements BoardRules<Position>
 * @implements VariantGame<Position>
 */
final class BlockliGoRules implements BoardRules, VariantGame
{
    /** Squares along one edge of the board. */
    public const SIZE = 7;

    /** The pawns of each side once both have placed theirs. */
    public const PAWNS = 4;

    /** The farthest a pawn goes in one move. */
    public const STEPS = 2;

    /** The pawns each side starts with; the rest it places itself. */
    public const START = ['w' => ['b2', 'f6'], 'b' => ['f2', 'b6']];

    /** The breaks each side has in the variant with the block breaker. */
    public const BREAKERS = 1;

    /** The variants, the plain game first. */
    public const VARIANTS = ['plain' => 'Without block breaker', 'breaker' => 'With block breaker'];

    /** The blocks that fit between the squares: 7 x 6 across and 6 x 7 along. */
    public const SLOTS = 2 * self::SIZE * (self::SIZE - 1);

    /** The side of one square and the width of a groove in the view box of the board drawing. */
    private const CELL = 80;

    private const GROOVE = 16;

    private const PITCH = self::CELL + self::GROOVE;

    /** The width and height of the board: seven squares and six grooves. */
    private const BOARD = self::SIZE * self::CELL + (self::SIZE - 1) * self::GROOVE;

    /** The radius of a pawn's place: the board draws a pawn a little smaller. */
    private const RADIUS = 30;

    private const FILES = 'abcdefg';

    private const MOVE = '/^([a-g][1-7])(?:-([a-g][1-7]))?(x?)([nesw])$/';

    private const ARROWS = ['n' => '↑', 'e' => '→', 's' => '↓', 'w' => '←'];

    /** The plain game's start: the picture of the board wherever no game is meant. */
    public function start(): mixed
    {
        return $this->startIn('plain');
    }

    public function variants(): array
    {
        return self::VARIANTS;
    }

    public function startIn(string $variant): mixed
    {
        if (! array_key_exists($variant, self::VARIANTS)) {
            throw new InvalidArgumentException("No Blockli Go variant: {$variant}");
        }

        return [
            'pawns' => [
                'w' => array_map(self::square(...), self::START['w']),
                'b' => array_map(self::square(...), self::START['b']),
            ],
            'turn' => 'w',
            'walls' => [],
            'breakers' => $variant === 'breaker' ? ['w' => self::BREAKERS, 'b' => self::BREAKERS] : null,
        ];
    }

    public function variantOf(mixed $position): string
    {
        return $position['breakers'] === null ? 'plain' : 'breaker';
    }

    public function serialize(mixed $position): string
    {
        $walls = [];

        foreach ($position['walls'] as $slot => $builder) {
            $walls[] = $slot.$builder;
        }

        sort($walls, SORT_STRING);

        return self::squareList($position['pawns']['w']).' '.self::squareList($position['pawns']['b'])
            .' '.$position['turn']
            .' '.($walls === [] ? '-' : implode(',', $walls))
            .' '.($position['breakers'] === null ? '-' : $position['breakers']['w'].$position['breakers']['b']);
    }

    public function deserialize(string $position): mixed
    {
        $squares = '[a-g][1-7](?:,[a-g][1-7]){0,3}';
        $wall = '[a-g][1-7][ne][wb]';

        $breakers = '[0-'.self::BREAKERS.']';

        if (preg_match("/^({$squares}) ({$squares}) ([wb]) (-|{$wall}(?:,{$wall})*) (-|{$breakers}{$breakers})$/", $position, $parts) !== 1) {
            throw new InvalidArgumentException("No Blockli Go position: {$position}");
        }

        $pawns = [
            'w' => array_map(self::square(...), explode(',', $parts[1])),
            'b' => array_map(self::square(...), explode(',', $parts[2])),
        ];
        $turn = $parts[3] === 'b' ? 'b' : 'w';
        $walls = [];
        $left = $parts[5] === '-' ? null : ['w' => (int) $parts[5][0], 'b' => (int) $parts[5][1]];

        foreach ($parts[4] === '-' ? [] : explode(',', $parts[4]) as $entry) {
            $slot = substr($entry, 0, 3);

            if (! self::isSlot($slot) || isset($walls[$slot])) {
                throw new InvalidArgumentException("No Blockli Go position: {$position}");
            }

            $walls[$slot] = $entry[3] === 'b' ? 'b' : 'w';
        }

        $all = [...$pawns['w'], ...$pawns['b']];
        [$white, $black] = [count($pawns['w']), count($pawns['b'])];
        $start = count(self::START['w']);
        // While the sides place their pawns, White places when both have as many, Black when White has one more,
        // and nobody builds yet.
        $placing = $white < self::PAWNS || $black < self::PAWNS;
        $placingTurn = $white === $black ? 'w' : 'b';

        if (count(array_unique($all)) !== count($all)
            || $white < $start || $black < $start
            || ($white !== $black && $white !== $black + 1)
            || ($placing && ($turn !== $placingTurn || $walls !== [] || ($left !== null && $left !== ['w' => self::BREAKERS, 'b' => self::BREAKERS])))) {
            throw new InvalidArgumentException("No Blockli Go position: {$position}");
        }

        sort($pawns['w']);
        sort($pawns['b']);

        return ['pawns' => $pawns, 'turn' => $turn, 'walls' => $walls, 'breakers' => $left];
    }

    public function turn(mixed $position): string
    {
        return $position['turn'];
    }

    public function legalMoves(mixed $position): array
    {
        $side = $position['turn'];
        $occupied = [...$position['pawns']['w'], ...$position['pawns']['b']];

        if (self::placing($position)) {
            $moves = [];

            for ($square = 0; $square < self::SIZE ** 2; $square++) {
                if (! in_array($square, $occupied, true)) {
                    $moves[] = self::squareName($square);
                }
            }

            return $moves;
        }

        // Every pawn blocked off from the other side's: the game is over.
        if ($this->separated($position)) {
            return [];
        }

        $moves = [];
        $breaks = ($position['breakers'][$side] ?? 0) > 0;

        foreach ($position['pawns'][$side] as $from) {
            foreach (self::reach($position['walls'], $occupied, $from) as $to) {
                $move = self::squareName($from).($to === $from ? '' : '-'.self::squareName($to));

                foreach (['n', 'e', 's', 'w'] as $direction) {
                    $slot = self::slotOf($to, $direction);

                    if ($slot !== null && ! isset($position['walls'][$slot])) {
                        $moves[] = $move.$direction;
                    } elseif ($slot !== null && $breaks) {
                        $moves[] = $move.'x'.$direction;
                    }
                }
            }
        }

        return $moves;
    }

    public function path(string $move): array
    {
        if (preg_match('/^[a-g][1-7]$/', $move) === 1) {
            return [$move];
        }

        if (preg_match(self::MOVE, $move, $parts) !== 1) {
            return [];
        }

        $to = $parts[2] === '' ? $parts[1] : $parts[2];
        $slot = self::slotOf(self::square($to), $parts[4]);

        return $slot === null ? [] : [$parts[1], $to, $slot];
    }

    public function apply(mixed $position, string $move): mixed
    {
        $side = $position['turn'];

        if (self::placing($position) && preg_match('/^[a-g][1-7]$/', $move) === 1) {
            $position['pawns'][$side][] = self::square($move);
            sort($position['pawns'][$side]);
        } elseif (! self::placing($position) && preg_match(self::MOVE, $move, $parts) === 1) {
            $from = self::square($parts[1]);
            $to = $parts[2] === '' ? $from : self::square($parts[2]);
            $slot = self::slotOf($to, $parts[4]);
            $breaks = $parts[3] === 'x';

            if (! in_array($from, $position['pawns'][$side], true) || $slot === null
                || ($breaks && (! isset($position['walls'][$slot]) || ($position['breakers'][$side] ?? 0) < 1))) {
                throw new InvalidArgumentException("No Blockli Go move: {$move}");
            }

            $position['pawns'][$side] = array_map(fn (int $square): int => $square === $from ? $to : $square, $position['pawns'][$side]);
            sort($position['pawns'][$side]);

            if ($breaks && $position['breakers'] !== null) {
                unset($position['walls'][$slot]);
                $position['breakers'][$side]--;
            } else {
                $position['walls'][$slot] = $side;
            }
        } else {
            throw new InvalidArgumentException("No Blockli Go move: {$move}");
        }

        $position['turn'] = $side === 'w' ? 'b' : 'w';

        return $position;
    }

    public function notation(mixed $position, string $move): string
    {
        if (preg_match(self::MOVE, $move, $parts) !== 1) {
            return $move;
        }

        return $parts[1].($parts[2] === '' ? '' : '-'.$parts[2]).($parts[3] === 'x' ? '×' : '').self::ARROWS[$parts[4]];
    }

    public function outcome(mixed $position, array $history): ?array
    {
        if (self::placing($position) || ! $this->separated($position)) {
            return null;
        }

        $score = $this->score($position);
        $largest = $this->largestArea($position);

        return match (true) {
            $score['w'] !== $score['b'] => ['result' => $score['w'] > $score['b'] ? '1-0' : '0-1', 'reason' => 'territory'],
            $largest['w'] !== $largest['b'] => ['result' => $largest['w'] > $largest['b'] ? '1-0' : '0-1', 'reason' => 'largest_area'],
            default => ['result' => '1/2-1/2', 'reason' => 'equal_territory'],
        };
    }

    public function reasons(): array
    {
        return [
            'territory' => 'More territory',
            'largest_area' => 'Equal territory, larger single area',
            'equal_territory' => 'Equal territory and equal largest area',
        ];
    }

    public function view(mixed $position): array
    {
        $cells = [];
        $points = [];
        $pieces = [];
        $half = intdiv(self::CELL, 2);
        $pitch = intdiv(self::PITCH, 2);

        for ($square = 0; $square < self::SIZE ** 2; $square++) {
            [$x, $y] = self::corner($square);
            $cells[] = ['x' => $x, 'y' => $y, 'size' => self::CELL];
            $points[] = ['id' => self::squareName($square), 'x' => $x + $half, 'y' => $y + $half];
        }

        // The slots after the squares: the board draws them, and the blocks on them, over the squares.
        for ($square = 0; $square < self::SIZE ** 2; $square++) {
            [$x, $y] = self::corner($square);

            foreach (['n' => [0, -$pitch], 'e' => [$pitch, 0]] as $direction => [$dx, $dy]) {
                $slot = self::slotOf($square, $direction);

                if ($slot !== null) {
                    $points[] = ['id' => $slot, 'x' => $x + $half + $dx, 'y' => $y + $half + $dy];
                }
            }
        }

        $owners = $this->owners($position);

        foreach ($owners as $square => $owner) {
            $pieces[self::squareName($square)] = ['side' => $owner, 'kind' => 'zone'];
        }

        foreach (['w', 'b'] as $side) {
            foreach ($position['pawns'][$side] as $square) {
                $pieces[self::squareName($square)] = ['side' => $side, 'kind' => 'pawn', ...(isset($owners[$square]) ? ['zone' => true] : [])];
            }
        }

        foreach ($position['walls'] as $slot => $builder) {
            $pieces[$slot] = ['side' => $builder, 'kind' => $slot[2] === 'n' ? 'wall-h' : 'wall-v'];
        }

        return [
            'width' => self::BOARD,
            'height' => self::BOARD,
            'lines' => [],
            'cells' => $cells,
            'points' => $points,
            'pieces' => $pieces,
            'radius' => self::RADIUS,
            'input' => 'walls',
            'breakers' => $position['breakers'],
        ];
    }

    /**
     * The squares each side has closed off: those of the areas that hold
     * only its pawns. Final once the game is over.
     *
     * @param  Position  $position
     * @return array{w: int, b: int}
     */
    public function score(array $position): array
    {
        $score = ['w' => 0, 'b' => 0];

        foreach ($this->owners($position) as $owner) {
            $score[$owner]++;
        }

        return $score;
    }

    /**
     * Whether no area holds pawns of both sides (the game is over then).
     *
     * @param  Position  $position
     */
    public function separated(array $position): bool
    {
        foreach (self::areas($position['walls']) as $area) {
            if (array_intersect($area, $position['pawns']['w']) !== [] && array_intersect($area, $position['pawns']['b']) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * Each side's largest area that holds only its pawns, in squares.
     *
     * @param  Position  $position
     * @return array{w: int, b: int}
     */
    private function largestArea(array $position): array
    {
        $largest = ['w' => 0, 'b' => 0];

        foreach (self::areas($position['walls']) as $area) {
            $owner = self::ownerOf($area, $position);

            if ($owner !== null) {
                $largest[$owner] = max($largest[$owner], count($area));
            }
        }

        return $largest;
    }

    /**
     * The owner of every square in an area that holds only one side's pawns.
     *
     * @param  Position  $position
     * @return array<int, Side>
     */
    private function owners(array $position): array
    {
        $owners = [];

        foreach (self::areas($position['walls']) as $area) {
            $owner = self::ownerOf($area, $position);

            foreach ($owner === null ? [] : $area as $square) {
                $owners[$square] = $owner;
            }
        }

        ksort($owners);

        return $owners;
    }

    /**
     * The side whose pawns alone stand in this area; null for an area with
     * pawns of both sides or with none.
     *
     * @param  list<int>  $area
     * @param  Position  $position
     * @return Side|null
     */
    private static function ownerOf(array $area, array $position): ?string
    {
        $white = array_intersect($area, $position['pawns']['w']) !== [];
        $black = array_intersect($area, $position['pawns']['b']) !== [];

        return match (true) {
            $white && ! $black => 'w',
            $black && ! $white => 'b',
            default => null,
        };
    }

    /**
     * The areas of the board: the squares connected without crossing a block.
     *
     * @param  array<string, 'w'|'b'>  $walls
     * @return list<list<int>>
     */
    private static function areas(array $walls): array
    {
        $seen = [];
        $areas = [];

        for ($first = 0; $first < self::SIZE ** 2; $first++) {
            if (isset($seen[$first])) {
                continue;
            }

            $seen[$first] = true;
            $area = [$first];

            for ($head = 0; $head < count($area); $head++) {
                foreach (self::neighbours($walls, $area[$head]) as $next) {
                    if (! isset($seen[$next])) {
                        $seen[$next] = true;
                        $area[] = $next;
                    }
                }
            }

            sort($area);
            $areas[] = $area;
        }

        return $areas;
    }

    /**
     * Where a pawn on $from may go: its own square and every empty square up
     * to STEPS steps away, stepping through no block and over no pawn.
     *
     * @param  array<string, 'w'|'b'>  $walls
     * @param  list<int>  $occupied
     * @return list<int>
     */
    private static function reach(array $walls, array $occupied, int $from): array
    {
        $distance = [$from => 0];
        $queue = [$from];

        for ($head = 0; $head < count($queue); $head++) {
            $square = $queue[$head];

            if ($distance[$square] === self::STEPS) {
                continue;
            }

            foreach (self::neighbours($walls, $square) as $next) {
                if (! isset($distance[$next]) && ! in_array($next, $occupied, true)) {
                    $distance[$next] = $distance[$square] + 1;
                    $queue[] = $next;
                }
            }
        }

        sort($queue);

        return $queue;
    }

    /**
     * The squares next to $square that no block and no edge separates from it.
     *
     * @param  array<string, 'w'|'b'>  $walls
     * @return list<int>
     */
    private static function neighbours(array $walls, int $square): array
    {
        $next = [];

        foreach (['n' => self::SIZE, 'e' => 1, 's' => -self::SIZE, 'w' => -1] as $direction => $step) {
            $slot = self::slotOf($square, $direction);

            if ($slot !== null && ! isset($walls[$slot])) {
                $next[] = $square + $step;
            }
        }

        return $next;
    }

    /**
     * The slot on one side of a square, named after the square below or left
     * of it (`c4n`, `b5e`); null on the edge of the board.
     */
    private static function slotOf(int $square, string $direction): ?string
    {
        $row = intdiv($square, self::SIZE);
        $file = $square % self::SIZE;
        $last = self::SIZE - 1;

        return match ($direction) {
            'n' => $row < $last ? self::squareName($square).'n' : null,
            's' => $row > 0 ? self::squareName($square - self::SIZE).'n' : null,
            'e' => $file < $last ? self::squareName($square).'e' : null,
            'w' => $file > 0 ? self::squareName($square - 1).'e' : null,
            default => null,
        };
    }

    private static function isSlot(string $slot): bool
    {
        return preg_match('/^[a-g][1-7][ne]$/', $slot) === 1 && self::slotOf(self::square(substr($slot, 0, 2)), $slot[2]) === $slot;
    }

    /**
     * Whether the sides are still placing their pawns.
     *
     * @param  Position  $position
     */
    private static function placing(array $position): bool
    {
        return count($position['pawns']['w']) < self::PAWNS || count($position['pawns']['b']) < self::PAWNS;
    }

    private static function square(string $name): int
    {
        return ((int) $name[1] - 1) * self::SIZE + (int) strpos(self::FILES, $name[0]);
    }

    private static function squareName(int $square): string
    {
        return self::FILES[$square % self::SIZE].(intdiv($square, self::SIZE) + 1);
    }

    /**
     * @param  list<int>  $squares
     */
    private static function squareList(array $squares): string
    {
        sort($squares);

        return implode(',', array_map(self::squareName(...), $squares));
    }

    /**
     * The top left corner of a square in the view box, rank 7 at the top.
     *
     * @return array{0: int, 1: int}
     */
    private static function corner(int $square): array
    {
        return [($square % self::SIZE) * self::PITCH, (self::SIZE - 1 - intdiv($square, self::SIZE)) * self::PITCH];
    }
}
