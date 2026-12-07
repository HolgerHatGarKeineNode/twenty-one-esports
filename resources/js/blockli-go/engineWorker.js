/*
 * The worker of Blockli Go practice (practice.js): a bot's move or the tip button's search, off the page's thread, so
 * the board stays responsive while the Whale thinks. One message in, one out, matched by `id`:
 * `{ id, type: 'bot', bot, position }` answers `{ id, move }` (the server's text of a move);
 * `{ id, type: 'advice', position }` answers `{ id, advice }` (tips.js adviceFor).
 */
import { botMove } from './bots.js';
import { fromText, search } from './engine.js';
import { adviceFor } from './tips.js';

/** How long the tip button's search runs, in ms. */
const ADVICE_MS = 1200;

self.addEventListener('message', ({ data }) => {
    try {
        if (data.type === 'bot') {
            self.postMessage({ id: data.id, move: botMove(data.bot, data.position) });
        } else {
            self.postMessage({ id: data.id, advice: adviceFor(data.position, search(fromText(data.position), { time: ADVICE_MS })) });
        }
    } catch (error) {
        self.postMessage({ id: data.id, error: String(error?.message ?? error) });
    }
});
