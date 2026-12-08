/**
 * resources/js/blockli-go/tips.js: the tips of Blockli Go practice, by themselves after a move and from the tip button
 * (what kind of move, then roughly where, never the move). Run by tests/Unit/Board/BlockliGoPracticeScriptsTest.php;
 * runnable alone with `node --test tests/js/blockli-go`.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { apply, fromText, moveOf, search, squareOf, toText } from '../../../resources/js/blockli-go/engine.js';
import { adviceFor, areaOf, autoTip, threatOf } from '../../../resources/js/blockli-go/tips.js';

/** The position after a move, as text. */
function after(text, move) {
    const s = fromText(text);

    return toText(apply(s, moveOf(s, move)));
}

const CORNER = 'b1,e3,d5,g6 f2,g3,e5,c6 w a2nw,b2nw,c1eb,c2ew -';

test('a block that closes off an area says so: for the player, or for the bot', () => {
    assert.deepEqual(autoTip({ before: CORNER, after: after(CORNER, 'b1-c2n'), move: 'b1-c2n', by: 'me', me: 0 }), { key: 'closed', squares: 6 });
    // The same corner with Black's pawn in it: White's block closes it off for Black.
    const theirs = 'e3,d5,g6,a7 b1,f2,g3,c6 w a2nw,b2nw,c1eb,c2ew -';
    assert.deepEqual(autoTip({ before: theirs, after: after(theirs, 'e3-c3s'), move: 'e3-c3s', by: 'me', me: 0 }), { key: 'gift', squares: 6 });
    // Played by the bot as Black, for himself.
    const bot = 'e3,d5,g6,a7 b1,f2,g3,c6 b a2nb,b2nb,c1ew,c2eb -';
    assert.deepEqual(autoTip({ before: bot, after: after(bot, 'b1-c2n'), move: 'b1-c2n', by: 'bot', me: 0 }), { key: 'sealed', squares: 6 });
});

test('the bot\'s next close-off is a threat; each tip comes up at most twice a game', () => {
    // Black (the bot) could close the corner around b1 with his next move.
    const position = 'e3,d5,g6,a7 b1,f2,g3,c6 w a2nw,b2nw,c1eb,c2ew -';
    assert.equal(threatOf(fromText(position), 1), 6);
    const before = 'e3,d5,g6,a7 b1,f2,g3,c6 b a2nw,b2nw,c1eb,c2ew,a6nw -';
    const tip = autoTip({ before, after: after(before, 'c6-d6n'), move: 'c6-d6n', by: 'bot', me: 0 });
    assert.equal(tip?.key, 'threat');
    assert.equal(autoTip({ before, after: after(before, 'c6-d6n'), move: 'c6-d6n', by: 'bot', me: 0, shown: { threat: 2 } }), null);
});

test('two pawns placed side by side get a word, spread out none', () => {
    const start = 'b2,f6 f2,b6 w - -';
    assert.deepEqual(autoTip({ before: start, after: after(start, 'b3'), move: 'b3', by: 'me', me: 0 }), { key: 'cluster' });
    assert.equal(autoTip({ before: start, after: after(start, 'd4'), move: 'd4', by: 'me', me: 0 }), null);
});

test('the bot\'s block breaker gets a word', () => {
    const before = 'a1,b2,c3,d6 e1,f2,g3,e4 b e1nw 11';
    assert.equal(autoTip({ before, after: after(before, 'e1xn'), move: 'e1xn', by: 'bot', me: 0 })?.key, 'broke');
});

test('the tip button names the kind of move and the part of the board, never the move', () => {
    assert.equal(areaOf(squareOf('a7')), 'upperLeft');
    assert.equal(areaOf(squareOf('d4')), 'centre');
    assert.equal(areaOf(squareOf('g1')), 'lowerRight');
    const almost = 'a1,b2,c3,d6 e1,f2,g3,e4 w d1ew,d2ew,d3ew,d4ew,d5ew,d6eb -';
    assert.deepEqual(adviceFor(almost, search(fromText(almost), { time: 1000 })), { kind: 'end', area: 'upperSide' });
    assert.equal(adviceFor(CORNER, search(fromText(CORNER), { time: 1000 })).kind, 'seal');
    assert.equal(adviceFor('b2,f6 f2,b6 w - -', search(fromText('b2,f6 f2,b6 w - -'), { time: 300 })).kind, 'place');
});
