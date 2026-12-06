/**
 * The DM dialog of resources/js/nostrBar.js, opened for one recipient after
 * another (the /mining cards): a send still running when another recipient's
 * dialog opens goes out with the text it started with, and its outcome never
 * lands in the other dialog. Run by tests/Nostr/DirectMessageTest.php.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';

globalThis.document = { addEventListener() {} };
globalThis.window = { nostr: { getPublicKey: async () => 'a'.repeat(64), signEvent: async (event) => event } };
const { nostrBar } = await import('../../resources/js/nostrBar.js');

class DirectMessageRefused extends Error {}

/** A bar whose sends resolve only when the test releases them. */
function barWithHeldSends() {
    const sent = [];
    const held = [];
    const bar = nostrBar({
        me: 'a'.repeat(64),
        loadDirectMessage: async () => ({
            DirectMessageRefused,
            sendDirectMessage: (message) => new Promise((resolve) => {
                sent.push({ recipient: message.recipient, content: message.content });
                held.push(() => resolve({ format: 'nip17', delivered: 1 }));
            }),
        }),
    });
    bar.$nextTick = (callback) => callback();
    bar.$refs = {};
    bar.label = (key) => key;

    return { bar, sent, held, until: async (count) => { while (held.length < count) await new Promise((r) => setTimeout(r, 1)); } };
}

test('a send still running when the next card opens goes to its own recipient with its own text, and leaves the next dialog alone', async () => {
    const { bar, sent, held, until } = barWithHeldSends();

    bar.openDm({ pubkey: 'A', name: 'Ana', text: 'draft for Ana' });
    const sending = bar.sendDm();
    bar.close();
    bar.openDm({ pubkey: 'B', name: 'Ben', text: 'draft for Ben' });
    await until(1);
    held[0]();
    await sending;

    assert.deepEqual(sent, [{ recipient: 'A', content: 'draft for Ana' }]);
    assert.equal(bar.dmName, 'Ben');
    assert.equal(bar.dmStep, 'idle');
    assert.equal(bar.dmText, 'draft for Ben');
});

test('the dialog that sent shows the outcome and clears its text', async () => {
    const { bar, sent, held, until } = barWithHeldSends();

    bar.openDm({ pubkey: 'A', name: 'Ana', text: 'draft for Ana' });
    const sending = bar.sendDm();
    await until(1);
    held[0]();
    await sending;

    assert.deepEqual(sent, [{ recipient: 'A', content: 'draft for Ana' }]);
    assert.equal(bar.dmStep, 'sent');
    assert.equal(bar.dmText, '');
});
