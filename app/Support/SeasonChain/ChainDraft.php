<?php

namespace App\Support\SeasonChain;

use App\Games\BoardGame;
use App\Games\GameKind;
use App\Games\GameRegistry;
use App\Models\SeasonSettingChange;
use App\Models\User;
use App\Support\GameNames;
use App\Support\Hyper\HyperMining;
use App\Support\Rating\RatingSettings;
use Carbon\CarbonImmutable;

/**
 * The chain draft for the next Block 0 (P43, AdminSeason): every value the
 * Season Genesis (`2156`) signs, plus the planned Block 0 and length of the
 * Pre-Season, the trust minimum and the genesis message. It lives in the
 * same draft as the rating values (RatingSettings, P35): same storage and
 * audit log, board only (P39), locked while a season is live (P38).
 * config/season.php `chain` is only the default before the board saved one.
 *
 * One source of truth: the home page, the rules and the countdown read the
 * saved draft before the first season (PreSeason), a released season reads
 * its own row. The supply is the most the season pays out, after the
 * season, not money set aside now (user decision 2026-09-28): there is no
 * balance or funding check anywhere.
 *
 * Planned Block 0 and length belong to the draft for the Pre-Season; every
 * later season takes them from the board's plan (SeasonPlans, P38), which
 * announces them.
 *
 * @phpstan-type Chain array{block0_at: int|null, weeks: int, supply: int, subsidy: int, eras: int, claim_days: int, trust_minimum: int, message: string|null, weights: array<string, int>, groups: array<string, list<string>>, shares: array<string, int>, daily: array<string, int>, pairlimit: array{0: int, 1: int}, subtree: int, moves: int, game_moves: array<string, int>, subtree_pairlimit: int}
 */
final class ChainDraft
{
    public const MEMO = 'chain-draft.stored';

    /**
     * Validation limits per field: [minimum, maximum]. `weight` (in
     * thousandths), `share`, `daily`, `pairlimit.*`, `subtree` and `moves`
     * are the ranges a Parameter Change (`2158`) accepts, too.
     */
    public const LIMITS = [
        'supply' => [1_000, 100_000_000],
        'subsidy' => [1, 1_000_000],
        'eras' => [1, SeasonParameters::MAX_ERAS],
        'claim_days' => [1, 365],
        'trust_minimum' => [0, 100],
        'weight' => [1, 10_000],
        'share' => [1, 100],
        'daily' => [1, 100],
        'pairlimit.day' => [1, 100],
        'pairlimit.season' => [1, 1000],
        'subtree' => [1, 101],
        'moves' => [1, 200],
        'subtree_pairlimit' => [0, 1000],
    ];

    /**
     * config/season.php, the Pre-Season length in weeks. Nothing of a game
     * that is on no page is signed: the weight of a board game that is
     * switched off is left out, and so are the share group of the board
     * games (plan "Mühle und Dame", P6), its share and its daily limit while
     * none of them is switched on, and the weights, share and daily limit of
     * Hyperbitcoinization while it is switched off (user decision 2026-11-18).
     *
     * @return Chain
     */
    public static function defaults(): array
    {
        /** @var array{supply: int, subsidy: int, weights: array<string, int>, groups: array<string, list<string>>, shares: array<string, int>, daily: array<string, int>, pairlimit: array{0: int, 1: int}, subtree: int, moves: int, game_moves?: array<string, int>, subtree_pairlimit?: int, weeks: int, eras: int, claim_days: int} $chain */
        $chain = config('season.chain');
        $registry = app(GameRegistry::class);
        $off = fn (string $game): bool => (in_array($game, BoardGame::RESERVED_SLUGS, true) && ! $registry->isBoard($game))
            || ($game === HyperMining::GAME && $registry->find($game) === null);
        $dropped = array_keys(array_filter($chain['groups'], fn (array $games): bool => array_all($games, $off)));
        $chain['groups'] = array_diff_key($chain['groups'], array_flip($dropped));
        // A game that is its own share key (Hyperbitcoinization) takes its share and daily limit with it.
        $dropped = [...$dropped, ...array_filter(array_keys($chain['shares'] + $chain['daily']), $off)];
        $chain['weights'] = array_filter($chain['weights'], fn (string $key): bool => ! $off(explode('/', $key, 2)[0]), ARRAY_FILTER_USE_KEY);
        $chain['shares'] = array_diff_key($chain['shares'], array_flip($dropped));
        $chain['daily'] = array_diff_key($chain['daily'], array_flip($dropped));

        return [
            'block0_at' => null,
            'weeks' => (int) $chain['weeks'],
            'supply' => (int) $chain['supply'],
            'subsidy' => (int) $chain['subsidy'],
            'eras' => (int) $chain['eras'],
            'claim_days' => (int) $chain['claim_days'],
            'trust_minimum' => (int) config('season.trust_minimum'),
            'message' => null,
            'weights' => array_map(intval(...), $chain['weights']),
            'groups' => array_map(fn (array $games): array => array_map(strval(...), $games), $chain['groups']),
            'shares' => array_map(intval(...), $chain['shares']),
            'daily' => array_map(intval(...), $chain['daily']),
            'pairlimit' => [(int) $chain['pairlimit'][0], (int) $chain['pairlimit'][1]],
            'subtree' => (int) $chain['subtree'],
            'moves' => (int) $chain['moves'],
            // NIP rev. 9.30: not on the draft form; config's, as the share groups.
            'game_moves' => array_map(intval(...), $chain['game_moves'] ?? []),
            'subtree_pairlimit' => (int) ($chain['subtree_pairlimit'] ?? 0),
        ];
    }

    /**
     * The chain draft the board saved, or null before the first save.
     *
     * @return Chain|null
     */
    public static function stored(): ?array
    {
        $attributes = request()->attributes;

        // Kept once per request or queue job, forgotten with RatingSettings::forget() on every save.
        if (! $attributes->has(self::MEMO)) {
            $attributes->set(self::MEMO, SeasonSettingChange::query()->latest('id')->first()?->values['chain'] ?? null);
        }

        $chain = $attributes->get(self::MEMO);
        $defaults = self::defaults();

        // The share groups are config's, never the board's: fromInput() always writes them, so a
        // draft saved before a group existed (the board games, P6) gets it too, without a weight.
        // Only the fields of today's draft: one saved under the calendar rule still carries its days per era.
        /** @var Chain|null */
        return is_array($chain) ? [...$defaults, ...array_intersect_key($chain, $defaults), 'groups' => $defaults['groups']] : null;
    }

    /**
     * The draft for the next Block 0: the saved one, else config.
     *
     * @return Chain
     */
    public static function current(): array
    {
        return self::stored() ?? self::defaults();
    }

    /**
     * The consensus rules players read now: the live season's in force,
     * else the draft of the next Block 0.
     */
    public static function inForce(): ConsensusParameters
    {
        $live = Seasons::live();

        return $live !== null
            ? $live->chainParameters()->inForceAt(CarbonImmutable::now())
            : SeasonParameters::fromDraft(self::current(), SeasonRelease::SLUG, CarbonImmutable::now())->genesis;
    }

    /**
     * What the form and the release are bound to: a change of any value in
     * between changes it (SeasonRelease refuses the release then).
     *
     * @param  Chain  $chain
     */
    public static function hash(array $chain): string
    {
        return hash('sha256', (string) json_encode([$chain, RatingSettings::draft()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * The planned Block 0: the draft's for the Pre-Season, the plan's for
     * every later season (null while it is not planned).
     *
     * @param  Chain  $chain
     */
    public static function block0At(array $chain): ?CarbonImmutable
    {
        if (Seasons::latest() !== null) {
            $plan = SeasonPlans::current();

            return $plan === null ? null : CarbonImmutable::instance($plan->starts_at);
        }

        return $chain['block0_at'] === null ? null : CarbonImmutable::createFromTimestamp($chain['block0_at']);
    }

    /**
     * The length in weeks: the draft's for the Pre-Season, the plan's for
     * every later season.
     *
     * @param  Chain  $chain
     */
    public static function weeks(array $chain): int
    {
        return Seasons::latest() !== null && SeasonPlans::current() !== null ? SeasonPlans::current()->weeks : $chain['weeks'];
    }

    /**
     * Every share key of the registry with its games and their modes: a
     * share group (both EA Sports FC editions, the board games) is one row
     * with every game it counts, every other game its own row. The draft's
     * table follows this.
     *
     * @param  Chain  $chain
     * @return array<string, list<string>> share key => `<game>/<mode>` keys
     */
    public static function table(array $chain): array
    {
        $parameters = new ConsensusParameters([], groups: $chain['groups']);
        $rows = [];

        // Every game of the registry, the board games that are switched on included (plan "Mühle und Dame", P6), and the
        // score games that are switched on: their windows mine one solo block each (plan "AoE2 und Trackmania", P7). A
        // row without a weight does not mine; the score games start that way and come in only through their proposal.
        foreach (app(GameRegistry::class)->all() as $game) {
            // Proof of Pong (plan "Proof of Pong", P4) mines no block: no row. Hyperbitcoinization has one while it is
            // switched on (NIP rev. 9.26, draft): without a weight it does not mine.
            if ($game->kind() === GameKind::Arcade) {
                continue;
            }

            foreach (array_keys($game->modes()) as $mode) {
                $rows[$parameters->shareKey($game->slug())][] = $game->slug().'/'.$mode;
            }
        }

        return $rows;
    }

    /**
     * What mines under this chain, as Block 0 signs it, one row per share
     * key: its share in percent (null when the chain has none for the key)
     * and every game and mode that has a weight, by name. Read from the
     * chain's own shares and weights, not from the registry, so a saved
     * draft that lacks a game shows that it lacks it (the stage's arming
     * step).
     *
     * @param  Chain  $chain
     * @return list<array{key: string, label: string, share: int|null, games: list<string>}>
     */
    public static function mining(array $chain): array
    {
        $parameters = new ConsensusParameters([], groups: $chain['groups']);
        $rows = [];

        foreach ($chain['shares'] as $key => $share) {
            $rows[$key] = ['key' => (string) $key, 'label' => self::shareLabel((string) $key), 'share' => (int) $share, 'games' => []];
        }

        foreach (array_keys($chain['weights']) as $weightKey) {
            $key = $parameters->shareKey(explode('/', $weightKey, 2)[0]);
            $rows[$key] ??= ['key' => $key, 'label' => self::shareLabel($key), 'share' => null, 'games' => []];
            $rows[$key]['games'][] = ChainOverview::keyLabel($weightKey);
        }

        return array_values($rows);
    }

    /**
     * "Chess", "EA Sports FC" for the share group of both editions, "Board
     * games" for the share group of nine men's morris and checkers.
     */
    public static function shareLabel(string $shareKey): string
    {
        /** @var array<string, list<string>> $groups */
        $groups = config('season.chain.groups', []);

        if (! isset($groups[$shareKey])) {
            return GameNames::game($shareKey);
        }

        // A group whose games share no name (plan "Mühle und Dame", P6) is named for what they are.
        if ($shareKey === 'board-games') {
            return __('Board games');
        }

        // The words the games of the group share: "EA Sports FC 26" and "EA Sports FC 27" are "EA Sports FC".
        $names = array_map(fn (string $game): array => explode(' ', GameNames::game($game)), $groups[$shareKey]);
        $common = [];

        foreach ($names[0] ?? [] as $index => $word) {
            if (array_any($names, fn (array $name): bool => ($name[$index] ?? null) !== $word)) {
                break;
            }

            $common[] = $word;
        }

        return $common === [] ? $shareKey : implode(' ', $common);
    }

    /**
     * The games that joined after the board's shares of 2026-09-28: the
     * config key of each proposal, keyed by the proposal's name on the admin
     * season page. Chess rapid and the board games are in the defaults since
     * 2026-10-11; their proposal is for a draft or season that lacks them.
     * Age of Empires II mines only once the board takes up its proposal, and
     * so do Rocket League and EA Sports FC (both editions as one share
     * group), which left the defaults on 2026-11-18. Hyperbitcoinization
     * (NIP rev. 9.26, draft) is in the defaults since 2026-11-18 while it is
     * switched on; its proposal is for a draft or season from before that.
     */
    public const PROPOSALS = [
        'board-games' => 'season.chain.board_games_proposal',
        'age-of-empires-2' => 'season.chain.age_of_empires_2_proposal',
        'chess-rapid' => 'season.chain.chess_rapid_proposal',
        'rocket-league' => 'season.chain.rocket_league_proposal',
        'ea-sports-fc' => 'season.chain.ea_sports_fc_proposal',
        'hyperbitcoinization' => 'season.chain.hyperbitcoinization_proposal',
    ];

    /**
     * The proposal for every score game that is switched on (plan "AoE2 und
     * Trackmania", P7), keyed by its slug: weight 1 per mode, a small share
     * and one block a day. DRAFT values nobody decided yet, kept low on
     * purpose: a window mines at most one block (solo rule 4), so the share
     * only caps what a weight raised later could pay. The board fills them
     * in (or its own) and saves, or the score games do not mine.
     */
    public const SCORE_PROPOSAL = ['weights' => [], 'share' => 5, 'daily' => 1];

    /**
     * The names of every proposal the admin season page may show: the late
     * games of PROPOSALS and each score game that is switched on.
     *
     * @return list<string>
     */
    public static function proposalNames(): array
    {
        return [...array_keys(self::PROPOSALS), ...array_keys(app(GameRegistry::class)->scores())];
    }

    /**
     * What the admin season page proposes for the board games (plan "Mühle
     * und Dame", P6) on top of this draft, or null while no board game is
     * switched on or they mine already; proposal() says how.
     *
     * @param  Chain  $chain
     * @return array{weights: array<string, int>, shares: array<string, int>, daily: array<string, int>}|null
     */
    public static function boardGamesProposal(array $chain): ?array
    {
        return self::proposal('board-games', $chain);
    }

    /**
     * What the admin season page proposes for one late game (PROPOSALS) on
     * top of this draft, or null while it is not in the registry (a board
     * game switched off) or mines already: the weight of every game and
     * mode, the share and daily limit of its share key (from its config
     * entry), and the shares of the other keys shrunk in proportion so that
     * all of them add up to at most 100 % (largest remainder; a tie goes to
     * the larger share). Nothing is saved: the board fills it into the form
     * and saves it, or not. Age of Empires II (plan "AoE2 und Trackmania",
     * P1) proposes DRAFT values the board has not decided yet, and so does
     * every score game (SCORE_PROPOSAL, P7).
     *
     * @param  string  $which  one of proposalNames()
     * @param  Chain  $chain
     * @return array{weights: array<string, int>, shares: array<string, int>, daily: array<string, int>}|null
     */
    public static function proposal(string $which, array $chain): ?array
    {
        $registry = app(GameRegistry::class);

        if (! isset(self::PROPOSALS[$which]) && ! $registry->isScore($which)) {
            return null;
        }

        /** @var array{weights: array<string, int>, share?: int, daily?: int} $proposal */
        $proposal = isset(self::PROPOSALS[$which]) ? config(self::PROPOSALS[$which]) : self::SCORE_PROPOSAL;

        // A mode of a game that mines already (chess rapid, plan "Schach Rapid und Clan", P1): only its weight, in the
        // share and daily limit of its game; the shares stay as they are.
        if (! isset($proposal['share'])) {
            return self::modeProposal($proposal['weights'], $chain);
        }

        // A share group (the board games, both EA Sports FC editions) is proposed as one; else the game itself.
        $group = (array) config('season.chain.groups.'.$which, []);
        $ofProposal = fn (string $game): bool => match (true) {
            $which === 'board-games' => $registry->isBoard($game),
            $group !== [] => in_array($game, $group, true),
            default => $game === $which,
        };
        $keys = [];

        foreach (self::table($chain) as $shareKey => $weightKeys) {
            foreach ($weightKeys as $key) {
                if ($ofProposal(explode('/', $key, 2)[0])) {
                    $keys[$shareKey][] = $key;
                }
            }
        }

        if ($keys === [] || array_any(array_merge(...array_values($keys)), fn (string $key): bool => isset($chain['weights'][$key]))) {
            return null;
        }

        $weights = [];

        foreach (array_merge(...array_values($keys)) as $key) {
            $weights[$key] = (int) ($proposal['weights'][$key] ?? 1000);
        }

        $newShares = array_fill_keys(array_keys($keys), (int) $proposal['share']);
        $others = array_diff_key($chain['shares'], $newShares);
        $room = 100 - array_sum($newShares);
        $shares = $others;

        if (array_sum($others) > $room) {
            // Largest remainder: each share scaled to the room, the seats left over to the largest remainders.
            $total = array_sum($others);
            $exact = array_map(fn (int $share): float => $share * $room / $total, $others);
            $shares = array_map(fn (float $share): int => (int) floor($share), $exact);
            $order = array_keys($exact);
            usort($order, fn (string $a, string $b): int => [($exact[$b] - floor($exact[$b])), $others[$b]] <=> [($exact[$a] - floor($exact[$a])), $others[$a]]);

            foreach (array_slice($order, 0, $room - array_sum($shares)) as $key) {
                $shares[$key]++;
            }
        }

        return [
            'weights' => $weights,
            'shares' => $shares + $newShares,
            'daily' => array_fill_keys(array_keys($keys), (int) ($proposal['daily'] ?? 0)),
        ];
    }

    /**
     * The proposal of a late mode of a game that mines already: the weight
     * of each of its keys the registry has, or null while none is there or
     * one of them has a weight already. The shares and daily limits are
     * the chain's, unchanged.
     *
     * @param  array<string, int>  $proposed  `<game>/<mode>` => weight in thousandths
     * @param  Chain  $chain
     * @return array{weights: array<string, int>, shares: array<string, int>, daily: array<string, int>}|null
     */
    private static function modeProposal(array $proposed, array $chain): ?array
    {
        $known = array_merge(...array_values(self::table($chain)));
        $weights = array_map(intval(...), array_intersect_key($proposed, array_flip($known)));

        if ($weights === [] || array_intersect_key($chain['weights'], $weights) !== []) {
            return null;
        }

        return ['weights' => $weights, 'shares' => $chain['shares'], 'daily' => $chain['daily']];
    }

    /**
     * The draft from the form. Refuses (SeasonReleaseRefused) what Block 0
     * must never sign: a value out of range, a game that mines without a
     * share and a daily limit, shares above 100 % in total, a weight that
     * pays nothing in the last era or a block larger than what the last era
     * holds (eraRefusal()). Keys the form did not come from are ignored.
     *
     * @param  array{block0_at: CarbonImmutable|null, weeks: string, supply: string, subsidy: string, eras: string, claim_days: string, trust_minimum: string, message: string, weights: array<string, string>, shares: array<string, string>, daily: array<string, string>, pair_day: string, pair_season: string, subtree: string, moves: string}  $input
     * @return Chain
     *
     * @throws SeasonReleaseRefused
     */
    public static function fromInput(array $input): array
    {
        $defaults = self::defaults();
        $table = self::table($defaults);
        $number = function (mixed $value, string $limit, string $field, bool $grouped = false): int {
            [$min, $max] = self::LIMITS[$limit];
            $value = is_scalar($value) ? trim((string) $value) : '';

            // Sats may carry thousands separators ("2 100 000", "2.100.000"); nothing else may.
            if ($grouped) {
                $value = (string) preg_replace('/[\s\x{00A0}\x{202F}.,_]/u', '', $value);
            }

            if (preg_match('/^\d{1,9}$/', (string) $value) !== 1 || (int) $value < $min || (int) $value > $max) {
                throw new SeasonReleaseRefused(__(':field must be a whole number from :min to :max.', ['field' => $field, 'min' => $min, 'max' => $max]));
            }

            return (int) $value;
        };

        $weeks = trim($input['weeks']);

        if (preg_match('/^\d{1,3}$/', $weeks) !== 1 || (int) $weeks < SeasonPlans::minWeeks() || (int) $weeks > SeasonPlans::maxWeeks()) {
            throw new SeasonReleaseRefused(__('The length is a whole number of weeks from :min to :max.', ['min' => SeasonPlans::minWeeks(), 'max' => SeasonPlans::maxWeeks()]));
        }

        $message = trim($input['message']);

        if (mb_strlen($message) > SeasonRelease::MESSAGE_MAX) {
            throw new SeasonReleaseRefused(__('Write the genesis message, up to :max characters.', ['max' => SeasonRelease::MESSAGE_MAX]));
        }

        $weights = [];

        foreach (array_merge(...array_values($table)) as $key) {
            $factor = str_replace(',', '.', trim($input['weights'][$key] ?? ''));

            if ($factor === '' || preg_match('/^0+(\.0+)?$/', $factor) === 1) {
                continue; // empty or 0: this game and mode does not mine
            }

            [$min, $max] = self::LIMITS['weight'];
            $milli = preg_match('/^\d{1,2}(\.\d{1,3})?$/', $factor) === 1 ? (int) round((float) $factor * 1000) : -1;

            if ($milli < $min || $milli > $max) {
                throw new SeasonReleaseRefused(__('The weight of :key must be a number from 0.001 to 10 with at most three decimals, or empty.', ['key' => ChainOverview::keyLabel($key)]));
            }

            $weights[$key] = $milli;
        }

        $shares = [];
        $daily = [];

        foreach ($table as $shareKey => $keys) {
            $label = self::shareLabel($shareKey);
            $mines = array_intersect($keys, array_keys($weights)) !== [];
            $share = trim($input['shares'][$shareKey] ?? '');
            $limit = trim($input['daily'][$shareKey] ?? '');

            if ($mines && ($share === '' || $limit === '')) {
                // The board games' share group is plural: its own sentence.
                throw new SeasonReleaseRefused($shareKey === 'board-games'
                    ? __('Board games mine, so they need a share and a daily limit.')
                    : __(':game mines, so it needs a share and a daily limit.', ['game' => $label]));
            }

            if ($share !== '') {
                $shares[$shareKey] = $number($share, 'share', __(':game share %', ['game' => $label]));
            }

            if ($limit !== '') {
                $daily[$shareKey] = $number($limit, 'daily', __(':game a day', ['game' => $label]));
            }
        }

        if (array_sum($shares) > 100) {
            throw new SeasonReleaseRefused(__('The shares add up to :sum %. Together they can be at most 100 %.', ['sum' => array_sum($shares)]));
        }

        $chain = [
            'block0_at' => $input['block0_at']?->getTimestamp(),
            'weeks' => (int) $weeks,
            'supply' => $number($input['supply'], 'supply', __('Supply'), true),
            'subsidy' => $number($input['subsidy'], 'subsidy', __('Base subsidy'), true),
            'eras' => $number($input['eras'], 'eras', __('Eras')),
            'claim_days' => $number($input['claim_days'], 'claim_days', __('Claim window in days')),
            'trust_minimum' => $number($input['trust_minimum'], 'trust_minimum', __('Trust rank for rated play')),
            'message' => $message === '' ? null : $message,
            'weights' => $weights,
            'groups' => $defaults['groups'],
            'shares' => $shares,
            'daily' => $daily,
            'pairlimit' => [$number($input['pair_day'], 'pairlimit.day', __('Blocks per pairing a day')), $number($input['pair_season'], 'pairlimit.season', __('Blocks per pairing a season'))],
            'subtree' => $number($input['subtree'], 'subtree', __('Same trust circle from % (101 = off)')),
            'moves' => $number($input['moves'], 'moves', __('Minimum moves (chess, board games)')),
            'game_moves' => $defaults['game_moves'],
            'subtree_pairlimit' => $defaults['subtree_pairlimit'],
        ];

        $refusal = self::eraRefusal($chain['supply'], $chain['subsidy'], $chain['eras'], $weights, $shares, $chain['groups']);

        if ($refusal !== null) {
            throw new SeasonReleaseRefused($refusal);
        }

        return $chain;
    }

    /**
     * Why these values cannot halve `eras` times, or null (`season-chain-v2`):
     * every game and mode that mines pays at least 1 sat per winner in the
     * last era, and its largest block there (a full team of winners) is at
     * most what the last era of its share key holds, floor(pot / 2^eras).
     * Then a block that crosses the last bound still ends at or below the
     * pot. The draft, the release and every weight change of a live season
     * are held to it.
     *
     * @param  array<string, int>  $weights  `<game>/<mode>` => thousandths
     * @param  array<string, int>  $shares  share key => percent
     * @param  array<string, list<string>>  $groups
     */
    public static function eraRefusal(int $supply, int $subsidy, int $eras, array $weights, array $shares, array $groups): ?string
    {
        $t0 = CarbonImmutable::createFromTimestamp(0);
        $season = new SeasonParameters('draft', $t0, $t0->addSecond(), $supply, $subsidy, $eras, new ConsensusParameters($weights, $shares, groups: $groups));
        $registry = app(GameRegistry::class);

        foreach ($weights as $key => $milli) {
            if ($milli <= 0) {
                continue;
            }

            [$game, $mode] = array_pad(explode('/', (string) $key, 2), 2, '');
            $perPlayer = $season->rewardPerPlayer($milli, $eras);

            if ($perPlayer < 1) {
                return __(':key would pay nothing in era :era. Raise its weight or the base subsidy, or set fewer eras.', ['key' => ChainOverview::keyLabel((string) $key), 'era' => $eras]);
            }

            $shareKey = $season->genesis->shareKey($game);
            $block = $perPlayer * ($registry->mode($game, $mode)->teamSize ?? 1);
            $room = $season->pot($shareKey) - $season->bound($shareKey, $eras);

            if ($block > $room) {
                return __('A block of :key pays :reward sats in era :era, but that era holds only :room sats for :game. Raise the supply or the share, or lower the weight or the base subsidy.', [
                    'key' => ChainOverview::keyLabel((string) $key), 'reward' => $block, 'era' => $eras, 'room' => $room, 'game' => self::shareLabel($shareKey),
                ]);
            }
        }

        return null;
    }

    /**
     * What the board should look at, but may release: shares below 100 %,
     * a game that mines while its rated play is off, a game and mode of the
     * registry without a weight, and the estimator's warnings.
     *
     * @param  Chain  $chain
     * @param  list<string>  $estimatorWarnings
     * @return list<string>
     */
    public static function warnings(array $chain, array $estimatorWarnings = []): array
    {
        $warnings = [];
        $sum = array_sum($chain['shares']);

        if ($sum < 100) {
            $warnings[] = __('The shares add up to :sum %: :rest % of the supply belong to no game and cannot be mined.', ['sum' => $sum, 'rest' => 100 - $sum]);
        }

        foreach (array_keys($chain['weights']) as $key) {
            if (! ChainOverview::mines($key)) {
                $warnings[] = __(':key has a weight, but its rated play is off, so its wins do not mine until it opens.', ['key' => ChainOverview::keyLabel($key)]);
            }
        }

        $unweighted = array_values(array_diff(array_merge(...array_values(self::table($chain))), array_keys($chain['weights'])));

        if ($unweighted !== []) {
            $warnings[] = __('No weight, so these do not mine: :keys.', ['keys' => implode(', ', array_map(ChainOverview::keyLabel(...), $unweighted))]);
        }

        foreach ($estimatorWarnings as $warning) {
            $warnings[] = self::estimatorWarning($warning);
        }

        return $warnings;
    }

    public static function estimatorWarning(string $warning): string
    {
        return match ($warning) {
            'season-shorter-than-min-weeks' => __('The season is shorter than :weeks weeks.', ['weeks' => (int) config('season.estimator.min_weeks')]),
            'season-longer-than-max-weeks' => __('The season is longer than :weeks weeks.', ['weeks' => (int) config('season.estimator.max_weeks')]),
            'supply-mined-before-min-weeks' => __('At this rate the supply is mined out in under :weeks weeks.', ['weeks' => (int) config('season.estimator.min_weeks')]),
            'most-of-the-supply-stays-unmined' => __('At this rate most of the supply stays unmined.'),
            default => $warning,
        };
    }

    /**
     * Save the chain draft with its audit row (RatingSettings::saveDraft():
     * board only, refused while a season is live); null when nothing changed.
     *
     * @param  Chain  $chain  from fromInput()
     *
     * @throws SeasonReleaseRefused
     */
    public static function save(User $admin, array $chain): ?SeasonSettingChange
    {
        return RatingSettings::saveDraft($admin, RatingSettings::draft(), $chain);
    }

    /**
     * Dot path => [before, after] for every value that differs.
     *
     * @param  Chain  $before
     * @param  Chain  $after
     * @return array<string, array{0: int|string|null, 1: int|string|null}>
     */
    public static function diff(array $before, array $after): array
    {
        $flat = function (array $chain): array {
            $values = [];

            foreach ($chain as $field => $value) {
                if (in_array($field, ['weights', 'shares', 'daily'], true)) {
                    foreach ($value as $key => $number) {
                        $values['chain.'.$field.'.'.$key] = $number;
                    }
                } elseif ($field === 'groups') {
                    foreach ($value as $key => $games) {
                        $values['chain.groups.'.$key] = implode(' + ', $games);
                    }
                } elseif ($field === 'pairlimit') {
                    $values['chain.pairlimit'] = $value[0].' / '.$value[1];
                } else {
                    $values['chain.'.$field] = $value;
                }
            }

            return $values;
        };

        $old = $flat($before);
        $new = $flat($after);
        $changes = [];

        foreach (array_unique([...array_keys($old), ...array_keys($new)]) as $path) {
            if (($old[$path] ?? null) !== ($new[$path] ?? null)) {
                $changes[$path] = [$old[$path] ?? null, $new[$path] ?? null];
            }
        }

        return $changes;
    }
}
