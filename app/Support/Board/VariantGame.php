<?php

namespace App\Support\Board;

use InvalidArgumentException;

/**
 * Rules of a game played in one of several variants, chosen before it starts
 * (Blockli Go: with or without the block breaker). BoardRules::start() stays
 * the plain variant, the board as a picture; a game starts from
 * startIn() with the variant its challenge chose, or one drawn at random
 * (BoardGameService::start()). The position keeps its variant, so a game's
 * start can always be read back from any position of it (a take-back of the
 * first move, the board stepped back to the start).
 *
 * @template TPosition
 */
interface VariantGame
{
    /**
     * Every variant by its key, with its English label (the page translates
     * it); the plain game first.
     *
     * @return array<string, string>
     */
    public function variants(): array;

    /**
     * The start of a game in this variant.
     *
     * @return TPosition
     *
     * @throws InvalidArgumentException for a key that is no variant of this game
     */
    public function startIn(string $variant): mixed;

    /**
     * The variant the game of this position is played in.
     *
     * @param  TPosition  $position
     */
    public function variantOf(mixed $position): string;
}
