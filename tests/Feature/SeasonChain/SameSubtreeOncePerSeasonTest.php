<?php

/*
| Consensus rule 7, once a season (user decision 2026-12-06, NIP rev. 9.30):
| a pair in the same anchor subtree mines its first block of the season in
| a game and is refused `same-subtree` from the second on. The live season
| takes the rule by a Parameter Change (`2158`, `["subtree", "90", "1"]`),
| from its effective time on and never before: a genesis signed without the
| third value keeps "never" for every attestation before it.
*/

use App\Models\User;
use App\Support\Nostr\NostrKeys;
use App\Support\Nostr\SignedEvent;
use App\Support\SeasonChain\BlockChain;
use App\Support\SeasonChain\Candidate;
use App\Support\SeasonChain\ConsensusRule;
use App\Support\SeasonChain\Resolution;
use App\Support\SeasonChain\SeasonChains;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    $this->season = openSeason();
    $this->admin = User::factory()->create();
    config(['esports.board' => [NostrKeys::hexToNpub($this->admin->pubkey)]]);
});

/** A blitz win of $winner over $loser, $hours from now; ana, ben, cleo and dan all draw their trust from the anchor "root". */
function subtreeWin(string $winner, string $loser, float $hours): Candidate
{
    return new Candidate('#'.$hours, '#'.$hours, 'chess', 'chess/blitz', CarbonImmutable::now()->addMinutes((int) round($hours * 60)), Resolution::Admin, 30,
        [$winner], [$loser], null, [$winner, $loser], [$winner, $loser], true,
        ['ana' => 100, 'ben' => 100, 'cleo' => 100, 'dan' => 100], [],
        ['ana' => ['root', 100], 'ben' => ['root', 100], 'cleo' => ['root', 95], 'dan' => ['root', 90]]);
}

function subtreeChain(): BlockChain
{
    return app(SeasonChains::class)->chain(test()->season->refresh());
}

test('SameSubtree: after the change a same-circle pair mines its first block of the season and the second is refused same-subtree; another pair of the circle mines its own first', function () {
    $change = app(SeasonChains::class)->changeParameters($this->admin, ['subtree_pairlimit' => 1], 'A circle pair mines once a season.', CarbonImmutable::now());
    $chain = subtreeChain();

    $first = $chain->attest(subtreeWin('ana', 'ben', 1));
    // The next UTC day, so rule 4 (one block per pairing a day) is not what refuses it.
    $second = $chain->attest(subtreeWin('ben', 'ana', 30));
    $other = $chain->attest(subtreeWin('cleo', 'dan', 31));

    expect([$first->mines(), $first->reason])->toBe([true, null])
        ->and([$second->mines(), $second->rule, $second->reason, $second->subject])->toBe([false, ConsensusRule::SameSubtree, 'same-subtree', 'root'])
        ->and([$other->mines(), $other->reason])->toBe([true, null])
        // Signed with the threshold in force, which the change leaves as it is.
        ->and(SignedEvent::fromInput($change->nostrEvent->payload())->tagsNamed('subtree'))->toBe([['90', '1']])
        ->and($change->parameters)->toBe(['subtree_pairlimit' => 1, 'subtree' => 90]);
});

test('SameSubtree: the change is not retroactive; before its effective time a same-circle pair never mines, as the genesis signed it', function () {
    app(SeasonChains::class)->changeParameters($this->admin, ['subtree_pairlimit' => 1], 'A circle pair mines once a season.', CarbonImmutable::now()->addHours(2));
    $chain = subtreeChain();

    $before = $chain->attest(subtreeWin('ana', 'ben', 1));
    $after = $chain->attest(subtreeWin('ana', 'ben', 3));

    expect([$before->mines(), $before->reason])->toBe([false, 'same-subtree'])
        ->and([$after->mines(), $after->reason])->toBe([true, null])
        ->and($this->season->chainParameters()->genesis->subtreePairLimit)->toBe(0);
});

test('SameSubtree: a pair below the threshold is no circle pair and mines up to the season pairing limit', function () {
    app(SeasonChains::class)->changeParameters($this->admin, ['subtree' => 96, 'subtree_pairlimit' => 1], 'Circle from 96 %.', CarbonImmutable::now());
    $chain = subtreeChain();

    // dan's share of 90 is below 96: cleo and dan are no circle pair, so they mine three blocks, one per day (pairlimit [1, 3]).
    $verdicts = array_map(fn (int $day) => $chain->attest(subtreeWin('cleo', 'dan', 1 + 24 * $day))->reason, [0, 1, 2, 3]);

    expect($verdicts)->toBe([null, null, null, 'pairing-season-limit']);
});

test('SameSubtree: the once-a-season block of a circle pair counts over every game, so a win of the same pair in another game is refused (user decision 2026-12-06)', function () {
    app(SeasonChains::class)->changeParameters($this->admin, ['subtree_pairlimit' => 1], 'A circle pair mines once a season.', CarbonImmutable::now());
    $chain = subtreeChain();

    $chess = $chain->attest(subtreeWin('ana', 'ben', 1));
    $second = $chain->attest(new Candidate('#b', '#b', 'rocket-league', 'rocket-league/1v1', CarbonImmutable::now()->addHours(30), Resolution::Admin, null,
        ['ana'], ['ben'], null, ['ana', 'ben'], ['ana', 'ben'], true,
        ['ana' => 100, 'ben' => 100], [], ['ana' => ['root', 100], 'ben' => ['root', 100]]));

    expect([$chess->mines(), $chess->reason])->toBe([true, null])
        ->and([$second->mines(), $second->reason, $second->subject])->toBe([false, 'same-subtree', 'root']);
});
