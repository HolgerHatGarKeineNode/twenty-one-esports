<?php

use App\Models\User;
use App\Support\Badges\BadgeCopy;
use App\Support\PageMeta;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\Seasons;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/*
 * The landing of a Nostr opponent invite (plan "Season 1 matchmaking wizard", P5): the note a player posts from the
 * wizard ("Add me as an opponent, then we mine Season 1 together", SharePosts type `opponent-invite`; the nudge of one
 * player is a private message since 2026-12-06) links here. A signed-in reader adds the inviter as an opponent with one tap (the existing
 * livewire:opponent-button, signed in the browser) and goes on into the wizard with the inviter preselected
 * (/mining?opponent=<npub>). A guest logs in right here first and comes back to this page (url.intended,
 * NostrLoginController). The inviter's own view says the link is theirs.
 *
 * Never indexed: the page is one player's invite, not a public page (template T8, as the invite landing /i/{code}).
 */
new #[Layout('layouts::app', ['section' => 'mining'])] class extends Component
{
    #[Locked]
    public int $inviterId;

    public function mount(string $npub): void
    {
        $this->inviterId = User::query()->where('npub', $npub)->whereNotNull('pubkey')->firstOrFail()->id;

        // A guest who logs in here comes back to this invite, not to the start page.
        if (! auth()->check()) {
            session()->put('url.intended', route('mining.invite', $npub));
        }
    }

    #[Computed]
    public function inviter(): User
    {
        return User::query()->findOrFail($this->inviterId);
    }

    /**
     * Where the signed-in reader stands with the inviter (Opponents::relation()): `none` before the add, `listed` while
     * the inviter has not listed back, `lists-you` when the inviter lists the reader already, `mutual` once both do.
     */
    #[Computed]
    public function relation(): string
    {
        $viewer = auth()->user();

        return $viewer instanceof User && $viewer->id !== $this->inviterId ? app(Opponents::class)->relation($viewer, $this->inviter) : 'none';
    }

    /** The add in the opponent button changes the steps: render again. */
    #[On('opponent-list-changed')]
    public function listsChanged(): void
    {
        unset($this->relation);
    }

    public function seasonName(): string
    {
        return BadgeCopy::season(Seasons::live()?->slug ?? Seasons::latest()?->slug ?? 'pre-season');
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $title = __(':name invites you to mine :season', ['name' => $this->inviter->displayName(), 'season' => $this->seasonName()]);
        $view->title($title);

        $meta = app(PageMeta::class);
        $meta->noindex = true;
        $meta->title = $title;
        $meta->description = __('Add each other as opponents, then every fair rated win between you mines a block of the season chain.');
        $meta->url = route('mining.invite', $this->inviter->npub);
        $meta->card(fn () => \App\Support\Cards\PageCard::page('mining'));
    }
}; ?>

@php
    $viewer = auth()->user();
    $inviter = $this->inviter;
    $name = $inviter->displayName();
    $own = $viewer instanceof User && $viewer->id === $inviter->id;
    $wizard = route('mining', ['opponent' => $inviter->npub]);
    $relation = $own ? 'none' : $this->relation;
    $added = in_array($relation, ['listed', 'mutual'], true);
@endphp

<div class="flex grow flex-col items-center px-4 pt-6 pb-10 lg:px-12 lg:pt-12" data-test="mining-invite" data-state="{{ $own ? 'own' : ($viewer instanceof User ? 'player' : 'guest') }}">
    <section class="rv-card flex w-full max-w-[560px] flex-col gap-4 p-4 lg:p-6" aria-labelledby="mining-invite-h">
        <div class="flex min-w-0 items-center gap-3">
            <x-avatar :user="$inviter" :size="48" class="shrink-0 rounded-[4px]" />
            <span class="flex min-w-0 flex-col gap-0.5">
                <span class="text-xs text-ink-2">{{ $own ? __('Your invite') : __('Invite from') }}</span>
                <b class="truncate text-[15px]" data-test="mining-invite-name">{{ $name }}</b>
            </span>
        </div>

        <h1 id="mining-invite-h" class="rv-h2 [overflow-wrap:anywhere]">{{ $own ? __('Your invite to :season', ['season' => $this->seasonName()]) : __(':name wants to mine :season with you', ['name' => $name, 'season' => $this->seasonName()]) }}</h1>

        {{-- The two steps, as chips, not a paragraph; they tick off as the reader and the inviter list each other (P6 jury, finding 4). --}}
        <ol class="m-0 flex list-none flex-wrap gap-2 p-0 text-[13px]" aria-label="{{ __('How it works') }}" data-test="mining-invite-steps" data-relation="{{ $relation }}">
            <li @class(['inline-flex min-h-9 items-center gap-2 rounded-[4px] border px-3 py-1.5', 'border-win-ring' => $added, 'border-line' => ! $added]) data-test="mining-invite-step-add" data-done="{{ $added ? 'true' : 'false' }}">
                <x-icon :name="$added ? 'check' : 'user'" :size="14" @class(['shrink-0', 'text-win' => $added, 'text-btc' => ! $added]) />{{ __('Add each other as opponents') }}
            </li>
            <li @class(['inline-flex min-h-9 min-w-0 items-center gap-2 rounded-[4px] border px-3 py-1.5 leading-snug', 'border-win-ring' => $relation === 'mutual', 'border-btc' => $relation === 'listed', 'border-line' => ! in_array($relation, ['mutual', 'listed'], true)]) data-test="mining-invite-step-mine">
                @if ($relation === 'mutual')
                    <x-icon name="check" :size="14" class="shrink-0 text-win" />{{ __('You can mine together') }}
                @elseif ($relation === 'listed')
                    <x-icon name="clock" :size="14" class="shrink-0 text-btc" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ __('Now waiting for :name', ['name' => $name]) }}</span>
                @else
                    <x-icon name="mining" :size="14" class="shrink-0 text-btc" /><span class="min-w-0 [overflow-wrap:anywhere]">{{ __('Play rated, mine the next block') }}</span>
                @endif
            </li>
        </ol>

        @if ($own)
            <p class="m-0 text-[13px] text-ink-2" data-test="mining-invite-own">{{ __('Players who open this link can add you as an opponent with one tap.') }}</p>
            <a href="{{ route('mining') }}" @navigate(route('mining')) class="rv-b self-start" data-test="mining-invite-wizard">{{ __('Open the wizard') }}</a>
        @elseif ($viewer instanceof User)
            {{-- The add is the one primary until both list each other; then the wizard is. --}}
            <livewire:opponent-button :player="$inviter" :inline="true" :primary="true" :key="'mining-invite-'.$inviter->id" />
            <a href="{{ $wizard }}" @navigate($wizard) @class(['self-start', 'rv-b' => $relation === 'mutual', 'rv-b2' => $relation !== 'mutual']) data-test="mining-invite-wizard" data-look="{{ $relation === 'mutual' ? 'primary' : 'secondary' }}"><x-icon name="mining" :size="16" class="shrink-0" />{{ __('On to the wizard') }}</a>
        @else
            {{-- Guest: log in here first; the login comes back to this page (url.intended). --}}
            <div data-test="mining-invite-login"><x-nostr-login class="flex flex-col gap-3">
                <b class="text-[13px]">{{ __('Log in first, then add :name with one tap', ['name' => $name]) }}</b>
                <button type="button" x-on:click="loginWithGoogle()" x-bind:disabled="busy" class="rv-b w-full justify-start" data-test="login-google"><x-icon name="google" />{{ __('Continue with Google') }}</button>
                <button type="button" x-on:click="loginWithNostr()" x-bind:disabled="busy" class="rv-b2 w-full justify-start" data-test="login-nostr"><x-icon name="key" :size="18" />{{ __('Continue with Nostr') }}</button>
                <span class="flex items-center gap-1.5 text-xs text-btc-hi" role="status" x-show="busy" x-cloak>{{ __('Waiting for your confirmation') }}</span>
                <p class="m-0 text-[13px] text-loss" role="alert" x-show="error" x-text="error" x-cloak></p>
            </x-nostr-login></div>
        @endif
    </section>
</div>
