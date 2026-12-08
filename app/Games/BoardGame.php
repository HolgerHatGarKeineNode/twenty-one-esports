<?php

namespace App\Games;

use App\Games\Contracts\Game;
use App\Support\Board\BoardRules;
use App\Support\Board\VariantGame;
use InvalidArgumentException;

/**
 * A board game other than chess, played move by move on our server (plan
 * "Mühle und Dame": nine men's morris, checkers). It names its kind, so
 * every switch in the league tells it from chess and from a series, and its
 * rules, which the board game core (App\Support\Board, P2) plays by.
 *
 * A board game is registered through `config('esports.board_games')`, never
 * through `esports.games`, so the switch there keeps it off the site.
 */
abstract class BoardGame implements Game
{
    /**
     * The slugs kept for the planned board games: nine men's morris is
     * `nine-mens-morris`, never `mill` (resources/js/millAuth.js is the
     * nostr-mill login; a game named "mill" would mix up search and names).
     */
    public const RESERVED_SLUGS = ['nine-mens-morris', 'checkers', 'blockli', 'blockspace', 'go-9', 'go-13', 'go-19', 'blockli-go'];

    /** The variant choice that leaves it to chance: one of the game's variants is drawn when the game starts. */
    public const RANDOM_VARIANT = 'random';

    final public function kind(): GameKind
    {
        return GameKind::Board;
    }

    public function mode(string $slug): ?GameMode
    {
        return $this->modes()[$slug] ?? null;
    }

    /**
     * The mode the lobby's live ways to play use ("Looking to play", the
     * invite from "Online now") and its rating and ladder show: blitz while
     * the game offers it, else correspondence (user, 2026-10-07: nine men's
     * morris, checkers and Blockli are correspondence only, fast modes are
     * for chess).
     */
    public function lobbyMode(): string
    {
        return $this->liveModes()[0] ?? 'correspondence';
    }

    /**
     * The modes played live with a clock (every mode but correspondence), in
     * the registry's order: Blockli's blitz and rapid (user, 2026-10-11), the
     * test fixture's blitz; none for nine men's morris and checkers.
     *
     * @return list<string>
     */
    public function liveModes(): array
    {
        return array_values(array_filter(array_keys($this->modes()), fn (string $mode): bool => $mode !== 'correspondence'));
    }

    /**
     * The game's rules, which the board game core (App\Support\Board\BoardGameService)
     * asks about every move (P2).
     *
     * @return BoardRules<mixed>
     */
    abstract public function rules(): BoardRules;

    /**
     * The moves of a finished game that consensus rule 2 of the season chain holds against the season's `moves`
     * minimum (SeasonChains::boardCandidate()): the full moves, as in chess, so 20 moves are 39 plies or more.
     * A game whose sides do not move in turn says how its plies count (Blockspace).
     *
     * @param  list<string>  $moves  every move of the game, in the order played
     */
    public function minedMoves(array $moves): int
    {
        return intdiv(count($moves) + 1, 2);
    }

    /**
     * Whether a tournament or cup pairing plays two games with the colours
     * swapped (plan "Blockli", P4): for a game where the first move is an
     * advantage. False plays one game, as nine men's morris and checkers do.
     */
    public function playsTwoLegs(): bool
    {
        return false;
    }

    /**
     * The variants of a game whose rules have them (VariantGame, Blockli Go's block breaker), by key with their
     * English label; none for every other game.
     *
     * @return array<string, string>
     */
    public function variants(): array
    {
        $rules = $this->rules();

        return $rules instanceof VariantGame ? $rules->variants() : [];
    }

    /**
     * The variant a new game starts in when nobody chose one (a queue, a tournament, a team match, a link): the
     * config entry's `variant`, one of variants() or `random` (the default) for a draw per game. Null for a game
     * without variants; an unknown value counts as `random`, so a typo in the config never stops a game.
     */
    public function defaultVariant(): ?string
    {
        $variants = $this->variants();

        if ($variants === []) {
            return null;
        }

        $configured = (string) config('esports.board_games.games.'.$this->slug().'.variant', self::RANDOM_VARIANT);

        return array_key_exists($configured, $variants) ? $configured : self::RANDOM_VARIANT;
    }

    /**
     * The variant a new game starts in: the one chosen (a challenge's), else defaultVariant(); `random` draws one of
     * the variants, each as likely. Null for a game without variants, whatever was chosen.
     *
     * @throws InvalidArgumentException for a choice that is neither `random` nor one of the game's variants
     */
    public function pickVariant(?string $choice = null): ?string
    {
        $variants = $this->variants();

        if ($variants === []) {
            return null;
        }

        $choice ??= $this->defaultVariant();

        if ($choice === self::RANDOM_VARIANT) {
            $keys = array_keys($variants);

            return $keys[random_int(0, count($keys) - 1)];
        }

        return array_key_exists((string) $choice, $variants) ? (string) $choice : throw new InvalidArgumentException("{$this->slug()} has no variant {$choice}.");
    }

    /**
     * The two sides, the side that moves first (`w`) and the other: what each is called and the colour of its swatch.
     * White and Black as in chess; Go's first side plays the black stones (DerCaddy, 2026-10-27), Blockspace names its
     * sides by the colours of its stones. The one source every page, card and notice reads (GameNames::sides()).
     *
     * @return array{w: BoardSide, b: BoardSide}
     */
    public function sides(): array
    {
        return ['w' => BoardSide::white(), 'b' => BoardSide::black()];
    }

    /** The credit line of the game's config entry (`credit`), null without one (plan "Blockli", P3). */
    private ?string $credit = null;

    /** Where the credit links to (`credit_url`), null for a credit without a link. */
    private ?string $creditUrl = null;

    /**
     * Takes the credit from the game's config entry when the registry builds
     * it (AppServiceProvider::boardGames()); a blank value is no credit.
     */
    public function credited(?string $credit, ?string $creditUrl = null): static
    {
        $this->credit = trim((string) $credit) === '' ? null : trim((string) $credit);
        $this->creditUrl = trim((string) $creditUrl) === '' ? null : trim((string) $creditUrl);

        return $this;
    }

    public function credit(): ?string
    {
        return $this->credit;
    }

    public function creditUrl(): ?string
    {
        return $this->credit === null ? null : $this->creditUrl;
    }
}
