<?php

use App\Enums\BoardGameStatus;
use App\Enums\SeriesResolution;
use App\Games\BlockliGo;
use App\Games\GameRegistry;
use App\Models\BoardGame;
use App\Models\Clan;
use App\Models\Lineup;
use App\Models\SeriesMatch;
use App\Models\SeriesMatchBoard;
use App\Models\User;
use App\Support\Board\BoardGameService;
use App\Support\Chess\ChessTeamMatches;
use App\Support\Series\ChallengeDraft;
use App\Support\Series\SeriesService;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BlockliGoOn;
use Tests\Support\TestSigner;

/*
 * Blockli Go team matches (2026-12-07: "genauso in Turniere und Clanspiele eingebunden"): the Blockli team match of
 * tests/Feature/BlockliTeamMatchTest.php with a Blockli Go rapid lineup and Blockli Go games on the boards. White
 * places and moves first, so the challenger has the first move on boards 1 and 3, as in chess. A board takes the
 * league's block breaker default (`esports.board_games.games.blockli-go.variant`): no challenge chooses for it.
 */

beforeEach(function () {
    Queue::fake();
    BlockliGoOn::play('breaker');
    $this->teamMatches = app(ChessTeamMatches::class);
});

/**
 * A ready Blockli Go rapid lineup: the clan owner as captain (a real key) plus `$players - 1` more active players.
 *
 * @return array{0: Lineup, 1: User, 2: TestSigner}
 */
function blockliGoTeamLineup(int $players = 3): array
{
    $signer = new TestSigner;
    $captain = User::factory()->withPubkey($signer->pubkey)->create();
    $lineup = Lineup::factory()->game(BlockliGo::SLUG, 'rapid')->ready($players - 2)->create(['clan_id' => Clan::factory()->create(['owner_id' => $captain->id])->id]);

    return [$lineup->load('clan', 'seats.user'), $captain, $signer];
}

/**
 * A team match of two fresh lineups, accepted, named and locked.
 */
function lockedBlockliGoTeamMatch(int $boards = 2): SeriesMatch
{
    [$a, $b] = [blockliGoTeamLineup(), blockliGoTeamLineup()];
    $service = app(SeriesService::class);
    $start = now()->addHours(2)->startOfMinute()->getTimestamp();
    $draft = new ChallengeDraft($a[0]->id, $b[0]->id, 1, false, [$start, $start + 3600], $start - 3600, 'gl hf', $boards);
    $match = $service->challenge($a[1], $draft, $a[2]->signTemplates($service->prepareChallenge($a[1], $draft)['templates']));
    $at = $match->proposals[0];
    $service->answer($match, $b[1], 'accepted', $at, $b[2]->signTemplates($service->prepareAnswer($match, $b[1], 'accepted', $at)));
    $match->refresh();

    $active = fn (Lineup $lineup): array => array_slice(array_map(fn ($seat) => $seat->user_id, $lineup->fresh()->activeSeats()), 0, $boards);
    $teamMatches = app(ChessTeamMatches::class);
    $teamMatches->name($match, $a[1], $active($a[0]));
    $teamMatches->name($match, $b[1], $active($b[0]));
    test()->travelTo(ChessTeamMatches::lockAt($match->refresh())->copy()->addSecond());
    expect($teamMatches->lock($match))->toBe('locked');

    return $match->refresh();
}

/** @return array<int, BoardGame> */
function startedBlockliGoTeamBoards(SeriesMatch $match): array
{
    test()->travelTo($match->refresh()->start_at->copy()->addSecond());
    app(ChessTeamMatches::class)->startDue();

    return BoardGame::query()->with(['white', 'black'])->where('series_match_id', $match->id)->orderBy('board')->get()->keyBy('board')->all();
}

/** The four pawns placed, then `$loser` resigns: a played result. */
function decideBlockliGoTeamBoard(BoardGame $game, string $loser): BoardGame
{
    $service = app(BoardGameService::class);

    foreach (['d4', 'd3', 'c5', 'e5'] as $move) {
        $game = $game->refresh()->loadMissing(['white', 'black']);
        $service->move($game, $game->turn === 'w' ? $game->white : $game->black, $move, $game->ply + 1);
    }

    $game = $game->refresh()->loadMissing(['white', 'black']);
    $service->resign($game, $loser === 'w' ? $game->white : $game->black);

    return $game->refresh();
}

test('Blockli Go rapid plays team matches over 2 or 3 boards, and the clan page offers its lineup', function () {
    $registry = app(GameRegistry::class);
    $owner = User::factory()->create();
    $clan = Clan::factory()->create(['owner_id' => $owner->id]);
    $game = $registry->get(BlockliGo::SLUG);
    $rapid = $registry->mode(BlockliGo::SLUG, 'rapid');

    expect($rapid->boards)->toBe([2, 3])
        ->and($rapid->lineupMinimum())->toBe(2)
        ->and($registry->mode(BlockliGo::SLUG, 'blitz')->boards)->toBe([])
        ->and($registry->isTeamMatchMode(BlockliGo::SLUG, 'rapid'))->toBeTrue()
        ->and($registry->teamMatchModes())->toMatchArray([BlockliGo::SLUG => ['rapid']])
        // One result per board, as chess, Blockli and Go.
        ->and($game->validateResult($rapid, ['format' => 'team', 'boards' => ['1-0', '0-1', '1/2-1/2']]))->toBe([])
        ->and($game->validateResult($rapid, ['format' => 'team', 'boards' => ['1-0']]))->toBe(['boards_not_allowed'])
        ->and($game->validateResult($rapid, ['format' => 'solo', 'result' => '0-1']))->toBe([]);

    $this->actingAs($owner)->get(route('clans.manage', $clan))->assertOk()
        ->assertSee('data-test="edit-lineup-blockli-go-rapid"', false)
        ->assertDontSee('data-test="edit-lineup-blockli-go-blitz"', false);

    Livewire::actingAs($owner)->test('pages::clans.manage', ['clan' => $clan])
        ->call('editLineup', 'rapid', BlockliGo::SLUG)->assertHasNoErrors()
        ->assertSet('editingGame', BlockliGo::SLUG)->assertSet('editing', 'rapid');
});

test('each board starts as a Blockli Go game on the rapid clock in the league\'s variant, the challenger moving first on odd boards', function () {
    $match = lockedBlockliGoTeamMatch(boards: 2);
    $games = startedBlockliGoTeamBoards($match);
    $player = fn (string $side, int $board) => SeriesMatchBoard::query()->where('series_match_id', $match->id)->where('side', $side)->where('board', $board)->value('user_id');

    expect($games)->toHaveCount(2)
        ->and(collect($games)->pluck('game')->unique()->all())->toBe([BlockliGo::SLUG])
        ->and(collect($games)->pluck('mode')->unique()->all())->toBe(['rapid'])
        ->and(collect($games)->pluck('status')->unique()->all())->toBe([BoardGameStatus::Active])
        // The league's default here: with the block breaker, one break a side.
        ->and($games[1]->position)->toBe('b2,f6 f2,b6 w - 11')
        ->and($games[1]->white_id)->toBe($player('challenger', 1))
        ->and($games[2]->white_id)->toBe($player('challenged', 2))
        // Rapid 10+5, and 600 s for the first move from the agreed start, as every team board.
        ->and($games[1]->initial_ms)->toBe(600_000)
        ->and($games[1]->increment_ms)->toBe(5_000)
        ->and($games[1]->first_move_seconds)->toBe(600);
});

test('a 2:1 Blockli Go team win goes to the challenger, and the rules page names Blockli Go team matches', function () {
    $match = lockedBlockliGoTeamMatch(boards: 3);
    $games = startedBlockliGoTeamBoards($match);

    // Boards 1 and 3: the challenger plays White (`w`); board 2: Black (`b`).
    decideBlockliGoTeamBoard($games[1], 'b');
    decideBlockliGoTeamBoard($games[2], 'w');
    decideBlockliGoTeamBoard($games[3], 'w');
    $match->refresh();

    expect($match->winner)->toBe('challenger')
        ->and($match->resolution)->toBe(SeriesResolution::Admin)
        ->and(ChessTeamMatches::score(ChessTeamMatches::boardResults($match)))->toBe(['challenger' => 4, 'challenged' => 2]);

    $this->get(route('rules'))->assertOk()
        ->assertSee('Two clans play chess or Blockli Go on 2 or 3 boards at the same time', false)
        ->assertSee('Blockli Go team matches follow the same rules with a Blockli Go rapid lineup', false);

    $this->withSession(['locale' => 'de'])->get(route('rules'))->assertOk()
        ->assertSee('Zwei Clans spielen gleichzeitig Schach oder Blockli Go an 2 oder 3 Brettern')
        ->assertSee('Blockli-Go-Mannschaftskämpfe folgen denselben Regeln');
});
