<?php

use App\Enums\ChessGameStatus;
use App\Enums\TournamentStatus;
use App\Events\LookingToPlayChanged;
use App\Models\ChessChallenge;
use App\Models\ChessGame;
use App\Models\ChessInvite;
use App\Models\ChessQueueEntry;
use App\Models\Rating;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Chess\Broadcasts;
use App\Support\Chess\ChessGameService;
use App\Support\Chess\ChessInvites;
use App\Support\Chess\ChessModes;
use App\Support\Chess\ChessQueue;
use App\Support\Chess\ChessRuleViolation;
use App\Support\Chess\DailyChallenges;
use App\Support\Chess\RatedChess;
use App\Support\PageMeta;
use App\Support\Rating\Ratings;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\RatedTrustGate;
use App\Support\SeasonChain\Seasons;
use App\Support\Series\CasualInvites;
use App\Support\Series\Ladders;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/*
 * Chess lobby, from ChessLobby.dc.html and MobileChessLobby.dc.html, with the
 * queue states of ChessStates ("Finding opponent", "Waiting for a friend").
 *
 * Real in P5a: the blitz queue (casual only), invites to a friend who is
 * online, the online list with "Looking to play" (presence channel `online`,
 * a panel the designs do not draw yet), and the live games. P5b: "Your
 * daily games" and the "Daily challenge" button; since P5b every logged-in
 * page is on `online`, so the list shows everyone online. Solo Elo, Clan
 * Hashrate and team matches belong to P7 and keep their places as "coming"
 * cards.
 *
 * P5c: joining the queue asks once whether to allow desktop notifications,
 * and a pairing plays the match-found sound before the page moves to the
 * board, so waiting in a background tab works.
 *
 * P5e: inviting a player who searches starts the game at once, and "Find
 * opponent" with an open invite pairs with its inviter (ChessInvites). The
 * "Looking to play" switch is Alpine's: it flips on the click and saves the
 * wanted state (setLookingToPlay), because a flip action lost clicks (see
 * there). The online list marks the player this one has invited.
 *
 * P7e: the Casual/Rated choice. Rated is selectable only while rated chess
 * is open for this player (RatedChess::refusal: season live, rated chess
 * offered, trust ranks computed, a Trusted account) and they list each
 * other with at least one player; otherwise the page says why. The choice
 * is the page's (Alpine `rated`) and travels with "Find opponent".
 *
 * Lobby v2 (2026-09-27): the first viewport shows every way to play as a
 * row of tiles (partials/lobby-play), after the Lichess quick-pairing pools
 * and Chess.com's mode tiles: Blitz 5+3 and the invite link open their
 * panel in place under the tiles, Daily chess and Tournaments lead into
 * their flow, "Challenge a player" goes to the online list, Team match is
 * "soon". Under the tiles the player's own business and the live lobby:
 * Your games | Live now (boards, who is online, "Looking to play") | the
 * blitz ladder's top five. Explanations sit behind the panel's "?"
 * (progressive disclosure), never in the first viewport.
 *
 * Rapid (plan "Schach Rapid und Clan", P2; user, 2026-10-05): Rapid 10+5 is
 * the first tile and the mode the page opens on, Blitz 5+3 the second; both
 * open the same quick-play panel in their mode (Alpine `liveMode`, the
 * page's, so the online list invites in it too). Each tile counts who
 * searches its mode; "Either" searches both and pairs with the first fitting
 * opponent. After `switch_hint_seconds` alone the searching card says how
 * many search the other mode and offers to switch (ChessQueue::switchHint);
 * the card asks the server at that moment (checkAt). The ladder card opens
 * on the rapid ladder, with blitz and daily one click away.
 */
new #[Layout('layouts::app', ['section' => 'chess', 'realtime' => true, 'scripts' => ['resources/js/chess.js', 'resources/js/gameChannel.js']])] class extends Component
{
    public string $error = '';

    /**
     * Why a rated "Find next opponent" searches casual instead (P7e): set
     * once, when the page opens with `?search=1&rated=1` and rated is closed
     * for this player by now.
     */
    public string $notice = '';

    /**
     * Whom this player's open invite goes to, and until when (ms): the online
     * list shows "Invited · Withdraw" on that row. Set on every render.
     */
    #[Locked]
    public ?int $invitedUserId = null;

    #[Locked]
    public int $invitedUntilMs = 0;

    /**
     * Whether this player may invite from the lobby now: not while in a live
     * game (the invite would only lead back to it). The blitz invite of
     * "Your follows here" reads it ($wire.$parent.canInvite); "Online now"
     * gets the same activeGame in the template (! $active), since a value set
     * here in rendering() reaches $wire, not the Blade render already under
     * way. Set on every render.
     */
    #[Locked]
    public bool $canInvite = true;

    /** The mode of the ladder card: rapid first (user, 2026-10-05), blitz and daily by its switch. */
    public string $ladderMode = ChessModes::DEFAULT;

    /**
     * "Find next opponent" / "Search again" land here with `?search=1`, and
     * after a rated game with `&rated=1` (P7e): rated again if rated is still
     * open for this player, else casual with the reason shown. `&mode=`
     * searches that live mode again (the default without), `&either=1` both.
     */
    public function mount(): void
    {
        if (! request()->boolean('search') || ! auth()->check()) {
            return;
        }

        $rated = request()->boolean('rated');
        $mode = ChessModes::isLive((string) request()->query('mode')) ? (string) request()->query('mode') : ChessModes::DEFAULT;
        $either = request()->boolean('either');

        if ($rated && ($refusal = $this->refusalFor($mode, $either)) !== null) {
            $this->notice = __('Rated is closed for you right now, so this search is casual. :reason', ['reason' => $refusal]);
            $rated = false;
        }

        $this->findOpponent($rated, $mode, $either);
    }

    /**
     * Join the live queue in one mode, or in every live mode (`either`).
     */
    public function findOpponent(bool $rated = false, string $mode = ChessModes::DEFAULT, bool $either = false): void
    {
        $this->attempt(function (User $user) use ($rated, $mode, $either): void {
            $refusal = $rated ? $this->refusalFor($mode, $either) : null;

            if ($refusal !== null) {
                throw new ChessRuleViolation('rated_not_open', $refusal);
            }

            $this->goTo(app(ChessQueue::class)->join($user, ChessModes::isLive($mode) ? $mode : ChessModes::DEFAULT, rated: $rated, either: $either));
        });
    }

    /** The searching card's switch hint: search another mode, or every live mode, keeping the place. */
    public function switchSearch(string $mode, bool $either = false): void
    {
        $this->attempt(fn (User $user) => $this->goTo(app(ChessQueue::class)->switchTo($user, $mode, $either)));
    }

    /** The ladder card's switch: rapid, blitz or daily. */
    public function showLadder(string $mode): void
    {
        if (in_array($mode, ChessModes::all(), true)) {
            $this->ladderMode = $mode;
        }

        unset($this->ladderTop);
    }

    /**
     * Why a rated search in this mode (or, with `either`, in every live
     * mode) is refused for this player now, or null.
     */
    private function refusalFor(string $mode, bool $either): ?string
    {
        $refusals = $this->ratedRefusals;
        $mode = array_key_exists($mode, $refusals) ? $mode : ChessModes::DEFAULT;

        if ($either && in_array(null, $refusals, true)) {
            return null;
        }

        return $refusals[$mode] ?? null;
    }

    /**
     * Why this player cannot search a rated game in each live mode now, or
     * null for the modes open to them (rapid's ladder opens later than
     * blitz's in a running season, NIP rev. 9.22). The queue itself pairs
     * two rated players only if they list each other, so a player who lists
     * nobody back would wait forever: refused here.
     *
     * @return array<string, string|null>
     */
    #[Computed]
    public function ratedRefusals(): array
    {
        return array_map(fn (?array $reason): ?string => $reason['message'] ?? null, $this->ratedReasons);
    }

    /**
     * The refusals with their class, for the quick-play panel: the word on
     * the Rated option names the kind of reason (`badge`), the short line
     * under the choice says what to do (`line`), with a link where a page
     * helps (`href`, `cta`). `message` stays the full sentence a refused
     * search answers with. The trust line names the minimum and how it
     * rises, never a figure about this player.
     *
     * @return array<string, array{kind: string, badge: string, message: string, line: string, href: string|null, cta: string|null}|null>
     */
    #[Computed]
    public function ratedReasons(): array
    {
        $user = auth()->user();
        $reasons = [];

        foreach (ChessModes::live() as $mode) {
            if (! $user instanceof User) {
                $reason = Ladders::isOpen('chess', $mode)
                    ? ['kind' => 'login', 'message' => __('Log in to play rated games.')]
                    : ['kind' => Seasons::live() !== null ? 'later' : 'season', 'message' => Seasons::restMessage()];
            } else {
                $reason = app(RatedChess::class)->reason($user, $mode)
                    ?? ($this->mutualOpponents === 0 ? ['kind' => 'opponent', 'message' => __('Rated play needs a player you list each other with. Add opponents on their player pages; they add you back.')] : null);
            }

            $reasons[$mode] = $reason === null ? null : [
                ...$reason,
                'badge' => match ($reason['kind']) {
                    'login' => __('log in first'),
                    'season' => __('from Block 0'),
                    'later' => __('opens later'),
                    'barred' => __('barred'),
                    'standard' => __('profile not ready'),
                    'held' => __('account being checked'),
                    'trust' => __('Trusted needed'),
                    'opponent' => __('opponent missing'),
                    default => __('not open yet'),
                },
                'line' => match ($reason['kind']) {
                    'trust' => __('Rated from trust rank :minimum. It rises when members or Trusted players list you as an opponent.', ['minimum' => RatedTrustGate::minimum()]),
                    'opponent' => __('Rated needs an opponent who adds you back.'),
                    default => $reason['message'],
                },
                'href' => match ($reason['kind']) {
                    'login' => route('login'),
                    'trust' => route('settings.opponents').'#trust',
                    'opponent' => route('settings.opponents'),
                    'standard' => route('settings.opponents').'#rated-standard',
                    default => null,
                },
                'cta' => match ($reason['kind']) {
                    'login' => __('Log in'),
                    'trust', 'opponent' => __('Your opponents'),
                    'standard' => __('What is missing'),
                    default => null,
                },
            ];
        }

        return $reasons;
    }

    /** How many players this one lists each other with (the rated queue pairs only those). */
    #[Computed]
    public function mutualOpponents(): int
    {
        $user = auth()->user();

        return $user instanceof User ? count(app(Opponents::class)->mutual($user)) : 0;
    }

    /**
     * P57: the rated queue pairs only players who list each other, and skips
     * everyone else in silence. While searching rated, this says how many
     * others search rated in this mode, how many of them list each other
     * with this player, and how many of them list this player without
     * being on their list (open requests). Counts only: who searches right
     * now is live presence, beyond what the public lists say (P57 review).
     *
     * @return array{others: int, mutual: int, asking: int}
     */
    #[Computed]
    public function ratedQueue(): array
    {
        $user = auth()->user();
        $entry = $this->entry;

        if (! $user instanceof User || $entry === null || ! $entry->rated) {
            return ['others' => 0, 'mutual' => 0, 'asking' => 0];
        }

        $opponents = app(Opponents::class);
        $others = ChessQueueEntry::query()->where('rated', true)->where('mode', $entry->mode)->where('user_id', '!=', $user->id)
            ->join('users', 'users.id', '=', 'chess_queue_entries.user_id')->pluck('users.pubkey');
        $mine = $opponents->entries($user);
        $listingMe = $opponents->listedBy($user);

        return [
            'others' => $others->count(),
            'mutual' => $others->filter(fn (string $other): bool => in_array($other, $mine, true) && in_array($other, $listingMe, true))->count(),
            'asking' => $others->filter(fn (string $other): bool => ! in_array($other, $mine, true) && in_array($other, $listingMe, true))->count(),
        ];
    }

    /** P57: leave the rated search and search casual, which pairs with anyone. */
    public function searchCasualInstead(): void
    {
        $this->attempt(fn (User $user) => app(ChessQueue::class)->leave($user));
        unset($this->entry);
        $this->findOpponent(false);
    }

    /** P57: an accept from the searching card; the next poll can pair the two. */
    #[On('opponent-list-changed')]
    public function opponentListChanged(): void
    {
        unset($this->ratedQueue, $this->mutualOpponents);
    }

    public function cancelSearch(): void
    {
        $this->attempt(fn (User $user) => app(ChessQueue::class)->leave($user));
    }

    /**
     * Asked every few seconds while searching or waiting for a friend: the
     * widening range may pair now, or a friend may have accepted.
     */
    public function pollQueue(): void
    {
        $this->attempt(function (User $user): void {
            $queue = app(ChessQueue::class);
            $this->goTo($queue->entryOf($user) !== null ? $queue->pair($user) : app(ChessGameService::class)->activeGameOf($user));
        });
    }

    /** An invite from the online list, in the live mode the page has open (blitz from the follows list, as before). */
    public function invite(int $userId, string $mode = 'blitz'): void
    {
        $mode = ChessModes::isLive($mode) ? $mode : 'blitz';
        $this->attempt(fn (User $user) => $this->goTo(app(ChessInvites::class)->invite($user, User::query()->findOrFail($userId), $mode)->game));
    }

    public function withdrawInvite(): void
    {
        $this->attempt(function (User $user): void {
            $invite = app(ChessInvites::class)->outgoing($user);

            if ($invite !== null) {
                app(ChessInvites::class)->close($invite, $user);
            }
        });
    }

    public function acceptInvite(int $inviteId): void
    {
        $this->attempt(fn (User $user) => $this->goTo(app(ChessInvites::class)->accept(ChessInvite::query()->findOrFail($inviteId), $user)));
    }

    /**
     * A rated invite the two cannot play rated any more (plan "mining
     * wizard", P4): accepted as a casual game instead.
     */
    public function acceptInviteCasual(int $inviteId): void
    {
        $this->attempt(fn (User $user) => $this->goTo(app(ChessInvites::class)->accept(ChessInvite::query()->findOrFail($inviteId), $user, casual: true)));
    }

    /** The inviter's way out of a rated invite that cannot be rated now: the same invite, casual (it replaces the open one). */
    public function inviteCasualInstead(): void
    {
        $this->attempt(function (User $user): void {
            $invite = app(ChessInvites::class)->outgoing($user);

            if ($invite !== null) {
                $this->goTo(app(ChessInvites::class)->invite($user, $invite->invitee, $invite->mode)->game);
            }
        });
    }

    /**
     * Why each open rated invite, sent or received, cannot start rated now,
     * keyed by invite id (RatedChess::challengeRefusal(), the accept's own
     * check): both sides see the reason and the casual way out.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function ratedInviteRefusals(): array
    {
        $refusals = [];
        $rated = app(RatedChess::class);

        foreach ([...$this->incoming->all(), $this->outgoing] as $invite) {
            if ($invite instanceof ChessInvite && $invite->rated && ($refusal = $rated->challengeRefusal($invite->inviter, $invite->invitee, $invite->mode)) !== null) {
                $refusals[$invite->id] = $refusal['message'];
            }
        }

        return $refusals;
    }

    public function declineInvite(int $inviteId): void
    {
        $this->attempt(fn (User $user) => app(ChessInvites::class)->close(ChessInvite::query()->findOrFail($inviteId), $user));
    }

    /**
     * Stores the state the switch shows and answers with the stored state.
     * The page sends the wanted state, never "flip": Livewire squashes
     * identical calls queued behind a running request into one, so a flip
     * action lost every other quick click and the switch ended on the wrong
     * side (reproduced in tests/Browser/BlitzGameTest.php). No render: the
     * switch is the page's, and nothing else here depends on it.
     */
    #[Renderless]
    public function setLookingToPlay(bool $looking): bool
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            $this->redirectRoute('login');

            return false;
        }

        // The switch here is blitz only: off leaves a casual 1v1 choice (P23, `<game>/1v1`) alone, on replaces it.
        $previous = $user->looking_to_play;
        $wanted = $looking ? 'chess/blitz' : ($previous === 'chess/blitz' ? null : $previous);

        if ($previous !== $wanted) {
            $user->forceFill(['looking_to_play' => $wanted])->save();
            Broadcasts::send(new LookingToPlayChanged($user->id, $user->looking_to_play));

            // Off means no blitz invites: the ones still open are declined, never delivered later.
            if ($wanted === null) {
                app(ChessInvites::class)->declineAll($user);
            } else {
                app(CasualInvites::class)->declineAll($user);
            }
        }

        return $user->looking_to_play === 'chess/blitz';
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $view->title(__('Chess'));
        app(PageMeta::class)->describe(__('Chess'), __('Play rapid chess 10+5 or blitz 5+3 live, or daily chess, against Bitcoiners: find an opponent, watch the live boards and follow your daily games.'));
        app(\App\Support\PageMeta::class)->card(fn () => \App\Support\Cards\PageCard::page('chess'));

        $outgoing = $this->outgoing;
        $this->invitedUserId = $outgoing?->invitee_id;
        $this->invitedUntilMs = $outgoing?->expires_at->getTimestampMs() ?? 0;
        $this->canInvite = $this->activeGame === null;
    }

    #[Computed]
    public function entry(): ?ChessQueueEntry
    {
        $user = auth()->user();

        return $user instanceof User ? app(ChessQueue::class)->entryOf($user) : null;
    }

    #[Computed]
    public function activeGame(): ?ChessGame
    {
        $user = auth()->user();

        return $user instanceof User ? app(ChessGameService::class)->activeGameOf($user) : null;
    }

    #[Computed]
    public function outgoing(): ?ChessInvite
    {
        $user = auth()->user();

        return $user instanceof User ? app(ChessInvites::class)->outgoing($user) : null;
    }

    /**
     * @return Collection<int, ChessInvite>
     */
    #[Computed]
    public function incoming(): Collection
    {
        $user = auth()->user();

        return $user instanceof User ? app(ChessInvites::class)->incoming($user) : collect();
    }

    /**
     * @return Collection<int, ChessGame>
     */
    #[Computed]
    public function liveGames(): Collection
    {
        return ChessGame::query()->live()->where('status', ChessGameStatus::Active)->with(['white', 'black'])->latest('id')->limit(3)->get();
    }

    /** The daily games running league-wide: the hero's number (GameLobby.dc.html "18 Fernpartien laufen"). */
    #[Computed]
    public function dailyRunning(): int
    {
        return ChessGame::query()->daily()->where('status', ChessGameStatus::Active)->count();
    }

    /** Every running live game, not only the three boards shown. */
    #[Computed]
    public function liveCount(): int
    {
        return ChessGame::query()->live()->where('status', ChessGameStatus::Active)->count();
    }

    /**
     * Both players' ratings of each live board, from the game's own ladder
     * (the old boards printed the queue's start rating for everyone).
     *
     * @return array<int, array{w: array<string, mixed>, b: array<string, mixed>}>
     */
    #[Computed]
    public function liveRatings(): array
    {
        return $this->liveGames->mapWithKeys(fn (ChessGame $game): array => [$game->id => Ratings::forChessGame($game)])->all();
    }

    /**
     * @return Collection<int, ChessGame>
     */
    #[Computed]
    public function dailyGames(): Collection
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return collect();
        }

        // The games waiting for this player's move first, each group by its deadline.
        return ChessGame::query()->daily()->playedBy($user)->where('status', ChessGameStatus::Active)->with(['white', 'black'])->orderBy('deadline_ms')->get()
            ->sortBy(fn (ChessGame $game): int => $game->turn() === $game->colorOf($user) ? 0 : 1)
            ->values();
    }

    /** How many daily games wait for this player's move (the Daily chess tile). */
    #[Computed]
    public function yourMove(): int
    {
        $user = auth()->user();

        return $user instanceof User ? $this->dailyGames->filter(fn (ChessGame $game): bool => $game->turn() === $game->colorOf($user))->count() : 0;
    }

    /**
     * The next chess tournament open for sign-up, the same pick as
     * <x-next-tournament game="chess">: its tile shows name and closing time.
     */
    #[Computed]
    public function nextTournament(): ?Tournament
    {
        return Tournament::query()->special()->where('status', TournamentStatus::Signup)->where('signup_closes_at', '>', now())
            ->where('game', 'chess')->orderBy('signup_closes_at')->first();
    }

    /**
     * The top five of the ladder card's mode (rapid unless switched), from
     * the view the ladder page opens on: rated once it has a result, casual
     * before (ladder/⚡show activePool()).
     *
     * @return array{pool: string, rows: Collection<int, Rating>}
     */
    #[Computed]
    public function ladderTop(): array
    {
        $mode = in_array($this->ladderMode, ChessModes::all(), true) ? $this->ladderMode : ChessModes::DEFAULT;
        $season = Ratings::season(Rating::RATED, 'chess', $mode);
        $top = fn (string $pool, string $season): Collection => Rating::query()
            ->where(['pool' => $pool, 'season' => $season, 'game' => 'chess', 'mode' => $mode])
            ->where('results', '>', 0)->whereNotNull('user_id')->with('user')
            ->orderByDesc('rating')->orderByDesc('results')->orderBy('id')->limit(5)->get();

        $rated = $season !== null ? $top(Rating::RATED, $season) : collect();

        return $rated->isNotEmpty() ? ['pool' => Rating::RATED, 'rows' => $rated] : ['pool' => Rating::CASUAL, 'rows' => $top(Rating::CASUAL, '')];
    }

    /**
     * @return Collection<int, ChessChallenge>
     */
    #[Computed]
    public function dailyChallenges(): Collection
    {
        $user = auth()->user();

        return $user instanceof User ? app(DailyChallenges::class)->incoming($user) : collect();
    }

    public function acceptDailyChallenge(int $id): void
    {
        $this->attempt(fn (User $user) => $this->redirectRoute('games.show', ['game' => app(DailyChallenges::class)->accept(ChessChallenge::query()->findOrFail($id), $user)]));
    }

    public function declineDailyChallenge(int $id): void
    {
        $this->attempt(fn (User $user) => app(DailyChallenges::class)->close(ChessChallenge::query()->findOrFail($id), $user));
        unset($this->dailyChallenges);
    }

    /**
     * When this lobby asks the server on its own (ms, server clock), or null
     * while there is nothing to wait for. Pairings and answers to an invite
     * arrive by push; the lobby asks when a wider search range could now
     * fit, when its invite expires, and otherwise every lobby_poll_seconds
     * as a net under a push that did not arrive.
     */
    #[Computed]
    public function checkAt(): ?int
    {
        if ($this->entry === null && $this->outgoing === null) {
            return null;
        }

        $now = now();
        $net = (int) $now->copy()->addSeconds(max(30, (int) config('esports.chess.lobby_poll_seconds')))->getTimestampMs();
        $queue = app(ChessQueue::class);
        $due = $this->entry !== null ? $queue->nextWidening($this->entry, $now) : $this->outgoing?->expires_at;

        // The switch hint's moment (plan "Schach Rapid und Clan", P2): the card asks then, no push announces it.
        if ($this->entry !== null && ($hintAt = $queue->switchHintAt($this->entry))->greaterThan($now)) {
            $due = $due === null || $hintAt->lessThan($due) ? $hintAt : $due;
        }

        // Half a second late, so the server's clock has passed that moment too.
        return $due === null ? $net : min($net, (int) $due->getTimestampMs() + 500);
    }

    #[Computed]
    public function searching(): int
    {
        return ChessQueueEntry::query()->count();
    }

    /**
     * Who searches each live mode (the tiles' counts), an "either" search in both.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function searchingByMode(): array
    {
        return app(ChessQueue::class)->counts();
    }

    /**
     * @return array{mode: string, count: int}|null
     */
    #[Computed]
    public function switchHint(): ?array
    {
        return $this->entry !== null ? app(ChessQueue::class)->switchHint($this->entry) : null;
    }

    /**
     * @param  Closure(User): mixed  $action
     */
    private function attempt(Closure $action): void
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            $this->redirectRoute('login');

            return;
        }

        $this->error = '';

        try {
            $action($user);
        } catch (ChessRuleViolation $violation) {
            if ($violation->reason === 'already_playing' && $this->activeGame !== null) {
                $this->goTo($this->activeGame);

                return;
            }

            $this->error = match ($violation->reason) {
                'invite_closed' => __('That invite is no longer open.'),
                'opponent_playing' => __('That player is already in another live game, so the invite is closed.'),
                'accept_while_playing' => __('You are in a live game. One live game at a time: finish it, then accept the invite.'),
                'challenge_closed' => __('That challenge is no longer open.'),
                'invite_self' => __('You cannot invite yourself.'),
                'rated_not_open', 'not_looking', 'rated_unavailable', 'rated_pair', 'rated_limit' => $violation->getMessage(),
                'casual_playing' => __('Finish your casual 1v1 first.'),
                // The casual lock (user, 2026-10-03): the banner above links the cup match.
                'cup_match_first' => __('Your cup match comes first.'),
                'opponent_in_cup' => $violation->getMessage(),
                // A locked chess team match reserves its players the same way (plan "Schach Rapid und Clan").
                'team_match_first' => __('Your clan match comes first.'),
                'opponent_in_team_match' => $violation->getMessage(),
                'lost_race' => __('Someone else answered first. Please try again.'),
                default => __('That did not work, please try again.'),
            };
        }

        unset($this->entry, $this->outgoing, $this->incoming, $this->activeGame, $this->searchingByMode, $this->switchHint, $this->ratedInviteRefusals);
    }

    private function goTo(?ChessGame $game): void
    {
        if ($game !== null) {
            $this->redirectRoute('games.show', ['game' => $game]);
        }
    }
}; ?>

@php
    $user = auth()->user();
    $entry = $this->entry;
    $outgoing = $this->outgoing;
    $active = $this->activeGame;
@endphp

{{-- The lobby template T1 (x-game.page, GameLobby.dc.html "Schach-Lobby"): game bar, hero, Spielarten, your games, live, ladder, next tournament | secondary slot; the chat in the right column. --}}
<div class="flex grow flex-col" x-data="chessLobby(@js(['userId' => $user?->id, 'poll' => max(30, (int) config('esports.chess.lobby_poll_seconds')), 'liveMode' => ChessModes::DEFAULT]))" data-server-now="{{ (int) now()->getTimestampMs() }}" data-looking="{{ $user?->looking_to_play === 'chess/blitz' ? 'true' : 'false' }}">
    <x-game.page game="chess" :mode="ChessModes::short(ChessModes::DEFAULT)" :play-label="__('Play: find :mode', ['mode' => ChessModes::short(ChessModes::DEFAULT)])"
                 :lede="__(':modes. :season', ['modes' => implode(', ', [ChessModes::short('rapid'), ChessModes::label('blitz'), __('Daily chess')]), 'season' => \App\Support\SeasonChain\Seasons::live() === null ? __('Rated from Block 0, casual until then.') : __(':season is live', ['season' => \App\Support\Badges\BadgeCopy::season(\App\Support\SeasonChain\Seasons::live()->slug)])])"
                 :stat="$this->dailyRunning" :stat-label="trans_choice('daily game running|daily games running', $this->dailyRunning)" :stat-live="$this->dailyRunning > 0">
        <x-slot:primary>
            <button type="button" class="rv-b" x-on:click="const row = document.querySelector('[data-test=play-rapid]'); row?.getAttribute('aria-expanded') === 'true' || row?.click(); row?.scrollIntoView({ block: 'center', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' })" data-test="game-primary">{{ __('Play') }}</button>
        </x-slot:primary>

        <x-slot:top>
            {{-- An open cup match comes first (CupMatchNow; user, 2026-10-03): above everything, and the casual lock says why a search is refused. --}}
            @auth
                <livewire:cup-match variant="banner" frame="block" wire:key="cup-banner-lobby" />
            @endauth
            @if ($error)
                <p role="alert" class="m-0 rounded-[4px] bg-loss-tint px-4 py-3 text-[13px] text-loss">{{ $error }}</p>
            @endif
            @if ($notice)
                <p role="status" class="m-0 rounded-[4px] bg-card px-4 py-3 text-[13px] leading-normal text-ink-2 shadow-ring" data-test="lobby-notice">{{ $notice }}</p>
            @endif
            {{-- Live invites received (rapid or blitz): they expire in minutes, so they come before everything else. --}}
            @foreach ($this->incoming as $invite)
                <div wire:key="invite-{{ $invite->id }}" class="flex flex-col gap-3 rounded-[4px] bg-card p-3 shadow-ring-btc lg:flex-row lg:items-center lg:px-4" data-test="incoming-invite">
                    <span class="flex min-w-0 grow items-center gap-3">
                        <x-player-link :user="$invite->inviter" class="shrink-0"><x-avatar :user="$invite->inviter" :size="40" class="rounded-[4px]" /></x-player-link>
                        <span class="flex min-w-0 flex-col gap-0.5">
                            <b class="text-[15px] wrap-anywhere">{{ __(':name invites you', ['name' => $invite->inviter->displayName()]) }}</b>
                            <span class="text-xs text-ink-2" data-test="incoming-invite-mode">{{ $invite->rated ? __(':mode · Rated · colours drawn at random', ['mode' => ChessModes::label($invite->mode)]) : __(':mode · Casual · colours drawn at random', ['mode' => ChessModes::label($invite->mode)]) }}</span>
                            {{-- A rated invite the two cannot play rated now (plan "mining wizard", P4): the reason, and casual as the way out. --}}
                            @if ($refusal = $this->ratedInviteRefusals[$invite->id] ?? null)
                                <span class="text-xs leading-normal text-loss" data-test="incoming-invite-refused">{{ $refusal }}</span>
                            @endif
                        </span>
                    </span>
                    <span class="grid grid-cols-2 gap-2 lg:flex">
                        <x-button variant="quiet" wire:click="declineInvite({{ $invite->id }})" data-test="decline-invite">{{ __('Decline') }}</x-button>
                        @if (isset($this->ratedInviteRefusals[$invite->id]))
                            <x-button icon="shield-check" wire:click="acceptInviteCasual({{ $invite->id }})" data-test="accept-invite-casual">{{ __('Accept casual') }}</x-button>
                        @else
                            <x-button icon="shield-check" wire:click="acceptInvite({{ $invite->id }})" data-test="accept-invite">{{ __('Accept') }}</x-button>
                        @endif
                    </span>
                </div>
            @endforeach
        </x-slot:top>

        <x-slot:lead>
            @include('pages.chess.partials.lobby-play', ['user' => $user, 'entry' => $entry, 'outgoing' => $outgoing])
        </x-slot:lead>

        @include('pages.chess.partials.lobby-games', ['user' => $user, 'active' => $active])
        @include('pages.chess.partials.lobby-live', ['user' => $user, 'active' => $active])
        @include('pages.chess.partials.lobby-ladder', ['ladderMode' => $this->ladderMode, 'ladderModes' => ChessModes::all()])

        <x-slot:next>
            {{-- The next chess tournament open for sign-up, as on every game page (user, 2026-09-28). --}}
            @if ($this->nextTournament)
                <x-tournaments.poster :tournament="$this->nextTournament" heading-id="lobby-next-h" />
            @else
                <x-tournaments.next-empty game="chess" heading-id="lobby-next-h" />
            @endif
            <x-tournaments.cup-mentions game="chess" titled />
        </x-slot:next>

        <x-slot:secondary>
            <x-game.secondary>
                {{-- P47: who of the player's Nostr follows plays here, to challenge; an invite DM for the others. --}}
                <livewire:follows-here context="chess" />
                {{-- Weekly events (P10): the next dates of the recurring slots, all games. --}}
                <x-weekly-events :events="app(App\Support\Engagement\WeeklySlots::class)->upcoming(4)" heading-id="lobby-weekly-h" />
            </x-game.secondary>
        </x-slot:secondary>

        <x-slot:chat>
            {{-- The global chat of chess (P21): the right column, sticky (rule R6). --}}
            <livewire:game-channel game="chess" wire:key="game-channel-chess" />
        </x-slot:chat>
    </x-game.page>
</div>
