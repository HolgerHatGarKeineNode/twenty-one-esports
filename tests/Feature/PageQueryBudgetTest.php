<?php

use App\Enums\InviteStatus;
use App\Enums\TournamentFormat;
use App\Models\Admin;
use App\Models\ChessGame;
use App\Models\Clan;
use App\Models\ClanInvite;
use App\Models\Lineup;
use App\Models\NostrEvent;
use App\Models\SeriesMatch;
use App\Models\Tournament;
use App\Models\TournamentSignup;
use App\Models\TrustRank;
use App\Models\TrustRun;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Support\Navigation\ShellNavigation;
use App\Support\Nostr\SignedEvent;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\Seasons;
use App\Support\Series\Ladders;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\ScoreDemoOn;
use Tests\Support\TestSigner;

/*
|--------------------------------------------------------------------------
| Query budget of the shell and the busiest pages (P5g)
|--------------------------------------------------------------------------
|
| Counts the queries of one request by what they ask, so a count that grows
| back (a lookup per row, a gate asked per menu) turns red here instead of
| in production.
|
*/

/**
 * The SQL of every query one GET runs.
 *
 * @return list<string>
 */
function queriesOf(string $uri): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->get($uri)->assertOk();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

/**
 * @param  list<string>  $queries
 */
function countQueries(array $queries, string $needle): int
{
    return count(array_filter($queries, fn (string $sql) => str_contains($sql, $needle)));
}

test('the footer counters are counted once and then served from the cache', function () {
    User::factory()->count(2)->create();
    // The Mempool count of row 1 asks chess_games by status too, in its own cache (tests/Feature/ShellNavigationTest.php): served here, so only the footer counts.
    Cache::put(ShellNavigation::MEMPOOL_KEY, 0, 60);
    $counters = fn (array $queries) => countQueries($queries, 'count(*) as "aggregate" from "users"')
        + countQueries($queries, 'count(*) as "aggregate" from "clans"')
        + countQueries($queries, 'from "chess_games" where "status" = ?');

    expect($counters(queriesOf(route('rules'))))->toBe(3)
        ->and($counters(queriesOf(route('rules'))))->toBe(0)
        ->and(test()->get(route('rules'))->getContent())->toContain(__('Players').' <b class="text-ink">2</b>');
});

test('the header asks the admin gate once per page', function () {
    $admin = User::factory()->create();
    Admin::query()->create(['pubkey' => $admin->pubkey]);

    $this->actingAs($admin);

    expect(countQueries(queriesOf(route('rules')), 'from "admins" where "pubkey"'))->toBe(1);
});

test('/matches looks up the clan of the filter once, and not at all without a filter', function () {
    $series = SeriesMatch::factory()->accepted()->create();
    $clan = $series->lineup('challenger')->clan;

    expect(countQueries(queriesOf(route('matches.index')), 'from "clans" where "slug" = ?'))->toBe(0)
        ->and(countQueries(queriesOf(route('matches.index', ['clan' => $clan->slug])), 'from "clans" where "slug" = ?'))->toBe(1);
});

test('/challenges/create lists the opponents without a query per opponent', function () {
    $captain = Lineup::factory()->ready()->create()->clan->owner;
    $this->actingAs($captain);
    $userLookups = fn () => countQueries(queriesOf(route('challenges.create')), 'from "users" where "users"."id" = ?');

    Lineup::factory()->ready()->count(2)->create();
    $few = $userLookups();

    Lineup::factory()->ready()->count(4)->create();
    $many = $userLookups();

    expect(Clan::query()->count())->toBe(7)
        ->and($many)->toBe($few);
});

test('a failing cache store does not take the pages down: the footer counts directly', function () {
    User::factory()->count(2)->create();
    // Only flexible() fails; every other cache call goes to the real manager.
    $cache = Mockery::mock(Cache::getFacadeRoot());
    $cache->shouldReceive('flexible')->andThrow(new RuntimeException('cache store down'));
    Cache::swap($cache);
    Exceptions::fake();

    $this->get(route('rules'))->assertOk()->assertSee(__('Players').' <b class="text-ink">2</b>', false);

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'cache store down');
});

/*
|--------------------------------------------------------------------------
| Total query budget per route (performance plan P1a, 2026-10-04)
|--------------------------------------------------------------------------
|
| One data set, one test: the ~12 hot routes as a guest and as the fixed
| "active player" (budgetWorld()), each with the queries of ONE warm GET.
| Warm means the route was asked once before, so the caches it fills are
| filled and the number is what a visitor costs in steady state, whatever
| order the routes run in.
|
| THE LOAD IS THE GET. No page of this list fires a Livewire roundtrip on
| load: not one `lazy`/`defer` child, not one `wire:init`, and the only island
| is the match dock's `skip: true` one. The test below asserts that on every
| response (the `__lazyLoad` and `wire:init=` markers), so the day a page
| gets a lazy child this goes red and the roundtrip has to be counted here,
| not forgotten. Calls the page's own JS starts (the room's 8-second sync,
| the pollers, Echo-driven refreshes) are not part of the load; they are
| counted over time by tests/Browser/LivewireTrafficTest.php.
|
| The budgets are the numbers measured on 2026-10-04 and the assertion is
| `<=`: a route that costs more turns red, a route that got cheaper stays
| green and its budget is lowered by hand (P2 does that, with the saving
| named: docs/plans/…-performance/p2-ergebnis.md, one step per commit). Measured on SQLite, like the whole suite: the count of statements,
| not their cost on PostgreSQL.
|
| QUERY_BUDGET_REPORT=<file> writes the measured table there (markdown).
|
*/

/**
 * The fixed fixture: the player (a seat of a ready 3v3 lineup, so the room is theirs) with one chess game, one
 * series, one tournament signup and one clan invite; on top of that a running tournament, a running score board
 * and a live season, so every hot page has something to show.
 *
 * @return array{player: User, series: SeriesMatch, running: Tournament, scores: string}
 */
function budgetWorld(): array
{
    config(['esports.league.nsec' => (new TestSigner)->secret]);
    openSeason();
    ScoreDemoOn::play();

    $lineup = Lineup::factory()->mode('3v3')->ready()->create();
    $rival = Lineup::factory()->mode('3v3')->ready()->create();
    $player = $lineup->seats()->where('user_id', '!=', $lineup->clan->owner_id)->firstOrFail()->user;

    ChessGame::factory()->create(['white_id' => $player->id]);
    $series = SeriesMatch::factory()->accepted()->create(['challenger_lineup_id' => $lineup->id, 'challenged_lineup_id' => $rival->id]);
    TournamentSignup::query()->create([
        'tournament_id' => openTournament(['name' => 'Halving Cup', 'starts_at' => now()->addDays(3)], rocketLeague: true)->id,
        'user_id' => $player->id, 'name' => $player->displayName(), 'members' => [$player->id],
    ]);
    ClanInvite::query()->create(['clan_id' => $rival->clan_id, 'inviter_id' => $rival->clan->owner_id, 'invitee_id' => $player->id, 'status' => InviteStatus::Pending]);

    // Drawn from a block and published, as a real running tournament is: its page links the draw and polls.
    $running = runningChess(TournamentFormat::SingleElimination, 4);
    $running->forceFill(['draw_height' => 915000, 'draw_hash' => str_repeat('ab', 32), 'published_at' => now()->subDay()])->save();
    runningScoreBoard(3);

    return ['player' => $player, 'series' => $series, 'running' => $running, 'scores' => route('scores.show', 'score-demo')];
}

/**
 * The queries of one warm GET and its HTML.
 *
 * @return array{queries: int, html: string}
 */
function budgetLoad(string $uri): array
{
    test()->get($uri)->assertOk();

    DB::flushQueryLog();
    DB::enableQueryLog();
    $html = (string) test()->get($uri)->assertOk()->getContent();
    DB::disableQueryLog();

    return ['queries' => count(DB::getQueryLog()), 'html' => $html];
}

/**
 * Budgets: queries of one warm GET, [guest, player]; null = the route is behind `auth`.
 *
 * @var array<string, array{0: int|null, 1: int}>
 */
const PAGE_BUDGETS = [
    // +4 for the player (plan "Season vs. Casual", P6): "How to play Season 1" shows the player's own state, the gate as a
    // lobby reads it (SeasonPath: trust run, own list, who lists back) and the open-ladder game played most for its last step.
    'rules' => [5, 40],
    // +1 (plan "Schach Rapid und Clan", P1): every ladder opens only once published, read in one query per request.
    // +1 (P6): the chess team matches being played now (HomeHub::liveTeamMatches()), one query whatever the count.
    'home' => [31, 73],
    // +4 for the player (plan "Season vs. Casual", P6): "How to play Season 1" shows the player's own state, the gate as a
    // lobby reads it (SeasonPath: trust run, own list, who lists back) and the open-ladder game played most for its last step.
    'play' => [3, 44],
    // +4 for the player (plan "Refactor und Design-Revamp", P6): the game's chat in the right rail (TournamentDetail.dc.html,
    // <livewire:game-channel>): the viewer's account by key, whether they played rated (ratings, lineup seats), their mutes.
    'tournaments.show' => [30, 86],
    'matches.room' => [null, 55],
    'live' => [14, 46],
    'clans.index' => [8, 43],
    // +2 (plan "Refactor und Design-Revamp", P3): how the season works moved here from home (the rules in force, the draft).
    // +4 (P7, Season.dc.html): "gerade eben" under the head (HomeBoard::ticker(), the latest moves, results and runs).
    // +4 for the player (plan "mining-page-clarity", P2): the viewer's standing in the live hero. This world has no trust
    // run, so the hero asks whether one exists and stops there; then the own opponent list, who lists them back and today's
    // blocks, one query each whatever the number of opponents. With a trust run (production) see the budget below.
    // +1 for the player (plan "Season vs. Casual", P4): "Your path to Season 1" replaced the trust and opponents chips;
    // the open-ladder game played most for the primary button (chess games, board games grouped by game) costs one more.
    // At /mining/chain since plan "Season 1 matchmaking wizard", P4: the page moved unchanged, so the budget did too.
    'mining.chain' => [23, 59],
    // The Season 1 wizard (plan "Season 1 matchmaking wizard", P4), measured 2026-12-06 with no game chosen: the guest gets
    // the login card; the player (no trust run in this world) his path strip (trust facts, own list, who lists back) and
    // the not-Trusted card. With a trust run, a game chosen and opponents to check, see WIZARD_CHECK_BUDGET below.
    // +1 for the player (P5): the Nostr invite's share button links the mining card, whose version reads the latest block.
    'mining' => [2, 37],
    'games.index' => [5, 36],
    // +8 (plan "Refactor und Design-Revamp", P7, Mempool.dc.html): "gerade eben" (latest moves, results and checked runs,
    // HomeBoard::ticker()) and the proud moments (HomeBoard::pride()) the start page shows too; the advanced statistics
    // are read only once opened.
    'matches.index' => [46, 77],
    // +2/+4 (plan "Canvas and live alignment", P4, GameScore.dc.html): the page foot every game page has, the next or
    // running leaderboard and the weekly dates (WeeklySlots::upcoming()).
    'scores.show' => [9, 42],
    // +2 (plan "Schach Rapid und Clan", P1): the published-ladder read and the player's chess rapid rating.
    // +1 (plan "Season vs. Casual", P4): "Your path to Season 1" under the ratings (the mutual opponents' names).
    // +1 (P5): "Mutual opponents" under the path reads the player's mutual list once more (online and ready per row only
    // when there is one).
    'dashboard' => [null, 70],
];

test('the hot routes stay within their total query budget, as a guest and as the active player, and load without a Livewire roundtrip', function () {
    $this->travelTo(now()->setTime(12, 0));
    $world = budgetWorld();
    $uris = [
        'rules' => route('rules'),
        'home' => route('home'),
        'play' => route('play'),
        'tournaments.show' => route('tournaments.show', $world['running']),
        'matches.room' => route('matches.room', $world['series']),
        'live' => route('live'),
        'clans.index' => route('clans.index'),
        'mining.chain' => route('mining.chain'),
        'mining' => route('mining'),
        'games.index' => route('games.index'),
        'matches.index' => route('matches.index'),
        'scores.show' => $world['scores'],
        'dashboard' => route('dashboard'),
    ];

    expect(array_keys($uris))->toBe(array_keys(PAGE_BUDGETS));

    $measured = [];
    $over = [];
    $roundtrips = [];

    foreach (['guest', 'player'] as $viewer) {
        if ($viewer === 'player') {
            $this->actingAs($world['player']);
        }

        foreach ($uris as $name => $uri) {
            $budget = PAGE_BUDGETS[$name][$viewer === 'guest' ? 0 : 1];

            if ($budget === null) {
                continue;
            }

            $load = budgetLoad($uri);
            $measured[$name][$viewer] = $load['queries'];

            if ($load['queries'] > $budget) {
                $over[] = "{$name} as {$viewer}: {$load['queries']} queries, budget {$budget}";
            }

            foreach (['__lazyLoad', 'wire:init='] as $marker) {
                if (str_contains($load['html'], $marker)) {
                    $roundtrips[] = "{$name} as {$viewer}: carries `{$marker}`, a Livewire roundtrip on load";
                }
            }
        }
    }

    if (is_string($report = getenv('QUERY_BUDGET_REPORT')) && $report !== '') {
        $rows = ['| Route | Guest | Active player |', '|---|---:|---:|'];

        foreach ($measured as $name => $counts) {
            $rows[] = "| {$name} | ".($counts['guest'] ?? 'auth').' | '.$counts['player'].' |';
        }

        file_put_contents($report, implode("\n", $rows)."\n");
    }

    expect($over)->toBe([])
        ->and($roundtrips)->toBe([]);
});

/*
| A closed rapid ladder in a live season (plan "Schach Rapid und Clan", P1
| gate 2026-10-05): the season was released before rapid joined, so its
| 32152 is missing until the board's next rule change. Every page that asks
| Ladders::isOpen('chess', 'rapid') (lobby, profile chips, navigation,
| dashboard) must cost no more than with the ladder open: a miss is
| remembered for the rest of the request (Ladders::published()).
*/
test('a closed rapid ladder costs no more queries than an open one, on every page that asks for it', function () {
    $this->travelTo(now()->setTime(12, 0));
    $world = budgetWorld();
    $this->actingAs($world['player']);
    $uris = [
        'home' => route('home'),
        'dashboard' => route('dashboard'),
        'chess.lobby' => route('chess.lobby'),
        'players.show' => route('players.show', $world['player']->npub),
        'rules' => route('rules'),
        'mining.chain' => route('mining.chain'),
    ];

    $open = array_map(fn (string $uri): int => budgetLoad($uri)['queries'], $uris);

    NostrEvent::query()->where(['kind' => Ladders::KIND, 'd' => 'chess/rapid/'.Ladders::season()])->delete();
    // A query-builder delete skips NostrEvent::booted(), so the last load's memo of published ladders (on the request the
    // test still holds; /mining reads the ladders on every render since plan "Season vs. Casual", P4) is dropped by hand.
    Ladders::forget();
    expect(Ladders::isOpen('chess', 'rapid'))->toBeFalse()->and(Ladders::isOpen('chess', 'blitz'))->toBeTrue();

    $closed = array_map(fn (string $uri): int => budgetLoad($uri)['queries'], $uris);
    $more = array_filter(array_map(fn (string $name): ?string => $closed[$name] > $open[$name] ? "{$name}: {$closed[$name]} closed, {$open[$name]} open" : null, array_keys($uris)));

    expect($more)->toBe([])
        ->and($closed['dashboard'])->toBeLessThanOrEqual(PAGE_BUDGETS['dashboard'][1])
        ->and($closed['home'])->toBeLessThanOrEqual(PAGE_BUDGETS['home'][1]);
});

/*
| /mining in production: a trust run exists, so the live hero reads the
| viewer's trust rank against it (fix round 2026-11-21, review of plan
| "mining-page-clarity"). The world of the budget above has no trust run and
| takes the short "not computed yet" branch; this one takes the long one.
*/
/**
 * /mining for the player once a trust run exists, measured 64 on 2026-11-21: the 58 of PAGE_BUDGETS plus the trust facts
 * of the viewer (AnchoredTrustFacts: account_links, fair_play_bars, false_reports, users, hyper_seats) and the rank
 * (trust_ranks), one query each whatever the season's size. 69 since plan "Season vs. Casual", P4 (measured 2026-11-24):
 * "Your path to Season 1" reads the gate as a lobby does (trust run, fair play, the profile standard, the own list and
 * who lists back), and the primary button counts the player's games per open-ladder game (chess, board), one query each.
 */
const MINING_PLAYER_WITH_TRUST_RUN_BUDGET = 69;

test('the live hero of /mining stays within its budget once a trust run exists', function () {
    $this->travelTo(now()->setTime(12, 0));
    $world = budgetWorld();
    $trust = new TestSigner;
    $anchors = NostrEvent::fromSigned(SignedEvent::fromInput($trust->sign(30000, [['d', 'esports/x/anchors'], ['alt', 'anchors']])));
    $run = TrustRun::query()->create(['season_id' => Seasons::live()?->id, 'trust_pubkey' => $trust->pubkey, 'anchor_list_nostr_event_id' => $anchors->id,
        'anchors' => 0, 'lists' => 0, 'ranked' => 1, 'published' => 1, 'computed_at' => now()]);
    $assertion = NostrEvent::fromSigned(SignedEvent::fromInput($trust->sign(30382, [['d', $world['player']->pubkey], ['p', $world['player']->pubkey], ['rank', '80'], ['alt', 'rank']])));
    TrustRank::query()->create(['pubkey' => $world['player']->pubkey, 'rank' => 80, 'raw' => 1.0, 'anchor_list_event_id' => $anchors->event_id,
        'trust_run_id' => $run->id, 'nostr_event_id' => $assertion->id, 'event_id' => $assertion->event_id]);
    $this->actingAs($world['player']);

    $load = budgetLoad(route('mining.chain'));

    expect($load['html'])->toContain('data-test="season-path-step" data-key="trust" data-done="true"')
        ->and($load['queries'])->toBeLessThanOrEqual(MINING_PLAYER_WITH_TRUST_RUN_BUDGET);
});

/*
| The wizard with a game chosen (plan "Season 1 matchmaking wizard", P4): every candidate's verdict comes from one
| RatedPairCheck::checkMany() read, so eight opponents cost the queries of two.
*/
/**
 * /mining with chess blitz chosen and mutual opponents to check, for a Trusted viewer; measured on 2026-12-06:
 * 57, and 75 once the start card links the rated chess challenge (RatedChess::challengeUrl() reads the viewer's
 * gate, fair play and ladder once, for the selected opponent only, so the count stays the same for 2 and 8).
 * 76 since P5: the Nostr invite's share button links the mining card, whose version reads the latest block.
 */
const WIZARD_CHECK_BUDGET = 76;

/**
 * The wizard's world: a live season with a trust run; `player` makes a Trusted player (rank 80, own circle), `add` puts
 * the second on the first one's opponent list.
 *
 * @return array{player: Closure(int): array{0: User, 1: TestSigner}, add: Closure(array, array): void}
 */
function wizardBudgetLeague(): array
{
    test()->travelTo(now()->setTime(12, 0));
    config(['esports.league.nsec' => (new TestSigner)->secret, 'esports.chess.rated_queue' => true, 'esports.fair_play.profile_standard.enabled' => false]);
    $season = openSeason();
    $trust = new TestSigner;
    $anchors = NostrEvent::fromSigned(SignedEvent::fromInput($trust->sign(30000, [['d', 'esports/x/anchors'], ['alt', 'anchors']])));
    $run = TrustRun::query()->create(['season_id' => $season->id, 'trust_pubkey' => $trust->pubkey, 'anchor_list_nostr_event_id' => $anchors->id,
        'anchors' => 0, 'lists' => 0, 'ranked' => 0, 'published' => 0, 'computed_at' => now()]);
    $player = function (int $n) use ($trust, $run, $anchors): array {
        $signer = new TestSigner;
        $user = User::factory()->withPubkey($signer->pubkey)->create(['name' => 'p'.$n]);
        $assertion = NostrEvent::fromSigned(SignedEvent::fromInput($trust->sign(30382, [['d', $user->pubkey], ['p', $user->pubkey], ['rank', '80'], ['alt', 'rank']])));
        TrustRank::query()->create(['pubkey' => $user->pubkey, 'rank' => 80, 'raw' => 1.0, 'anchor' => 'root-'.$n, 'anchor_share' => 100, 'anchor_list_event_id' => $anchors->event_id,
            'trust_run_id' => $run->id, 'nostr_event_id' => $assertion->id, 'event_id' => $assertion->event_id]);

        return [$user, $signer];
    };
    $opponents = app(Opponents::class);
    $add = function (array $a, array $b) use ($opponents): void {
        $opponents->add($a[0], $b[0], $a[1]->signTemplates($opponents->prepareAdd($a[0], $b[0])));
        test()->travel(1)->seconds();
    };

    return ['player' => $player, 'add' => $add];
}

test('the wizard with a game chosen stays within its budget, and eight opponents cost no more queries than two', function () {
    ['player' => $player, 'add' => $add] = wizardBudgetLeague();
    $viewer = $player(0);
    $mutual = function (int $from, int $to) use ($player, $add, $viewer): void {
        foreach (range($from, $to) as $n) {
            $opponent = $player($n);
            $add($viewer, $opponent);
            $add($opponent, $viewer);
        }
    };
    $this->actingAs($viewer[0]);
    $uri = route('mining', ['game' => 'chess', 'mode' => 'blitz']);

    $mutual(1, 2);
    $two = budgetLoad($uri);
    $mutual(3, 8);
    $eight = budgetLoad($uri);

    expect(substr_count($two['html'], 'data-test="wizard-opponent"'))->toBe(2)
        ->and(substr_count($eight['html'], 'data-test="wizard-opponent"'))->toBe(8)
        ->and($eight['queries'])->toBe($two['queries'])
        ->and($eight['queries'])->toBeLessThanOrEqual(WIZARD_CHECK_BUDGET);
});

/*
| The add / accept on a wizard card (⚡opponent-button) gets the relation the wizard already read (`mine`, `theirs`) and
| the player model: measured on 2026-12-06 it cost 3 queries a card on mount before (findOrFail and both lists).
*/
test('the wizard\'s add and accept buttons on the opponent cards cost no query per card', function () {
    ['player' => $player, 'add' => $add] = wizardBudgetLeague();
    $viewer = $player(0);
    $asking = function (int $from, int $to) use ($player, $add, $viewer): void {
        foreach (range($from, $to) as $n) {
            $add($player($n), $viewer);
        }
    };
    $this->actingAs($viewer[0]);
    $uri = route('mining', ['game' => 'chess', 'mode' => 'blitz']);

    $asking(1, 2);
    $two = budgetLoad($uri);
    $asking(3, 6);
    $six = budgetLoad($uri);

    fwrite(STDERR, 'wizard opponent-button cards: '.json_encode(['two' => $two['queries'], 'six' => $six['queries']]).PHP_EOL);

    expect(substr_count($two['html'], 'data-test="opponent" data-state="lists-you"'))->toBe(2)
        ->and(substr_count($six['html'], 'data-test="opponent" data-state="lists-you"'))->toBe(6)
        ->and($six['queries'])->toBe($two['queries']);
});

/*
|--------------------------------------------------------------------------
| Lazy loading throws outside production (performance plan P1b, P2)
|--------------------------------------------------------------------------
|
| P1 logged every relation read on a model of a collection that was not
| eager loaded; P2 fixed what the suite logged, and now the guard throws in
| local and testing. In production the guard is off, so a missed eager load costs a query there
| and never a 500.
|
*/

test('a lazy-loaded relation throws outside production', function () {
    Clan::factory()->count(2)->create();
    $clans = Clan::query()->get();

    expect(Model::preventsLazyLoading())->toBeTrue()
        ->and(fn () => $clans->first()->owner)->toThrow(LazyLoadingViolationException::class, 'Attempted to lazy load [owner] on model [App\\Models\\Clan]');
});

test('the lazy-loading guard is off in production', function () {
    $configure = new ReflectionMethod(AppServiceProvider::class, 'configureDefaults');
    app()->detectEnvironment(fn (): string => 'production');

    try {
        $configure->invoke(new AppServiceProvider(app()));

        expect(Model::preventsLazyLoading())->toBeFalse();
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
        DB::prohibitDestructiveCommands(false);
        Model::preventLazyLoading(true);
    }

    $configure->invoke(new AppServiceProvider(app()));

    expect(Model::preventsLazyLoading())->toBeTrue();
});
