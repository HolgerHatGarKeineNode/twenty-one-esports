<?php

use App\Enums\BoardGameStatus;
use App\Games\GameRegistry;
use App\Models\BoardChallenge;
use App\Models\BoardGame;
use App\Models\Rating;
use App\Models\User;
use App\Support\Board\BoardChallenges;
use App\Support\Board\BoardRuleViolation;
use App\Support\Board\RatedBoard;
use App\Support\GameNames;
use App\Support\Nostr\NostrKeys;
use App\Support\PageMeta;
use App\Support\Rating\Ratings;
use App\Support\SeasonChain\RatedTrustGate;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

/*
 * Correspondence games of one board game (plan "Mühle und Dame", P8): nine
 * men's morris or checkers, one move a day, as daily chess. One page for
 * everything around them, next to the board game's lobby: the challenges
 * received (answer), the player's correspondence games of this board game
 * (theirs to move first, soonest deadline first), the challenges sent
 * (withdraw), and the form to challenge a player.
 *
 * Rated preselected when the picked pair can play rated now, casual
 * otherwise, the reason under the choice (plan "Season vs. Casual", P3),
 * and "Your path to Season 1" under it. While the rated queue of the board games is offered
 * (RatedBoard::offered()) the form offers "Rated", disabled with the reason
 * while rated play is closed for this player; with an opponent picked who
 * does not list each other with them, the P57 notice says so and puts the
 * fix ("Add as opponent") next to it (BoardChallenges::ratedRefusal()).
 *
 * `?to=` picks the opponent: a user id (the list's pick) or an npub (the
 * challenge of "Your follows here" in the lobby, plan
 * brettspiel-chat-und-follows, P2). It only fills in the form, nothing is
 * sent before "Challenge <name>". An npub that is none, the player's own,
 * one without an account, or a player with an open challenge between the
 * two is said in the form (toProblem). The player a link names heads the
 * list from the first load on and keeps that place, so a tap never moves
 * the list under the finger. A guest's "Log in" comes back here, set on
 * that click, never on a mere visit.
 *
 * "Bestätigungskarte" (BoardCorrespondence.dc.html, owner decision
 * 2026-12-06): with an opponent picked the challenge is a confirmation card
 * in the main column, the decided state in one line and the page's one
 * orange button; colour, game type and message fold under "Change", the
 * pick list under "Pick another opponent" inside it. Then no Season strip
 * and no band button, and the band is the title and one rules line, on a
 * phone for screen readers only. Incoming challenges stay on top (accept
 * outlined), the games and the challenges sent below the card.
 *
 * The route exists only while `esports.board_games.enabled` is on
 * (routes/board.php); a board game whose own switch is off is a 404.
 */
new #[Layout('layouts::app')] class extends Component {
    #[Locked]
    public string $slug;

    #[Url(as: 'q')]
    public string $search = '';

    /** The chosen opponent: a user id, or an npub from a link (`?to=npub1…`). */
    #[Url(as: 'to')]
    public string $to = '';

    public string $color = 'random';

    /** In a game with variants (Blockli Go's block breaker): one of them or `random`; empty for every other game. */
    public string $variant = '';

    public bool $rated = false;

    public string $message = '';

    public string $error = '';

    public string $status = '';

    /** The player `?to=` named on the first load, first in the list for as long as the page lives; null without one. */
    #[Locked]
    public ?int $linkedId = null;

    public function mount(string $board): void
    {
        // A board game without the correspondence mode (a test fixture) has no such page.
        abort_unless(app(GameRegistry::class)->isBoard($board) && app(GameRegistry::class)->mode($board, BoardGame::CORRESPONDENCE) !== null, 404);

        $this->slug = $board;
        // The game's default (`random` unless the config names a variant) is preselected; the challenge may change it.
        $this->variant = (string) app(GameRegistry::class)->find($board)?->defaultVariant();
        $this->linkedId = $this->opponent?->id;
        $this->preselectRated();
    }

    /**
     * Rated when the picked pair can play rated now, casual otherwise (plan
     * "Season vs. Casual", P3); the reason stays on screen under the choice.
     */
    private function preselectRated(): void
    {
        $this->rated = $this->opponent !== null && $this->ratedOffered && $this->ratedRefusal === null;
    }

    /**
     * "Log in to play": the login lands on this page again, with the picked
     * opponent (NostrLoginController pulls `url.intended`). Set on this
     * click only: a guest who merely looked at the page and logs in
     * elsewhere later is not brought back here.
     */
    public function logIn(): void
    {
        if (auth()->guest()) {
            session()->put('url.intended', route('board.correspondence', array_filter(['board' => $this->slug, 'to' => trim($this->to)])));
        }

        $this->redirectRoute('login');
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $name = GameNames::game($this->slug);
        $title = __(':game correspondence', ['game' => $name]);
        $view->title($title);
        app(PageMeta::class)->describe($title, __('Play :game by correspondence against Bitcoiners: one move a day, a reminder before your deadline. Challenge a player; the server checks every move.', ['game' => $name]))
            ->card(fn () => \App\Support\Cards\PageCard::page('board-daily.'.$this->slug));
    }

    /** Another game of this game's group (Go: another board size): its page, with the opponent picked here. */
    public function member(string $slug): void
    {
        if ($slug === $this->slug || ! in_array($slug, BoardChallenges::members($this->slug), true)) {
            return;
        }

        $this->redirectRoute('board.correspondence', array_filter(['board' => $slug, 'to' => trim($this->to)]));
    }

    public function pick(int $id): void
    {
        $this->to = (string) $id;
        $this->error = '';
        unset($this->named, $this->opponent, $this->openWithOpponent, $this->toProblem, $this->players, $this->ratedRefusal);
        $this->preselectRated();
    }

    public function send(): void
    {
        $this->validate([
            'color' => ['required', 'in:'.implode(',', BoardChallenges::COLORS)],
            'variant' => $this->variants === [] ? ['nullable'] : ['required', 'in:'.implode(',', array_keys($this->variants))],
            'message' => ['nullable', 'string', 'max:140'],
        ]);

        $opponent = $this->opponent;

        if ($opponent === null || $this->openWithOpponent) {
            $this->error = $opponent === null ? __('Pick an opponent first.') : __('There is already an open challenge between the two of you.');

            return;
        }

        $this->attempt(function (User $user) use ($opponent): void {
            $challenge = app(BoardChallenges::class)->challenge($user, $opponent, $this->slug, $this->color, $this->rated, $this->message, $this->variant === '' ? null : $this->variant);
            $this->status = __('Challenge sent to :name. They have :hours h to accept.', ['name' => $challenge->challenged->displayName(), 'hours' => (int) config('esports.board_games.correspondence.challenge_hours')]);
            $this->reset('to', 'message', 'rated');
            unset($this->named, $this->opponent, $this->openWithOpponent, $this->toProblem, $this->players);
        });
    }

    /**
     * The variants a challenge chooses from, `random` first, with their labels; none for a game without variants.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function variants(): array
    {
        $variants = app(GameRegistry::class)->find($this->slug)?->variants() ?? [];

        return $variants === [] ? [] : [\App\Games\BoardGame::RANDOM_VARIANT => __('Random'), ...array_map(fn (string $label): string => __($label), $variants)];
    }

    public function accept(int $id): void
    {
        $this->attempt(fn (User $user) => $this->redirectRoute('board.show', ['boardGame' => app(BoardChallenges::class)->accept(BoardChallenge::query()->findOrFail($id), $user)]));
    }

    public function decline(int $id): void
    {
        $this->attempt(fn (User $user) => app(BoardChallenges::class)->close(BoardChallenge::query()->findOrFail($id), $user));
    }

    /** P57: an add from the "you do not list each other" notice; the refusal it answered may be gone. */
    #[On('opponent-list-changed')]
    public function opponentListChanged(): void
    {
        unset($this->ratedRefusal);
        $this->preselectRated();
    }

    /** Whether the page offers rated challenges at all (the rated queue switch, P6). */
    #[Computed]
    public function ratedOffered(): bool
    {
        return RatedBoard::offered();
    }

    /**
     * Why this player cannot send the picked opponent a rated challenge now,
     * or null (BoardChallenges::ratedRefusal()).
     *
     * @return array{reason: string, message: string}|null
     */
    #[Computed]
    public function ratedRefusal(): ?array
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return ['reason' => 'rated_unavailable', 'message' => __('Log in to play rated games.')];
        }

        $own = app(RatedBoard::class)->refusal($user, $this->slug, BoardGame::CORRESPONDENCE);

        if ($own !== null || $this->opponent === null) {
            return $own === null ? null : ['reason' => 'rated_unavailable', 'message' => $own];
        }

        return app(BoardChallenges::class)->ratedRefusal($user, $this->opponent, $this->slug);
    }

    /**
     * The players to pick from; with no search the player a link named
     * first (linkedId, fixed on the first load), so a picked link shows as
     * picked and a later tap never reorders the list.
     *
     * @return Collection<int, User>
     */
    #[Computed]
    public function players(): Collection
    {
        $term = trim($this->search);
        $first = $term === '' && $this->linkedId !== null ? User::query()->find($this->linkedId) : null;

        $found = User::query()
            ->when(auth()->id() !== null, fn ($query) => $query->whereKeyNot(auth()->id()))
            ->when($first !== null, fn ($query) => $query->whereKeyNot($first->id))
            ->when($term !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$term.'%')->orWhere('npub', 'like', $term.'%')))
            ->latest('updated_at')
            ->limit($first !== null ? 7 : 8)
            ->get();

        return $first !== null ? $found->prepend($first)->values() : $found;
    }

    /** The account `to` names (a user id or an npub), never the player's own. */
    #[Computed]
    public function opponent(): ?User
    {
        $named = $this->named;

        return $named !== null && $named->id !== auth()->id() ? $named : null;
    }

    /** Whoever `to` names, the player included: by user id or by npub, or null. */
    #[Computed]
    public function named(): ?User
    {
        $to = trim($this->to);

        if (ctype_digit($to)) {
            return User::query()->find((int) $to);
        }

        $hex = $to === '' ? null : NostrKeys::toHex($to);

        return $hex === null ? null : User::query()->where('pubkey', $hex)->first();
    }

    /**
     * Why the opponent `to` names cannot be challenged from this form, or
     * null: said in the form, before anything is sent.
     */
    #[Computed]
    public function toProblem(): ?string
    {
        $to = trim($this->to);

        return match (true) {
            $to === '' || auth()->guest() => null,
            ! ctype_digit($to) && NostrKeys::toHex($to) === null => __('That is not an npub. Pick your opponent from the list.'),
            $this->named === null => ctype_digit($to) ? __('No player found.') : __('Nobody in the league has that key. Pick your opponent from the list.'),
            $this->named?->id === auth()->id() => __('You cannot challenge yourself.'),
            $this->openWithOpponent => __('There is already an open challenge between the two of you.'),
            default => null,
        };
    }

    /** Whether a challenge between this player and the picked opponent is open already (the rule BoardChallenges enforces). */
    #[Computed]
    public function openWithOpponent(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $this->opponent !== null && app(BoardChallenges::class)->openBetween($user, $this->opponent, $this->slug);
    }

    /**
     * @return Collection<int, BoardChallenge>
     */
    #[Computed]
    public function incoming(): Collection
    {
        $user = auth()->user();

        return $user instanceof User ? app(BoardChallenges::class)->incoming($user, $this->slug) : collect();
    }

    /**
     * @return Collection<int, BoardChallenge>
     */
    #[Computed]
    public function outgoing(): Collection
    {
        $user = auth()->user();

        return $user instanceof User ? app(BoardChallenges::class)->outgoing($user, $this->slug) : collect();
    }

    /**
     * The player's running correspondence games of this board game: those
     * waiting for their move first, then by deadline.
     *
     * @return Collection<int, BoardGame>
     */
    #[Computed]
    public function games(): Collection
    {
        $user = auth()->user();

        if (! $user instanceof User) {
            return collect();
        }

        return BoardGame::query()->correspondence()->where('game', $this->slug)->where('status', BoardGameStatus::Active)->playedBy($user)
            ->with(['white', 'black'])->orderBy('deadline_ms')->get()
            ->sortBy(fn (BoardGame $game): int => $game->turn === $game->colorOf($user) ? 0 : 1)->values();
    }

    /** The running correspondence games of this board game between this player and the picked opponent (the card's line). */
    #[Computed]
    public function runningWithOpponent(): int
    {
        $user = auth()->user();
        $opponent = $this->opponent;

        if (! $user instanceof User || $opponent === null) {
            return 0;
        }

        return BoardGame::query()->correspondence()->where('game', $this->slug)->where('status', BoardGameStatus::Active)->playedBy($user)->playedBy($opponent)->count();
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
        $this->status = '';

        try {
            $action($user);
        } catch (BoardRuleViolation $violation) {
            $this->error = $violation->challengeMessage($user, $this->opponent);
        }

        unset($this->incoming, $this->outgoing, $this->games, $this->ratedRefusal, $this->openWithOpponent, $this->toProblem);
    }
}; ?>

@php
    $me = auth()->user();
    $name = GameNames::game($slug);
    $opponent = $this->opponent;
    $hours = (int) config('esports.board_games.correspondence.challenge_hours');
    $colorLabel = ['random' => __('Random'), 'white' => GameNames::sides($slug)['w'], 'black' => GameNames::sides($slug)['b']];
    // Blockli Go's block breaker (VariantGame): random, with or without; [] for every other game.
    $variants = $this->variants;
    $nowMs = (int) now()->getTimestampMs();
    $rating = $me ? Ratings::forUser($me->id, $slug, BoardGame::CORRESPONDENCE, Rating::CASUAL) : null;
    $ratedRefusal = $this->ratedOffered ? $this->ratedRefusal : null;
    $ownRefusal = $ratedRefusal !== null && $ratedRefusal['reason'] === 'rated_unavailable';
    $members = BoardChallenges::members($slug);
    // The season path card (x-season.path) in the right column (plan P4), read once: while it lists the steps, the line under the
    // choice would repeat them (design-lead review, finding 3).
    $seasonPath = $me instanceof \App\Models\User ? app(\App\Support\SeasonChain\SeasonPath::class)->for($me, $slug, BoardGame::CORRESPONDENCE, $opponent) : null;
    $pathShowsSteps = ($seasonPath['state'] ?? null) === 'steps';
    $seasonName = ($liveSeason = \App\Support\Series\Ladders::season()) === null ? __('Season') : \App\Support\Badges\BadgeCopy::season($liveSeason);
    // BoardCorrespondence.dc.html: with an opponent picked the page is confirm-and-send.
    $confirm = $me !== null && $opponent !== null;
    $ratedNow = $rated && $this->ratedOffered;
    $sendOff = ! $opponent || $this->openWithOpponent;
    // The pair passes the rated check only when both are Trusted and list each other.
    $pairTag = $confirm && $this->ratedOffered && $ratedRefusal === null ? __('Trusted, mutual') : null;
    $liveDefinition = app(GameRegistry::class)->find($slug);
@endphp

<div class="flex grow flex-col gap-5 px-4 pb-8 lg:mx-auto lg:w-full lg:max-w-[1232px] lg:px-4 lg:pb-10" data-test="board-correspondence">
    @if ($confirm)
        {{-- BoardCorrespondence.dc.html with an opponent: the band is the title and one rules line, no key art, no button; on a phone for screen readers only. --}}
        <section class="flex min-w-0 items-center gap-4 rounded-[4px] border-l-4 border-btc px-4 py-3 max-lg:sr-only" style="background: linear-gradient(90deg, var(--color-feature), var(--color-ground) 70%)" data-test="correspondence-band" data-compact="true">
            <h1 class="m-0 shrink-0 font-display text-[22px] font-bold whitespace-nowrap">{{ __(':game correspondence', ['game' => $name]) }}</h1>
            <span class="min-w-0 grow truncate text-[13px] text-ink-2" title="{{ __('One move a day: each move has 24 hours, a reminder comes before your deadline, and a missed deadline loses the game. The server checks every move.') }}">{{ __('One move a day: each move has 24 hours, a reminder comes before your deadline, and a missed deadline loses the game. The server checks every move.') }}</span>
            <a href="{{ route('rules') }}#{{ $slug }}" class="rv-lk shrink-0 text-[13px] whitespace-nowrap">{{ __('Rules of :game', ['game' => $name]) }}</a>
        </section>
    @else
        {{-- BoardCorrespondence.dc.html (T1/T14, plan "Refactor und Design-Revamp", P5): the game's band with its cover, the rule in one line and the one action. --}}
        <section class="flex flex-col gap-4 rounded-[4px] border-l-4 border-btc p-4 sm:flex-row sm:items-center sm:gap-6" style="background: linear-gradient(90deg, var(--color-feature), var(--color-ground) 70%)" data-test="correspondence-band">
            <x-game-cover :game="$slug" size="thumb" class="w-full shrink-0 rounded-[4px] sm:w-[240px]" />
            <div class="flex min-w-0 grow flex-col gap-2">
            <div class="flex flex-wrap items-baseline gap-x-4 gap-y-1">
                <h1 class="m-0 min-w-0 font-display text-[clamp(20px,7vw,28px)] font-bold break-words lg:text-[34px]">{{ __(':game correspondence', ['game' => $name]) }}</h1>
                <a href="{{ route('board.lobby', $slug) }}" class="rv-lk text-[13px]" data-test="correspondence-lobby-link">{{ __('Lobby') }}</a>
            </div>
            <p class="m-0 max-w-[70ch] text-[13px] leading-normal text-ink-2">{{ __('One move a day: each move has 24 hours, a reminder comes before your deadline, and a missed deadline loses the game. The server checks every move.') }}</p>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-[13px]">
                @if ($rating)
                    <x-rating :rating="$rating" class="text-ink-2" data-test="correspondence-rating" />
                @endif
                <a href="{{ route('rules') }}#{{ $slug }}" class="text-ink underline decoration-edge underline-offset-4 hover:decoration-btc">{{ __('Rules of :game', ['game' => $name]) }}</a>
                <a href="{{ route('ladder.show', [$slug, 'correspondence']) }}" class="text-ink underline decoration-edge underline-offset-4 hover:decoration-btc" data-test="correspondence-ladder">{{ __('Ladder') }}</a>
            </div>
            </div>
            @auth
                <a href="#corr-new-h" class="rv-b h-[52px] shrink-0 px-6" data-test="correspondence-cta">{{ __('Challenge a player') }}</a>
            @endauth
        </section>

        {{-- Plan "Season 1 matchmaking wizard", P5: rated correspondence mines; the wizard picks the opponent. --}}
        <x-season.mine-cta variant="strip" :game="$slug" :mode="\App\Models\BoardGame::CORRESPONDENCE" />
    @endif

    @if ($error)
        <p role="alert" class="m-0 rounded-lg bg-loss-tint px-4 py-3 text-[13px] text-loss" data-test="correspondence-error">{{ $error }}</p>
    @endif
    @if ($status)
        <p role="status" class="m-0 rounded-lg bg-card px-4 py-3 text-[13px] text-win shadow-ring" data-test="correspondence-status">{{ $status }}</p>
    @endif

    @guest
        <section class="flex flex-col gap-3 rounded-lg bg-card px-4 py-5 lg:px-6">
            <p class="m-0 text-[13px] text-ink-2">{{ __('Log in to challenge a player and play your correspondence games.') }}</p>
            <div><x-button wire:click="logIn" data-test="correspondence-login">{{ __('Log in to play') }}</x-button></div>
        </section>
    @else
        <div class="grid grid-cols-1 gap-5 lg:grid-cols-[minmax(0,1fr)_400px] lg:items-start">
            <div class="flex min-w-0 flex-col gap-5">
                {{-- Challenges received: answer them first; accept outlined, so the page keeps one filled button. --}}
                @if ($this->incoming->isNotEmpty())
                    <section aria-labelledby="corr-in-h" class="rv-card flex flex-col gap-2 p-4" data-test="incoming-challenges">
                        <h2 id="corr-in-h" class="rv-h3">{{ __('To you') }}</h2>
                        @foreach ($this->incoming as $challenge)
                            <div wire:key="in-{{ $challenge->id }}" class="flex flex-col gap-3 py-1 sm:flex-row sm:items-center" data-test="incoming-challenge">
                                <span class="flex min-w-0 grow items-center gap-3">
                                    <x-player-link :user="$challenge->challenger" class="shrink-0"><x-avatar :user="$challenge->challenger" :size="40" class="rounded-md" /></x-player-link>
                                    <span class="flex min-w-0 flex-col gap-0.5">
                                        <b class="truncate text-[14px]">{{ __(':name challenges you', ['name' => $challenge->challenger->displayName()]) }}</b>
                                        <span class="rv-m">{{ __(':kind · you play :color · 1 move a day', ['kind' => $challenge->rated ? __(':season rated', ['season' => $seasonName]) : __('Casual'), 'color' => match ($challenge->color) { 'white' => GameNames::sides($slug)['b'], 'black' => GameNames::sides($slug)['w'], default => __('a random colour') }]) }}</span>
                                        @if ($challenge->variant !== null && $variants !== [])<span class="rv-m" data-test="challenge-variant">{{ $variants[$challenge->variant] ?? $challenge->variant }}</span>@endif
                                        @if ($challenge->message)<span class="text-xs text-ink [overflow-wrap:anywhere]">“{{ $challenge->message }}”</span>@endif
                                    </span>
                                </span>
                                <span class="grid shrink-0 grid-cols-2 gap-2 sm:flex">
                                    <button type="button" wire:click="decline({{ $challenge->id }})" class="rv-b2" data-test="decline-challenge">{{ __('Decline') }}</button>
                                    <button type="button" wire:click="accept({{ $challenge->id }})" class="rv-b2" data-test="accept-challenge"><x-icon name="shield-check" :size="16" class="shrink-0" />{{ __('Accept') }}</button>
                                </span>
                            </div>
                        @endforeach
                    </section>
                @endif

                {{-- The challenge: with an opponent the confirmation card, without one the form to pick one. --}}
                <section @if ($confirm) aria-labelledby="corr-to-h" @else aria-labelledby="corr-new-h" @endif class="rv-card flex min-w-0 flex-col gap-4 p-4 lg:p-6" data-test="correspondence-challenge">
                    @if ($confirm)
                        <div class="flex min-w-0 items-center gap-4">
                            <x-avatar :user="$opponent" :size="48" class="shrink-0 rounded-md" />
                            <div class="flex min-w-0 grow flex-col gap-2">
                                <h2 id="corr-to-h" class="m-0 truncate font-display text-[22px] font-bold lg:text-[28px]" title="{{ __(':game against :name', ['game' => $name, 'name' => $opponent->displayName()]) }}" data-test="challenge-title">{{ __(':game against :name', ['game' => $name, 'name' => $opponent->displayName()]) }}</h2>
                                <div class="flex min-w-0 flex-wrap items-center gap-2">
                                    @if ($pairTag)<span class="rv-tag" data-test="challenge-pair">{{ $pairTag }}</span>@endif
                                    <span class="rv-m min-w-0">{{ trans_choice(':count running correspondence game with you|:count running correspondence games with you', $this->runningWithOpponent) }}</span>
                                </div>
                            </div>
                        </div>
                        <p class="m-0 text-[14px] text-ink-2" data-test="challenge-state">{{ implode(' · ', [__(':game correspondence', ['game' => $name]), $ratedNow ? __(':season rated', ['season' => $seasonName]) : __('casual'), __(':hours h to accept', ['hours' => $hours])]) }}</p>
                        @if ($this->toProblem)
                            <p role="alert" class="m-0 text-[13px] leading-normal text-loss" data-test="challenge-to-problem">{{ $this->toProblem }}</p>
                        @endif
                        {{-- P57: the picked opponent and this player do not list each other; say so, and put the fix next to it, before the button. --}}
                        @if ($rated && $ratedRefusal !== null && $ratedRefusal['message'] === RatedTrustGate::NOT_CONNECTED)
                            <x-opponents.needs-mutual :players="[$opponent]" :heading="__('You and :name do not list each other as opponents yet, so this challenge cannot be rated.', ['name' => $opponent->displayName()])">
                                <x-button variant="quiet" wire:click="$set('rated', false)" data-test="needs-mutual-casual">{{ __('Challenge casual instead') }}</x-button>
                            </x-opponents.needs-mutual>
                        @endif
                        <div class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2">
                            <button type="button" wire:click="send" @disabled($sendOff) data-test="send-challenge" class="rv-b h-12 max-w-full min-w-0 px-5 disabled:cursor-not-allowed disabled:opacity-50"><x-icon name="shield-check" :size="16" class="shrink-0" /><span class="truncate">{{ __('Challenge :name', ['name' => $opponent->displayName()]) }}</span></button>
                            <span class="rv-m" data-test="challenge-summary">{{ $message === '' ? __('Colour: :color, without a message', ['color' => $colorLabel[$color] ?? $color]) : __('Colour: :color, with a message', ['color' => $colorLabel[$color] ?? $color]) }}@if ($variants !== []) · {{ $variants[$variant] ?? $variant }}@endif</span>
                        </div>
                    @else
                        <h2 id="corr-new-h" class="rv-h3">{{ __('Challenge a player') }}</h2>
                    @endif

                    {{-- "Change": folded on the card; without an opponent it is the form itself, open and without its summary.
                         wire:ignore.self keeps it open across round trips; the key swaps it on the pick, so it folds then. --}}
                    <details @if (! $confirm) open @endif wire:key="corr-change-{{ $confirm ? 'confirm' : 'pick' }}" wire:ignore.self @class(['min-w-0', 'rv-adv' => $confirm]) data-test="challenge-change">
                        <summary @class(['hidden' => ! $confirm])>
                            <x-icon name="chevron-down" :size="16" class="shrink-0" />
                            <span class="whitespace-nowrap">{{ __('Change') }}</span>
                            <span class="rv-m min-w-0 truncate font-normal">{{ __('Colour, message') }}</span>
                        </summary>
                        <div @class(['flex min-w-0 flex-col gap-5', 'px-4 pt-2 pb-4' => $confirm])>
                            {{-- A group's games with this mode (Go: the board sizes), as on the invite picker: one line, this page's marked. --}}
                            @if (count($members) > 1)
                                <div class="flex flex-col gap-2">
                                    <span id="corr-member-h" class="text-xs text-ink-2">{{ GameNames::listed($slug) }}</span>
                                    <div role="radiogroup" aria-labelledby="corr-member-h" @class(['grid gap-2', 'grid-cols-3' => count($members) === 3, 'grid-cols-2' => count($members) !== 3]) data-test="correspondence-members">
                                        @foreach ($members as $member)
                                            <button type="button" role="radio" wire:key="m-{{ $member }}" wire:click="member('{{ $member }}')" aria-checked="{{ $member === $slug ? 'true' : 'false' }}" data-test="correspondence-member-{{ $member }}"
                                                    @class(['h-11 cursor-pointer rounded-md border bg-ground px-2 text-[13px] whitespace-nowrap text-ink', 'border-btc' => $member === $slug, 'border-line' => $member !== $slug])>{{ app(GameRegistry::class)->find($member)->groupLabel() }}</button>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            {{-- The opponent: the form's first field; on the card behind "Pick another opponent". --}}
                            <details @if (! $confirm) open @endif wire:key="corr-pick-{{ $confirm ? 'confirm' : 'pick' }}" wire:ignore.self class="group/pick min-w-0" data-test="correspondence-pick">
                                <summary @class(['inline-flex min-h-11 cursor-pointer list-none items-center text-[13px] [&::-webkit-details-marker]:hidden', 'hidden' => ! $confirm])><span class="rv-lk whitespace-nowrap" data-test="correspondence-other-opponent">{{ __('Pick another opponent') }}</span></summary>
                                <div class="flex flex-col gap-2">
                                    <label for="corr-search" class="text-xs text-ink-2">{{ __('Opponent') }}</label>
                                    <input id="corr-search" type="search" wire:model.live.debounce.300ms="search" placeholder="{{ __('Search players') }}" autocomplete="off" data-test="player-search"
                                           class="h-11 w-full rounded-lg border border-edge bg-ground px-3.5 text-sm text-ink placeholder:text-ink-3 lg:max-w-[360px]">
                                    <div role="radiogroup" aria-label="{{ __('Opponent') }}" class="flex max-h-[280px] flex-col overflow-y-auto">
                                        @forelse ($this->players as $player)
                                            <button type="button" role="radio" wire:key="p-{{ $player->id }}" wire:click="pick({{ $player->id }})" aria-checked="{{ $opponent?->is($player) ? 'true' : 'false' }}" data-test="pick-player"
                                                    @class(['flex min-h-11 min-w-0 cursor-pointer items-center gap-2 rounded-md border bg-transparent px-3 text-left text-[13px] text-ink',
                                                        'border-btc bg-btc-press' => $opponent?->is($player), 'border-transparent hover:bg-row-hover' => ! $opponent?->is($player)])>
                                                <x-avatar :user="$player" :size="20" class="rounded-sm" />
                                                <span class="truncate">{{ $player->displayName() }}</span>
                                            </button>
                                        @empty
                                            <p class="m-0 px-3 py-3 text-[13px] text-ink-2">{{ __('No player found.') }}</p>
                                        @endforelse
                                    </div>
                                    @if ($this->toProblem && ! $confirm)
                                        <p role="alert" class="m-0 text-[13px] leading-normal text-loss" data-test="challenge-to-problem">{{ $this->toProblem }}</p>
                                    @endif
                                </div>
                            </details>

                            <div class="flex flex-col gap-2">
                                <span id="corr-color-h" class="text-xs text-ink-2">{{ __('Your color') }}</span>
                                <div role="radiogroup" aria-labelledby="corr-color-h" class="grid grid-cols-3 gap-2 lg:max-w-[420px]">
                                    @foreach ($colorLabel as $value => $label)
                                        <button type="button" role="radio" wire:key="c-{{ $value }}" wire:click="$set('color', '{{ $value }}')" aria-checked="{{ $color === $value ? 'true' : 'false' }}" data-test="color-{{ $value }}"
                                                @class(['h-11 cursor-pointer rounded-md border bg-ground px-2 text-[13px] whitespace-nowrap text-ink', 'border-btc' => $color === $value, 'border-line' => $color !== $value])>{{ $label }}</button>
                                    @endforeach
                                </div>
                            </div>

                            {{-- A game with variants (Blockli Go's block breaker): chosen here, or left to a draw at the accept. --}}
                            @if ($variants !== [])
                                <div class="flex flex-col gap-2" data-test="challenge-variants">
                                    <span id="corr-variant-h" class="text-xs text-ink-2">{{ __('Variant') }}</span>
                                    <div role="radiogroup" aria-labelledby="corr-variant-h" class="grid grid-cols-3 gap-2 lg:max-w-[420px]">
                                        @foreach ($variants as $value => $label)
                                            <button type="button" role="radio" wire:key="v-{{ $value }}" wire:click="$set('variant', '{{ $value }}')" aria-checked="{{ $variant === $value ? 'true' : 'false' }}" data-test="variant-{{ $value }}"
                                                    @class(['min-h-11 cursor-pointer rounded-md border bg-ground px-2 py-1 text-[13px] leading-tight text-ink', 'border-btc' => $variant === $value, 'border-line' => $variant !== $value])>{{ $label }}</button>
                                        @endforeach
                                    </div>
                                    @error('variant')<p class="m-0 text-[13px] text-loss" role="alert">{{ $message }}</p>@enderror
                                </div>
                            @endif

                            {{-- Rated (P6/P8): only while the rated queue is offered; disabled with the reason while it is closed for this player.
                                 The card's line says what the pair decides; casual stays a choice here. --}}
                            @if ($this->ratedOffered)
                                <div class="flex flex-col gap-2" data-test="correspondence-rated" data-rated-open="{{ $ownRefusal ? 'false' : 'true' }}">
                                    <span id="corr-type-h" class="text-xs text-ink-2">{{ __('Game type') }}</span>
                                    <div role="radiogroup" aria-labelledby="corr-type-h" class="grid grid-cols-2 gap-2 lg:max-w-[420px]">
                                        <button type="button" role="radio" wire:click="$set('rated', true)" aria-checked="{{ $rated ? 'true' : 'false' }}" @disabled($ownRefusal) data-test="type-rated"
                                                @class(['h-11 cursor-pointer rounded-md border bg-ground px-2 text-[13px] whitespace-nowrap text-ink disabled:cursor-not-allowed disabled:opacity-50', 'border-btc' => $rated, 'border-line' => ! $rated])>{{ __(':season rated', ['season' => $seasonName]) }}</button>
                                        <button type="button" role="radio" wire:click="$set('rated', false)" aria-checked="{{ $rated ? 'false' : 'true' }}" data-test="type-casual"
                                                @class(['h-11 cursor-pointer rounded-md border bg-ground px-2 text-[13px] whitespace-nowrap text-ink', 'border-btc' => ! $rated, 'border-line' => $rated])>{{ __('Casual') }}</button>
                                    </div>
                                    @unless ($pathShowsSteps)
                                    <span class="text-xs leading-normal text-ink-2" data-test="rated-why">{{ match (true) {
                                        $ownRefusal => $ratedRefusal['message'],
                                        $ratedRefusal !== null => RatedTrustGate::message($ratedRefusal['message'], [$me->pubkey, $opponent?->pubkey ?? '']),
                                        $opponent !== null => __('You and :name can play rated: a win counts for the ladder and can mine a season block.', ['name' => $opponent->displayName()]),
                                        default => __('Rated needs a Trusted player you list each other with. A win can mine a season block.'),
                                    } }}
                                        {{-- Plan P5: a "not mutual" line leads to the fix (the box on the card holds the add once rated is picked for that opponent). --}}
                                        @if (! $ownRefusal && ($opponent === null || ($ratedRefusal['message'] ?? null) === RatedTrustGate::NOT_CONNECTED))
                                            <a href="{{ route('settings.opponents') }}" class="text-ink underline underline-offset-2 hover:text-btc-hi" data-test="rated-why-opponents">{{ __('Your opponents') }}</a>
                                        @endif
                                    </span>
                                    @endunless
                                </div>
                            @endif
                            <div class="flex flex-col gap-2">
                                <span class="flex flex-wrap items-baseline justify-between gap-2"><label for="corr-message" class="text-xs text-ink-2">{{ __('Message') }}</label><span class="text-xs text-ink-3">{{ __('optional, up to 140 characters') }}</span></span>
                                <textarea id="corr-message" wire:model.blur="message" maxlength="140" rows="2" data-test="challenge-message"
                                          class="w-full resize-none rounded-lg border border-edge bg-ground px-3.5 py-3 text-sm text-ink placeholder:text-ink-3"></textarea>
                                @error('message')<p class="m-0 text-[13px] text-loss" role="alert">{{ $message }}</p>@enderror
                            </div>

                            @unless ($confirm)
                                {{-- Without an opponent the button stays off; a pick turns this form into the card. --}}
                                <button type="button" wire:click="send" @disabled($sendOff) data-test="send-challenge"
                                        class="btn-p inline-flex min-h-[52px] cursor-pointer items-center justify-center gap-2.5 self-start rounded-md bg-btc px-5 py-2 text-[15px] font-bold text-on-btc disabled:cursor-not-allowed disabled:opacity-50">
                                    <x-icon name="shield-check" :size="18" class="shrink-0" /><span class="min-w-0 text-center wrap-anywhere">{{ $opponent ? __('Challenge :name', ['name' => $opponent->displayName()]) : __('Send challenge') }}</span>
                                </button>
                            @endunless
                        </div>
                    </details>
                </section>

                {{-- Your games, then the challenges you sent; empty, one line each. --}}
                <section aria-labelledby="corr-games-h" class="rv-card flex flex-col gap-3 p-4 lg:p-6" data-test="correspondence-games">
                    <h2 id="corr-games-h" class="rv-h3">{{ __('Your correspondence games') }}</h2>
                    @forelse ($this->games as $game)
                        @php
                            $mine = $game->turn === $game->colorOf($me);
                            $left = max(0, (int) $game->deadline_ms - $nowMs);
                        @endphp
                        <a wire:key="g-{{ $game->id }}" href="{{ route('board.show', $game) }}" data-test="correspondence-game" data-mine="{{ $mine ? 'true' : 'false' }}"
                           class="flex min-h-14 min-w-0 flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b border-l-[3px] border-hairline border-l-btc px-3 py-2 text-[14px] text-ink hover:bg-row-hover hover:text-ink">
                            <span class="flex min-w-0 items-center gap-3">
                                <x-avatar :user="$game->opponentOf($me)" :size="28" class="rounded-full" />
                                <b class="truncate">{{ __(':a against :b', ['a' => $me->displayName(), 'b' => $game->opponentOf($me)?->displayName() ?? __('Deleted player')]) }}</b>
                                @if ($game->rated)<span class="rv-tag is-btc shrink-0">{{ __(':season rated', ['season' => $seasonName]) }}</span>@endif
                            </span>
                            <span @class(['shrink-0 tabular-nums', 'rv-live' => $mine, 'rv-tag' => ! $mine]) @style(['height: 22px' => $mine])>
                                @if ($mine)<i></i>@endif{{ $mine ? __('Your move · :h h :m min left', ['h' => intdiv($left, 3_600_000), 'm' => intdiv($left % 3_600_000, 60_000)]) : __('Their move · move :n', ['n' => intdiv($game->ply, 2) + 1]) }}
                            </span>
                        </a>
                    @empty
                        <p class="m-0 text-[13px] text-ink-2">{{ __('No correspondence game yet. Challenge a player to start one.') }}</p>
                    @endforelse
                </section>

                <section aria-labelledby="corr-out-h" class="rv-card flex flex-col gap-3 p-4" data-test="outgoing-challenges">
                    <h2 id="corr-out-h" class="rv-h3">{{ __('Challenges you sent') }}</h2>
                    @forelse ($this->outgoing as $challenge)
                        <div wire:key="out-{{ $challenge->id }}" class="flex min-w-0 items-center justify-between gap-3 text-[13px]" data-test="outgoing-challenge">
                            <span class="min-w-0 truncate">{{ __(':name · :kind · open until :time', ['name' => $challenge->challenged->displayName(), 'kind' => $challenge->rated ? __(':season rated', ['season' => $seasonName]) : __('Casual'), 'time' => $challenge->expires_at->timezone($me->timezone ?? config('app.timezone'))->isoFormat('ddd HH:mm')]) }}</span>
                            <x-button variant="secondary" wire:click="decline({{ $challenge->id }})" data-test="withdraw-challenge">{{ __('Withdraw') }}</x-button>
                        </div>
                    @empty
                        <p class="m-0 text-[13px] text-ink-2">{{ __('No open challenge.') }}</p>
                    @endforelse
                </section>
            </div>

            <aside class="flex min-w-0 flex-col gap-4" data-test="correspondence-aside">
                {{-- What applies (BoardCorrespondence.dc.html "Was gilt"). --}}
                <section aria-labelledby="corr-applies-h" class="rv-card flex flex-col gap-2 p-4" data-test="correspondence-applies">
                    <h2 id="corr-applies-h" class="rv-h3">{{ __('What applies') }}</h2>
                    <div class="flex flex-col">
                        @foreach ([
                            [__('At stake'), $ratedNow && $opponent ? __('rated Elo and a season block') : __('nothing, casual')],
                            [__('Deadline'), __('24 h per move')],
                            [__('Moves'), __('checked by the server')],
                        ] as [$key, $value])
                            <div wire:key="applies-{{ $loop->index }}" class="flex min-h-10 items-center justify-between gap-3 border-b border-hairline py-1 text-[13px] last:border-b-0"><span class="shrink-0 text-ink-2">{{ $key }}</span><b class="min-w-0 text-right font-medium">{{ $value }}</b></div>
                        @endforeach
                    </div>
                    <span class="text-xs leading-normal text-ink-2">{{ __('The other player has :hours h to accept. You can withdraw the challenge while it is open.', ['hours' => $hours]) }}</span>
                </section>
                {{-- "Your path to Season 1" (plan P4): what is missing for rated play, against the picked opponent once there is one. --}}
                <x-season.path :game="$slug" :mode="BoardGame::CORRESPONDENCE" :opponent="$opponent" :path="$seasonPath" />
                {{-- As chess's challenge page offers live play with a friend: the lobby's "Online now", where a player who looks for a game can be invited.
                     Only for a board game with live modes (Blockli: blitz and rapid, user 2026-10-11). --}}
                @if ($liveDefinition instanceof \App\Games\BoardGame && $liveDefinition->liveModes() !== [])
                    <a href="{{ route('board.lobby', $slug) }}#online-now" class="inline-flex min-h-11 items-center gap-1.5 self-start text-[13px] text-ink underline decoration-edge underline-offset-4 hover:decoration-btc" data-test="correspondence-blitz">
                        <x-icon name="bolt" :size="14" class="shrink-0" />{{ __(':modes now: invite a player who is looking to play', ['modes' => implode(', ', array_map(fn (string $mode): string => \App\Support\GameNames::mode($slug, $mode), $liveDefinition->liveModes()))]) }}
                    </a>
                @endif
            </aside>
        </div>
    @endguest
</div>
