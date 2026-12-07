/*
 * The Blockli Go engine of the practice (pages/board/⚡blockli-go-practice): the rules of
 * App\Support\Board\BlockliGoRules in the browser, so the bots and the tips can think without asking the server, and
 * a search for the bots. The server stays the judge of every move (App\Support\Board\BlockliGoPractice): the bots only
 * choose among the moves it would accept. tests/Unit/Board/BlockliGoPracticeScriptsTest.php holds this engine to the
 * server's rules in a thousand positions of random games.
 *
 * A position is the server's text (`b2,c4,e5,f6 b6,d3,e2,f2 w c4nw,d3eb 11`) or its state here: the squares 0-48
 * (a1 = 0, b1 = 1, a2 = 7), each side's pawns, the side to move (0 White, 1 Black), the blocks on the 98 places of
 * `walls` (two a square: its north side and its east side; 0 none, 1 White's, 2 Black's) and the breaks each side has
 * left (null in the plain game). A move is the server's text (`d4`, `c3-c5w`, `c3xn`) or an object here.
 */

export const SIZE = 7;
export const SQUARES = SIZE * SIZE;
export const PAWNS = 4;
export const STEPS = 2;
export const BREAKERS = 1;

const FILES = 'abcdefg';
const DIRECTIONS = ['n', 'e', 's', 'w'];
const STEP = { n: SIZE, e: 1, s: -SIZE, w: -1 };
const MOVE = /^([a-g][1-7])(?:-([a-g][1-7]))?(x?)([nesw])$/;
const SQUARE = /^[a-g][1-7]$/;

export function squareOf(name) {
    return SQUARE.test(name) ? (Number(name[1]) - 1) * SIZE + FILES.indexOf(name[0]) : -1;
}

export function nameOf(square) {
    return FILES[square % SIZE] + (Math.floor(square / SIZE) + 1);
}

/** The place of the block on one side of a square (its index in `walls`), -1 on the edge of the board. */
export function slotOf(square, direction) {
    const row = Math.floor(square / SIZE);
    const file = square % SIZE;
    switch (direction) {
        case 'n':
            return row < SIZE - 1 ? square * 2 : -1;
        case 's':
            return row > 0 ? (square - SIZE) * 2 : -1;
        case 'e':
            return file < SIZE - 1 ? square * 2 + 1 : -1;
        case 'w':
            return file > 0 ? (square - 1) * 2 + 1 : -1;
        default:
            return -1;
    }
}

/** A place's name as the server writes it: after the square below or left of it, `c4n`, `b5e`. */
export function slotName(slot) {
    return nameOf(slot >> 1) + (slot & 1 ? 'e' : 'n');
}

/** For every square, its neighbours with the place between them: [neighbour, slot] four times, -1 on the edge. */
const NEIGHBOURS = Array.from({ length: SQUARES }, (_, square) =>
    DIRECTIONS.map((direction) => {
        const slot = slotOf(square, direction);

        return slot < 0 ? [-1, -1] : [square + STEP[direction], slot];
    }),
);

/* ---- positions -------------------------------------------------------------------------------------------- */

function blank() {
    return { pawns: [[], []], turn: 0, walls: new Uint8Array(SQUARES * 2), breakers: null };
}

export function clone(s) {
    return { pawns: [s.pawns[0].slice(), s.pawns[1].slice()], turn: s.turn, walls: s.walls.slice(), breakers: s.breakers ? s.breakers.slice() : null };
}

export function placing(s) {
    return s.pawns[0].length < PAWNS || s.pawns[1].length < PAWNS;
}

/** The state of the server's text, or null for text that is no position (as BlockliGoRules::deserialize() refuses it). */
export function fromText(text) {
    const squares = '[a-g][1-7](?:,[a-g][1-7]){0,3}';
    const wall = '[a-g][1-7][ne][wb]';
    const match = new RegExp(`^(${squares}) (${squares}) ([wb]) (-|${wall}(?:,${wall})*) (-|[0-${BREAKERS}][0-${BREAKERS}])$`).exec(String(text ?? ''));
    if (!match) return null;
    const s = blank();
    s.pawns = [match[1].split(',').map(squareOf), match[2].split(',').map(squareOf)];
    s.turn = match[3] === 'b' ? 1 : 0;
    s.breakers = match[5] === '-' ? null : [Number(match[5][0]), Number(match[5][1])];
    for (const entry of match[4] === '-' ? [] : match[4].split(',')) {
        const square = squareOf(entry.slice(0, 2));
        const slot = slotOf(square, entry[2]);
        if (slot < 0 || s.walls[slot]) return null;
        s.walls[slot] = entry[3] === 'b' ? 2 : 1;
    }
    const all = [...s.pawns[0], ...s.pawns[1]];
    const [white, black] = [s.pawns[0].length, s.pawns[1].length];
    const isPlacing = white < PAWNS || black < PAWNS;
    const anyWall = s.walls.some((wall) => wall > 0);
    const fresh = s.breakers === null || (s.breakers[0] === BREAKERS && s.breakers[1] === BREAKERS);
    if (new Set(all).size !== all.length || white < 2 || black < 2 || (white !== black && white !== black + 1)) return null;
    if (isPlacing && (s.turn !== (white === black ? 0 : 1) || anyWall || !fresh)) return null;
    s.pawns[0].sort((a, b) => a - b);
    s.pawns[1].sort((a, b) => a - b);

    return s;
}

/** The server's text of a state (BlockliGoRules::serialize()). */
export function toText(s) {
    const list = (pawns) => pawns.slice().sort((a, b) => a - b).map(nameOf).join(',');
    const walls = [];
    s.walls.forEach((wall, slot) => {
        if (wall) walls.push(slotName(slot) + (wall === 2 ? 'b' : 'w'));
    });
    walls.sort();

    return `${list(s.pawns[0])} ${list(s.pawns[1])} ${s.turn ? 'b' : 'w'} ${walls.length ? walls.join(',') : '-'} ${s.breakers ? s.breakers.join('') : '-'}`;
}

/* ---- areas ------------------------------------------------------------------------------------------------ */

/**
 * The areas of a position: the squares connected without crossing a block. `of` gives each square its area, `size`
 * each area's squares, `owner` each area's side (0 White, 1 Black, -1 for an area with both sides' pawns or none).
 */
export function areasOf(s) {
    const of = new Int8Array(SQUARES).fill(-1);
    const size = [];
    const queue = new Int8Array(SQUARES);
    let count = 0;
    for (let first = 0; first < SQUARES; first++) {
        if (of[first] >= 0) continue;
        let head = 0;
        let tail = 0;
        queue[tail++] = first;
        of[first] = count;
        while (head < tail) {
            const square = queue[head++];
            for (const [next, slot] of NEIGHBOURS[square]) {
                if (next >= 0 && !s.walls[slot] && of[next] < 0) {
                    of[next] = count;
                    queue[tail++] = next;
                }
            }
        }
        size.push(tail);
        count++;
    }
    const has = [new Uint8Array(count), new Uint8Array(count)];
    for (const side of [0, 1]) for (const square of s.pawns[side]) has[side][of[square]] = 1;
    const owner = size.map((_, area) => (has[0][area] && !has[1][area] ? 0 : has[1][area] && !has[0][area] ? 1 : -1));
    const mixed = size.map((_, area) => !!(has[0][area] && has[1][area]));

    return { of, size, owner, mixed };
}

/** Whether no area holds pawns of both sides. */
export function separated(s, areas = areasOf(s)) {
    return !areas.mixed.some(Boolean);
}

/** The squares each side has closed off, and each side's largest such area. */
export function score(s, areas = areasOf(s)) {
    const squares = [0, 0];
    const largest = [0, 0];
    areas.owner.forEach((owner, area) => {
        if (owner < 0) return;
        squares[owner] += areas.size[area];
        largest[owner] = Math.max(largest[owner], areas.size[area]);
    });

    return { squares, largest };
}

/** How the game ended (BlockliGoRules::outcome()), or null while it runs. */
export function outcome(s, areas = areasOf(s)) {
    if (placing(s) || !separated(s, areas)) return null;
    const { squares, largest } = score(s, areas);
    if (squares[0] !== squares[1]) return { result: squares[0] > squares[1] ? '1-0' : '0-1', reason: 'territory' };
    if (largest[0] !== largest[1]) return { result: largest[0] > largest[1] ? '1-0' : '0-1', reason: 'largest_area' };

    return { result: '1/2-1/2', reason: 'equal_territory' };
}

/* ---- moves ------------------------------------------------------------------------------------------------ */

/** Where a pawn on `from` may go: its own square and every empty square up to two steps away, through no block. */
export function reach(s, from) {
    const occupied = new Uint8Array(SQUARES);
    for (const side of [0, 1]) for (const square of s.pawns[side]) occupied[square] = 1;
    const seen = new Uint8Array(SQUARES);
    const out = [from];
    seen[from] = 1;
    let frontier = [from];
    for (let step = 0; step < STEPS; step++) {
        const next = [];
        for (const square of frontier) {
            for (const [to, slot] of NEIGHBOURS[square]) {
                if (to >= 0 && !s.walls[slot] && !seen[to] && !occupied[to]) {
                    seen[to] = 1;
                    out.push(to);
                    next.push(to);
                }
            }
        }
        frontier = next;
    }

    return out.sort((a, b) => a - b);
}

/**
 * Every legal move as an object: `{ place }` while the sides place their pawns, else `{ from, to, dir, slot, breaks }`.
 * Empty once the game is over.
 */
export function moves(s, areas = null) {
    const side = s.turn;
    if (placing(s)) {
        const taken = new Set([...s.pawns[0], ...s.pawns[1]]);
        const out = [];
        for (let square = 0; square < SQUARES; square++) if (!taken.has(square)) out.push({ place: square });

        return out;
    }
    if (separated(s, areas ?? areasOf(s))) return [];
    const breaks = (s.breakers?.[side] ?? 0) > 0;
    const out = [];
    for (const from of s.pawns[side]) {
        for (const to of reach(s, from)) {
            for (const dir of DIRECTIONS) {
                const slot = slotOf(to, dir);
                if (slot < 0) continue;
                if (!s.walls[slot]) out.push({ from, to, dir, slot, breaks: false });
                else if (breaks) out.push({ from, to, dir, slot, breaks: true });
            }
        }
    }

    return out;
}

/** A move's text as the server writes it. */
export function moveText(move) {
    if ('place' in move) return nameOf(move.place);

    return nameOf(move.from) + (move.to === move.from ? '' : '-' + nameOf(move.to)) + (move.breaks ? 'x' : '') + move.dir;
}

/** The legal moves as the server writes them. */
export function legalTexts(s) {
    return moves(s).map(moveText);
}

/** The move object for the server's text in a state, or null. */
export function moveOf(s, text) {
    return moves(s).find((move) => moveText(move) === text) ?? null;
}

/** The state after a legal move (a new state). */
export function apply(s, move) {
    const next = clone(s);
    play(next, move);

    return next;
}

/** Plays a legal move on the state itself; what undo() needs to take it back. */
export function play(s, move) {
    const side = s.turn;
    let undo;
    if ('place' in move) {
        s.pawns[side].push(move.place);
        s.pawns[side].sort((a, b) => a - b);
        undo = { place: move.place };
    } else {
        const pawns = s.pawns[side];
        pawns[pawns.indexOf(move.from)] = move.to;
        pawns.sort((a, b) => a - b);
        undo = { from: move.from, to: move.to, slot: move.slot, wall: s.walls[move.slot] };
        if (move.breaks) {
            s.walls[move.slot] = 0;
            s.breakers[side]--;
        } else {
            s.walls[move.slot] = side + 1;
        }
    }
    s.turn = 1 - side;

    return undo;
}

export function undo(s, move, info) {
    const side = 1 - s.turn;
    s.turn = side;
    if ('place' in move) {
        const pawns = s.pawns[side];
        pawns.splice(pawns.indexOf(info.place), 1);

        return;
    }
    const pawns = s.pawns[side];
    pawns[pawns.indexOf(info.to)] = info.from;
    pawns.sort((a, b) => a - b);
    if (move.breaks) s.breakers[side]++;
    s.walls[info.slot] = info.wall;
}

/* ---- evaluation ------------------------------------------------------------------------------------------- */

/** What an end is worth to the search, beyond every estimate. */
export const WIN = 10000;

/** The weight of a square that is still open but nearer one side's pawns, against one closed off. */
const OPEN = 0.6;

/** The worth of a break still in hand, in squares. */
const BREAK = 1.5;

/**
 * Who is nearer each open square: the steps from each side's nearest pawn, through no block, in the areas that hold
 * pawns of both sides. Returns each side's nearer squares.
 */
function nearer(s, areas) {
    const distance = [new Int8Array(SQUARES).fill(127), new Int8Array(SQUARES).fill(127)];
    const queue = new Int8Array(SQUARES);
    for (const side of [0, 1]) {
        const d = distance[side];
        let head = 0;
        let tail = 0;
        for (const square of s.pawns[side]) {
            if (!areas.mixed[areas.of[square]]) continue;
            d[square] = 0;
            queue[tail++] = square;
        }
        while (head < tail) {
            const square = queue[head++];
            for (const [next, slot] of NEIGHBOURS[square]) {
                if (next >= 0 && !s.walls[slot] && d[next] === 127) {
                    d[next] = d[square] + 1;
                    queue[tail++] = next;
                }
            }
        }
    }
    const near = [0, 0];
    for (let square = 0; square < SQUARES; square++) {
        if (!areas.mixed[areas.of[square]]) continue;
        if (distance[0][square] < distance[1][square]) near[0]++;
        else if (distance[1][square] < distance[0][square]) near[1]++;
    }

    return near;
}

/**
 * How a position stands for White (positive) or Black (negative): the squares closed off, the open squares each side
 * is nearer, a break still in hand. A game that is over is worth WIN and its margin.
 */
export function evaluate(s, areas = areasOf(s)) {
    const { squares, largest } = score(s, areas);
    if (!placing(s) && separated(s, areas)) {
        const margin = squares[0] - squares[1];
        const tie = largest[0] - largest[1];
        if (margin > 0 || (margin === 0 && tie > 0)) return WIN + margin;
        if (margin < 0 || (margin === 0 && tie < 0)) return -WIN + margin;

        return 0;
    }
    const near = nearer(s, areas);
    const breaks = s.breakers ? (s.breakers[0] - s.breakers[1]) * BREAK : 0;

    return squares[0] - squares[1] + OPEN * (near[0] - near[1]) + breaks;
}

/** The value of a position for the side to move. */
function forMover(s) {
    const value = evaluate(s);

    return s.turn === 0 ? value : -value;
}

/* ---- search ----------------------------------------------------------------------------------------------- */

/** A source of random numbers, seeded for the tests, else from the browser. */
export function rng(seed = (Math.random() * 2 ** 32) >>> 0) {
    // The seed mixed first, so small seeds (the tests' 1, 2, 3) do not all start near zero.
    let state = Math.imul((seed >>> 0) ^ 0x9e3779b9, 0x85ebca6b) >>> 0 || 1;
    const next = () => {
        state ^= state << 13;
        state ^= state >>> 17;
        state ^= state << 5;

        return (state >>> 0) / 2 ** 32;
    };
    for (let i = 0; i < 4; i++) next();

    return next;
}

/** Every legal move with the value it leaves for the side that made it, best first. */
export function rankMoves(s) {
    const ranked = [];
    for (const move of moves(s)) {
        const info = play(s, move);
        ranked.push({ move, value: -forMover(s) });
        undo(s, move, info);
    }

    return ranked.sort((a, b) => b.value - a.value);
}

class Timeout extends Error {}

/**
 * The best move by a search `depth` plies deep that looks at the `width` best moves of each position (by their value one
 * ply deep), with alpha-beta. Stops with Timeout once `deadline` (performance.now()) has passed.
 */
function negamax(s, depth, alpha, beta, width, deadline, clock, counter) {
    if (++counter.nodes % 256 === 0 && clock() > deadline) throw new Timeout();
    const ranked = rankMoves(s);
    if (ranked.length === 0) return forMover(s);
    if (depth <= 1) return ranked[0].value;
    let best = -Infinity;
    for (const { move, value } of ranked.slice(0, width)) {
        // A move that wins outright needs no look further.
        const info = play(s, move);
        const score = value >= WIN ? value : -negamax(s, depth - 1, -beta, -alpha, width, deadline, clock, counter);
        undo(s, move, info);
        if (score > best) best = score;
        if (best > alpha) alpha = best;
        if (alpha >= beta) break;
    }

    return best;
}

/**
 * A search of a position (the bots' and the tip button's): deeper and deeper while the time lasts. `width` is how many
 * moves of each position it follows, `root` how many at the top, `depth` the deepest it goes.
 *
 * @returns {{move: object|null, value: number, depth: number, ranked: list}}
 */
export function search(start, { time = 1000, depth: deepest = 6, width = 8, root = 24, clock = () => performance.now() } = {}) {
    const s = clone(start);
    const ranked = rankMoves(s);
    if (ranked.length === 0) return { move: null, value: forMover(s), depth: 0, ranked };
    const deadline = clock() + time;
    let best = { move: ranked[0].move, value: ranked[0].value, depth: 1, ranked };
    const counter = { nodes: 0 };
    const top = ranked.slice(0, root);
    for (let depth = 2; depth <= deepest; depth++) {
        let alpha = -Infinity;
        let found = null;
        try {
            for (const entry of top) {
                const info = play(s, entry.move);
                const value = entry.value >= WIN ? entry.value : -negamax(s, depth - 1, -Infinity, -alpha, width, deadline, clock, counter);
                undo(s, entry.move, info);
                entry.deep = value;
                if (found === null || value > found.value) found = { move: entry.move, value };
                if (value > alpha) alpha = value;
            }
        } catch (error) {
            if (!(error instanceof Timeout)) throw error;
            break;
        }
        best = { move: found.move, value: found.value, depth, ranked };
        // The best move first next time, so a cut-off search still has looked at it.
        top.sort((a, b) => (b.deep ?? -Infinity) - (a.deep ?? -Infinity));
        if (Math.abs(found.value) >= WIN) break;
    }

    return best;
}
