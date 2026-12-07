/*
 * The tips of Blockli Go practice, as in Blockli's and Go's: small tips by themselves, and a tip button that names the
 * kind of move first and then roughly where, never the move itself.
 *
 * autoTip() looks at the move just made and says something when it matters: an area the bot closed off for himself,
 * one he can close off with his next move, his block breaker, a block of the player's that closed off squares for the
 * bot, two pawns placed side by side. Each kind comes up at most twice a game (`shown`). adviceFor() turns a search
 * into the tip button's words.
 */
import { SIZE, apply, areasOf, clone, fromText, moveOf, moves, nameOf, outcome, placing, play, score, undo } from './engine.js';

/** How often each automatic tip may come up in one game. */
const LIMIT = 2;

/** The squares an area must have before the tips mention it. */
const WORTH = 2;

/** The most squares the bot could close off for himself with one move, were it his turn. */
export function threatOf(s, side) {
    const copy = clone(s);
    copy.turn = side;
    if (placing(copy)) return 0;
    const before = score(copy).squares[side];
    let best = 0;
    for (const move of moves(copy)) {
        const info = play(copy, move);
        const areas = areasOf(copy);
        // A move that ends the game is the end, not a threat.
        if (areas.mixed.some(Boolean)) best = Math.max(best, score(copy, areas).squares[side] - before);
        undo(copy, move, info);
    }

    return best;
}

/**
 * A tip by itself after a move, or null: `before` and `after` are the positions' texts around the move (`move` its
 * text), `by` who made it ('me' or 'bot'), `me` the player's side (0 White, 1 Black), `shown` how often each tip came
 * up already.
 *
 * @returns {{key: string, squares?: number}|null}
 */
export function autoTip({ before, after, move, by, me, shown = {} }) {
    const fresh = (key) => (shown[key] ?? 0) < LIMIT;
    const [s0, s1] = [fromText(before), fromText(after)];
    if (!s0 || !s1 || outcome(s1)) return null;
    const bot = 1 - me;
    const [score0, score1] = [score(s0).squares, score(s1).squares];
    if (by === 'bot') {
        if (move.includes('x') && fresh('broke')) return { key: 'broke' };
        if (score1[bot] - score0[bot] >= WORTH && fresh('sealed')) return { key: 'sealed', squares: score1[bot] - score0[bot] };
        const threat = threatOf(s1, bot);
        if (threat >= 3 && fresh('threat')) return { key: 'threat', squares: threat };

        return null;
    }
    if (/^[a-g][1-7]$/.test(move)) {
        const square = moveOf(s0, move)?.place;
        const beside = s0.pawns[me].some((own) => Math.abs((own % SIZE) - (square % SIZE)) + Math.abs(Math.floor(own / SIZE) - Math.floor(square / SIZE)) === 1);

        return beside && fresh('cluster') ? { key: 'cluster' } : null;
    }
    if (score1[bot] - score0[bot] >= WORTH && fresh('gift')) return { key: 'gift', squares: score1[bot] - score0[bot] };
    if (score1[me] - score0[me] >= WORTH && fresh('closed')) return { key: 'closed', squares: score1[me] - score0[me] };

    return null;
}

/** Where on the board a square lies, in nine parts: the corners, the sides and the centre (as Go's tips name them). */
export function areaOf(square) {
    const row = Math.floor(square / SIZE);
    const file = square % SIZE;
    // Two lines a side, three in the middle; rank 7 is the upper side as White sees the board.
    const vertical = row >= SIZE - 2 ? 'upper' : row < 2 ? 'lower' : 'middle';
    const horizontal = file < 2 ? 'left' : file >= SIZE - 2 ? 'right' : 'centre';
    const names = {
        'upper left': 'upperLeft', 'upper centre': 'upperSide', 'upper right': 'upperRight',
        'middle left': 'leftSide', 'middle centre': 'centre', 'middle right': 'rightSide',
        'lower left': 'lowerLeft', 'lower centre': 'lowerSide', 'lower right': 'lowerRight',
    };

    return names[vertical + ' ' + horizontal];
}

/**
 * The tip button's advice from a search of the position: what kind of move fits (place a pawn, end the game, break a
 * block, close off an area, keep the bot out, or simply claim open space) and where roughly (`area`), never the move.
 *
 * @param {string} text the position
 * @param {{move: object|null}} result the search's answer
 */
export function adviceFor(text, result) {
    const s = fromText(text);
    const move = result?.move;
    if (!s || !move) return null;
    const me = s.turn;
    const where = 'place' in move ? move.place : move.to;
    const area = areaOf(where);
    if ('place' in move) return { kind: 'place', area };
    const next = apply(s, move);
    const end = outcome(next);
    if (end) return { kind: end.result === (me === 0 ? '1-0' : '0-1') ? 'end' : 'big', area };
    if (move.breaks) return { kind: 'break', area };
    const [before, after] = [score(s).squares, score(next).squares];
    if (after[me] > before[me]) return { kind: 'seal', area, squares: after[me] - before[me] };
    if (threatOf(next, 1 - me) < threatOf(s, 1 - me)) return { kind: 'cut', area };

    return { kind: 'big', area };
}

export { nameOf };
