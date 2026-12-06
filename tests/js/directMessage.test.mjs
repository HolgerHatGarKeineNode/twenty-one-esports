/**
 * Player-to-player DMs (resources/js/directMessage.js) against fake relays
 * and key-backed signers: NIP-17 to the recipient's DM relays when they have
 * a `10050`, NIP-04 only when every relay answered and they have none, a
 * signer without NIP-44 refused instead of downgraded, refused when nothing
 * fits, and the outbox hop (NIP-65) for a `10050` the lookup relays lack.
 * The recipient opens what was sent with their own key. Run by tests/Nostr/DirectMessageTest.php.
 */
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { finalizeEvent, generateSecretKey, getPublicKey } from 'nostr-tools/pure';
import * as nip04 from 'nostr-tools/nip04';
import * as nip44 from 'nostr-tools/nip44';
import { DirectMessageRefused, sendDirectMessage, sendDirectMessages } from '../../resources/js/directMessage.js';
import { unwrapMessage } from '../../resources/js/nostrChat.js';

function keySigner(secret, { with44 = true, with04 = true } = {}) {
    const signer = { getPublicKey: async () => getPublicKey(secret), signEvent: async (draft) => finalizeEvent(draft, secret) };
    if (with44) {
        signer.nip44 = {
            encrypt: async (pubkey, text) => nip44.encrypt(text, nip44.getConversationKey(secret, pubkey)),
            decrypt: async (pubkey, text) => nip44.decrypt(text, nip44.getConversationKey(secret, pubkey)),
        };
    }
    if (with04) {
        signer.nip04 = { encrypt: async (pubkey, text) => nip04.encrypt(secret, pubkey, text) };
    }

    return signer;
}

const aliceSecret = generateSecretKey();
const alice = getPublicKey(aliceSecret);
const erinSecret = generateSecretKey();
const erin = getPublicKey(erinSecret);

function signed(secret, kind, tags) {
    return finalizeEvent({ kind, tags, content: '', created_at: 1_700_000_000 }, secret);
}

/** Fake relays; every EVENT any socket gets is recorded in `sent` and answered OK true, every REQ in `reqs`. */
function fakeSockets(relays, sent, reqs = []) {
    return class FakeSocket {
        constructor(url) {
            this.url = url;
            this.behaviour = relays[url] ?? { events: [], eose: true };
            queueMicrotask(() => (this.behaviour.down ? this.onerror?.({}) : this.onopen?.()));
        }

        send(text) {
            const frame = JSON.parse(text);
            const reply = (data) => queueMicrotask(() => this.onmessage?.({ data: JSON.stringify(data) }));

            if (frame[0] === 'REQ') {
                reqs.push({ url: this.url, filters: frame.slice(2) });
                const kinds = frame.slice(2).flatMap((filter) => filter.kinds ?? []);
                for (const event of this.behaviour.events ?? []) {
                    if (kinds.includes(event.kind)) reply(['EVENT', frame[1], event]);
                }
                if (this.behaviour.eose) reply(['EOSE', frame[1]]);
            } else if (frame[0] === 'EVENT') {
                sent.push({ url: this.url, event: frame[1] });
                reply(['OK', frame[1].id, true, '']);
            }
        }

        close() {}
    };
}

const erinDmList = signed(erinSecret, 10050, [['relay', 'wss://erin-dm.example']]);
const erinRelayList = signed(erinSecret, 10002, [['r', 'wss://erin-inbox.example', 'read'], ['r', 'ws://erin-outbox', 'write']]);
const aliceDmList = signed(aliceSecret, 10050, [['relay', 'wss://alice-dm.example']]);

test('recipient with a DM relay list: NIP-17 to those relays, a copy to the sender, and erin reads it', async () => {
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [erinDmList, erinRelayList, aliceDmList], eose: true } }, sent);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'gg, rematch tomorrow?', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl, timeoutMs: 200 } });

    assert.equal(result.format, 'nip17');
    const toErin = sent.filter((s) => s.event.tags.some((t) => t[0] === 'p' && t[1] === erin));
    const toAlice = sent.filter((s) => s.event.tags.some((t) => t[0] === 'p' && t[1] === alice));
    assert.deepEqual(toErin.map((s) => s.url).sort(), ['ws://lookup', 'wss://erin-dm.example/']);
    assert.deepEqual(toAlice.map((s) => s.url), ['wss://alice-dm.example/']);
    assert.ok(sent.every((s) => s.event.kind === 1059));

    const rumor = await unwrapMessage(keySigner(erinSecret), toErin[0].event, erin);
    assert.equal(rumor.pubkey, alice);
    assert.equal(rumor.content, 'gg, rematch tomorrow?');
    assert.deepEqual(rumor.tags, [['p', erin]]);
});

test('recipient without a DM relay list: NIP-04 kind 4 to their inbox, readable with their key', async () => {
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [erinRelayList], eose: true } }, sent);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl, timeoutMs: 200 } });

    assert.equal(result.format, 'nip04');
    assert.ok(sent.every((s) => s.event.kind === 4 && s.event.pubkey === alice));
    assert.deepEqual(sent.map((s) => s.url).sort(), ['ws://lookup', 'wss://erin-inbox.example/']);
    assert.deepEqual(sent[0].event.tags, [['p', erin]]);
    assert.equal(nip04.decrypt(erinSecret, alice, sent[0].event.content), 'hi');
});

test('a signer without NIP-44 is no longer downgraded to NIP-04 when the recipient has a DM relay list: nothing goes out', async () => {
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [erinDmList, erinRelayList], eose: true } }, sent);

    await assert.rejects(
        sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret, { with44: false }), relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl, timeoutMs: 200 } }),
        (error) => error instanceof DirectMessageRefused && error.code === 'no_nip44',
    );
    assert.deepEqual(sent, []);
});

test('refused, with nothing sent: no encryption at all; no DM list and no NIP-04; no NIP-44 and no relay answered', async () => {
    const cases = [
        [{ 'ws://lookup': { events: [erinRelayList], eose: true } }, keySigner(aliceSecret, { with44: false, with04: false }), 'no_encryption'],
        [{ 'ws://lookup': { events: [erinDmList], eose: true } }, keySigner(aliceSecret, { with44: false, with04: false }), 'no_nip44'],
        [{ 'ws://lookup': { events: [erinRelayList], eose: true } }, keySigner(aliceSecret, { with04: false }), 'no_dm_relays'],
        [{ 'ws://lookup': { down: true } }, keySigner(aliceSecret, { with44: false }), 'no_nip44'],
    ];

    for (const [relays, signer, code] of cases) {
        const sent = [];
        await assert.rejects(
            sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer, relays: ['ws://lookup'], options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 } }),
            (error) => error instanceof DirectMessageRefused && error.code === code,
        );
        assert.deepEqual(sent, [], code);
    }
});

test('no relay answered the lookup but the signer has NIP-44: NIP-17 to the fallback relays', async () => {
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { down: true }, 'ws://fallback': { events: [], eose: false } }, sent);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup', 'ws://fallback'], options: { WebSocketImpl, timeoutMs: 100 } });

    assert.equal(result.format, 'nip17');
    assert.ok(sent.every((s) => s.event.kind === 1059 && s.url === 'ws://fallback'));
});

test('an empty message or one to oneself is refused', async () => {
    await assert.rejects(sendDirectMessage({ sender: alice, recipient: erin, content: '   ', signer: keySigner(aliceSecret), relays: [] }), (error) => error.code === 'empty');
    await assert.rejects(sendDirectMessage({ sender: alice, recipient: alice, content: 'x', signer: keySigner(aliceSecret), relays: [] }), (error) => error.code === 'self');
});

/*
 * P45 security audit F3, after the auditor's probe_dm_route.mjs: before the fix a lookup that only
 * some relays answered decided "no DM relay list" and sent NIP-04 without asking.
 */
test('audit F3: the relay holding the DM relay list is down, the other answers: NIP-17, never NIP-04', async () => {
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://a': { down: true }, 'ws://b': { events: [erinRelayList], eose: true } }, sent);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://a', 'ws://b'], allowNip04: true, options: { WebSocketImpl, timeoutMs: 200 } });

    assert.equal(result.format, 'nip17');
    assert.ok(sent.length > 0 && sent.every((s) => s.event.kind === 1059));
});

test('audit F3: NIP-04 is never sent without the sender agreeing, and says why', async () => {
    for (const [relays, signer, reason] of [
        [{ 'ws://lookup': { events: [erinRelayList], eose: true } }, keySigner(aliceSecret), 'no_dm_relays'],
        [{ 'ws://lookup': { events: [erinRelayList], eose: true } }, keySigner(aliceSecret, { with44: false }), 'no_dm_relays'],
    ]) {
        const sent = [];
        let signed = 0;
        const counting = { ...signer, signEvent: async (draft) => { signed++; return signer.signEvent(draft); } };
        await assert.rejects(
            sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: counting, relays: ['ws://lookup'], options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 } }),
            (error) => error instanceof DirectMessageRefused && error.code === 'confirm_nip04' && error.reason === reason,
        );
        assert.equal(signed, 0, reason);
        assert.deepEqual(sent, [], reason);
    }
});

/*
 * P1 of the clan applications plan (user, 2026-10-04: "Die veraltete am besten sperren und nur
 * verwenden, wenn das Profil dafür nicht ausgelegt ist (weil INBOX-Relay fehlt)"): a recipient
 * who names DM relays (10050) never gets a kind 4, whatever the signer can, whatever the sender
 * agreed to; a signer without NIP-44 is refused instead of downgraded.
 */
test('a recipient with a DM relay list never gets a kind 4, for any signer, even with allowNip04', async () => {
    // A list whose only relay is no websocket URL still says "I read NIP-17".
    const unusable = signed(erinSecret, 10050, [['relay', 'erin-dm.example']]);
    for (const list of [erinDmList, unusable]) {
        for (const capabilities of [{}, { with44: false }, { with04: false }, { with44: false, with04: false }]) {
            const sent = [];
            const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [list, erinRelayList], eose: true } }, sent);
            try {
                await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret, capabilities), relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl, timeoutMs: 200 } });
            } catch (error) {
                assert.ok(error instanceof DirectMessageRefused, String(error));
            }
            assert.ok(sent.every((s) => s.event.kind === 1059), JSON.stringify(capabilities) + ' ' + JSON.stringify(list.tags));
        }
    }
});

test('a signer without NIP-44 is refused with no_nip44, not downgraded: recipient with a DM relay list, or a lookup nobody answered', async () => {
    for (const relays of [{ 'ws://lookup': { events: [erinDmList, erinRelayList], eose: true } }, { 'ws://lookup': { down: true } }]) {
        const sent = [];
        let signedCount = 0;
        const signer = keySigner(aliceSecret, { with44: false });
        const counting = { ...signer, signEvent: async (draft) => { signedCount++; return signer.signEvent(draft); } };
        await assert.rejects(
            sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: counting, relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 } }),
            (error) => error instanceof DirectMessageRefused && error.code === 'no_nip44',
        );
        assert.equal(signedCount, 0);
        assert.deepEqual(sent, []);
    }
});

test('a signer without NIP-44 still reaches a recipient with no DM relay list by NIP-04, after the yes', async () => {
    const sent = [];
    const relays = { 'ws://lookup': { events: [erinRelayList], eose: true } };
    const signer = keySigner(aliceSecret, { with44: false });
    await assert.rejects(
        sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer, relays: ['ws://lookup'], options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 } }),
        (error) => error.code === 'confirm_nip04' && error.reason === 'no_dm_relays',
    );
    assert.deepEqual(sent, []);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer, relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 } });
    assert.equal(result.format, 'nip04');
    assert.ok(sent.length > 0 && sent.every((s) => s.event.kind === 4));
});

test('sendDirectMessages: one text to several recipients, each on its own route', async () => {
    const finnSecret = generateSecretKey();
    const finn = getPublicKey(finnSecret);
    const finnRelayList = signed(finnSecret, 10002, [['r', 'ws://finn-inbox', 'read']]);
    const relays = { 'ws://lookup': { events: [erinDmList, erinRelayList, finnRelayList, aliceDmList], eose: true } };

    // NIP-44 signer: erin gets NIP-17, finn (no 10050) waits for a yes, then gets NIP-04.
    let sent = [];
    const seen = [];
    let results = await sendDirectMessages({ sender: alice, recipients: [erin, finn, erin], content: 'Application: chess, EU evenings', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 }, onResult: (r) => seen.push(r.recipient) });
    assert.deepEqual(results.map((r) => [r.recipient, r.status, r.format ?? r.reason]), [[erin, 'sent', 'nip17'], [finn, 'confirm', 'no_dm_relays']]);
    assert.deepEqual(seen, [erin, finn]);
    assert.ok(sent.every((s) => s.event.kind === 1059));

    sent = [];
    results = await sendDirectMessages({ sender: alice, recipients: [finn], content: 'x', signer: keySigner(aliceSecret), relays: ['ws://lookup'], allowNip04: [finn], options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 } });
    assert.deepEqual(results.map((r) => [r.status, r.format]), [['sent', 'nip04']]);

    // Signer without NIP-44: erin is refused, never downgraded.
    sent = [];
    results = await sendDirectMessages({ sender: alice, recipients: [erin], content: 'x', signer: keySigner(aliceSecret, { with44: false }), relays: ['ws://lookup'], allowNip04: [erin], options: { WebSocketImpl: fakeSockets(relays, sent), timeoutMs: 200 } });
    assert.deepEqual(results.map((r) => [r.status, r.code]), [['refused', 'no_nip44']]);
    assert.deepEqual(sent, []);

    // A signer that fails stops the run: the rest stays pending.
    const failing = { ...keySigner(aliceSecret), signEvent: async () => { throw new Error('declined'); } };
    results = await sendDirectMessages({ sender: alice, recipients: [erin, finn], content: 'x', signer: failing, relays: ['ws://lookup'], options: { WebSocketImpl: fakeSockets(relays, []), timeoutMs: 200 } });
    assert.deepEqual(results.map((r) => r.status), ['error', 'pending']);
});

/*
 * DM audit leftovers (2026-10-04). (a) "Sent" must mean a relay of the recipient's DM relay list took the
 * wrap: the fallback relays the bar also publishes to do not count while the recipient names usable DM
 * relays. (b) A 10050 is signed by the recipient, not by the league: the browser connects only to public
 * `wss://` relays (or configured ones) of it, at most five, the same filter the chats apply
 * (resources/js/dmInbox.js, inboxRelaysOf).
 */
test('audit (a): the recipient\'s DM relays all refuse or are down: delivered is 0, though the fallback relay took it', async () => {
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [erinDmList, erinRelayList], eose: true }, 'wss://erin-dm.example/': { down: true } }, sent);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl, timeoutMs: 200 } });

    assert.equal(result.format, 'nip17');
    // The fallback still gets its copy, it just does not count as delivered.
    assert.ok(sent.some((s) => s.url === 'ws://lookup' && s.event.tags.some((t) => t[0] === 'p' && t[1] === erin)));
    assert.equal(result.delivered, 0);

    const [row] = await sendDirectMessages({ sender: alice, recipients: [erin], content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl: fakeSockets({ 'ws://lookup': { events: [erinDmList, erinRelayList], eose: true }, 'wss://erin-dm.example/': { down: true } }, []), timeoutMs: 200 } });
    assert.equal(row.status, 'unsent');
});

test('audit (a): delivered counts the recipient\'s DM relays only; without usable ones, the fallback relays count', async () => {
    const twoInboxes = signed(erinSecret, 10050, [['relay', 'wss://erin-dm.example'], ['relay', 'wss://erin-dm2.example']]);
    let WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [twoInboxes], eose: true }, 'ws://fallback': { events: [], eose: true }, 'wss://erin-dm2.example/': { down: true } }, []);
    let result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup', 'ws://fallback'], options: { WebSocketImpl, timeoutMs: 200 } });
    assert.equal(result.delivered, 1);

    // A 10050 whose only relay is not a public wss:// URL: NIP-17 to the fallback relays, and those count.
    const privateOnly = signed(erinSecret, 10050, [['relay', 'ws://10.0.0.5']]);
    WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [privateOnly], eose: true } }, []);
    result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl, timeoutMs: 200 } });
    assert.equal(result.format, 'nip17');
    assert.equal(result.delivered, 1);
});

test('audit (b): a DM relay list reaches the browser only as public wss:// relays (or configured ones), at most five, for recipient and sender', async () => {
    const crowded = signed(erinSecret, 10050, [
        ['relay', 'ws://10.0.0.5'], ['relay', 'wss://localhost'], ['relay', 'wss://192.168.1.2'], ['relay', 'ws://plain.example'],
        ...['a', 'b', 'c', 'd', 'e', 'f'].map((n) => ['relay', `wss://${n}.example`]),
        ['relay', 'ws://lookup'],
    ]);
    const aliceCrowded = signed(aliceSecret, 10050, [['relay', 'wss://alice-dm.example'], ['relay', 'ws://127.0.0.1:7777']]);
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [crowded, aliceCrowded], eose: true } }, sent);

    await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl, timeoutMs: 200 } });

    const toErin = [...new Set(sent.filter((s) => s.event.tags.some((t) => t[0] === 'p' && t[1] === erin)).map((s) => s.url))].sort();
    const toAlice = [...new Set(sent.filter((s) => s.event.tags.some((t) => t[0] === 'p' && t[1] === alice)).map((s) => s.url))].sort();
    // The first five usable ones (f is the sixth; the configured lookup relay, named last, gets its copy as the
    // fallback); nothing private, plain or local.
    assert.deepEqual(toErin, ['ws://lookup', 'wss://a.example/', 'wss://b.example/', 'wss://c.example/', 'wss://d.example/', 'wss://e.example/']);
    assert.deepEqual(toAlice, ['wss://alice-dm.example/']);
});

/*
 * The outbox way (owner, 2026-12-06: "Wenn DM musst du auf das OUTBOX INBOX Modell achten! Damit die DMs
 * auch ankommen!"): a 10050 published only on its author's NIP-65 write relays is found there in a second
 * hop, for the recipient and for the sender's own copy. Only an answer from every relay of both hops makes
 * a missing 10050 a fact.
 */
const erinOutboxList = signed(erinSecret, 10002, [['r', 'ws://erin-inbox', 'read'], ['r', 'wss://erin-outbox.example', 'write']]);

const toWhom = (sent, pubkey) => sent.filter((s) => s.event.tags.some((t) => t[0] === 'p' && t[1] === pubkey));

test('outbox (a): the recipient\'s DM relay list is only on their write relay: NIP-17 to the inbox it names, and erin reads it', async () => {
    const sent = [];
    const reqs = [];
    const WebSocketImpl = fakeSockets({
        'ws://lookup': { events: [erinOutboxList, aliceDmList], eose: true },
        'wss://erin-outbox.example/': { events: [erinDmList], eose: true },
    }, sent, reqs);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'gg', signer: keySigner(aliceSecret), relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl, timeoutMs: 200 } });

    assert.equal(result.format, 'nip17');
    assert.equal(result.delivered, 1);
    assert.ok(sent.every((s) => s.event.kind === 1059));
    assert.deepEqual(toWhom(sent, erin).map((s) => s.url).sort(), ['ws://lookup', 'wss://erin-dm.example/']);
    assert.deepEqual(reqs.filter((r) => r.url === 'wss://erin-outbox.example/').map((r) => r.filters), [[{ kinds: [10050], authors: [erin] }]]);

    const rumor = await unwrapMessage(keySigner(erinSecret), toWhom(sent, erin).find((s) => s.url === 'wss://erin-dm.example/').event, erin);
    assert.equal(rumor.content, 'gg');
});

test('outbox (b): a relay list and no DM relay list anywhere, every relay of both hops answered: NIP-04 waits for the yes; at most five public write relays asked', async () => {
    const crowded = signed(erinSecret, 10002, [
        ['r', 'ws://erin-inbox', 'read'],
        ['r', 'ws://10.0.0.5', 'write'], ['r', 'wss://localhost'], ['r', 'ws://plain.example', 'write'],
        ...['a', 'b', 'c', 'd', 'e', 'f'].map((n) => ['r', `wss://${n}.example`, 'write']),
    ]);
    const sent = [];
    const reqs = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [crowded], eose: true } }, sent, reqs);

    await assert.rejects(
        sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl, timeoutMs: 200 } }),
        (error) => error instanceof DirectMessageRefused && error.code === 'confirm_nip04' && error.reason === 'no_dm_relays',
    );
    assert.deepEqual(sent, []);
    assert.deepEqual(reqs.map((r) => r.url).filter((url) => url !== 'ws://lookup').sort(), ['wss://a.example/', 'wss://b.example/', 'wss://c.example/', 'wss://d.example/', 'wss://e.example/']);
});

test('outbox (c): the recipient\'s write relay stays silent: their DM relay list is unknown, NIP-17 to the fallback relays, never NIP-04', async () => {
    const sent = [];
    const WebSocketImpl = fakeSockets({
        'ws://lookup': { events: [erinOutboxList, aliceDmList], eose: true },
        'wss://erin-outbox.example/': { events: [], eose: false },
    }, sent);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl, timeoutMs: 100 } });

    assert.equal(result.format, 'nip17');
    assert.ok(sent.length > 0 && sent.every((s) => s.event.kind === 1059));
    assert.deepEqual(toWhom(sent, erin).map((s) => s.url), ['ws://lookup']);
    assert.equal(result.delivered, 1);
});

test('outbox (d): the sender\'s own DM relay list is only on their write relay: the copy goes to the inbox it names', async () => {
    const aliceOutboxList = signed(aliceSecret, 10002, [['r', 'wss://alice-outbox.example', 'write']]);
    const sent = [];
    const reqs = [];
    const WebSocketImpl = fakeSockets({
        'ws://lookup': { events: [erinDmList, aliceOutboxList], eose: true },
        'wss://alice-outbox.example/': { events: [aliceDmList], eose: true },
    }, sent, reqs);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], options: { WebSocketImpl, timeoutMs: 200 } });

    assert.equal(result.format, 'nip17');
    assert.deepEqual(toWhom(sent, alice).map((s) => s.url), ['wss://alice-dm.example/']);
    assert.deepEqual(reqs.filter((r) => r.url === 'wss://alice-outbox.example/').map((r) => r.filters), [[{ kinds: [10050], authors: [alice] }]]);
});

test('a kind 4 never goes to a private or plain ws:// read relay of a foreign relay list, and to five at most', async () => {
    const crowded = signed(erinSecret, 10002, [
        ['r', 'ws://10.0.0.5', 'read'], ['r', 'wss://localhost', 'read'], ['r', 'ws://plain.example', 'read'],
        ...['a', 'b', 'c', 'd', 'e', 'f'].map((x) => ['r', `wss://${x}.example`, 'read']),
    ]);
    const sent = [];
    const WebSocketImpl = fakeSockets({ 'ws://lookup': { events: [crowded], eose: true } }, sent);

    const result = await sendDirectMessage({ sender: alice, recipient: erin, content: 'hi', signer: keySigner(aliceSecret), relays: ['ws://lookup'], allowNip04: true, options: { WebSocketImpl, timeoutMs: 200 } });

    assert.equal(result.format, 'nip04');
    assert.deepEqual(sent.map((s) => s.url).sort(), ['ws://lookup', ...['a', 'b', 'c', 'd', 'e'].map((x) => `wss://${x}.example/`)]);
});
