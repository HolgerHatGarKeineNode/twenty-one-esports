<?php

/*
| Consensus rule 2 per game (user decision 2026-12-06, NIP rev. 9.30):
| Blockli and nine men's morris mine from 10 full moves, chess and every
| other game from 20. The live season takes it by a Parameter Change
| (`2158`, `["moves", "<game>", "10"]` rows); a genesis or change with the
| single `moves` value, as every event before rev. 9.30, reads that value
| for every game. How moves are counted does not change.
*/

use App\Games\Blockli;
use App\Games\NineMensMorris;
use App\Models\BoardGame;
use App\Models\SeasonAttestation;
use App\Models\SeasonParameterChange;
use App\Models\User;
use App\Support\Board\BlockliRules;
use App\Support\Board\BoardGameService;
use App\Support\Board\RatedBoard;
use App\Support\Nostr\NostrKeys;
use App\Support\Nostr\SignedEvent;
use App\Support\SeasonChain\Candidate;
use App\Support\SeasonChain\Resolution;
use App\Support\SeasonChain\SeasonChains;
use App\Support\SeasonChain\SeasonReleaseRefused;
use App\Support\SeasonChain\TrustFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BlockliOn;
use Tests\Support\GoOn;
use Tests\Support\NineMensMorrisOn;
use Tests\Support\TrustedFacts;

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    BlockliOn::play();
    NineMensMorrisOn::play();
    GoOn::play();
    config(['esports.board_games.rated_queue' => true]);
    app()->bind(TrustFacts::class, TrustedFacts::class);
    $this->season = openSeason();
    $this->admin = User::factory()->create();
    config(['esports.board' => [NostrKeys::hexToNpub($this->admin->pubkey)]]);
});

function movesPerGameChange(): SeasonParameterChange
{
    return app(SeasonChains::class)->changeParameters(test()->admin, ['game_moves' => ['blockli' => 10, 'nine-mens-morris' => 10]], 'Short board games count from move 10.', CarbonImmutable::now());
}

/** A win in `$weightKey` with `$moves` full moves, attested an hour from now. */
function movesWin(string $weightKey, int $moves): Candidate
{
    return new Candidate('#'.$moves, '#'.$moves, explode('/', $weightKey)[0], $weightKey, CarbonImmutable::now()->addHour(), Resolution::Admin, $moves,
        ['ana'], ['ben'], null, ['ana', 'ben'], ['ana', 'ben'], true, ['ana' => 100, 'ben' => 100], [], []);
}

/** A rated Blockli blitz game: `$plies` half moves, each side its last legal move (a block while it has one), then Black resigns and White wins. */
function blockliAfterPlies(int $plies): BoardGame
{
    [$anna, $bert] = User::factory()->count(2)->create();
    $service = app(BoardGameService::class);
    $game = $service->start(Blockli::SLUG, $anna, $bert, 'blitz', ratedGate: app(RatedBoard::class)->pin($anna, $bert));
    $rules = new BlockliRules;

    foreach (range(1, $plies) as $ply) {
        $game = $service->move($game->refresh(), $game->player($game->turn), collect($rules->legalMoves($rules->deserialize($game->position)))->last(), $ply);
    }

    return $service->resign($game->refresh(), $bert)->refresh();
}

test('RealGame: a rated Blockli game of 10 full moves mines, one of 9 is refused too-few-moves', function (int $plies, ?int $height, ?string $reason) {
    movesPerGameChange();
    $this->travel(1)->seconds();

    $game = blockliAfterPlies($plies);

    expect($game->rated)->toBeTrue()
        ->and(SeasonAttestation::query()->sole()->only(['height', 'reason']))->toBe(['height' => $height, 'reason' => $reason]);
})->with([
    '10 full moves (19 plies)' => [19, 1, null],
    '9 full moves (17 plies)' => [17, null, 'too-few-moves'],
]);

test('RealGame: a rated nine men\'s morris win of 10 full moves mines after the change, and the same game was refused before it', function () {
    [$anna, $bert] = User::factory()->count(2)->create();
    $play = function () use ($anna, $bert): void {
        $game = app(BoardGameService::class)->start(NineMensMorris::SLUG, $anna, $bert, ratedGate: app(RatedBoard::class)->pin($anna, $bert));

        foreach (NineMensMorrisOn::BLOCKING_GAME as $move) {
            $game = app(BoardGameService::class)->move($game->refresh(), $game->player($game->turn), $move, $game->ply + 1);
        }
    };

    $play();
    $this->travel(1)->seconds();
    movesPerGameChange();
    $this->travel(1)->days();
    $play();

    expect(SeasonAttestation::query()->orderBy('id')->get()->map->only(['height', 'reason', 'subject'])->all())
        ->toBe([['height' => null, 'reason' => 'too-few-moves', 'subject' => '10'], ['height' => 1, 'reason' => null, 'subject' => null]]);
});

test('RealGame: after the change the minimum is per game; chess and Go stay at 20', function (string $weightKey, int $moves, ?string $reason) {
    $change = movesPerGameChange();

    $verdict = app(SeasonChains::class)->chain($this->season->refresh())->attest(movesWin($weightKey, $moves));

    expect($verdict->reason)->toBe($reason)
        ->and(SignedEvent::fromInput($change->nostrEvent->payload())->tagsNamed('moves'))->toBe([['blockli', '10'], ['nine-mens-morris', '10']]);
})->with([
    'Blockli 10' => ['blockli/blitz', 10, null],
    'Blockli 9' => ['blockli/blitz', 9, 'too-few-moves'],
    'morris 10' => ['nine-mens-morris/correspondence', 10, null],
    'morris 9' => ['nine-mens-morris/correspondence', 9, 'too-few-moves'],
    'chess 19' => ['chess/blitz', 19, 'too-few-moves'],
    'chess 20' => ['chess/blitz', 20, null],
    'Go 9x9 19' => ['go-9/blitz', 19, 'too-few-moves'],
    'Go 9x9 20' => ['go-9/blitz', 20, null],
]);

test('RealGame: a genesis and a change with the single moves value read that value for every game', function () {
    // As every change before NIP rev. 9.30 was stored and signed: `moves` alone.
    app(SeasonChains::class)->changeParameters($this->admin, ['moves' => 20], 'Twenty for all.', CarbonImmutable::now());
    $season = $this->season->refresh()->chainParameters();
    $inForce = $season->inForceAt(CarbonImmutable::now()->addHour());

    expect($this->season->parameters)->not->toHaveKey('game_moves')
        ->and(array_map(fn (string $game): int => $season->genesis->movesFor($game), ['chess', 'blockli', 'nine-mens-morris', 'go-9', 'checkers']))->toBe([20, 20, 20, 20, 20])
        ->and(array_map(fn (string $game): int => $inForce->movesFor($game), ['chess', 'blockli', 'nine-mens-morris', 'go-9', 'checkers']))->toBe([20, 20, 20, 20, 20])
        ->and(app(SeasonChains::class)->chain($this->season)->attest(movesWin('blockli/blitz', 19))->reason)->toBe('too-few-moves');
});

test('RealGame: a per-game minimum is refused for a game that counts no moves, or out of range', function (array $moves) {
    expect(fn () => app(SeasonChains::class)->changeParameters($this->admin, ['game_moves' => $moves], 'x', CarbonImmutable::now()))
        ->toThrow(SeasonReleaseRefused::class, 'out of range')
        ->and(SeasonParameterChange::query()->count())->toBe(0);
})->with([
    'a series game' => [['rocket-league' => 10]],
    'zero' => [['blockli' => 0]],
    'above 200' => [['chess' => 201]],
]);

test('RealGame: season:change-rules signs the change of NIP rev. 9.30 for the live season, and publishes nothing unasked', function () {
    $npub = NostrKeys::hexToNpub($this->admin->pubkey);
    $effective = CarbonImmutable::now()->addHour();

    $this->artisan('season:change-rules', ['admin' => $npub, '--moves' => ['blockli=10']])
        ->expectsConfirmation('Sign and publish this parameter change?', 'no')
        ->assertFailed();
    $this->artisan('season:change-rules', ['admin' => $npub, '--moves' => ['blockli=ten']])->assertFailed();
    expect(SeasonParameterChange::query()->count())->toBe(0);

    $this->artisan('season:change-rules', ['admin' => $npub, '--moves' => ['blockli=10', 'nine-mens-morris=10'], '--subtree-pairlimit' => '1',
        '--effective' => $effective->toIso8601ZuluString(), '--reason' => 'Rules of 2026-12-06.', '--force' => true])
        ->assertSuccessful();

    $change = SeasonParameterChange::query()->sole();

    expect($change->parameters)->toBe(['game_moves' => ['blockli' => 10, 'nine-mens-morris' => 10], 'subtree_pairlimit' => 1, 'subtree' => 90])
        ->and($change->effective_at->getTimestamp())->toBe($effective->getTimestamp())
        ->and($this->season->refresh()->chainParameters()->inForceAt($effective)->movesFor('blockli'))->toBe(10)
        ->and($this->season->chainParameters()->inForceAt($effective->subSecond())->movesFor('blockli'))->toBe(20);
});
