import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { google } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/tv.css',
                'resources/js/app.js',
                'resources/js/echo.js',
                'resources/js/chess.js',
                'resources/js/boardGame.js',
                // Blockli practice against bots: the board above with the bots' engine and its worker (pages/board/⚡practice).
                'resources/js/blockli/practice.js',
                'resources/js/blockspace/practice.js',
                // Go practice against bots: the board with the go engine and its worker (pages/board/⚡go-practice).
                'resources/js/go/practice.js',
                // Blockli Go practice against bots: the board with its engine and its worker (pages/board/⚡blockli-go-practice).
                'resources/js/blockli-go/practice.js',
                'resources/js/push.js',
                'resources/js/matchRoom.js',
                'resources/js/tournamentDesk.js',
                'resources/js/liveChat.js',
                'resources/js/gameChannel.js',
                'resources/js/chatInbox.js',
                'resources/js/stacker/page.js',
                'resources/js/tournamentTv.js',
                // Hyperbitcoinization's full-screen match page (plan "Hyperbitcoinization", P2): its own stylesheet and script.
                'resources/css/hyper.css',
                'resources/js/hyper/match.js',
                // Proof of Pong's full-screen game page (plan "Proof of Pong", P1): its own stylesheet and script.
                'resources/css/pong.css',
                'resources/js/pong/game.js',
                // A live match (P2): the same page with the referee's netcode.
                'resources/js/pong/live.js',
                // The lobby's figure picker (P3), in the league's shell.
                'resources/css/pong-picker.css',
                'resources/js/pong/picker.js',
                // The OBS broadcast overlays' design system page (plan "OBS-Broadcast-Overlays", P1).
                'resources/css/broadcast.css',
                'resources/js/broadcast/styleguide.js',
                // An admin's OBS overlay preset at /broadcast/{token} (P2).
                'resources/js/broadcast/overlay.js',
            ],
            refresh: true,
            fonts: [
                // Metric-matched fallbacks (fontaine) hold the layout still while the
                // webfont loads, instead of shifting when it swaps in (font-display: swap).
                google('Unbounded', {
                    weights: [500, 700, 800],
                    variable: '--font-face-display',
                    subsets: ['latin', 'latin-ext'],
                }),
                google('JetBrains Mono', {
                    weights: [400, 500, 700],
                    variable: '--font-face-mono',
                    subsets: ['latin', 'latin-ext'],
                }),
                // The Hyperbitcoinization table's UI type (resources/css/hyper.css). Not preloaded: no other page uses it.
                google('Chakra Petch', {
                    weights: [500, 600, 700],
                    variable: '--font-face-ui',
                    subsets: ['latin', 'latin-ext'],
                    preload: false,
                }),
            ],
        }),
        tailwindcss(),
    ]),
    server: {
        cors: true,
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/storage/framework/views/**',
                '**/vendor/**',
            ],
        },
    },
});
