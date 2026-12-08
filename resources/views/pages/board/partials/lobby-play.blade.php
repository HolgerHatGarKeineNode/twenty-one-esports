{{--
    The ways to play in a board game's lobby (pages/board/⚡lobby), after
    the chess lobby's tile row (pages/chess/partials/lobby-play): each live
    mode (Blockli: Blitz 5+3 and Rapid 10+5, user 2026-10-11) opens the
    quick-play panel in place under the row in its mode, as chess's tiles do;
    Correspondence (chess: Daily chess) and Tournaments lead into their flow,
    "Challenge a player" goes to the online list. A search or an invite
    waiting for its answer shows its card there whatever the tile. A board
    game without live modes (nine men's morris, checkers) has no such tile
    and no panel: Correspondence is its orange tile. Alpine `stage` is the
    open panel ('quick' | null), the page's `liveMode` the mode it plays
    (boardLobby), `rated` the Casual/Rated choice sent with "Find opponent".

    Season 1 or Casual (plan "Season vs. Casual", P3): the choice is on screen
    before any click, under the ways to play (it sat inside the panel a tile
    opens, so nobody saw it), each mode's row tags whether it plays Season 1,
    and the rated option says what a win mines now. Rated is selectable only
    while the board games' rated queue is offered and open for this player
    (RatedBoard::reason()); otherwise it is disabled with the badge of the
    kind of reason, the line under the choice says what to do, and the full
    sentence stays behind "?". Under the panel "Your path to Season 1"
    (x-season.path) lists the steps still missing.
--}}
@php
    use App\Games\GameRegistry;
    use App\Models\BoardGame;
    use App\Support\Board\BoardQueue;
    use App\Support\PreSeason;
    use App\Support\Rating\Ratings;
    use App\Support\Series\Ladders;

    $range = config('esports.board_games.queue.range');
    $liveModes = $this->liveModes;
    $hasLive = $liveModes !== [];
    // Each live mode's rating in both pools (the search queues with the chosen pool's, BoardQueue::join()), its clock
    // ("5+3" from 300+3), its name and its rated refusal: the panel switches with liveMode and the choice.
    $ratingsByPool = collect([false, true])->mapWithKeys(fn (bool $isRated): array => [($isRated ? 'rated' : 'casual') => collect($liveModes)->mapWithKeys(fn (string $mode): array => [$mode => Ratings::forUser($user?->id, $slug, $mode, Ratings::pool($isRated))['rating']])->all()])->all();
    $ratings = $ratingsByPool['casual'];
    $clock = function (string $mode) use ($slug): string {
        $control = (string) app(GameRegistry::class)->mode($slug, $mode)?->timeControl;

        return preg_match('/^(\d+)\+(\d+)$/', $control, $parts) === 1 ? intdiv((int) $parts[1], 60).'+'.$parts[2] : $control;
    };
    $modeNames = collect($liveModes)->mapWithKeys(fn (string $mode): array => [$mode => \App\Support\GameNames::mode($slug, $mode)])->all();
    $firstLive = $liveModes[0] ?? 'blitz';
    $rating = $ratings[$entry?->mode ?? $firstLive] ?? Ratings::forUser($user?->id, $slug, $firstLive, \App\Models\Rating::CASUAL)['rating'];
    // Why rated is closed per mode, with its kind (the board lobby's ratedReasons): the badge names the kind, never the
    // ladder state alone (the badge read "not open yet" exactly while the ladder was open, before plan P3).
    $reasons = $this->ratedReasons;
    $refusals = collect($reasons)->map(fn (?array $reason): ?string => $reason['message'] ?? null)->all();
    $ratedRefusal = $hasLive ? $refusals[$firstLive] : $this->ratedRefusal;
    $defaultReason = $reasons[$firstLive] ?? null;
    $anyRefused = array_filter($refusals) !== [];
    // The season path card (x-season.path) under the panels (plan P4), read once: while it lists the steps, the reason line under the
    // choice would say the same again (design-lead review, finding 3); the badge on the rated option stays.
    $seasonPath = $user instanceof \App\Models\User && ($hasLive || app(GameRegistry::class)->mode($slug, BoardGame::CORRESPONDENCE) !== null)
        ? app(\App\Support\SeasonChain\SeasonPath::class)->for($user, $slug, $hasLive ? $firstLive : BoardGame::CORRESPONDENCE) : null;
    $pathShowsSteps = ($seasonPath['state'] ?? null) === 'steps';
    // The live season per mode (its ladder open and the rated queue offered) and what a rated win mines there now.
    $seasonName = ($liveSeason = Ladders::season()) === null ? __('Season') : \App\Support\Badges\BadgeCopy::season($liveSeason);
    $seasonModes = collect($liveModes)->mapWithKeys(fn (string $mode): array => [$mode => $this->ratedOffered && Ladders::isOpen($slug, $mode)])->all();
    $chips = collect(\App\Support\Board\RatedBoard::rewardsNow($slug, $liveModes))->map(fn (int $sats): string => __('A win mines :sats sats', ['sats' => \App\Support\Formats::number($sats)]))->all();
    $byMode = $this->searchingByMode;
    $searching = $this->searching;
    $correspondence = $this->correspondence;
    $hasCorrespondence = app(GameRegistry::class)->mode($slug, BoardGame::CORRESPONDENCE) !== null;
    $tiles = count($liveModes) + (int) $hasCorrespondence + 2;
    $waitingThere = $correspondence['challenges'] + $correspondence['yourMove'];
    // A soft hyphen: "Correspondence" is wider than a phone's tile, and Chrome on Linux has no hyphenation of its own
    // (measured at 375 px: it broke as "Correspondenc / e"). German "Fernpartie" fits.
    $correspondenceLabel = str_replace('Correspondence', "Correspon\u{00AD}dence", __('Correspondence'));
    $next = $this->nextTournament;
    $zone = PreSeason::timezoneFor($user);
    $busy = $entry !== null || $outgoing !== null;
    $tag = 'inline-block rounded-xs px-1.5 text-[11px] leading-4 font-bold';
    // Team match, as in the chess lobby (DerCaddy, 2026-11-08: "Beim Schach steht 'Mannschaftskampf, Clan gegen Clan',
    // die Auswahl fehlt noch bei Blockli"): only a game with a team match mode (Blockli rapid, NIP rev. 9.25) has it.
    // A clan member goes to their clan page (its team matches and the challenge), everyone else to the clans to pick one.
    $hasTeamMatch = array_key_exists($slug, app(GameRegistry::class)->teamMatchModes());
    $teamClan = $user?->clanMember?->clan;
    $teamHref = $teamClan !== null ? route('clans.show', $teamClan) : route('clans.index');
    // A game with variants (Blockli Go's block breaker): the choice a search and an invite send, `random` first.
    $variants = $this->variants;
@endphp

<section aria-labelledby="play-h" class="flex flex-col gap-2 lg:gap-3" data-test="play"
         x-data="{ stage: @js($busy && $hasLive ? 'quick' : null), help: false, rated: false, refusals: @js((object) $refusals), reasons: @js((object) $reasons), chips: @js((object) $chips), ratings: @js($ratingsByPool) }"
         x-init="if (stage === null && @js($liveModes).includes(location.hash.slice(1))) { liveMode = location.hash.slice(1); stage = 'quick' } $watch('stage', (open) => open && $nextTick(() => requestAnimationFrame(() => document.getElementById('lobby-' + open)?.scrollIntoView({ block: 'nearest', behavior: 'instant' }))))"
         x-effect="if (refusals[liveMode] !== null && refusals[liveMode] !== undefined) rated = false">
    {{-- "Spielarten" (template T1, GameLobby.dc.html "Brettspiel-Lobby"): one row per way to play, as in chess. --}}
    <div class="gp-panel gp-modes">
        <h2 id="play-h" class="gp-h">{{ __('Ways to play') }}</h2>
        <ul role="list" class="m-0 flex list-none flex-col p-0" data-test="play-grid">
            @foreach ($liveModes as $liveMode)
                <li wire:key="play-tile-{{ $liveMode }}">
                    <x-chess.lobby-tile :label="$modeNames[$liveMode]" :action="__('Seek')" :variant="$loop->first ? 'primary' : 'default'" data-test="play-{{ $liveMode }}"
                                        x-on:click="if (stage === 'quick' && liveMode === '{{ $liveMode }}') { stage = null } else { liveMode = '{{ $liveMode }}'; stage = 'quick' }"
                                        x-bind:aria-expanded="(stage === 'quick' && liveMode === '{{ $liveMode }}').toString()"
                                        aria-expanded="{{ ($entry?->mode === $liveMode) || ($outgoing !== null && $loop->first) ? 'true' : 'false' }}" aria-controls="{{ $entry ? 'lobby-searching' : ($outgoing ? 'lobby-waiting' : 'lobby-quick') }}">
                        <x-slot:meta>
                            @if ($entry?->mode === $liveMode)
                                <span class="{{ $tag }} bg-btc text-on-btc" data-test="play-{{ $liveMode }}-state">{{ __('You are searching') }}</span>
                            @else
                                <span class="rv-live h-5 font-normal"><i></i><b data-test="play-{{ $liveMode }}-searching">{{ $byMode[$liveMode] ?? 0 }}</b> {{ __('searching') }}</span>
                            @endif
                            {{-- Whether this mode plays Season 1 at all (plan P3; Casual always): the choice itself is under the list. --}}
                            <span @class(['rv-tag ms-1 whitespace-nowrap', 'is-btc' => $seasonModes[$liveMode] && ($reasons[$liveMode] ?? null) === null]) data-test="play-{{ $liveMode }}-kinds">{{ $seasonModes[$liveMode] ? $seasonName : __('Casual only') }}</span>
                        </x-slot:meta>
                    </x-chess.lobby-tile>
                </li>
            @endforeach
            @if ($hasCorrespondence)
                <li>
                    <x-chess.lobby-tile :label="__('Correspondence')" :action="__('Play correspondence')" :href="route('board.correspondence', $slug)" data-test="play-correspondence" :variant="$hasLive ? 'default' : 'primary'"
                                        :count="$waitingThere" :count-label="trans_choice(':count challenge to answer|:count challenges to answer', $correspondence['challenges']).', '.trans_choice('your move in :count game|your move in :count games', $correspondence['yourMove'])">
                        <x-slot:detail>{{ __('1 move a day') }}</x-slot:detail>
                        <x-slot:meta>
                            @if ($correspondence['yourMove'] > 0)
                                {{ __('Your move') }}
                            @elseif ($correspondence['challenges'] > 0)
                                {{ trans_choice(':count challenge to answer|:count challenges to answer', $correspondence['challenges']) }}
                            @elseif ($correspondence['running'] > 0)
                                {{ trans_choice(':count game running|:count games running', $correspondence['running']) }}
                            @else
                                {{ __('Casual') }}
                            @endif
                        </x-slot:meta>
                    </x-chess.lobby-tile>
                </li>
            @endif
            <li>
                @auth
                    {{-- A live game with someone online now: the invite buttons are in the online list. --}}
                    <x-chess.lobby-tile :label="__('Challenge a player')" :action="__('Challenge')" data-test="play-challenge" aria-controls="online-now"
                                        x-on:click="document.getElementById('online-now').scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); (document.querySelector('#online-now [data-test=invite], #online-now [data-test=challenge]') ?? document.getElementById('online-h')).focus({ preventScroll: true })">
                        <x-slot:detail>{{ __('Name or link') }}</x-slot:detail>
                        <x-slot:meta><b class="text-ink" x-text="connection === 'connected' ? others.length : '–'" data-test="play-online-count">–</b> {{ __('online') }}</x-slot:meta>
                    </x-chess.lobby-tile>
                @else
                    <x-chess.lobby-tile :label="__('Challenge a player')" :action="__('Log in')" :href="route('login')" data-test="play-challenge">
                        <x-slot:detail>{{ __('Log in to play') }}</x-slot:detail>
                    </x-chess.lobby-tile>
                @endauth
            </li>
            @if ($slug === \App\Games\Blockli::SLUG && \Illuminate\Support\Facades\Route::has('board.practice'))
                {{-- Practice against bots (DerCaddy, 2026-10-23): six lessons, then three bots, for guests too; nothing counts.
                     Named "Spiel lernen" with the action "Tutorial" (DerCaddy, 2026-11-08), in English "Learn to play" as Blockspace's tile. --}}
                <li>
                    <x-chess.lobby-tile :label="__('Learn to play')" :action="__('Tutorial')" :href="route('board.practice', $slug)" data-test="play-practice">
                        <x-slot:detail>{{ __('Learn the rules, then play three bots') }}</x-slot:detail>
                        <x-slot:meta>{{ __('nothing counts') }}</x-slot:meta>
                    </x-chess.lobby-tile>
                </li>
            @elseif (app(\App\Games\GameRegistry::class)->find($slug) instanceof \App\Games\Go && \Illuminate\Support\Facades\Route::has('board.go-practice'))
                {{-- Go practice (DerCaddy, 2026-10-27): eight lessons, then three bots on 9 x 9, for guests too; nothing counts. --}}
                <li>
                    <x-chess.lobby-tile :label="__('Learn Go and practice')" :action="__('Practice')" :href="route('board.go-practice')" data-test="play-practice">
                        <x-slot:detail>{{ __('Eight lessons, then three bots on 9 x 9') }}</x-slot:detail>
                        <x-slot:meta>{{ __('nothing counts') }}</x-slot:meta>
                    </x-chess.lobby-tile>
                </li>
            @endif
            @if ($slug === \App\Games\BlockliGo::SLUG && \Illuminate\Support\Facades\Route::has('board.blockli-go-practice'))
                {{-- Blockli Go practice: seven lessons, then three bots with or without the block breaker, for guests too; nothing counts. --}}
                <li>
                    <x-chess.lobby-tile :label="__('Learn to play')" :action="__('Tutorial')" :href="route('board.blockli-go-practice')" data-test="play-practice">
                        <x-slot:detail>{{ __('Learn the rules, then play three bots') }}</x-slot:detail>
                        <x-slot:meta>{{ __('nothing counts') }}</x-slot:meta>
                    </x-chess.lobby-tile>
                </li>
            @endif
            @if ($slug === \App\Games\Blockspace::SLUG && \Illuminate\Support\Facades\Route::has('board.blockspace-practice'))
                {{-- The tutorial first: nine short lessons on the board, then the bots, for guests too; nothing counts. --}}
                <li>
                    <x-chess.lobby-tile :label="__('Learn to play')" :action="__('Tutorial')" :href="route('board.blockspace-practice')" data-test="play-practice">
                        <x-slot:detail>{{ __('Nine lessons on the board, then three bots') }}</x-slot:detail>
                        <x-slot:meta>{{ __('nothing counts') }}</x-slot:meta>
                    </x-chess.lobby-tile>
                </li>
            @endif
            @if ($hasTeamMatch)
                {{-- As chess: below lg the team match is one slim line under the panels, so the ways to play stay above the tab bar. --}}
                <li class="max-lg:hidden">
                    <x-chess.lobby-tile :label="__('Team match')" :action="__('Challenge a clan')" :href="$teamHref" data-test="play-team">
                        <x-slot:detail>{{ __('Rapid · 2 or 3 boards') }}, {{ __('Clan against clan') }}</x-slot:detail>
                    </x-chess.lobby-tile>
                </li>
            @endif
        </ul>
    </div>

    @if ($hasLive && ! $busy)
        {{--
            Season 1 or Casual, before any click (plan "Season vs. Casual", P3): the choice "Find opponent" sends, for the
            mode the panel plays (Alpine liveMode, the first mode until a row is opened). The rated option carries what a
            win mines now, or the badge of why it is closed; the line under it what to do about that.
        --}}
        <div class="flex flex-col gap-2 rounded-[4px] bg-card p-2 shadow-ring lg:p-3" data-test="kind-choice" data-mode="{{ $firstLive }}" x-bind:data-mode="liveMode">
            <div role="radiogroup" aria-label="{{ __('Game kind') }}" class="grid min-w-0 grid-cols-2 gap-1 rounded-md bg-ground p-1 shadow-ring" data-test="game-kind" data-rated-open="{{ $ratedRefusal === null ? 'true' : 'false' }}" x-bind:data-rated-open="(refusals[liveMode] === null).toString()">
                <button type="button" role="radio" aria-checked="true" x-bind:aria-checked="rated ? 'false' : 'true'" x-on:click="rated = false" aria-describedby="kind-reason kind-why" data-test="kind-casual"
                        class="flex min-h-14 min-w-0 cursor-pointer flex-col items-center justify-center rounded-sm bg-raised px-2 py-1.5 text-center text-btc-hi shadow-[inset_0_-2px_0_var(--color-btc)]"
                        x-bind:class="rated ? 'bg-transparent! shadow-none! text-ink!' : ''">
                    <b class="text-[13px]">{{ __('Casual') }}</b>
                    <span class="text-[11px] leading-4 font-normal text-ink-2">{{ __('For fun, own Elo') }}</span>
                </button>
                <button type="button" role="radio" aria-checked="false" x-bind:aria-checked="rated ? 'true' : 'false'" x-on:click="rated = true" aria-describedby="kind-reason kind-why" data-test="kind-rated"
                        @disabled($ratedRefusal !== null) x-bind:disabled="refusals[liveMode] !== null"
                        class="flex min-h-14 min-w-0 cursor-pointer flex-col items-center justify-center rounded-sm px-2 py-1.5 text-center text-ink disabled:cursor-not-allowed disabled:text-ink-3"
                        x-bind:class="rated ? 'bg-raised text-btc-hi! shadow-[inset_0_-2px_0_var(--color-btc)]' : ''">
                    <b class="text-[13px]">{{ __(':season (rated)', ['season' => $seasonName]) }}</b>
                    <span @class(['text-[11px] leading-4 font-normal text-ink-2', 'hidden' => $ratedRefusal !== null]) x-bind:class="refusals[liveMode] !== null && 'hidden'" x-text="chips[liveMode] ?? @js(__('Ladder and a block'))" data-test="kind-rated-gain">{{ $chips[$firstLive] ?? __('Ladder and a block') }}</span>
                    <span @class(['rounded-xs bg-raised px-1.5 py-0.5 text-[11px] font-normal text-ink-2', 'hidden' => $ratedRefusal === null]) x-bind:class="refusals[liveMode] === null && 'hidden'"
                          x-text="reasons[liveMode]?.badge" x-bind:data-kind="reasons[liveMode]?.kind" data-kind="{{ $defaultReason['kind'] ?? '' }}" data-test="kind-rated-badge">{{ $defaultReason['badge'] ?? '' }}</span>
                </button>
            </div>
            <div class="flex flex-col gap-1.5 px-1" data-test="kind-note">
                <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-ink-2" data-test="kind-chip" x-bind:data-kind="rated ? 'rated' : 'casual'" data-kind="casual">
                    <span x-show="rated" x-cloak>{{ __('Counts for the ladder and mines a block, paid out after the season review.') }}</span>
                    <span x-show="! rated">{{ __('Casual mines no block') }}</span>
                </span>
                @if ($anyRefused && ! $pathShowsSteps)
                    <p id="kind-reason" class="m-0 flex max-w-[68ch] flex-wrap items-center gap-x-2 text-[13px] leading-normal text-ink-2" data-test="kind-reason"
                       x-show="reasons[liveMode] !== null" @if ($defaultReason === null) x-cloak @endif x-bind:data-kind="reasons[liveMode]?.kind" data-kind="{{ $defaultReason['kind'] ?? '' }}">
                        <span x-text="reasons[liveMode]?.line">{{ $defaultReason['line'] ?? '' }}</span>
                        <a class="rv-lk inline-flex min-h-6 items-center font-bold whitespace-nowrap" x-show="reasons[liveMode]?.href" x-bind:href="reasons[liveMode]?.href" x-text="reasons[liveMode]?.cta"
                           @if (($defaultReason['href'] ?? null) === null) x-cloak @else href="{{ $defaultReason['href'] }}" @endif data-test="kind-reason-link">{{ $defaultReason['cta'] ?? '' }}</a>
                    </p>
                @endif
            </div>
            @if ($variants !== [])
                {{-- With or without the block breaker, or a draw (VariantChoice): the search and every invite from this page ask for it,
                     set on the page only ($wire.variant) and sent with them. --}}
                <div class="flex flex-col gap-1.5 border-t border-hairline px-1 pt-2" data-test="live-variants">
                    <span id="live-variant-h" class="text-xs text-ink-2">{{ __('Variant') }}</span>
                    <div role="radiogroup" aria-labelledby="live-variant-h" aria-describedby="live-variant-note" class="grid min-w-0 grid-cols-3 gap-1 rounded-md bg-ground p-1 shadow-ring">
                        @foreach ($variants as $value => $label)
                            <button type="button" role="radio" wire:key="live-variant-{{ $value }}" data-test="live-variant-{{ $value }}" x-on:click="$wire.variant = @js($value)"
                                    aria-checked="{{ $this->variant === $value ? 'true' : 'false' }}" x-bind:aria-checked="($wire.variant === @js($value)).toString()"
                                    class="min-h-11 min-w-0 cursor-pointer rounded-sm px-2 py-1 text-[13px] leading-tight text-ink aria-checked:bg-raised aria-checked:text-btc-hi aria-checked:shadow-[inset_0_-2px_0_var(--color-btc)]">{{ $label }}</button>
                        @endforeach
                    </div>
                    <p id="live-variant-note" class="m-0 text-xs text-ink-2" data-test="live-variant-note">{{ __('For your search and your invites. Random pairs with any choice, with or without only with the same or random.') }}</p>
                </div>
            @endif
        </div>
    @endif

    @if ($entry)
        {{-- Finding an opponent: the chess lobby's card, with this board game's queue. --}}
        @php($queueRange = app(BoardQueue::class)->range($entry))
        <div id="lobby-searching" role="status" aria-live="polite" class="flex flex-col items-center gap-4 rounded-[4px] bg-card p-4 shadow-ring-btc" data-test="lobby-searching" data-rated="{{ $entry->rated ? 'true' : 'false' }}">
            <div class="cube mt-4 flex size-[124px] flex-col items-center justify-between bg-[linear-gradient(180deg,#2A1F0E,#17120A)] px-2 py-2.5 text-center" aria-hidden="true">
                <span class="text-[13px] font-bold">~{{ $entry->rating }} Elo</span>
                <span class="text-[11px] text-btc-hi">{{ $entry->rating - $queueRange }} – {{ $entry->rating + $queueRange }}</span>
                <span class="text-base font-bold">{{ $clock($entry->mode) }}</span>
                <span class="text-[11px] text-ink-2" data-test="searching-kind">{{ $entry->rated ? __(':mode · rated', ['mode' => \App\Support\Chess\ChessModes::short($entry->mode)]) : __(':mode · casual', ['mode' => \App\Support\Chess\ChessModes::short($entry->mode)]) }}</span>
            </div>
            <span class="text-center font-display text-lg font-bold">{{ $entry->rated ? __('Finding a rated opponent for :game …', ['game' => $name]) : __('Finding an opponent for :game …', ['game' => $name]) }}</span>
            <span class="block h-1 w-full max-w-[420px] overflow-hidden rounded-xs bg-raised"><span class="sweep block h-1 w-2/5 rounded-xs bg-btc"></span></span>
            <span class="text-[13px] leading-normal text-ink-2">{{ trans_choice(':count player searching right now.|:count players searching right now.', $searching) }}</span>
            @if (($searchVariant = \App\Support\Board\VariantChoice::line($entry->game, $entry->variant)) !== null)
                <span class="text-[13px] leading-normal text-ink-2" data-test="searching-variant">{{ $searchVariant }}</span>
            @endif
            {{-- P57: the rated queue skips players who do not list each other; say so in counts (nobody is named: presence), and offer the fix. --}}
            @php($ratedQueue = $this->ratedQueue)
            @if ($entry->rated && $ratedQueue['others'] > 0 && $ratedQueue['mutual'] === 0)
                <x-opponents.needs-mutual class="self-stretch text-left"
                    :heading="trans_choice(':count other player searches rated right now, but you do not list each other, so the queue cannot pair you.|:count other players search rated right now, but you list each other with none of them, so the queue cannot pair you.', $ratedQueue['others'])"
                    :note="$ratedQueue['asking'] > 0
                        ? trans_choice(':count player in the queue lists you. Accept the request on your Opponents page and the queue can pair you.|:count players in the queue list you. Accept their requests on your Opponents page and the queue can pair you.', $ratedQueue['asking'])
                        : __('A rated game needs both of you to add the other as an opponent. Casual pairs you with anyone.')">
                    @if ($ratedQueue['asking'] > 0)
                        <x-button :href="route('settings.opponents').'#requests'" data-test="needs-mutual-requests">{{ __('Open your requests') }}</x-button>
                    @endif
                    <x-button variant="quiet" wire:click="searchCasualInstead" data-test="needs-mutual-casual">{{ __('Search casual instead') }}</x-button>
                </x-opponents.needs-mutual>
            @endif
            <span class="flex flex-wrap items-center gap-3 self-stretch">
                <x-button variant="quiet" wire:click="cancelSearch" class="grow" data-test="cancel-search">{{ __('Cancel') }}</x-button>
                @if ($hasCorrespondence)
                    <a href="{{ route('board.correspondence', $slug) }}" class="inline-flex min-h-11 items-center text-[13px] text-ink">{{ __('Correspondence games') }}</a>
                @endif
            </span>
        </div>
    @elseif ($outgoing)
        {{-- Waiting for the invited player's answer. --}}
        <div id="lobby-waiting" class="flex flex-col gap-3.5 rounded-[4px] bg-card p-5 shadow-ring-btc" data-test="lobby-invited">
            <span class="flex items-center gap-3"><span aria-hidden="true" class="block size-5 shrink-0 animate-spin rounded-full border-2 border-line border-t-btc motion-reduce:animate-none"></span><b class="min-w-0 text-base wrap-anywhere" data-test="waiting-name">{{ __('Waiting for :name', ['name' => $outgoing->invitee->displayName()]) }}</b></span>
            <p class="m-0 text-[13px] text-ink-2">{{ $outgoing->mode === BoardGame::CORRESPONDENCE ? __('1 move a day · Casual · colours drawn at random') : __(':mode · Casual · colours drawn at random', ['mode' => \App\Support\GameNames::mode($outgoing->game, $outgoing->mode)]) }}@if (($outgoingVariant = \App\Support\Board\VariantChoice::line($outgoing->game, $outgoing->variant)) !== null)<span data-test="waiting-variant"> · {{ $outgoingVariant }}</span>@endif</p>
            <span class="flex gap-2.5">
                <button type="button" wire:click="withdrawInvite" class="inline-flex h-11 cursor-pointer items-center justify-center rounded-md border border-[#5A2A2E] bg-transparent px-4 text-[13px] text-loss" data-test="withdraw-invite">{{ __('Withdraw') }}</button>
            </span>
        </div>
    @elseif ($hasLive)
        {{-- Quick play in the open live mode (the page's liveMode): kind, range, one call to action; the explanations behind "?". --}}
        <div id="lobby-quick" role="region" aria-label="{{ $modeNames[$firstLive] }}" x-bind:aria-label="@js($modeNames)[liveMode]" x-bind:data-mode="liveMode" data-mode="{{ $firstLive }}" x-show="stage === 'quick'" x-cloak
             x-transition:enter="transition duration-200 ease-out motion-reduce:transition-none" x-transition:enter-start="opacity-0 -translate-y-1"
             class="flex flex-col gap-2 rounded-[4px] bg-card p-2 shadow-ring-btc lg:flex-row lg:flex-wrap lg:items-center lg:gap-3 lg:p-3" data-test="find-opponent">
            <div class="flex justify-end gap-2 lg:contents">
                <button type="button" x-on:click="help = ! help" x-bind:aria-expanded="help.toString()" aria-expanded="false" aria-controls="blitz-help" data-test="kind-help"
                        class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center self-center rounded-md border border-line bg-well font-display text-base font-bold text-ink-2 hover:text-ink aria-expanded:border-btc aria-expanded:text-btc-hi lg:order-last">
                    <span aria-hidden="true">?</span><span class="sr-only">{{ __('How quick play works') }}</span>
                </button>
            </div>
            <div class="flex gap-2 lg:contents">
                <span class="flex min-h-12 shrink-0 flex-col justify-center rounded-md px-3 shadow-ring lg:min-h-11" data-test="blitz-range">
                    <span class="sr-only">{{ __('Opponent strength') }}:</span>
                    <b class="text-[15px] leading-5">±{{ $range['initial'] }}</b>
                    <span class="text-[11px] leading-4 text-ink-2" x-text="@js(__('around :rating', ['rating' => '__R__'])).replace('__R__', ratings[rated ? 'rated' : 'casual'][liveMode])" data-test="blitz-range-rating">{{ __('around :rating', ['rating' => $rating]) }}</span>
                </span>
                @auth
                    <button type="button" x-on:click="$wire.findOpponent(rated, liveMode)" data-test="find-opponent-button"
                            class="btn-p inline-flex min-h-12 grow cursor-pointer items-center justify-center gap-2 rounded-md bg-btc px-5 font-display text-base font-bold text-on-btc lg:min-w-64 lg:grow-0">
                        <x-icon name="bolt" :size="18" />{{ __('Find opponent') }}
                    </button>
                @else
                    <x-button :href="route('login')" class="min-h-12 grow lg:min-w-64 lg:grow-0" data-test="lobby-login">{{ __('Log in to play') }}</x-button>
                @endauth
            </div>
            <div id="blitz-help" x-show="help" x-cloak class="flex flex-col gap-2 border-t border-hairline px-2 pt-3 pb-1 text-[13px] leading-normal text-ink-2 lg:order-last lg:basis-full" data-test="blitz-help">
                <p id="kind-why" class="m-0 max-w-[72ch]" data-test="kind-why"><span x-show="refusals[liveMode] !== null" x-text="refusals[liveMode]" @if ($ratedRefusal === null) x-cloak @endif>{{ $ratedRefusal }}</span><span x-show="refusals[liveMode] === null" @if ($ratedRefusal !== null) x-cloak @endif><span x-show="! rated">{{ __('Casual pairs you with anyone online and moves only your casual Elo.') }}</span> <span x-show="rated" x-cloak>{{ trans_choice('Rated pairs you only with a Trusted player you list each other with (you have :count). A win can mine a season block.|Rated pairs you only with Trusted players you list each other with (you have :count). A win can mine a season block.', $this->mutualOpponents) }} <a href="{{ route('settings.opponents') }}" class="text-ink underline underline-offset-2 hover:text-btc-hi" data-test="kind-why-opponents">{{ __('Your opponents') }}</a></span></span></p>
                <p class="m-0 max-w-[72ch]">{{ __('Opponent strength') }}: {{ __('±:range around :rating, wider every :seconds s', ['range' => $range['initial'], 'rating' => $rating, 'seconds' => $range['every_seconds']]) }}</p>
                <p class="m-0 max-w-[72ch]">{{ __('You join the queue and can cancel any time. The game starts as soon as someone in your range is found.') }}</p>
            </div>
        </div>
    @endif

    {{-- "Your path to Season 1" (plan P4): the steps still missing, each with its fix; one line once rated is open. --}}
    @auth
        @if ($hasLive || $hasCorrespondence)
            <x-season.path :game="$slug" :mode="$hasLive ? $firstLive : BoardGame::CORRESPONDENCE" :names="false" :path="$seasonPath" />
            {{-- Plan P5: who the player lists each other with, who is online, who can play Season 1 now, and the rated challenge. --}}
            <x-opponents.mutual :game="$slug" />
        @endif
    @endauth

    @if ($hasTeamMatch)
        <a href="{{ $teamHref }}" class="flex min-h-11 items-center gap-2 rounded-[4px] border border-line px-3 text-[13px] text-ink hover:text-ink lg:hidden" data-test="play-team-link">
            <x-icon name="clans" :size="16" class="shrink-0 text-ink-2" />
            <b class="shrink-0">{{ __('Team match') }}</b>
            <span class="min-w-0 truncate text-ink-2">{{ __('Clan against clan') }}</span>
        </a>
    @endif
</section>
