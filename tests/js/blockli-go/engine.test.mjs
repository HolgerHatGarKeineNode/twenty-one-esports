/**
 * resources/js/blockli-go/engine.js: the rules of Blockli Go in the browser, for the bots and the tips of the
 * practice. Run by tests/Unit/Board/BlockliGoPracticeScriptsTest.php, which also holds the engine to the server's rules
 * in a thousand positions; runnable alone with `node --test tests/js/blockli-go`.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { apply, evaluate, fromText, legalTexts, moveOf, nameOf, outcome, reach, score, search, squareOf, toText, WIN } from '../../../resources/js/blockli-go/engine.js';

const START = 'b2,f6 f2,b6 w - -';
/** White on files a-d, Black on e-g, blocks between d and e from rank 1 to 6: d6-d7e closes the last gap (28:21). */
const ALMOST_OVER = 'a1,b2,c3,d6 e1,f2,g3,e4 w d1ew,d2ew,d3ew,d4ew,d5ew,d6eb -';

test('a position reads and writes as the server writes it, and text that is none is refused', () => {
    for (const text of [START, 'b2,f6 f2,b6 w - 11', ALMOST_OVER, 'f2,c3,d5,a7 g2,e4,b5,f6 w a6nb,a7eb 01']) assert.equal(toText(fromText(text)), text);
    for (const text of ['nonsense', 'b2,b2 f2,b6 w - -', 'b2,f6 f2,b6 b - -', 'b2,f6,c3 f2,b6 w - -', 'b2,f6 f2,b6 w a1nw -', 'a1,b2,c3,d6 e1,f2,g3,e4 w g1ew -', 'a1,b2,c3,d6 e1,f2,g3,e4 w d1ew,d1eb -']) {
        assert.equal(fromText(text), null, text);
    }
});

test('setting up: White and Black place in turn on any empty square', () => {
    const s = fromText(START);
    assert.equal(legalTexts(s).length, 45);
    const next = apply(s, moveOf(s, 'd4'));
    assert.equal(toText(next), 'b2,d4,f6 f2,b6 b - -');
});

test('a pawn goes up to two steps, never through a block or over a pawn', () => {
    const s = fromText('a1,b2,c3,d6 e1,f2,g3,e4 w b2nw -');
    // From b2 (and staying there): not north through the block, not onto a1 or c3, and so not past them either.
    assert.deepEqual(reach(s, squareOf('b2')).map(nameOf), ['b1', 'c1', 'a2', 'b2', 'c2', 'd2', 'a3']);
});

test('a move sets a block beside the pawn; with the block breaker a block there can be broken once', () => {
    const plain = fromText('a1,b2,c3,d6 e1,f2,g3,e4 w b2nw -');
    assert.ok(legalTexts(plain).includes('b2e'));
    assert.ok(!legalTexts(plain).some((move) => move.includes('x')));
    const breaker = fromText('a1,b2,c3,d6 e1,f2,g3,e4 w b2nw 11');
    assert.ok(legalTexts(breaker).includes('b2xn'));
    const broken = apply(breaker, moveOf(breaker, 'b2xn'));
    assert.equal(toText(broken), 'a1,b2,c3,d6 e1,f2,g3,e4 b - 01');
    assert.ok(!legalTexts(apply(broken, moveOf(broken, 'e1n'))).some((move) => move.includes('x')));
});

test('the game ends once no area holds both sides\' pawns, counted by squares, then by the largest area', () => {
    const s = fromText(ALMOST_OVER);
    assert.equal(outcome(s), null);
    const over = apply(s, moveOf(s, 'd6-d7e'));
    assert.deepEqual(outcome(over), { result: '1-0', reason: 'territory' });
    assert.deepEqual(score(over).squares, [28, 21]);
    assert.deepEqual(legalTexts(over), []);
    assert.ok(evaluate(over) >= WIN);
});

test('the search finds the move that ends the game in its favour', () => {
    const result = search(fromText(ALMOST_OVER), { time: 2000 });
    assert.equal(nameOf(result.move.to) + result.move.dir, 'd7e');
    assert.ok(result.value >= WIN);
});
