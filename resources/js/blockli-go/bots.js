/*
 * The three bots of Blockli Go practice, named as Blockli's and Go's are, each with a way of playing a beginner can
 * see and beat in turn:
 * - the Hodler looks only at his own move: he takes whatever looks biggest right now, and not always the biggest.
 * - the Miner also looks at the best answer to his move before he makes it.
 * - the Whale thinks several moves ahead, for about a second and a half.
 * Each answers with the server's text of a move (App\Support\Board\BlockliGoRules); the server still judges every move.
 */
import { fromText, moveText, rankMoves, rng, search } from './engine.js';

export const BOTS = {
    hodler: { think: 600 },
    miner: { think: 700, depth: 2, root: 16, width: 200 },
    whale: { think: 900, time: 1500, depth: 6, root: 24, width: 8 },
};

/** How far below the best move the Hodler still takes one, in squares: he misses what is close. */
const CARELESS = 1.5;

/** The Hodler's move: one of the moves worth nearly as much as the best one by his look one move deep, at random. */
export function hodlerMove(s, random = rng()) {
    const ranked = rankMoves(s);
    if (ranked.length === 0) return null;
    const best = ranked[0].value;
    const close = ranked.filter((entry) => entry.value >= best - CARELESS);

    return close[Math.floor(random() * close.length)].move;
}

/** A bot's move in a position given as the server's text, as the server writes it. */
export function botMove(bot, text, { random = rng(), clock } = {}) {
    const s = fromText(text);
    if (!s) throw new Error('No Blockli Go position: ' + text);
    if (bot === 'hodler') {
        const move = hodlerMove(s, random);

        return move ? moveText(move) : null;
    }
    const settings = BOTS[bot] ?? BOTS.miner;
    const result = search(s, { time: settings.time ?? 5000, depth: settings.depth, width: settings.width, root: settings.root, ...(clock ? { clock } : {}) });

    return result.move ? moveText(result.move) : null;
}
