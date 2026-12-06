<?php

/*
| /mining, the Season 1 wizard (plan "Season 1 matchmaking wizard", P4): game, mode and opponent, every
| opponent with the verdict of RatedPairCheck and the one way out of a block, the start of the rated
| match, the empty states (guest, not Trusted, no mutual opponent, all blocked), the URL preselect and
| the privacy of another player's rank. Real trust facts and real rated Blockli games, as in
| RatedPairCheckTest; the season chain that stood here is /mining/chain (MiningPageTest).
*/

use App\Enums\ClanRole;
use App\Games\Blockli;
use App\Games\GameRegistry;
use App\Models\BoardGame;
use App\Models\Clan;
use App\Models\ClanMember;
use App\Models\NostrEvent;
use App\Models\TrustRank;
use App\Models\TrustRun;
use App\Models\User;
use App\Support\Board\BlockliRules;
use App\Support\Board\BoardGameService;
use App\Support\Board\RatedBoard;
use App\Support\Nostr\NostrKeys;
use App\Support\Nostr\SignedEvent;
use App\Support\SeasonChain\ChainDraft;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\SeasonChains;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\BlockliOn;
use Tests\Support\HyperOn;
use Tests\Support\TestSigner;

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    config(['esports.fair_play.profile_standard.enabled' => false, 'esports.chess.rated_queue' => true, 'esports.board_games.rated_queue' => true]);
    BlockliOn::play();
});

/**
 * A live season with a trust run and a board admin; Blockli counts from move 1, so two plies decide.
 *
 * @param  array<string, mixed>  $changes  a parameter change in force from now on
 * @param  array<string, mixed>  $season  attributes of the season (its genesis parameters)
 */
function miningWizardSeason(array $changes = [], array $season = []): void
{
    $live = openSeason($season);
    $admin = User::factory()->create();
    config(['esports.board' => [NostrKeys::hexToNpub($admin->pubkey)]]);
    app(SeasonChains::class)->changeParameters($admin, ['game_moves' => ['blockli' => 1], ...$changes], 'Test.', CarbonImmutable::now());

    $trust = new TestSigner;
    $anchors = NostrEvent::fromSigned(SignedEvent::fromInput($trust->sign(30000, [['d', 'esports/x/anchors'], ['alt', 'anchors']])));
    test()->trustRun = TrustRun::query()->create(['season_id' => $live->id, 'trust_pubkey' => $trust->pubkey, 'anchor_list_nostr_event_id' => $anchors->id,
        'anchors' => 0, 'lists' => 0, 'ranked' => 0, 'published' => 0, 'computed_at' => now()]);
    test()->trust = $trust;
    test()->travel(1)->seconds();
}

/**
 * @param  array{0: string, 1: int}|null  $anchor
 * @return array{0: User, 1: TestSigner}
 */
function miningWizardPlayer(string $name, int $rank = 80, ?array $anchor = null): array
{
    $signer = new TestSigner;
    $user = User::factory()->withPubkey($signer->pubkey)->create(['name' => $name]);
    $assertion = NostrEvent::fromSigned(SignedEvent::fromInput(test()->trust->sign(30382, [['d', $user->pubkey], ['p', $user->pubkey], ['rank', (string) $rank], ['alt', 'rank']])));
    TrustRank::query()->create(['pubkey' => $user->pubkey, 'rank' => $rank, 'raw' => 1.0, 'anchor' => $anchor[0] ?? null, 'anchor_share' => $anchor[1] ?? null,
        'anchor_list_event_id' => test()->trustRun->anchor_list_nostr_event_id, 'trust_run_id' => test()->trustRun->id, 'nostr_event_id' => $assertion->id, 'event_id' => $assertion->event_id]);

    return [$user, $signer];
}

function miningWizardAdds(array $player, array $opponent): void
{
    $opponents = app(Opponents::class);
    $opponents->add($player[0], $opponent[0], $player[1]->signTemplates($opponents->prepareAdd($player[0], $opponent[0])));
    test()->travel(1)->seconds();
}

function miningWizardMutual(array $a, array $b): void
{
    miningWizardAdds($a, $b);
    miningWizardAdds($b, $a);
}

/** A rated Blockli blitz game as the rated queue pins it: two plies, then $loser resigns. */
function miningWizardPlay(User $winner, User $loser): BoardGame
{
    $service = app(BoardGameService::class);
    $game = $service->start(Blockli::SLUG, $winner, $loser, 'blitz', ratedGate: app(RatedBoard::class)->pin($winner, $loser));
    $rules = new BlockliRules;

    foreach ([1, 2] as $ply) {
        $game = $service->move($game->refresh(), $game->player($game->turn), $rules->legalMoves($rules->deserialize($game->position))[0], $ply);
    }

    $game = $service->resign($game->refresh(), $loser)->refresh();
    test()->travel(1)->seconds();

    return $game;
}

/** The wizard as $viewer sees it with Blockli blitz (or the given query) chosen. */
function miningWizardOpen(User $viewer, array $query = ['game' => Blockli::SLUG, 'mode' => 'blitz']): TestResponse
{
    return test()->actingAs($viewer)->get(route('mining', $query))->assertOk();
}

/** The opponent card of $opponent: its status, reason and way out as rendered. @return array{status: string, reason: string, action: string, html: string} */
function miningWizardCard(string $html, User $opponent): array
{
    $start = strpos($html, 'data-npub="'.$opponent->npub.'"');
    expect($start)->not->toBeFalse();
    $open = strrpos(substr($html, 0, $start), '<article');
    $card = substr($html, $open, strpos($html, '</article>', $start) - $open);
    preg_match('/data-status="([^"]*)"/', $card, $status);
    preg_match('/data-reason="([^"]*)"/', $card, $reason);
    preg_match('/data-test="wizard-way-out" data-action="([^"]*)"/', $card, $action);

    return ['status' => $status[1], 'reason' => $reason[1], 'action' => $action[1], 'html' => $card];
}

test('the wizard: a guest sees the login card, and the page survives a roundtrip', function () {
    miningWizardSeason();

    $this->get(route('mining'))->assertOk()
        ->assertSee('data-state="guest"', false)->assertSee('data-empty="guest"', false)
        ->assertSee(route('login'), false)->assertDontSee('data-test="wizard-games"', false);

    Livewire::test('pages::mining')->call('$refresh')->assertOk()->assertSee('data-empty="guest"', false);
});

test('the wizard: a player below the minimum sees his rank against it and the ways up, no game tiles', function () {
    miningWizardSeason();
    [$ana] = miningWizardPlayer('ana', 40);

    miningWizardOpen($ana, [])
        ->assertSee('data-state="not-trusted"', false)->assertSee('data-empty="not-trusted"', false)
        ->assertSee('Rank 40 · Trusted from 50')->assertSee('not Trusted yet')
        ->assertSee(route('settings.opponents').'#trust', false)->assertSee('data-type="opponent-invite"', false)
        ->assertDontSee('data-test="wizard-games"', false);
});

test('the wizard: the path strip counts the mutual list and the open requests', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo, $dan] = [miningWizardPlayer('ana'), miningWizardPlayer('ben'), miningWizardPlayer('cleo'), miningWizardPlayer('dan')];
    miningWizardMutual($ana, $ben);
    miningWizardAdds($ana, $cleo);
    miningWizardAdds($dan, $ana);

    $html = miningWizardOpen($ana[0], [])->assertSee('Rank 80 · Trusted from 50')->getContent();

    expect($html)->toMatch('/data-test="wizard-path-list".*?1 mutual.*?of 2/s')
        ->and($html)->toMatch('/data-test="wizard-path-requests".*?1 open/s');
});

test('the wizard: the game tiles are the games that mine with their sats, and one tile for the series games', function () {
    miningWizardSeason();
    [$ana] = miningWizardPlayer('ana');

    $html = miningWizardOpen($ana, [])->assertSee('data-test="wizard-series"', false)->assertSee('Series games do not mine yet')->getContent();
    preg_match_all('/data-test="wizard-game" data-game="([^"]+)"/', $html, $games);

    expect($games[1])->toBe(['chess', 'blockli'])
        ->and($html)->toMatch('/data-game="chess".*?up to [\d,.]+ sats/s');
});

test('the wizard: a game with several modes asks for the mode, and the mode shows its sats and move minimum', function () {
    miningWizardSeason(['game_moves' => ['blockli' => 12]]);
    [$ana] = miningWizardPlayer('ana');

    Livewire::actingAs($ana)->test('pages::mining')
        ->call('pickGame', Blockli::SLUG)->assertSet('game', Blockli::SLUG)->assertSet('mode', null)
        ->assertSee('data-test="wizard-modes"', false)->assertSee('counts from move 12')
        ->call('pickMode', 'blitz')->assertSet('mode', 'blitz')->assertSee('data-test="wizard-opponents"', false)
        ->call('change', 'game')->assertSet('game', null)->assertSet('mode', null)->assertSee('data-test="wizard-games"', false)
        ->call('pickGame', 'not-a-game')->assertSet('game', null)
        ->call('$refresh')->assertOk();
});

test('the wizard: every verdict shows as its card with the one way out', function (Closure $arrange, string $status, string $reason, string $action, string $label) {
    miningWizardSeason(['subtree_pairlimit' => 1, 'daily' => ['board-games' => 1]]);
    $ana = miningWizardPlayer('ana', 80, ['root-a', 100]);
    $ben = miningWizardPlayer('ben', 80, ['root-b', 100]);
    $arrange($ana, $ben);

    $card = miningWizardCard(miningWizardOpen($ana[0])->getContent(), $ben[0]);

    expect([$card['status'], $card['reason'], $card['action']])->toBe([$status, $reason, $action])
        ->and($card['html'])->toContain(e($label));
})->with([
    'fits' => [fn ($ana, $ben) => miningWizardMutual($ana, $ben), 'fits', '', 'start', 'Fits'],
    'fits once (same circle, its block free)' => [function ($ana, $ben) {
        TrustRank::query()->where('pubkey', $ben[0]->pubkey)->update(['anchor' => 'root-a']);
        miningWizardMutual($ana, $ben);
    }, 'fits-once', '', 'start', 'Same circle, 1 block this season'],
    'waiting for the opponent' => [fn ($ana, $ben) => miningWizardAdds($ana, $ben), 'blocked', 'not-connected', 'nudge', 'Waiting for ben'],
    'the opponent asked you' => [fn ($ana, $ben) => miningWizardAdds($ben, $ana), 'blocked', 'not-connected', 'opponent-button', 'ben asked you'],
    'on neither list' => [function ($ana, $ben) {
        miningWizardPlay($ana[0], $ben[0]);
        test()->travel(1)->days();
    }, 'blocked', 'not-connected', 'opponent-button', "Not on each other's lists"],
    'opponent not Trusted' => [function ($ana, $ben) {
        TrustRank::query()->where('pubkey', $ben[0]->pubkey)->update(['rank' => 40]);
        miningWizardMutual($ana, $ben);
    }, 'blocked', 'not-trusted', 'trust', 'ben is not Trusted yet'],
    'same clan' => [function ($ana, $ben) {
        $clan = Clan::factory()->create(['name' => 'Stackers']);
        foreach ([$ana[0], $ben[0]] as $player) {
            ClanMember::query()->create(['clan_id' => $clan->id, 'user_id' => $player->id, 'role' => ClanRole::Member, 'joined_at' => now()]);
        }
        miningWizardMutual($ana, $ben);
    }, 'blocked', 'same-clan', 'clan', 'You are both in Stackers'],
    'your daily limit reached' => [function ($ana, $ben) {
        $cleo = miningWizardPlayer('cleo', 80, ['root-c', 100]);
        miningWizardMutual($ana, $ben);
        miningWizardMutual($ana, $cleo);
        miningWizardPlay($ana[0], $cleo[0]);
    }, 'blocked', 'player-daily-limit', 'countdown', 'You mined 1 block today'],
    'circle block used' => [function ($ana, $ben) {
        TrustRank::query()->where('pubkey', $ben[0]->pubkey)->update(['anchor' => 'root-a']);
        miningWizardMutual($ana, $ben);
        miningWizardPlay($ana[0], $ben[0]);
        test()->travel(1)->days();
    }, 'blocked', 'same-subtree', 'circle', 'Circle block used this season'],
]);

test('the wizard: a pair that mined today waits with a countdown, and a pair at its season blocks has no way out', function () {
    miningWizardSeason(['pairlimit' => [1, 2]]);
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100]), miningWizardPlayer('cleo', 80, ['root-c', 100])];
    miningWizardMutual($ana, $ben);
    miningWizardMutual($ana, $cleo);
    miningWizardPlay($ana[0], $ben[0]);

    $today = miningWizardCard(miningWizardOpen($ana[0])->getContent(), $ben[0]);
    expect([$today['reason'], $today['action']])->toBe(['pairing-daily-limit', 'countdown'])
        ->and($today['html'])->toContain('Mined today already')->toContain('data-test="countdown-segments"');

    $this->travel(1)->days();
    miningWizardPlay($ben[0], $ana[0]);
    $this->travel(1)->days();

    $season = miningWizardCard(miningWizardOpen($ana[0])->getContent(), $ben[0]);
    expect([$season['reason'], $season['action']])->toBe(['pairing-season-limit', 'none'])
        ->and($season['html'])->toContain('2 of 2 blocks this season');
});

test('the wizard: a game that does not mine any more shows its block and leads back to the games', function () {
    miningWizardSeason(['weights' => ['blockli/blitz' => 0]]);
    [$ana, $ben] = [miningWizardPlayer('ana'), miningWizardPlayer('ben')];
    miningWizardMutual($ana, $ben);

    // Blitz no longer mines, so the tile offers only the other modes; the URL still names it.
    $response = miningWizardOpen($ana[0]);

    expect($response->getContent())->not->toContain('data-test="wizard-opponent"');
    $response->assertSee('data-test="wizard-modes"', false)->assertDontSee('data-mode="blitz"', false);
});

test('the wizard: the cards stand fitting first, then once, then blocked grouped by reason, each group header an icon and a count', function () {
    miningWizardSeason(['subtree_pairlimit' => 1]);
    $ana = miningWizardPlayer('ana', 80, ['root-a', 100]);
    [$ben, $cleo, $dan, $eve] = [miningWizardPlayer('ben', 80, ['root-b', 100]), miningWizardPlayer('cleo', 80, ['root-a', 100]), miningWizardPlayer('dan', 40), miningWizardPlayer('eve')];
    miningWizardMutual($ana, $dan);
    miningWizardAdds($ana, $eve);
    miningWizardMutual($ana, $cleo);
    miningWizardMutual($ana, $ben);

    $html = miningWizardOpen($ana[0])->getContent();
    preg_match_all('/data-test="wizard-group" data-group="([^"]+)"/', $html, $groups);
    preg_match_all('/data-test="wizard-group-count">(\d+)</', $html, $counts);

    expect($groups[1])->toBe(['fits', 'once', 'list', 'trust'])
        ->and($counts[1])->toBe(['1', '1', '1', '1'])
        ->and($html)->toMatch('/data-test="wizard-summary-fits"><b[^>]*>1</')
        ->and($html)->toMatch('/data-test="wizard-summary-once"><b[^>]*>1</')
        ->and($html)->toMatch('/data-test="wizard-summary-blocked"><b[^>]*>2</')
        ->and(substr_count($html, 'data-cube="trust" data-state="'))->toBe(4 + 1);
});

test('the wizard: the start card of a board game in correspondence challenges that opponent, a live mode joins the rated queue', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana'), miningWizardPlayer('ben')];
    miningWizardMutual($ana, $ben);

    miningWizardOpen($ana[0])
        ->assertSee('data-target="queue"', false)->assertSee(route('board.lobby', Blockli::SLUG), false)
        ->assertSee('Join the rated queue')->assertSee('data-test="wizard-start-sats"', false);

    $correspondence = miningWizardOpen($ana[0], ['game' => Blockli::SLUG, 'mode' => BoardGame::CORRESPONDENCE]);
    $correspondence->assertSee('data-target="challenge"', false)
        ->assertSee(e(route('board.correspondence', [Blockli::SLUG, 'to' => $ben[0]->npub])), false)
        ->assertSee('Challenge ben');
})->skip(fn () => ! array_key_exists(BoardGame::CORRESPONDENCE, app(GameRegistry::class)->find(Blockli::SLUG)->modes()), 'Blockli has no correspondence mode');

test('the wizard: chess starts the rated challenge to the chosen opponent, live and one move a day', function (string $mode) {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana'), miningWizardPlayer('ben')];
    miningWizardMutual($ana, $ben);

    miningWizardOpen($ana[0], ['game' => 'chess', 'mode' => $mode])
        ->assertSee('data-target="challenge"', false)
        ->assertSee(e(route('chess.challenge', ['to' => $ben[0]->npub, 'mode' => $mode, 'rated' => 1])), false)
        ->assertSee('data-test="wizard-chess-challenge-slot" data-ready="true"', false);
})->with(['blitz', 'correspondence']);

test('the wizard: Hyperbitcoinization shows the conditions of a table and sits down', function () {
    HyperOn::play();
    // The draft's defaults give Hyperbitcoinization its share at Block 0 (HyperMiningTest::hyperMiningSeason()).
    $defaults = ChainDraft::defaults();
    miningWizardSeason(season: ['parameters' => collect($defaults)->only(['weights', 'groups', 'shares', 'daily', 'pairlimit', 'subtree', 'moves'])->all()]);
    [$ana] = miningWizardPlayer('ana');

    miningWizardOpen($ana, [])->assertSee('data-game="hyperbitcoinization"', false);

    miningWizardOpen($ana, ['game' => 'hyperbitcoinization', 'mode' => 'live'])
        ->assertSee('data-test="wizard-hyper"', false)->assertSee('Every seat Trusted')
        ->assertSee('data-target="hyper"', false)->assertSee(route('hyper.index'), false)->assertSee('Sit down');
});

test('the wizard: the URL preselects game, mode and opponent; values that do not fit are ignored', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100]), miningWizardPlayer('cleo', 80, ['root-c', 100])];
    miningWizardMutual($ana, $ben);
    miningWizardMutual($ana, $cleo);

    miningWizardOpen($ana[0], ['game' => Blockli::SLUG, 'mode' => 'blitz', 'opponent' => $cleo[0]->npub])
        ->assertSee('data-test="wizard-step-opponent" data-state="done"', false)
        ->assertSeeInOrder(['data-test="wizard-start-opponent"', 'cleo'], false);

    miningWizardOpen($ana[0], ['game' => 'not-a-game', 'mode' => 'blitz', 'opponent' => 'npub1nobody'])
        ->assertSee('data-test="wizard-games"', false)->assertDontSee('data-test="wizard-opponents"', false);

    miningWizardOpen($ana[0], ['game' => Blockli::SLUG, 'mode' => 'rapid-of-chess'])
        ->assertSee('data-test="wizard-modes"', false);
});

test('the wizard: no mutual opponent puts the invite in place of the start, all blocked counts them', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana'), miningWizardPlayer('ben')];
    miningWizardAdds($ana, $ben);

    miningWizardOpen($ana[0])->assertSee('data-empty="no-mutual"', false)
        ->assertSee('data-type="opponent-invite"', false)->assertDontSee('data-test="wizard-start-button"', false);

    miningWizardAdds($ben, $ana);
    miningWizardPlay($ana[0], $ben[0]);

    miningWizardOpen($ana[0])->assertSee('data-empty="all-blocked"', false)->assertSee('Your 1 opponent is blocked right now')
        ->assertDontSee('data-test="wizard-start-button"', false);
});

test('the wizard: another player\'s rank number shows only between players who list each other or when he asked you', function () {
    miningWizardSeason();
    $ana = miningWizardPlayer('ana');
    [$ben, $cleo, $dan] = [miningWizardPlayer('ben', 41), miningWizardPlayer('cleo', 42), miningWizardPlayer('dan', 43)];
    miningWizardAdds($ana, $ben);
    miningWizardAdds($cleo, $ana);
    miningWizardMutual($ana, $dan);

    $html = miningWizardOpen($ana[0])->getContent();

    $ben = miningWizardCard($html, $ben[0]);
    $cleo = miningWizardCard($html, $cleo[0]);
    $dan = miningWizardCard($html, $dan[0]);

    // Text only: an npub or an avatar hash may hold the digits.
    expect(strip_tags($ben['html']))->not->toMatch('/\\b41\\b/')
        ->and(strip_tags($cleo['html']))->toContain('Rank 42 of 50')
        ->and($dan['html'])->toContain('Rank 43 of 50');
});

test('the wizard: the chain page /mining/chain survives a roundtrip, and a legacy hash on /mining moves there', function () {
    miningWizardSeason();

    Livewire::test('pages::mining.chain')->call('$refresh')->assertOk()->assertSee('data-test="mining"', false);
    $this->get(route('mining'))->assertSee('location.replace', false)->assertSee(str_replace('/', '\\/', route('mining.chain')), false);
    expect(route('mining.chain'))->toEndWith('/mining/chain');
});

test('the wizard (P5): "waiting for :name" nudges that player on Nostr, and an invited opponent stays chosen through game and mode', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100])];
    miningWizardAdds($ana, $ben);

    $html = miningWizardOpen($ana[0])->getContent();
    $card = miningWizardCard($html, $ben[0]);
    // Without a pick the invite stands in for the start: once in the start card, once in the phone bar (lg:hidden); the list's "Invite more opponents" waits for a pick.
    expect(substr_count($html, 'data-type="opponent-invite"'))->toBe(2)->and($html)->toContain('data-test="wizard-invite-phone"')->not->toContain('data-test="wizard-invite-more"');
    expect($card['action'])->toBe('nudge')
        ->and($card['html'])->toContain('data-test="wizard-nudge"')->toContain('data-type="opponent-nudge"')
        ->not->toContain(route('invites.create'));

    // The invite landing leads here with the inviter preselected; picking the game and the mode keeps him.
    miningWizardAdds($ben, $ana);
    Livewire::withQueryParams(['opponent' => $ben[0]->npub])->actingAs($ana[0])->test('pages::mining')
        ->call('pickGame', Blockli::SLUG)->assertSet('opponent', $ben[0]->npub)
        ->call('pickMode', 'blitz')->assertSet('opponent', $ben[0]->npub)
        ->assertSeeHtml('data-test="wizard-start-opponent">ben</b>')->assertSeeHtml('data-test="wizard-invite-more"')
        ->assertSee('data-test="wizard-step-start"', false)->assertSee('Start the match')
        ->call('$refresh')->assertOk();
});
