<?php

use App\Models\ChessGame;
use App\Models\User;
use App\Support\Chess\ChessInvites;
use App\Support\Chess\ChessModes;
use App\Support\Chess\ChessRuleViolation;
use App\Support\Chess\DailyChallenges;
use App\Support\Chess\RatedChess;
use App\Support\Nostr\NostrKeys;
use App\Support\SeasonChain\Opponents;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Challenge a player (ChessChallenge.dc.html, T8): daily chess, or a live
 * game (rapid 10+5, blitz 5+3) with a player who is online and looking to
 * play, one card per mode of the registry. A daily challenge goes through
 * DailyChallenges, a live one is an invite of the lobby's flow
 * (ChessInvites), accepted there.
 *
 * "Bestätigungskarte" (owner decision 2026-12-06): with an opponent the page
 * is confirm-and-send. The card under the header names the opponent, the
 * decided state in one line (mode · Season rated or casual · time to accept)
 * and carries the one orange button; everything else (opponent, time
 * control, colour, game type, message) folds under "Change". Without an
 * opponent the page is one step, "Pick an opponent"; the card appears with
 * the pick. The player `?to=` names heads the list from the first load on
 * (linkedId), mutual opponents next, everyone else last ("casual only").
 * Invite by link and the proof are the R7 line at the end of the right
 * column, loaded when opened.
 *
 * Casual or ":season (rated)" (plan "mining wizard", P4), as the board games'
 * correspondence form: `?to=<npub>&mode=<blitz|rapid|correspondence>&rated=1`
 * (RatedChess::challengeUrl(), the wizard's link). Rated is preselected when
 * the picked pair can play rated now; asked for in the link it stays picked
 * for a pair that cannot, so the page shows why (the "list each other"
 * notice with the add) and "Challenge casual instead". Disabled with the
 * reason while rated chess in the mode is closed for this player. The send
 * and the accept check again (RatedChess::challengeRefusal()).
 *
 * The player search sits in the island `players` (performance plan P7): a
 * keystroke renders the list only, not the page. Picking a player renders
 * the page ($wire.pick from Alpine carries no island), since the card names
 * the opponent.
 */
new #[Title('Challenge')] #[Layout('layouts::app', ['section' => 'chess'])] class extends Component {
    #[Url(as: 'q')]
    public string $search = '';

    /** The chosen opponent: a user id, or an npub from a profile link (`?to=npub1…`). */
    #[Url(as: 'to')]
    public string $to = '';

    /** correspondence (daily), or a live mode of the registry. */
    #[Url(as: 'mode')]
    public string $mode = ChessGame::CORRESPONDENCE;

    #[Url(as: 'rated')]
    public bool $rated = false;

    public string $color = 'random';

    public string $message = '';

    public string $error = '';

    /** The player `?to=` named on the first load, first in the list for as long as the page lives; null without one. */
    #[Locked]
    public ?int $linkedId = null;

    public function mount(): void
    {
        $this->mode = in_array($this->mode, ChessModes::all(), true) ? $this->mode : ChessGame::CORRESPONDENCE;
        $this->linkedId = $this->opponent?->id;
        $this->preselectRated(asked: $this->rated);
    }

    public function pick(int $id): void
    {
        $this->to = (string) $id;
        $this->error = '';
        unset($this->opponent, $this->ratedRefusal, $this->opponentGames);
        $this->preselectRated();
    }

    public function updatedMode(): void
    {
        $this->mode = in_array($this->mode, ChessModes::all(), true) ? $this->mode : ChessGame::CORRESPONDENCE;
        $this->error = '';
        unset($this->ratedRefusal, $this->live);
        $this->preselectRated(asked: $this->rated);
    }

    /**
     * Rated when the picked pair can play rated now; asked for (the link,
     * or rated picked before a mode change), it stays picked for a pair
     * that cannot, so the page says why. Never while rated chess in this
     * mode is closed for this player: that choice is disabled.
     */
    private function preselectRated(bool $asked = false): void
    {
        $refusal = $this->ratedRefusal;
        $ownRefused = ($refusal['reason'] ?? null) === 'rated_unavailable';

        $this->rated = $this->ratedOffered && ! $ownRefused && ($asked || ($this->opponent !== null && $refusal === null));
    }

    /** Whether the page offers rated challenges at all (`esports.chess.rated_queue`). */
    #[Computed]
    public function ratedOffered(): bool
    {
        return RatedChess::offered();
    }

    /**
     * Why this player cannot challenge the picked opponent to rated chess in
     * this mode now, or null (RatedChess::challengeRefusal()); without an
     * opponent only the player's own refusal.
     *
     * @return array{reason: string, message: string, kind?: string, code?: string}|null
     */
    #[Computed]
    public function ratedRefusal(): ?array
    {
        $user = $this->user();
        $rated = app(RatedChess::class);

        if ($this->opponent === null) {
            $own = $rated->reason($user, $this->mode);

            return $own === null ? null : ['reason' => 'rated_unavailable', 'message' => $own['message'], 'kind' => $own['kind']];
        }

        return $rated->challengeRefusal($user, $this->opponent, $this->mode);
    }

    /** Whether the picked mode is played live (an invite) rather than daily (a challenge). */
    #[Computed]
    public function live(): bool
    {
        return ChessModes::isLive($this->mode);
    }

    public function send(): void
    {
        $this->validate([
            'color' => ['required', 'in:'.implode(',', DailyChallenges::COLORS)],
            'message' => ['nullable', 'string', 'max:140'],
            'mode' => ['required', 'in:'.implode(',', ChessModes::all())],
        ]);

        $opponent = $this->opponent;

        if ($opponent === null) {
            $this->addError('to', __('Pick an opponent first.'));

            return;
        }

        try {
            if ($this->live) {
                // A live game: an invite of the lobby's flow, which the other player accepts there.
                $invite = app(ChessInvites::class)->invite($this->user(), $opponent, $this->mode, $this->rated);
            } else {
                $challenge = app(DailyChallenges::class)->challenge($this->user(), $opponent, $this->color, $this->message, $this->rated);
            }
        } catch (ChessRuleViolation $violation) {
            unset($this->ratedRefusal);
            $this->error = $violation->challengeMessage($this->user(), $opponent);

            return;
        }

        if (isset($invite)) {
            // The other player was searching: the game has started already.
            if ($invite->game !== null) {
                $this->redirectRoute('games.show', ['game' => $invite->game]);

                return;
            }

            $this->redirectRoute('chess.lobby');

            return;
        }

        session()->flash('status', __('Challenge sent to :name. They have :hours h to accept.', ['name' => $challenge->challenged->displayName(), 'hours' => (int) config('esports.chess.challenge_hours')]));
        $this->redirectRoute('me.correspondence');
    }

    /**
     * The players to pick from: with no search the player a link named
     * first (linkedId, fixed on the first load, so a later tap never
     * reorders the list), then mutual opponents (only with them a game can
     * be rated), then everyone else; open challenges first within each.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function players(): Collection
    {
        $term = trim($this->search);
        $pinned = $term === '' && $this->linkedId !== null ? $this->playerQuery()->find($this->linkedId) : null;
        $mutual = $this->mutualPubkeys;

        $found = $this->playerQuery()
            ->when($pinned !== null, fn ($query) => $query->whereKeyNot($pinned->id))
            ->when($term !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$term.'%')->orWhere('npub', 'like', $term.'%')))
            ->when($mutual !== [], fn ($query) => $query->orderByRaw(
                'case when pubkey in ('.implode(',', array_fill(0, count($mutual), '?')).') then 0 else 1 end',
                $mutual,
            ))
            ->when($this->openChallenges->isNotEmpty(), fn ($query) => $query->orderByRaw(
                'case when id in ('.implode(',', array_fill(0, $this->openChallenges->count(), '?')).') then 0 else 1 end',
                $this->openChallenges->keys()->all(),
            ))
            ->latest('updated_at')
            ->limit($pinned !== null ? 7 : 8)
            ->get();

        return $pinned !== null ? $found->prepend($pinned)->values() : $found;
    }

    /**
     * The pubkeys of this player's mutual opponents (both list each other),
     * at most 500: the list's grouping and the card's tag.
     *
     * @return list<string>
     */
    #[Computed]
    public function mutualPubkeys(): array
    {
        return array_slice(app(Opponents::class)->mutual($this->user()), 0, 500);
    }

    /** Whether this player and $player list each other as opponents (the view's grouping; not an action). */
    protected function isMutual(User $player): bool
    {
        return in_array($player->pubkey, $this->mutualPubkeys, true);
    }

    /** The picked opponent's chess games, for the card's line. */
    #[Computed]
    public function opponentGames(): int
    {
        $opponent = $this->opponent;

        return $opponent === null ? 0 : $opponent->whiteGames()->count() + $opponent->blackGames()->count();
    }

    /** @return \Illuminate\Database\Eloquent\Builder<User> */
    private function playerQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return User::query()
            ->whereKeyNot($this->user()->id)
            ->with('clanMember.clan')
            ->withCount(['whiteGames', 'blackGames']);
    }

    /**
     * Open challenges with other players, keyed by their id (sent or received).
     *
     * @return Collection<int, \App\Models\ChessChallenge>
     */
    #[Computed]
    public function openChallenges(): Collection
    {
        return app(DailyChallenges::class)->openWith($this->user());
    }

    #[Computed]
    public function opponent(): ?User
    {
        $to = trim($this->to);
        $query = User::query()->with('clanMember.clan')->whereKeyNot($this->user()->id);

        if (ctype_digit($to)) {
            return $query->find((int) $to);
        }

        $hex = $to === '' ? null : NostrKeys::toHex($to);

        return $hex === null ? null : $query->where('pubkey', $hex)->first();
    }

    private function user(): User
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}; ?>

@php
    $me = auth()->user();
    $opponent = $this->opponent;
    $ratings = \App\Support\Rating\Ratings::shownForUsers([$opponent?->id], 'chess', 'correspondence');
    $hours = (int) config('esports.chess.challenge_hours');
    $colorLabel = ['random' => __('Random'), 'white' => __('White'), 'black' => __('Black')];
    $live = $this->live;
    $ratedRefusal = $this->ratedOffered ? $this->ratedRefusal : null;
    $ownRefusal = ($ratedRefusal['reason'] ?? null) === 'rated_unavailable';
    $seasonName = ($liveSeason = \App\Support\Series\Ladders::season()) === null ? __('Season') : \App\Support\Badges\BadgeCopy::season($liveSeason);
    // Rated asked for but refused for this pair: the card never promises the season the refusal box below rules out.
    $ratedBlocked = $rated && $this->ratedOffered && $ratedRefusal !== null;
    $ratedNow = $rated && $this->ratedOffered && ! $ratedBlocked;
    $inviteMinutes = max(1, intdiv((int) config('esports.chess.invite_seconds'), 60));
    $openWithOpponent = $opponent && ! $live ? $this->openChallenges->get($opponent->id) : null;
    // The decided state in one line (ChessChallenge.dc.html): mode · Season rated or casual · how long it stays open.
    $stateLine = implode(' · ', [
        $live ? \App\Support\Chess\ChessModes::label($mode) : __('Daily chess'),
        match (true) {
            $ratedNow => __(':season rated', ['season' => $seasonName]),
            $ratedBlocked => __(':season rating not possible', ['season' => $seasonName]),
            default => __('casual'),
        },
        $live ? __('live while you are both online') : __(':hours h to accept', ['hours' => $hours]),
    ]);
    $pairTag = match (true) {
        $opponent === null => null,
        $ratedNow => __('Trusted, mutual'),
        $this->isMutual($opponent) => __('Mutual opponents'),
        default => null,
    };
@endphp

<div class="flex grow flex-col gap-5 px-4 pt-4 pb-8 lg:mx-auto lg:w-full lg:max-w-[1232px] lg:px-4 lg:pb-10" data-test="chess-challenge">
    <div class="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_400px] lg:items-start">
        {{-- The card (ChessChallenge.dc.html): with an opponent confirm-and-send, without one the single step "Pick an opponent". --}}
        <section @if ($opponent) aria-labelledby="cc-h" @else aria-labelledby="op-h" @endif class="rv-card flex min-w-0 flex-col gap-4 p-4 lg:p-6" data-test="challenge-card"
                 x-data="{ online: [], ready: false }" x-init="window.esportsPresence?.subscribe((members) => { online = members.map((m) => m.id); ready = true })">
            @if ($opponent)
                <div class="flex min-w-0 items-center gap-4">
                    <x-avatar :user="$opponent" :size="48" class="shrink-0 rounded-md" />
                    <div class="flex min-w-0 grow flex-col gap-2">
                        <h1 id="cc-h" class="m-0 truncate font-display text-[22px] font-bold lg:text-[28px]" title="{{ __('Chess against :name', ['name' => $opponent->displayName()]) }}" data-test="challenge-title">{{ __('Chess against :name', ['name' => $opponent->displayName()]) }}</h1>
                        <div class="flex min-w-0 flex-wrap items-center gap-2">
                            <span class="rv-tag" :class="{ 'is-ok': online.includes({{ $opponent->id }}) }" x-text="online.includes({{ $opponent->id }}) ? @js(__('online')) : @js(__('offline'))">{{ __('offline') }}</span>
                            @if ($pairTag)<span class="rv-tag" data-test="challenge-pair">{{ $pairTag }}</span>@endif
                            <span class="rv-m min-w-0" data-test="challenge-rating">{{ trans_choice('Daily Elo :rating, :count game|Daily Elo :rating, :count games', $this->opponentGames, ['rating' => $ratings[$opponent->id]['rating'], 'count' => $this->opponentGames]) }}</span>
                        </div>
                    </div>
                </div>
                <p class="m-0 text-[14px] text-ink-2" data-test="challenge-state">{{ $stateLine }}</p>

                {{-- A live game needs both online: said before the button, with daily chess as the way out. --}}
                @if ($live)
                    <div x-cloak x-show="ready && ! online.includes({{ $opponent->id }})" role="status" class="flex flex-col gap-3 rounded-md bg-toast-challenge p-3 shadow-ring-btc sm:flex-row sm:items-center" data-test="live-offline">
                        <span class="flex min-w-0 grow items-start gap-2 text-[13px] leading-normal text-ink"><x-icon name="bolt" :size="16" class="mt-0.5 shrink-0 text-btc" /><span class="min-w-0">{{ __(':name is offline: daily chess instead of :mode?', ['name' => $opponent->displayName(), 'mode' => \App\Support\Chess\ChessModes::short($mode)]) }}</span></span>
                        <button type="button" wire:click="$set('mode', 'correspondence')" class="rv-b2 shrink-0 self-start sm:self-auto" data-test="live-offline-daily">{{ __('Take daily chess') }}</button>
                    </div>
                @endif

                {{-- Rated asked for a pair that cannot play rated: why, and casual as the way out, before the button. --}}
                @if ($rated && $ratedRefusal !== null && ! $ownRefusal)
                    @if (($ratedRefusal['code'] ?? null) === \App\Support\SeasonChain\RatedTrustGate::NOT_CONNECTED)
                        <x-opponents.needs-mutual :players="[$opponent]" :heading="__('You and :name do not list each other as opponents yet, so this challenge cannot be rated.', ['name' => $opponent->displayName()])">
                            <x-button variant="quiet" wire:click="$set('rated', false)" data-test="needs-mutual-casual">{{ __('Challenge casual instead') }}</x-button>
                        </x-opponents.needs-mutual>
                    @else
                        <div class="flex flex-col gap-3 rounded-md bg-toast-challenge p-4 shadow-ring-btc" data-test="rated-refused">
                            <p class="m-0 max-w-[68ch] text-[13px] leading-normal font-bold text-ink">{{ $ratedRefusal['message'] }}</p>
                            <div><x-button variant="quiet" wire:click="$set('rated', false)" data-test="rated-refused-casual">{{ __('Challenge casual instead') }}</x-button></div>
                        </div>
                    @endif
                @endif

                @if ($openWithOpponent)
                    <div class="flex flex-col gap-1 rounded-md bg-btc-press px-4 py-3 text-[13px] leading-normal" data-test="open-challenge-notice">
                        <b class="text-btc-hi">{{ $openWithOpponent->challenger_id === $me->id ? __('You already challenged :name.', ['name' => $opponent->displayName()]) : __(':name already challenged you.', ['name' => $opponent->displayName()]) }}</b>
                        <span class="text-ink-2">{{ __('Open until :time.', ['time' => $openWithOpponent->expires_at->timezone(config('esports.preseason.display_timezone'))->isoFormat('lll')]) }}</span>
                    </div>
                    <a href="{{ route('me.correspondence') }}" data-test="open-challenge-link" class="rv-b min-w-0 self-start"><x-icon name="shield-check" :size="16" class="shrink-0" /><span class="truncate">{{ $openWithOpponent->challenger_id === $me->id ? __('View or withdraw challenge') : __('Accept or decline challenge') }}</span></a>
                @else
                    <div class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2">
                        <button type="button" wire:click="send" data-test="send-challenge" class="rv-b h-12 max-w-full min-w-0 px-5"><x-icon name="shield-check" :size="16" class="shrink-0" /><span class="truncate">{{ __('Challenge :name', ['name' => $opponent->displayName()]) }}</span></button>
                        <span class="rv-m" data-test="challenge-summary">{{ $live ? __('Colours are drawn at random') : ($message === '' ? __('Colour: :color, without a message', ['color' => $colorLabel[$color] ?? $color]) : __('Colour: :color, with a message', ['color' => $colorLabel[$color] ?? $color])) }}</span>
                    </div>
                @endif
                @if ($error)<p class="m-0 text-[13px] text-loss" role="alert">{{ $error }}</p>@endif
            @else
                <div class="flex flex-col gap-2">
                    <h1 id="op-h" class="m-0 font-display text-[22px] font-bold lg:text-[28px]">{{ __('Pick an opponent') }}</h1>
                    <p class="m-0 max-w-[68ch] text-[13px] leading-normal text-ink-2">{{ $this->ratedOffered ? __('Mutual opponents stand on top: only with them can a game count for :season.', ['season' => $seasonName]) : __('Anyone, with or without a clan.') }}</p>
                </div>
            @endif

            {{-- "Change": folded with an opponent; without one it is the step itself, open and without its summary.
                 wire:ignore.self keeps it open across round trips; the key swaps it on the pick, so it folds then. --}}
            <details @if (! $opponent) open @endif wire:key="change-{{ $opponent ? 'confirm' : 'pick' }}" wire:ignore.self @class(['min-w-0', 'rv-adv' => $opponent]) data-test="challenge-change">
                <summary @class(['hidden' => ! $opponent])>
                    <x-icon name="chevron-down" :size="16" class="shrink-0" />
                    <span class="whitespace-nowrap">{{ __('Change') }}</span>
                    <span class="rv-m min-w-0 truncate font-normal">{{ __('Opponent, time control, colour, message') }}</span>
                </summary>
                <div @class(['flex min-w-0 flex-col gap-6', 'px-4 pt-2 pb-4' => $opponent])>
                    {{-- Opponent --}}
                    <div class="flex min-w-0 flex-col gap-3">
                        @if ($opponent)
                            <span class="flex flex-wrap items-baseline justify-between gap-2"><h2 id="op-h" class="rv-h3">{{ __('Opponent') }}</h2><span class="rv-m">{{ __('anyone, with or without a clan') }}</span></span>
                        @endif
                        @island(name: 'players', always: true)
                        @php($me = auth()->user())
                        @php($opponent = $this->opponent)
                        @php($ratings = \App\Support\Rating\Ratings::shownForUsers([...$this->players->pluck('id')->all(), $opponent?->id], 'chess', 'correspondence'))
                        @php($grouped = $this->ratedOffered && $this->mutualPubkeys !== [])
                        @php($seasonName = ($liveSeason = \App\Support\Series\Ladders::season()) === null ? __('Season') : \App\Support\Badges\BadgeCopy::season($liveSeason))
                        @php($lastGroup = null)
                        <label for="player-search" class="sr-only">{{ __('Search players') }}</label>
                        <input id="player-search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search players') }}" autocomplete="off" data-test="player-search"
                               class="h-11 w-full rounded-lg border border-edge bg-ground px-3.5 text-sm text-ink placeholder:text-ink-3 lg:max-w-[360px]">
                        <div role="radiogroup" aria-labelledby="op-h" class="flex flex-col">
                            <div class="hidden h-9 grid-cols-[minmax(0,1fr)_110px_70px_80px] items-center gap-3 border-b border-line px-3 text-xs text-ink-3 md:grid">
                                <span>{{ __('Player') }}</span><span class="text-right">{{ __('Daily Elo') }}</span><span class="text-right">{{ __('Games') }}</span><span>{{ __('Status') }}</span>
                            </div>
                            @forelse ($this->players as $player)
                                {{-- Groups (ChessChallenge.dc.html): the linked player first without a heading, then mutual opponents, then the rest. --}}
                                @php($group = $loop->first && $this->linkedId === $player->id && trim($search) === '' ? 'linked' : ($this->isMutual($player) ? 'mutual' : 'other'))
                                @if ($grouped && $group !== 'linked' && $group !== $lastGroup)
                                    <div wire:key="g-{{ $group }}" class="flex min-h-9 min-w-0 items-center gap-2 px-3 pt-2 text-[13px]" data-test="pick-group-{{ $group }}">
                                        <b class="whitespace-nowrap">{{ $group === 'mutual' ? __('Mutual opponents') : __('Other players') }}</b>
                                        <span class="rv-m min-w-0 truncate">{{ $group === 'mutual' ? __(':season, if both are Trusted', ['season' => $seasonName]) : __('casual only') }}</span>
                                    </div>
                                @endif
                                @php($lastGroup = $group)
                                <button type="button" role="radio" wire:key="p-{{ $player->id }}" x-on:click="$wire.pick({{ $player->id }})" aria-checked="{{ $opponent?->is($player) ? 'true' : 'false' }}" data-test="pick-player" data-group="{{ $group }}"
                                        @class(['grid min-h-12 cursor-pointer grid-cols-[minmax(0,1fr)_auto] items-center gap-3 rounded-md border bg-transparent px-3 py-1.5 text-left text-[13px] text-ink md:grid-cols-[minmax(0,1fr)_110px_70px_80px]',
                                            'border-btc bg-btc-press' => $opponent?->is($player), 'border-transparent hover:bg-row-hover' => ! $opponent?->is($player)])>
                                    <span class="flex min-w-0 items-center gap-2">
                                        <x-avatar :user="$player" :size="20" class="shrink-0 rounded-sm" />
                                        <span class="truncate">{{ $player->displayName() }}</span>
                                        <x-clan-tag :clan="$player->clanMember?->clan" size="sm" />
                                        @if ($player->is_member)<x-member-badge />@endif
                                        @if ($opponent?->is($player))<span class="rv-tag is-btc shrink-0" data-test="pick-chosen">{{ __('chosen') }}</span>@endif
                                        @if ($open = $this->openChallenges->get($player->id))
                                            <span class="shrink-0 rounded-sm bg-btc-press px-1.5 py-0.5 text-[11px] font-bold whitespace-nowrap text-btc-hi" data-test="open-challenge-badge">{{ $open->challenger_id === $me->id ? __('challenge sent') : __('challenges you') }}</span>
                                        @endif
                                    </span>
                                    <span class="text-right tabular-nums max-md:hidden" data-test="pick-rating">{{ $ratings[$player->id]['rating'] }}</span>
                                    <span class="text-right tabular-nums max-md:hidden">{{ $player->white_games_count + $player->black_games_count }}</span>
                                    <span class="text-xs whitespace-nowrap" :class="online.includes({{ $player->id }}) ? 'text-win' : 'text-ink-3'" x-text="online.includes({{ $player->id }}) ? @js(__('online')) : @js(__('offline'))"></span>
                                </button>
                            @empty
                                <p class="m-0 px-3 py-3 text-[13px] text-ink-2">{{ __('No player found.') }}</p>
                            @endforelse
                        </div>
                        @if (\App\Support\SeasonChain\Seasons::live() === null)
                            <p class="m-0 text-xs leading-normal text-ink-3">{{ __('Until Block 0 every game is casual: you can challenge anyone, no connection needed.') }}</p>
                        @endif
                        @error('to')<p class="m-0 text-[13px] text-loss" role="alert">{{ $message }}</p>@enderror
                        @endisland
                    </div>

                    @if ($opponent)
                        {{-- Time control: daily and the registry's live modes (R12: no "soon" card). --}}
                        <div class="flex flex-col gap-3">
                            <h2 id="tc-h" class="rv-h3">{{ __('Time control') }}</h2>
                            <div role="radiogroup" aria-labelledby="tc-h" class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                <button type="button" role="radio" wire:click="$set('mode', 'correspondence')" aria-checked="{{ $live ? 'false' : 'true' }}" data-test="challenge-daily"
                                        @class(['flex cursor-pointer flex-col gap-1 rounded-md bg-ground px-4 py-3 text-left text-ink', 'shadow-[inset_0_0_0_2px_#F7931A]' => ! $live, 'shadow-ring' => $live])>
                                    <b class="font-display text-lg whitespace-nowrap">1/day</b><b class="text-[13px] whitespace-nowrap">{{ __('Daily chess') }}</b><span class="text-xs leading-normal text-ink-2">{{ __('1 move per day, at your pace') }}</span>
                                </button>
                                @foreach (\App\Support\Chess\ChessModes::live() as $liveMode)
                                    <button type="button" role="radio" wire:key="tc-{{ $liveMode }}" wire:click="$set('mode', '{{ $liveMode }}')" aria-checked="{{ $mode === $liveMode ? 'true' : 'false' }}" data-test="challenge-live-{{ $liveMode }}"
                                            @class(['flex cursor-pointer flex-col gap-1 rounded-md bg-ground px-4 py-3 text-left text-ink', 'shadow-[inset_0_0_0_2px_#F7931A]' => $mode === $liveMode, 'shadow-ring' => $mode !== $liveMode])>
                                        <b class="font-display text-lg whitespace-nowrap">{{ \App\Support\Chess\ChessModes::clock($liveMode) }}</b><b class="text-[13px] whitespace-nowrap">{{ \App\Support\Chess\ChessModes::short($liveMode) }}</b><span class="text-xs leading-normal text-ink-2">{{ __('live while you are both online') }}</span>
                                    </button>
                                @endforeach
                            </div>
                        </div>

                        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                            <div class="flex flex-col gap-3">
                                <h2 id="col-h" class="rv-h3">{{ __('Your color') }}</h2>
                                @if ($live)
                                    {{-- A live invite draws the colours, as every invite from the lobby. --}}
                                    <p class="m-0 text-[13px] leading-normal text-ink-2" data-test="color-live">{{ __('Colours are drawn at random when the game starts.') }}</p>
                                @else
                                    <div role="radiogroup" aria-labelledby="col-h" class="grid grid-cols-3 gap-2">
                                        @foreach ($colorLabel as $value => $label)
                                            <button type="button" role="radio" wire:key="col-{{ $value }}" wire:click="$set('color', '{{ $value }}')" aria-checked="{{ $color === $value ? 'true' : 'false' }}" data-test="color-{{ $value }}"
                                                    @class(['h-11 cursor-pointer rounded-md border bg-ground px-2 text-[13px] whitespace-nowrap text-ink', 'border-btc' => $color === $value, 'border-line' => $color !== $value])>{{ $label }}</button>
                                        @endforeach
                                    </div>
                                @endif
                            </div>

                            {{-- Game type: the card's line says what the pair decides (rated for a pair that can); casual stays a choice here. --}}
                            <div class="flex flex-col gap-3" data-test="challenge-rated" data-rated-open="{{ $this->ratedOffered && ! $ownRefusal ? 'true' : 'false' }}">
                                <h2 id="gt-h" class="rv-h3">{{ __('Game type') }}</h2>
                                @if ($this->ratedOffered)
                                    <div role="radiogroup" aria-labelledby="gt-h" class="grid grid-cols-2 gap-2">
                                        <button type="button" role="radio" wire:click="$set('rated', true)" aria-checked="{{ $rated ? 'true' : 'false' }}" @disabled($ownRefusal) data-test="type-rated"
                                                @class(['h-11 cursor-pointer rounded-md border bg-ground px-2 text-[13px] whitespace-nowrap text-ink disabled:cursor-not-allowed disabled:opacity-50', 'border-btc' => $rated, 'border-line' => ! $rated])>{{ __(':season rated', ['season' => $seasonName]) }}</button>
                                        <button type="button" role="radio" wire:click="$set('rated', false)" aria-checked="{{ $rated ? 'false' : 'true' }}" data-test="type-casual"
                                                @class(['h-11 cursor-pointer rounded-md border bg-ground px-2 text-[13px] whitespace-nowrap text-ink', 'border-btc' => ! $rated, 'border-line' => $rated])>{{ __('Casual') }}</button>
                                    </div>
                                    <p class="m-0 text-xs leading-normal text-ink-2" data-test="rated-why">{{ $ratedRefusal !== null ? $ratedRefusal['message'] : __('You and :name can play rated: a win counts for the ladder and can mine a season block.', ['name' => $opponent->displayName()]) }}
                                        @if (! $ownRefusal && ($ratedRefusal['code'] ?? null) === \App\Support\SeasonChain\RatedTrustGate::NOT_CONNECTED)
                                            <a href="{{ route('settings.opponents') }}" class="text-ink underline underline-offset-2 hover:text-btc-hi" data-test="rated-why-opponents">{{ __('Your opponents') }}</a>
                                        @endif
                                    </p>
                                @else
                                    <p class="m-0 text-[13px] leading-normal text-ink-2" data-test="rated-closed">{{ __('Rated chess is not open yet. Rapid and blitz games are casual for now.') }}</p>
                                @endif
                            </div>
                        </div>

                        {{-- Message: a daily challenge carries one, a live invite does not. --}}
                        @unless ($live)
                            <div class="flex flex-col gap-3">
                                <span class="flex flex-wrap items-baseline justify-between gap-2"><h2 id="msg-h" class="rv-h3"><label for="challenge-message">{{ __('Message') }}</label></h2><span class="rv-m">{{ __('optional, up to 140 characters') }}</span></span>
                                <textarea id="challenge-message" wire:model.blur="message" maxlength="140" rows="2" data-test="challenge-message"
                                          class="w-full resize-none rounded-lg border border-edge bg-ground px-3.5 py-3 text-sm text-ink placeholder:text-ink-3"></textarea>
                                @error('message')<p class="m-0 text-[13px] text-loss" role="alert">{{ $message }}</p>@enderror
                            </div>
                        @endunless
                    @endif
                </div>
            </details>
        </section>

        <aside class="flex min-w-0 flex-col gap-4 lg:sticky lg:top-below-shell" data-test="challenge-aside">
            {{-- What applies (ChessChallenge.dc.html "Was gilt"): what the decided challenge puts at stake. --}}
            <section aria-labelledby="cc-applies-h" class="rv-card flex flex-col gap-2 p-4" data-test="challenge-applies">
                <h2 id="cc-applies-h" class="rv-h3">{{ __('What applies') }}</h2>
                <div class="flex flex-col">
                    @foreach ($opponent ? [
                        [__('At stake'), $ratedNow ? __('rated Elo and a season block') : __('nothing, casual')],
                        [__('Moves'), __('checked by the league server, one by one')],
                        [__('Record'), $ratedNow ? __('signed by the league, in the season chain') : __('stays with the league')],
                    ] : [
                        [$seasonName, __('only mutual Trusted players count')],
                        [__('Accept'), $live ? __(':minutes min after sending', ['minutes' => $inviteMinutes]) : __(':hours h after sending', ['hours' => $hours])],
                    ] as [$key, $value])
                        <div wire:key="applies-{{ $loop->index }}" class="flex min-h-10 items-center justify-between gap-3 border-b border-hairline py-1 text-[13px] last:border-b-0"><span class="shrink-0 text-ink-2">{{ $key }}</span><b class="min-w-0 text-right font-medium">{{ $value }}</b></div>
                    @endforeach
                </div>
                @if ($opponent && ! $openWithOpponent)
                    <span class="text-xs leading-normal text-ink-2">
                        @if ($live)
                            {{ __('The other player must be online and looking to play, and accepts in the chess lobby within :minutes min.', ['minutes' => $inviteMinutes]) }}
                        @else
                            {{ __(':name has :hours h to accept. You can withdraw the challenge while it is open.', ['name' => $opponent->displayName(), 'hours' => $hours]) }}
                        @endif
                    </span>
                @endif
            </section>

            {{-- R7: invite by link and the proof, one line at the end of the right column, loaded when opened. --}}
            <x-game.secondary :label="__('Invite by link, proof')">
                <div id="invite-by-link" data-test="invite-by-link">
                    <livewire:invite-link place="challenge" :compact="false" :color="$color" lazy :key="'challenge-invite-link'" />
                </div>
                <x-proof toggle="show" class="border-0 bg-proof-fill shadow-[inset_0_0_0_1px_var(--color-proof-ring)]" :rows="[
                    [__('Record'), $ratedNow ? __('a rated game is signed by the league and attested to the season chain') : __('a casual challenge stays with the league (no kind 2150)')],
                    [__('Moves'), __('checked by the league server, one by one, and not published')],
                    [__('From'), $me->shortNpub()],
                    [__('To'), $opponent ? $opponent->shortNpub().' ('.$opponent->displayName().')' : '–'],
                ]" />
            </x-game.secondary>
        </aside>
    </div>
</div>
