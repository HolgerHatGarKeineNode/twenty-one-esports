<?php

/*
| The Nostr opponent invite (plan "Season 1 matchmaking wizard", P5): the note a player signs from the wizard
| ("Add me as an opponent, then we mine Season 1 together", SharePosts `opponent-invite`), its nudge of one waiting
| player (`opponent-nudge`, the player mentioned), and the landing the note links (/mining/invite/<npub>): a signed-in
| reader adds the inviter with one tap and goes on into the wizard with the inviter preselected, a guest logs in first.
| Signed with test keys and archived for the league relays with the queue faked: nothing reaches a relay.
*/

use App\Jobs\PublishNostrEvent;
use App\Models\NostrEvent;
use App\Models\User;
use App\Support\Cards\SharePosts;
use App\Support\Cards\ShareRefused;
use App\Support\Nostr\NostrKeys;
use App\Support\SeasonChain\Opponents;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Support\TestSigner;

beforeEach(function () {
    Queue::fake();
    $this->freezeSecond();
    config(['esports.fair_play.profile_standard.enabled' => false]);
});

/** @return array{0: User, 1: TestSigner} */
function miningInvitePlayer(string $name): array
{
    $signer = new TestSigner;

    return [User::factory()->withPubkey($signer->pubkey)->create(['name' => $name]), $signer];
}

/** $player adds $opponent to their opponent list, signed with $player's key. */
function miningInviteAdds(array $player, User $opponent): void
{
    $opponents = app(Opponents::class);
    $opponents->add($player[0], $opponent, $player[1]->signTemplates($opponents->prepareAdd($player[0], $opponent)));
    test()->travel(1)->seconds();
}

/** The words of a note's content that start with "#" (a hashtag), none expected. @return list<string> */
function miningInviteHashtags(string $content): array
{
    preg_match_all('/(?:^|\s)#\S+/u', $content, $matches);

    return $matches[0];
}

test('the opponent invite is one kind 1 note with the landing URL, no t tag and no hashtag', function () {
    openSeason();
    [$ana] = miningInvitePlayer('ana');
    $landing = route('mining.invite', $ana->npub);

    $note = app(SharePosts::class)->prepare($ana, 'opponent-invite', 'season');
    $tags = collect($note['tags']);

    expect($note['kind'])->toBe(1)
        ->and($tags->where(0, 't')->all())->toBe([])
        ->and($tags->where(0, 'p')->all())->toBe([])
        ->and(miningInviteHashtags($note['content']))->toBe([])
        ->and($note['content'])->toContain($landing)->toContain('Season 1')
        ->and($tags->firstWhere(0, 'r'))->toBe(['r', $landing]);

    // German for a German player, the same landing.
    app()->setLocale('de');
    $german = app(SharePosts::class)->prepare($ana, 'opponent-invite', 'season');
    expect($german['content'])->toContain('als Gegner ein, dann schürfen wir zusammen Season 1')->toContain($landing)
        ->and(miningInviteHashtags($german['content']))->toBe([]);

    // Only the moment "season".
    expect(fn () => app(SharePosts::class)->prepare($ana, 'opponent-invite', 'other'))->toThrow(ShareRefused::class);
});

test('the nudge mentions the one player who has not listed the viewer back, and only him', function () {
    openSeason();
    $ana = miningInvitePlayer('ana');
    [$ben, $benSigner] = miningInvitePlayer('ben');
    [$cleo] = miningInvitePlayer('cleo');
    miningInviteAdds($ana, $ben);

    $note = app(SharePosts::class)->prepare($ana[0], 'opponent-nudge', $ben->npub);
    $tags = collect($note['tags']);

    expect($tags->where(0, 'p')->values()->all())->toBe([['p', $ben->pubkey]])
        ->and($tags->where(0, 't')->all())->toBe([])
        ->and(miningInviteHashtags($note['content']))->toBe([])
        ->and($note['content'])->toContain('nostr:'.NostrKeys::hexToNpub($ben->pubkey))->not->toContain('GG')
        ->toContain(route('mining.invite', $ana[0]->npub));

    // Nobody the viewer does not list, nor a player who lists the viewer back already.
    expect(fn () => app(SharePosts::class)->prepare($ana[0], 'opponent-nudge', $cleo->npub))->toThrow(ShareRefused::class);
    miningInviteAdds([$ben, $benSigner], $ana[0]);
    expect(fn () => app(SharePosts::class)->prepare($ana[0], 'opponent-nudge', $ben->npub))->toThrow(ShareRefused::class);
});

test('the invite is signed with the player\'s key and archived for the league relays, nothing while no season is live', function () {
    [$ana, $signer] = miningInvitePlayer('ana');

    Livewire::actingAs($ana)->test('share-button', ['type' => 'opponent-invite', 'moment' => 'season'])
        ->assertDontSee('data-test="share-button"', false)
        ->call('prepareShare')->assertHasErrors('share');

    openSeason();
    $share = Livewire::actingAs($ana)->test('share-button', ['type' => 'opponent-invite', 'moment' => 'season', 'label' => 'Invite opponents', 'downloads' => false])
        ->assertSee('data-test="share-button" data-type="opponent-invite"', false)->assertDontSee('data-test="share-download-wide"', false);
    $template = $share->call('prepareShare')->effects['returns'][0];
    $note = $signer->sign($template['kind'], $template['tags'], $template['content']);
    $share->call('submitShare', json_encode($note))->assertHasNoErrors();

    expect(NostrEvent::query()->where('kind', SharePosts::KIND)->where('event_id', $note['id'])->exists())->toBeTrue();
    Queue::assertPushed(PublishNostrEvent::class, fn (PublishNostrEvent $job): bool => $job->event->event_id === $note['id']);
    $share->call('$refresh')->assertOk();
});

test('the landing: a signed-in player adds the inviter with one tap and goes on into the wizard with him preselected', function () {
    openSeason();
    [$ana] = miningInvitePlayer('ana');
    [$ben, $benSigner] = miningInvitePlayer('ben');
    $wizard = route('mining', ['opponent' => $ana->npub]);

    $this->actingAs($ben)->get(route('mining.invite', $ana->npub))->assertOk()
        ->assertSee('data-state="player"', false)->assertSee('ana')
        ->assertSee('data-test="opponent-add"', false)
        ->assertSee('href="'.e($wizard).'"', false)->assertSee('data-test="mining-invite-wizard"', false)
        ->assertSee('noindex', false);

    // The one tap: the existing add, signed in the browser with ben's key.
    $button = Livewire::actingAs($ben)->test('opponent-button', ['player' => $ana, 'inline' => true]);
    $templates = $button->call('prepareAdd')->effects['returns'][0];
    $button->call('add', json_encode($benSigner->signTemplates($templates)))->assertHasNoErrors()->assertDispatched('opponent-list-changed');

    expect(app(Opponents::class)->lists($ben, $ana))->toBeTrue();
    $this->actingAs($ben)->get(route('mining.invite', $ana->npub))->assertOk()->assertSee('data-test="opponent-listed"', false);
    Livewire::actingAs($ben)->test('pages::mining.invite', ['npub' => $ana->npub])->call('$refresh')->assertOk()
        ->assertSee('data-test="mining-invite-wizard"', false);
});

test('the landing: the add is the one primary until both list each other, the steps tick off, then the wizard leads', function () {
    openSeason();
    $ana = miningInvitePlayer('ana');
    $ben = miningInvitePlayer('ben');
    $landing = route('mining.invite', $ana[0]->npub);

    // Before the add: the add is the orange full-width primary with a short label (the name stands above), the wizard secondary.
    $before = $this->actingAs($ben[0])->get($landing)->assertOk()
        ->assertSee('data-relation="none"', false)->assertSee('data-test="mining-invite-step-add" data-done="false"', false)
        ->assertSee('Play rated, mine the next block')->getContent();
    expect($before)->toMatch('/class="[^"]*rv-b h-12 w-full[^"]*" data-look="primary">/')
        ->and($before)->toMatch('/<span class="truncate">Add as opponent<\/span>/')
        ->and($before)->not->toContain('Add ana as opponent')
        ->and($before)->toMatch('/data-test="mining-invite-wizard" data-look="secondary"/');

    // Added, the inviter has not listed back: step one ticked, step two waits for him, the wizard stays secondary.
    $page = Livewire::actingAs($ben[0])->test('pages::mining.invite', ['npub' => $ana[0]->npub]);
    miningInviteAdds($ben, $ana[0]);
    $page->dispatch('opponent-list-changed')->assertOk()
        ->assertSee('data-relation="listed"', false)->assertSee('data-test="mining-invite-step-add" data-done="true"', false)
        ->assertSee('Now waiting for ana')->assertSeeHtml('data-test="mining-invite-wizard" data-look="secondary"');

    // Mutual: "You can mine together", and the wizard is the primary.
    miningInviteAdds($ana, $ben[0]);
    $page->dispatch('opponent-list-changed')->assertOk()
        ->assertSee('data-relation="mutual"', false)->assertSee('You can mine together')->assertDontSee('Now waiting for ana')
        ->assertSeeHtml('data-test="mining-invite-wizard" data-look="primary"')
        ->call('$refresh')->assertOk();
});

test('the landing: an inviter who lists the reader already gets "accept the request" as the primary', function () {
    openSeason();
    $ana = miningInvitePlayer('ana');
    [$ben] = miningInvitePlayer('ben');
    miningInviteAdds($ana, $ben);

    $html = $this->actingAs($ben)->get(route('mining.invite', $ana[0]->npub))->assertOk()
        ->assertSee('data-relation="lists-you"', false)->getContent();

    expect($html)->toMatch('/<span class="truncate">Accept the request<\/span>/')
        ->and($html)->toMatch('/data-test="mining-invite-wizard" data-look="secondary"/');
});

test('the landing: a guest logs in first and comes back to it, the inviter sees his own link, an unknown npub is 404', function () {
    openSeason();
    [$ana] = miningInvitePlayer('ana');
    $landing = route('mining.invite', $ana->npub);

    $this->get($landing)->assertOk()
        ->assertSee('data-state="guest"', false)->assertSee('data-test="mining-invite-login"', false)
        ->assertDontSee('data-test="opponent-add"', false)->assertDontSee('data-test="mining-invite-wizard"', false)
        ->assertSessionHas('url.intended', $landing);

    $this->actingAs($ana)->get($landing)->assertOk()->assertSee('data-state="own"', false)
        ->assertDontSee('data-test="opponent-add"', false);

    $this->get(route('mining.invite', NostrKeys::hexToNpub(str_repeat('ab', 32))))->assertNotFound();
});
