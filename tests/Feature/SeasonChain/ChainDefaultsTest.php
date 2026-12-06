<?php

/*
 * The defaults of the chain draft since 2026-11-18 (user decision): chess,
 * the board games and Hyperbitcoinization (NIP rev. 9.26, draft) mine at
 * Block 0, at 50, 30 and 20 %, each only while it is switched on. Rocket
 * League and EA Sports FC are proposals of the admin season page, and so is
 * Hyperbitcoinization for a draft or a live season from before it was
 * switched on. Nothing of a proposal is in force until the board saves it.
 */

use App\Games\GameRegistry;
use App\Models\NostrEvent;
use App\Models\SeasonParameterChange;
use App\Models\User;
use App\Support\Hyper\HyperMining;
use App\Support\Nostr\NostrKeys;
use App\Support\SeasonChain\ChainDraft;
use App\Support\SeasonChain\SeasonChains;
use App\Support\SeasonChain\SeasonParameters;
use App\Support\SeasonChain\SeasonRelease;
use App\Support\SeasonChain\SeasonReleaseRefused;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BlockliOn;
use Tests\Support\BlockspaceOn;
use Tests\Support\CheckersGame;
use Tests\Support\GoOn;
use Tests\Support\HyperOn;
use Tests\Support\NineMensMorrisOn;
use Tests\Support\TestSigner;

beforeEach(function () {
    Queue::fake();
    $this->board = User::factory()->withPubkey((new TestSigner)->pubkey)->create(['timezone' => 'UTC']);
    config(['esports.board' => [NostrKeys::hexToNpub($this->board->pubkey)], 'esports.league.nsec' => (new TestSigner)->secret, 'esports.trust.nsec' => (new TestSigner)->secret]);
});

/** Every weight key of these games in a list of weights. */
function chainDefaultsKeysOf(array $weights, string ...$games): array
{
    return array_values(array_filter(array_keys($weights), fn (string $key): bool => in_array(explode('/', $key, 2)[0], $games, true)));
}

test('with the board games and Hyperbitcoinization switched on the defaults are the numbers the user decided, and Block 0 signs them', function () {
    BlockliOn::play();
    NineMensMorrisOn::play();
    CheckersGame::play();
    HyperOn::play();
    $defaults = ChainDraft::defaults();

    expect(ChainDraft::stored())->toBeNull()
        ->and(ChainDraft::current())->toBe($defaults)
        ->and($defaults)->toBe([
            'block0_at' => null,
            'weeks' => 24,
            'supply' => 2_100_000,
            'subsidy' => 2_100,
            'eras' => 6,
            'claim_days' => 90,
            'trust_minimum' => 50,
            'message' => null,
            'weights' => [
                'chess/blitz' => 1000,
                'chess/correspondence' => 2000,
                'chess/rapid' => 1500,
                'blockli/blitz' => 1000,
                'blockli/rapid' => 1500,
                'blockli/correspondence' => 2000,
                'nine-mens-morris/correspondence' => 2000,
                'checkers/correspondence' => 2000,
                'hyperbitcoinization/live' => 1000,
                'hyperbitcoinization/correspondence' => 1000,
            ],
            'groups' => ['ea-sports-fc' => ['ea-sports-fc-26', 'ea-sports-fc-27'], 'board-games' => ['blockli', 'nine-mens-morris', 'checkers', 'blockspace', 'go-9', 'go-13', 'go-19']],
            'shares' => ['chess' => 50, 'board-games' => 30, 'hyperbitcoinization' => 20],
            'daily' => ['chess' => 5, 'board-games' => 5, 'hyperbitcoinization' => 5],
            'pairlimit' => [1, 3],
            'subtree' => 90,
            'moves' => 20,
            // NIP rev. 9.30 (user, 2026-12-06): Blockli and nine men's morris count from move 10, a same-circle pair mines once a season.
            'game_moves' => ['blockli' => 10, 'nine-mens-morris' => 10],
            'subtree_pairlimit' => 1,
        ])
        ->and(array_sum($defaults['shares']))->toBe(100)
        ->and(array_filter(ChainDraft::warnings($defaults), fn (string $warning): bool => str_contains($warning, 'The shares add up')))->toBe([])
        // Rocket League and EA Sports FC keep their rows in the form: the board can still give them a weight.
        ->and(chainDefaultsKeysOf($defaults['weights'], 'rocket-league', 'ea-sports-fc-26', 'ea-sports-fc-27'))->toBe([])
        ->and(array_keys(ChainDraft::table($defaults)))->toContain('rocket-league', 'ea-sports-fc', HyperMining::GAME)
        // Hyperbitcoinization is in the draft: nothing is left to propose.
        ->and(ChainDraft::proposal(HyperMining::GAME, $defaults))->toBeNull();

    // Six eras of 28 days in 24 weeks: a weight-1 win pays 2 100, 1 050, 525, 262, 131 and 65 sats.
    $season = SeasonParameters::fromDraft($defaults, 'pre-season', CarbonImmutable::parse('2026-11-20 19:00:00'));

    expect($season->eras())->toBe(6)
        ->and(array_map(fn (int $era): int => $season->rewardPerPlayer(1000, $era), range(1, 6)))->toBe([2100, 1050, 525, 262, 131, 65]);

    // Block 0 signs these weights, shares and daily limits, and nothing of a game that does not mine.
    $tags = SeasonRelease::parameterTags(SeasonRelease::draft(), 1_790_353_500);

    expect(array_values(array_filter($tags, fn (array $tag): bool => in_array($tag[0], ['subtree', 'moves'], true))))
        ->toBe([['subtree', '90', '1'], ['moves', '20'], ['moves', 'blockli', '10'], ['moves', 'nine-mens-morris', '10']]);

    expect(array_values(array_filter($tags, fn (array $tag): bool => in_array($tag[0], ['share', 'daily'], true))))->toBe([
        ['share', 'chess', '50'], ['share', 'board-games', '30'], ['share', 'hyperbitcoinization', '20'],
        ['daily', 'chess', '5'], ['daily', 'board-games', '5'], ['daily', 'hyperbitcoinization', '5'],
    ])
        ->and($tags)->toContain(['weight', 'hyperbitcoinization/live', '1'], ['weight', 'hyperbitcoinization/correspondence', '1'], ['weight', 'chess/blitz', '1'], ['eras', '6'], ['consensus', 'season-chain-v2'])
        ->and(array_column($tags, 0))->not->toContain('halving')
        ->and(array_filter($tags, fn (array $tag): bool => $tag[0] === 'weight' && (str_starts_with($tag[1], 'rocket-league/') || str_starts_with($tag[1], 'ea-sports-fc'))))->toBe([]);
});

test('a game that is switched off is left out of the defaults, and the draft warns about the share nobody can mine', function (bool $boards, bool $hyper, array $shares, ?string $warning) {
    if ($boards) {
        BlockliOn::play();
    }

    if ($hyper) {
        HyperOn::play();
    }

    $defaults = ChainDraft::defaults();

    expect($defaults['shares'])->toBe($shares)
        ->and($defaults['daily'])->toBe(array_fill_keys(array_keys($shares), 5))
        ->and(chainDefaultsKeysOf($defaults['weights'], HyperMining::GAME))->toBe($hyper ? ['hyperbitcoinization/live', 'hyperbitcoinization/correspondence'] : [])
        ->and(chainDefaultsKeysOf($defaults['weights'], 'blockli'))->toBe($boards ? ['blockli/blitz', 'blockli/rapid', 'blockli/correspondence'] : [])
        ->and(array_values(array_filter(ChainDraft::warnings($defaults), fn (string $line): bool => str_contains($line, 'The shares add up'))))->toBe($warning === null ? [] : [$warning]);

    // Nothing of a game that is switched off would be signed.
    $signed = array_merge(...array_map(fn (array $tag): array => in_array($tag[0], ['weight', 'share', 'daily'], true) ? [explode('/', $tag[1], 2)[0]] : [], SeasonRelease::parameterTags(SeasonRelease::draft(), 1_790_353_500)));

    expect(in_array(HyperMining::GAME, $signed, true))->toBe($hyper)
        ->and(in_array('board-games', $signed, true))->toBe($boards);
})->with([
    'board games and Hyperbitcoinization on' => [true, true, ['chess' => 50, 'board-games' => 30, 'hyperbitcoinization' => 20], null],
    'Hyperbitcoinization off' => [true, false, ['chess' => 50, 'board-games' => 30], 'The shares add up to 80 %: 20 % of the supply belong to no game and cannot be mined.'],
    'board games off' => [false, true, ['chess' => 50, 'hyperbitcoinization' => 20], 'The shares add up to 70 %: 30 % of the supply belong to no game and cannot be mined.'],
    'both off' => [false, false, ['chess' => 50], 'The shares add up to 50 %: 50 % of the supply belong to no game and cannot be mined.'],
]);

/** Production's switches of 2026-11-18: every board game and Hyperbitcoinization on. */
function chainDefaultsProductionSwitches(): void
{
    BlockliOn::play();
    NineMensMorrisOn::play();
    CheckersGame::play();
    BlockspaceOn::play();
    GoOn::play();
    HyperOn::play();
}

/** The `<game>/<mode>` and factor of every weight Block 0 would sign for these games, from the draft as it stands. */
function chainDefaultsSignedWeights(string ...$games): array
{
    $signed = [];

    foreach (SeasonRelease::parameterTags(SeasonRelease::draft(), 1_790_353_500) as $tag) {
        if ($tag[0] === 'weight' && in_array(explode('/', $tag[1], 2)[0], $games, true)) {
            $signed[$tag[1]] = $tag[2];
        }
    }

    return $signed;
}

test('with every board game switched on, Blockspace and Go have the board games\' weights in the modes each offers, Block 0 signs them, and the draft warns about none of them', function () {
    chainDefaultsProductionSwitches();
    $defaults = ChainDraft::defaults();
    $weights = [
        'blockspace/blitz' => 1000, 'blockspace/rapid' => 1500, 'blockspace/correspondence' => 2000,
        'go-9/blitz' => 1000, 'go-9/rapid' => 1500, 'go-9/correspondence' => 2000,
        'go-13/rapid' => 1500, 'go-13/correspondence' => 2000,
        'go-19/rapid' => 1500, 'go-19/correspondence' => 2000,
    ];
    $unweighted = array_values(array_filter(ChainDraft::warnings($defaults), fn (string $line): bool => str_starts_with($line, 'No weight')));

    expect(array_intersect_key($defaults['weights'], array_flip(chainDefaultsKeysOf($defaults['weights'], 'blockspace', 'go-9', 'go-13', 'go-19'))))->toBe($weights)
        ->and($defaults['shares'])->toBe(['chess' => 50, 'board-games' => 30, 'hyperbitcoinization' => 20])
        ->and($defaults['daily'])->toBe(['chess' => 5, 'board-games' => 5, 'hyperbitcoinization' => 5])
        // Point 6 with all of them in the board games' 30 %: the last era holds 9 843 sats for the key, the largest
        // block there pays 131 (weight 2, era 6), so every weight pays something and no block outgrows its era.
        ->and(ChainDraft::eraRefusal($defaults['supply'], $defaults['subsidy'], $defaults['eras'], $defaults['weights'], $defaults['shares'], $defaults['groups']))->toBeNull()
        ->and(ChainDraft::eraRefusal(20_000, $defaults['subsidy'], $defaults['eras'], $defaults['weights'], $defaults['shares'], $defaults['groups']))->toContain('sats in era 6, but that era holds only')
        ->and(chainDefaultsSignedWeights('blockspace', 'go-9', 'go-13', 'go-19'))->toBe(array_map(fn (int $milli): string => ['1000' => '1', '1500' => '1.5', '2000' => '2'][$milli], $weights))
        // The line of 2026-11-18 named ten of their modes; what is left are the series games, which stay without a weight.
        ->and($unweighted)->toBe(['No weight, so these do not mine: Rocket League 1v1, Rocket League 2v2, Rocket League 3v3, EA Sports FC 27 1v1, EA Sports FC 27 2v2, EA Sports FC 26 1v1, EA Sports FC 26 2v2, Age of Empires II: Definitive Edition 1v1, Age of Empires II: Definitive Edition 2v2, Age of Empires II: Definitive Edition 3v3.']);

    // A weight for every mode a game offers, and for no other.
    foreach (['blockspace', 'go-9', 'go-13', 'go-19'] as $game) {
        expect(chainDefaultsKeysOf($defaults['weights'], $game))->toEqualCanonicalizing(array_map(fn (string $mode): string => $game.'/'.$mode, array_keys(app(GameRegistry::class)->get($game)->modes())));
    }
});

test('Blockspace and each Go size follow their own switch: switched off, the game has no weight in the defaults and Block 0 signs none, the other board games keep theirs', function (string $off) {
    chainDefaultsProductionSwitches();
    $all = array_keys(chainDefaultsSignedWeights('blockli', 'nine-mens-morris', 'checkers', 'blockspace', 'go-9', 'go-13', 'go-19'));
    config(['esports.board_games.games.'.$off.'.enabled' => false]);
    app()->forgetInstance(GameRegistry::class);
    $defaults = ChainDraft::defaults();

    expect($all)->toHaveCount(15)
        ->and(chainDefaultsKeysOf($defaults['weights'], $off))->toBe([])
        ->and(array_keys(chainDefaultsSignedWeights('blockli', 'nine-mens-morris', 'checkers', 'blockspace', 'go-9', 'go-13', 'go-19')))
        ->toBe(array_values(array_filter($all, fn (string $key): bool => ! str_starts_with($key, $off.'/'))))
        // The share and the daily limit are the group's and stay while another board game is on.
        ->and($defaults['shares']['board-games'])->toBe(30)
        ->and($defaults['daily']['board-games'])->toBe(5)
        ->and(ChainDraft::table($defaults)['board-games'])->not->toContain($off.'/rapid');
})->with(['blockspace', 'go-9', 'go-13', 'go-19']);

test('the draft offers Rocket League and EA Sports FC as proposals; a filled-in proposal saves within the limits', function (string $which, array $weights, int $share, array $others) {
    BlockliOn::play();
    HyperOn::play();

    $proposal = ChainDraft::proposal($which, ChainDraft::defaults());

    expect(ChainDraft::proposalNames())->toContain($which)
        ->and($proposal['weights'])->toEqual($weights)
        ->and($proposal['shares'])->toBe([...$others, $which => $share])
        ->and(array_sum($proposal['shares']))->toBe(100)
        ->and($proposal['daily'])->toBe([$which => 5]);

    $page = Livewire::actingAs($this->board)->test('pages::admin.season')
        ->assertSee('data-test="'.$which.'-proposal"', false)
        ->assertSet('draftShares.'.$which, '')
        ->call('fillProposal', $which)
        ->assertSet('draftShares.'.$which, (string) $share)
        ->assertSet('draftDaily.'.$which, '5')
        ->tap(fn () => expect(ChainDraft::stored())->toBeNull())
        ->call('saveDraft')
        ->assertSet('draftError', '')
        ->assertDontSee('data-test="'.$which.'-proposal"', false);

    foreach ($weights as $key => $milli) {
        $page->assertSet('draftWeights.'.$key, SeasonRelease::factor($milli));
    }

    expect(array_intersect_key(ChainDraft::stored()['weights'], $weights))->toEqual($weights)
        ->and(ChainDraft::stored()['shares'])->toEqual([...$others, $which => $share])
        ->and(ChainDraft::stored()['daily'][$which])->toBe(5)
        ->and(ChainDraft::proposal($which, ChainDraft::current()))->toBeNull();
})->with([
    'Rocket League' => ['rocket-league', ['rocket-league/3v3' => 1000, 'rocket-league/2v2' => 1000, 'rocket-league/1v1' => 1000], 36, ['chess' => 32, 'board-games' => 19, 'hyperbitcoinization' => 13]],
    'EA Sports FC' => ['ea-sports-fc', ['ea-sports-fc-26/1v1' => 1000, 'ea-sports-fc-26/2v2' => 1000, 'ea-sports-fc-27/1v1' => 1000, 'ea-sports-fc-27/2v2' => 1000], 22, ['chess' => 39, 'board-games' => 23, 'hyperbitcoinization' => 16]],
]);

test('a draft saved while Hyperbitcoinization was switched off is offered the game as a proposal: its default numbers, the shares at 100 %', function () {
    BlockliOn::play();
    saveChainDraft(['message' => 'Block 0: every fair win is a block']);

    expect(ChainDraft::stored()['shares'])->toBe(['chess' => 50, 'board-games' => 30]);

    HyperOn::play();
    $proposal = ChainDraft::proposal(HyperMining::GAME, ChainDraft::current());

    expect($proposal)->toBe([
        'weights' => ['hyperbitcoinization/live' => 1000, 'hyperbitcoinization/correspondence' => 1000],
        'shares' => ['chess' => 50, 'board-games' => 30, 'hyperbitcoinization' => 20],
        'daily' => ['hyperbitcoinization' => 5],
    ])
        ->and(array_sum($proposal['shares']))->toBe(100);

    Livewire::actingAs($this->board)->test('pages::admin.season')
        ->assertSee('data-test="hyperbitcoinization-proposal"', false)
        ->call('fillProposal', HyperMining::GAME)
        ->assertSet('draftWeights.hyperbitcoinization/live', '1')
        ->assertSet('draftShares.hyperbitcoinization', '20')
        ->assertSet('draftShares.chess', '50')
        ->assertSet('draftDaily.hyperbitcoinization', '5')
        ->call('saveDraft')
        ->assertSet('draftError', '')
        ->assertDontSee('data-test="hyperbitcoinization-proposal"', false);

    expect(ChainDraft::stored()['shares'])->toEqual(['chess' => 50, 'board-games' => 30, 'hyperbitcoinization' => 20])
        ->and(ChainDraft::stored()['weights']['hyperbitcoinization/correspondence'])->toBe(1000)
        ->and(ChainDraft::proposal(HyperMining::GAME, ChainDraft::current()))->toBeNull();
});

test('while Hyperbitcoinization is switched off, neither the draft nor a live season offers its proposal', function () {
    expect(ChainDraft::proposal(HyperMining::GAME, ChainDraft::defaults()))->toBeNull();

    Livewire::actingAs($this->board)->test('pages::admin.season')
        ->assertDontSee('data-test="hyperbitcoinization-proposal"', false)
        ->call('fillProposal', HyperMining::GAME)
        ->assertSet('draftWeights.chess/blitz', '1');

    openSeason();

    Livewire::actingAs($this->board)->test('pages::admin.season')
        ->assertDontSee('data-test="hyperbitcoinization-change-proposal"', false);
});

test('a live season released without Hyperbitcoinization cannot take it in: the page offers no proposal and no share field, and a weight for it is refused', function () {
    BlockliOn::play();
    HyperOn::play();
    // A season released while the game was switched off: chess and the board games alone.
    $defaults = ChainDraft::defaults();
    $season = openSeason(['parameters' => [...$defaults, 'weights' => array_diff_key($defaults['weights'], config('season.chain.hyperbitcoinization_proposal.weights')), 'shares' => ['chess' => 60, 'board-games' => 40], 'daily' => ['chess' => 5, 'board-games' => 5]]]);

    expect(HyperMining::weight('live'))->toBe(0);

    // Mutation: the share inputs put back into the change form turn `change-share-` red; the join proposal put back
    // turns its hook red.
    $page = Livewire::actingAs($this->board)->test('pages::admin.season')
        ->assertDontSee('data-test="hyperbitcoinization-change-proposal"', false)
        ->assertDontSee('data-test="change-share-', false)
        ->assertSee('data-test="shares-fixed"', false)
        ->assertSee('Shares of the supply, fixed at Block 0: Chess 60 %, Board games 40 %.')
        ->assertSet('weights.hyperbitcoinization/live', '')
        ->set('weights.hyperbitcoinization/live', '1')
        ->set('daily.hyperbitcoinization', '5')
        ->set('reason', 'Hyperbitcoinization joins the season.')
        ->call('saveChange')
        ->assertSet('changeError', 'Hyperbitcoinization has no share in this season. The shares are fixed at Block 0, so it can mine from the next season on.');

    expect(array_key_exists('shares', $page->instance()->all()))->toBeFalse();

    // Past the page: the rule itself refuses a change that names a share.
    expect(fn () => app(SeasonChains::class)->changeParameters($this->board, ['shares' => ['chess' => 48, 'board-games' => 32, 'hyperbitcoinization' => 20]], 'Hyperbitcoinization joins the season.', CarbonImmutable::now()))
        ->toThrow(SeasonReleaseRefused::class, 'Only weights, daily limits, pairing limits, the trust circle and the minimum moves can change during a season. The shares are fixed at Block 0.');

    expect(SeasonParameterChange::query()->count())->toBe(0)
        ->and(HyperMining::weight('live'))->toBe(0)
        ->and(NostrEvent::query()->where('kind', SeasonChains::PARAMETER_CHANGE)->count())->toBe(0)
        ->and($season->refresh()->chainParameters()->inForceAt(now()->toImmutable())->shares)->toBe(['chess' => 60, 'board-games' => 40]);
});
