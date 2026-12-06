<?php

use App\Games\GameRegistry;
use App\Models\BoardGame;
use App\Models\Clan;
use App\Models\User;
use App\Support\Badges\BadgeCopy;
use App\Support\Board\RatedBoard;
use App\Support\Chess\ChessModes;
use App\Support\Chess\RatedChess;
use App\Support\GameNames;
use App\Support\Hyper\HyperMining;
use App\Support\PageMeta;
use App\Support\SeasonChain\ConsensusRule;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\RatedPairCheck;
use App\Support\SeasonChain\RatedPairVerdict;
use App\Support\SeasonChain\RatedTrustGate;
use App\Support\SeasonChain\Seasons;
use App\Support\SeasonChain\TrustFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * /mining, the Season 1 wizard (plan "Season 1 matchmaking wizard", P4; canvas boards MiningWizard,
 * MiningWizardPhone and MiningWizardStates; templates T8 + T10, rules R1, R3, R8, R12, R13, R14, R15, R16):
 * the viewer's own trust path, then game, mode and opponent, each opponent with the verdict of
 * RatedPairCheck (the consensus rules known before a match, checked now), and the start of the rated
 * match on the game's real path. The season chain that stood here moved to /mining/chain.
 *
 * Candidates (bounded, at most CANDIDATES): everyone the viewer lists, everyone who lists the viewer,
 * then the viewer's opponents of their latest RECENT chess and RECENT board games, in that order of
 * relation (mutual, asked you, waiting, played before). The verdicts of all of them come from one
 * RatedPairCheck::checkMany() read.
 *
 * Privacy (no-public-profile-linking): an opponent's trust rank number shows only when the two list
 * each other or the opponent lists the viewer; otherwise "not Trusted yet" without a number. The same
 * holds for the name of a shared trust circle's anchor.
 *
 * State in the URL (`?game=&mode=&opponent=<npub>`), so another page can preselect; a value that does
 * not fit (a game that does not mine, a mode of another game, a player who is no candidate) is ignored.
 */
new #[Layout('layouts::app', ['section' => 'mining'])] class extends Component
{
    /** At most this many opponents are checked and listed. */
    public const CANDIDATES = 24;

    /** The latest games per table (chess, board) whose opponents count as "played before". */
    public const RECENT = 30;

    /** The order of the opponent groups: fitting first, then once, then blocked by reason. */
    public const GROUPS = ['fits', 'once', 'list', 'trust', 'circle', 'today', 'day', 'season', 'clan', 'game'];

    #[Url]
    public ?string $game = null;

    #[Url]
    public ?string $mode = null;

    #[Url]
    public ?string $opponent = null;

    public function rendering(\Illuminate\View\View $view): void
    {
        $view->title($this->heading());
        app(PageMeta::class)->describe($this->heading(), __('Pick a game, a mode and an opponent: the wizard checks every Season rule before the match and starts the rated game.'));
        app(PageMeta::class)->card(fn () => \App\Support\Cards\PageCard::page('mining'));
    }

    public function heading(): string
    {
        $season = Seasons::live() ?? Seasons::latest();

        return __('Mine :season', ['season' => BadgeCopy::season($season?->slug ?? 'pre-season')]);
    }

    public function pickGame(string $slug): void
    {
        $tile = collect($this->games)->firstWhere('slug', $slug);

        if ($tile === null) {
            return;
        }

        $this->game = $slug;
        // A game with one mode needs no choice.
        $this->mode = count($tile['modes']) === 1 ? (string) array_key_first($tile['modes']) : null;
        // The opponent stays (P5: an invite or a player page preselects them before the game is chosen); selected()
        // takes them only when they mine in the chosen game and mode.
        unset($this->tile, $this->chosenMode, $this->verdicts, $this->selected, $this->chessChallengeUrl);
    }

    public function pickMode(string $mode): void
    {
        if ($this->tile === null || ! isset($this->tile['modes'][$mode])) {
            return;
        }

        $this->mode = $mode;
        unset($this->chosenMode, $this->verdicts, $this->selected, $this->chessChallengeUrl);
    }

    public function pickOpponent(string $npub): void
    {
        $this->opponent = $npub;
        unset($this->selected, $this->chessChallengeUrl);
    }

    /** Back to a step: the game (everything after it is chosen again) or the mode. */
    public function change(string $step): void
    {
        if ($step === 'game') {
            $this->game = null;
        }

        $this->mode = null;
        $this->opponent = null;
        unset($this->tile, $this->chosenMode, $this->verdicts, $this->selected, $this->chessChallengeUrl);
    }

    /** An add or accept in an opponent card (⚡opponent-button) changes the verdicts: render again. */
    #[On('opponent-list-changed')]
    public function listsChanged(): void
    {
        unset($this->lists, $this->candidates, $this->verdicts, $this->selected, $this->chessChallengeUrl);
    }

    /**
     * The games that mine now, in the registry's display order (R19), each with the sats a win pays per
     * mode: RatedChess::rewardsNow(), RatedBoard::rewardsNow() and HyperMining::rewardNow(), the lobbies'
     * figures. Series games mine nothing at Block 0; they stand in one tile of their own (`series`).
     *
     * @return list<array{slug: string, name: string, kind: 'chess'|'board'|'hyper', modes: array<string, int>, max: int}>
     */
    #[Computed]
    public function games(): array
    {
        if (Seasons::live() === null) {
            return [];
        }

        $registry = app(GameRegistry::class);
        $tiles = [];

        foreach (array_keys($registry->all()) as $slug) {
            [$kind, $modes] = match (true) {
                $slug === 'chess' => ['chess', collect(ChessModes::all())->mapWithKeys(fn (string $mode): array => [$mode => RatedChess::rewardsNow()[$mode] ?? 0])->filter()->all()],
                $registry->isBoard($slug) => ['board', RatedBoard::rewardsNow($slug, array_keys($registry->find($slug)->modes()))],
                $slug === HyperMining::GAME => ['hyper', collect(array_keys($registry->find($slug)->modes()))->mapWithKeys(fn (string $mode): array => [$mode => HyperMining::rewardNow($mode)])->filter()->all()],
                default => [null, []],
            };

            if ($kind !== null && $modes !== []) {
                $tiles[] = ['slug' => $slug, 'name' => GameNames::game($slug), 'kind' => $kind, 'modes' => $modes, 'max' => max($modes)];
            }
        }

        return $tiles;
    }

    /** The series games' names, for the one tile "Series games do not mine yet". @return list<string> */
    #[Computed]
    public function seriesGames(): array
    {
        return array_values(array_map(fn (string $slug): string => app(GameRegistry::class)->listedName($slug), array_keys(app(GameRegistry::class)->listed(app(GameRegistry::class)->series()))));
    }

    /** The chosen game's tile, null while none (or one that does not mine) is chosen. @return array{slug: string, name: string, kind: string, modes: array<string, int>, max: int}|null */
    #[Computed]
    public function tile(): ?array
    {
        return $this->game === null ? null : collect($this->games)->firstWhere('slug', $this->game);
    }

    #[Computed]
    public function chosenMode(): ?string
    {
        return $this->tile !== null && $this->mode !== null && isset($this->tile['modes'][$this->mode]) ? $this->mode : null;
    }

    /** "Blitz", "Rapid", "Daily" / the board game's mode without its clock. */
    public function modeLabel(string $slug, string $mode): string
    {
        return $slug === 'chess' ? ChessModes::short($mode) : Str::ucfirst((string) preg_replace('/\s+\d+\+\d+$/', '', GameNames::mode($slug, $mode)));
    }

    /** Rule 2 as information: the per-game move minimum in force now, null for a game without moves (Hyperbitcoinization). */
    #[Computed]
    public function moves(): ?int
    {
        $season = Seasons::live();

        if ($season === null || $this->tile === null || $this->tile['kind'] === 'hyper') {
            return null;
        }

        return $season->chainParameters()->inForceAt(CarbonImmutable::now())->movesFor($this->tile['slug']);
    }

    /**
     * The viewer's own trust rank against the minimum, and whether ranks are computed at all.
     *
     * @return array{rank: int, minimum: int, trusted: bool, available: bool}|null
     */
    #[Computed]
    public function trust(): ?array
    {
        $viewer = auth()->user();

        if (! $viewer instanceof User) {
            return null;
        }

        $facts = app(TrustFacts::class);
        $available = $facts->available();
        $rank = $available ? (int) ($facts->at([$viewer->pubkey], [$viewer->pubkey, $viewer->pubkey])['trust'][$viewer->pubkey] ?? 0) : 0;
        $minimum = RatedTrustGate::minimum();

        return ['rank' => $rank, 'minimum' => $minimum, 'trusted' => $available && $rank >= $minimum, 'available' => $available];
    }

    /**
     * Who the viewer lists, who lists the viewer, and who of them list each other.
     *
     * @return array{entries: list<string>, listed_by: list<string>, mutual: list<string>, requests: list<string>}
     */
    #[Computed]
    public function lists(): array
    {
        $viewer = auth()->user();

        if (! $viewer instanceof User) {
            return ['entries' => [], 'listed_by' => [], 'mutual' => [], 'requests' => []];
        }

        $opponents = app(Opponents::class);
        $entries = $opponents->entries($viewer);
        $listedBy = $opponents->listedBy($viewer);

        return [
            'entries' => $entries,
            'listed_by' => $listedBy,
            'mutual' => array_values(array_intersect($entries, $listedBy)),
            'requests' => array_values(array_diff($listedBy, $entries)),
        ];
    }

    /**
     * The opponents the wizard checks: mutual, then asked you, then waiting for them, then played before;
     * at most CANDIDATES (see the class comment).
     *
     * @return list<User>
     */
    #[Computed]
    public function candidates(): array
    {
        $viewer = auth()->user();

        if (! $viewer instanceof User) {
            return [];
        }

        $lists = $this->lists;
        $recent = collect();

        foreach (['chess_games', (new BoardGame)->getTable()] as $table) {
            $rows = DB::table($table)->where(fn ($query) => $query->where('white_id', $viewer->id)->orWhere('black_id', $viewer->id))
                ->latest('id')->limit(self::RECENT)->get(['white_id', 'black_id']);
            $recent = $recent->merge($rows->map(fn (object $row): int => (int) ($row->white_id === $viewer->id ? $row->black_id : $row->white_id)));
        }

        $recent = $recent->filter(fn (int $id): bool => $id > 0 && $id !== $viewer->id)->unique()->values()->all();
        $pubkeys = array_values(array_unique([...$lists['entries'], ...$lists['listed_by']]));
        $users = User::query()->whereNotNull('pubkey')->where('id', '!=', $viewer->id)
            ->where(fn ($query) => $query->whereIn('pubkey', $pubkeys === [] ? [''] : $pubkeys)->orWhereIn('id', $recent === [] ? [0] : $recent))->get();
        $rank = function (User $user) use ($lists, $recent): int {
            $listed = in_array($user->pubkey, $lists['entries'], true);
            $listsYou = in_array($user->pubkey, $lists['listed_by'], true);
            $played = array_search($user->id, $recent, true);

            return match (true) {
                $listed && $listsYou => 0,
                $listsYou => 1000,
                $listed => 2000,
                default => 3000 + ($played === false ? 999 : (int) $played),
            };
        };

        return $users->sortBy([fn (User $a, User $b): int => $rank($a) <=> $rank($b), fn (User $a, User $b): int => $a->id <=> $b->id])
            ->take(self::CANDIDATES)->values()->all();
    }

    /**
     * The verdict of every candidate for the chosen game and mode (RatedPairCheck::checkMany, one read),
     * empty before both are chosen and for Hyperbitcoinization (no pre-start check, plan scope "Out").
     *
     * @return array<int, RatedPairVerdict>
     */
    #[Computed]
    public function verdicts(): array
    {
        $viewer = auth()->user();

        if (! $viewer instanceof User || $this->tile === null || $this->chosenMode === null || $this->tile['kind'] === 'hyper' || ! ($this->trust['trusted'] ?? false)) {
            return [];
        }

        return app(RatedPairCheck::class)->checkMany($viewer, $this->candidates, $this->tile['slug'], $this->chosenMode);
    }

    /**
     * The opponent of the start card: the one picked when that one mines, else the first that does.
     */
    #[Computed]
    public function selected(): ?RatedPairVerdict
    {
        $mining = array_values(array_filter($this->verdicts, fn (RatedPairVerdict $verdict): bool => $verdict->mines()));
        $picked = $this->opponent === null ? null : collect($mining)->first(fn (RatedPairVerdict $verdict): bool => $verdict->opponent->npub === $this->opponent);

        return $picked ?? ($mining[0] ?? null);
    }

    /**
     * The rated chess challenge to the selected opponent (RatedChess::challengeUrl()); null when rated
     * chess is not open to the viewer in this mode, and the start card then leads to the rated queue.
     */
    #[Computed]
    public function chessChallengeUrl(): ?string
    {
        if (($this->tile['slug'] ?? null) !== 'chess' || $this->chosenMode === null || $this->selected === null) {
            return null;
        }

        return RatedChess::challengeUrl($this->selected->opponent, $this->chosenMode);
    }

    /** Where the start of a rated match against this opponent leads, per game. */
    public function startUrl(?User $opponent): string
    {
        $tile = $this->tile;

        return match ($tile['kind'] ?? null) {
            'chess' => $this->chessChallengeUrl ?? route('chess.lobby'),
            'board' => $this->chosenMode === BoardGame::CORRESPONDENCE && $opponent !== null
                ? route('board.correspondence', [$tile['slug'], 'to' => $opponent->npub])
                : route('board.lobby', $tile['slug']),
            'hyper' => route('hyper.index'),
            default => route('mining'),
        };
    }

    /** Whether the start leads to a challenge of that opponent (true) or a queue that pairs mutual players (false). */
    public function startsChallenge(): bool
    {
        return match ($this->tile['kind'] ?? null) {
            'chess' => $this->chessChallengeUrl !== null,
            'board' => $this->chosenMode === BoardGame::CORRESPONDENCE,
            default => false,
        };
    }

    /** The height the next mined block gets. */
    #[Computed]
    public function nextBlock(): int
    {
        $season = Seasons::live();

        return $season === null ? 1 : (int) $season->attestations()->max('height') + 1;
    }

    /** The group of a verdict (GROUPS). */
    public function groupOf(RatedPairVerdict $verdict): string
    {
        return match (true) {
            $verdict->status === RatedPairVerdict::FITS => 'fits',
            $verdict->status === RatedPairVerdict::FITS_ONCE => 'once',
            $verdict->reason === 'not-connected' => 'list',
            $verdict->reason === 'not-trusted' => 'trust',
            $verdict->reason === 'same-subtree' => 'circle',
            $verdict->reason === 'pairing-daily-limit' => 'today',
            $verdict->reason === 'player-daily-limit' => 'day',
            $verdict->reason === 'pairing-season-limit' => 'season',
            $verdict->reason === 'same-clan' => 'clan',
            default => 'game',
        };
    }

    /**
     * The seven check cubes of a verdict (Vertrauen, Liste, Clan, Kreis, Heute, Season, Dein Tag): rule 1
     * split into its trust and its list half, `once` for a circle pair with its block still free.
     *
     * @return array<string, 'ok'|'bad'|'once'|'info'>
     */
    public function cubes(RatedPairVerdict $verdict): array
    {
        $status = fn (ConsensusRule $rule): string => $verdict->check($rule)['status'] ?? 'info';
        $trust = $verdict->check(ConsensusRule::TrustedAndConnected)['facts'] ?? [];

        if ($trust === []) {
            return array_fill_keys(['trust', 'list', 'clan', 'circle', 'today', 'season', 'day'], 'info');
        }

        $trusted = $trust['available'] && ! $trust['viewer_barred'] && ! $trust['opponent_barred']
            && $trust['viewer_rank'] >= $trust['minimum'] && $trust['opponent_rank'] >= $trust['minimum'];
        $circle = $verdict->check(ConsensusRule::SameSubtree);

        return [
            'trust' => $trusted ? 'ok' : 'bad',
            'list' => $trust['relation'] === 'mutual' ? 'ok' : 'bad',
            'clan' => $status(ConsensusRule::SameClan),
            'circle' => $circle['status'] === 'bad' ? 'bad' : (($circle['facts']['left'] ?? null) === 1 ? 'once' : 'ok'),
            'today' => $status(ConsensusRule::PairingPerDay),
            'season' => $status(ConsensusRule::PairingPerSeason),
            'day' => $status(ConsensusRule::DailyLimit),
        ];
    }

    /**
     * What an opponent card says (Blocking catalogue of the plan): the label, the concrete fact, and the
     * one way out (`action`): start, opponent-button (add / accept), nudge, trust, circle, countdown, games
     * or none.
     *
     * @return array{label: string, fact: string, action: string, next_day: CarbonImmutable|null}
     */
    public function card(RatedPairVerdict $verdict): array
    {
        $viewer = auth()->user();
        $name = $verdict->opponent->displayName();
        $rule1 = $verdict->check(ConsensusRule::TrustedAndConnected)['facts'] ?? [];
        $relation = $rule1['relation'] ?? 'none';
        // Privacy: numbers and circles of another player only between players who list each other or who asked you.
        $related = in_array($relation, ['mutual', 'lists-you'], true);
        $circle = $verdict->check(ConsensusRule::SameSubtree)['facts'] ?? [];
        $anchor = $related && ($circle['anchor'] ?? null) !== null ? ($this->anchorNames[$circle['anchor']] ?? null) : null;
        $card = fn (string $label, string $fact, string $action, ?CarbonImmutable $next = null): array => ['label' => $label, 'fact' => $fact, 'action' => $action, 'next_day' => $next];

        return match ($this->groupOf($verdict)) {
            'fits' => $card(__('Fits'), __('You list each other, other clans, other circles'), 'start'),
            'once' => $card($anchor === null ? __('Same circle, 1 block this season') : __('Same circle via :anchor, 1 block this season', ['anchor' => $anchor]),
                __('After this block the pair mines nothing more this season'), 'start'),
            'list' => match ($relation) {
                'listed' => $card(__('Waiting for :name', ['name' => $name]), __('You list :name, :name does not list you yet', ['name' => $name]), 'nudge'),
                'lists-you' => $card(__(':name asked you', ['name' => $name]), __(':name lists you, you do not list :name yet', ['name' => $name]), 'opponent-button'),
                default => $card(__('Not on each other\'s lists'), __('Neither of you lists the other'), 'opponent-button'),
            },
            'trust' => match (true) {
                ($verdict->check(ConsensusRule::TrustedAndConnected)['subject'] ?? null) === $viewer?->pubkey
                    => $card(__('You are not Trusted yet'), __('You: rank :rank, Trusted from :minimum', ['rank' => $rule1['viewer_rank'], 'minimum' => $rule1['minimum']]), 'trust'),
                (bool) ($rule1['opponent_barred'] ?? false) => $card(__(':name cannot play rated at the moment.', ['name' => $name]), __('Trusted from rank :minimum', ['minimum' => $rule1['minimum']]), 'none'),
                $related => $card(__(':name is not Trusted yet', ['name' => $name]), __('Rank :rank of :minimum', ['rank' => $rule1['opponent_rank'], 'minimum' => $rule1['minimum']]), 'trust'),
                default => $card(__(':name is not Trusted yet', ['name' => $name]), __('Trusted from rank :minimum', ['minimum' => $rule1['minimum'] ?? RatedTrustGate::minimum()]), 'trust'),
            },
            'circle' => $card(__('Circle block used this season'), $anchor === null
                ? trans_choice(':count of :limit circle block mined|:count of :limit circle blocks mined', (int) ($circle['blocks'] ?? 0), ['limit' => $circle['limit'] ?? 0])
                : trans_choice(':count of :limit circle block mined, via :anchor|:count of :limit circle blocks mined, via :anchor', (int) ($circle['blocks'] ?? 0), ['limit' => $circle['limit'] ?? 0, 'anchor' => $anchor]), 'circle'),
            'today' => (function () use ($verdict, $card): array {
                $facts = $verdict->check(ConsensusRule::PairingPerDay)['facts'];

                return $card(__('Mined today already'), __(':count of :limit blocks today for this pair, free from 00:00 UTC', ['count' => $facts['blocks'], 'limit' => $facts['limit']]), 'countdown', $facts['next_day']);
            })(),
            'day' => (function () use ($verdict, $card): array {
                $facts = $verdict->check(ConsensusRule::DailyLimit)['facts'];

                return $card(trans_choice('You mined :count block today|You mined :count blocks today', (int) $facts['viewer_blocks']), __(':count of :limit blocks today', ['count' => $facts['viewer_blocks'], 'limit' => $facts['limit']]), 'countdown', $facts['next_day']);
            })(),
            'season' => (function () use ($verdict, $card): array {
                $facts = $verdict->check(ConsensusRule::PairingPerSeason)['facts'];

                return $card(__(':count of :limit blocks this season', ['count' => $facts['blocks'], 'limit' => $facts['limit']]), __('This pair has mined its blocks for the season'), 'none');
            })(),
            'clan' => $card(__('Same clan'), __('You are both in :clan, counted at the start', ['clan' => $this->clanNames[$verdict->check(ConsensusRule::SameClan)['facts']['opponent_clan'] ?? ''] ?? __('one clan')]), 'clan'),
            default => $card(__('This game mines nothing (yet)'), \App\Support\SeasonChain\ChainOverview::reasonLabel((string) $verdict->reason), 'games'),
        };
    }

    /** The names of the trust circles' anchors the verdicts name, one read. @return array<string, string> */
    #[Computed]
    public function anchorNames(): array
    {
        $anchors = collect($this->verdicts)->map(fn (RatedPairVerdict $verdict): ?string => $verdict->check(ConsensusRule::SameSubtree)['facts']['anchor'] ?? null)->filter()->unique()->values()->all();

        return $anchors === [] ? [] : User::query()->whereIn('pubkey', $anchors)->get()->mapWithKeys(fn (User $user): array => [$user->pubkey => $user->displayName()])->all();
    }

    /** The clans of same-clan verdicts by address (Clan::address()), one read. @return array<string, string> */
    #[Computed]
    public function clanNames(): array
    {
        $addresses = collect($this->verdicts)->filter(fn (RatedPairVerdict $verdict): bool => $verdict->reason === 'same-clan')
            ->map(fn (RatedPairVerdict $verdict): ?string => $verdict->check(ConsensusRule::SameClan)['facts']['opponent_clan'] ?? null)->filter()->unique()->values()->all();

        if ($addresses === []) {
            return [];
        }

        $slugs = array_map(fn (string $address): string => (string) Str::afterLast($address, ':'), $addresses);

        return Clan::query()->whereIn('slug', $slugs)->get()->mapWithKeys(fn (Clan $clan): array => [$clan->address() => $clan->name])->only($addresses)->all();
    }
}; ?>

@php
    $viewer = auth()->user();
    $live = Seasons::live() !== null;
    $trust = $this->trust;
    $lists = $this->lists;
    $tile = $this->tile;
    $mode = $this->chosenMode;
    $hyper = ($tile['kind'] ?? null) === 'hyper';
    $verdicts = $this->verdicts;
    $sats = fn (int $value): string => \App\Support\PreSeason::formatSats($value);
    $groups = array_fill_keys($this::GROUPS, []);
    foreach ($verdicts as $verdict) {
        $groups[$this->groupOf($verdict)][] = $verdict;
    }
    $groups = array_filter($groups);
    $counts = ['fits' => count($groups['fits'] ?? []), 'once' => count($groups['once'] ?? []), 'blocked' => count(array_filter($verdicts, fn ($verdict): bool => ! $verdict->mines()))];
    $selected = $this->selected;
    $groupMeta = [
        'fits' => ['check', __('Fit')], 'once' => ['link', __('Fit once')], 'list' => ['user', __('Not on each other\'s lists')], 'trust' => ['shield-check', __('Not Trusted yet')],
        'circle' => ['link', __('Circle block used')], 'today' => ['clock', __('Mined today already')], 'day' => ['list', __('Your daily limit')], 'season' => ['calendar', __('Season limit of the pair')],
        'clan' => ['flag', __('Same clan')], 'game' => ['lock', __('This game mines nothing (yet)')],
    ];
    $cubeMeta = ['trust' => ['shield-check', __('Trust')], 'list' => ['user', __('List')], 'clan' => ['flag', __('Clan')], 'circle' => ['link', __('Circle')], 'today' => ['clock', __('Today')], 'season' => ['calendar', __('Season')], 'day' => ['list', __('Your day')]];
    $cubeClass = fn (string $state): string => match ($state) { 'ok' => 'border-win-ring text-win', 'bad' => 'border-live-ring bg-live-tint text-loss', 'once' => 'border-btc text-btc', default => 'border-line text-ink-3' };
    $stateWord = fn (string $state): string => match ($state) { 'ok' => __('ok'), 'bad' => __('blocked'), 'once' => __('once'), default => __('not checked') };
    $steps = [
        ['game', __('Game'), $tile['name'] ?? null],
        ['mode', __('Mode'), $tile !== null && $mode !== null ? $this->modeLabel($tile['slug'], $mode) : null],
        ['opponent', __('Opponent'), $hyper && $mode !== null ? __('At the table') : $selected?->opponent->displayName()],
        ['start', __('Start the match'), $mode !== null && ($hyper || $selected !== null) ? __('Block :height', ['height' => $this->nextBlock]) : null],
    ];
    $nowStep = collect($steps)->search(fn (array $step): bool => $step[2] === null);
    // The Nostr opponent invite (P5): a note the viewer signs ("add me as an opponent, then we mine"), SharePosts
    // `opponent-invite`; full width where it takes the start button's place.
    $inviteWide = '[&_[data-test=share-post]]:h-[52px] [&_[data-test=share-post]]:w-full';
@endphp

{{--
    The wizard (MiningWizard.dc.html): the title, the trust path strip, then on the left the stepper, game tiles, modes and
    opponents, on the right the start card (R1: 8 + 4 columns). A legacy chain link (/mining#block-N, #season-payouts)
    never reaches the server with its hash: the root moves it to /mining/chain on load.
--}}
<div class="flex grow flex-col gap-4 px-4 pt-4 pb-10 lg:gap-6 lg:px-12 lg:pt-8" data-test="mining-wizard" data-state="{{ match (true) { ! $live => 'rest', ! $viewer instanceof User => 'guest', ! ($trust['trusted'] ?? false) => 'not-trusted', default => 'ready' } }}"
     x-data x-init="if (/^#(block-\d+|season-payouts)$/.test(location.hash)) { location.replace(@js(route('mining.chain')) + location.hash) }">
    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <h1 class="rv-h1 max-lg:text-[24px]">{{ $this->heading() }}</h1>
        @if ($live)
            <span class="rv-tag is-ok" data-test="season-state">{{ __('Live since :date', ['date' => Seasons::live()->genesis_at->locale(app()->getLocale())->translatedFormat('j M')]) }}</span>
        @endif
        <a href="{{ route('mining.chain') }}" class="rv-lk ml-auto inline-flex min-h-11 items-center text-[13px]" data-test="wizard-chain-link">{{ __('The chain') }}</a>
    </div>

    @if (! $live)
        <section class="rv-card flex max-w-[680px] flex-col gap-3 p-4 lg:p-6" data-test="wizard-empty" data-empty="rest">
            <h2 class="rv-h2">{{ __('The chain rests') }}</h2>
            <p class="m-0 max-w-[68ch] text-[13px] text-ink-2">{{ Seasons::restMessage($viewer instanceof User ? $viewer : null) }}</p>
            <a href="{{ route('mining.chain') }}" class="rv-b2 self-start">{{ __('See the chain') }}</a>
        </section>
    @elseif (! $viewer instanceof User)
        <section class="rv-card flex max-w-[680px] flex-col gap-3 p-4 lg:p-6" data-test="wizard-empty" data-empty="guest">
            <span class="flex gap-1.5" aria-hidden="true">@foreach ($cubeMeta as $meta)<span class="size-6 rounded-[2px] border border-line"></span>@endforeach</span>
            <h2 class="rv-h2">{{ __('Log in to see your opponents') }}</h2>
            <p class="m-0 max-w-[60ch] text-[13px] text-ink-2">{{ __('The wizard checks every opponent against the Season rules.') }}</p>
            <a href="{{ route('login') }}" class="rv-b self-start" data-test="wizard-login">{{ __('Log in') }}</a>
        </section>
    @else
        {{-- The path strip: own trust rank, the mutual list, open requests, how trust rises. --}}
        <section aria-label="{{ __('Your path to :season', ['season' => BadgeCopy::season(Seasons::live()->slug)]) }}" class="rv-card grid grid-cols-1 divide-y divide-hairline sm:grid-cols-2 sm:divide-y-0 xl:grid-cols-4 xl:divide-x" data-test="wizard-path">
            <div class="flex items-start gap-3 p-3 lg:p-4" data-test="wizard-path-trust">
                <x-icon name="shield-check" :size="18" @class(['mt-0.5 shrink-0', 'text-win' => $trust['trusted'], 'text-loss' => ! $trust['trusted']]) />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('Your trust') }}</span>
                    @if ($trust['available'])
                        <b class="text-[15px] whitespace-nowrap">{{ __('Rank :rank · Trusted from :minimum', ['rank' => $trust['rank'], 'minimum' => $trust['minimum']]) }}</b>
                        <span @class(['rv-tag self-start', 'is-ok' => $trust['trusted'], 'is-bad' => ! $trust['trusted']])>{{ $trust['trusted'] ? __('Trusted') : __('not Trusted yet') }}</span>
                    @else
                        <b class="text-[13px]">{{ RatedTrustGate::message(RatedTrustGate::NOT_COMPUTED) }}</b>
                    @endif
                </div>
            </div>
            <div class="flex items-start gap-3 p-3 lg:p-4" data-test="wizard-path-list">
                <x-icon name="user" :size="18" class="mt-0.5 shrink-0 text-ink-2" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('Your opponent list') }}</span>
                    <b class="text-[15px] whitespace-nowrap">{{ trans_choice(':count mutual|:count mutual', count($lists['mutual'])) }} <span class="text-xs font-normal text-ink-2">{{ __('of :count', ['count' => count($lists['entries'])]) }}</span></b>
                    <a href="{{ route('settings.opponents') }}" class="rv-lk self-start text-[13px]">{{ __('Manage the list') }}</a>
                </div>
            </div>
            <div class="flex items-start gap-3 p-3 lg:p-4" data-test="wizard-path-requests">
                <x-icon name="bell" :size="18" class="mt-0.5 shrink-0 text-ink-2" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('Opponent requests') }}</span>
                    <b class="text-[15px] whitespace-nowrap">{{ trans_choice(':count open|:count open', count($lists['requests'])) }}</b>
                    @if ($lists['requests'] !== [])
                        <a href="{{ route('settings.opponents') }}#requests" class="rv-lk self-start text-[13px]">{{ __('See the requests') }}</a>
                    @endif
                </div>
            </div>
            <div class="flex items-start gap-3 p-3 lg:p-4" data-test="wizard-path-how">
                <x-icon name="shield-check" :size="18" class="mt-0.5 shrink-0 text-btc" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('How trust rises') }}</span>
                    <span class="text-[13px] leading-snug text-ink-2">{{ __('A member lists you as an opponent. Games do not count.') }}</span>
                    <a href="{{ route('settings.opponents') }}#trust" class="rv-lk self-start text-[13px]" data-test="wizard-how-trust">{{ __('How it rises') }}</a>
                </div>
            </div>
        </section>

        @if (! $trust['trusted'])
            {{-- Not Trusted (T10): the rank and the two ways up; no opponent can fit before. --}}
            <section class="rv-card flex max-w-[680px] flex-col gap-3 p-4 lg:p-6" data-test="wizard-empty" data-empty="not-trusted">
                <span class="rv-tag is-bad self-start">{{ __('Rank :rank of :minimum', ['rank' => $trust['rank'], 'minimum' => $trust['minimum']]) }}</span>
                <h2 class="rv-h2">{{ $trust['available'] ? __('You have rank :rank of :minimum', ['rank' => $trust['rank'], 'minimum' => $trust['minimum']]) : __('Trust ranks are not computed yet') }}</h2>
                <p class="m-0 max-w-[60ch] text-[13px] text-ink-2">{{ __('From :minimum you are Trusted. A member who lists you as an opponent raises your rank.', ['minimum' => $trust['minimum']]) }}</p>
                <div class="flex flex-wrap gap-3">
                    <div data-test="wizard-invite"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite a member')" :downloads="false" wire:key="wizard-invite-trust" /></div>
                    <a href="{{ route('settings.opponents') }}#trust" class="rv-b2">{{ __('How trust rises') }}</a>
                </div>
            </section>
        @else
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-12 lg:gap-6">
                <div class="flex min-w-0 flex-col gap-4 lg:col-span-7 lg:gap-6 xl:col-span-8">
                    {{-- Stepper: Spiel → Modus → Gegner → Start (Block N); a chosen step opens again on a click. --}}
                    <nav aria-label="{{ __('Wizard steps') }}" data-test="wizard-stepper" data-now="{{ $nowStep === false ? 'done' : $steps[$nowStep][0] }}">
                        <ol class="m-0 grid list-none grid-cols-2 gap-2 p-0 sm:grid-cols-4">
                            @foreach ($steps as $index => [$key, $label, $value])
                                @php $state = $value !== null ? 'done' : ($index === $nowStep ? 'now' : 'next'); @endphp
                                <li class="flex min-w-0" data-test="wizard-step-{{ $key }}" data-state="{{ $state }}" aria-current="{{ $index === $nowStep ? 'step' : 'false' }}">
                                    @php $stepClass = ['flex min-h-14 w-full min-w-0 items-center gap-3 rounded-[4px] border px-3 py-2 text-left', 'border-line bg-card' => $state === 'done', 'border-btc bg-btc-tint' => $state === 'now', 'border-dashed border-line' => $state === 'next']; @endphp
                                    @if ($state === 'done' && in_array($key, ['game', 'mode'], true))
                                        <button type="button" wire:click="change('{{ $key }}')" @class([...$stepClass, 'cursor-pointer hover:border-btc']) data-test="wizard-change-{{ $key }}" aria-label="{{ __(':step: :value, change', ['step' => $label, 'value' => $value]) }}">
                                    @else
                                        <span @class($stepClass)>
                                    @endif
                                        <span @class(['rv-n shrink-0', 'is-o' => $state === 'now'])>@if ($state === 'done')<x-icon name="check" :size="14" class="text-win" />@else{{ $index + 1 }}@endif</span>
                                        <span class="flex min-w-0 flex-col">
                                            <span class="text-xs text-ink-2">{{ $label }}</span>
                                            <b class="truncate text-[13px]">{{ $value ?? match ($key) { 'game' => __('Pick a game'), 'mode' => __('Pick a mode'), 'opponent' => __('Pick an opponent'), default => __('Block :height', ['height' => $this->nextBlock]) } }}</b>
                                        </span>
                                    @if ($state === 'done' && in_array($key, ['game', 'mode'], true))
                                        </button>
                                    @else
                                        </span>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    </nav>

                    @if ($tile === null)
                        <section aria-labelledby="wizard-games-h" class="flex flex-col gap-3" data-test="wizard-games">
                            <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                <h2 id="wizard-games-h" class="rv-h2">{{ __('Game') }}</h2>
                                <span class="rv-m">{{ trans_choice(':count game mines now|:count games mine now', count($this->games)) }}</span>
                            </div>
                            <ul class="m-0 grid list-none grid-cols-2 gap-3 p-0 md:grid-cols-3 xl:grid-cols-5">
                                @foreach ($this->games as $game)
                                    <li class="flex min-w-0" wire:key="wizard-game-{{ $game['slug'] }}">
                                        <button type="button" wire:click="pickGame('{{ $game['slug'] }}')" class="flex w-full min-w-0 cursor-pointer flex-col overflow-hidden rounded-[4px] border border-line bg-card text-left hover:border-btc" data-test="wizard-game" data-game="{{ $game['slug'] }}">
                                            <x-game-cover :game="$game['slug']" size="thumb" class="aspect-video h-auto w-full object-cover" />
                                            <span class="flex min-w-0 flex-col gap-0.5 p-2.5">
                                                <b class="truncate text-[13px]">{{ $game['name'] }}</b>
                                                <span class="truncate text-xs text-btc-hi tabular-nums">{{ count($game['modes']) > 1 ? __('up to :sats sats', ['sats' => $sats($game['max'])]) : __(':sats sats', ['sats' => $sats($game['max'])]) }}</span>
                                            </span>
                                        </button>
                                    </li>
                                @endforeach
                                @if ($this->seriesGames !== [])
                                    <li class="flex min-w-0" data-test="wizard-series" title="{{ implode(', ', $this->seriesGames) }}">
                                        <span class="flex min-h-24 w-full items-center justify-center rounded-[4px] border border-dashed border-line p-3 text-center text-xs text-ink-2">{{ __('Series games do not mine yet') }}</span>
                                    </li>
                                @endif
                            </ul>
                        </section>
                    @elseif ($mode === null)
                        <section aria-labelledby="wizard-modes-h" class="flex flex-col gap-3" data-test="wizard-modes">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <h2 id="wizard-modes-h" class="rv-h2">{{ __('Mode') }}</h2>
                                <span class="rv-m">{{ __('sats per winner') }}</span>
                                @if ($this->moves !== null)
                                    <span class="rv-tag ml-auto" data-test="wizard-moves">{{ __('counts from move :moves', ['moves' => $this->moves]) }}</span>
                                @endif
                            </div>
                            <ul class="m-0 grid list-none grid-cols-1 gap-3 p-0 sm:grid-cols-3">
                                @foreach ($tile['modes'] as $modeKey => $pays)
                                    <li class="flex min-w-0" wire:key="wizard-mode-{{ $modeKey }}">
                                        <button type="button" wire:click="pickMode('{{ $modeKey }}')" class="flex min-h-14 w-full cursor-pointer items-center justify-between gap-3 rounded-[4px] border border-line bg-card px-4 text-left hover:border-btc" data-test="wizard-mode" data-mode="{{ $modeKey }}">
                                            <span class="truncate text-[14px]">{{ $this->modeLabel($tile['slug'], $modeKey) }}</span>
                                            <b class="font-display text-[18px] text-btc-hi tabular-nums">{{ $sats($pays) }}</b>
                                        </button>
                                    </li>
                                @endforeach
                            </ul>
                        </section>
                    @elseif ($hyper)
                        {{-- Hyperbitcoinization: no pre-start check (plan scope); the conditions a table needs to mine. --}}
                        <section class="rv-card flex flex-col gap-3 p-4 lg:p-6" data-test="wizard-hyper">
                            <h2 class="rv-h2">{{ __('What a table needs to mine') }}</h2>
                            <ul class="m-0 flex list-none flex-wrap gap-2 p-0">
                                @foreach ([__('Every seat Trusted'), __('All list each other'), __('No bots')] as $condition)
                                    <li class="inline-flex min-h-8 items-center gap-2 rounded-[4px] border border-line px-3 text-[13px]"><x-icon name="check" :size="14" class="text-ink-2" />{{ $condition }}</li>
                                @endforeach
                            </ul>
                            <p class="m-0 text-xs text-ink-3">{{ __('Checked after the match.') }}</p>
                        </section>
                    @else
                        <section aria-labelledby="wizard-opponents-h" class="flex flex-col gap-3" data-test="wizard-opponents">
                            <div class="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <h2 id="wizard-opponents-h" class="rv-h2">{{ __('Opponent') }}</h2>
                                <ul class="m-0 flex list-none flex-wrap gap-2 p-0" aria-label="{{ __('Summary') }}" data-test="wizard-summary">
                                    <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-win-ring px-3 text-[13px] whitespace-nowrap" data-test="wizard-summary-fits"><b class="font-display text-[16px] text-win">{{ $counts['fits'] }}</b>{{ __('fit') }}</li>
                                    <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-btc px-3 text-[13px] whitespace-nowrap" data-test="wizard-summary-once"><b class="font-display text-[16px] text-btc">{{ $counts['once'] }}</b>{{ __('fit once') }}</li>
                                    <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-live-ring px-3 text-[13px] whitespace-nowrap" data-test="wizard-summary-blocked"><b class="font-display text-[16px] text-loss">{{ $counts['blocked'] }}</b>{{ __('blocked') }}</li>
                                </ul>
                                <span class="rv-m inline-flex items-center gap-1.5 lg:ml-auto"><x-icon name="clock" :size="14" />{{ __('checked now, for :game :mode', ['game' => $tile['name'], 'mode' => $this->modeLabel($tile['slug'], $mode)]) }}</span>
                            </div>
                            <ul class="m-0 flex list-none flex-wrap gap-x-4 gap-y-1 p-0 text-xs text-ink-2" aria-label="{{ __('The checks') }}" data-test="wizard-legend">
                                @foreach ($cubeMeta as $key => [$icon, $label])
                                    <li class="inline-flex items-center gap-1.5" data-cube="{{ $key }}"><x-icon :name="$icon" :size="14" />{{ $label }}</li>
                                @endforeach
                                @if ($this->moves !== null)
                                    <li class="inline-flex items-center gap-1.5" data-test="wizard-moves">{{ __('counts from move :moves', ['moves' => $this->moves]) }}</li>
                                @endif
                            </ul>


                            @if ($verdicts === [])
                                <p class="m-0 text-[13px] text-ink-2" data-test="wizard-no-candidates">{{ __('Nobody to check yet: nobody lists you, you list nobody, and you have not played anyone.') }}</p>
                            @endif

                            @foreach ($groups as $group => $members)
                                <div class="flex flex-col gap-2" @if ($group === 'fits') id="wizard-fits" @endif data-test="wizard-group" data-group="{{ $group }}" wire:key="wizard-group-{{ $group }}">
                                    {{-- Design call (P3): the group header is the icon and the count only; the cards carry the words. --}}
                                    <h3 class="m-0 inline-flex items-center gap-2 text-[13px] font-normal text-ink-2" aria-label="{{ $groupMeta[$group][1] }}: {{ count($members) }}" title="{{ $groupMeta[$group][1] }}">
                                        <x-icon :name="$groupMeta[$group][0]" :size="14" @class(['text-win' => $group === 'fits', 'text-btc' => $group === 'once', 'text-loss' => ! in_array($group, ['fits', 'once'], true)]) />
                                        <span aria-hidden="true" class="rounded-[2px] bg-raised px-1.5 text-xs tabular-nums" data-test="wizard-group-count">{{ count($members) }}</span>
                                    </h3>
                                    @foreach ($members as $verdict)
                                        @php
                                            $card = $this->card($verdict);
                                            $user = $verdict->opponent;
                                            $isSelected = $selected !== null && $selected->opponent->id === $user->id;
                                        @endphp
                                        <article @class(['flex min-w-0 flex-col gap-2 rounded-[4px] border-l-[3px] bg-card p-3 shadow-ring lg:p-4',
                                                    'border-win' => $group === 'fits', 'border-btc' => $group === 'once', 'border-loss' => ! $verdict->mines(), 'outline outline-1 outline-btc' => $isSelected])
                                                 data-test="wizard-opponent" data-status="{{ $verdict->status }}" data-reason="{{ $verdict->reason ?? '' }}" data-npub="{{ $user->npub }}" wire:key="wizard-opponent-{{ $user->id }}">
                                            <div class="flex min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                            @if ($verdict->mines())
                                                <button type="button" wire:click="pickOpponent('{{ $user->npub }}')" class="flex min-h-11 min-w-0 cursor-pointer items-center gap-2 text-left" data-test="wizard-pick" aria-pressed="{{ $isSelected ? 'true' : 'false' }}">
                                                    <x-avatar :user="$user" :size="28" class="shrink-0 rounded-full" /><b class="truncate text-[14px]">{{ $user->displayName() }}</b>
                                                </button>
                                            @else
                                                <span class="flex min-h-11 min-w-0 items-center gap-2"><x-avatar :user="$user" :size="28" class="shrink-0 rounded-full" /><b class="truncate text-[14px]">{{ $user->displayName() }}</b></span>
                                            @endif
                                            <ul class="m-0 flex list-none gap-1 p-0" aria-label="{{ __('Checks for :name', ['name' => $user->displayName()]) }}" data-test="wizard-cubes">
                                                @foreach ($this->cubes($verdict) as $key => $state)
                                                    <li class="flex size-7 items-center justify-center rounded-[2px] border {{ $cubeClass($state) }}" data-cube="{{ $key }}" data-state="{{ $state }}" role="img" aria-label="{{ $cubeMeta[$key][1] }}: {{ $stateWord($state) }}" title="{{ $cubeMeta[$key][1] }}: {{ $stateWord($state) }}">
                                                        <x-icon :name="$cubeMeta[$key][0]" :size="14" />
                                                    </li>
                                                @endforeach
                                            </ul>
                                            </div>
                                            <div class="flex min-w-0 flex-wrap items-end justify-between gap-x-4 gap-y-2">
                                            <div class="flex min-w-0 flex-[1_1_16rem] flex-col gap-0.5">
                                                <b class="text-[13px]" data-test="wizard-card-label">{{ $card['label'] }}</b>
                                                <span class="text-xs leading-snug text-ink-2" data-test="wizard-card-fact">{{ $card['fact'] }}</span>
                                            </div>
                                            <div class="flex min-w-0 max-md:w-full md:justify-end" data-test="wizard-way-out" data-action="{{ $card['action'] }}">
                                                @switch ($card['action'])
                                                    @case ('start')
                                                        @if ($this->startsChallenge())
                                                            <a href="{{ $this->startUrl($user) }}" class="rv-b is-sm whitespace-nowrap max-md:w-full" data-test="wizard-card-start">{{ __('Challenge') }}</a>
                                                        @else
                                                            <button type="button" wire:click="pickOpponent('{{ $user->npub }}')" class="rv-b2 is-sm whitespace-nowrap max-md:w-full" data-test="wizard-card-pick">{{ $isSelected ? __('Selected') : __('Choose') }}</button>
                                                        @endif
                                                        @break
                                                    @case ('opponent-button')
                                                        <livewire:opponent-button :player="$user" inline :note="false" :wire:key="'wizard-add-'.$user->id" />
                                                        @break
                                                    @case ('nudge')
                                                        {{-- The Nostr nudge (P5): the invite note, mentioning the player who has not listed the viewer back. --}}
                                                        <div class="min-w-0 max-md:w-full" data-test="wizard-nudge"><livewire:share-button type="opponent-nudge" :moment="$user->npub" :label="__('Nudge on Nostr')" :downloads="false" :wire:key="'wizard-nudge-'.$user->id" /></div>
                                                        @break
                                                    @case ('trust')
                                                        <a href="{{ route('settings.opponents') }}#trust" class="rv-b2 is-sm whitespace-nowrap max-md:w-full">{{ __('How trust rises') }}</a>
                                                        @break
                                                    @case ('circle')
                                                        <a href="{{ route('settings.opponents') }}" class="rv-b2 is-sm whitespace-nowrap max-md:w-full">{{ __('A second opponent opens your circle') }}</a>
                                                        @break
                                                    @case ('countdown')
                                                        <span class="inline-flex flex-col items-start gap-1 text-xs text-ink-2 md:items-end">{{ __('Again tomorrow') }}<x-ui.countdown :at="$card['next_day']" units="hms" size="sm" :label="__('Again in')" /></span>
                                                        @break
                                                    @case ('clan')
                                                        <span class="text-xs text-ink-2">{{ __('No way out: pick another opponent') }}@if ($counts['fits'] + $counts['once'] > 0) · <a href="#wizard-fits" class="rv-lk">{{ __('Fitting opponents') }}</a>@endif</span>
                                                        @break
                                                    @case ('games')
                                                        <button type="button" wire:click="change('game')" class="rv-b2 is-sm whitespace-nowrap">{{ __('Games that mine') }}</button>
                                                        @break
                                                    @default
                                                        <span class="text-xs text-ink-3">{{ __('No way out this season') }}</span>
                                                @endswitch
                                            </div>
                                            </div>
                                        </article>
                                    @endforeach
                                </div>
                            @endforeach

                            {{-- Without a pick the start card holds the same invite (no mutual opponent, all blocked): one button, not two. --}}
                            @if ($selected !== null)
                            <div class="self-start" data-test="wizard-invite-more"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite more opponents')" :downloads="false" wire:key="wizard-invite-more" /></div>
                            @endif
                        </section>
                    @endif

                    {{-- Phone: the start of the selected opponent stays above the tab bar while the list scrolls; a child of the column, not of the list, so sticky can lift it above the list's top. --}}
                    @if ($selected !== null)
                        <div class="sticky bottom-[calc(var(--tabbar-h,0px)+8px)] z-10 flex flex-col gap-2 rounded-[4px] border border-btc bg-ground p-3 shadow-ring lg:hidden" data-test="wizard-start-phone">
                            <div class="flex items-center gap-2 text-[13px]">
                                <b class="truncate">{{ $selected->opponent->displayName() }}</b>
                                <span class="truncate text-xs text-ink-2">{{ $tile['name'] }} {{ $this->modeLabel($tile['slug'], $mode) }}</span>
                                <b class="ml-auto font-display text-[16px] whitespace-nowrap text-btc-hi tabular-nums">{{ __(':sats sats', ['sats' => $sats($tile['modes'][$mode])]) }}</b>
                            </div>
                            <a href="{{ $this->startUrl($selected->opponent) }}" class="rv-b h-12 w-full" data-test="wizard-start-button-phone">{{ $this->startsChallenge() ? __('Challenge :name', ['name' => $selected->opponent->displayName()]) : __('Join the rated queue') }}</a>
                        </div>
                    @elseif ($tile !== null && $mode !== null && ! $hyper)
                        {{-- Phone, nobody fits (no mutual opponent, all blocked): the invite stands in for the start and stays above the tab bar, as the start bar does. --}}
                        <div class="sticky bottom-[calc(var(--tabbar-h,0px)+8px)] z-10 flex flex-col gap-2 rounded-[4px] border border-btc bg-ground p-3 shadow-ring lg:hidden" data-test="wizard-invite-phone">
                            <b class="text-[13px]">{{ $lists['mutual'] === [] ? __('Nobody fits yet: invite opponents') : trans_choice('Your :count opponent is blocked right now|All :count opponents are blocked right now', $counts['blocked']) }}</b>
                            <div class="{{ $inviteWide }}" data-test="wizard-invite"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite opponents')" :downloads="false" wire:key="wizard-invite-phone" /></div>
                        </div>
                    @endif
                </div>

                {{-- The start card (right column; on a phone after the list, the sticky bar above stands in for it). --}}
                <aside class="flex min-w-0 flex-col gap-4 lg:col-span-5 xl:col-span-4" aria-label="{{ __('Start the match') }}">
                    <section class="rv-card flex flex-col gap-3 p-4 lg:p-6" data-test="wizard-start">
                        <div class="flex items-baseline justify-between gap-3">
                            <h2 class="rv-h2">{{ __('Start the match') }}</h2>
                            @if ($verdicts !== [])
                                <span class="rv-m inline-flex items-center gap-1.5"><x-icon name="clock" :size="14" />{{ __('checked now') }}</span>
                            @endif
                        </div>
                        @if ($tile === null || $mode === null)
                            <p class="m-0 text-[13px] text-ink-2" data-test="wizard-start-pending">{{ $tile === null ? __('Pick a game, then a mode.') : __('Pick a mode.') }}</p>
                        @elseif ($hyper)
                            <b class="font-display text-[30px] leading-tight text-btc-hi tabular-nums">{{ __(':sats sats', ['sats' => $sats($tile['modes'][$mode])]) }}</b>
                            <span class="rv-m">{{ __('per winner') }}</span>
                            <a href="{{ $this->startUrl(null) }}" class="rv-b h-[52px] w-full" data-test="wizard-start-button" data-target="hyper">{{ __('Sit down') }}</a>
                        @elseif ($selected !== null)
                            @php $cubes = $this->cubes($selected); @endphp
                            <div class="flex min-w-0 items-center gap-3">
                                <x-avatar :user="$viewer" :size="32" class="shrink-0 rounded-full" />
                                <span class="text-xs text-ink-2">{{ __('against') }}</span>
                                <x-avatar :user="$selected->opponent" :size="32" class="shrink-0 rounded-full" />
                                <span class="flex min-w-0 flex-col"><b class="truncate text-[14px]" data-test="wizard-start-opponent">{{ $selected->opponent->displayName() }}</b><span class="truncate text-xs text-ink-2">{{ $tile['name'] }} {{ $this->modeLabel($tile['slug'], $mode) }}</span></span>
                                <span class="ml-auto flex shrink-0 flex-col items-center rounded-[4px] border border-dashed border-btc px-2 py-1 text-btc" data-test="wizard-start-block"><span class="text-[10px]">{{ __('Block') }}</span><b class="font-display text-[18px] leading-none">{{ $this->nextBlock }}</b></span>
                            </div>
                            <b class="font-display text-[30px] leading-tight text-btc-hi tabular-nums" data-test="wizard-start-sats">{{ __(':sats sats', ['sats' => $sats($tile['modes'][$mode])]) }}</b>
                            <span class="rv-m -mt-2">{{ __('per winner') }}</span>
                            <a href="{{ $this->startUrl($selected->opponent) }}" class="rv-b h-[52px] w-full" data-test="wizard-start-button" data-target="{{ $this->startsChallenge() ? 'challenge' : 'queue' }}">{{ $this->startsChallenge() ? __('Challenge :name', ['name' => $selected->opponent->displayName()]) : __('Join the rated queue') }}</a>
                            <ul class="m-0 grid list-none grid-cols-2 gap-1.5 p-0" data-test="wizard-start-checks">
                                @foreach ($cubes as $key => $state)
                                    <li class="flex min-h-8 min-w-0 items-center gap-1.5 rounded-[4px] border px-2 text-xs {{ $cubeClass($state) }}" data-cube="{{ $key }}" data-state="{{ $state }}">
                                        <x-icon :name="$state === 'once' ? 'link' : 'check'" :size="12" class="shrink-0" /><span class="truncate text-ink">{{ $cubeMeta[$key][1] }}</span>
                                    </li>
                                @endforeach
                                @if ($this->moves !== null)
                                    <li class="flex min-h-8 min-w-0 items-center gap-1.5 rounded-[4px] border border-line px-2 text-xs text-ink-2" data-test="wizard-moves"><span class="truncate">{{ __('counts from move :moves', ['moves' => $this->moves]) }}</span></li>
                                @endif
                            </ul>
                            @if ($selected->status === RatedPairVerdict::FITS_ONCE)
                                <p class="m-0 text-xs text-btc" data-test="wizard-start-once">{{ __('Same circle: this block is your only one together this season.') }}</p>
                            @endif
                            @if ($tile['kind'] === 'chess')
                                {{-- The rated chess challenge to this opponent (chessChallengeUrl()). --}}
                                <div data-test="wizard-chess-challenge-slot" data-ready="{{ $this->chessChallengeUrl === null ? 'false' : 'true' }}">
                                    @if ($this->chessChallengeUrl === null)
                                        <p class="m-0 text-xs text-ink-3">{{ __('The rated queue pairs you with a mutual opponent who is online.') }}</p>
                                    @endif
                                </div>
                            @endif
                        @elseif ($lists['mutual'] === [])
                            {{-- No mutual opponent (T10): the Nostr invite (P5) takes the start button's place. --}}
                            <div class="flex flex-col gap-2" data-test="wizard-empty" data-empty="no-mutual">
                                <b class="text-[15px]">{{ __('Nobody fits yet: invite opponents') }}</b>
                                <p class="m-0 text-[13px] text-ink-2">{{ __('Whoever lists you back stands here with a challenge.') }}</p>
                                <div class="{{ $inviteWide }}" data-test="wizard-invite"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite opponents')" :downloads="false" wire:key="wizard-invite-empty" /></div>
                            </div>
                        @else
                            <div class="flex flex-col gap-2" data-test="wizard-empty" data-empty="all-blocked">
                                <b class="text-[15px]">{{ trans_choice('Your :count opponent is blocked right now|All :count opponents are blocked right now', $counts['blocked']) }}</b>
                                <p class="m-0 text-[13px] text-ink-2">{{ __('More opponents, more matches.') }}</p>
                                <div class="{{ $inviteWide }}" data-test="wizard-invite"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite opponents')" :downloads="false" wire:key="wizard-invite-blocked" /></div>
                                <a href="#wizard-opponents-h" class="rv-b2 w-full">{{ __('See the blocks') }}</a>
                            </div>
                        @endif
                    </section>
                </aside>
            </div>
        @endif
    @endif
</div>
