<?php

namespace App\Support\SeasonChain;

/**
 * The counters of the chain that rules 0, 4, 5, 7, 8 and 9 read: everything
 * mined so far, per share key (the game, or its share group: what decides
 * the key's era, `season-chain-v2`) and per share key and era, per
 * pairing (day and season) and per winning player, share key and UTC day,
 * and the blocks of score windows per winning player and share key (solo
 * rule 8; a score window's pairing is the window, solo rule 4). A table of 2
 * to 6 seats counts in the pairing of its winner with each loser, and reads
 * the fullest of them (Candidate::pairingKeys()). Voided blocks keep their
 * place in every counter.
 */
final class ChainState
{
    private int $mined = 0;

    /** @var array<string, array<int, int>> share key => era => sats */
    private array $minedByGameAndEra = [];

    /** @var array<string, int> pairing|day => blocks */
    private array $pairingDay = [];

    /** @var array<string, int> pairing => blocks */
    private array $pairingSeason = [];

    /** @var array<string, int> sorted player pair => blocks in the season over every game (rule 7) */
    private array $pairAllGames = [];

    /** @var array<string, int> player|share key|day => blocks */
    private array $playerDay = [];

    /** @var array<string, int> player|share key => blocks of score windows in the season */
    private array $windowWins = [];

    public function mined(): int
    {
        return $this->mined;
    }

    /** @return array<string, array<int, int>> */
    public function minedByGameAndEra(): array
    {
        return $this->minedByGameAndEra;
    }

    /** Every sat the share key mined so far, voided blocks included: what its era is read from. */
    public function minedOf(string $shareKey): int
    {
        return array_sum($this->minedByGameAndEra[$shareKey] ?? []);
    }

    public function minedIn(string $shareKey, int $era): int
    {
        return $this->minedByGameAndEra[$shareKey][$era] ?? 0;
    }

    public function pairingBlocksOn(Candidate $candidate): int
    {
        return max([0, ...array_map(fn (string $pairing): int => $this->pairingDay[$pairing.'|'.$candidate->utcDay()] ?? 0, $candidate->pairingKeys())]);
    }

    public function pairingBlocks(Candidate $candidate): int
    {
        return max([0, ...array_map(fn (string $pairing): int => $this->pairingSeason[$pairing] ?? 0, $candidate->pairingKeys())]);
    }

    /** Rules 4 and 7 before a match: the blocks of one pairing key (Candidate::pairingKeyOf()) on a UTC day. */
    public function pairingBlocksOfOn(string $pairing, string $utcDay): int
    {
        return $this->pairingDay[$pairing.'|'.$utcDay] ?? 0;
    }

    /**
     * Rule 7: the blocks two players mined against each other in the season,
     * over every game (the user's decision of 2026-12-06: a pair in one trust
     * circle mines once a season, whatever the game).
     */
    public function pairBlocksAllGames(string $first, string $second): int
    {
        return $this->pairAllGames[self::pairKey($first, $second)] ?? 0;
    }

    /**
     * The player pairs rule 7 compares: the two gatekeepers, or for a table
     * the winner against each loser.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function circlePairs(Candidate $candidate): array
    {
        return $candidate->isTable()
            ? array_map(fn (string $loser): array => [$candidate->winners[0] ?? '', $loser], $candidate->losers)
            : [[$candidate->gatekeepers[0], $candidate->gatekeepers[1]]];
    }

    private static function pairKey(string $first, string $second): string
    {
        $pair = [$first, $second];
        sort($pair);

        return implode('|', $pair);
    }

    /** Rule 8: the blocks of one pairing key (Candidate::pairingKeyOf()) in the season. */
    public function pairingBlocksOf(string $pairing): int
    {
        return $this->pairingSeason[$pairing] ?? 0;
    }

    public function playerBlocksOn(string $player, string $shareKey, string $utcDay): int
    {
        return $this->playerDay[$player.'|'.$shareKey.'|'.$utcDay] ?? 0;
    }

    /** Solo rule 8: the score windows this player won with a block, for this share key. */
    public function windowWins(string $player, string $shareKey): int
    {
        return $this->windowWins[$player.'|'.$shareKey] ?? 0;
    }

    /** $shareKey: the candidate's game, or its share group (ConsensusParameters::shareKey()). */
    public function record(Candidate $candidate, Verdict $verdict, string $shareKey): void
    {
        $this->mined += $verdict->reward;
        $this->minedByGameAndEra[$shareKey][$verdict->era] = $this->minedIn($shareKey, $verdict->era) + $verdict->reward;

        $day = $candidate->utcDay();

        foreach ($candidate->pairingKeys() as $pairing) {
            $this->pairingDay[$pairing.'|'.$day] = ($this->pairingDay[$pairing.'|'.$day] ?? 0) + 1;
            $this->pairingSeason[$pairing] = ($this->pairingSeason[$pairing] ?? 0) + 1;
        }

        foreach (self::circlePairs($candidate) as [$first, $second]) {
            $pair = self::pairKey($first, $second);
            $this->pairAllGames[$pair] = ($this->pairAllGames[$pair] ?? 0) + 1;
        }

        foreach ($candidate->winners as $player) {
            $key = $player.'|'.$shareKey.'|'.$day;
            $this->playerDay[$key] = ($this->playerDay[$key] ?? 0) + 1;

            if ($candidate->isSolo()) {
                $this->windowWins[$player.'|'.$shareKey] = $this->windowWins($player, $shareKey) + 1;
            }
        }
    }
}
