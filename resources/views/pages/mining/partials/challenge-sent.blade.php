{{--
    The challenge the wizard sent in place (⚡mining challenge()): to whom, how long it stays open, and one quiet link to
    where it is answered and played. `invite`: live chess, open for minutes, accepted in the chess lobby (the match dock
    shows the game on every page once it starts); `daily`: chess one move a day; `board`: a board game by correspondence.

    @var array{npub: string, name: string, kind: string, game: string, open: int} $sent
    @var bool $phone the sticky bar above the tab bar (one tight block) instead of the start card
--}}
@php
    [$line, $href, $link] = match ($sent['kind']) {
        'invite' => [__('Challenge sent to :name · open for :minutes min', ['name' => $sent['name'], 'minutes' => max(1, intdiv($sent['open'], 60))]), route('chess.lobby'), __('Chess lobby')],
        'board' => [__('Challenge sent to :name · :hours h to accept', ['name' => $sent['name'], 'hours' => $sent['open']]), route('board.correspondence', $sent['game']), __(':game correspondence', ['game' => \App\Support\GameNames::game($sent['game'])])],
        default => [__('Challenge sent to :name · :hours h to accept', ['name' => $sent['name'], 'hours' => $sent['open']]), route('me.correspondence'), __('Your correspondence games')],
    };
@endphp
<div role="status" @class(['flex min-w-0 flex-col gap-1 rounded-[4px] border border-win-ring bg-win-tint', 'px-3 py-2' => $phone, 'px-4 py-3' => ! $phone]) data-test="wizard-sent" data-kind="{{ $sent['kind'] }}">
    <b class="inline-flex min-w-0 items-start gap-2 text-[13px] text-win [overflow-wrap:anywhere]"><x-icon name="check" :size="16" class="mt-px shrink-0" />{{ $line }}</b>
    <a href="{{ $href }}" class="rv-lk inline-flex min-h-11 items-center self-start text-xs" data-test="wizard-sent-link">{{ $link }}</a>
</div>
