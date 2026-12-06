<?php

/*
| "Mine Season 1" on every page a player starts a game from (plan "Season 1 matchmaking wizard", P5): one
| component, x-season.mine-cta, links the wizard (/mining) with the game, mode and opponent the page knows, and
| renders nothing while no season is live. A page that gets the CTA joins the dataset here.
*/

use App\Games\Blockli;
use App\Games\GameRegistry;
use App\Models\BoardGame;
use App\Models\User;
use App\Support\Hyper\HyperMining;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function () {
    $this->withoutVite();
    config([
        'esports.board_games.enabled' => true,
        'esports.board_games.games.'.Blockli::SLUG.'.enabled' => true,
        'esports.hyper.enabled' => true,
    ]);
    app()->forgetInstance(GameRegistry::class);

    // As routes/web.php routes them when the switches are on at boot (the test app boots with them off).
    foreach (['board.show' => 'board.php', 'hyper.index' => 'hyper.php'] as $name => $file) {
        if (! Route::has($name)) {
            Route::middleware('web')->group(base_path('routes/'.$file));
        }
    }
    app('router')->getRoutes()->refreshNameLookups();
    app('router')->getRoutes()->refreshActionLookups();

    $this->viewer = User::factory()->withPubkey(str_repeat('a1', 32))->create(['name' => 'viewer']);
    $this->other = User::factory()->withPubkey(str_repeat('b2', 32))->create(['name' => 'other']);
});

/** The hrefs of the "Mine Season 1" links in $html (data-test "mine-cta", or a page's own "…-mine"). @return list<string> */
function mineCtaHrefs(string $html): array
{
    preg_match_all('/<a href="([^"]*)"[^>]*data-test="(?:mine-cta|[a-z-]+-mine)"/', $html, $matches);

    return array_map(fn (string $href): string => html_entity_decode($href), $matches[1]);
}

dataset('mine cta pages', [
    'home' => [fn () => route('home'), fn () => route('mining')],
    'chess lobby' => [fn () => route('chess.lobby'), fn () => route('mining', ['game' => 'chess'])],
    'board lobby' => [fn () => route('board.lobby', Blockli::SLUG), fn () => route('mining', ['game' => Blockli::SLUG])],
    'board correspondence' => [fn () => route('board.correspondence', Blockli::SLUG), fn () => route('mining', ['game' => Blockli::SLUG, 'mode' => BoardGame::CORRESPONDENCE])],
    'hyper' => [fn () => route('hyper.index'), fn () => route('mining', ['game' => HyperMining::GAME])],
    'challenge a player' => [fn (User $other) => route('challenge', ['to' => $other->npub]), fn (User $other) => route('mining', ['opponent' => $other->npub])],
    'challenges create' => [fn () => route('challenges.create'), fn () => route('mining')],
    'challenges casual' => [fn () => route('challenges.casual'), fn () => route('mining')],
    'me hub' => [fn () => route('dashboard'), fn () => route('mining')],
    'me correspondence' => [fn () => route('me.correspondence'), fn () => route('mining')],
    'player profile' => [fn (User $other) => route('players.show', $other->npub), fn (User $other) => route('mining', ['opponent' => $other->npub])],
    'play' => [fn () => route('play'), fn () => route('mining')],
    'settings opponents' => [fn () => route('settings.opponents'), fn () => route('mining')],
]);

test('the page links the wizard with the game, mode and opponent it knows', function (Closure $url, Closure $link) {
    openSeason();

    $hrefs = mineCtaHrefs($this->actingAs($this->viewer)->get($url($this->other))->assertOk()->getContent());

    expect($hrefs)->toContain($link($this->other));
})->with('mine cta pages');

test('no page shows the CTA while no season is live', function (Closure $url, Closure $link) {
    $html = $this->actingAs($this->viewer)->get($url($this->other))->assertOk()->getContent();

    expect(mineCtaHrefs($html))->toBe([])->and($html)->not->toContain('-strip"');
})->with('mine cta pages');

test('the Livewire pages with the CTA survive a roundtrip', function (string $page, array $params) {
    openSeason();

    Livewire::actingAs($this->viewer)->test($page, $params)->call('$refresh')->assertOk()->assertSee('data-test="mine-cta"', false);
})->with([
    'challenge a player' => ['pages::challenges.player', []],
    'challenges create' => ['pages::challenges.create', []],
    'challenges casual' => ['pages::challenges.casual', []],
    'me hub' => ['pages::me.hub', []],
    'me correspondence' => ['pages::me.correspondence', []],
    'settings opponents' => ['pages::settings.opponents', []],
    'board correspondence' => ['pages::board.correspondence', ['board' => Blockli::SLUG]],
    'board lobby' => ['pages::board.lobby', ['board' => Blockli::SLUG]],
    'chess lobby' => ['pages::chess.lobby', []],
]);
