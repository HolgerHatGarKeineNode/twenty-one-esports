<?php

/*
| The pair check before a rated match (plan "Season 1 matchmaking wizard",
| P2): RatedPairCheck answers every consensus rule known before the match
| from the same parameters, facts and chain counters as the attestation.
| Here with the real trust facts (AnchoredTrustFacts: trust ranks of a trust
| run, opponent lists signed as the browser signs them) and real rated
| Blockli games, which the league attests on its own path
| (SeasonChains::attestBoardGame()).
*/

use App\Enums\ClanRole;
use App\Games\Blockli;
use App\Models\BoardGame;
use App\Models\Clan;
use App\Models\ClanMember;
use App\Models\NostrEvent;
use App\Models\Season;
use App\Models\SeasonAttestation;
use App\Models\TrustRank;
use App\Models\TrustRun;
use App\Models\User;
use App\Support\Board\BlockliRules;
use App\Support\Board\BoardGameService;
use App\Support\Board\RatedBoard;
use App\Support\Nostr\NostrKeys;
use App\Support\Nostr\SignedEvent;
use App\Support\SeasonChain\ConsensusRule;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\RatedPairCheck;
use App\Support\SeasonChain\RatedPairVerdict;
use App\Support\SeasonChain\SeasonChains;
use App\Support\SeasonChain\Seasons;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BlockliOn;
use Tests\Support\TestSigner;

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    // The profile standard has its own tests; here the trust ranks, the lists and the chain decide.
    config(['esports.fair_play.profile_standard.enabled' => false, 'esports.chess.rated_queue' => true, 'esports.board_games.rated_queue' => true]);
    BlockliOn::play();
});

/**
 * A live season (the factory's genesis, as Block 0 signed it: one `moves` for all, rule 7 never), a trust run for it,
 * and a board admin. Blockli counts from move 1 here, so a game of two plies decides (the per-game minimum's own test
 * is RealGamePerGameMovesTest).
 *
 * @param  array<string, mixed>  $changes  a parameter change in force from now on, besides Blockli's minimum
 * @param  array<string, mixed>  $season  attributes of the season
 */
function pairCheckSeason(array $changes = [], array $season = []): void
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
 * A player with a trust rank of the run, and an anchor share when given.
 *
 * @param  array{0: string, 1: int}|null  $anchor
 * @return array{0: User, 1: TestSigner}
 */
function pairCheckPlayer(string $name, int $rank = 80, ?array $anchor = null): array
{
    $signer = new TestSigner;
    $user = User::factory()->withPubkey($signer->pubkey)->create(['name' => $name]);
    $assertion = NostrEvent::fromSigned(SignedEvent::fromInput(test()->trust->sign(30382, [['d', $user->pubkey], ['p', $user->pubkey], ['rank', (string) $rank], ['alt', 'rank']])));
    TrustRank::query()->create(['pubkey' => $user->pubkey, 'rank' => $rank, 'raw' => 1.0, 'anchor' => $anchor[0] ?? null, 'anchor_share' => $anchor[1] ?? null,
        'anchor_list_event_id' => test()->trustRun->anchor_list_nostr_event_id, 'trust_run_id' => test()->trustRun->id, 'nostr_event_id' => $assertion->id, 'event_id' => $assertion->event_id]);

    return [$user, $signer];
}

/** $player adds $opponent to his opponent list, signed as the browser would. */
function pairCheckAdds(array $player, array $opponent): void
{
    $opponents = app(Opponents::class);
    $opponents->add($player[0], $opponent[0], $player[1]->signTemplates($opponents->prepareAdd($player[0], $opponent[0])));
    test()->travel(1)->seconds();
}

function pairCheckMutual(array $a, array $b): void
{
    pairCheckAdds($a, $b);
    pairCheckAdds($b, $a);
}

function pairCheckClan(User ...$players): void
{
    $clan = Clan::factory()->create();

    foreach ($players as $player) {
        ClanMember::query()->create(['clan_id' => $clan->id, 'user_id' => $player->id, 'role' => ClanRole::Member, 'joined_at' => now()]);
    }
}

/** A rated Blockli blitz game, pinned at the start as the rated queue pins it: two plies, then $loser resigns. */
function pairCheckPlay(User $winner, User $loser): BoardGame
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

function pairCheck(User $viewer, User $opponent, string $game = Blockli::SLUG, string $mode = 'blitz'): RatedPairVerdict
{
    return app(RatedPairCheck::class)->check($viewer, $opponent, $game, $mode);
}

test('RatedPairCheck: a mutual Trusted pair from two circles and no clan fits, every rule ok, and the per-game minimum is information', function () {
    pairCheckSeason(['game_moves' => ['blockli' => 10]]);
    $ana = pairCheckPlayer('ana', 80, ['root-a', 100]);
    $ben = pairCheckPlayer('ben', 60, ['root-b', 100]);
    pairCheckMutual($ana, $ben);

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->status, $verdict->reason, $verdict->rule])->toBe([RatedPairVerdict::FITS, null, null])
        ->and(array_map(fn (array $rule): string => $rule['status'], $verdict->rules))->toBe([0 => 'ok', 1 => 'ok', 2 => 'info', 3 => 'ok', 4 => 'ok', 5 => 'ok', 7 => 'ok', 8 => 'ok', 9 => 'ok'])
        ->and($verdict->check(ConsensusRule::TrustedAndConnected)['facts'])->toMatchArray(['relation' => 'mutual', 'viewer_rank' => 80, 'opponent_rank' => 60, 'minimum' => 50])
        ->and($verdict->check(ConsensusRule::RealGame)['facts'])->toBe(['moves' => 10])
        ->and(pairCheck($ana[0], $ben[0], 'chess', 'blitz')->check(ConsensusRule::RealGame)['facts'])->toBe(['moves' => 20]);
});

test('RatedPairCheck rule 0: a game and mode without a weight do not mine', function () {
    pairCheckSeason(['weights' => ['blockli/blitz' => 0]]);
    [$ana, $ben] = [pairCheckPlayer('ana'), pairCheckPlayer('ben')];
    pairCheckMutual($ana, $ben);

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->status, $verdict->rule, $verdict->reason])->toBe([RatedPairVerdict::BLOCKED, 0, 'game-does-not-mine'])
        ->and($verdict->check(ConsensusRule::Season)['facts'])->toBe(['weight' => 0, 'mines' => true]);
});

test('RatedPairCheck rule 0: a game whose rated play is off does not mine either', function () {
    pairCheckSeason();
    [$ana, $ben] = [pairCheckPlayer('ana'), pairCheckPlayer('ben')];
    pairCheckMutual($ana, $ben);
    config(['esports.board_games.rated_queue' => false]);

    expect(pairCheck($ana[0], $ben[0])->reason)->toBe('game-does-not-mine');
});

test('RatedPairCheck rule 1: who lists whom decides not-connected, and the relation names it', function (bool $anaAdds, bool $benAdds, string $relation) {
    pairCheckSeason();
    [$ana, $ben] = [pairCheckPlayer('ana'), pairCheckPlayer('ben')];

    if ($anaAdds) {
        pairCheckAdds($ana, $ben);
    }

    if ($benAdds) {
        pairCheckAdds($ben, $ana);
    }

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->status, $verdict->rule, $verdict->reason])->toBe([RatedPairVerdict::BLOCKED, 1, 'not-connected'])
        ->and($verdict->check(ConsensusRule::TrustedAndConnected)['facts']['relation'])->toBe($relation);
})->with([
    'on neither list' => [false, false, 'none'],
    'only the viewer lists' => [true, false, 'listed'],
    'only the opponent lists' => [false, true, 'lists-you'],
]);

test('RatedPairCheck rule 1: an opponent below the trust minimum is not-trusted, with both ranks', function () {
    pairCheckSeason();
    [$ana, $ben] = [pairCheckPlayer('ana', 80), pairCheckPlayer('ben', 40)];
    pairCheckMutual($ana, $ben);

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->rule, $verdict->reason])->toBe([1, 'not-trusted'])
        ->and($verdict->check(ConsensusRule::TrustedAndConnected))->toMatchArray(['status' => 'bad', 'subject' => $ben[0]->pubkey])
        ->and($verdict->check(ConsensusRule::TrustedAndConnected)['facts'])->toMatchArray(['relation' => 'mutual', 'viewer_rank' => 80, 'opponent_rank' => 40]);
});

test('RatedPairCheck rule 3: two players of one clan are same-clan, with the clan', function () {
    pairCheckSeason();
    [$ana, $ben] = [pairCheckPlayer('ana'), pairCheckPlayer('ben')];
    pairCheckMutual($ana, $ben);
    pairCheckClan($ana[0], $ben[0]);

    $verdict = pairCheck($ana[0], $ben[0]);
    $clan = $verdict->check(ConsensusRule::SameClan);

    expect([$verdict->rule, $verdict->reason])->toBe([3, 'same-clan'])
        ->and($clan['facts']['viewer_clan'])->toBe(Clan::query()->sole()->address())
        ->and($clan['facts']['opponent_clan'])->toBe($clan['facts']['viewer_clan']);
});

test('RatedPairCheck rule 4: a pair that mined today waits for the next UTC day', function () {
    pairCheckSeason();
    [$ana, $ben] = [pairCheckPlayer('ana'), pairCheckPlayer('ben')];
    pairCheckMutual($ana, $ben);
    pairCheckPlay($ana[0], $ben[0]);

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->rule, $verdict->reason])->toBe([4, 'pairing-daily-limit'])
        ->and($verdict->check(ConsensusRule::PairingPerDay)['facts'])->toMatchArray(['blocks' => 1, 'limit' => 1])
        ->and($verdict->check(ConsensusRule::PairingPerDay)['facts']['next_day']->toIso8601ZuluString())->toBe(CarbonImmutable::now()->utc()->addDay()->startOfDay()->toIso8601ZuluString());
});

test('RatedPairCheck rule 5: a viewer at the daily limit of the share key mines nothing today, against anyone', function () {
    pairCheckSeason(['daily' => ['board-games' => 1]]);
    [$ana, $ben, $cleo] = [pairCheckPlayer('ana'), pairCheckPlayer('ben'), pairCheckPlayer('cleo')];
    pairCheckMutual($ana, $ben);
    pairCheckMutual($ana, $cleo);
    pairCheckPlay($ana[0], $cleo[0]);

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->rule, $verdict->reason])->toBe([5, 'player-daily-limit'])
        ->and($verdict->check(ConsensusRule::DailyLimit)['facts'])->toMatchArray(['viewer_blocks' => 1, 'opponent_blocks' => 0, 'limit' => 1]);
});

test('RatedPairCheck rule 7: a same-circle pair fits once with the circle block free, and is blocked same-subtree once it is used', function () {
    pairCheckSeason(['subtree_pairlimit' => 1]);
    [$ana, $ben] = [pairCheckPlayer('ana', 80, ['root', 100]), pairCheckPlayer('ben', 80, ['root', 100])];
    pairCheckMutual($ana, $ben);

    $before = pairCheck($ana[0], $ben[0]);
    pairCheckPlay($ana[0], $ben[0]);
    $this->travel(1)->days();
    $after = pairCheck($ana[0], $ben[0]);

    expect([$before->status, $before->reason])->toBe([RatedPairVerdict::FITS_ONCE, null])
        ->and($before->check(ConsensusRule::SameSubtree))->toMatchArray(['status' => 'ok'])
        ->and($before->check(ConsensusRule::SameSubtree)['facts'])->toMatchArray(['anchor' => 'root', 'threshold' => 90, 'blocks' => 0, 'limit' => 1, 'left' => 1])
        ->and([$after->status, $after->rule, $after->reason])->toBe([RatedPairVerdict::BLOCKED, 7, 'same-subtree'])
        ->and($after->check(ConsensusRule::SameSubtree)['facts'])->toMatchArray(['anchor' => 'root', 'blocks' => 1, 'left' => 0]);
});

test('RatedPairCheck rule 8: a pair at its blocks for the season is pairing-season-limit, also on the next day', function () {
    pairCheckSeason(['pairlimit' => [1, 1]]);
    [$ana, $ben] = [pairCheckPlayer('ana'), pairCheckPlayer('ben')];
    pairCheckMutual($ana, $ben);
    pairCheckPlay($ana[0], $ben[0]);
    $this->travel(1)->days();

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->rule, $verdict->reason])->toBe([8, 'pairing-season-limit'])
        ->and($verdict->check(ConsensusRule::PairingPerDay)['status'])->toBe('ok')
        ->and($verdict->check(ConsensusRule::PairingPerSeason)['facts'])->toBe(['blocks' => 1, 'limit' => 1]);
});

test('RatedPairCheck rule 9: a block above what the share key\'s pot holds is key-closed', function () {
    pairCheckSeason();
    // As ChainFlowTest closes a key, on the stored season: board games at 1 % of 100 000 sats, a pot of 1 000 whose first era
    // holds 500, less than one Blockli blitz block, while the supply as a whole has room for it (rule 0 passes).
    $season = Season::query()->sole();
    $season->update(['supply' => 100_000, 'parameters' => [...$season->parameters, 'shares' => [...$season->parameters['shares'], 'board-games' => 1]]]);
    [$ana, $ben] = [pairCheckPlayer('ana'), pairCheckPlayer('ben')];
    pairCheckMutual($ana, $ben);

    $verdict = pairCheck($ana[0], $ben[0]);

    expect([$verdict->rule, $verdict->reason])->toBe([9, 'key-closed'])
        ->and($verdict->check(ConsensusRule::KeyClosed)['facts'])->toBe(['share_key' => 'board-games', 'closed' => true]);
});

test('RatedPairCheck: without a live season nothing fits', function () {
    $ana = User::factory()->create();
    $ben = User::factory()->create();

    $verdict = pairCheck($ana, $ben);

    expect([Seasons::live(), $verdict->status, $verdict->rule, $verdict->reason])->toBe([null, RatedPairVerdict::BLOCKED, 0, 'outside-season']);
});

test('RatedPairCheck says before the match what the attestation of the same pair and game says after it', function (Closure $arrange, ?string $reason) {
    pairCheckSeason();
    [$ana, $ben] = [pairCheckPlayer('ana', 80, ['root', 100]), pairCheckPlayer('ben', 80, ['root-b', 100])];
    pairCheckMutual($ana, $ben);
    $arrange($ana, $ben);

    $verdict = pairCheck($ana[0], $ben[0]);
    pairCheckPlay($ana[0], $ben[0]);
    $attestation = SeasonAttestation::query()->latest('id')->firstOrFail();

    expect($verdict->reason)->toBe($reason)
        ->and($attestation->reason)->toBe($reason)
        ->and($verdict->mines())->toBe($attestation->height !== null);
})->with([
    'fits: mines' => [fn () => null, null],
    'same clan' => [fn (array $ana, array $ben) => pairCheckClan($ana[0], $ben[0]), 'same-clan'],
    // The genesis signed rule 7 without a pairing limit: a same-circle pair never mines.
    'same circle under the genesis' => [fn (array $ana, array $ben) => TrustRank::query()->where('pubkey', $ben[0]->pubkey)->update(['anchor' => 'root']), 'same-subtree'],
    'mined today already' => [fn (array $ana, array $ben) => pairCheckPlay($ben[0], $ana[0]), 'pairing-daily-limit'],
]);

test('RatedPairCheck::checkMany reads the facts of every opponent at once: ten opponents cost the queries of one', function () {
    pairCheckSeason();
    $ana = pairCheckPlayer('ana');
    $opponents = [];

    foreach (range(1, 10) as $n) {
        $opponent = pairCheckPlayer('opponent '.$n);
        pairCheckMutual($ana, $opponent);
        $opponents[] = $opponent[0];
    }

    pairCheckClan($ana[0], $opponents[9]);
    $measure = function (array $opponents) use ($ana): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $verdicts = app(RatedPairCheck::class)->checkMany($ana[0], $opponents, Blockli::SLUG, 'blitz');
        DB::disableQueryLog();

        return [count(DB::getQueryLog()), array_map(fn (RatedPairVerdict $verdict): ?string => $verdict->reason, array_values($verdicts))];
    };

    // A warm-up: a request reads some things once, the live season among them (Seasons::live() keeps it).
    $measure([$opponents[0]]);
    [$one] = $measure([$opponents[0]]);
    [$ten, $reasons] = $measure($opponents);

    expect($ten)->toBe($one)
        ->and($reasons)->toBe([...array_fill(0, 9, null), 'same-clan']);
});
