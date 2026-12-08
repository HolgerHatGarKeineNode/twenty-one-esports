<?php

namespace Tests\Support;

use App\Games\BlockliGo;
use App\Games\GameRegistry;
use App\Models\BoardGame;
use App\Support\Board\BlockliGoRules;
use Illuminate\Support\Facades\Route;

/**
 * Blockli Go switched on for a test: the board game switch and the Blockli
 * Go entry on, the registry rebuilt from the config and the board game pages
 * routed, as routes/web.php does when the switch is on at boot (the test app
 * boots with it off).
 */
final class BlockliGoOn
{
    /** White on files a-d, Black on e-g, blocks between d and e from rank 1 to 6: d6-d7e closes the last gap (28:21). */
    public const ALMOST_OVER = 'a1,b2,c3,d6 e1,f2,g3,e4 w d1ew,d2ew,d3ew,d4ew,d5ew,d6eb -';

    public static function play(string $variant = 'random'): GameRegistry
    {
        config([
            'esports.board_games.enabled' => true,
            'esports.board_games.games.'.BlockliGo::SLUG.'.enabled' => true,
            'esports.board_games.games.'.BlockliGo::SLUG.'.variant' => $variant,
        ]);
        app()->forgetInstance(GameRegistry::class);

        if (! Route::has('board.show')) {
            Route::middleware('web')->group(base_path('routes/board.php'));
            app('router')->getRoutes()->refreshNameLookups();
            app('router')->getRoutes()->refreshActionLookups();
        }

        return app(GameRegistry::class);
    }

    /**
     * Puts a hand-made position on a running game's board, written as the
     * rules serialize it: "a1,b2,c3,d6 e1,f2,g3,e4 w d1ew -" is White's pawns
     * on a1, b2, c3 and d6, Black's on e1, f2, g3 and e4, White to move, one
     * block White set between d1 and e1, and no block breaker (`11` for one
     * break a side).
     */
    public static function setUp(BoardGame $game, string $position): BoardGame
    {
        $rules = new BlockliGoRules;
        $parsed = $rules->deserialize($position);

        $game->forceFill(['position' => $rules->serialize($parsed), 'turn' => $rules->turn($parsed)])->save();

        return $game->refresh();
    }
}
