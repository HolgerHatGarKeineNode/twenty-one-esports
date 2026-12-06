<?php

namespace App\Support\SeasonChain;

/**
 * The consensus parameters in force for one attestation: the genesis tags
 * that a Parameter Change (`2158`) may replace (`weight`, `daily`,
 * `pairlimit`, `subtree`, `moves`), and the shares and share groups of the
 * genesis (`share`, `group`), which no change can alter.
 *
 * Rule 2 per game (NIP rev. 9.30, user decision 2026-12-06): `moves` is
 * the default minimum, and a `moves` row with a game replaces it for that
 * game (Blockli and nine men's morris at 10). A genesis or change with the
 * single value only (every event before rev. 9.30) has no rows: that
 * minimum for every game.
 *
 * Rule 7 once a season (NIP rev. 9.30): a pair in the same anchor subtree
 * mines at most `subtreePairLimit` blocks per pairing and season, the
 * third value of `subtree`. A `subtree` without it (every event before
 * rev. 9.30) reads 0: such a pair never mines, the rule as it was signed.
 *
 * A share group lets several games count as one for rules 5 and 9 (NIP
 * rev. 9.5, "Share groups"): the two EA Sports FC editions share one share
 * cap and one daily limit, so a player who owns both does not mine twice as
 * much. `share` and `daily` are keyed by the share key: the group a game
 * belongs to, otherwise the game itself.
 *
 * The solo rules of a score window (NIP rev. 9.18, genesis tag `solo`):
 * how many trusted entrants a window needs, how many windows one player may
 * win in a season, and how long the league waits after a window before it
 * attests it. Like the share groups they are the genesis's and no change can
 * alter them; a genesis without `solo` has the NIP defaults below.
 */
final class ConsensusParameters
{
    /** NIP rev. 9.18 defaults of `solo`, chosen conservative (plan "AoE2 und Trackmania", P7; open for the board). */
    public const SOLO_ENTRANTS = 5;

    public const SOLO_WINS = 3;

    public const SOLO_REVIEW = 48 * 3600;

    /**
     * @param  array<string, int>  $weights  `<game>/<mode>` => factor per winning player in thousandths; 0 or absent = does not mine
     * @param  array<string, int>  $shares  share key => its pot in percent of the supply; absent = no pot, the key never mines
     * @param  array<string, int>  $daily  share key => blocks per winning player and UTC day; absent = no limit
     * @param  array<string, list<string>>  $groups  share key => the games that count as one
     * @param  int  $soloEntrants  solo rules 1, 3, 7: trusted entrants with a verified value a window needs, the winner included
     * @param  int  $soloWins  solo rule 8: blocks from score windows per player, share key and season
     * @param  int  $soloReview  solo rule 2: seconds after the window's end before the league attests it
     * @param  array<string, int>  $gameMoves  game => rule 2 minimum for that game; absent = `moves`
     * @param  int  $subtreePairLimit  rule 7: blocks per pairing and season of a pair in the same anchor subtree; 0 = never
     */
    public function __construct(
        public readonly array $weights,
        public readonly array $shares = [],
        public readonly array $daily = [],
        public readonly int $pairLimitPerDay = 1,
        public readonly int $pairLimitPerSeason = 3,
        public readonly int $subtree = 51,
        public readonly int $moves = 20,
        public readonly array $groups = [],
        public readonly int $soloEntrants = self::SOLO_ENTRANTS,
        public readonly int $soloWins = self::SOLO_WINS,
        public readonly int $soloReview = self::SOLO_REVIEW,
        public readonly array $gameMoves = [],
        public readonly int $subtreePairLimit = 0,
    ) {}

    /** Rule 2: the full moves (Blockspace: transactions) a game of $game needs to mine. */
    public function movesFor(string $game): int
    {
        return $this->gameMoves[$game] ?? $this->moves;
    }

    public function weightFor(string $weightKey): int
    {
        return $this->weights[$weightKey] ?? 0;
    }

    /** The group a game belongs to, otherwise the game: what rules 5 and 9 count per. */
    public function shareKey(string $game): string
    {
        foreach ($this->groups as $key => $games) {
            if (in_array($game, $games, true)) {
                return $key;
            }
        }

        return $game;
    }

    public function shareFor(string $game): int
    {
        return $this->shares[$this->shareKey($game)] ?? 0;
    }

    public function dailyLimitFor(string $game): ?int
    {
        return $this->daily[$this->shareKey($game)] ?? null;
    }

    /**
     * A copy with the rows and values of a change replaced; a `weight`,
     * `daily` or per-game `moves` row replaces the row for its game (and
     * mode), or adds it. A new default `moves` leaves the per-game rows in
     * force. The shares, the groups and the solo values stay as the genesis
     * set them.
     */
    public function with(ParameterChange $change): self
    {
        return new self(
            array_replace($this->weights, $change->weights),
            $this->shares,
            array_replace($this->daily, $change->daily),
            $change->pairLimit[0] ?? $this->pairLimitPerDay,
            $change->pairLimit[1] ?? $this->pairLimitPerSeason,
            $change->subtree ?? $this->subtree,
            $change->moves ?? $this->moves,
            $this->groups,
            $this->soloEntrants,
            $this->soloWins,
            $this->soloReview,
            array_replace($this->gameMoves, $change->gameMoves),
            $change->subtreePairLimit ?? $this->subtreePairLimit,
        );
    }
}
