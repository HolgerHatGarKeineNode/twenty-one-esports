<?php

use App\Enums\BoardGameStatus;
use App\Games\Blockli;
use App\Games\BlockliGo;
use App\Games\GameRegistry;
use App\Jobs\PublishNostrEvent;
use App\Jobs\SendNostrDm;
use App\Jobs\SendWebPush;
use App\Models\BoardChallenge;
use App\Models\BoardGame;
use App\Models\BoardInvite;
use App\Models\BoardQueueEntry;
use App\Models\User;
use App\Support\Board\BlockliGoRules;
use App\Support\Board\BoardChallenges;
use App\Support\Board\BoardGameService;
use App\Support\Board\BoardInvites;
use App\Support\Board\BoardQueue;
use App\Support\Board\BoardRuleViolation;
use App\Support\Cards\PageCard;
use App\Support\Pages\RulesPage;
use App\Support\Tournaments\GameProfile;
use App\Support\Tournaments\TournamentGames;
use App\Support\Tournaments\TournamentRunner;
use App\Support\TwentyOne\Stream\BoardScene;
use App\Support\TwentyOne\Stream\RotationPlanner;
use App\Support\TwentyOne\Stream\SceneRenderer;
use App\Support\TwentyOne\Stream\SceneSource;
use App\Support\TwentyOne\Stream\StreamStats;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BlockliGoOn;
use Tests\Support\BlockliOn;

/*
|--------------------------------------------------------------------------
| Blockli Go in the league
|--------------------------------------------------------------------------
|
| Blocks and territory on 7 x 7 (App\Support\Board\BlockliGoRules), played on the board game core like Blockli:
| behind its own switch, blitz 5+3, rapid 10+5 (with clan team matches on 2 or 3 boards) and one move a day, two
| legs a tournament pairing. The block breaker is a variant: a challenge, a live search or invite and a tournament
| choose it or leave it to a draw (a search pairs only choices that meet, a tournament draws once per pairing); a team
| match and an invite link take the config's default (`random`).
|
*/

beforeEach(function () {
    Queue::fake();
    Bus::fake([SendWebPush::class, SendNostrDm::class, PublishNostrEvent::class]);
    config(['esports.notifications.nsec' => bin2hex(random_bytes(32))]);
});

/** The reason a board action is refused with, or null when it is not. */
function blockliGoRefusal(Closure $action): ?string
{
    try {
        $action();
    } catch (BoardRuleViolation $violation) {
        return $violation->reason;
    }

    return null;
}

test('Blockli Go is there only while its switch is on, and then right after Blockli, as Blockli in tournaments and team matches', function () {
    expect(app(GameRegistry::class)->find(BlockliGo::SLUG))->toBeNull()
        ->and(array_column(RulesPage::sections(), 'id'))->not->toContain(BlockliGo::SLUG);

    BlockliOn::play();
    $registry = BlockliGoOn::play();
    $boards = array_keys($registry->boards());
    $game = $registry->find(BlockliGo::SLUG);

    expect($game)->toBeInstanceOf(BlockliGo::class)
        ->and($registry->isBoard(BlockliGo::SLUG))->toBeTrue()
        ->and(array_search(BlockliGo::SLUG, $boards, true))->toBe(array_search('blockli', $boards, true) + 1)
        ->and(array_column(RulesPage::sections(), 'id'))->toContain(BlockliGo::SLUG)
        // Blitz and rapid live, one move a day; the lobby plays blitz.
        ->and(array_keys($game->modes()))->toBe(['blitz', 'rapid', 'correspondence'])
        ->and($game->liveModes())->toBe(['blitz', 'rapid'])
        ->and($game->lobbyMode())->toBe('blitz')
        // Clan team matches in rapid on 2 or 3 boards, as Blockli and chess.
        ->and($game->mode('rapid')->boards)->toBe([2, 3])
        ->and($game->mode('blitz')->boards)->toBe([])
        // A pairing plays two games with the colours swapped; every mode is planned in tournaments.
        ->and(TournamentRunner::playsTwoLegs(BlockliGo::SLUG))->toBeTrue()
        ->and(GameProfile::for(BlockliGo::SLUG, 'blitz')->bestOf)->toBe(2)
        ->and(GameProfile::for(BlockliGo::SLUG, 'rapid')->bestOf)->toBe(2)
        ->and(GameProfile::for(BlockliGo::SLUG, 'correspondence')->isBoard())->toBeTrue()
        // The block breaker: with or without, a draw per game unless a challenge chooses.
        ->and($game->variants())->toBe(BlockliGoRules::VARIANTS)
        ->and($game->defaultVariant())->toBe('random');
});

test('a game with the block breaker is played on the server: placing, a pawn and a block a move, one break each, until the territory decides', function () {
    BlockliGoOn::play();
    $games = app(BoardGameService::class);
    [$white, $black] = [User::factory()->create(), User::factory()->create()];
    $game = $games->start(BlockliGo::SLUG, $white, $black, 'blitz', variant: 'breaker');

    expect($game->mode)->toBe('blitz')
        ->and($game->position)->toBe('b2,f6 f2,b6 w - 11')
        ->and($games->startOf($game, $games->rulesOf($game)))->toBe('b2,f6 f2,b6 w - 11');

    // Setting up: White, Black, White, Black, each on any empty square.
    foreach ([[$white, 'd4'], [$black, 'd3'], [$white, 'c5'], [$black, 'e5']] as $ply => [$player, $square]) {
        $game = $games->move($game, $player, $square, $ply + 1);
    }

    // A pawn and a block; then Black breaks White's block from the square beside it.
    $game = $games->move($game, $white, 'c5-c6e', 5);
    $game = $games->move($game, $black, 'e5-e6n', 6);
    $game = $games->move($game, $white, 'd4n', 7);
    $game = $games->move($game, $black, 'e6-d6xw', 8);

    expect($game->position)->toBe('b2,d4,c6,f6 f2,d3,b6,d6 w d4nw,e6nb 10')
        ->and($game->moves()->orderBy('ply')->pluck('notation')->all())->toBe(['d4', 'd3', 'c5', 'e5', 'c5-c6→', 'e5-e6↑', 'd4↑', 'e6-d6×←'])
        // Black's break is spent.
        ->and(blockliGoRefusal(fn () => $games->move($game, $black, 'd6xs', 9)))->not->toBeNull();

    // The last gap closes: 28 squares for White, 21 for Black.
    $game = $games->move(BlockliGoOn::setUp($game, BlockliGoOn::ALMOST_OVER), $white, 'd6-d7e', 9);

    expect($game->status)->toBe(BoardGameStatus::Finished)
        ->and($game->result)->toBe('1-0')
        ->and($game->end_reason)->toBe('territory');
});

test('a game starts in the variant chosen, else in the config\'s; random draws both, an unknown one is refused', function () {
    BlockliGoOn::play('plain');
    $games = app(BoardGameService::class);
    $players = fn (): array => [User::factory()->create(), User::factory()->create()];
    $breakers = fn (BoardGame $game): string => explode(' ', $game->position)[4];

    expect($breakers($games->start(BlockliGo::SLUG, ...$players())))->toBe('-')
        ->and($breakers($games->start(BlockliGo::SLUG, ...$players(), variant: 'breaker')))->toBe('11')
        ->and(blockliGoRefusal(fn () => $games->start(BlockliGo::SLUG, ...$players(), variant: 'both')))->toBe('variant');

    BlockliGoOn::play('breaker');
    expect($breakers(app(BoardGameService::class)->start(BlockliGo::SLUG, ...$players())))->toBe('11');

    // A typo in the config is no reason to stop a game: it draws.
    expect(BlockliGoOn::play('sometimes')->find(BlockliGo::SLUG)->defaultVariant())->toBe('random');

    BlockliGoOn::play('random');
    $drawn = [];

    foreach (range(1, 40) as $ignored) {
        $drawn[$breakers(app(BoardGameService::class)->start(BlockliGo::SLUG, ...$players()))] = true;
    }

    expect(array_map(strval(...), array_keys($drawn)))->toEqualCanonicalizing(['-', '11']);
});

test('a correspondence challenge chooses the block breaker or leaves it to a draw at the accept', function () {
    BlockliGoOn::play();
    $challenges = app(BoardChallenges::class);
    [$anna, $bert, $cleo] = [User::factory()->create(), User::factory()->create(), User::factory()->create()];

    expect(blockliGoRefusal(fn () => $challenges->challenge($anna, $bert, BlockliGo::SLUG, variant: 'both')))->toBe('variant');

    $with = $challenges->challenge($anna, $bert, BlockliGo::SLUG, 'white', variant: 'breaker');
    $drawn = $challenges->challenge($anna, $cleo, BlockliGo::SLUG);

    expect($with->variant)->toBe('breaker')
        ->and($drawn->variant)->toBe('random')
        ->and($challenges->accept($with, $bert)->position)->toBe('b2,f6 f2,b6 w - 11')
        ->and(explode(' ', $challenges->accept($drawn, $cleo)->position)[4])->toBeIn(['-', '11']);
});

test('the correspondence page offers the block breaker as a choice, preselected with the default', function () {
    BlockliGoOn::play();
    [$anna, $bert] = [User::factory()->create(), User::factory()->create()];

    Livewire::actingAs($anna)->test('pages::board.correspondence', ['board' => BlockliGo::SLUG])
        ->assertSet('variant', 'random')
        ->assertSeeHtml('data-test="challenge-variants"')
        ->assertSeeHtml('data-test="variant-breaker"')
        ->call('pick', $bert->id)
        ->set('variant', 'plain')
        ->call('send')
        ->assertSet('error', '')
        ->assertSee('Without block breaker');

    expect(BoardChallenge::query()->sole()->variant)->toBe('plain');

    Livewire::actingAs($bert)->test('pages::board.correspondence', ['board' => BlockliGo::SLUG])
        ->assertSeeHtml('data-test="challenge-variant"');

    // A made-up variant from the form is refused before anything is sent.
    Livewire::actingAs($bert)->test('pages::board.correspondence', ['board' => BlockliGo::SLUG])
        ->call('pick', $anna->id)
        ->set('variant', 'both')
        ->call('send')
        ->assertHasErrors('variant');
});

test('the live queue pairs only block breaker choices that meet, and the game plays the one asked for', function () {
    BlockliGoOn::play();
    $queue = app(BoardQueue::class);
    [$anna, $bert, $cleo, $dora] = User::factory()->count(4)->create()->all();

    expect(blockliGoRefusal(fn () => $queue->join($anna, BlockliGo::SLUG, 'blitz', variant: 'both')))->toBe('variant')
        ->and($queue->join($anna, BlockliGo::SLUG, 'blitz', variant: 'breaker'))->toBeNull()
        // With and without never meet: both keep searching.
        ->and($queue->join($bert, BlockliGo::SLUG, 'blitz', variant: 'plain'))->toBeNull()
        ->and(BoardQueueEntry::query()->pluck('variant', 'user_id')->all())->toBe([$anna->id => 'breaker', $bert->id => 'plain']);

    // Without meets without, though Anna waits longer; a draw meets the one left and plays what she asked for.
    $plain = $queue->join($cleo, BlockliGo::SLUG, 'blitz', variant: 'plain');
    $breaker = $queue->join($dora, BlockliGo::SLUG, 'blitz', variant: 'random');

    expect([$plain->white_id, $plain->black_id])->toEqualCanonicalizing([$bert->id, $cleo->id])
        ->and(explode(' ', $plain->position)[4])->toBe('-')
        ->and([$breaker->white_id, $breaker->black_id])->toEqualCanonicalizing([$anna->id, $dora->id])
        ->and(explode(' ', $breaker->position)[4])->toBe('11');

    // No choice is the league's default: a search without one asks for it.
    BlockliGoOn::play('plain');
    $eric = User::factory()->create();
    app(BoardQueue::class)->join($eric, BlockliGo::SLUG, 'rapid');

    expect(BoardQueueEntry::query()->where('user_id', $eric->id)->value('variant'))->toBe('plain');
});

test('a live invite asks for the block breaker; a search pairs it only where the choices meet', function () {
    BlockliGoOn::play();
    $invites = app(BoardInvites::class);
    [$anna, $bert, $cleo, $dora, $eric] = User::factory()->count(5)->create()->all();
    collect([$bert, $cleo])->each(fn (User $user) => $user->forceFill(['looking_to_play' => BlockliGo::SLUG.'/blitz'])->save());

    $invite = $invites->invite($anna, $bert, BlockliGo::SLUG, 'blitz', 'breaker');

    expect($invite->variant)->toBe('breaker')
        ->and($invites->accept($invite, $bert)->position)->toBe('b2,f6 f2,b6 w - 11');

    // Cleo searches without: an invite with the block breaker stays an open invite, a draw starts her game without.
    app(BoardQueue::class)->join($cleo, BlockliGo::SLUG, 'blitz', variant: 'plain');
    $with = $invites->invite($dora, $cleo, BlockliGo::SLUG, 'blitz', 'breaker');

    expect($with->board_game_id)->toBeNull()
        ->and($with->isOpen())->toBeTrue();

    $drawn = $invites->invite($eric, $cleo, BlockliGo::SLUG, 'blitz', 'random');

    expect($drawn->boardGame->position)->toBe('b2,f6 f2,b6 w - -');
});

test('a search skips an open invite whose block breaker it does not want', function () {
    BlockliGoOn::play();
    [$anna, $bert] = User::factory()->count(2)->create()->all();
    $bert->forceFill(['looking_to_play' => BlockliGo::SLUG.'/blitz'])->save();
    $invite = app(BoardInvites::class)->invite($anna, $bert, BlockliGo::SLUG, 'blitz', 'breaker');

    expect(app(BoardQueue::class)->join($bert, BlockliGo::SLUG, 'blitz', variant: 'plain'))->toBeNull()
        ->and($invite->refresh()->isOpen())->toBeTrue();

    // Searching again with a draw keeps the place in the queue and takes the invite.
    expect(app(BoardQueue::class)->join($bert, BlockliGo::SLUG, 'blitz', variant: 'random')->position)->toBe('b2,f6 f2,b6 w - 11');
});

test('the lobby offers the block breaker for the search and the invites, preselected with the default, and the cards say which', function () {
    BlockliGoOn::play();
    [$anna, $bert] = User::factory()->count(2)->create()->all();
    $bert->forceFill(['looking_to_play' => BlockliGo::SLUG.'/blitz'])->save();

    Livewire::actingAs($anna)->test('pages::board.lobby', ['board' => BlockliGo::SLUG])
        ->assertSet('variant', 'random')
        ->assertSeeHtml('data-test="live-variants"')
        ->assertSeeHtml('data-test="live-variant-breaker"')
        ->set('variant', 'both')
        ->call('findOpponent', false, 'blitz')
        ->assertSet('error', 'Choose with or without the block breaker, or a draw.')
        ->set('variant', 'breaker')
        ->call('findOpponent', false, 'blitz')
        ->assertSet('error', '')
        ->assertSeeHtml('data-test="searching-variant"')
        ->assertSee('With block breaker');

    expect(BoardQueueEntry::query()->sole()->variant)->toBe('breaker');

    Livewire::actingAs($anna)->test('pages::board.lobby', ['board' => BlockliGo::SLUG])
        ->set('variant', 'plain')
        ->call('invite', $bert->id, 'blitz')
        ->assertSet('error', '')
        ->assertSeeHtml('data-test="waiting-variant"');

    expect(BoardInvite::query()->sole()->variant)->toBe('plain');

    Livewire::actingAs($bert)->test('pages::board.lobby', ['board' => BlockliGo::SLUG])
        ->assertSeeHtml('data-test="invite-variant"')
        ->assertSee('Without block breaker');

    // A game without variants has no such choice.
    BlockliOn::play();
    Livewire::actingAs($anna)->test('pages::board.lobby', ['board' => Blockli::SLUG])
        ->assertSet('variant', '')
        ->assertDontSeeHtml('data-test="live-variants"');
});

test('organizers can make Blockli Go tournaments in every mode', function () {
    BlockliGoOn::play();

    expect(TournamentGames::all())->toMatchArray([
        'blockli-go/blitz' => [BlockliGo::SLUG, 'blitz'],
        'blockli-go/rapid' => [BlockliGo::SLUG, 'rapid'],
        'blockli-go/correspondence' => [BlockliGo::SLUG, 'correspondence'],
    ]);
});

test('the board asks for the wall input: every legal move is clicked as pawn, target and slot, a break too', function () {
    BlockliGoOn::play();
    $games = app(BoardGameService::class);
    $game = BlockliGoOn::setUp($games->start(BlockliGo::SLUG, User::factory()->create(), User::factory()->create()), str_replace(' -', ' 11', BlockliGoOn::ALMOST_OVER));
    $layout = $games->layout($game);
    $state = $games->snapshot($game);
    $ids = array_column($layout['points'] ?? [], 'id');

    expect($layout['input'] ?? null)->toBe('walls')
        ->and($layout['radius'] ?? null)->toBe(30)
        ->and($layout['breakers'] ?? null)->toBe(['w' => 1, 'b' => 1])
        ->and($layout)->not->toHaveKey('pieces')
        ->and($state['breakers'])->toBe(['w' => 1, 'b' => 1])
        ->and($state['legal'])->not->toBe([]);

    foreach ($state['legal'] as $option) {
        expect($option['path'])->toHaveCount(3)
            ->and(array_diff($option['path'], $ids))->toBe([]);
    }

    // Staying is clicking the pawn twice; the slot is named after the square below or left of it. Breaking the block
    // east of d5 is clicked as setting one there would be: the slot holds a block, so it breaks.
    expect(collect($state['legal'])->firstWhere('move', 'd6n')['path'] ?? null)->toBe(['d6', 'd6', 'd6n'])
        ->and(collect($state['legal'])->firstWhere('move', 'd6-c6w')['path'] ?? null)->toBe(['d6', 'c6', 'b6e'])
        ->and(collect($state['legal'])->firstWhere('move', 'd6-d5xe')['path'] ?? null)->toBe(['d6', 'd5', 'd5e']);

    // The plain game says it has no breaker, on the board and in the state.
    $plain = BlockliGoOn::setUp($games->start(BlockliGo::SLUG, User::factory()->create(), User::factory()->create(), variant: 'plain'), BlockliGoOn::ALMOST_OVER);

    expect($games->layout($plain))->toHaveKey('breakers', null)
        ->and($games->snapshot($plain)['breakers'])->toBeNull();
});

test('the game page shows the wall input to the players, the territory and the block breaker to everyone, in German too', function () {
    BlockliGoOn::play();
    [$white, $black] = [User::factory()->create(), User::factory()->create()];
    $game = BlockliGoOn::setUp(app(BoardGameService::class)->start(BlockliGo::SLUG, $white, $black, variant: 'breaker'), str_replace(' -', ' 11', BlockliGoOn::ALMOST_OVER));

    $this->actingAs($white)->get(route('board.show', $game))->assertOk()
        ->assertSee('data-test="wall-input"', false)
        ->assertSee('data-test="confirm-move"', false)
        ->assertSee('data-test="territory"', false)
        ->assertSee('data-test="breakers"', false)
        ->assertSee('Tap one of your pawns.', false)
        ->assertSee('Block breaker left: White :white · Black :black', false);

    $this->actingAs($black)->withSession(['locale' => 'de'])->get(route('board.show', $game))->assertOk()
        ->assertSee('Tippe auf eine deiner Figuren.', false)
        ->assertSee('Abgegrenzt: Weiß :white · Schwarz :black Felder', false)
        ->assertSee('Block-Brecher übrig: Weiß :white · Schwarz :black', false);

    // A guest watches: the page, no input of its own; the lobby and the correspondence page are there.
    auth()->logout();
    $this->get(route('board.show', $game))->assertOk()->assertSee('Blockli Go');
    $this->get(route('board.lobby', BlockliGo::SLUG))->assertOk()->assertSee('Blockli Go');
    $this->get(route('board.correspondence', BlockliGo::SLUG))->assertOk()->assertSee('Blockli Go');
});

test('the rules page explains Blockli Go with the numbers of its rules and the league\'s block breaker default', function () {
    BlockliGoOn::play();

    $this->get(route('rules'))->assertOk()
        ->assertSee('id="blockli-go"', false)
        ->assertSee('Blocks and territory on 7 × 7')
        ->assertSee('Each side has 4 pawns.')
        ->assertSee('up to 2 steps')
        ->assertSee('With the block breaker each side may once in the game break a block')
        ->assertSee('A challenge, a search or an invite chooses with, without or a draw')
        ->assertSee('a draw once per pairing')
        ->assertSee('Where nobody chooses (team matches, invite links): drawn for each game.')
        ->assertSee('there are only 84 places for blocks');

    $this->withSession(['locale' => 'de'])->get(route('rules'))->assertOk()
        ->assertSee('Blöcke und Gebiete auf 7 × 7')
        ->assertSee('Jede Seite hat 4 Figuren.')
        ->assertSee('Mit Block-Brecher darf jede Seite einmal in der Partie einen Block brechen')
        ->assertSee('Wo niemand wählt (Mannschaftskämpfe, Einladungslinks): für jede Partie ausgelost.');

    BlockliGoOn::play('plain');
    $this->withSession(['locale' => 'en'])->get(route('rules'))->assertOk()->assertSee('Where nobody chooses (team matches, invite links): without it.');
});

test('the stream draws a Blockli Go game: blocks as bars along one square, the last one outlined, territory tinted', function () {
    BlockliGoOn::play();
    $games = app(BoardGameService::class);
    // Black has blocked a1 from above; White blocks its right side and so closes off a1 for itself. The game goes on.
    $game = BlockliGoOn::setUp($games->start(BlockliGo::SLUG, User::factory()->create(), User::factory()->create()), 'a1,b2,c3,d6 e1,f2,g3,e4 w a1nb,d1ew,d2ew,d3ew,d4ew,d5ew -');
    $games->move($game, $game->white, 'a1e', 1);

    $data = app(SceneSource::class)->rotation(RotationPlanner::BOARD_SCENE, null, [], 0, (int) now()->getTimestampMs(), app(StreamStats::class)->all());
    $svg = SceneRenderer::fromConfig()->svg($data, RotationPlanner::VIEWS[RotationPlanner::BOARD_SCENE]);
    $drawing = BoardScene::drawing($data['board']['view'], $data['board']['last'], 48, 88, 544);
    $scale = 544 / 656;

    expect($data['board']['mode'])->toStartWith('Blockli Go · ')
        ->and(substr_count($svg, 'data-bar="w:wall-v"'))->toBe(6)
        ->and(substr_count($svg, 'data-bar="b:wall-h"'))->toBe(1)
        ->and(substr_count($svg, 'data-zone="w"'))->toBe(1)
        ->and(substr_count($svg, 'data-zone="b"'))->toBe(0)
        // Eight pawns as discs.
        ->and(substr_count($svg, 'data-piece="w"') + substr_count($svg, 'data-piece="b"'))->toBe(8)
        // A block spans one square and its groove (80 + 16 view units); the newest is the one outlined, not lit with a disc.
        ->and(collect($drawing['bars'])->firstWhere('kind', 'wall-v')['h'])->toEqualWithDelta(96 * $scale, 0.02)
        ->and(collect($drawing['bars'])->where('last', true)->count())->toBe(1)
        ->and($drawing['last'])->toHaveCount(1);
});

test('a Blockli Go game has a link card', function () {
    BlockliGoOn::play();
    $game = BlockliGoOn::setUp(app(BoardGameService::class)->start(BlockliGo::SLUG, User::factory()->create(), User::factory()->create()), BlockliGoOn::ALMOST_OVER);

    $png = PageCard::boardGame($game)->png();

    expect(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n");
});
