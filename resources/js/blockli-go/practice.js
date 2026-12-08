/*
 * Blockli Go practice against bots (pages/board/⚡blockli-go-practice): seven short lessons on the board, then three
 * bots, with small tips, with or without the block breaker. The flow is the shared practice (../boardPractice.js: the
 * lessons, the bot's turn, the server's judge App\Support\Board\BlockliGoPractice, take-back, tips); this file is what
 * only Blockli Go knows: the verdicts of its lessons, the block breaker of a bot game, and the words of its tips. So the
 * board, the wall input and its bar on a phone are those of a real game. The bots and the tips run on the browser's
 * engine (engine.js, bots.js, tips.js), the bots' search in a worker (engineWorker.js).
 */
import { boardPractice, fill } from '../boardPractice.js';
import { registerAlpine } from '../registerAlpine.js';
import { BOTS, botMove } from './bots.js';
import { areasOf, fromText, score, search } from './engine.js';
import { adviceFor, autoTip } from './tips.js';

/** The tip button's search where the page has no worker. */
const HERE_MS = 600;

/** Where the page keeps whether a bot game has the block breaker (this device only). */
const VARIANT_KEY = 'blockli-go-practice-variant';

/** The engine's answer here on the page, for a browser without workers: the bot's move, or the tip button's search. */
function answerHere(request) {
    if (request.type === 'bot') return { move: botMove(request.bot, request.position) };

    return { advice: adviceFor(request.position, search(fromText(request.position), { time: HERE_MS })) };
}

function savedVariant() {
    try {
        return localStorage.getItem(VARIANT_KEY) === 'breaker' ? 'breaker' : 'plain';
    } catch {
        return 'plain';
    }
}

const GAME = {
    name: 'blockli-go-practice',
    slug: 'blockli-go',
    bots: BOTS,
    worker: () => new Worker(new URL('./engineWorker.js', import.meta.url), { type: 'module' }),
    answerHere,
    // The breaks each side has left (null in the plain game): the board says them beside itself.
    standing: 'breakers',
    reset: { clicks: [], proposal: null },
    undoReset: { clicks: [], proposal: null },
    // A lesson's opponent is the Hodler, at his pace.
    lessonPace: BOTS.hodler.think,
    // An area the bot closed off, or one he can close off next.
    urgent: ['sealed', 'threat'],
    lessonUndo: false,
    firstOf: (position) => position.split(' ')[2],
};

export function blockliGoPractice(config) {
    const practice = boardPractice(config, GAME, {
        // A bot game with or without the block breaker: 'plain' or 'breaker'.
        variant: savedVariant(),

        /** A bot game starts from the start of its variant (boardPractice pickBot() and play()). */
        botStart() {
            return this.cfg.starts[this.variant] ?? this.cfg.start;
        },

        setVariant(variant) {
            this.variant = variant === 'breaker' ? 'breaker' : 'plain';
            try {
                localStorage.setItem(VARIANT_KEY, this.variant);
            } catch {
                // A private window: the choice stays for this visit only.
            }
            if (this.stage === 'pick') this.pickBot(this.botId);
        },

        boardExtras(game) {
            return { standing: null, breakers: game.breakers ?? null };
        },

        lessonMove() {
            return this.askBot('hodler');
        },

        /** The first move the rules allow. */
        spareMove(game) {
            return game.legal[0]?.move;
        },

        /** The verdict on the player's move in a lesson: done, try again, or the Hodler's answer and on. */
        judgeLesson(beforeText, move) {
            const lesson = this.lesson;
            const after = fromText(this.game.position);
            const areas = areasOf(after);
            if (lesson.goal === 'placed') {
                if (after.pawns[0].length >= 4) return this.lessonDone();

                return this.botTurn();
            }
            if (lesson.goal === 'move') return this.lessonDone();
            if (lesson.goal === 'territory') return score(after, areas).squares[0] >= lesson.min ? this.lessonDone() : this.lessonRetry(lesson.retry);
            if (lesson.goal === 'shut') {
                const shut = after.pawns[1].some((square) => areas.owner[areas.of[square]] === 1 && areas.size[areas.of[square]] <= lesson.max);

                return shut ? this.lessonDone() : this.lessonRetry(lesson.retry);
            }
            if (lesson.goal === 'break') return move.includes('x') ? this.lessonDone() : this.lessonRetry(lesson.retry);
            if (this.game.outcome) return this.lessonOver();
            if (!lesson.reply) return this.lessonRetry(lesson.retry);
            this.botTurn();
        },

        /** No lesson asks for a move the rules refuse. */
        refused() {
            return false;
        },

        /** Squares in words: "1 square", "6 squares". */
        squares(value) {
            return fill(this.cfg.labels.squares[value === 1 ? 0 : 1], { count: value });
        },

        findTip(before, move, by) {
            return autoTip({ before, after: this.game.position, move, by, me: this.game.color === 'b' ? 1 : 0, shown: this.shown });
        },

        tipValues(found) {
            return { squares: found.squares ? this.squares(found.squares) : '' };
        },

        adviceValues(advice) {
            return { where: advice.area ? this.cfg.labels.advice.areas[advice.area] : '', squares: advice.squares ? this.squares(advice.squares) : '' };
        },

        /** The count of a game that is over, the player's squares first: "28 to 21". */
        resultValues() {
            const s = fromText(this.game.position);
            if (!s) return { mine: '', theirs: '' };
            const counted = score(s).squares;
            const me = this.game.color === 'b' ? 1 : 0;

            return { mine: counted[me], theirs: counted[1 - me] };
        },
    });

    // On a phone the lesson's task and a bot game's line stand above the board and change their height: the board fits
    // anew (boardGame.js fitBoard), so it stays on the first screen, as on Go's practice page.
    const init = practice.init;
    practice.init = function () {
        init.call(this);
        this.$watch('lessonState', () => requestAnimationFrame(() => this.board?.fitBoard?.()));
    };

    return practice;
}

registerAlpine((Alpine) => {
    Alpine.data('blockliGoPractice', blockliGoPractice);
});
