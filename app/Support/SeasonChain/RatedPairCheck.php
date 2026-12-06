<?php

namespace App\Support\SeasonChain;

use App\Games\GameRegistry;
use App\Models\User;
use App\Support\Chess\RatedChess;
use App\Support\FairPlay\FairPlay;
use Carbon\CarbonImmutable;

/**
 * Before a rated match: would a win of the viewer against this opponent in
 * this game and mode mine a block now? Answered for every consensus rule
 * that is known before the match (0, 1, 3, 4, 5, 7, 8, 9), with rule 2's
 * per-game move minimum as information (plan "Season 1 matchmaking wizard",
 * P2).
 *
 * The answer comes from the consensus code itself: the viewer's win is
 * built as a block candidate (Candidate) attested now and checked by
 * ConsensusRules::failures() with the parameters in force now
 * (SeasonParameters::inForceAt()) against the live chain's counters
 * (SeasonChains::chain(), ChainState), so the verdict cannot drift from the
 * attestation. The candidate carries the facts the gate would pin now: the
 * trust ranks and anchors of TrustFacts::at(), a player barred by FairPlay
 * left out (rank 0, as RatedTrustGate::pin() leaves him out), connected when
 * the two list each other (Opponents::relation(), from the same newest
 * opponent lists AnchoredTrustFacts reads), and each player's clan now
 * (RatedChess::clansOf(), as RatedBoard::clans() and RatedChess::clans()
 * read it at the accept). Rule 0 also fails while the game and mode have no
 * rated play here (ChainOverview::mines()): such a game is never attested.
 *
 * Rule 5 is the viewer's: the candidate is the viewer's win, so only the
 * viewer's blocks today decide it; the opponent's count is a fact.
 *
 * checkMany() reads the facts of all opponents at once, with a fixed number
 * of queries however many there are.
 */
final class RatedPairCheck
{
    public function __construct(
        private SeasonChains $chains,
        private TrustFacts $facts,
        private Opponents $opponents,
        private GameRegistry $games,
    ) {}

    public function check(User $viewer, User $opponent, string $game, string $mode, ?CarbonImmutable $now = null): RatedPairVerdict
    {
        return $this->checkMany($viewer, [$opponent], $game, $mode, $now)[$opponent->id];
    }

    /**
     * @param  iterable<User>  $opponents
     * @return array<int, RatedPairVerdict> opponent id => verdict, in the order given
     */
    public function checkMany(User $viewer, iterable $opponents, string $game, string $mode, ?CarbonImmutable $now = null): array
    {
        $now = CarbonImmutable::createFromTimestamp(($now ?? CarbonImmutable::now())->getTimestamp());
        $opponents = is_array($opponents) ? array_values($opponents) : iterator_to_array($opponents, false);
        $season = Seasons::live();

        if ($season === null) {
            return $this->outsideSeason($opponents, $game, $mode, $now);
        }

        $chain = $this->chains->chain($season);
        $parameters = $chain->season->inForceAt($now);
        $state = $chain->state();

        $pubkeys = array_values(array_unique([$viewer->pubkey, ...array_map(fn (User $opponent): string => $opponent->pubkey, $opponents)]));
        $available = $this->facts->available();
        $facts = $available ? $this->facts->at($pubkeys, [$viewer->pubkey, $viewer->pubkey]) : ['trust' => [], 'anchors' => []];
        $barred = $available ? FairPlay::barred($pubkeys) : [];
        $clans = RatedChess::clansOf([$viewer, ...$opponents]);
        $relations = $this->relations($viewer, $opponents);

        $weightKey = $game.'/'.$mode;
        $countsMoves = $game === 'chess' || $this->games->isBoard($game);
        $moves = $countsMoves ? $parameters->movesFor($game) : null;
        $shareKey = $parameters->shareKey($game);
        $day = $now->utc()->format('Y-m-d');
        $nextDay = $now->utc()->addDay()->startOfDay();
        $mines = ChainOverview::mines($weightKey);
        $verdicts = [];

        foreach ($opponents as $opponent) {
            $players = [$viewer->pubkey, $opponent->pubkey];
            // The pin leaves a barred player out: rule 1 then reads rank 0 for him.
            $trust = array_filter(
                array_intersect_key(array_map(intval(...), $facts['trust']), array_flip($players)),
                fn (string $pubkey): bool => ! isset($barred[$pubkey]),
                ARRAY_FILTER_USE_KEY,
            );
            $anchors = [$viewer->pubkey => $facts['anchors'][$viewer->pubkey] ?? null, $opponent->pubkey => $facts['anchors'][$opponent->pubkey] ?? null];
            $relation = $opponent->id === $viewer->id ? 'none' : $relations[$opponent->pubkey];

            $candidate = new Candidate(
                'check', 'check', $game, $weightKey, $now, Resolution::Admin, $moves,
                [$viewer->pubkey], [$opponent->pubkey], $clans[$viewer->pubkey] ?? null,
                $players, $players, $relation === 'mutual',
                $trust, [$viewer->pubkey => $clans[$viewer->pubkey] ?? null, $opponent->pubkey => $clans[$opponent->pubkey] ?? null], $anchors,
            );

            $failures = $chain->rules->failures($candidate, $chain->season, $parameters, $state);

            if (! $mines && ! isset($failures[ConsensusRule::Season->value])) {
                $failures = [ConsensusRule::Season->value => ['game-does-not-mine', $weightKey]] + $failures;
            }

            $pairing = $candidate->pairingKey();
            $anchor = ConsensusRules::sharedAnchor($candidate, $viewer->pubkey, $opponent->pubkey, $parameters->subtree);
            $circleBlocks = $state->pairBlocksAllGames($viewer->pubkey, $opponent->pubkey);
            $circleLeft = $anchor === null ? null : max(0, $parameters->subtreePairLimit - $circleBlocks);

            $ruleFacts = [
                ConsensusRule::Season->value => ['weight' => $parameters->weightFor($weightKey), 'mines' => $mines],
                ConsensusRule::TrustedAndConnected->value => [
                    'relation' => $relation,
                    'available' => $available,
                    'minimum' => $chain->rules->minimumTrust,
                    'viewer_rank' => (int) ($facts['trust'][$viewer->pubkey] ?? 0),
                    'opponent_rank' => (int) ($facts['trust'][$opponent->pubkey] ?? 0),
                    'viewer_barred' => isset($barred[$viewer->pubkey]),
                    'opponent_barred' => isset($barred[$opponent->pubkey]),
                ],
                ConsensusRule::RealGame->value => ['moves' => $moves],
                ConsensusRule::SameClan->value => ['viewer_clan' => $clans[$viewer->pubkey] ?? null, 'opponent_clan' => $clans[$opponent->pubkey] ?? null],
                ConsensusRule::PairingPerDay->value => ['blocks' => $state->pairingBlocksOfOn($pairing, $day), 'limit' => $parameters->pairLimitPerDay, 'next_day' => $nextDay],
                ConsensusRule::DailyLimit->value => [
                    'viewer_blocks' => $state->playerBlocksOn($viewer->pubkey, $shareKey, $day),
                    'opponent_blocks' => $state->playerBlocksOn($opponent->pubkey, $shareKey, $day),
                    'limit' => $parameters->dailyLimitFor($game),
                    'next_day' => $nextDay,
                ],
                ConsensusRule::SameSubtree->value => [
                    'anchor' => $anchor,
                    'viewer_anchor' => $anchors[$viewer->pubkey],
                    'opponent_anchor' => $anchors[$opponent->pubkey],
                    'threshold' => $parameters->subtree,
                    'blocks' => $anchor === null ? null : $circleBlocks,
                    'limit' => $parameters->subtreePairLimit,
                    'left' => $circleLeft,
                ],
                ConsensusRule::PairingPerSeason->value => ['blocks' => $state->pairingBlocksOf($pairing), 'limit' => $parameters->pairLimitPerSeason],
                ConsensusRule::KeyClosed->value => ['share_key' => $shareKey, 'closed' => isset($failures[ConsensusRule::KeyClosed->value])],
            ];

            $rules = [];

            foreach (ConsensusRule::cases() as $rule) {
                $failure = $failures[$rule->value] ?? null;
                // Rule 2 is decided by the game itself: before it, only its minimum is known.
                $status = $failure !== null ? 'bad' : ($rule === ConsensusRule::RealGame ? 'info' : 'ok');
                $rules[$rule->value] = ['status' => $status, 'reason' => $failure[0] ?? null, 'subject' => $failure[1] ?? null, 'facts' => $ruleFacts[$rule->value]];
            }

            $first = array_key_first($failures);
            $status = match (true) {
                $first !== null => RatedPairVerdict::BLOCKED,
                $circleLeft === 1 => RatedPairVerdict::FITS_ONCE,
                default => RatedPairVerdict::FITS,
            };

            $verdicts[$opponent->id] = new RatedPairVerdict($opponent, $game, $mode, $status, $first === null ? null : $failures[$first][0], $first, $rules, $now);
        }

        return $verdicts;
    }

    /**
     * Opponents::relation() for every opponent at once: the viewer's newest
     * list, and the newest lists of all opponents in one read.
     *
     * @param  list<User>  $opponents
     * @return array<string, 'none'|'listed'|'lists-you'|'mutual'> pubkey => relation
     */
    private function relations(User $viewer, array $opponents): array
    {
        $lists = OpponentLists::forLeague();
        $mine = $lists === null ? [] : $this->opponents->entries($viewer);
        $theirs = $lists === null || $opponents === [] ? [] : $lists->newestEntriesOf(array_map(fn (User $opponent): string => $opponent->pubkey, $opponents));
        $relations = [];

        foreach ($opponents as $opponent) {
            $listed = in_array($opponent->pubkey, $mine, true);
            $listsYou = in_array($viewer->pubkey, $theirs[$opponent->pubkey] ?? [], true);

            $relations[$opponent->pubkey] = match (true) {
                $listed && $listsYou => 'mutual',
                $listed => 'listed',
                $listsYou => 'lists-you',
                default => 'none',
            };
        }

        return $relations;
    }

    /**
     * No season is live: nothing mines, rule 0 fails for every opponent.
     *
     * @param  list<User>  $opponents
     * @return array<int, RatedPairVerdict>
     */
    private function outsideSeason(array $opponents, string $game, string $mode, CarbonImmutable $now): array
    {
        $verdicts = [];

        foreach ($opponents as $opponent) {
            $rules = [];

            foreach (ConsensusRule::cases() as $rule) {
                $rules[$rule->value] = $rule === ConsensusRule::Season
                    ? ['status' => 'bad', 'reason' => 'outside-season', 'subject' => null, 'facts' => []]
                    : ['status' => 'info', 'reason' => null, 'subject' => null, 'facts' => []];
            }

            $verdicts[$opponent->id] = new RatedPairVerdict($opponent, $game, $mode, RatedPairVerdict::BLOCKED, 'outside-season', ConsensusRule::Season->value, $rules, $now);
        }

        return $verdicts;
    }
}
