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
use App\Models\BoardChallenge;
use App\Models\BoardGame;
use App\Models\ChessChallenge;
use App\Models\ChessInvite;
use App\Models\Clan;
use App\Models\ClanMember;
use App\Models\FairPlayBar;
use App\Models\NostrEvent;
use App\Models\TrustRank;
use App\Models\TrustRun;
use App\Models\User;
use App\Support\Board\BlockliRules;
use App\Support\Board\BoardGameService;
use App\Support\Board\RatedBoard;
use App\Support\Nostr\NostrKeys;
use App\Support\Nostr\SignedEvent;
use App\Support\Notifications\OnSite;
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

test('the wizard: a player below the minimum sees one rank meter, the one way up and the games as the goal, no strip', function () {
    miningWizardSeason();
    [$ana] = miningWizardPlayer('ana', 40);

    $html = miningWizardOpen($ana, [])
        ->assertSee('data-state="not-trusted"', false)->assertSee('data-empty="not-trusted"', false)
        ->assertSee('data-test="wizard-rank-meter" data-rank="40"', false)->assertSee('10 more to Trusted')
        ->assertSee('A member or a Trusted player lists you as an opponent')->assertDontSee('A member lists you')
        // How trust rises opens in place: a disclosure, never a link to the settings page.
        ->assertSee('data-test="wizard-how-trust"', false)->assertSee('A member who knows you adds you as an opponent.')
        ->assertDontSee(route('settings.opponents').'#trust', false)
        ->assertDontSee('data-test="wizard-path"', false)->assertDontSee('data-test="wizard-path-phone"', false)
        ->assertDontSee('data-test="wizard-games"', false)->assertDontSee('data-test="wizard-game"', false)
        ->getContent();

    // One invite, and the games that mine with their sats as tiles that pick nothing.
    expect(substr_count($html, 'data-type="opponent-invite"'))->toBe(1)
        ->and($html)->toContain('Invite players')
        ->and($html)->toMatch('/data-test="wizard-goal-game" data-game="chess".*?up to [\d,.]+ sats/s')
        ->and($html)->not->toContain('Rank 40 · Trusted from 50');
});

test('the wizard: a Trusted player\'s strip says members and Trusted players raise the rank, below lg as one chip row and a one-line stepper', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana'), miningWizardPlayer('ben'), miningWizardPlayer('cleo')];
    miningWizardMutual($ana, $ben);
    miningWizardAdds($cleo, $ana);

    $html = miningWizardOpen($ana[0])
        ->assertSee('A member or a Trusted player lists you as an opponent. Games do not count.')->assertDontSee('A member lists you')
        ->assertSee('data-test="wizard-path-phone"', false)->assertSee('1 mutual')->assertSee('1 request')
        ->assertSee('Step 4 of 4 · Start the match')->assertSee('data-test="wizard-change-game-phone"', false)->assertSee('data-test="wizard-change-mode-phone"', false)
        ->getContent();

    // The rank chip: the number against the minimum, its words for a screen reader.
    expect($html)->toMatch('/data-test="wizard-path-phone-rank".*?80\/50/s');

    miningWizardOpen($ana[0], [])->assertSee('Step 1 of 4 · Game to play')->assertSee('id="wizard-games-h" class="rv-h2">Game to play<', false);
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
        ->and($html)->toMatch('/data-test="wizard-summary-fits" data-count="1">(?:<!--\[if BLOCK\]><!\[endif\]-->)?<b class="font-display[^>]*>1</')
        ->and($html)->toMatch('/data-test="wizard-summary-once" data-count="1">(?:<!--\[if BLOCK\]><!\[endif\]-->)?<b class="font-display[^>]*>1</')
        ->and($html)->toMatch('/data-test="wizard-summary-blocked" data-count="2">(?:<!--\[if BLOCK\]><!\[endif\]-->)?<b class="font-display[^>]*>2</')
        ->and(substr_count($html, 'data-cube="trust" data-state="'))->toBe(4 + 1)
        // The group header carries its word next to the icon and the count.
        ->and($html)->toMatch('/data-group="trust".*?<span>Not Trusted yet<\/span>/s')
        // "checked now" once per screen.
        ->and(substr_count($html, 'checked now'))->toBe(1);
});

test('the wizard: a zero count reads in the body font, never as a display figure', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana'), miningWizardPlayer('ben')];
    miningWizardMutual($ana, $ben);

    $html = miningWizardOpen($ana[0])->getContent();

    expect($html)->toMatch('/data-test="wizard-summary-once" data-count="0">(?:<!--\[if BLOCK\]><!\[endif\]-->)?<b class="text-\[13px\] font-normal">0</')
        ->and($html)->not->toMatch('/data-count="0">(?:<!--\[if BLOCK\]><!\[endif\]-->)?<b class="font-display/');
});

test('the wizard: a board opponent on the site leads into the rated queue, one who is not gets the correspondence challenge', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana'), miningWizardPlayer('ben')];
    miningWizardMutual($ana, $ben);
    $challenge = 'wire:click="challenge(\''.$ben[0]->npub.'\')"';

    // Not on the site (no page of his visible within 75 s): the queue would pair a stranger, so the start challenges him, in place.
    $html = miningWizardOpen($ana[0])
        ->assertSee('data-target="correspondence"', false)->assertSee($challenge, false)
        ->assertDontSee(route('board.correspondence', [Blockli::SLUG, 'to' => $ben[0]->npub]), false)
        ->assertSee('Challenge to correspondence')->assertSee('ben is not online right now.')
        ->assertSee('data-test="wizard-start-queue"', false)->assertSee(route('board.lobby', Blockli::SLUG), false)
        ->assertSee('data-online="false"', false)->assertDontSee('data-test="wizard-opponent-online"', false)
        ->getContent();
    // The sats are those of the mode the start starts.
    expect($html)->toMatch('/data-test="wizard-start-sats">[^<]*sats</');

    // On the site: the marker on his card, the queue as the start, and the sentence that says what the queue does.
    app(OnSite::class)->seen($ben[0]);
    miningWizardOpen($ana[0])
        ->assertSee('data-target="queue"', false)->assertSee('Join the rated queue')
        ->assertSee('data-test="wizard-opponent-online"', false)->assertSee('data-online="true"', false)
        ->assertSee('The rated queue pairs you with a mutual opponent who is online.')
        ->assertDontSee('data-test="wizard-start-offline"', false);

    // Correspondence chosen: the challenge, the short verb (the name stands in the opponent row).
    miningWizardOpen($ana[0], ['game' => Blockli::SLUG, 'mode' => BoardGame::CORRESPONDENCE])
        ->assertSee('data-target="challenge"', false)->assertSee($challenge, false)
        ->assertSee('>Challenge</button>', false)->assertDontSee('Challenge ben');

    Livewire::actingAs($ana[0])->test('pages::mining')->call('pickGame', Blockli::SLUG)->call('pickMode', 'blitz')->call('$refresh')->assertOk();
})->skip(fn () => ! array_key_exists(BoardGame::CORRESPONDENCE, app(GameRegistry::class)->find(Blockli::SLUG)->modes()), 'Blockli has no correspondence mode');

test('the wizard: presence shows only between players who list each other, never on a one-sided card', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana'), miningWizardPlayer('ben'), miningWizardPlayer('cleo')];
    miningWizardAdds($ben, $ana);
    miningWizardAdds($ana, $cleo);
    app(OnSite::class)->seen($ben[0]);
    app(OnSite::class)->seen($cleo[0]);

    $html = miningWizardOpen($ana[0])->assertDontSee('data-test="wizard-opponent-online"', false)->getContent();
    preg_match_all('/data-test="wizard-opponent"[^>]*data-npub="([^"]+)"[^>]*data-online="(true|false)"/', $html, $cards, PREG_SET_ORDER);
    $online = collect($cards)->mapWithKeys(fn (array $card): array => [$card[1] => $card[2]])->all();

    // ben lists only ana, ana lists only cleo: both are on the site, neither card says so.
    expect($online[$ben[0]->npub] ?? 'no card')->toBe('false')
        ->and($online[$cleo[0]->npub] ?? 'no card')->toBe('false');
});

test('the wizard: chess starts the rated challenge to the chosen opponent, live and one move a day', function (string $mode) {
    miningWizardSeason();
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100]), miningWizardPlayer('Satoshis längster Gegnername', 80, ['root-c', 100])];
    miningWizardMutual($ana, $ben);
    miningWizardMutual($ana, $cleo);

    $html = miningWizardOpen($ana[0], ['game' => 'chess', 'mode' => $mode])
        ->assertSee('data-target="challenge"', false)
        ->assertSee('wire:click="challenge(\''.$ben[0]->npub.'\')"', false)->assertDontSee('chess/challenge')
        ->assertSee('data-test="wizard-chess-challenge-slot" data-ready="true"', false)
        ->getContent();

    // The challenge is built for the selected opponent only: another card picks, it never links his challenge; and the
    // start keeps the short verb, the name stands next to it (finding 2).
    $other = miningWizardCard($html, $cleo[0]);
    expect(substr_count($html, 'data-test="wizard-card-start"'))->toBe(1)
        ->and($other['html'])->toContain('data-test="wizard-card-pick"')->not->toContain('challenge(')
        ->and($html)->toMatch('/data-test="wizard-start-button-phone">Challenge</')
        ->and($html)->toMatch('/data-test="wizard-start-button" data-target="challenge">Challenge</');

    // Picking the long name moves the challenge to him, with the same short label.
    miningWizardOpen($ana[0], ['game' => 'chess', 'mode' => $mode, 'opponent' => $cleo[0]->npub])
        ->assertSee('wire:click="challenge(\''.$cleo[0]->npub.'\')"', false)
        ->assertDontSee('Challenge Satoshis');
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
    // ben once listed ana and took her off again: his list row stays, with no entries, and must not count as a list.
    miningWizardAdds($ben, $ana);
    $opponents = app(Opponents::class);
    $opponents->remove($ben[0], $ana[0]->pubkey, $ben[1]->signTemplates($opponents->prepareRemove($ben[0], $ana[0]->pubkey)));
    test()->travel(1)->seconds();

    // Real counts (R13): ana and ben Trusted, ben's list empty, ana's names ben.
    miningWizardOpen($ana[0])->assertSee('data-empty="no-mutual"', false)
        ->assertSee('data-type="opponent-invite"', false)->assertDontSee('data-test="wizard-start-button"', false)
        ->assertSee('0 mutual opponents')->assertSee('1 of 2 Trusted players keep an opponent list')
        // The note the invite posts, inline before it is signed: the SharePosts sentence and the landing link, no hashtag.
        ->assertSee('data-test="wizard-note-preview"', false)
        ->assertSee('Add me as an opponent on TWENTY ONE Esports, then we mine Season 1 together.')
        ->assertSee(route('mining.invite', $ana[0]->npub), false);

    miningWizardAdds($ben, $ana);
    miningWizardPlay($ana[0], $ben[0]);

    // All blocked: the breakdown chips from the groups, in the start card.
    miningWizardOpen($ana[0])->assertSee('data-empty="all-blocked"', false)->assertSee('Your 1 opponent is blocked right now')
        ->assertDontSee('data-test="wizard-start-button"', false)
        ->assertSee('data-test="wizard-blocked-breakdown"', false)->assertSee('1 mined today, free tomorrow 00:00 UTC');
});

test('the wizard: nobody to check hides the legend and the summary, and the real counts still stand', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana'), miningWizardPlayer('ben'), miningWizardPlayer('cleo', 40)];
    miningWizardAdds($ben, $cleo);

    miningWizardOpen($ana[0])->assertSee('data-test="wizard-no-candidates"', false)
        ->assertDontSee('data-test="wizard-legend"', false)->assertDontSee('data-test="wizard-summary"', false)
        ->assertDontSee('checked now')
        ->assertSee('1 of 2 Trusted players keep an opponent list');

    Livewire::actingAs($ana[0])->test('pages::mining')->call('pickGame', Blockli::SLUG)->call('pickMode', 'blitz')->call('$refresh')->assertOk();
});

test('the wizard: a same-clan opponent offers an invite of someone outside the clan instead of "no way out"', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100])];
    $clan = Clan::factory()->create(['name' => 'Stackers']);
    foreach ([$ana[0], $ben[0]] as $player) {
        ClanMember::query()->create(['clan_id' => $clan->id, 'user_id' => $player->id, 'role' => ClanRole::Member, 'joined_at' => now()]);
    }
    miningWizardMutual($ana, $ben);

    $html = miningWizardOpen($ana[0])->assertSee('data-empty="all-blocked"', false)->assertSee('1 same clan')->getContent();
    $card = miningWizardCard($html, $ben[0]);

    expect($card['html'])->toContain('data-test="wizard-clan-invite"')->toContain('Invite someone outside Stackers')
        ->toContain('data-look="secondary"')->not->toContain('No way out');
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

test('the wizard (P5): "waiting for :name" nudges that player by DM, never in a public note, and an invited opponent stays chosen through game and mode', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100])];
    miningWizardAdds($ana, $ben);

    $html = miningWizardOpen($ana[0])->getContent();
    $card = miningWizardCard($html, $ben[0]);
    // Without a pick the invite stands in for the start: once in the start card, once in the phone bar (lg:hidden); the list's "Invite more opponents" waits for a pick.
    expect(substr_count($html, 'data-type="opponent-invite"'))->toBe(2)->and($html)->toContain('data-test="wizard-invite-phone"')->not->toContain('data-test="wizard-invite-more"');
    expect($card['action'])->toBe('nudge')
        // The nudge is the message dialog's draft (a private DM), labelled as the nudge; no public note mentions him.
        ->and($card['html'])->toContain('data-way-out="nudge"')->toContain('Nudge by DM')->toContain('aria-label="Nudge ben by DM"')
        ->not->toContain('data-type="opponent-nudge"')->not->toContain('data-test="wizard-nudge"')->not->toContain('Message on Nostr')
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

/** The draft of a card's "Message on Nostr", decoded; null without the button. */
function miningWizardDraft(array $card): ?string
{
    return preg_match('/data-test="wizard-dm" data-draft="([^"]*)"/', $card['html'], $draft) === 1 ? html_entity_decode($draft[1], ENT_QUOTES) : null;
}

test('the wizard: an opponent who is not Trusted and on neither list gets the add and a message that says how trust rises and asks for the add', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100])];
    miningWizardPlay($ana[0], $ben[0]);
    TrustRank::query()->where('pubkey', $ben[0]->pubkey)->update(['rank' => 40]);
    test()->travel(1)->days();

    $card = miningWizardCard(miningWizardOpen($ana[0])->getContent(), $ben[0]);

    expect([$card['reason'], $card['action']])->toBe(['not-trusted', 'trust'])
        ->and($card['html'])->toContain('data-test="opponent-add"')->toContain('Message on Nostr')
        ->and(miningWizardDraft($card))->toBe("Hi ben, I want to mine Season 1 with you on TWENTY ONE Esports. This is what it still needs from you:\n\n"
            .'You are not Trusted yet: a member who knows you adds you as an opponent. How it works: '.route('settings.opponents')."#trust\n\n"
            .'Add me as an opponent: '.route('mining.invite', $ana[0]->npub));

    // The page with such a card survives a Livewire round trip.
    Livewire::withQueryParams(['game' => Blockli::SLUG, 'mode' => 'blitz'])->actingAs($ana[0])->test('pages::mining')
        ->assertSeeHtml('data-test="wizard-dm"')->assertSeeHtml('data-test="wizard-dm-dialog"')
        ->call('$refresh')->assertOk()->assertSeeHtml('data-test="wizard-dm"');
});

test('the wizard: a barred opponent\'s way out is the message, which says neither the kind nor the reason of the bar', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100])];
    $admin = User::factory()->create();
    miningWizardPlay($ana[0], $ben[0]);
    FairPlayBar::query()->create(['user_id' => $ben[0]->id, 'pubkey' => $ben[0]->pubkey, 'reason' => 'Ticket 4711', 'until' => now()->addDays(3), 'barred_by_id' => $admin->id, 'barred_by_pubkey' => $admin->pubkey]);
    test()->travel(1)->days();

    $card = miningWizardCard(miningWizardOpen($ana[0])->getContent(), $ben[0]);
    $draft = miningWizardDraft($card);

    expect([$card['reason'], $card['action']])->toBe(['not-trusted', 'message'])
        ->and($card['html'])->toContain('ben cannot play rated at the moment.')->not->toContain('No way out this season')
        // On neither list: the add, and the message asks for it too, in one text.
        ->toContain('data-test="opponent-add"')
        ->and($draft)->toBe("Hi ben, I want to mine Season 1 with you on TWENTY ONE Esports. This is what it still needs from you:\n\n"
            .'Your account cannot play rated at the moment. Your page on the site shows you what is missing: '.route('dashboard')."\n\n"
            .'Add me as an opponent: '.route('mining.invite', $ana[0]->npub))
        // Without the npub in the invite link, whose letters could spell anything.
        ->and(mb_strtolower(str_replace(route('mining.invite', $ana[0]->npub), '', $draft)))->not->toContain('ticket')->not->toContain('4711')->not->toContain('bar')->not->toContain('held')->not->toContain('fair');
});

test('the wizard: a fitting opponent, a same-clan one and the one who asked you get no message; waiting for an opponent asks for the add next to the nudge', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo, $dan, $eve] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100]), miningWizardPlayer('cleo', 80, ['root-c', 100]),
        miningWizardPlayer('dan', 80, ['root-d', 100]), miningWizardPlayer('eve', 80, ['root-e', 100])];
    miningWizardMutual($ana, $ben);
    $clan = Clan::factory()->create(['name' => 'Stackers']);
    foreach ([$ana[0], $cleo[0]] as $player) {
        ClanMember::query()->create(['clan_id' => $clan->id, 'user_id' => $player->id, 'role' => ClanRole::Member, 'joined_at' => now()]);
    }
    miningWizardMutual($ana, $cleo);
    miningWizardAdds($dan, $ana);
    miningWizardAdds($ana, $eve);

    $html = miningWizardOpen($ana[0])->getContent();
    [$fits, $sameClan, $asked, $waiting] = array_map(fn (array $player): array => miningWizardCard($html, $player[0]), [$ben, $cleo, $dan, $eve]);

    expect([$fits['action'], $sameClan['action'], $asked['action'], $waiting['action']])->toBe(['start', 'clan', 'opponent-button', 'nudge'])
        ->and(miningWizardDraft($fits))->toBeNull()
        ->and(miningWizardDraft($sameClan))->toBeNull()
        ->and(miningWizardDraft($asked))->toBeNull()
        // One add per card: "asked you" has it as its way out, not twice.
        ->and(substr_count($asked['html'], 'data-test="opponent-add"'))->toBe(1)
        // The DM is the waiting card's one way out: once, labelled as the nudge.
        ->and(substr_count($waiting['html'], 'data-test="wizard-dm"'))->toBe(1)
        ->and($waiting['html'])->toContain('data-way-out="nudge"')->not->toContain('data-test="opponent-add"')
        ->and(miningWizardDraft($waiting))->toBe("Hi eve, I want to mine Season 1 with you on TWENTY ONE Esports. This is what it still needs from you:\n\n"
            .'Add me as an opponent: '.route('mining.invite', $ana[0]->npub));
});

test('the wizard: a guest gets no message button and no message dialog', function () {
    miningWizardSeason();

    $this->get(route('mining', ['game' => Blockli::SLUG, 'mode' => 'blitz']))->assertOk()
        ->assertDontSee('data-test="wizard-dm"', false)->assertDontSee('data-test="wizard-dm-dialog"', false);
});

test('the wizard: "Challenge" sends the rated chess challenge one move a day in place, stays on /mining and says it was sent', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100])];
    miningWizardMutual($ana, $ben);

    $wizard = Livewire::actingAs($ana[0])->withQueryParams(['game' => 'chess', 'mode' => 'correspondence'])->test('pages::mining')
        ->call('challenge', $ben[0]->npub)
        ->assertNoRedirect()->assertSet('challengeError', '')
        ->assertSee('data-test="wizard-sent" data-kind="daily"', false)
        ->assertSee('Challenge sent to ben · 48 h to accept')->assertSee(route('me.correspondence'), false)
        ->assertDontSee('data-test="wizard-start-button"', false);

    $challenge = ChessChallenge::query()->sole();
    expect([$challenge->challenger_id, $challenge->challenged_id, $challenge->rated, $challenge->color, (string) $challenge->message])->toBe([$ana[0]->id, $ben[0]->id, true, 'random', '']);

    // The sent state survives a round trip.
    $wizard->call('$refresh')->assertOk()->assertSee('data-test="wizard-sent" data-kind="daily"', false);
});

test('the wizard: "Challenge" in live chess sends the rated invite in place and waits; an opponent who is not looking gets the page\'s reason and nothing is sent', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana', 80, ['root-a', 100]), miningWizardPlayer('ben', 80, ['root-b', 100])];
    miningWizardMutual($ana, $ben);

    // ben is not looking for a game: ChessInvites refuses, the start card says why, nothing is created.
    $wizard = Livewire::actingAs($ana[0])->withQueryParams(['game' => 'chess', 'mode' => 'blitz'])->test('pages::mining')
        ->call('challenge', $ben[0]->npub)
        ->assertNoRedirect()->assertSet('sent', null)
        ->assertSee('data-test="wizard-challenge-error"', false)->assertSee('ben is not looking for a game right now.');
    expect(ChessInvite::query()->count())->toBe(0);

    $ben[0]->forceFill(['looking_to_play' => 'chess/blitz'])->save();
    $wizard->call('challenge', $ben[0]->npub)
        ->assertNoRedirect()->assertSet('challengeError', '')
        ->assertSee('data-test="wizard-sent" data-kind="invite"', false)->assertSee('Challenge sent to ben · open for 2 min')
        ->assertDontSee('data-test="wizard-challenge-error"', false)
        ->call('$refresh')->assertOk();

    $invite = ChessInvite::query()->sole();
    expect([$invite->inviter_id, $invite->invitee_id, $invite->mode, $invite->rated, $invite->chess_game_id])->toBe([$ana[0]->id, $ben[0]->id, 'blitz', true, null]);
});

test('the wizard: "Challenge to correspondence" sends the rated board challenge in place; a second one is refused inline and creates nothing', function () {
    miningWizardSeason();
    [$ana, $ben] = [miningWizardPlayer('ana'), miningWizardPlayer('ben')];
    miningWizardMutual($ana, $ben);

    // ben is not on the site: the blitz start is the correspondence challenge (offlineCorrespondence()).
    $wizard = Livewire::actingAs($ana[0])->withQueryParams(['game' => Blockli::SLUG, 'mode' => 'blitz'])->test('pages::mining')
        ->assertSee('data-test="wizard-card-start"', false)
        ->call('challenge', $ben[0]->npub)
        ->assertNoRedirect()->assertSet('challengeError', '')
        ->assertSee('data-test="wizard-sent" data-kind="board"', false)->assertSee('data-test="wizard-card-sent"', false)
        ->assertSee(route('board.correspondence', Blockli::SLUG), false)
        ->assertDontSee('data-test="wizard-card-start"', false);

    $challenge = BoardChallenge::query()->sole();
    expect([$challenge->challenger_id, $challenge->challenged_id, $challenge->game, $challenge->rated, $challenge->color])->toBe([$ana[0]->id, $ben[0]->id, Blockli::SLUG, true, 'random']);

    // A fresh wizard, the challenge still open: BoardChallenges refuses with the page's words, nothing more is created.
    Livewire::actingAs($ana[0])->withQueryParams(['game' => Blockli::SLUG, 'mode' => BoardGame::CORRESPONDENCE])->test('pages::mining')
        ->call('challenge', $ben[0]->npub)
        ->assertNoRedirect()->assertSet('sent', null)
        ->assertSee('There is already an open challenge between the two of you.')
        ->assertSee('data-test="wizard-challenge-error"', false)
        ->call('$refresh')->assertOk();
    expect(BoardChallenge::query()->count())->toBe(1);

    $wizard->call('$refresh')->assertOk()->assertSee('data-test="wizard-sent" data-kind="board"', false);
})->skip(fn () => ! array_key_exists(BoardGame::CORRESPONDENCE, app(GameRegistry::class)->find(Blockli::SLUG)->modes()), 'Blockli has no correspondence mode');

test('the wizard: a queue start keeps its link to the lobby and sends nothing; a player who is no fitting candidate cannot be challenged', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana'), miningWizardPlayer('ben'), miningWizardPlayer('cleo')];
    miningWizardMutual($ana, $ben);
    miningWizardAdds($cleo, $ana);
    app(OnSite::class)->seen($ben[0]);

    // ben is online in blitz: the start is the rated queue, a link that says so.
    $html = miningWizardOpen($ana[0])->getContent();
    expect($html)->toMatch('/<a href="'.preg_quote(route('board.lobby', Blockli::SLUG), '/').'" class="rv-b h-\[52px\] w-full" data-test="wizard-start-button" data-target="queue">Join the rated queue</')
        ->and($html)->not->toContain('wire:click="challenge(');

    // A queue opponent and a player who does not fit are refused, nothing is sent.
    Livewire::actingAs($ana[0])->withQueryParams(['game' => Blockli::SLUG, 'mode' => 'blitz'])->test('pages::mining')
        ->call('challenge', $ben[0]->npub)->assertSet('sent', null)->assertSet('challengeError', 'That did not work, please try again.')
        ->call('challenge', $cleo[0]->npub)->assertSet('sent', null)->assertSet('challengeError', 'That did not work, please try again.');
    expect(BoardChallenge::query()->count())->toBe(0)->and(ChessChallenge::query()->count())->toBe(0);
});

test('the wizard: the path strip\'s requests scroll to the first "asked you" card once the list stands, and lead to the settings page before', function () {
    miningWizardSeason();
    [$ana, $ben, $cleo] = [miningWizardPlayer('ana'), miningWizardPlayer('ben'), miningWizardPlayer('cleo')];
    miningWizardMutual($ana, $ben);
    miningWizardAdds($cleo, $ana);

    $html = miningWizardOpen($ana[0])->assertSee('href="#wizard-requests"', false)->getContent();
    expect(miningWizardCard($html, $cleo[0])['html'])->toContain('id="wizard-requests"')
        ->and(substr_count($html, 'id="wizard-requests"'))->toBe(1);

    // No game chosen: no cards yet, the requests are the settings page's, and the link says it leaves.
    miningWizardOpen($ana[0], [])->assertDontSee('#wizard-requests', false)
        ->assertSee(route('settings.opponents').'#requests', false)->assertSee('See the requests in Settings');
});
