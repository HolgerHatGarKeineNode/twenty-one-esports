<?php

/*
 * A rated chess challenge to one opponent (plan "mining wizard", P4): a live
 * invite (rapid, blitz) or a daily challenge asks what the rated queue asks
 * (RatedChess::challengeRefusal()), and the accept checks again and pins the
 * gate and the clans, as the queue's pairing does. A rated daily win mines
 * as `chess/correspondence`.
 */

use App\Enums\ChessGameStatus;
use App\Enums\ChessInviteStatus;
use App\Models\ChessChallenge;
use App\Models\ChessGame;
use App\Models\ChessInvite;
use App\Models\Clan;
use App\Models\SeasonAttestation;
use App\Models\User;
use App\Support\Badges\BadgeCopy;
use App\Support\Chess\ChessGameService;
use App\Support\Chess\ChessInvites;
use App\Support\Chess\ChessModes;
use App\Support\Chess\ChessQueue;
use App\Support\Chess\ChessRuleViolation;
use App\Support\Chess\DailyChallenges;
use App\Support\Chess\RatedChess;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\TrustFacts;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\TestSigner;

/** Every player Trusted (rank 100), and the pair listing each other or not. */
function ratedChallengeFacts(bool $connected = true): TrustFacts
{
    return new class($connected) implements TrustFacts
    {
        public function __construct(private bool $connected) {}

        public function available(): bool
        {
            return true;
        }

        public function at(array $players, array $gatekeepers): array
        {
            $facts = ['trust' => [], 'anchors' => [], 'assertions' => [], 'lists' => [], 'connected' => $this->connected, 'key' => str_repeat('7', 64)];

            foreach (array_unique([...$players, ...$gatekeepers]) as $player) {
                $facts['trust'][$player] = 100;
                $facts['assertions'][$player] = hash('sha256', 'assertion '.$player);

                if ($this->connected) {
                    $facts['lists'][$player] = hash('sha256', 'list '.$player);
                }
            }

            return $facts;
        }
    };
}

/** A player who owns a clan, so the pinned clans have an entry for them. */
function ratedChallengePlayer(?string $looking = null): User
{
    $user = User::factory()->create(['looking_to_play' => $looking]);
    Clan::factory()->create(['owner_id' => $user->id]);

    return $user;
}

/** 20 full moves of a closed Ruy Lopez, enough for consensus rule 2. */
function ratedChallengeTwentyMoves(ChessGame $game): ChessGame
{
    $moves = [
        'e2e4', 'e7e5', 'g1f3', 'b8c6', 'f1b5', 'a7a6', 'b5a4', 'g8f6', 'e1g1', 'f8e7',
        'f1e1', 'b7b5', 'a4b3', 'd7d6', 'c2c3', 'e8g8', 'h2h3', 'c6b8', 'd2d4', 'b8d7',
        'b1d2', 'c8b7', 'b3c2', 'f8e8', 'd2f1', 'e7f8', 'f1g3', 'g7g6', 'a2a4', 'c7c5',
        'd4d5', 'c5c4', 'c1g5', 'h7h6', 'g5e3', 'd7c5', 'd1d2', 'h6h5', 'e3g5', 'f8e7',
    ];
    $service = app(ChessGameService::class);

    foreach ($moves as $index => $uci) {
        $game = $service->move($game->refresh(), $index % 2 === 0 ? $game->white : $game->black, $uci);
    }

    return $game;
}

function ratedChallengeRefusal(Closure $action): ?string
{
    try {
        $action();
    } catch (ChessRuleViolation $violation) {
        return $violation->reason;
    }

    return null;
}

beforeEach(function () {
    $this->season = openSeason();
    config(['esports.chess.rated_queue' => true]);
});

test('a mutual Trusted pair: a rated blitz challenge from the page, accepted in the lobby, starts a rated game with the gate and the clans pinned', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer('chess/blitz')];

    Livewire::actingAs($me)->withQueryParams(['to' => $friend->npub, 'mode' => 'blitz', 'rated' => '1'])
        ->test('pages::chess.challenge')
        ->assertSet('rated', true)
        ->assertSee(__('You and :name can play rated: a win counts for the ladder and can mine a season block.', ['name' => $friend->displayName()]))
        ->call('send')
        ->assertHasNoErrors()
        ->assertRedirect(route('chess.lobby'));

    $invite = ChessInvite::query()->sole();
    expect($invite->only(['inviter_id', 'invitee_id', 'mode', 'rated']))->toBe(['inviter_id' => $me->id, 'invitee_id' => $friend->id, 'mode' => 'blitz', 'rated' => true]);

    Livewire::actingAs($friend)->test('pages::chess.lobby')
        ->assertSee(__(':mode · Rated · colours drawn at random', ['mode' => ChessModes::label('blitz')]))
        ->call('acceptInvite', $invite->id);

    $game = ChessGame::query()->sole();

    expect($game->rated)->toBeTrue()
        ->and($game->mode)->toBe('blitz')
        ->and($game->ladder_address)->not->toBeNull()
        ->and($game->gate_at_accept['players'])->toHaveKeys([$me->pubkey, $friend->pubkey])
        ->and($game->clans_at_accept)->toHaveKeys([$me->pubkey, $friend->pubkey])
        ->and($invite->refresh()->status)->toBe(ChessInviteStatus::Accepted);
});

test('a mutual Trusted pair: a rated daily challenge from the page, once accepted, is a rated correspondence game with the gate and the clans pinned', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer()];

    // Rated preselected for a pair that passes, without asking for it in the link.
    Livewire::actingAs($me)->withQueryParams(['to' => $friend->npub])
        ->test('pages::chess.challenge')
        ->assertSet('mode', ChessGame::CORRESPONDENCE)
        ->assertSet('rated', true)
        ->call('send')
        ->assertRedirect(route('me.correspondence'));

    $challenge = ChessChallenge::query()->sole();
    expect($challenge->rated)->toBeTrue();

    $game = app(DailyChallenges::class)->accept($challenge, $friend);

    expect($game->rated)->toBeTrue()
        ->and($game->mode)->toBe(ChessGame::CORRESPONDENCE)
        ->and($game->ladder_address)->toContain(':chess/correspondence/')
        ->and($game->gate_at_accept['players'])->toHaveKeys([$me->pubkey, $friend->pubkey])
        ->and($game->clans_at_accept)->toHaveKeys([$me->pubkey, $friend->pubkey]);
});

test('your correspondence games say whether a chess challenge is rated (the season) or casual, sent and received', function (bool $rated) {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend, $rival] = [ratedChallengePlayer(), ratedChallengePlayer(), ratedChallengePlayer()];
    app(DailyChallenges::class)->challenge($me, $friend, 'random', '', $rated);
    app(DailyChallenges::class)->challenge($rival, $me, 'white', '', $rated);
    $type = $rated ? BadgeCopy::season($this->season->slug) : 'Casual';

    $html = $this->actingAs($me)->get(route('me.correspondence'))->assertOk()->getContent();

    expect($html)->toMatch('/data-test="challenge-sent".*?Daily chess · '.preg_quote($type, '/').' · open until /s')
        ->and($html)->toMatch('/data-test="challenge-received".*?Daily chess · '.preg_quote($type, '/').' · you play Black/s')
        ->and($html)->not->toContain('Daily chess · '.($rated ? 'Casual' : BadgeCopy::season($this->season->slug)).' ·');
})->with(['rated' => true, 'casual' => false]);

test('the chess lobby says whether a received daily challenge is for the season or casual', function (bool $rated) {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $rival] = [ratedChallengePlayer(), ratedChallengePlayer()];
    app(DailyChallenges::class)->challenge($rival, $me, 'white', '', $rated);
    $type = $rated ? BadgeCopy::season($this->season->slug) : 'Casual';

    $html = $this->actingAs($me)->get(route('chess.lobby'))->assertOk()->getContent();

    expect($html)->toMatch('/data-test="lobby-daily-challenge".*?Daily chess · '.preg_quote($type, '/').' · you play Black/s');
})->with(['rated' => true, 'casual' => false]);

test('a pair that does not list each other: the rated choice shows the reason and casual instead, the rated send is refused, the casual one goes out', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts(connected: false));
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer('chess/blitz')];

    $page = Livewire::actingAs($me)->withQueryParams(['to' => $friend->npub, 'mode' => 'correspondence', 'rated' => '1'])
        ->test('pages::chess.challenge')
        ->assertSet('rated', true)
        ->assertSee(__('Rated chess needs both players to list each other as opponents.'))
        ->assertSee(__('Challenge casual instead'))
        ->assertSeeHtml('data-test="challenge-state">Daily chess · '.BadgeCopy::season($this->season->slug).' rating not possible · ')
        ->assertDontSee('rated Elo and a season block')
        ->call('send')
        ->assertSee(__('Rated chess needs both players to list each other as opponents.'))
        ->assertNoRedirect();

    expect(ChessChallenge::query()->count())->toBe(0)
        ->and(ratedChallengeRefusal(fn () => app(ChessInvites::class)->invite($me, $friend, 'blitz', rated: true)))->toBe('rated_pair')
        ->and(ratedChallengeRefusal(fn () => app(DailyChallenges::class)->challenge($me, $friend, rated: true)))->toBe('rated_pair');

    // Without rated in the link the page starts casual for this pair.
    Livewire::actingAs($me)->withQueryParams(['to' => $friend->npub])->test('pages::chess.challenge')->assertSet('rated', false);

    $page->set('rated', false)->call('send')->assertRedirect(route('me.correspondence'));

    expect(ChessChallenge::query()->sole()->rated)->toBeFalse();
});

test('the gate turning false between send and accept starts no rated game: the daily challenge stays open, the live invite too, and casual is the way out', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer('chess/blitz')];

    $challenge = app(DailyChallenges::class)->challenge($me, $friend, rated: true);
    $invite = app(ChessInvites::class)->invite($me, $friend, 'blitz', rated: true);

    // The friend unlists me before accepting.
    app()->instance(TrustFacts::class, ratedChallengeFacts(connected: false));

    expect(ratedChallengeRefusal(fn () => app(DailyChallenges::class)->accept($challenge, $friend)))->toBe('rated_pair')
        ->and(ratedChallengeRefusal(fn () => app(ChessInvites::class)->accept($invite, $friend)))->toBe('rated_pair')
        ->and(ChessGame::query()->count())->toBe(0)
        ->and($challenge->refresh()->status)->toBe(ChessInviteStatus::Pending)
        ->and($invite->refresh()->status)->toBe(ChessInviteStatus::Pending);

    // Both lobbies say why: the invitee's card and the inviter's waiting card.
    Livewire::actingAs($friend)->test('pages::chess.lobby')
        ->assertSee(__('Rated chess needs both players to list each other as opponents.'))
        ->assertSee(__('Accept casual'));
    Livewire::actingAs($me)->test('pages::chess.lobby')
        ->assertSee(__('Rated chess needs both players to list each other as opponents.'))
        ->assertSee(__('Invite casual instead'));

    Livewire::actingAs($friend)->test('pages::chess.lobby')->call('acceptInviteCasual', $invite->id);

    $game = ChessGame::query()->sole();

    expect($game->rated)->toBeFalse()
        ->and($game->gate_at_accept)->toBeNull()
        ->and($invite->refresh()->status)->toBe(ChessInviteStatus::Accepted);
});

test('the daily pairing limit: after three rated games today the pair cannot challenge or accept rated, casual still goes out', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer('chess/blitz')];

    $challenge = app(DailyChallenges::class)->challenge($me, $friend, rated: true);
    ChessGame::factory()->count(3)->create(['white_id' => $me->id, 'black_id' => $friend->id, 'rated' => true, 'status' => ChessGameStatus::Finished]);

    expect(ratedChallengeRefusal(fn () => app(DailyChallenges::class)->accept($challenge, $friend)))->toBe('rated_limit')
        ->and(ratedChallengeRefusal(fn () => app(ChessInvites::class)->invite($me, $friend, 'blitz', rated: true)))->toBe('rated_limit')
        ->and(ratedChallengeRefusal(fn () => app(ChessInvites::class)->invite($me, $friend, 'blitz')))->toBeNull();

    // Casual games do not count against it.
    ChessGame::query()->update(['rated' => false]);

    expect(app(DailyChallenges::class)->accept($challenge, $friend)->rated)->toBeTrue();
});

test('a won rated daily game is attested as chess/correspondence and mines a block at weight 2000', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer()];

    $game = app(DailyChallenges::class)->accept(app(DailyChallenges::class)->challenge($me, $friend, rated: true), $friend);
    $game = ratedChallengeTwentyMoves($game);
    app(ChessGameService::class)->resign($game->refresh(), $game->black);

    $attestation = SeasonAttestation::query()->sole();

    expect($attestation->only(['source', 'source_id', 'height', 'rule', 'game', 'mode']))
        ->toBe(['source' => 'chess', 'source_id' => $game->id, 'height' => 1, 'rule' => null, 'game' => 'chess', 'mode' => 'correspondence'])
        // Era 1, one winner: the subsidy times weight 2000 (2x).
        ->and($attestation->reward_per_player)->toBe(2 * (int) $this->season->subsidy)
        ->and($attestation->reward)->toBe(2 * (int) $this->season->subsidy);
});

test('the wizard link: the challenge page with the opponent, the mode and rated, and none while rated chess is closed for the viewer', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer()];

    expect(RatedChess::challengeUrl($friend, 'correspondence'))->toBeNull();

    $this->actingAs($me);

    expect(RatedChess::challengeUrl($friend, 'correspondence'))->toBe(route('chess.challenge', ['to' => $friend->npub, 'mode' => 'correspondence', 'rated' => 1]))
        ->and(RatedChess::challengeUrl($friend, 'rapid'))->toBe(route('chess.challenge', ['to' => $friend->npub, 'mode' => 'rapid', 'rated' => 1]))
        ->and(RatedChess::challengeUrl($me, 'blitz'))->toBeNull()
        ->and(RatedChess::challengeUrl($friend, 'bullet'))->toBeNull();

    config(['esports.chess.rated_queue' => false]);

    expect(RatedChess::challengeUrl($friend, 'blitz'))->toBeNull();
});

test('the challenge page survives a roundtrip in every mode', function (string $mode) {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer()];

    Livewire::actingAs($me)->withQueryParams(['to' => $friend->npub, 'mode' => $mode, 'rated' => '1'])
        ->test('pages::chess.challenge')
        ->assertOk()
        ->call('$refresh')
        ->assertOk()
        ->set('rated', false)
        ->call('$refresh')
        ->assertOk();
})->with(['correspondence', 'rapid', 'blitz']);

test('the queue takes only an open invite of the kind it searches for: a casual search leaves a rated invite open, a rated search a casual one', function (bool $invitedRated) {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer('chess/blitz')];
    $invite = app(ChessInvites::class)->invite($me, $friend, 'blitz', rated: $invitedRated);

    $game = app(ChessQueue::class)->join($friend, 'blitz', rated: ! $invitedRated);

    expect($game)->toBeNull()
        ->and(ChessGame::query()->count())->toBe(0)
        ->and($invite->refresh()->status)->toBe(ChessInviteStatus::Pending);
})->with(['a rated invite, a casual search' => true, 'a casual invite, a rated search' => false]);

/** A player with a test signer, so opponent lists can be signed as the browser would. */
function confirmCardPlayer(string $name): array
{
    $signer = new TestSigner;

    return [User::factory()->withPubkey($signer->pubkey)->create(['name' => $name]), $signer];
}

/**
 * The names and groups of the opponent list, in order.
 *
 * @return list<array{0: string, 1: string}>
 */
function confirmCardList(string $html): array
{
    preg_match_all('/data-test="pick-player" data-group="(\w+)".*?<span class="truncate">([^<]+)<\/span>/s', $html, $rows, PREG_SET_ORDER);

    return array_map(fn (array $row): array => [trim($row[2]), $row[1]], $rows);
}

test('with an opponent the challenge page opens on a confirmation card: the player pinned first and chosen, mutual opponents next, the decided state, no "soon" card, and the rated send', function () {
    Queue::fake();
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $meSigner] = confirmCardPlayer('Me Myself');
    [$friend] = confirmCardPlayer('Friend Pinned');
    [$mutual, $mutualSigner] = confirmCardPlayer('Mutual Mia');
    $opponents = app(Opponents::class);
    $opponents->add($me, $mutual, $meSigner->signTemplates($opponents->prepareAdd($me, $mutual)));
    $this->travel(1)->seconds();
    $opponents->add($mutual, $me, $mutualSigner->signTemplates($opponents->prepareAdd($mutual, $me)));
    $this->travel(1)->seconds();
    // The newest account and the oldest: neither recency puts the linked player first, nor the stranger before Mia.
    User::factory()->create(['name' => 'Stranger Sam']);
    $friend->forceFill(['updated_at' => now()->subYear()])->saveQuietly();

    $page = Livewire::actingAs($me)->withQueryParams(['to' => $friend->npub])->test('pages::chess.challenge')
        ->assertSet('rated', true)
        ->assertSeeHtml('data-test="challenge-card"')
        ->assertSee('Chess against Friend Pinned')
        ->assertSee('Daily chess · '.BadgeCopy::season($this->season->slug).' rated · 48 h to accept')
        ->assertSee('Challenge Friend Pinned')
        ->assertDontSee('Bullet')
        ->assertDontSee('casual, provisional')
        ->assertDontSeeHtml('aria-disabled="true"');

    expect(confirmCardList($page->html()))->toBe([['Friend Pinned', 'linked'], ['Mutual Mia', 'mutual'], ['Stranger Sam', 'other']])
        ->and($page->html())->toContain('aria-checked="true" data-test="pick-player" data-group="linked"');

    // A live mode: the card says what happens while the other player is offline, before the button.
    $page->set('mode', 'blitz')->assertSeeHtml('data-test="live-offline"')
        ->call('$refresh')->assertOk()
        ->set('mode', ChessGame::CORRESPONDENCE)
        ->call('send')
        ->assertHasNoErrors()
        ->assertRedirect(route('me.correspondence'));

    expect(ChessChallenge::query()->sole()->only(['challenger_id', 'challenged_id', 'rated']))->toBe(['challenger_id' => $me->id, 'challenged_id' => $friend->id, 'rated' => true]);
});

test('without an opponent the challenge page is one step, pick an opponent: no card and no button until the pick', function () {
    app()->instance(TrustFacts::class, ratedChallengeFacts());
    [$me, $friend] = [ratedChallengePlayer(), ratedChallengePlayer()];

    Livewire::actingAs($me)->test('pages::chess.challenge')
        ->assertSee('Pick an opponent')
        ->assertDontSeeHtml('data-test="send-challenge"')
        ->assertDontSeeHtml('data-test="challenge-state"')
        ->call('$refresh')->assertOk()
        ->call('pick', $friend->id)
        ->assertSeeHtml('data-test="challenge-state"')
        ->assertSee('Challenge '.$friend->displayName())
        ->call('$refresh')->assertOk();
});
