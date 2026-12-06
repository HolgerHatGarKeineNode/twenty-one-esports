<?php

use App\Games\GameRegistry;
use App\Models\BoardGame;
use App\Models\Clan;
use App\Models\TrustRank;
use App\Models\User;
use App\Support\Badges\BadgeCopy;
use App\Support\Board\BoardChallenges;
use App\Support\Board\BoardRuleViolation;
use App\Support\Board\RatedBoard;
use App\Support\Chess\ChessInvites;
use App\Support\Chess\ChessModes;
use App\Support\Chess\ChessRuleViolation;
use App\Support\Chess\DailyChallenges;
use App\Support\Chess\RatedChess;
use App\Support\GameNames;
use App\Support\Hyper\HyperMining;
use App\Support\Notifications\OnSite;
use App\Support\PageMeta;
use App\Support\SeasonChain\ConsensusRule;
use App\Support\SeasonChain\OpponentLists;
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
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * /mining, the Season 1 wizard (plan "Season 1 matchmaking wizard", P4; canvas boards MiningWizard,
 * MiningWizardPhone and MiningWizardStates; templates T8 + T10, rules R1, R3, R8, R12, R13, R14, R15, R16):
 * the viewer's own trust path, then game, mode and opponent, each opponent with the verdict of
 * RatedPairCheck (the consensus rules known before a match, checked now), and the start of the rated
 * match. The season chain that stood here moved to /mining/chain.
 *
 * "Herausfordern" sends in place (the owner, 2026-12-06: a start that led to another page lost the player): challenge()
 * calls the services the challenge pages call (ChessInvites, DailyChallenges, BoardChallenges) with what the wizard
 * decided, rated, colour random, no message, and the start card then says it was sent. Only a queue (a board game's
 * live mode with the opponent online, rated chess closed to the viewer, Hyperbitcoinization) still leads to its lobby,
 * labelled as the queue.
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

    /**
     * The challenge challenge() sent: to whom, of which kind (`invite` live chess, `daily` chess one move a day, `board`
     * a board game by correspondence) and for how long it stays open; null before one.
     *
     * @var array{npub: string, name: string, kind: 'invite'|'daily'|'board', game: string, open: int}|null
     */
    #[Locked]
    public ?array $sent = null;

    /** Why the last challenge() was refused, in the challenge pages' words; empty otherwise. */
    public string $challengeError = '';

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
        $this->forgetChallenge();
        unset($this->tile, $this->chosenMode, $this->verdicts, $this->selected, $this->chessChallengeOpen);
    }

    public function pickMode(string $mode): void
    {
        if ($this->tile === null || ! isset($this->tile['modes'][$mode])) {
            return;
        }

        $this->mode = $mode;
        $this->forgetChallenge();
        unset($this->chosenMode, $this->verdicts, $this->selected, $this->chessChallengeOpen);
    }

    public function pickOpponent(string $npub): void
    {
        $this->opponent = $npub;
        $this->challengeError = '';
        unset($this->selected, $this->chessChallengeOpen);
    }

    /** Back to a step: the game (everything after it is chosen again) or the mode. */
    public function change(string $step): void
    {
        if ($step === 'game') {
            $this->game = null;
        }

        $this->mode = null;
        $this->opponent = null;
        $this->forgetChallenge();
        unset($this->tile, $this->chosenMode, $this->verdicts, $this->selected, $this->chessChallengeOpen);
    }

    /**
     * "Herausfordern" in place: the rated challenge of this opponent in the chosen game and mode, sent through the service
     * the game's challenge page sends through, colour random, no message. Only an opponent whose card starts a challenge
     * (startsChallenge(): a mining verdict now, rated chess open to the viewer, a board game by correspondence) is
     * challenged; the services check the pair again (rated gate, open challenge, daily limit, cup and clan match). Live
     * chess whose opponent was searching starts the game at once and leads there; everything else stays in the wizard.
     */
    public function challenge(string $npub): void
    {
        $viewer = auth()->user();
        abort_unless($viewer instanceof User, 403);

        $this->challengeError = '';
        $verdict = collect($this->verdicts)->first(fn (RatedPairVerdict $verdict): bool => $verdict->mines() && $verdict->opponent->npub === $npub);
        $opponent = $verdict?->opponent;
        $tile = $this->tile;

        // The chess challenge is the selected opponent's (startsChallenge()): pick first, then challenge.
        if ($opponent !== null && $tile['kind'] === 'chess') {
            $this->opponent = $npub;
            unset($this->selected, $this->chessChallengeOpen);
        }

        if ($opponent === null || ! $this->startsChallenge($opponent)) {
            $this->challengeError = __('That did not work, please try again.');

            return;
        }

        try {
            if ($tile['kind'] === 'board') {
                app(BoardChallenges::class)->challenge($viewer, $opponent, $tile['slug'], 'random', true, '');
                $sent = ['kind' => 'board', 'open' => (int) config('esports.board_games.correspondence.challenge_hours')];
            } elseif (ChessModes::isLive((string) $this->chosenMode)) {
                $invite = app(ChessInvites::class)->invite($viewer, $opponent, (string) $this->chosenMode, true);

                // The opponent was searching: the game has started already.
                if ($invite->game !== null) {
                    $this->redirectRoute('games.show', ['game' => $invite->game]);

                    return;
                }

                $sent = ['kind' => 'invite', 'open' => (int) config('esports.chess.invite_seconds')];
            } else {
                app(DailyChallenges::class)->challenge($viewer, $opponent, 'random', '', true);
                $sent = ['kind' => 'daily', 'open' => (int) config('esports.chess.challenge_hours')];
            }
        } catch (ChessRuleViolation $violation) {
            $this->challengeError = $violation->challengeMessage($viewer, $opponent);

            return;
        } catch (BoardRuleViolation $violation) {
            $this->challengeError = $violation->challengeMessage($viewer, $opponent);

            return;
        }

        $this->opponent = $npub;
        $this->sent = ['npub' => $npub, 'name' => $opponent->displayName(), 'game' => $tile['slug'], ...$sent];
        unset($this->selected);
    }

    /**
     * The npub of the first opponent card that is a request (the opponent lists the viewer, the viewer not them), null
     * without one: the path strip's requests scroll to it.
     *
     * @param  array<int, RatedPairVerdict>  $verdicts
     */
    public function firstRequest(array $verdicts): ?string
    {
        foreach ($this::GROUPS as $group) {
            foreach ($verdicts as $verdict) {
                if ($this->groupOf($verdict) === $group && ($verdict->check(ConsensusRule::TrustedAndConnected)['facts']['relation'] ?? null) === 'lists-you') {
                    return $verdict->opponent->npub;
                }
            }
        }

        return null;
    }

    /** Whether the start card shows the challenge sent to this opponent (sent, in the chosen game). */
    public function sentTo(?User $opponent): bool
    {
        return $opponent !== null && $this->sent !== null && $this->sent['npub'] === $opponent->npub && $this->sent['game'] === ($this->tile['slug'] ?? null);
    }

    private function forgetChallenge(): void
    {
        $this->sent = null;
        $this->challengeError = '';
    }

    /** An add or accept in an opponent card (⚡opponent-button) changes the verdicts: render again. */
    #[On('opponent-list-changed')]
    public function listsChanged(): void
    {
        unset($this->lists, $this->candidates, $this->verdicts, $this->selected, $this->chessChallengeOpen, $this->online);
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
     * Whether the selected opponent can be challenged to rated chess here: rated chess open to the viewer in this mode
     * (RatedChess::reason(), the gate RatedChess::challengeUrl() reads); false otherwise, and the start card then leads
     * to the rated queue.
     */
    #[Computed]
    public function chessChallengeOpen(): bool
    {
        if (($this->tile['slug'] ?? null) !== 'chess' || $this->chosenMode === null || $this->selected === null) {
            return false;
        }

        return RatedChess::challengeUrl($this->selected->opponent, $this->chosenMode) !== null;
    }

    /**
     * Who of the candidates had a page of the site visible within the last 75 s (OnSite, the ping every logged-in page
     * sends; x-opponents.mutual's marker), one cache read. Shown only on cards that mine: those list each other.
     *
     * @return array<int, bool> user id => on the site
     */
    #[Computed]
    public function online(): array
    {
        return app(OnSite::class)->areOnSite($this->candidates);
    }

    /**
     * A board game in a live mode whose opponent is not on the site: the rated queue would pair the viewer with whoever
     * mutual is online, not with this opponent, so the start becomes the correspondence challenge to them (P6 jury,
     * finding 5), as long as the game's correspondence mode mines.
     */
    public function offlineCorrespondence(?User $opponent): bool
    {
        return $opponent !== null && ($this->tile['kind'] ?? null) === 'board' && $this->chosenMode !== BoardGame::CORRESPONDENCE
            && isset($this->tile['modes'][BoardGame::CORRESPONDENCE]) && ! ($this->online[$opponent->id] ?? false);
    }

    /** The mode the start really starts: the chosen one, or correspondence for an offline board opponent. */
    public function startMode(): ?string
    {
        return $this->offlineCorrespondence($this->selected?->opponent) ? BoardGame::CORRESPONDENCE : $this->chosenMode;
    }

    /**
     * The lobby a start that is no challenge leads to (startsChallenge() false): the game's rated queue, or the
     * Hyperbitcoinization table. A challenge never leaves the wizard (challenge()).
     */
    public function queueUrl(): string
    {
        return match ($this->tile['kind'] ?? null) {
            'chess' => route('chess.lobby'),
            'board' => route('board.lobby', $this->tile['slug']),
            'hyper' => route('hyper.index'),
            default => route('mining'),
        };
    }

    /**
     * Whether the start of that opponent is a challenge sent in place (true) or a queue that pairs mutual players
     * (false); the selected opponent when none is named. The rated chess challenge is the selected opponent's only
     * (chessChallengeOpen()), so another chess card picks instead.
     */
    public function startsChallenge(?User $opponent = null): bool
    {
        $opponent ??= $this->selected?->opponent;

        return match ($this->tile['kind'] ?? null) {
            'chess' => $this->chessChallengeOpen && $opponent !== null && $opponent->id === $this->selected?->opponent->id,
            'board' => $opponent !== null && ($this->chosenMode === BoardGame::CORRESPONDENCE || $this->offlineCorrespondence($opponent)),
            default => false,
        };
    }

    /**
     * The real-count line of "nobody fits" (R13): how many players are Trusted now and how many of them keep a non-empty
     * opponent list; two counts over the current trust ranks and list rows, read only in that state.
     *
     * @return array{trusted: int, with_list: int}
     */
    #[Computed]
    public function listCoverage(): array
    {
        $minimum = RatedTrustGate::minimum();
        $lists = OpponentLists::forLeague();

        return [
            'trusted' => TrustRank::query()->where('rank', '>=', $minimum)->count(),
            'with_list' => $lists === null ? 0 : DB::table('opponent_lists_current')->where('d', $lists->d())->where('entries', '!=', '[]')
                ->whereIn('pubkey', TrustRank::query()->where('rank', '>=', $minimum)->select('pubkey'))->count(),
        ];
    }

    /**
     * The breakdown chips of "all blocked": one per blocked group, its count and what holds it.
     *
     * @param  array<string, list<RatedPairVerdict>>  $groups
     * @return list<array{group: string, text: string}>
     */
    public function blockedBreakdown(array $groups): array
    {
        $chips = [];

        foreach ($groups as $group => $members) {
            $count = count($members);
            $text = match ($group) {
                'fits', 'once' => null,
                'list' => trans_choice(':count not on each other\'s lists|:count not on each other\'s lists', $count),
                'trust' => trans_choice(':count not Trusted yet|:count not Trusted yet', $count),
                'circle' => trans_choice(':count circle block used|:count circle blocks used', $count),
                'today' => trans_choice(':count mined today, free tomorrow 00:00 UTC|:count mined today, free tomorrow 00:00 UTC', $count),
                'day' => __('Your daily limit, free tomorrow 00:00 UTC'),
                'season' => trans_choice(':count at the season limit|:count at the season limit', $count),
                'clan' => trans_choice(':count same clan|:count same clan', $count),
                default => trans_choice(':count game does not mine|:count game does not mine', $count),
            };

            if ($text !== null) {
                $chips[] = ['group' => $group, 'text' => $text];
            }
        }

        return $chips;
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
     * one way out (`action`): start, opponent-button (add / accept), nudge (the message of quickActions() as the nudge), trust, message (the Nostr message of
     * quickActions()), circle, countdown, games or none.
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
                // The bar may end or be a profile standard the opponent can meet: the way out is the message (quickActions()).
                (bool) ($rule1['opponent_barred'] ?? false) => $card(__(':name cannot play rated at the moment.', ['name' => $name]), __('Trusted from rank :minimum', ['minimum' => $rule1['minimum']]), 'message'),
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

    /**
     * The quick actions of an opponent card next to its one way out (the owner, 2026-12-06: blocked cards had no way to
     * add the opponent or to tell them what they have to do). `list`: the add (⚡opponent-button) whenever the viewer does
     * not list the opponent yet and the way out is not that add already. `dm`: the draft of a Nostr message that tells the
     * OPPONENT what they still have to do for the two to mine together; null where they can do nothing about the block
     * (same clan, circle, a day or season limit, a game that mines nothing), where the viewer is the one blocked, and
     * without both keys. Privacy: the kind and reason of a bar never reach the draft (a hold is an account check, admin
     * bars are not public), only that the account cannot play rated now and that its own page shows what is missing.
     *
     * @return array{list: bool, dm: string|null}
     */
    public function quickActions(RatedPairVerdict $verdict, string $action): array
    {
        $viewer = auth()->user();
        $opponent = $verdict->opponent;
        $rule1 = $verdict->check(ConsensusRule::TrustedAndConnected)['facts'] ?? [];
        $relation = $rule1['relation'] ?? 'mutual';
        $list = ! $verdict->mines() && in_array($relation, ['none', 'lists-you'], true) && $action !== 'opponent-button';
        $season = Seasons::live();

        $messages = $viewer instanceof User && filled($viewer->pubkey) && filled($viewer->npub) && filled($opponent->pubkey) && $opponent->pubkey !== $viewer->pubkey
            && $season !== null && $rule1 !== [] && in_array($this->groupOf($verdict), ['list', 'trust'], true)
            && $rule1['available'] && ! $rule1['viewer_barred'] && $rule1['viewer_rank'] >= $rule1['minimum'];

        if (! $messages) {
            return ['list' => $list, 'dm' => null];
        }

        $asks = [];

        if ($rule1['opponent_barred']) {
            $asks[] = __('Your account cannot play rated at the moment. Your page on the site shows you what is missing: :url', ['url' => route('dashboard')]);
        } elseif ($rule1['opponent_rank'] < $rule1['minimum']) {
            $asks[] = __('You are not Trusted yet: a member who knows you adds you as an opponent. How it works: :url', ['url' => route('settings.opponents').'#trust']);
        }

        if (in_array($relation, ['none', 'listed'], true)) {
            $asks[] = __('Add me as an opponent: :url', ['url' => route('mining.invite', $viewer->npub)]);
        }

        if ($asks === []) {
            return ['list' => $list, 'dm' => null];
        }

        $intro = __('Hi :name, I want to mine :season with you on TWENTY ONE Esports. This is what it still needs from you:', ['name' => $opponent->displayName(), 'season' => BadgeCopy::season($season->slug)]);

        return ['list' => $list, 'dm' => $intro."\n\n".implode("\n\n", $asks)];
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
    $online = $verdicts === [] ? [] : $this->online;
    // The mode the start really starts (correspondence for an offline board opponent, finding 5).
    $startMode = $selected !== null ? $this->startMode() : $mode;
    $offline = $selected !== null && $this->offlineCorrespondence($selected->opponent);
    // The challenge to the selected opponent went out (challenge()): the start card and the phone bar say so instead of the button.
    $sentHere = $selected !== null && $this->sentTo($selected->opponent);
    // The first "asked you" card in the list: "See the requests" scrolls there instead of leaving for the settings page.
    $requestAnchor = $this->firstRequest($verdicts);
    $startLabel = match (true) {
        $selected === null => null,
        $offline => __('Challenge to correspondence'),
        $this->startsChallenge() => __('Challenge'),
        default => __('Join the rated queue'),
    };
    $groupMeta = [
        'fits' => ['check', __('Fit')], 'once' => ['link', __('Fit once')], 'list' => ['user', __('Not on each other\'s lists')], 'trust' => ['shield-check', __('Not Trusted yet')],
        'circle' => ['link', __('Circle block used')], 'today' => ['clock', __('Mined today already')], 'day' => ['list', __('Your daily limit')], 'season' => ['calendar', __('Season limit of the pair')],
        'clan' => ['flag', __('Same clan')], 'game' => ['lock', __('This game mines nothing (yet)')],
    ];
    $cubeMeta = ['trust' => ['shield-check', __('Trust')], 'list' => ['user', __('List')], 'clan' => ['flag', __('Clan')], 'circle' => ['link', __('Circle')], 'today' => ['clock', __('Today')], 'season' => ['calendar', __('Season')], 'day' => ['list', __('Your day')]];
    $cubeClass = fn (string $state): string => match ($state) { 'ok' => 'border-win-ring text-win', 'bad' => 'border-live-ring bg-live-tint text-loss', 'once' => 'border-btc text-btc', default => 'border-line text-ink-3' };
    $stateWord = fn (string $state): string => match ($state) { 'ok' => __('ok'), 'bad' => __('blocked'), 'once' => __('once'), default => __('not checked') };
    $steps = [
        ['game', __('Game to play'), $tile['name'] ?? null],
        ['mode', __('Mode'), $tile !== null && $mode !== null ? $this->modeLabel($tile['slug'], $mode) : null],
        ['opponent', __('Opponent'), $hyper && $mode !== null ? __('At the table') : $selected?->opponent->displayName()],
        ['start', __('Start the match'), $mode !== null && ($hyper || $selected !== null) ? __('Block :height', ['height' => $this->nextBlock]) : null],
    ];
    $nowStep = collect($steps)->search(fn (array $step): bool => $step[2] === null);
    $phoneStep = $nowStep === false ? count($steps) - 1 : $nowStep;
    // The Nostr opponent invite (P5): a note the viewer signs ("add me as an opponent, then we mine"), SharePosts
    // `opponent-invite`; full width where it takes the start button's place.
    $inviteWide = '[&_[data-test=share-post]]:h-[52px] [&_[data-test=share-post]]:w-full';
    // Zero counts read in the body font, never as a coloured display figure (finding 6).
    $summary = [
        'fits' => [__('fit'), 'border-win-ring', 'text-win'],
        'once' => [__('fit once'), 'border-btc', 'text-btc'],
        'blocked' => [__('blocked'), 'border-live-ring', 'text-loss'],
    ];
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
        {{-- Guest (finding 7): one login, then the games a win mines in, with their sats. --}}
        <section class="rv-card flex max-w-[680px] flex-col gap-3 p-4 lg:p-6" data-test="wizard-empty" data-empty="guest">
            <h2 class="rv-h2">{{ __('Log in to see your opponents') }}</h2>
            <p class="m-0 max-w-[60ch] text-[13px] text-ink-2">{{ __('The wizard checks every opponent against the Season rules.') }}</p>
            <a href="{{ route('login') }}" class="rv-b self-start" data-test="wizard-login">{{ __('Log in') }}</a>
        </section>
        <section aria-labelledby="wizard-goal-h" class="flex flex-col gap-3" data-test="wizard-goal">
            <h2 id="wizard-goal-h" class="m-0 text-[13px] font-normal text-ink-2">{{ trans_choice(':count game mines now|:count games mine now', count($this->games)) }}</h2>
            @include('pages.mining.partials.game-tiles', ['games' => $this->games, 'series' => $this->seriesGames, 'pick' => false])
        </section>
    @elseif (! $trust['trusted'])
        {{-- Not Trusted (T10, finding 3): one rank meter instead of the strip, the one way up, the games as the goal. --}}
        @php $missing = max(0, $trust['minimum'] - $trust['rank']); $share = $trust['minimum'] > 0 ? min(100, max(0, (int) round(100 * $trust['rank'] / $trust['minimum']))) : 0; @endphp
        <section class="rv-card flex max-w-[680px] flex-col gap-4 p-4 lg:p-6" data-test="wizard-empty" data-empty="not-trusted">
            @if ($trust['available'])
                <h2 class="rv-h2" data-test="wizard-trust-missing">{{ trans_choice(':count more to Trusted|:count more to Trusted', $missing) }}</h2>
                {{-- 0 ──●── minimum, the own rank on the bar. --}}
                <div role="meter" aria-valuemin="0" aria-valuemax="{{ $trust['minimum'] }}" aria-valuenow="{{ min($trust['rank'], $trust['minimum']) }}"
                     aria-label="{{ __('Your trust') }}" aria-valuetext="{{ __('Rank :rank of :minimum', ['rank' => $trust['rank'], 'minimum' => $trust['minimum']]) }}" class="flex flex-col gap-2" data-test="wizard-rank-meter" data-rank="{{ $trust['rank'] }}">
                    <div class="relative mx-4 h-8">
                        <span class="absolute inset-x-0 top-1/2 h-1 -translate-y-1/2 rounded-[2px] bg-raised" aria-hidden="true"></span>
                        <span class="absolute top-1/2 left-0 h-1 -translate-y-1/2 rounded-[2px] bg-btc" style="width: {{ $share }}%" aria-hidden="true"></span>
                        <b class="absolute top-0 flex size-8 -translate-x-1/2 items-center justify-center rounded-full border-2 border-btc bg-ground font-display text-[13px] text-btc-hi tabular-nums" style="left: {{ $share }}%" data-test="wizard-rank-meter-value">{{ $trust['rank'] }}</b>
                    </div>
                    <div class="flex justify-between text-xs text-ink-2 tabular-nums" aria-hidden="true"><span>0</span><span>{{ __('Trusted from :minimum', ['minimum' => $trust['minimum']]) }}</span></div>
                </div>
            @else
                <h2 class="rv-h2">{{ __('Trust ranks are not computed yet') }}</h2>
            @endif
            <ul class="m-0 flex list-none flex-wrap items-center gap-2 p-0 text-[13px]">
                <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-line px-3" data-test="wizard-trust-how"><x-icon name="shield-check" :size="14" class="shrink-0 text-btc" />{{ __('A member or a Trusted player lists you as an opponent') }}</li>
                <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-line px-3 text-ink-2"><x-icon name="lock" :size="14" class="shrink-0" />{{ __('Games do not count') }}</li>
            </ul>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <div data-test="wizard-invite"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite players')" :downloads="false" wire:key="wizard-invite-trust" /></div>
                @include('pages.mining.partials.trust-how', ['label' => __('How trust rises'), 'text' => __('A member who knows you adds you as an opponent.'), 'test' => 'wizard-how-trust', 'summaryClass' => 'rv-lk inline-flex min-h-11 items-center gap-1 text-[13px]', 'floating' => false])
            </div>
        </section>
        <section aria-labelledby="wizard-goal-h" class="flex flex-col gap-3" data-test="wizard-goal">
            <h2 id="wizard-goal-h" class="m-0 text-[13px] font-normal text-ink-2">{{ __('Once you are Trusted, a win here mines') }}</h2>
            @include('pages.mining.partials.game-tiles', ['games' => $this->games, 'series' => $this->seriesGames, 'pick' => false])
        </section>
    @else
        {{-- The path strip, from lg on: own trust rank, the mutual list, open requests, how trust rises. --}}
        <section aria-label="{{ __('Your path to :season', ['season' => BadgeCopy::season(Seasons::live()->slug)]) }}" class="rv-card grid grid-cols-4 divide-x divide-hairline max-lg:hidden" data-test="wizard-path">
            <div class="flex items-start gap-3 p-4" data-test="wizard-path-trust">
                <x-icon name="shield-check" :size="18" class="mt-0.5 shrink-0 text-win" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('Your trust') }}</span>
                    {{-- The rank as the figure, the minimum under it: one line "Rang 80 · Trusted ab 50" spilled the quarter cell at 1024. --}}
                    <b class="text-[15px] whitespace-nowrap tabular-nums">{{ __('Rank :rank', ['rank' => $trust['rank']]) }}</b>
                    <span class="text-xs text-ink-2 tabular-nums">{{ __('Trusted from :minimum', ['minimum' => $trust['minimum']]) }}</span>
                    <span class="rv-tag is-ok self-start">{{ __('Trusted') }}</span>
                </div>
            </div>
            <div class="flex items-start gap-3 p-4" data-test="wizard-path-list">
                <x-icon name="user" :size="18" class="mt-0.5 shrink-0 text-ink-2" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('Your opponent list') }}</span>
                    <b class="text-[15px] whitespace-nowrap">{{ trans_choice(':count mutual|:count mutual', count($lists['mutual'])) }} <span class="text-xs font-normal text-ink-2">{{ __('of :count', ['count' => count($lists['entries'])]) }}</span></b>
                    {{-- Managing the list is the settings page's (add, remove, the requests' facts): the link leaves and says so. --}}
                    <a href="{{ route('settings.opponents') }}" class="rv-lk inline-flex items-center gap-1 self-start text-[13px] whitespace-nowrap" aria-label="{{ __('Manage the list in Settings') }}" title="{{ __('Manage the list in Settings') }}" data-test="wizard-manage-list"><x-icon name="settings" :size="12" class="shrink-0" />{{ __('Manage the list') }}</a>
                </div>
            </div>
            <div class="flex items-start gap-3 p-4" data-test="wizard-path-requests">
                <x-icon name="bell" :size="18" class="mt-0.5 shrink-0 text-ink-2" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('Opponent requests') }}</span>
                    <b class="text-[15px] whitespace-nowrap">{{ trans_choice(':count open|:count open', count($lists['requests'])) }}</b>
                    @if ($lists['requests'] !== [])
                        {{-- The requests stand in the wizard's own list (their cards accept) once a game and a mode are chosen; before that only the settings page lists them. --}}
                        @if ($requestAnchor)
                            <a href="#wizard-requests" class="rv-lk self-start text-[13px]" data-test="wizard-see-requests">{{ __('See the requests') }}</a>
                        @else
                            <a href="{{ route('settings.opponents') }}#requests" class="rv-lk inline-flex items-center gap-1 self-start text-[13px]" data-test="wizard-see-requests"><x-icon name="settings" :size="12" class="shrink-0" />{{ __('See the requests in Settings') }}</a>
                        @endif
                    @endif
                </div>
            </div>
            <div class="flex items-start gap-3 p-4" data-test="wizard-path-how">
                <x-icon name="shield-check" :size="18" class="mt-0.5 shrink-0 text-btc" />
                <div class="flex min-w-0 flex-col gap-0.5">
                    <span class="rv-m">{{ __('How trust rises') }}</span>
                    <span class="text-[13px] leading-snug text-ink-2">{{ __('A member or a Trusted player lists you as an opponent. Games do not count.') }}</span>
                    @include('pages.mining.partials.trust-how', ['label' => __('How it rises'), 'text' => __('A member who knows you adds you as an opponent.'), 'test' => 'wizard-how-trust', 'summaryClass' => 'rv-lk inline-flex items-center gap-1 self-start text-[13px]', 'floating' => true])
                </div>
            </div>
        </section>
        {{-- Below lg the strip is one chip row (MiningWizardPhone, finding 1): the rank against the minimum (its link leads to
             how trust rises), the mutual count, the requests. A fourth chip "So steigt Vertrauen" wrapped the row at 390. --}}
        <nav aria-label="{{ __('Your path to :season', ['season' => BadgeCopy::season(Seasons::live()->slug)]) }}" class="flex flex-wrap items-center gap-2 lg:hidden" data-test="wizard-path-phone">
            {{-- The rank chip opens how trust rises in place (a disclosure, R11 own styled), it no longer leaves the wizard. --}}
            <details class="group relative" data-test="wizard-path-phone-rank">
                <summary class="inline-flex h-9 cursor-pointer list-none items-center gap-1.5 rounded-[4px] border border-win-ring px-2.5 text-[13px] whitespace-nowrap tabular-nums hover:border-win [&::-webkit-details-marker]:hidden" title="{{ __('How trust rises') }}">
                    <x-icon name="shield-check" :size="14" class="shrink-0 text-win" /><span class="sr-only text-ellipsis">{{ __('Rank :rank · Trusted from :minimum', ['rank' => $trust['rank'], 'minimum' => $trust['minimum']]) }}, {{ __('How trust rises') }}</span><span aria-hidden="true">{{ $trust['rank'] }}/{{ $trust['minimum'] }}</span>
                </summary>
                <p class="absolute top-full left-0 z-20 m-0 mt-1 w-[min(320px,calc(100vw-32px))] rounded-[4px] border border-line bg-card p-3 text-[13px] leading-snug text-ink-2 shadow-ring" data-test="wizard-path-phone-rank-text">{{ __('A member who knows you adds you as an opponent.') }}</p>
            </details>
            {{-- The list is managed on the settings page: the chip leaves and its gear says so. --}}
            <a href="{{ route('settings.opponents') }}" class="inline-flex h-9 items-center gap-1.5 rounded-[4px] border border-line px-2.5 text-[13px] whitespace-nowrap hover:border-ink-2" aria-label="{{ trans_choice(':count mutual|:count mutual', count($lists['mutual'])) }}, {{ __('Manage the list in Settings') }}" data-test="wizard-path-phone-mutual"><x-icon name="user" :size="14" class="shrink-0 text-ink-2" />{{ trans_choice(':count mutual|:count mutual', count($lists['mutual'])) }}<x-icon name="settings" :size="12" class="shrink-0 text-ink-3" /></a>
            @if ($lists['requests'] !== [])
                <a href="{{ $requestAnchor ? '#wizard-requests' : route('settings.opponents').'#requests' }}" class="inline-flex h-9 items-center gap-1.5 rounded-[4px] border border-btc px-2.5 text-[13px] whitespace-nowrap" data-test="wizard-path-phone-requests"><x-icon name="bell" :size="14" class="shrink-0 text-btc" />{{ trans_choice(':count request|:count requests', count($lists['requests'])) }}@unless ($requestAnchor)<x-icon name="settings" :size="12" class="shrink-0 text-ink-3" />@endunless</a>
            @endif
        </nav>

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-12 lg:gap-6">
            <div class="flex min-w-0 flex-col gap-4 lg:col-span-7 lg:gap-6 xl:col-span-8">
                {{-- Stepper: Spiel → Modus → Gegner → Start (Block N); a chosen step opens again on a click. --}}
                <nav aria-label="{{ __('Wizard steps') }}" class="max-lg:hidden" data-test="wizard-stepper" data-now="{{ $nowStep === false ? 'done' : $steps[$nowStep][0] }}">
                    <ol class="m-0 grid list-none grid-cols-4 gap-2 p-0">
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
                {{-- Below lg the stepper is one line (MiningWizardPhone): the step now, the chosen game and mode as chips that open their step again. --}}
                <nav aria-label="{{ __('Wizard steps') }}" class="flex flex-col gap-2 lg:hidden" data-test="wizard-stepper-phone" data-now="{{ $nowStep === false ? 'done' : $steps[$nowStep][0] }}">
                    {{-- The step on its own line, the chips under it: on one line with two chips the mode chip wrapped at 390. --}}
                    <b class="text-[13px] [overflow-wrap:anywhere]" aria-current="step">{{ __('Step :n of :total · :label', ['n' => $phoneStep + 1, 'total' => count($steps), 'label' => $steps[$phoneStep][1]]) }}</b>
                    @if ($steps[0][2] !== null)
                    <div class="flex flex-wrap items-center gap-2">
                    @foreach (array_slice($steps, 0, 2) as [$key, $label, $value])
                        @if ($value !== null)
                            <button type="button" wire:click="change('{{ $key }}')" class="inline-flex h-11 min-w-0 cursor-pointer items-center gap-1.5 rounded-[4px] border border-line bg-card px-3 text-[13px] whitespace-nowrap hover:border-btc" data-test="wizard-change-{{ $key }}-phone" aria-label="{{ __(':step: :value, change', ['step' => $label, 'value' => $value]) }}">{{ $value }}<x-icon name="chevron-down" :size="14" class="shrink-0 text-ink-2" /></button>
                        @endif
                    @endforeach
                    </div>
                    @endif
                </nav>

                @if ($tile === null)
                    <section aria-labelledby="wizard-games-h" class="flex flex-col gap-3" data-test="wizard-games">
                        <div class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                            <h2 id="wizard-games-h" class="rv-h2">{{ __('Game to play') }}</h2>
                            <span class="rv-m">{{ trans_choice(':count game mines now|:count games mine now', count($this->games)) }}</span>
                        </div>
                        @include('pages.mining.partials.game-tiles', ['games' => $this->games, 'series' => $this->seriesGames, 'pick' => true])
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
                            @if ($verdicts !== [])
                                <ul class="m-0 flex list-none flex-wrap gap-2 p-0" aria-label="{{ __('Summary') }}" data-test="wizard-summary">
                                    @foreach ($summary as $key => [$word, $ring, $ink])
                                        <li @class(['inline-flex min-h-9 items-center gap-2 rounded-[4px] border px-3 text-[13px] whitespace-nowrap', $ring => $counts[$key] > 0, 'border-line text-ink-2' => $counts[$key] === 0]) data-test="wizard-summary-{{ $key }}" data-count="{{ $counts[$key] }}">@if ($counts[$key] > 0)<b class="font-display text-[16px] {{ $ink }}">{{ $counts[$key] }}</b>@else<b class="text-[13px] font-normal">0</b>@endif{{ $word }}</li>
                                    @endforeach
                                </ul>
                                <span class="rv-m inline-flex items-center gap-1.5 lg:ml-auto" data-test="wizard-checked-now"><x-icon name="clock" :size="14" />{{ __('checked now, for :game :mode', ['game' => $tile['name'], 'mode' => $this->modeLabel($tile['slug'], $mode)]) }}</span>
                            @endif
                        </div>
                        @if ($verdicts !== [])
                            <ul class="m-0 flex list-none flex-wrap gap-x-4 gap-y-1 p-0 text-xs text-ink-2" aria-label="{{ __('The checks') }}" data-test="wizard-legend">
                                @foreach ($cubeMeta as $key => [$icon, $label])
                                    <li class="inline-flex items-center gap-1.5" data-cube="{{ $key }}"><x-icon :name="$icon" :size="14" />{{ $label }}</li>
                                @endforeach
                                @if ($this->moves !== null)
                                    <li class="inline-flex items-center gap-1.5" data-test="wizard-moves">{{ __('counts from move :moves', ['moves' => $this->moves]) }}</li>
                                @endif
                            </ul>
                        @else
                            <p class="m-0 text-[13px] text-ink-2" data-test="wizard-no-candidates">{{ __('Nobody to check yet: nobody lists you, you list nobody, and you have not played anyone.') }}</p>
                        @endif

                        @foreach ($groups as $group => $members)
                            <div class="flex flex-col gap-2" @if ($group === 'fits') id="wizard-fits" @endif data-test="wizard-group" data-group="{{ $group }}" wire:key="wizard-group-{{ $group }}">
                                {{-- The group header: icon, word and count (finding 7). --}}
                                <h3 class="m-0 inline-flex items-center gap-2 text-[13px] font-normal text-ink-2">
                                    <x-icon :name="$groupMeta[$group][0]" :size="14" @class(['shrink-0', 'text-win' => $group === 'fits', 'text-btc' => $group === 'once', 'text-loss' => ! in_array($group, ['fits', 'once'], true)]) />
                                    <span>{{ $groupMeta[$group][1] }}</span>
                                    <span class="rounded-[2px] bg-raised px-1.5 text-xs tabular-nums" data-test="wizard-group-count">{{ count($members) }}</span>
                                </h3>
                                @foreach ($members as $verdict)
                                    @php
                                        $card = $this->card($verdict);
                                        $quick = $this->quickActions($verdict, $card['action']);
                                        $user = $verdict->opponent;
                                        $isSelected = $selected !== null && $selected->opponent->id === $user->id;
                                        $isOnline = $verdict->mines() && ($online[$user->id] ?? false);
                                    @endphp
                                    <article @if ($requestAnchor === $user->npub) id="wizard-requests" @endif @class(['flex min-w-0 scroll-mt-24 flex-col gap-2 rounded-[4px] border-l-[3px] bg-card p-3 shadow-ring lg:p-4',
                                                'border-win' => $group === 'fits', 'border-btc' => $group === 'once', 'border-loss' => ! $verdict->mines(), 'outline outline-1 outline-btc' => $isSelected])
                                             data-test="wizard-opponent" data-status="{{ $verdict->status }}" data-reason="{{ $verdict->reason ?? '' }}" data-npub="{{ $user->npub }}" data-online="{{ $isOnline ? 'true' : 'false' }}" wire:key="wizard-opponent-{{ $user->id }}">
                                        <div class="flex min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1">
                                        @if ($verdict->mines())
                                            <button type="button" wire:click="pickOpponent('{{ $user->npub }}')" class="flex min-h-11 min-w-0 cursor-pointer items-center gap-2 text-left" data-test="wizard-pick" aria-pressed="{{ $isSelected ? 'true' : 'false' }}">
                                                <x-avatar :user="$user" :size="28" class="shrink-0 rounded-full" /><b class="truncate text-[14px]">{{ $user->displayName() }}</b>
                                                @if ($isOnline)
                                                    <span class="inline-flex shrink-0 items-center gap-1 text-xs font-normal text-win" data-test="wizard-opponent-online"><span class="size-2 rounded-full bg-win" aria-hidden="true"></span>{{ __('Online') }}</span>
                                                @endif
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
                                        <div class="flex min-w-0 flex-wrap items-center gap-2 max-md:w-full md:justify-end" data-test="wizard-way-out" data-action="{{ $card['action'] }}">
                                            @switch ($card['action'])
                                                @case ('start')
                                                    @if ($this->sentTo($user))
                                                        <span class="rv-tag is-ok whitespace-nowrap" data-test="wizard-card-sent">{{ __('Sent') }}</span>
                                                    @elseif ($this->startsChallenge($user))
                                                        {{-- Sent in place (challenge()), never a link to the challenge page. --}}
                                                        <button type="button" wire:click="challenge('{{ $user->npub }}')" wire:loading.attr="disabled" class="rv-b is-sm whitespace-nowrap disabled:opacity-60 max-md:h-11 max-md:w-full" data-test="wizard-card-start">{{ $this->offlineCorrespondence($user) ? __('Challenge to correspondence') : __('Challenge') }}</button>
                                                    @else
                                                        <button type="button" wire:click="pickOpponent('{{ $user->npub }}')" class="rv-b2 is-sm whitespace-nowrap max-md:h-11 max-md:w-full" data-test="wizard-card-pick">{{ $isSelected ? __('Selected') : __('Choose') }}</button>
                                                    @endif
                                                    @break
                                                @case ('opponent-button')
                                                    {{-- The relation the wizard read already (lists()): the button reads neither list again on this render. --}}
                                                    <livewire:opponent-button :player="$user" inline :note="false" :mine="in_array($user->pubkey, $lists['entries'], true)" :theirs="in_array($user->pubkey, $lists['listed_by'], true)" :wire:key="'wizard-add-'.$user->id" />
                                                    @break
                                                @case ('nudge')
                                                    {{-- The nudge is a private message, never a public note (the owner, 2026-12-06): the message dialog below with the draft "Add me as an opponent" (quickActions()). --}}
                                                    @if ($quick['dm'] !== null)
                                                        <button type="button" class="rv-b2 is-sm whitespace-nowrap max-md:h-11 max-md:w-full" data-test="wizard-dm" data-draft="{{ $quick['dm'] }}" data-way-out="nudge"
                                                                x-on:click="$dispatch('wizard-dm', { pubkey: @js($user->pubkey), name: @js($user->displayName()), text: $el.dataset.draft })"
                                                                aria-label="{{ __('Nudge :name by DM', ['name' => $user->displayName()]) }}">
                                                            <x-icon name="chat" :size="14" class="shrink-0" />{{ __('Nudge by DM') }}
                                                        </button>
                                                    @endif
                                                    @break
                                                @case ('trust')
                                                    @include('pages.mining.partials.trust-how', ['label' => __('How trust rises'), 'text' => __('A member who knows :name adds them as an opponent.', ['name' => $user->displayName()]), 'test' => 'wizard-card-trust', 'summaryClass' => 'rv-b2 is-sm inline-flex items-center gap-1.5 whitespace-nowrap max-md:h-11 max-md:w-full', 'floating' => false])
                                                    @break
                                                @case ('circle')
                                                    {{-- A second opponent from another circle is added on the settings page: the button leaves and says so. --}}
                                                    <a href="{{ route('settings.opponents') }}" class="rv-b2 is-sm inline-flex items-center gap-1.5 whitespace-nowrap max-md:h-11 max-md:w-full" data-test="wizard-card-circle"><x-icon name="settings" :size="14" class="shrink-0" />{{ __('Add a second opponent in Settings') }}</a>
                                                    @break
                                                @case ('countdown')
                                                    <span class="inline-flex flex-col items-start gap-1 text-xs text-ink-2 md:items-end">{{ __('Again tomorrow') }}<x-ui.countdown :at="$card['next_day']" units="hms" size="sm" :label="__('Again in')" /></span>
                                                    @break
                                                @case ('clan')
                                                    {{-- Same clan (finding 6): the way out is someone outside the clan, invited right here. --}}
                                                    @php $clan = $this->clanNames[$verdict->check(ConsensusRule::SameClan)['facts']['opponent_clan'] ?? ''] ?? null; @endphp
                                                    <div class="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1 max-md:w-full" data-test="wizard-clan-invite">
                                                        <div class="min-w-0 max-md:w-full max-md:[&_[data-test=share-post]]:w-full"><livewire:share-button type="opponent-invite" moment="season" :label="$clan === null ? __('Invite someone outside your clan') : __('Invite someone outside :clan', ['clan' => $clan])" :downloads="false" secondary :wire:key="'wizard-clan-invite-'.$user->id" /></div>
                                                        @if ($counts['fits'] + $counts['once'] > 0)
                                                            <a href="#wizard-fits" class="rv-lk inline-flex min-h-11 items-center text-xs">{{ __('Fitting opponents') }}</a>
                                                        @endif
                                                    </div>
                                                    @break
                                                @case ('games')
                                                    <button type="button" wire:click="change('game')" class="rv-b2 is-sm whitespace-nowrap max-md:h-11">{{ __('Games that mine') }}</button>
                                                    @break
                                                @case ('message')
                                                    {{-- The message below is the way out (quickActions()). --}}
                                                    @break
                                                @default
                                                    <span class="text-xs text-ink-3">{{ __('No way out this season') }}</span>
                                            @endswitch
                                            {{-- Quick actions (quickActions()): the add, and a message that tells the opponent what they have to do, written in the one dialog below. --}}
                                            @if ($quick['list'])
                                                <livewire:opponent-button :player="$user" inline :note="false" :mine="in_array($user->pubkey, $lists['entries'], true)" :theirs="in_array($user->pubkey, $lists['listed_by'], true)" :wire:key="'wizard-quick-add-'.$user->id" />
                                            @endif
                                            @if ($quick['dm'] !== null && $card['action'] !== 'nudge')
                                                <button type="button" class="rv-b2 is-sm whitespace-nowrap max-md:h-11 max-md:w-full" data-test="wizard-dm" data-draft="{{ $quick['dm'] }}"
                                                        x-on:click="$dispatch('wizard-dm', { pubkey: @js($user->pubkey), name: @js($user->displayName()), text: $el.dataset.draft })"
                                                        aria-label="{{ __('Message :name on Nostr', ['name' => $user->displayName()]) }}">
                                                    <x-icon name="chat" :size="14" class="shrink-0" />{{ __('Message on Nostr') }}
                                                </button>
                                            @endif
                                        </div>
                                        </div>
                                    </article>
                                @endforeach
                            </div>
                        @endforeach

                        @if ($verdicts !== [] && filled($viewer->pubkey))
                            {{--
                                The one message dialog of the cards' "Message on Nostr" (quickActions()): the Nostr bar's DM (nostrBar.js,
                                directMessage.js; P45) with recipient and draft set at open time, editable, signed and encrypted by the
                                viewer's own signer and sent from the browser; the server never sees the text. wire:ignore: a round trip
                                neither closes it nor resets what is typed.
                            --}}
                            <div wire:ignore wire:key="wizard-dm" data-test="wizard-dm-root"
                                 x-data="nostrBar(@js([
                                     'me' => $viewer->pubkey,
                                     'relays' => \App\Support\Nostr\NostrBar::browserRelays(),
                                     'labels' => [
                                         'signer' => \App\Support\Nostr\SignerMessages::labels(),
                                         'failed' => __('That did not work. Please try again.'),
                                         'dm_no_encryption' => __('Your signer cannot encrypt messages (neither NIP-44 nor NIP-04).'),
                                         'dm_no_dm_relays' => __(':name has no relays for direct messages, and your signer has no NIP-04 to reach them otherwise.'),
                                         'dm_no_nip44' => __("Your signer can't send private messages the modern way — update it or use one that supports NIP-44."),
                                         'dm_empty' => __('Write a message first.'),
                                         'dm_self' => __('That is your own key.'),
                                     ],
                                 ]))"
                                 x-on:wizard-dm.window="$refs.dialog.showModal(); openDm($event.detail)">
                                <dialog x-ref="dialog" x-on:close="close()" x-on:click.self="$refs.dialog.close()" aria-labelledby="wizard-dm-title"
                                        class="m-auto w-[min(560px,calc(100vw-32px))] max-w-none rounded-[4px] border border-line bg-card p-0 text-ink shadow-ring backdrop:bg-black/70" data-test="wizard-dm-dialog">
                                    <div class="flex min-w-0 flex-col gap-3 p-4 lg:p-6" data-test="wizard-dm-panel">
                                        <div class="flex min-w-0 items-center justify-between gap-3">
                                            <h2 id="wizard-dm-title" class="m-0 min-w-0 truncate text-[15px] font-bold" x-text="@js(__('Message to :name')).replace(':name', dmName)"></h2>
                                            <button type="button" class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-[4px] text-ink-2 hover:text-ink" x-on:click="$refs.dialog.close()" aria-label="{{ __('Close') }}" data-test="wizard-dm-close"><x-icon name="close" :size="16" /></button>
                                        </div>
                                        <label for="wizard-dm-text" class="sr-only" x-text="@js(__('Message to :name')).replace(':name', dmName)"></label>
                                        <textarea id="wizard-dm-text" x-ref="dmText" x-model="dmText" rows="8" maxlength="2000" data-test="wizard-dm-text"
                                                  class="max-h-[45vh] min-h-40 w-full min-w-0 rounded-[4px] border border-edge bg-ground p-3 text-[13px] leading-normal text-ink"></textarea>
                                        <div class="flex min-w-0 flex-wrap items-center gap-2">
                                            <button type="button" data-test="wizard-dm-send" x-on:click="sendDm()" x-bind:disabled="dmStep === 'sending' || dmText.trim() === ''" class="rv-b disabled:opacity-60">
                                                <x-icon name="send" :size="16" class="shrink-0" /><span x-text="dmStep === 'sending' ? @js(__('Sending…')) : @js(__('Sign and send'))">{{ __('Sign and send') }}</span>
                                            </button>
                                            <span class="min-w-0 grow basis-60 text-xs leading-normal text-ink-3" x-text="@js(__('Encrypted and signed by your own signer, sent from this browser to :name\'s relays. The league does not store it.')).replace(':name', dmName)"></span>
                                        </div>
                                        <p role="status" class="m-0 text-xs text-win" x-show="dmStep === 'sent' && dmFormat === 'nip17'" x-cloak data-test="wizard-dm-sent">{{ __('Sent, end-to-end encrypted (NIP-17).') }}</p>
                                        {{-- P45 audit F3: the older format only after the sender agreed, and only for a recipient without a DM relay list. --}}
                                        <div class="flex min-w-0 flex-col gap-2 rounded-[4px] bg-well px-3 py-3" x-show="dmStep === 'confirm'" x-cloak data-test="wizard-dm-confirm" role="alertdialog" aria-labelledby="wizard-dm-confirm-text">
                                            <p id="wizard-dm-confirm-text" class="m-0 text-xs leading-normal text-ink" x-text="@js(__('Every relay asked answered, and :name has no DM relay list, so NIP-17 cannot reach them. Send it as an older NIP-04 DM? Relays then see who wrote to whom and when, not what.')).replace(':name', dmName)"></p>
                                            <div class="flex flex-wrap gap-2">
                                                <button type="button" data-test="wizard-dm-send-nip04" x-on:click="sendDm(true)" class="rv-b">{{ __('Send as NIP-04') }}</button>
                                                <button type="button" class="rv-b2" x-on:click="dmStep = 'idle'; dmConfirm = ''">{{ __('Cancel') }}</button>
                                            </div>
                                        </div>
                                        <p role="status" class="m-0 text-xs text-win" x-show="dmStep === 'sent' && dmFormat === 'nip04'" x-cloak data-test="wizard-dm-sent-nip04">{{ __('Sent as an older NIP-04 DM. Relays can see who wrote to whom and when, not what.') }}</p>
                                        <p role="alert" class="m-0 text-xs text-loss" x-show="dmStep === 'unsent'" x-cloak>{{ __('Signed, but no relay took it. Please try again later.') }}</p>
                                        <p role="alert" class="m-0 text-xs text-loss" x-show="dmError" x-text="dmError" x-cloak data-test="wizard-dm-error"></p>
                                    </div>
                                </dialog>
                            </div>
                        @endif

                        {{-- Without a pick the start card holds the same invite (no mutual opponent, all blocked): one button, not two. Next to a start it stands back (finding 7). --}}
                        @if ($selected !== null)
                        <div class="self-start" data-test="wizard-invite-more"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite more opponents')" :downloads="false" secondary wire:key="wizard-invite-more" /></div>
                        @endif
                    </section>
                @endif

                {{-- Phone: the start of the selected opponent stays above the tab bar while the list scrolls; a child of the column, not of the list, so sticky can lift it above the list's top. --}}
                @if ($selected !== null)
                    <div class="sticky bottom-[calc(var(--tabbar-h,0px)+8px)] z-10 flex flex-col gap-2 rounded-[4px] border border-btc bg-ground p-3 shadow-ring lg:hidden" data-test="wizard-start-phone">
                        <div class="flex min-w-0 items-center gap-2 text-[13px]">
                            <b class="min-w-0 truncate" data-test="wizard-start-phone-opponent">{{ $selected->opponent->displayName() }}</b>
                            <span class="min-w-0 truncate text-xs text-ink-2">{{ $tile['name'] }} {{ $this->modeLabel($tile['slug'], $startMode) }}</span>
                            <b class="ml-auto font-display text-[16px] whitespace-nowrap text-btc-hi tabular-nums">{{ __(':sats sats', ['sats' => $sats($tile['modes'][$startMode])]) }}</b>
                        </div>
                        {{-- The name stands left of the sats: the button keeps the short verb (finding 2). A challenge is sent in place and the bar then says so; only a queue leaves. --}}
                        @if ($sentHere)
                            @include('pages.mining.partials.challenge-sent', ['sent' => $this->sent, 'phone' => true])
                        @elseif ($this->startsChallenge())
                            <button type="button" wire:click="challenge('{{ $selected->opponent->npub }}')" wire:loading.attr="disabled" class="rv-b h-12 w-full disabled:opacity-60" data-test="wizard-start-button-phone">{{ $startLabel }}</button>
                        @else
                            <a href="{{ $this->queueUrl() }}" class="rv-b h-12 w-full" data-test="wizard-start-button-phone">{{ $startLabel }}</a>
                        @endif
                        @if ($this->challengeError !== '')
                            <p role="alert" class="m-0 text-xs text-loss" data-test="wizard-challenge-error-phone">{{ $this->challengeError }}</p>
                        @endif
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
                    <h2 class="rv-h2">{{ __('Start the match') }}</h2>
                    @if ($tile === null || $mode === null)
                        <p class="m-0 text-[13px] text-ink-2" data-test="wizard-start-pending">{{ $tile === null ? __('Pick a game, then a mode.') : __('Pick a mode.') }}</p>
                    @elseif ($hyper)
                        <b class="font-display text-[30px] leading-tight text-btc-hi tabular-nums">{{ __(':sats sats', ['sats' => $sats($tile['modes'][$mode])]) }}</b>
                        <span class="rv-m">{{ __('per winner') }}</span>
                        <a href="{{ $this->queueUrl() }}" class="rv-b h-[52px] w-full" data-test="wizard-start-button" data-target="hyper">{{ __('Sit down') }}</a>
                    @elseif ($selected !== null)
                        @php $cubes = $this->cubes($selected); @endphp
                        <div class="flex min-w-0 items-center gap-3">
                            <x-avatar :user="$viewer" :size="32" class="shrink-0 rounded-full" />
                            <span class="text-xs text-ink-2">{{ __('against') }}</span>
                            <x-avatar :user="$selected->opponent" :size="32" class="shrink-0 rounded-full" />
                            <span class="flex min-w-0 flex-col"><b class="truncate text-[14px]" data-test="wizard-start-opponent">{{ $selected->opponent->displayName() }}</b><span class="truncate text-xs text-ink-2">{{ $tile['name'] }} {{ $this->modeLabel($tile['slug'], $startMode) }}</span></span>
                            <span class="ml-auto flex shrink-0 flex-col items-center rounded-[4px] border border-dashed border-btc px-2 py-1 text-btc" data-test="wizard-start-block"><span class="text-[10px]">{{ __('Block') }}</span><b class="font-display text-[18px] leading-none">{{ $this->nextBlock }}</b></span>
                        </div>
                        <b class="font-display text-[30px] leading-tight text-btc-hi tabular-nums" data-test="wizard-start-sats">{{ __(':sats sats', ['sats' => $sats($tile['modes'][$startMode])]) }}</b>
                        <span class="rv-m -mt-2">{{ __('per winner') }}</span>
                        @if ($sentHere)
                            @include('pages.mining.partials.challenge-sent', ['sent' => $this->sent, 'phone' => false])
                        @elseif ($this->startsChallenge())
                            {{-- "Herausfordern" sends in place (challenge()); the card then says it was sent. --}}
                            <button type="button" wire:click="challenge('{{ $selected->opponent->npub }}')" wire:loading.attr="disabled" class="rv-b h-[52px] w-full disabled:opacity-60" data-test="wizard-start-button" data-target="{{ $offline ? 'correspondence' : 'challenge' }}">{{ $startLabel }}</button>
                        @else
                            <a href="{{ $this->queueUrl() }}" class="rv-b h-[52px] w-full" data-test="wizard-start-button" data-target="queue">{{ $startLabel }}</a>
                        @endif
                        @if ($this->challengeError !== '')
                            <p role="alert" class="m-0 rounded-[4px] bg-loss-tint px-3 py-2 text-xs text-loss" data-test="wizard-challenge-error">{{ $this->challengeError }}</p>
                        @endif
                        @if ($sentHere)
                            {{-- Sent: no second way to start. --}}
                        @elseif ($offline)
                            {{-- The picked opponent is not on the site: the queue would pair a stranger, so the start is the correspondence challenge; the queue stays one tap away. --}}
                            <p class="m-0 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-2" data-test="wizard-start-offline">{{ __(':name is not online right now.', ['name' => $selected->opponent->displayName()]) }} <a href="{{ route('board.lobby', $tile['slug']) }}" class="rv-lk inline-flex min-h-11 items-center" data-test="wizard-start-queue">{{ __('Join the rated queue instead') }}</a></p>
                        @elseif (! $this->startsChallenge())
                            <p class="m-0 text-xs text-ink-2" data-test="wizard-start-queue-note">{{ __('The rated queue pairs you with a mutual opponent who is online.') }}</p>
                        @endif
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
                            {{-- The rated chess challenge to this opponent (chessChallengeOpen()). --}}
                            <div data-test="wizard-chess-challenge-slot" data-ready="{{ $this->chessChallengeOpen ? 'true' : 'false' }}" hidden></div>
                        @endif
                    @else
                        @php $nobody = $lists['mutual'] === []; @endphp
                        <div class="flex flex-col gap-3" data-test="wizard-empty" data-empty="{{ $nobody ? 'no-mutual' : 'all-blocked' }}">
                            @if ($nobody)
                                {{-- No mutual opponent (T10): the real counts, then the Nostr invite (P5) in the start button's place. --}}
                                @php $coverage = $this->listCoverage; @endphp
                                <b class="text-[15px]">{{ __('Nobody fits yet: invite opponents') }}</b>
                                <p class="m-0 text-[13px] text-ink-2">{{ __('Whoever lists you back stands here with a challenge.') }}</p>
                                <ul class="m-0 flex list-none flex-wrap gap-2 p-0 text-[13px]" data-test="wizard-real-counts">
                                    <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-line px-3 whitespace-nowrap">{{ trans_choice(':count mutual opponent|:count mutual opponents', 0) }}</li>
                                    <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-line px-3" data-test="wizard-list-coverage">{{ __(':count of :total Trusted players keep an opponent list', ['count' => $coverage['with_list'], 'total' => $coverage['trusted']]) }}</li>
                                </ul>
                            @else
                                <b class="text-[15px]">{{ trans_choice('Your :count opponent is blocked right now|All :count opponents are blocked right now', $counts['blocked']) }}</b>
                                <ul class="m-0 flex list-none flex-wrap gap-2 p-0 text-[13px]" aria-label="{{ __('What blocks them') }}" data-test="wizard-blocked-breakdown">
                                    @foreach ($this->blockedBreakdown($groups) as $chip)
                                        <li class="inline-flex min-h-9 items-center gap-2 rounded-[4px] border border-live-ring px-3" data-group="{{ $chip['group'] }}"><x-icon :name="$groupMeta[$chip['group']][0]" :size="14" class="shrink-0 text-loss" />{{ $chip['text'] }}</li>
                                    @endforeach
                                </ul>
                            @endif
                            {{-- The invite before its preview: at 1024 the preview pushed it below the fold. --}}
                            <div class="{{ $inviteWide }}" data-test="wizard-invite"><livewire:share-button type="opponent-invite" moment="season" :label="__('Invite opponents')" :downloads="false" :wire:key="'wizard-invite-'.($nobody ? 'empty' : 'blocked')" /></div>
                            @if (filled($viewer->npub))
                                {{-- The note the invite posts (SharePosts `opponent-invite`), shown before it is signed (finding 6). --}}
                                <figure class="m-0 flex flex-col gap-2 rounded-[4px] border border-line bg-ground p-3" aria-label="{{ __('Your note on Nostr') }}" data-test="wizard-note-preview">
                                    <span class="flex min-w-0 items-center gap-2"><x-avatar :user="$viewer" :size="24" class="shrink-0 rounded-full" /><b class="truncate text-[13px]">{{ $viewer->displayName() }}</b></span>
                                    <blockquote class="m-0 text-[13px] leading-snug">{{ __('Add me as an opponent on TWENTY ONE Esports, then we mine :season together.', ['season' => BadgeCopy::season(Seasons::live()->slug)]) }}</blockquote>
                                    <span class="text-xs text-btc-hi [overflow-wrap:anywhere]">{{ route('mining.invite', $viewer->npub) }}</span>
                                </figure>
                            @endif
                            @unless ($nobody)
                                <a href="#wizard-opponents-h" class="rv-b2 w-full">{{ __('See the blocks') }}</a>
                            @endunless
                        </div>
                    @endif
                </section>
            </aside>
        </div>
    @endif
</div>
