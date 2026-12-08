<?php

use App\Enums\TournamentResultsMode;
use App\Enums\TournamentStatus;
use App\Livewire\Concerns\EditsPrizePot;
use App\Livewire\Concerns\EditsStartVote;
use App\Livewire\TournamentFormatChooser;
use App\Models\Tournament;
use App\Models\User;
use App\Support\LeagueTime;
use App\Support\Tournaments\FormatOptions;
use App\Support\Tournaments\TournamentGames;
use App\Support\Tournaments\TournamentRuleViolation;
use App\Support\Tournaments\TournamentStartVote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;

/*
 * AdminTournamentCreate (AdminTournamentCreate.dc.html + Mobile, P8a): a new
 * tournament with the format chooser. The organizer enters who plays, the
 * game and mode, the time and where; every format is estimated with
 * App\Support\Tournaments\Estimator (TOURNAMENT-FORMATS.md), one is
 * recommended, and the selected one is explained with a mini preview built
 * from the real bracket engine. The chooser's state and actions live in
 * App\Livewire\TournamentFormatChooser (the edit page shares them).
 *
 * The chooser and the results section are one island: changing an input
 * re-renders only them (and the summary island), never the page. Creating
 * saves a draft; sign-up and publishing follow on the tournament page.
 *
 * The start can be put to a vote of the entries right here (TournamentStartVote,
 * App\Livewire\Concerns\EditsStartVote; DerCaddy 2026-11-11): offered for an
 * online tournament of a game played on one evening, checked when the draft
 * is created, like on the edit page.
 *
 * The prize pot is optional and off by default (P9 scope addition,
 * App\Livewire\Concerns\EditsPrizePot): a draft with a pot is created
 * only when the pot is valid too (a wallet connection is checked live,
 * before the transaction that writes the draft), and it opens when the
 * tournament is published.
 */
new #[Title('New tournament')] #[Layout('layouts::app', ['section' => 'admin'])] class extends TournamentFormatChooser {
    use EditsPrizePot;
    use EditsStartVote;

    public string $name = '';

    public string $description = '';

    /** The start as `Y-m-d\TH:i` in the league's zone (LeagueTime). */
    public string $startsAt = '';

    public function mount(): void
    {
        Gate::authorize('create-tournaments');

        $this->startsAt = now()->addWeek()->timezone(LeagueTime::zone())->format('Y-m-d').'T19:00';
        $this->fillStartVote(null, LeagueTime::parse($this->startsAt));
        $this->options = FormatOptions::defaults($this->profile())->toArray();
        $this->fillPot(null);
    }

    protected function potTournament(): ?Tournament
    {
        return null;
    }

    /**
     * Whether the game, mode and place picked so far can put the start to a vote (TournamentStartVote::offers()):
     * online, a game played on one evening, not a score window.
     */
    public function startVoteOffered(): bool
    {
        return TournamentStartVote::offers(new Tournament(['game' => $this->profile()->game, 'mode' => $this->profile()->mode, 'on_site' => $this->stationLimit() !== null]));
    }

    /**
     * A chooser change reaches the start vote too: a game or place that does not offer it hides it, one that does
     * shows it. A chooser click renders only the islands named here, so `always: true` alone never reaches it.
     */
    protected function changed(): void
    {
        parent::changed();

        $this->renderIsland('start-vote');
    }

    public function chooserCreator(): ?User
    {
        return auth()->user();
    }

    public function create(): void
    {
        Gate::authorize('create-tournaments');

        $this->validateForm([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:1000'],
            'startsAt' => ['required', LeagueTime::rule()],
            'players' => ['required', 'integer', 'between:2,64'],
            'stations' => ['integer', 'between:1,32'],
            'gameLength' => ['nullable', 'numeric', 'between:0.5,1000'],
            'setup' => ['nullable', 'numeric', 'between:0,1000'],
            'break' => ['nullable', 'numeric', 'between:0,1000'],
            ...$this->deadlineRules(),
            // A vote the chooser no longer offers (ticked, then correspondence or on site picked) is ignored, not refused.
            ...($this->startVoteOffered() ? $this->startVoteRules() : []),
        ]);

        // Only a game the chooser offers (TournamentGames): an unknown key, Blockfill's set by hand, or Hyperbitcoinization while its
        // tournaments are off (P5c) is refused,
        // never replaced by the default game.
        if (! TournamentGames::offers($this->game)) {
            $this->addError('game', __('Pick a game from the list.'));

            return;
        }

        // Typed in the league's zone, whoever types it (the admin's own zone never applies); stored as UTC.
        $startsAt = LeagueTime::parse($this->startsAt);

        if ($startsAt->isPast()) {
            $this->addError('startsAt', __('Pick a start in the future.'));

            return;
        }

        $format = $this->format;

        if (! $this->chosenFormatRuns()) {
            $this->addError('format', __('Pick a format that can run with these settings.'));

            return;
        }

        $profile = $this->profile();

        // The wallet is asked before the transaction: its calls take up to a minute and must not hold SQLite's write lock (re-gate O1).
        if (! $this->checkNewPotWallet()) {
            return;
        }

        // The start vote: the start becomes the earliest offered start (EditsStartVote).
        $vote = $this->startVoteOffered()
            ? $this->chosenStartVote($startsAt)
            : ['starts_at' => $startsAt, 'start_options' => null, 'start_vote_until' => null];

        // The draft, its start vote and its pot are one step: a refused vote or pot creates nothing.
        try {
            $tournament = DB::transaction(function () use ($profile, $format, $vote): Tournament {
                $tournament = Tournament::query()->create([
                    'name' => $this->name,
                    'description' => trim($this->description) === '' ? null : trim($this->description),
                    'game' => $profile->game,
                    'mode' => $profile->mode,
                    'format' => $format,
                    'options' => $this->chosenOptions()->toArray(),
                    'capacity' => $this->count(),
                    ...$vote,
                    'time_window' => $this->window,
                    'on_site' => $this->stationLimit() !== null,
                    'stations' => $this->stationLimit(),
                    'times' => $this->chosenTimes(),
                    'results_mode' => TournamentResultsMode::from($this->resultsMode),
                    'status' => TournamentStatus::Draft,
                    'created_by_id' => auth()->id(),
                    ...$this->chosenDeadlines(),
                    ...$this->chosenDrawDecider(),
                    ...$this->chosenBoardVariant(),
                ]);

                // Checked on the draft as created (game, mode, place), as the edit page's TournamentEditor does.
                if ($tournament->start_options !== null) {
                    TournamentStartVote::assertValid($tournament, $tournament->start_options, $tournament->start_vote_until, null);
                }

                if ($tournament->results_mode === TournamentResultsMode::Director) {
                    $tournament->directors()->attach(User::query()->whereKey($this->directorIds)->pluck('id')->all(), ['added_by_id' => auth()->id()]);
                }

                if ($this->potEnabled && ! $this->savePot($tournament)) {
                    throw new TournamentRuleViolation('pot', $this->potError);
                }

                return $tournament;
            });
        } catch (TournamentRuleViolation $violation) {
            // The pot shows its own error; a refused vote shows its reason once, under the vote's fields (the date
            // inputs show only their own field rules).
            if ($violation->reason !== 'pot') {
                $this->addError('startVote', $violation->getMessage());
            }

            return;
        }

        session()->flash('status', __(':name was created as a draft.', ['name' => $tournament->name]));

        // Straight onto the draft, whose banner at the top holds the publish form (user, 2026-10-01).
        $this->redirectRoute('tournaments.show', $tournament, navigate: false);
    }
}; ?>

@php
    $isAdmin = (bool) auth()->user()?->can('admin');
@endphp

<x-admin.page active="tournaments" :title="__('New tournament')" :lead="__('Draft. Players see it once you publish.')" :crumbs="[[__('Tournaments'), route('admin.tournaments')]]" data-test="tournament-create">

    {{-- Order E (jury 2026-11-05, owner "E bauen"; canvas AdminTournamentForm): game, time, players and place first, then the
         format and its rules, the deadlines, name and description, the pot; the create button in a bar that stays in view. --}}
    @island(name: 'chooser-game')
        @include('pages.admin.partials.tournament-chooser', ['part' => 'game'])
    @endisland

    <section aria-labelledby="when-h" class="rv-sec" data-test="tournament-when">
        <h2 id="when-h" class="rv-h3">{{ __('When') }}</h2>
        <div class="grid items-start gap-4 @min-[900px]/admin:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)] @min-[900px]/admin:gap-6">
            <x-berlin-datetime-input model="startsAt" :label="__('Starts')" :value="$startsAt" test="create-starts-at" />
            @island(name: 'chooser-window')
                @include('pages.admin.partials.tournament-chooser', ['part' => 'window'])
            @endisland
        </div>
        {{-- The start vote: its own island, rendered with every chooser change, so it shows only where the game and the
             place allow it (an online tournament of a game played on one evening). --}}
        @island(name: 'start-vote', always: true)
            @if ($this->startVoteOffered())
                @include('pages.admin.partials.tournament-start-vote', ['testId' => 'start-vote-create'])
                <x-admin.field-error for="startVote" />
            @endif
        @endisland
    </section>

    @island(name: 'chooser-place')
        @include('pages.admin.partials.tournament-chooser', ['part' => 'place'])
    @endisland

    @island(name: 'chooser')
        @include('pages.admin.partials.tournament-chooser', ['part' => 'format'])
    @endisland

    {{-- Its own island, rendered with every chooser change (game, mode, where) and with the page (errors). --}}
    @island(name: 'deadlines', always: true)
        @include('pages.admin.partials.tournament-deadlines')
    @endisland

    <section aria-labelledby="name-h" class="rv-sec" data-test="tournament-naming">
        <h2 id="name-h" class="rv-h3">{{ __('Name and description') }}</h2>
        <label class="flex max-w-[560px] flex-col gap-1.5 text-xs text-ink-2">
            {{ __('Name') }}
            <input wire:model="name" maxlength="80" placeholder="{{ __('Blitz Night Munich') }}" data-test="tournament-name"
                   class="rv-in">
            <x-admin.field-error for="name" />
        </label>
        <label class="flex flex-col gap-1.5 text-xs text-ink-2">
            {{ __('Description (optional)') }}
            <textarea wire:model="description" maxlength="1000" rows="3" data-test="tournament-description"
                      placeholder="{{ __('What makes this one worth playing: the stakes, the stream, the after-party.') }}"
                      class="min-h-24 w-full rounded-md border border-edge bg-ground px-3 py-2.5 text-[13px] leading-normal text-ink"></textarea>
            <span class="text-ink-3">{{ __('Shown at the top of the tournament page and published with it on Nostr. Up to 1000 characters.') }}</span>
            <x-admin.field-error for="description" />
        </label>
    </section>

    @include('pages.admin.partials.prize-pot', ['potTournament' => null, 'potSave' => null])

    {{-- The save bar (order E): sticks to the bottom of the screen until the form ends, so creating is always one click away. The page
         keeps a scrolled-to error clear of it (app.css, `--save-bar-h`), stands above the phone's tab bar (`--tabbar-h`) and scrolls a field focused under it into view
         (focusin below; a field already half on screen is not scrolled by the browser itself): WCAG 2.4.11. Under 640 px of the admin
         column the summary (one line of 13 px) over the button, a row from 640 with the summary's second line (a row at 390 squeezed
         "Two Stage, 12 Spieler, …" into 159 px, 3 lines). --}}
    <div class="sticky bottom-[var(--floor-top)] z-20 flex flex-col items-stretch gap-2 rounded border border-edge bg-card px-4 py-3 shadow-[0_-12px_24px_var(--color-ground)] lg:px-6 lg:py-4 @min-[640px]/admin:flex-row @min-[640px]/admin:items-center @min-[640px]/admin:gap-3 @min-[900px]/admin:gap-4" data-save-bar x-data
             x-on:focusin.window="const r = $event.target.getBoundingClientRect(), bar = $el.getBoundingClientRect();
                 if (! $el.contains($event.target) && r.bottom > bar.top && r.top < bar.bottom) window.scrollBy({ top: r.bottom - bar.top + 16 })">
        @island(name: 'summary')
            @php
                $summaryRow = $this->evaluation->row($this->format);
                $summaryProfile = $this->profile();
            @endphp
            <span class="flex min-w-0 flex-col gap-1" data-test="tournament-summary">
                <b class="text-[13px] @min-[640px]/admin:text-sm">{{ $this->format->label() }}@if ($this->format === \App\Enums\TournamentFormat::Swiss), {{ trans_choice(':count round|:count rounds', $this->evaluation->swissRounds) }}@endif,
                    {{ $summaryProfile->entersTeams() ? trans_choice(':count team|:count teams', $this->count()) : trans_choice(':count player|:count players', $this->count()) }},
                    {{ __('about :duration', ['duration' => \App\Support\Tournaments\Estimator::format($summaryRow->total(), $summaryProfile)]) }}</b>
                <span class="hidden text-xs text-ink-2 @min-[640px]/admin:block">{{ __('Next: sign-up and sponsors on the tournament page. The format can change until sign-up closes.') }}</span>
            </span>
        @endisland
        <span class="hidden grow @min-[900px]/admin:block"></span>
        @error('format')<span class="text-[13px] text-loss" role="alert">{{ $message }}</span>@enderror
        <x-button wire:click="create" class="shrink-0 justify-center whitespace-nowrap @min-[640px]/admin:ml-auto" data-test="tournament-create-button">{{ __('Create tournament') }}</x-button>
    </div>
</x-admin.page>
