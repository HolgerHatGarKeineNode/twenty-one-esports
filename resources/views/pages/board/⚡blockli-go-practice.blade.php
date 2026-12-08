<?php

use App\Games\BlockliGo;
use App\Games\GameRegistry;
use App\Livewire\Concerns\JudgesPractice;
use App\Support\Board\BlockliGoLabels;
use App\Support\Board\BlockliGoPractice;
use App\Support\Cards\PageCard;
use App\Support\GameNames;
use App\Support\PageMeta;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/*
 * Blockli Go practice against bots, as Blockli's and Go's: seven short lessons on the board (setting up, a move and its
 * block, closing off an area, shutting a pawn in, the end and the count, the block breaker, a short game), then three
 * bots, the Hodler (takes what looks biggest right now), the Miner (looks at the answer too) and the Whale (thinks
 * several moves ahead), with or without the block breaker. For guests too; nothing is stored, nothing counts.
 *
 * The game lives in the browser (resources/js/blockli-go/practice.js) and plays on the league's own board (boardGame.js,
 * its `source`): the same squares, wall input and bar as a real game. The page keeps no game: `play` and `open`
 * (App\Livewire\Concerns\JudgesPractice) are a judge without memory, they get the position the browser holds and answer
 * by BlockliGoRules (App\Support\Board\BlockliGoPractice). The bots and the tips run in the browser on its own engine.
 * The view is the one of every board game's practice (<x-board.practice>).
 *
 * Only while Blockli Go is switched on (the lobby's tile leads here); 404 otherwise.
 */
new #[Layout('layouts::app', ['scripts' => ['resources/js/blockli-go/practice.js']])] class extends Component
{
    use JudgesPractice;

    #[Locked]
    public string $slug = BlockliGo::SLUG;

    public function mount(): void
    {
        abort_unless(app(GameRegistry::class)->isBoard(BlockliGo::SLUG), 404);
    }

    public function rendering(\Illuminate\View\View $view): void
    {
        $name = GameNames::game($this->slug);
        $title = __(':game · Practice', ['game' => $name]);
        $view->title($title);
        app(PageMeta::class)->describe($title, __('Learn :game in seven short lessons on the board, then play three bots, with small tips on the way. Nothing here counts for the ladder.', ['game' => $name]))
            ->card(fn () => PageCard::page('board.'.$this->slug));
    }

    protected function practice(): BlockliGoPractice
    {
        return app(BlockliGoPractice::class);
    }

    /**
     * What Blockli Go's practice has of its own for the practice script (JudgesPractice::practiceConfig()), and the
     * start of a bot game with and without the block breaker.
     *
     * @return array<string, mixed>
     */
    protected function config(): array
    {
        $practice = $this->practice();
        // The forms for one and for more, filled in the browser (:count).
        $squares = [trans_choice(':count square|:count squares', 1, ['count' => ':count']), trans_choice(':count square|:count squares', 2, ['count' => ':count'])];

        return [
            ...$this->practiceConfig(
                BlockliGoPractice::LESSONS,
                fn (array $lesson): array => ['min' => $lesson['min'] ?? null, 'max' => $lesson['max'] ?? null],
                [
                    'hodler' => __('Looks only at his own move and takes what looks biggest right now.'),
                    'miner' => __('Looks at your best answer too before he moves.'),
                    'whale' => __('Thinks many moves ahead. Few beat him.'),
                ],
                [
                    'squares' => $squares,
                    'result' => ['won' => __('You beat :name, :mine to :theirs!'), 'lost' => __(':name wins this one, :theirs to :mine.')],
                    // The tips that come up by themselves (resources/js/blockli-go/tips.js autoTip); :name is the bot.
                    'tips' => [
                        'sealed' => __(':name closed off :squares for himself.'),
                        'threat' => __('Careful: with his next move :name can close off :squares. Get there first, or keep him out with a block.'),
                        'broke' => __(':name used his block breaker. He has no break left.'),
                        'gift' => __('That block closed off :squares for :name, not for you.'),
                        'closed' => __('Well done: :squares closed off for you.'),
                        'cluster' => __('Two pawns side by side claim little more than one. Spread them out.'),
                    ],
                    // The tip button (tips.js adviceFor): first what kind of move fits, then where; never the move itself.
                    'advice' => [
                        'place' => __('Place your pawn where much of the board is still open, away from your other pawns.'),
                        'placeMore' => __('Look :where.'),
                        'end' => __('You can end the game now, with more squares than :name.'),
                        'endMore' => __('Look :where.'),
                        'break' => __('Your block breaker pays now.'),
                        'breakMore' => __('Look :where.'),
                        'seal' => __('You can close off an area for yourself now.'),
                        'sealMore' => __('Look :where: it is worth :squares.'),
                        'cut' => __('Keep :name out: a block can close his way into open space.'),
                        'cutMore' => __('Look :where.'),
                        'big' => __('Claim open space: move where much is still open and nearer to you than to :name.'),
                        'bigMore' => __('The biggest move is :where.'),
                        'areas' => [
                            'upperLeft' => __('in the upper left corner'), 'upperSide' => __('on the upper side'), 'upperRight' => __('in the upper right corner'),
                            'leftSide' => __('on the left side'), 'centre' => __('in the centre'), 'rightSide' => __('on the right side'),
                            'lowerLeft' => __('in the lower left corner'), 'lowerSide' => __('on the lower side'), 'lowerRight' => __('in the lower right corner'),
                        ],
                    ],
                ],
                BlockliGoLabels::board(),
            ),
            'starts' => array_map(fn (string $position): array => ['position' => $position, 'view' => $practice->open($position)], BlockliGoPractice::STARTS),
        ];
    }
}; ?>

<x-board.practice :slug="$slug" :config="$this->config()" data="blockliGoPractice" :title="__(':game · Practice', ['game' => GameNames::game($slug)])"
                  :first="__('Who starts?')" :note="__('Practice games are not stored and count for nothing.')">
    <x-slot:credit><x-game-credit :game="$slug" /></x-slot:credit>

    {{-- The squares each side has closed off, and the block breaker's breaks left, as beside a game's board. --}}
    <x-slot:underBoard>
        <div class="flex flex-col gap-1" x-cloak x-show="!(mode === 'bots' && stage === 'pick')" data-test="practice-count">
            <p class="m-0 text-[13px] font-bold text-ink tabular-nums" x-show="territory" x-text="territory" data-test="territory"></p>
            <p class="m-0 text-[13px] text-ink-2 tabular-nums" x-show="mode === 'bots' && breakers" x-text="breakers" data-test="breakers"></p>
        </div>
    </x-slot:underBoard>

    {{-- With or without the block breaker, before "Play". --}}
    <x-slot:pick>
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-[13px] text-ink-2" id="variant-h">{{ __('Block breaker') }}</span>
            <div role="group" aria-labelledby="variant-h" class="flex gap-1 rounded-md bg-well p-1" data-test="practice-variant">
                <button type="button" class="h-11 cursor-pointer rounded-[4px] px-3 text-[13px]" :class="variant === 'breaker' ? 'bg-btc-press font-bold text-btc-hi' : 'text-ink-2'"
                        :aria-pressed="(variant === 'breaker').toString()" x-on:click="setVariant('breaker')" data-test="variant-breaker">{{ __('With') }}</button>
                <button type="button" class="h-11 cursor-pointer rounded-[4px] px-3 text-[13px]" :class="variant === 'plain' ? 'bg-btc-press font-bold text-btc-hi' : 'text-ink-2'"
                        :aria-pressed="(variant === 'plain').toString()" x-on:click="setVariant('plain')" data-test="variant-plain">{{ __('Without') }}</button>
            </div>
        </div>
    </x-slot:pick>

    {{-- The wall input, as on a game's page: what to tap next, Cancel and Confirm; on a phone a bar fixed at the bottom. --}}
    <template x-if="layout.input === 'walls' && color && state.status === 'active' && (mode !== 'learn' || lessonState !== 'done')">
        <x-board.input-bar name="wall-input" status="wall-hint" stacked tone="['text-ink-2']">
            <div class="flex shrink-0 gap-2 lg:w-full">
                <button type="button" class="inline-flex h-11 grow cursor-pointer items-center justify-center rounded-md border border-edge px-3 text-[13px] whitespace-nowrap text-ink btn-s hover:text-ink disabled:cursor-default disabled:opacity-50"
                        x-bind:disabled="clicks.length === 0" x-on:click="cancelWalls()" aria-keyshortcuts="Escape" data-test="cancel-move">{{ __('Cancel') }}</button>
                <button type="button" class="inline-flex h-11 grow cursor-pointer items-center justify-center rounded-md bg-btc px-3 text-[13px] font-bold whitespace-nowrap text-on-btc btn-p hover:text-on-btc disabled:cursor-default disabled:opacity-50"
                        x-bind:disabled="!proposal || !canMove" x-on:click="confirmWalls()" data-test="confirm-move">{{ __('Confirm') }}</button>
            </div>
        </x-board.input-bar>
    </template>
</x-board.practice>
