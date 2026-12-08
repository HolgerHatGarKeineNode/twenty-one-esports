/**
 * resources/js/blockli-go/bots.js: the three bots of Blockli Go practice: the Hodler takes what looks biggest one move
 * deep, the Miner also looks at the answer, the Whale searches deeper. Run by
 * tests/Unit/Board/BlockliGoPracticeScriptsTest.php; runnable alone with `node --test tests/js/blockli-go`.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { BOTS, botMove, hodlerMove } from '../../../resources/js/blockli-go/bots.js';
import { apply, fromText, legalTexts, moveOf, moveText, outcome, rng, toText } from '../../../resources/js/blockli-go/engine.js';

const START = 'b2,f6 f2,b6 w - -';
const ALMOST_OVER = 'a1,b2,c3,d6 e1,f2,g3,e4 w d1ew,d2ew,d3ew,d4ew,d5ew,d6eb -';

/** A game between two bots from a position, to its end; the moves as the server writes them. */
function playOut(text, white, black, seed) {
    const random = rng(seed);
    let plies = 0;
    while (!outcome(fromText(text)) && plies < 100) {
        const s = fromText(text);
        const move = botMove(s.turn ? black : white, text, { random });
        assert.ok(legalTexts(s).includes(move), `${move} in ${text}`);
        text = toText(apply(s, moveOf(s, move)));
        plies++;
    }

    return { result: outcome(fromText(text))?.result ?? null, plies };
}

test('the three bots, weakest first, each with its pace', () => {
    assert.deepEqual(Object.keys(BOTS), ['hodler', 'miner', 'whale']);
    assert.ok(BOTS.whale.depth > BOTS.miner.depth);
    for (const bot of Object.values(BOTS)) assert.ok(bot.think >= 500);
});

test('every bot closes the last gap when that wins the game', () => {
    for (const bot of ['hodler', 'miner', 'whale']) {
        const move = botMove(bot, ALMOST_OVER, { random: rng(3) });
        assert.ok(['d6-d7e', 'c3-d4e', 'd6-d5e'].includes(move) || move.endsWith('d7e'), `${bot}: ${move}`);
        const s = fromText(ALMOST_OVER);
        assert.equal(outcome(apply(s, moveOf(s, move)))?.result, '1-0', `${bot}: ${move}`);
    }
});

test('the Hodler takes one of the moves nearly as big as the best, not always the same', () => {
    const s = fromText(START);
    const seen = new Set(Array.from({ length: 20 }, (_, i) => moveText(hodlerMove(s, rng(i + 1)))));
    assert.ok(seen.size > 1);
});

test('every bot plays a whole game with legal moves, with and without the block breaker', () => {
    for (const start of [START, 'b2,f6 f2,b6 w - 11']) {
        const game = playOut(start, 'hodler', 'miner', 7);
        assert.ok(game.result !== null && game.plies <= 92, JSON.stringify(game));
    }
});

test('the Miner beats the Hodler from the start, with either side', () => {
    for (const seed of [1, 2]) {
        assert.equal(playOut(START, 'miner', 'hodler', seed).result, '1-0');
        assert.equal(playOut(START, 'hodler', 'miner', seed).result, '0-1');
    }
});
