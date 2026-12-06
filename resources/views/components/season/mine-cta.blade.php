@props(['game' => null, 'mode' => null, 'opponent' => null, 'label' => null, 'variant' => 'button', 'test' => 'mine-cta'])

{{--
    "Mine Season 1" (plan "Season 1 matchmaking wizard", P5): the one way into the Season 1 wizard (/mining, the gate to
    the season), the same words and look on every page that has it. Renders nothing while no season is live.

    `game` and `mode` preselect the wizard's steps; a game that cannot mine (series, score and pong games) is left out
    of the link, so the wizard starts at its first step instead of ignoring the value. `opponent`: a User or an npub,
    preselected as the opponent (players.show, the end of a casual game). `label`: other words for the same link
    ("Challenge to :season", "Play this rated and mine"). `variant`: `button` (the primary button alone), `secondary` (the
    outlined button, beside a page's own primary action, players.show) or `strip`
    (one row with the live season's name and the button, over a game page's hero; R3: one line, 44 px target).
--}}
@php
    $season = \App\Support\SeasonChain\Seasons::live();
    $registry = app(\App\Games\GameRegistry::class);
    $minable = $game !== null && $registry->find((string) $game) !== null
        && ($game === 'chess' || $game === \App\Support\Hyper\HyperMining::GAME || $registry->isBoard((string) $game));
    $npub = $opponent instanceof \App\Models\User ? $opponent->npub : $opponent;
    $href = route('mining', array_filter([
        'game' => $minable ? $game : null,
        'mode' => $minable ? $mode : null,
        'opponent' => $npub,
    ]));
    $name = $season === null ? '' : \App\Support\Badges\BadgeCopy::season($season->slug);
    $words = $label ?? __('Mine :season', ['season' => $name]);
@endphp

@if ($season !== null)
    @if ($variant === 'strip')
        <div {{ $attributes->class('rv-card flex min-w-0 items-center gap-3 border-l-2 border-l-btc py-2 pr-2 pl-3 lg:pl-4') }} data-test="{{ $test }}-strip">
            <span class="flex min-w-0 grow items-center gap-x-3 text-[13px]">
                <span class="rv-live h-5 shrink-0"><i></i>{{ __('Live now') }}</span>
                <b class="shrink-0 whitespace-nowrap">{{ $name }}</b>
                <span class="min-w-0 truncate text-ink-2 max-md:hidden">{{ __('Every fair rated win mines the next block of the season chain.') }}</span>
            </span>
            <a href="{{ $href }}" @navigate($href) class="rv-b shrink-0" data-test="{{ $test }}"><x-icon name="mining" :size="16" class="shrink-0" />{{ $words }}</a>
        </div>
    @else
        <a href="{{ $href }}" @navigate($href) {{ $attributes->class($variant === 'secondary' ? 'rv-b2' : 'rv-b') }} data-test="{{ $test }}"><x-icon name="mining" :size="16" class="shrink-0" />{{ $words }}</a>
    @endif
@endif
