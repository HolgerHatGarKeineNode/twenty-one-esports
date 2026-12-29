/**
 * The match dock (P5f, P7) on the client: the floating bar's tabs, panels and
 * "+N more", the sheet the header's "Aktionen" opens (one `open` state, so
 * opening one closes the other), fold, the numbers that
 * run down, and live updates. The tabs and their order come from the server
 * (resources/views/components/⚡match-dock.blade.php); this module only asks
 * for a new render.
 *
 * Live: the player's private channel (a notification, a game that started,
 * an invite that changed, a series that changed) and the public watch channel
 * of every chess game on the dock ask for `$refresh`. Without a websocket the
 * dock polls, and it polls slowly with one too, in case an event was missed.
 * The channel and the poll are the shell's one dispatcher (playerEvents.js),
 * shared with the cup badge and the bell. A
 * refresh waits while the pointer or the keyboard focus is inside the dock,
 * so a tab never moves under the player's hand (MatchDock.dc.html "Order").
 *
 * The panels live in the `panel` island: loaded when a tab is first opened,
 * reloaded on the next opening after the dock changed.
 */

import { subscribePlayerEvents } from './playerEvents.js';

const FOLD_KEY = 'esports.dock-folded';
const REFRESH_DEBOUNCE_MS = 250;

function storedFold() {
    try {
        return sessionStorage.getItem(FOLD_KEY);
    } catch {
        return null;
    }
}

function storeFold(folded) {
    try {
        sessionStorage.setItem(FOLD_KEY, folded ? '1' : '0');
    } catch {
        // Private mode: the fold lasts for this page only.
    }
}

/** Same as App\Support\Dock\OpenMatches::format(). */
export function formatLeft(ms, format, labels) {
    const left = Math.max(0, ms);
    if (format === 'clock') {
        const seconds = Math.ceil(left / 1000);

        return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
    }
    const minutes = Math.floor(left / 60000);
    const hours = Math.floor(minutes / 60);

    return hours > 0
        ? labels.hm.replace(':h', hours).replace(':m', String(minutes % 60).padStart(2, '0'))
        : labels.min.replace(':m', minutes);
}

export default function matchDock(config) {
    // The row tab watched for its width, and the watcher (outside Alpine's reactivity: DOM, not state).
    let rowTab = null;
    let rowObserver = null;
    let rowWidth = null;
    // The --dock-h this dock set for its tab on a page bar (reserveFloor), null while it set none.
    let reservedFloor = null;
    // The element that opened what is open (a tab, "+N more", the phone's bar, "Aktionen"): the focus goes back to it.
    let opener = null;

    return {
        open: null,
        folded: false,
        autoFolded: false,
        panelLeft: 0,
        pageBar: null,
        // The row of a page bar the tab sits in (`data-dock-row`): its bottom (before the lift above the tab bar) and height in px, or null.
        row: null,
        keyboard: false,
        chatOpen: false,
        inside: false,
        pending: false,
        panelsStale: false,
        announcement: '',
        offset: config.now - Date.now(),
        timers: [],
        // `endsAt` of every number seen still running, so reaching zero is noticed once.
        ahead: new Set(),
        listened: new Map(),
        busy: false,
        unsubscribe: null,
        debounce: null,

        init() {
            const stored = storedFold();
            // Nothing on the player: the dock starts folded (MatchDock.dc.html "Only waiting").
            this.folded = stored === null ? config.need === 0 : stored === '1';
            // Folded by that default, not by the player: unfold once something is on them.
            this.autoFolded = stored === null && this.folded;

            // The row tab's width makes room in its row (reserveRow), anew whenever it changes; once more when the tabs exist.
            rowObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(() => this.reserveRow()) : null;
            this.measure();
            this.$nextTick(() => this.measure());
            this.tick();
            this.timers.push(setInterval(() => {
                if (!document.hidden) {
                    this.tick();
                    this.measure();
                }
            }, 1000));
            // Removed in destroy(), with the watch channels: a wire:navigate swap brings a new dock.
            this.teardown = new AbortController();
            window.addEventListener('resize', () => this.measure(), { signal: this.teardown.signal });
            window.visualViewport?.addEventListener('resize', () => this.measure(), { signal: this.teardown.signal });

            // The player's channel and the slow poll come from the shell's one dispatcher (playerEvents.js, P3):
            // the batch reaches the dock, the cup badge and the bell in the same task, so they render in one request.
            this.unsubscribe = subscribePlayerEvents(config, () => {
                this.pending = true;
                clearTimeout(this.debounce);
                this.flush();
            });
            this.watchGames();
            if (!window.Echo && document.readyState !== 'complete') {
                window.addEventListener('load', () => this.watchGames(), { once: true, signal: this.teardown.signal });
            }
        },

        destroy() {
            this.timers.forEach((timer) => clearInterval(timer));
            clearTimeout(this.debounce);
            this.unsubscribe?.();
            this.teardown?.abort();
            rowObserver?.disconnect();
            document.documentElement.style.removeProperty('--dock-row-w');
            document.documentElement.style.removeProperty('--dock-h');
            // Stop listening, never leave: the next page's dock (or the page itself) may watch the same game.
            this.listened.forEach((handler, id) => window.Echo?.channel('game.' + id + '.watch').stopListening('.game.updated', handler));
            this.listened.clear();
        },

        /* ---------- open, close, fold ------------------------------------------------------------------- */

        toggle(what, el) {
            if (this.open === what) {
                this.close(false);

                return;
            }
            this.open = what;
            opener = el ?? (document.activeElement instanceof HTMLElement ? document.activeElement : null);
            window.dispatchEvent(new CustomEvent('dock-toggle', { detail: true }));

            if (what.startsWith('item:')) {
                this.placePanel(el);
                const key = what.slice(5);
                if (this.panelsStale || !this.$root.querySelector(`[data-panel="${key}"]`)) {
                    this.panelsStale = false;
                    this.$wire.$island('panel').$refresh().then(() => this.tick());
                }
            }
            if (what === 'sheet') {
                this.$nextTick(() => this.$refs.sheetClose?.focus());
            }
        },

        close(returnFocus) {
            if (this.open === null) return;
            const was = this.open;
            this.open = null;
            window.dispatchEvent(new CustomEvent('dock-toggle', { detail: false }));
            if (returnFocus) {
                const selector = was.startsWith('item:')
                    ? `[data-dock-tab="${was.slice(5)}"]`
                    : was === 'more'
                      ? '[data-test=dock-more-button]'
                      : was === 'sheet'
                        ? '[data-test=dock-slot-button], [data-test=nav-actions], [data-test=tab-actions], [data-test=dock-mobile-bar], [data-test=dock-bar-tab], [data-test=dock-row-tab]'
                        : null;
                // The opener first, if it is still on screen; else the first visible way in of what was open.
                const shown = (el) => !!el && el.isConnected && el.getClientRects().length > 0;
                const target = shown(opener) && (!selector || opener.matches(selector)) ? opener : selector && [...document.querySelectorAll(selector)].find(shown);
                target?.focus();
            }
            opener = null;
        },

        /**
         * The header's and the tab bar's "Aktionen" (ActionDock.dc.html, ActionDockPhone.dc.html): the dock, a panel
         * under the header from 1024 px and a sheet over the tab bar below. Nothing open: the link's own page.
         */
        openFromHeader() {
            if (Number(this.$root.dataset.open || 0) === 0 && this.$root.dataset.cup !== '1') return false;
            this.toggle('sheet');

            return true;
        },

        /**
         * Whether what is open belongs to the floating bar (a tab's panel, "+N more"): a click outside the bar closes
         * only that, never the sheet the header's "Aktionen" opened with the same click.
         */
        ownsOpen() {
            return this.open === 'more' || !!this.open?.startsWith('item:');
        },

        /** The chat sheet opened or closed: the two sheets close each other (P5f), and the tab follows its bar. */
        chatToggled(open) {
            this.chatOpen = open;
            if (open) this.close(false);
            requestAnimationFrame(() => this.measure());
        },

        fold() {
            this.folded = !this.folded;
            this.autoFolded = false;
            storeFold(this.folded);
            if (this.folded) this.close(false);
        },

        /** The panel rises from its tab, kept inside the viewport. */
        placePanel(tab) {
            const bar = this.$refs.bar?.getBoundingClientRect();
            const box = tab.getBoundingClientRect();
            if (!bar) return;
            const width = 360;
            const left = Math.min(box.left, window.innerWidth - 16 - width);
            this.panelLeft = Math.round(Math.max(16, left) - bar.left);
        },

        /** Left and right arrows move between tabs (a tab list without roving tabindex). */
        step(direction, event) {
            const tabs = [...this.$root.querySelectorAll('[data-dock-tab]')].filter((el) => el.getClientRects().length > 0);
            const index = tabs.indexOf(document.activeElement);
            if (index === -1) return;
            event.preventDefault();
            tabs[(index + direction + tabs.length) % tabs.length].focus();
        },

        leaveFocus(event) {
            if (!event.currentTarget.contains(event.relatedTarget)) {
                this.inside = false;
                this.flush();
            }
        },

        /* ---------- where the dock sits ------------------------------------------------------------------- */

        /**
         * A page that owns the bottom edge marks its bar with `data-page-bar`
         * (the daily move bar, the chat sheet, the match room's score bar);
         * the dock then folds into a 44 px tab on the top edge of the highest
         * visible one. A bar that offers its row (`data-dock-row`: the closed
         * chat sheet) takes the tab beside it instead, at the row's left end
         * and as tall as the row (DerCaddy, 2026-10-10: "nebeneinander"); the
         * row leaves it room (--dock-row-w). The keyboard open on a phone
         * hides the dock.
         */
        measure() {
            let top = null;
            document.querySelectorAll('[data-page-bar]').forEach((bar) => {
                // Only a bar fixed to the bottom owns it: from lg Blockli's bar heads the board's side column, and taken for a
                // page bar it grew the root's scroll-padding-bottom to about 270 px (BitcoinCaddy, PR #8).
                if (bar.getClientRects().length === 0 || getComputedStyle(bar).position !== 'fixed') return;
                const rect = bar.getBoundingClientRect();
                if (rect.height > 0 && (top === null || rect.top < top)) top = rect.top;
            });
            this.pageBar = top === null ? null : Math.max(0, Math.round(window.innerHeight - top));
            const bar = [...document.querySelectorAll('[data-dock-row]')].find((el) => el.getBoundingClientRect().height > 0);
            const row = bar?.getBoundingClientRect();
            // The row's place without the lift above the tab bar: the tab has the same `translate` and slides with its bar (focus
            // mode, revamp-league.css), so a measure in mid-slide reads the same place. Both rects move together, the offset stays.
            const owner = bar?.closest('[data-page-bar]') ?? bar;
            this.row = row ? { bottom: Math.round((parseFloat(getComputedStyle(owner).bottom) || 0) + owner.getBoundingClientRect().bottom - row.bottom), height: Math.round(row.height) } : null;
            // Whether the chat sheet is open, from its bar: a refresh of the dock runs init() anew, and the event is gone by then.
            if (bar) this.chatOpen = bar.getAttribute('aria-expanded') === 'true';
            this.reserveRow();
            this.reserveFloor();

            const viewport = window.visualViewport;
            this.keyboard = !!viewport && viewport.height < window.innerHeight * 0.7;
        },

        /**
         * The tab on a page bar (the match room's score bar, the daily move bar) stands 44 px above the bar's top edge, so
         * whatever ends above the bars (the room chat: --dock-h, app.css) ends above the tab too, measured, not guessed:
         * a taller score bar (2026-10-11, the draw decider) put the tab on the room chat's field. Unset without that tab.
         */
        reserveFloor() {
            const tab = this.$root.querySelector('[data-test=dock-bar-tab]');
            const shows = !!tab && this.pageBar !== null && !this.row && !this.keyboard && !this.chatOpen;
            const tabbar = parseFloat(getComputedStyle(document.body).paddingBottom) || 0;
            const floor = shows ? Math.max(0, this.pageBar + 44 - tabbar) : null;
            if (floor === reservedFloor) return;
            reservedFloor = floor;
            if (floor === null) document.documentElement.style.removeProperty('--dock-h');
            else document.documentElement.style.setProperty('--dock-h', floor + 'px');
        },

        /**
         * The room the row tab takes in its row: its width, 0 while it is hidden (the chat sheet open, no row). Watched,
         * so a new number or label resizes the room at once; a tab rendered later (the first open match) is picked up here.
         */
        reserveRow() {
            // Looked up, not a $ref: Alpine keeps the refs it saw at first access, and the tab may come with a later refresh.
            const tab = this.$root.querySelector('[data-dock-row-tab]');
            if (tab !== rowTab) {
                rowObserver?.disconnect();
                rowTab = tab;
                if (tab) rowObserver?.observe(tab);
            }
            const width = tab ? Math.round(tab.getBoundingClientRect().width) : 0;
            if (width === rowWidth) return;
            rowWidth = width;
            document.documentElement.style.setProperty('--dock-row-w', width + 'px');
        },

        /* ---------- numbers that run down ----------------------------------------------------------------- */

        tick() {
            const now = Date.now() + this.offset;
            this.$root.querySelectorAll('[data-tick]').forEach((el) => {
                const tick = JSON.parse(el.dataset.tick);
                const left = tick.endsAt - now;
                // A number that runs out on this page ends a phase (a check-in opens, a series starts): render again, once per moment.
                if (left > 0) {
                    this.ahead.add(tick.endsAt);
                } else if (this.ahead.delete(tick.endsAt)) {
                    this.requestRefresh();
                }
                const text = formatLeft(left, tick.format, config.labels);
                el.textContent = el.dataset.suffix ? el.dataset.suffix.replace(':left', text) : text;
                // Inline, so it wins over whichever text colour the server rendered.
                el.style.color = left < tick.redUnder ? 'var(--color-loss)' : '';
            });
            this.$root.querySelectorAll('[data-fuse]').forEach((el) => {
                const tick = JSON.parse(el.dataset.fuse);
                const share = Math.max(0, Math.min(1, (tick.endsAt - now) / tick.total));
                el.style.width = el.classList.contains('dk-fuse') ? `calc((100% - 3px) * ${share})` : `${share * 100}%`;
                el.style.background = tick.endsAt - now < tick.redUnder ? 'var(--color-loss)' : '';
            });
        },

        /* ---------- live ---------------------------------------------------------------------------------- */

        /** The watch channel of every chess game on the dock: a move there turns its tab. */
        watchGames() {
            if (!window.Echo) return;
            const ids = new Set([...this.$root.querySelectorAll('[data-dock-game]')].map((el) => el.dataset.dockGame));
            ids.forEach((id) => {
                if (this.listened.has(id)) return;
                const handler = () => this.requestRefresh();
                window.Echo.channel('game.' + id + '.watch').listen('.game.updated', handler);
                this.listened.set(id, handler);
            });
            this.listened.forEach((handler, id) => {
                if (ids.has(id)) return;
                // Stop listening, never leave: the page may watch the same game.
                window.Echo.channel('game.' + id + '.watch').stopListening('.game.updated', handler);
                this.listened.delete(id);
            });
        },

        requestRefresh() {
            this.pending = true;
            clearTimeout(this.debounce);
            this.debounce = setTimeout(() => this.flush(), REFRESH_DEBOUNCE_MS);
        },

        async flush() {
            if (!this.pending || this.inside || this.busy) return;
            this.pending = false;
            this.busy = true;
            const before = this.needKeys();
            try {
                await this.$wire.$refresh();
            } finally {
                this.busy = false;
            }
            this.panelsStale = true;
            await this.$nextTick();
            this.tick();
            this.measure();
            this.watchGames();
            if (this.autoFolded && this.needKeys().size > 0) {
                this.folded = false;
                this.autoFolded = false;
            }
            this.ring(before);
            if (this.open?.startsWith('item:')) {
                this.panelsStale = false;
                this.$wire.$island('panel').$refresh().then(() => this.tick());
            }
            if (this.pending) this.flush();
        },

        needKeys() {
            return new Set([...this.$root.querySelectorAll('[data-dock-item][data-need="1"]')].map((el) => el.dataset.dockItem));
        },

        /**
         * A tab that turned to "on you" rings three times and screen readers
         * hear one polite sentence; not on the player's own live blitz board.
         */
        ring(before) {
            const turned = [...this.$root.querySelectorAll('[data-dock-item][data-need="1"]')].filter((el) => !before.has(el.dataset.dockItem));
            if (turned.length === 0 || config.quiet) return;
            turned.forEach((item) => {
                this.$root.querySelectorAll(`[data-dock-tab="${item.dataset.dockItem}"], [data-test=dock-card][data-key="${item.dataset.dockItem}"]`).forEach((el) => {
                    el.classList.remove('dk-ping');
                    void el.offsetWidth;
                    el.classList.add('dk-ping');
                });
            });
            this.announcement = config.labels.turned.replace(':sentence', turned[0].dataset.sentence);
        },
    };
}
