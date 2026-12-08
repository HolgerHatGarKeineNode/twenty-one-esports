<?php

use App\Enums\TournamentFormat;
use App\Enums\TournamentResultsMode;
use App\Enums\TournamentStatus;
use App\Games\BlockliGo;
use App\Models\Admin;
use App\Models\Tournament;
use App\Models\TournamentParticipant;
use App\Models\User;
use App\Support\Tournaments\FormatOptions;
use App\Support\Tournaments\GameProfile;
use App\Support\Tournaments\TournamentBrackets;
use App\Support\Tournaments\TournamentEditor;
use App\Support\Tournaments\TournamentRuleViolation;
use App\Support\Tournaments\TournamentRunner;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\BlockliGoOn;
use Tests\Support\TestSigner;

/*
|--------------------------------------------------------------------------
| The block breaker of a Blockli Go tournament
|--------------------------------------------------------------------------
|
| User, 2026-12-08: "bau die Block-Brecher auch für Turniere und Live Spiele ein!" The organizer chooses with or
| without the block breaker, or a draw (Tournament::$board_variant); a draw is drawn once per pairing, so both games of
| a pairing (and a decider) are played the same way. Part of the rules players sign up under: it changes only in a
| draft or while sign-up is open. The live game helpers (blockliLive(), blockliLose()) are tests/Support/blockli.php.
|
*/

beforeEach(function () {
    Queue::fake();
    config(['esports.league.nsec' => (new TestSigner)->secret, 'esports.notifications.nsec' => bin2hex(random_bytes(32))]);
});

/** A running two-player Blockli Go knockout whose first game has started. */
function blockliGoTournament(?string $variant): Tournament
{
    $tournament = Tournament::factory()->create([
        'game' => BlockliGo::SLUG, 'mode' => 'correspondence', 'format' => TournamentFormat::SingleElimination,
        'options' => FormatOptions::fromArray([], GameProfile::for(BlockliGo::SLUG, 'correspondence'))->toArray(),
        'capacity' => 2, 'results_mode' => TournamentResultsMode::Players, 'status' => TournamentStatus::Running,
        'slug' => 'blockli-go-'.fake()->unique()->numberBetween(1, 1_000_000), 'board_variant' => $variant,
    ]);

    foreach ([1, 2] as $index) {
        $player = User::factory()->create();
        TournamentParticipant::query()->create(['tournament_id' => $tournament->id, 'user_id' => $player->id, 'name' => "Player {$index}", 'rating' => 1500 - 10 * $index, 'members' => [$player->id]]);
    }

    app(TournamentBrackets::class)->generate($tournament, str_repeat('cd', 32));
    app(TournamentRunner::class)->sync($tournament);

    return $tournament->refresh();
}

/** The block breakers of the tournament's live game: `11` with the block breaker, `-` without. */
function blockliGoBreakers(Tournament $tournament): string
{
    return explode(' ', blockliLive($tournament)->position)[4];
}

test('a tournament plays the block breaker it chose, else the league\'s default', function () {
    BlockliGoOn::play('plain');

    expect(blockliGoBreakers(blockliGoTournament('breaker')))->toBe('11')
        ->and(blockliGoBreakers(blockliGoTournament('plain')))->toBe('-')
        ->and(blockliGoBreakers(blockliGoTournament(null)))->toBe('-');
});

test('a draw is drawn once per pairing: the second game plays the same as the first', function () {
    BlockliGoOn::play('plain');

    foreach (range(1, 8) as $ignored) {
        $tournament = blockliGoTournament('random');
        $first = blockliGoBreakers($tournament);
        blockliLose($tournament, 1);

        expect(blockliLive($tournament)->tournament_game)->toBe(2)
            ->and(blockliGoBreakers($tournament))->toBe($first);
    }
});

test('the organizer chooses the block breaker on the form; the tournament page names it', function () {
    BlockliGoOn::play();
    $admin = User::factory()->create();
    Admin::query()->create(['pubkey' => $admin->pubkey]);

    Livewire::actingAs($admin)->test('pages::admin.tournament-create')
        ->set('name', 'Blockli Go Cup')
        ->call('pickGame', BlockliGo::SLUG.'/correspondence')
        ->set('players', '8')
        ->call('select', TournamentFormat::SingleElimination->value)
        ->call('useBoardVariant', 'both')->assertSet('boardVariant', '')
        ->call('useBoardVariant', 'breaker')->assertSet('boardVariant', 'breaker')
        ->call('create')
        ->assertHasNoErrors();

    $tournament = Tournament::query()->sole();
    expect($tournament->board_variant)->toBe('breaker');

    Livewire::actingAs($admin)->test('pages::admin.tournament-edit', ['tournament' => $tournament])
        ->assertSet('boardVariant', 'breaker')
        ->assertSeeHtml('data-test="tournament-board-variant"')
        ->assertSeeHtml('data-test="board-variant-plain"')
        ->call('useBoardVariant', 'random')
        ->call('save')
        ->assertSet('error', '');

    expect($tournament->refresh()->board_variant)->toBe('random');

    $this->get(route('tournaments.show', $tournament))->assertOk()
        ->assertSee('data-fact="block-breaker"', false)
        ->assertSee('drawn per pairing: both games of a pairing are played the same way');

    // Left as it is, a new tournament stores the league's default, so a later change of the default never changes its rules.
    Livewire::actingAs($admin)->test('pages::admin.tournament-create')
        ->set('name', 'Blockli Go Cup 2')->call('pickGame', BlockliGo::SLUG.'/correspondence')->set('players', '8')
        ->call('create')->assertHasNoErrors();

    expect(Tournament::query()->latest('id')->first()->board_variant)->toBe('random');

    // A chess tournament has no block breaker.
    Livewire::actingAs($admin)->test('pages::admin.tournament-create')
        ->set('name', 'Schach')->call('pickGame', 'chess/blitz')->set('players', '8')
        ->call('create')->assertHasNoErrors();

    expect(Tournament::query()->latest('id')->first()->board_variant)->toBeNull();
});

test('the editor refuses a block breaker a game does not have, and any change once sign-up closed', function () {
    BlockliGoOn::play();
    $admin = User::factory()->create();
    Admin::query()->create(['pubkey' => $admin->pubkey]);
    $refusal = function (Tournament $tournament, ?string $variant) use ($admin): ?string {
        try {
            app(TournamentEditor::class)->update($tournament, $admin, ['board_variant' => $variant]);
        } catch (TournamentRuleViolation $violation) {
            return $violation->reason;
        }

        return null;
    };

    $draft = Tournament::factory()->create(['game' => BlockliGo::SLUG, 'mode' => 'correspondence', 'status' => TournamentStatus::Draft, 'created_by_id' => $admin->id]);
    $chess = Tournament::factory()->create(['game' => 'chess', 'mode' => 'blitz', 'status' => TournamentStatus::Draft, 'created_by_id' => $admin->id]);

    expect($refusal($draft, 'both'))->toBe('board_variant')
        ->and($refusal($chess, 'breaker'))->toBe('board_variant')
        ->and($refusal($draft, 'plain'))->toBeNull()
        ->and($draft->refresh()->board_variant)->toBe('plain');

    $running = blockliGoTournament('plain');

    expect($refusal($running, 'breaker'))->not->toBeNull()
        ->and($running->refresh()->board_variant)->toBe('plain');
});
