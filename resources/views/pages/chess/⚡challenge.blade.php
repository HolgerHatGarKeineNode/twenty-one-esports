<?php

use App\Models\ChessGame;
use App\Models\User;
use App\Support\Chess\ChessInvites;
use App\Support\Chess\ChessModes;
use App\Support\Chess\ChessRuleViolation;
use App\Support\Chess\DailyChallenges;
use App\Support\Chess\RatedChess;
use App\Support\Nostr\NostrKeys;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Challenge a player (ChessChallenge.dc.html): daily chess, or a live game
 * (rapid 10+5, blitz 5+3) with a player who is online and looking to play,
 * one card per mode of the registry; Bullet is "soon" as in the design. A
 * daily challenge goes through DailyChallenges, a live one is an invite of
 * the lobby's flow (ChessInvites), accepted there.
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
 * the page ($wire.pick from Alpine carries no island), since the summary on
 * the right names the opponent.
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

    public function mount(): void
    {
        $this->mode = in_array($this->mode, ChessModes::all(), true) ? $this->mode : ChessGame::CORRESPONDENCE;
        $this->preselectRated(asked: $this->rated);
    }

    public function pick(int $id): void
    {
        $this->to = (string) $id;
        $this->error = '';
        unset($this->opponent, $this->ratedRefusal);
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
            $this->error = match ($violation->reason) {
                'rated_unavailable', 'rated_pair', 'rated_limit', 'not_looking' => $violation->getMessage(),
                'invite_self' => __('You cannot challenge yourself.'),
                'already_playing' => __('You are in a live game. One live game at a time: finish it first.'),
                'casual_playing' => __('Finish your casual 1v1 first.'),
                'challenge_self' => __('You cannot challenge yourself.'),
                'challenge_open' => __('There is already an open challenge between the two of you.'),
                'cup_match_first' => __('Your cup match comes first.'),
                'opponent_in_cup' => $violation->getMessage(),
                // A locked chess team match reserves its players the same way (plan "Schach Rapid und Clan").
                'team_match_first' => __('Your clan match comes first.'),
                'opponent_in_team_match' => $violation->getMessage(),
                'challenge_limit' => __('You sent as many challenges as a day allows. Try again in :time.', [
                    'time' => now()->addSeconds(DailyChallenges::availableIn($this->user(), $opponent))->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE),
                ]),
                default => __('That did not work, please try again.'),
            };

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
     * @return Collection<int, User>
     */
    #[Computed]
    public function players(): Collection
    {
        $term = trim($this->search);

        return User::query()
            ->whereKeyNot($this->user()->id)
            ->when($term !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$term.'%')->orWhere('npub', 'like', $term.'%')))
            ->with('clanMember.clan')
            ->withCount(['whiteGames', 'blackGames'])
            ->when($this->openChallenges->isNotEmpty(), fn ($query) => $query->orderByRaw(
                'case when id in ('.implode(',', array_fill(0, $this->openChallenges->count(), '?')).') then 0 else 1 end',
                $this->openChallenges->keys()->all(),
            ))
            ->latest('updated_at')
            ->limit(8)
            ->get();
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
    $ratedNow = $rated && $this->ratedOffered;
    $modeLabel = $live ? \App\Support\Chess\ChessModes::label($mode) : __('Daily chess (1 move/day)');
    $inviteMinutes = max(1, intdiv((int) config('esports.chess.invite_seconds'), 60));
@endphp

<div class="flex grow flex-col gap-5 px-4 pb-8 lg:mx-auto lg:w-full lg:max-w-[1232px] lg:px-4 lg:pb-10" data-test="chess-challenge">
    <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
        <h1 class="m-0 font-display text-[28px] font-bold lg:text-[32px]">{{ __('Challenge') }}</h1>
        <span class="text-[13px] text-ink-2">{{ __('Daily chess, or a friend who is online') }}</span>
    </div>

    <div class="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_400px]">
        <div class="flex min-w-0 flex-col gap-5">
            {{-- Opponent --}}
            <section aria-labelledby="op-h" class="flex flex-col gap-3 rounded-lg bg-card px-4 py-5 lg:px-6" x-data="{ online: [] }" x-init="window.esportsPresence?.subscribe((members) => online = members.map((m) => m.id))">
                <span class="flex flex-wrap items-baseline justify-between gap-2"><h2 id="op-h" class="m-0 text-[15px] font-bold">{{ __('Opponent') }}</h2><span class="text-xs text-ink-2">{{ __('anyone, with or without a clan') }}</span></span>
                @island(name: 'players', always: true)
                @php($me = auth()->user())
                @php($opponent = $this->opponent)
                @php($ratings = \App\Support\Rating\Ratings::shownForUsers([...$this->players->pluck('id')->all(), $opponent?->id], 'chess', 'correspondence'))
                <label for="player-search" class="sr-only">{{ __('Search players') }}</label>
                <input id="player-search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search players') }}" autocomplete="off" data-test="player-search"
                       class="h-11 w-full rounded-lg border border-edge bg-ground px-3.5 text-sm text-ink placeholder:text-ink-3 lg:max-w-[360px]">
                <div role="radiogroup" aria-labelledby="op-h" class="flex flex-col">
                    <div class="hidden h-9 grid-cols-[minmax(0,1fr)_70px_120px_60px_90px] items-center gap-3 px-3 text-xs text-ink-2 md:grid">
                        <span>{{ __('Player') }}</span><span>{{ __('Daily') }}</span><span>{{ __('Tier') }}</span><span>{{ __('Games') }}</span><span>{{ __('Status') }}</span>
                    </div>
                    @forelse ($this->players as $player)
                        <button type="button" role="radio" wire:key="p-{{ $player->id }}" x-on:click="$wire.pick({{ $player->id }})" aria-checked="{{ $opponent?->is($player) ? 'true' : 'false' }}" data-test="pick-player"
                                @class(['grid min-h-12 cursor-pointer grid-cols-[minmax(0,1fr)_auto] items-center gap-3 rounded-md border bg-transparent px-3 py-1.5 text-left text-[13px] text-ink md:grid-cols-[minmax(0,1fr)_70px_120px_60px_90px]',
                                    'border-btc bg-btc-press' => $opponent?->is($player), 'border-transparent hover:bg-row-hover' => ! $opponent?->is($player)])>
                            <span class="flex min-w-0 items-center gap-2">
                                <x-avatar :user="$player" :size="20" class="rounded-sm" />
                                <span class="truncate">{{ $player->displayName() }}</span>
                                <x-clan-tag :clan="$player->clanMember?->clan" size="sm" />
                                @if ($player->is_member)<x-member-badge />@endif
                                @if ($open = $this->openChallenges->get($player->id))
                                    <span class="shrink-0 rounded-sm bg-btc-press px-1.5 py-0.5 text-[11px] font-bold text-btc-hi" data-test="open-challenge-badge">{{ $open->challenger_id === $me->id ? __('challenge sent') : __('challenges you') }}</span>
                                @endif
                            </span>
                            @php($daily = $ratings[$player->id])
                            <span class="max-md:hidden" data-test="pick-rating">{{ $daily['rating'] }}</span>
                            <span class="max-md:hidden">@if ($daily['tier'])<x-rank-badge :tier="\App\Support\Rating\Ratings::badge($daily['tier'])['tier']" :level="\App\Support\Rating\Ratings::badge($daily['tier'])['level']" size="sm" />@else<span class="text-xs text-ink-3">{{ $daily['provisional'] ? __('casual, provisional') : __('casual') }}</span>@endif</span>
                            <span class="max-md:hidden tabular-nums">{{ $player->white_games_count + $player->black_games_count }}</span>
                            <span class="text-xs" :class="online.includes({{ $player->id }}) ? 'text-win' : 'text-ink-3'" x-text="online.includes({{ $player->id }}) ? @js(__('online')) : @js(__('offline'))"></span>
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
            </section>

            {{-- Time control --}}
            <section aria-labelledby="tc-h" class="flex flex-col gap-3 rounded-lg bg-card px-4 py-5 lg:px-6">
                <h2 id="tc-h" class="m-0 text-[15px] font-bold">{{ __('Time control') }}</h2>
                <div role="radiogroup" aria-labelledby="tc-h" class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <button type="button" role="radio" wire:click="$set('mode', 'correspondence')" aria-checked="{{ $live ? 'false' : 'true' }}" data-test="challenge-daily"
                            @class(['flex cursor-pointer flex-col gap-1.5 rounded-lg bg-ground px-4 py-3.5 text-left text-ink', 'shadow-[inset_0_0_0_2px_#F7931A]' => ! $live, 'shadow-ring' => $live])>
                        <b class="font-display text-xl">1/day</b><span class="text-[13px]">{{ __('Daily chess') }}</span><span class="text-xs leading-normal text-ink-2">{{ __('1 move per day, at your pace') }}</span>
                    </button>
                    {{-- A live game (plan "mining wizard", P4): an invite of the lobby's flow to a player who is online and looking to play. --}}
                    @foreach (\App\Support\Chess\ChessModes::live() as $liveMode)
                        <button type="button" role="radio" wire:key="tc-{{ $liveMode }}" wire:click="$set('mode', '{{ $liveMode }}')" aria-checked="{{ $mode === $liveMode ? 'true' : 'false' }}" data-test="challenge-live-{{ $liveMode }}"
                                @class(['flex cursor-pointer flex-col gap-1.5 rounded-lg bg-ground px-4 py-3.5 text-left text-ink', 'shadow-[inset_0_0_0_2px_#F7931A]' => $mode === $liveMode, 'shadow-ring' => $mode !== $liveMode])>
                            <span class="flex items-baseline justify-between"><b class="font-display text-xl">{{ \App\Support\Chess\ChessModes::clock($liveMode) }}</b><span class="text-[11px] text-ink-2">{{ __('live') }}</span></span><span class="text-[13px]">{{ \App\Support\Chess\ChessModes::short($liveMode) }}</span><span class="text-xs leading-normal text-ink-2">{{ __('with a player online now') }}</span>
                        </button>
                    @endforeach
                    @foreach ([['1+0', __('Bullet'), __('1 minute, no increment')]] as [$tc, $name, $text])
                        <span role="radio" aria-checked="false" aria-disabled="true" class="flex flex-col gap-1.5 rounded-lg bg-ground px-4 py-3.5 text-ink-3 shadow-ring">
                            <span class="flex items-baseline justify-between"><b class="font-display text-xl">{{ $tc }}</b><span class="text-[11px]">{{ __('soon') }}</span></span><span class="text-[13px]">{{ $name }}</span><span class="text-xs leading-normal">{{ $text }}</span>
                        </span>
                    @endforeach
                </div>
            </section>

            {{-- Colour and game type --}}
            <section class="grid grid-cols-1 gap-5 rounded-lg bg-card px-4 py-5 lg:grid-cols-2 lg:px-6">
                <div class="flex flex-col gap-3">
                    <h2 id="col-h" class="m-0 text-[15px] font-bold">{{ __('Your color') }}</h2>
                    @if ($live)
                        {{-- A live invite draws the colours, as every invite from the lobby. --}}
                        <p class="m-0 text-[13px] leading-normal text-ink-2" data-test="color-live">{{ __('Colours are drawn at random when the game starts.') }}</p>
                    @else
                        <div role="radiogroup" aria-labelledby="col-h" class="grid grid-cols-3 gap-2">
                            @foreach ($colorLabel as $value => $label)
                                <button type="button" role="radio" wire:click="$set('color', '{{ $value }}')" aria-checked="{{ $color === $value ? 'true' : 'false' }}" data-test="color-{{ $value }}"
                                        @class(['h-12 cursor-pointer rounded-md border bg-ground text-[13px] text-ink', 'border-btc' => $color === $value, 'border-line' => $color !== $value])>{{ $label }}</button>
                            @endforeach
                        </div>
                    @endif
                </div>
                <div class="flex flex-col gap-3" data-test="challenge-rated" data-rated-open="{{ $this->ratedOffered && ! $ownRefusal ? 'true' : 'false' }}">
                    <h2 id="gt-h" class="m-0 text-[15px] font-bold">{{ __('Game type') }}</h2>
                    @if ($this->ratedOffered)
                        {{-- Plan "mining wizard", P4: rated as the rated queue, disabled with the reason while it is closed for this player in this mode. --}}
                        <div role="radiogroup" aria-labelledby="gt-h" class="grid grid-cols-2 gap-2">
                            <button type="button" role="radio" wire:click="$set('rated', false)" aria-checked="{{ $rated ? 'false' : 'true' }}" data-test="type-casual"
                                    @class(['h-11 cursor-pointer rounded-md border bg-ground text-[13px] text-ink', 'border-btc' => ! $rated, 'border-line' => $rated])>{{ __('Casual') }}</button>
                            <button type="button" role="radio" wire:click="$set('rated', true)" aria-checked="{{ $rated ? 'true' : 'false' }}" @disabled($ownRefusal) data-test="type-rated"
                                    @class(['h-11 cursor-pointer rounded-md border bg-ground text-[13px] text-ink whitespace-nowrap disabled:cursor-not-allowed disabled:opacity-50', 'border-btc' => $rated, 'border-line' => ! $rated])>{{ __(':season (rated)', ['season' => $seasonName]) }}</button>
                        </div>
                        <p class="m-0 text-xs leading-normal text-ink-2" data-test="rated-why">{{ match (true) {
                            $ratedRefusal !== null => $ratedRefusal['message'],
                            $opponent !== null => __('You and :name can play rated: a win counts for the ladder and can mine a season block.', ['name' => $opponent->displayName()]),
                            default => __('Rated needs a Trusted player you list each other with. A win can mine a season block.'),
                        } }}
                            @if (! $ownRefusal && ($opponent === null || ($ratedRefusal['code'] ?? null) === \App\Support\SeasonChain\RatedTrustGate::NOT_CONNECTED))
                                <a href="{{ route('settings.opponents') }}" class="text-ink underline underline-offset-2 hover:text-btc-hi" data-test="rated-why-opponents">{{ __('Your opponents') }}</a>
                            @endif
                        </p>
                        @if ($rated && $opponent && $ratedRefusal !== null && ! $ownRefusal)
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
                    @else
                        <p class="m-0 text-[13px] leading-normal text-ink-2" data-test="rated-closed">{{ __('Rated chess is not open yet. Rapid and blitz games are casual for now.') }}</p>
                    @endif
                    @unless ($ratedNow)
                        <p class="m-0 text-xs leading-normal text-ink-2">{{ __('A casual game moves only the casual Elo: no rank, Block Height or Clan Hashrate.') }}</p>
                    @endunless
                </div>
            </section>

            {{-- Message: a daily challenge carries one, a live invite does not. --}}
            @unless ($live)
            <section aria-labelledby="msg-h" class="flex flex-col gap-3 rounded-lg bg-card px-4 py-5 lg:px-6">
                <span class="flex flex-wrap items-baseline justify-between gap-2"><h2 id="msg-h" class="m-0 text-[15px] font-bold"><label for="challenge-message">{{ __('Message') }}</label></h2><span class="text-xs text-ink-2">{{ __('optional, up to 140 characters') }}</span></span>
                <textarea id="challenge-message" wire:model="message" maxlength="140" rows="2" data-test="challenge-message"
                          class="w-full resize-none rounded-lg border border-edge bg-ground px-3.5 py-3 text-sm text-ink placeholder:text-ink-3"></textarea>
                @error('message')<p class="m-0 text-[13px] text-loss" role="alert">{{ $message }}</p>@enderror
            </section>
            @endunless

            {{-- Invite by link (P6b): the shared module, open, with the colour picked above --}}
            <div id="invite-by-link" data-test="invite-by-link">
                <livewire:invite-link place="challenge" :compact="false" :color="$color" />
            </div>
        </div>

        {{-- Summary --}}
        <aside class="flex flex-col gap-4 self-start rounded-lg bg-card px-4 py-5 lg:sticky lg:top-below-shell lg:px-6" data-test="challenge-summary">
            @if ($opponent)
                <span class="flex items-start gap-3">
                    <x-avatar :user="$opponent" :size="40" class="rounded-md" />
                    <span class="flex min-w-0 flex-col gap-1">
                        <span class="flex flex-wrap items-center gap-2"><b class="truncate text-[15px]">{{ $opponent->displayName() }}</b>@if ($opponent->is_member)<x-member-badge />@endif</span>
                        <span class="flex flex-wrap items-center gap-x-1 text-xs text-btc-hi"><x-rating :rating="$ratings[$opponent->id]" :label="__('Daily')" />@if ($opponent->clanMember?->clan) · {{ $opponent->clanMember->clan->name }}@endif</span>
                    </span>
                </span>
            @else
                <span class="text-[13px] text-ink-2">{{ __('Pick an opponent on the left.') }}</span>
            @endif

            <div class="flex flex-col">
                @foreach ([
                    [__('Time control'), $modeLabel],
                    [__('Color'), $live ? __('Random') : ($colorLabel[$color] ?? $color)],
                    [__('Game type'), $ratedNow ? __(':season (rated)', ['season' => $seasonName]) : __('Casual')],
                    [__('Open until'), $live ? __(':minutes min after sending', ['minutes' => $inviteMinutes]) : __(':hours h after sending', ['hours' => $hours])],
                    [__('At stake'), $ratedNow ? __('rated Elo and a season block') : __('nothing, casual')],
                ] as [$key, $value])
                    <div class="flex h-10 items-center justify-between gap-3 border-b border-hairline text-[13px]"><span class="text-ink-2">{{ $key }}</span><span class="text-right">{{ $value }}</span></div>
                @endforeach
            </div>

            @php($openWithOpponent = $opponent && ! $live ? $this->openChallenges->get($opponent->id) : null)
            @if ($openWithOpponent)
                <div class="flex flex-col gap-2 rounded-md bg-btc-press px-4 py-3 text-[13px] leading-normal" data-test="open-challenge-notice">
                    <b class="text-btc-hi">{{ $openWithOpponent->challenger_id === $me->id ? __('You already challenged :name.', ['name' => $opponent->displayName()]) : __(':name already challenged you.', ['name' => $opponent->displayName()]) }}</b>
                    <span class="text-ink-2">{{ __('Open until :time.', ['time' => $openWithOpponent->expires_at->timezone(config('esports.preseason.display_timezone'))->isoFormat('lll')]) }}</span>
                </div>
                <a href="{{ route('me.correspondence') }}" data-test="open-challenge-link"
                   class="btn-p inline-flex h-[52px] items-center justify-center gap-2.5 rounded-md bg-btc px-5 text-[15px] font-bold text-on-btc hover:text-on-btc">
                    <x-icon name="shield-check" :size="18" />{{ $openWithOpponent->challenger_id === $me->id ? __('View or withdraw challenge') : __('Accept or decline challenge') }}
                </a>
            @else
                <button type="button" wire:click="send" @disabled(! $opponent) data-test="send-challenge"
                        class="btn-p inline-flex h-[52px] cursor-pointer items-center justify-center gap-2.5 rounded-md bg-btc px-5 text-[15px] font-bold text-on-btc disabled:cursor-not-allowed disabled:opacity-50">
                    <x-icon name="shield-check" :size="18" />{{ __('Send challenge') }}
                </button>
            @endif
            @if ($error)<p class="m-0 text-[13px] text-loss" role="alert">{{ $error }}</p>@endif
            @unless ($openWithOpponent)
            <span class="text-xs leading-normal text-ink-2">
                @if ($live)
                    {{ __('The other player must be online and looking to play, and accepts in the chess lobby within :minutes min.', ['minutes' => $inviteMinutes]) }}
                @else
                {{ $opponent ? __(':name has :hours h to accept. You can withdraw the challenge while it is open.', ['name' => $opponent->displayName(), 'hours' => $hours]) : __('The other player has :hours h to accept.', ['hours' => $hours]) }}
                @endif
            </span>
            @endunless
            <x-proof toggle="show" class="border-0 bg-proof-fill shadow-[inset_0_0_0_1px_var(--color-proof-ring)]" :rows="[
                [__('Record'), $ratedNow ? __('a rated game is signed by the league and attested to the season chain') : __('a casual challenge stays with the league (no kind 2150)')],
                [__('Moves'), __('checked by the league server, one by one, and not published')],
                [__('From'), $me->shortNpub()],
                [__('To'), $opponent ? $opponent->shortNpub().' ('.$opponent->displayName().')' : '–'],
            ]" />
        </aside>
    </div>
</div>
