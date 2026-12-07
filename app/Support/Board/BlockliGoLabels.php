<?php

namespace App\Support\Board;

/**
 * The words of Blockli Go's board, translated once for the board script (resources/js/boardGame.js): the wall input
 * (what to tap next, a move shown first and confirmed), the block breaker's breaks left and the squares each side has
 * closed off. A game's page and the practice page both hand them to the board.
 */
final class BlockliGoLabels
{
    /**
     * @return array{walls: array<string, string>, territory: string}
     */
    public static function board(): array
    {
        return [
            // The wall input: what to tap next, and the block breaker's breaks left.
            'walls' => ['place' => __('Tap an empty square to place a pawn.'), 'pawn' => __('Tap one of your pawns.'),
                'target' => __('Tap where it goes, up to two steps, or the pawn again to stay.'),
                'side' => __('Tap the side of its square where the block goes.'),
                'sideOrBreak' => __('Tap the side of its square where the block goes, or a dashed block to break it.'),
                'confirm' => __('Tap the block again or press Confirm.'), 'confirmPlace' => __('Tap the square again or press Confirm.'),
                'confirmBreak' => __('This breaks the block. Tap it again or press Confirm.'),
                'breakers' => __('Block breaker left: White :white · Black :black'), 'noBreaker' => __('This game is played without the block breaker.')],
            'territory' => __('Closed off: White :white · Black :black squares'),
        ];
    }
}
