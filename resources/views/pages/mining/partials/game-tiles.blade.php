{{--
    The game tiles of the /mining wizard: every game that mines now with what a win pays (R13, the lobbies' figures), and
    one tile for the series games. `$pick` true: each tile picks its game (the wizard's first step). False: the tiles are
    the goal of a guest or a player who is not Trusted yet, so they pick nothing and their covers stand back.

    @var list<array{slug: string, name: string, kind: string, modes: array<string, int>, max: int}> $games
    @var list<string> $series
    @var bool $pick
--}}
@php $sats = fn (int $value): string => \App\Support\PreSeason::formatSats($value); @endphp
<ul class="m-0 grid list-none grid-cols-2 gap-3 p-0 md:grid-cols-3 xl:grid-cols-5" data-test="wizard-game-tiles" data-pick="{{ $pick ? 'true' : 'false' }}">
    @foreach ($games as $game)
        <li class="flex min-w-0" wire:key="wizard-game-{{ $game['slug'] }}">
            @if ($pick)
                <button type="button" wire:click="pickGame('{{ $game['slug'] }}')" class="flex w-full min-w-0 cursor-pointer flex-col overflow-hidden rounded-[4px] border border-line bg-card text-left hover:border-btc" data-test="wizard-game" data-game="{{ $game['slug'] }}">
            @else
                <span class="flex w-full min-w-0 flex-col overflow-hidden rounded-[4px] border border-line bg-card" data-test="wizard-goal-game" data-game="{{ $game['slug'] }}">
            @endif
                <x-game-cover :game="$game['slug']" size="thumb" @class(['aspect-video h-auto w-full object-cover', 'opacity-50 grayscale' => ! $pick]) />
                <span class="flex min-w-0 flex-col gap-0.5 p-2.5">
                    <b class="truncate text-[13px]">{{ $game['name'] }}</b>
                    <span @class(['truncate text-xs tabular-nums', 'text-btc-hi' => $pick, 'text-ink-2' => ! $pick])>{{ count($game['modes']) > 1 ? __('up to :sats sats', ['sats' => $sats($game['max'])]) : __(':sats sats', ['sats' => $sats($game['max'])]) }}</span>
                </span>
            @if ($pick)
                </button>
            @else
                </span>
            @endif
        </li>
    @endforeach
    @if ($series !== [])
        <li class="flex min-w-0" data-test="wizard-series" title="{{ implode(', ', $series) }}">
            <span class="flex min-h-24 w-full items-center justify-center rounded-[4px] border border-dashed border-line p-3 text-center text-xs text-ink-2">{{ __('Series games do not mine yet') }}</span>
        </li>
    @endif
</ul>
