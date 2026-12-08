<?php

namespace App\Support\Board;

use App\Games\BoardGame as BoardGameDefinition;
use App\Games\GameRegistry;

/**
 * The variant a player asks for where nobody else chooses it for them (Blockli
 * Go's block breaker in the live queue, in a live invite and in a tournament):
 * one of the game's variants, or `random` for a draw per game. The challenge
 * of a correspondence game checks its own (BoardChallenges::challenge()).
 *
 * Two choices meet when one of them is `random` or both ask for the same
 * variant: the queue pairs only such searches, and the game starts in the
 * one variant asked for, or in a draw when both said `random`. A choice that
 * is not there (a search or invite from before, a game without variants)
 * counts as `random`.
 */
final class VariantChoice
{
    /**
     * The choice as stored: null for a game without variants, the game's default (BoardGame::defaultVariant())
     * when none was made.
     *
     * @throws BoardRuleViolation for a choice that is neither `random` nor one of the game's variants
     */
    public static function of(BoardGameDefinition $definition, ?string $choice): ?string
    {
        $variants = $definition->variants();

        if ($variants === []) {
            return null;
        }

        $choice ??= $definition->defaultVariant();

        if ($choice !== BoardGameDefinition::RANDOM_VARIANT && ! array_key_exists((string) $choice, $variants)) {
            throw new BoardRuleViolation('variant', __('Choose with or without the block breaker, or a draw.'));
        }

        return $choice;
    }

    /** Whether two choices can play one game: one of them leaves it open, or both ask for the same. */
    public static function meets(?string $one, ?string $other): bool
    {
        return self::isOpen($one) || self::isOpen($other) || $one === $other;
    }

    /**
     * The choice a game of two players who meet starts with: the one variant asked for, else `random` (or null where
     * neither chose, which starts in the game's default).
     */
    public static function meet(?string $one, ?string $other): ?string
    {
        return self::isOpen($one) ? ($other ?? $one) : $one;
    }

    /**
     * What a card says about the choice (a live invite, a search, a tournament): the variant's label, or that it is
     * drawn per game. Null for a game without variants, or where no choice was stored.
     */
    public static function line(string $slug, ?string $choice): ?string
    {
        $definition = app(GameRegistry::class)->find($slug);
        $variants = $definition instanceof BoardGameDefinition ? $definition->variants() : [];

        if ($variants === [] || $choice === null) {
            return null;
        }

        return $choice === BoardGameDefinition::RANDOM_VARIANT ? __('Variant drawn at random') : __($variants[$choice] ?? $choice);
    }

    /** No choice, or `random`: any variant will do. */
    public static function isOpen(?string $choice): bool
    {
        return $choice === null || $choice === BoardGameDefinition::RANDOM_VARIANT;
    }
}
