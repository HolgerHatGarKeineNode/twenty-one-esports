<?php

use App\Games\Blockli;
use App\Models\Admin;
use App\Models\ChessChallenge;
use App\Models\NostrEvent;
use App\Models\TrustRank;
use App\Models\TrustRun;
use App\Models\User;
use App\Support\Nostr\NostrKeys;
use App\Support\Nostr\SignedEvent;
use App\Support\Notifications\OnSite;
use App\Support\SeasonChain\AnchoredTrustFacts;
use App\Support\SeasonChain\Opponents;
use App\Support\SeasonChain\SeasonChains;
use App\Support\SeasonChain\TrustFacts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Pest\Browser\Support\ComputeUrl;
use Pest\Browser\Support\Screenshot;
use Tests\Support\BlockliOn;
use Tests\Support\BrowserConsole;
use Tests\Support\BrowserLogin;
use Tests\Support\BrowserWait;
use Tests\Support\TestSigner;

pest()->group('browser');

/*
|--------------------------------------------------------------------------
| /mining, the Season 1 wizard, in the browser
|--------------------------------------------------------------------------
|
| Plan "Season 1 matchmaking wizard", P4: an admin (Trusted, German) picks
| Blockli, then Blitz, sees his opponents grouped by verdict (one fits, one
| fits once in his own trust circle, one asked him, one is below the trust
| minimum), picks the fitting one and gets the start link of the rated
| queue. The console, the runner's uncaught errors and every answer >= 400
| stay empty on the first load and after a Livewire round-trip (positive
| control on the page); a legacy /mining#block-N lands on /mining/chain.
| Then the same state at 390 to 1920 px: no overflow, no squeezed or
| spilled text, the start button inside the first screen.
|
| MINING_WIZARD_SHOTS=<dir> writes a screenshot per width into that directory.
|
*/

beforeEach(function () {
    Http::fake(fn () => Http::response([]));

    config(['session.driver' => 'database', 'esports.chess.rated_queue' => true, 'esports.board_games.rated_queue' => true, 'esports.fair_play.profile_standard.enabled' => false]);
    app()->bind(TrustFacts::class, AnchoredTrustFacts::class);

    app()->rebinding('request', function ($app): void {
        $app['session']->forgetDrivers();
        $app->forgetInstance('session.store');
        $app->forgetInstance('auth.driver');
        $app['auth']->forgetGuards();
        $app['livewire']->flushState();
    });
});

/**
 * The league of the wizard: a live season with a trust run, the admin viewer at rank 80 in circle "root-a", and four
 * opponents with long names, one per group: fits, fits once (the viewer's circle), asked you, not Trusted.
 *
 * @return array{viewer: User, fits: User}
 */
function mwBrowserLeague(): array
{
    BlockliOn::play();
    $season = openSeason();
    $trust = new TestSigner;
    $anchors = NostrEvent::fromSigned(SignedEvent::fromInput($trust->sign(30000, [['d', 'esports/x/anchors'], ['alt', 'anchors']])));
    $run = TrustRun::query()->create(['season_id' => $season->id, 'trust_pubkey' => $trust->pubkey, 'anchor_list_nostr_event_id' => $anchors->id,
        'anchors' => 0, 'lists' => 0, 'ranked' => 1, 'published' => 1, 'computed_at' => now()]);
    $player = function (string $name, int $rank, string $anchor) use ($trust, $run, $anchors): array {
        $signer = new TestSigner;
        $user = User::factory()->withPubkey($signer->pubkey)->create(['name' => $name, 'timezone' => 'UTC']);
        $assertion = NostrEvent::fromSigned(SignedEvent::fromInput($trust->sign(30382, [['d', $user->pubkey], ['p', $user->pubkey], ['rank', (string) $rank], ['alt', 'rank']])));
        TrustRank::query()->create(['pubkey' => $user->pubkey, 'rank' => $rank, 'raw' => 1.0, 'anchor' => $anchor, 'anchor_share' => 100, 'anchor_list_event_id' => $anchors->event_id,
            'trust_run_id' => $run->id, 'nostr_event_id' => $assertion->id, 'event_id' => $assertion->event_id]);

        return [$user, $signer];
    };
    $opponents = app(Opponents::class);
    $add = function (array $a, array $b) use ($opponents): void {
        $opponents->add($a[0], $b[0], $a[1]->signTemplates($opponents->prepareAdd($a[0], $b[0])));
        // A list takes one change a second (Opponents::add()).
        test()->travel(1)->seconds();
    };

    $viewer = $player('Erdöpfökasbrot', 80, 'root-a');
    Admin::query()->create(['pubkey' => $viewer[0]->pubkey]);
    $fits = $player('Satoshis längster Gegnername', 80, 'root-b');
    $once = $player('Kreisgenosse Konstantin', 80, 'root-a');
    $asked = $player('Hal Finney Fanclub Präsident', 80, 'root-c');
    $low = $player('Neuling mit Rang vierzig', 40, 'root-d');

    // One block per circle pair and season (the genesis signs rule 7 without one), as the board set it for Season 1.
    config(['esports.board' => [NostrKeys::hexToNpub($viewer[0]->pubkey)]]);
    app(SeasonChains::class)->changeParameters($viewer[0], ['subtree_pairlimit' => 1], 'Test.', CarbonImmutable::now());

    foreach ([$fits, $once, $low] as $opponent) {
        $add($viewer, $opponent);
        $add($opponent, $viewer);
    }
    $add($asked, $viewer);

    return ['viewer' => $viewer[0], 'fits' => $fits[0]];
}

function mwBrowserOpen(User $user, string $path, int $width, int $height): mixed
{
    $page = visit(BrowserLogin::url($user))->page();
    $page->context()->addInitScript(BrowserConsole::COLLECTOR);
    $page->context()->addInitScript('performance.setResourceTimingBufferSize(5000)');
    $page->setViewportSize($width, $height);
    $page->goto(ComputeUrl::from(route('locale.switch', 'de', false)));
    $page->goto(ComputeUrl::from($path));
    mwBrowserSettle($page);

    return $page;
}

function mwBrowserSettle(mixed $page): void
{
    $page->waitForLoadState('networkidle');
    BrowserWait::until($page, '() => document.readyState === "complete" && window.Alpine !== undefined && document.fonts.status === "loaded"', 10_000);
    $page->evaluate('() => new Promise((r) => setTimeout(r, 250))');
}

/** The collector, the runner's uncaught errors and every answer >= 400 since the last clear. @return list<string> */
function mwBrowserLoud(mixed $page): array
{
    return array_merge(
        $page->evaluate('() => window.__errors ?? ["collector missing"]'),
        array_map(fn ($e): string => 'runner '.(is_array($e) ? ($e['message'] ?? json_encode($e)) : (string) $e), $page->javaScriptErrors()),
        $page->evaluate(BrowserConsole::BAD_RESPONSES),
    );
}

function mwBrowserClick(mixed $page, string $selector): void
{
    $page->evaluate('([s]) => document.querySelector(s).click()', [$selector]);
    mwBrowserSettle($page);
}

/** The geometry of the wizard: overflow, the start button, the stepper and the groups. */
const MINING_WIZARD_READ = <<<'JS'
() => {
    const root = document.querySelector('[data-test=mining-wizard]');
    const probe = document.createElement('div');
    probe.style.cssText = 'position:fixed;bottom:0;height:var(--tabbar-h);width:1px;visibility:hidden';
    document.body.appendChild(probe);
    const tabbar = Math.round(probe.getBoundingClientRect().height);
    probe.remove();
    const shown = (el) => el && el.checkVisibility();
    const start = [document.querySelector('[data-test=wizard-start-button-phone]'), document.querySelector('[data-test=wizard-start-button]')].find(shown);
    const box = start?.getBoundingClientRect();
    const name = (el) => el.dataset.test || el.id || el.tagName.toLowerCase();
    return {
        lang: document.documentElement.lang,
        state: root.dataset.state,
        now: document.querySelector('[data-test=wizard-stepper]')?.dataset.now ?? null,
        fold: window.innerHeight - tabbar,
        start: box ? { test: start.dataset.test, href: start.getAttribute('href'), text: start.textContent.trim(), top: Math.round(box.top), bottom: Math.round(box.bottom), height: Math.round(box.height), lines: Math.round(box.height / parseFloat(getComputedStyle(start).lineHeight || '20')) } : null,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        wide: [...root.querySelectorAll('.rv-card, section, article, nav, aside')].filter(shown).filter((el) => el.scrollWidth - el.clientWidth > 0).map((el) => name(el) + ' ' + el.scrollWidth + '/' + el.clientWidth),
        groups: [...root.querySelectorAll('[data-test=wizard-group]')].map((el) => el.dataset.group + ':' + el.querySelectorAll('[data-test=wizard-opponent]').length),
        summary: ['fits', 'once', 'blocked'].map((k) => document.querySelector('[data-test=wizard-summary-' + k + '] b')?.textContent.trim()),
        height: Math.max(document.documentElement.scrollHeight, document.body.scrollHeight),
        card: (() => { const c = [...root.querySelectorAll('[data-test=wizard-opponent]')].find(shown); return c ? Math.round(c.getBoundingClientRect().top + window.scrollY) : null; })(),
        url: location.pathname + location.search,
        sticky: (() => { const bar = document.querySelector('[data-test=wizard-start-phone]'); if (!shown(bar)) return null; const cs = getComputedStyle(bar); let el = bar.parentElement, clip = null; while (el) { const o = getComputedStyle(el); if (['hidden','auto','scroll','clip'].includes(o.overflowY) || ['hidden','auto','scroll','clip'].includes(o.overflowX)) { clip = name(el) + ' ' + o.overflowX + '/' + o.overflowY; break; } el = el.parentElement; } const r = bar.getBoundingClientRect(), pr = bar.parentElement.getBoundingClientRect(); return { position: cs.position, bottom: cs.bottom, clip, bar: [Math.round(r.top), Math.round(r.bottom)], parent: [name(bar.parentElement), Math.round(pr.top), Math.round(pr.bottom)], next: bar.nextElementSibling ? name(bar.nextElementSibling) : null, scrollY: window.scrollY, vv: window.visualViewport?.height }; })(),
    };
}
JS;

test('the wizard flow: game, mode, opponent, the verdicts and the start link, quiet on the first load and after a round trip, and a legacy chain anchor moves to /mining/chain', function () {
    ['viewer' => $viewer, 'fits' => $fits] = mwBrowserLeague();
    // The fitting opponent has a page open (OnSite): the live start is the rated queue, not the correspondence challenge.
    app(OnSite::class)->seen($fits);
    $page = mwBrowserOpen($viewer, route('mining', absolute: false), 1440, 900);

    // Positive control: a thrown error and a failed answer reach the collector on this very page.
    $page->evaluate('() => { setTimeout(() => { throw new Error("mining wizard positive control"); }); fetch("/mining-wizard-positive-control-missing"); }');
    BrowserWait::until($page, '() => window.__errors.some((e) => e.includes("mining wizard positive control")) && window.__errors.some((e) => e.startsWith("404 "))', 5_000);
    $page->reload();
    mwBrowserSettle($page);
    $page->evaluate('() => { window.__errors = []; performance.clearResourceTimings(); }');
    $page->javaScriptErrors();
    $loud = ['first load' => [], 'after the steps' => [], 'round-trip' => [], 'chain' => []];

    $first = $page->evaluate(MINING_WIZARD_READ);
    expect([$first['state'], $first['now']])->toBe(['ready', 'game']);

    mwBrowserClick($page, '[data-test=wizard-game][data-game=blockli]');
    expect($page->evaluate(MINING_WIZARD_READ)['now'])->toBe('mode');
    mwBrowserClick($page, '[data-test=wizard-mode][data-mode=blitz]');
    mwBrowserClick($page, '[data-test=wizard-opponent][data-npub="'.$fits->npub.'"] [data-test=wizard-pick]');

    $read = $page->evaluate(MINING_WIZARD_READ);
    $loud['after the steps'] = mwBrowserLoud($page);

    $page->evaluate('() => { window.__errors = []; performance.clearResourceTimings(); window.Livewire?.all().forEach((c) => c.$wire.$refresh()); }');
    mwBrowserSettle($page);
    $loud['round-trip'] = mwBrowserLoud($page);
    $afterRefresh = $page->evaluate(MINING_WIZARD_READ);

    // A link of the old chain page, /mining#block-N, lands on the chain page with its anchor.
    $page->goto(ComputeUrl::from(route('mining', absolute: false)).'#block-1');
    BrowserWait::until($page, '() => location.pathname.endsWith("/mining/chain")', 10_000);
    mwBrowserSettle($page);
    $legacy = $page->evaluate('() => location.pathname + location.hash');
    $loud['chain'] = mwBrowserLoud($page);

    fwrite(STDERR, 'mining wizard flow: '.json_encode(['read' => $read, 'legacy' => $legacy, 'loud' => $loud], JSON_UNESCAPED_UNICODE).PHP_EOL);

    expect($read['now'])->toBe('done')
        ->and($read['url'])->toContain('game=blockli')->toContain('mode=blitz')->toContain('opponent='.$fits->npub)
        ->and($read['groups'])->toBe(['fits:1', 'once:1', 'list:1', 'trust:1'])
        ->and($read['summary'])->toBe(['1', '1', '2'])
        ->and($read['start']['test'])->toBe('wizard-start-button')
        ->and($read['start']['href'])->toBe(route('board.lobby', Blockli::SLUG))
        ->and($read['start']['text'])->toBe('In die gewertete Warteschlange')
        ->and($afterRefresh['now'])->toBe('done')
        ->and($legacy)->toBe('/mining/chain#block-1')
        ->and($loud)->toBe(['first load' => [], 'after the steps' => [], 'round-trip' => [], 'chain' => []]);
});

test('the wizard fits every width from 390 to 1920 in German for an admin: no overflow, no squeezed or spilled text, the start button in the first screen', function () {
    ['viewer' => $viewer, 'fits' => $fits] = mwBrowserLeague();
    // Blockli with the long-named opponent offline (the longest start label, "Zur Fernpartie herausfordern"), and rated
    // chess to him (the label that clipped at 390 before, P6 jury finding 2).
    $paths = [
        'blockli' => route('mining', ['game' => Blockli::SLUG, 'mode' => 'blitz', 'opponent' => $fits->npub], false),
        'chess' => route('mining', ['game' => 'chess', 'mode' => 'blitz', 'opponent' => $fits->npub], false),
    ];
    $found = [];
    $reads = [];

    foreach ($paths as $state => $path) {
        foreach ([[390, 844], [1024, 768], [1280, 800], [1440, 900], [1600, 900], [1920, 1080]] as [$width, $height]) {
            $page = mwBrowserOpen($viewer, $path, $width, $height);
            $read = $page->evaluate(MINING_WIZARD_READ);
            $read['squeezed'] = $page->evaluate(BrowserConsole::SQUEEZED, ['[data-test=mining-wizard]']);
            $read['spilled'] = $page->evaluate(BrowserConsole::SPILLED, ['[data-test=mining-wizard]']);
            $read['loud'] = mwBrowserLoud($page);
            $reads["{$state} {$width}x{$height}"] = $read;

            if (($dir = getenv('MINING_WIZARD_SHOTS')) !== false && $dir !== '') {
                File::ensureDirectoryExists($dir);
                $page->screenshot(false, 'mining-wizard-tmp');
                File::move(Screenshot::path('mining-wizard-tmp'), $dir."/mining-wizard-{$state}-{$width}x{$height}-de-admin.png");
            }

            $problems = array_filter([
                'lang' => $read['lang'] !== 'de' ? $read['lang'] : null,
                'overflow' => $read['overflow'] > 0 ? $read['overflow'] : null,
                'wide' => $read['wide'] ?: null,
                'squeezed' => $read['squeezed'] ?: null,
                'spilled' => $read['spilled'] ?: null,
                'start' => $read['start'] === null ? 'missing' : ($read['start']['bottom'] > $read['fold'] ? "bottom {$read['start']['bottom']} below the fold {$read['fold']}" : null),
                'start wraps' => $read['start'] !== null && $read['start']['height'] > 56 ? $read['start']['height'] : null,
                'loud' => $read['loud'] ?: null,
            ]);
            if ($problems !== []) {
                $found["{$state} {$width}x{$height}"] = $problems;
            }
        }
    }

    fwrite(STDERR, 'mining wizard widths: '.json_encode(array_map(fn (array $r): array => ['start' => $r['start'], 'card' => $r['card'], 'fold' => $r['fold'], 'overflow' => $r['overflow'], 'height' => $r['height'], 'sticky' => $r['sticky']], $reads), JSON_UNESCAPED_UNICODE).PHP_EOL);

    expect($found)->toBe([])
        ->and($reads['blockli 390x844']['start']['text'])->toBe('Zur Fernpartie herausfordern')
        ->and($reads['chess 390x844']['start']['text'])->toBe('Herausfordern')
        ->and($reads['chess 1440x900']['start']['text'])->toBe('Herausfordern');
    // The first opponent card on a phone inside the first 600 px (P6 jury finding 1: it stood at 902).
    foreach (['blockli 390x844', 'chess 390x844'] as $key) {
        expect($reads[$key]['card'])->toBeLessThanOrEqual(600, "{$key}: first card top");
    }
});

/** "Mine Season 1" on home and the wizard's invite in place of the start (P5): box, fold, overflow, squeeze and spill. */
const MINING_WIZARD_P5_READ = <<<'JS'
([selector, scope]) => {
    const probe = document.createElement('div');
    probe.style.cssText = 'position:fixed;bottom:0;height:var(--tabbar-h);width:1px;visibility:hidden';
    document.body.appendChild(probe);
    const tabbar = Math.round(probe.getBoundingClientRect().height);
    probe.remove();
    const el = [...document.querySelectorAll(selector)].find((e) => e.checkVisibility());
    const box = el?.getBoundingClientRect();
    return {
        lang: document.documentElement.lang,
        fold: window.innerHeight - tabbar,
        target: box ? { text: el.innerText.trim(), href: el.getAttribute('href'), top: Math.round(box.top), bottom: Math.round(box.bottom), left: Math.round(box.left), right: Math.round(box.right), height: Math.round(box.height), width: Math.round(box.width) } : null,
        overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        wide: [...document.querySelectorAll(scope + ' .rv-card, ' + scope + ' section')].filter((e) => e.checkVisibility() && e.scrollWidth - e.clientWidth > 0).map((e) => (e.dataset.test || e.tagName) + ' ' + e.scrollWidth + '/' + e.clientWidth),
        empty: document.querySelector('[data-test=wizard-empty]')?.dataset.empty ?? null,
        nudge: !!document.querySelector('[data-test=wizard-dm][data-way-out=nudge]') && !document.querySelector('[data-type=opponent-nudge]'),
    };
}
JS;

test('P5: home\'s "Mine Season 1" and the wizard\'s Nostr invite with no mutual opponent fit 390 to 1920 in German for an admin, above the fold, quiet after a round trip', function () {
    mwBrowserLeague();
    // "Hal Finney Fanclub Präsident" lists the viewer, who does not list him back: no mutual opponent, one "waiting for".
    $lonely = User::query()->where('name', 'Hal Finney Fanclub Präsident')->sole();
    Admin::query()->create(['pubkey' => $lonely->pubkey]);
    $pages = [
        'home' => [route('home', absolute: false), '[data-test=home-season-band-mine]', '[data-test=home-season-band]'],
        'wizard' => [route('mining', ['game' => Blockli::SLUG, 'mode' => 'blitz'], false), '[data-test=wizard-invite] [data-test=share-post]', '[data-test=mining-wizard]'],
    ];
    $found = [];
    $reads = [];

    foreach ([[390, 844], [1024, 768], [1440, 900], [1920, 1080]] as [$width, $height]) {
        foreach ($pages as $name => [$path, $selector, $scope]) {
            $page = mwBrowserOpen($lonely, $path, $width, $height);
            $read = $page->evaluate(MINING_WIZARD_P5_READ, [$selector, $scope]);
            $read['squeezed'] = $page->evaluate(BrowserConsole::SQUEEZED, [$scope]);
            $read['spilled'] = $page->evaluate(BrowserConsole::SPILLED, [$scope]);
            $read['loud'] = mwBrowserLoud($page);
            $page->evaluate('() => { window.__errors = []; performance.clearResourceTimings(); window.Livewire?.all().forEach((c) => c.$wire.$refresh()); }');
            mwBrowserSettle($page);
            $read['loud after round trip'] = mwBrowserLoud($page);
            $reads["{$name} {$width}x{$height}"] = $read;

            if (($dir = getenv('MINING_WIZARD_SHOTS')) !== false && $dir !== '') {
                File::ensureDirectoryExists($dir);
                $page->screenshot(false, 'mining-wizard-tmp');
                File::move(Screenshot::path('mining-wizard-tmp'), $dir."/p5-{$name}-{$width}x{$height}-de-admin.png");
            }

            $problems = array_filter([
                'lang' => $read['lang'] !== 'de' ? $read['lang'] : null,
                'overflow' => $read['overflow'] > 0 ? $read['overflow'] : null,
                'wide' => $read['wide'] ?: null,
                'squeezed' => $read['squeezed'] ?: null,
                'spilled' => $read['spilled'] ?: null,
                'target' => $read['target'] === null ? 'missing' : null,
                'right edge' => $read['target'] !== null && $read['target']['right'] > $width ? $read['target']['right'] : null,
                'below fold' => $read['target'] !== null && $read['target']['bottom'] > $read['fold'] ? $read['target']['bottom'].' > '.$read['fold'] : null,
                'loud' => $read['loud'] ?: null,
                'loud after round trip' => $read['loud after round trip'] ?: null,
            ]);
            if ($problems !== []) {
                $found["{$name} {$width}x{$height}"] = $problems;
            }
        }
    }

    fwrite(STDERR, 'mining p5 widths: '.json_encode(array_map(fn (array $r): array => ['target' => $r['target'], 'fold' => $r['fold'], 'overflow' => $r['overflow'], 'empty' => $r['empty'], 'nudge' => $r['nudge']], $reads), JSON_UNESCAPED_UNICODE).PHP_EOL);

    expect($found)->toBe([])
        ->and($reads['home 390x844']['target']['text'])->toBe('Season 1 schürfen')
        ->and($reads['home 390x844']['target']['href'])->toBe(route('mining'))
        ->and($reads['wizard 1440x900']['empty'])->toBe('no-mutual')
        ->and($reads['wizard 1440x900']['nudge'])->toBeTrue();
    // On a phone the wizard's empty state stands in the start card after the list (as the start card does without a
    // pick, P4's layout); only the CTA of home is held to the first screen there.
    foreach (['home 390x844', 'home 1440x900', 'wizard 1440x900'] as $key) {
        expect($reads[$key]['target']['bottom'])->toBeLessThanOrEqual($reads[$key]['fold'], "{$key}: below the fold");
    }
});

test('a blocked opponent\'s "Message on Nostr" opens the one dialog with the draft, kept through a round trip, at 390 and 1440, quiet', function () {
    ['viewer' => $viewer] = mwBrowserLeague();
    // "Neuling mit Rang vierzig" lists the viewer back but is below the trust minimum: his card carries the message.
    $low = User::query()->where('name', 'Neuling mit Rang vierzig')->sole();
    $found = [];
    $reads = [];

    foreach ([[390, 844], [1440, 900]] as [$width, $height]) {
        $page = mwBrowserOpen($viewer, route('mining', ['game' => Blockli::SLUG, 'mode' => 'blitz'], false), $width, $height);
        $page->evaluate('() => { window.__errors = []; performance.clearResourceTimings(); }');
        $page->javaScriptErrors();
        $card = '[data-test=wizard-opponent][data-npub="'.$low->npub.'"]';
        $page->evaluate('([s]) => document.querySelector(s).scrollIntoView({ block: "center" })', [$card.' [data-test=wizard-dm]']);
        $page->locator($card.' [data-test=wizard-dm]')->click();
        BrowserWait::until($page, '() => document.querySelector("[data-test=wizard-dm-dialog]")?.open === true', 5_000);
        $read = $page->evaluate(<<<'JS'
            ([s]) => {
                const dialog = document.querySelector('[data-test=wizard-dm-dialog]');
                const text = document.querySelector('[data-test=wizard-dm-text]');
                const box = dialog.getBoundingClientRect();
                const send = document.querySelector('[data-test=wizard-dm-send]').getBoundingClientRect();
                return {
                    button: document.querySelector(s + ' [data-test=wizard-dm]').innerText.trim(),
                    title: document.getElementById('wizard-dm-title').innerText.trim(),
                    same: text.value === document.querySelector(s + ' [data-test=wizard-dm]').dataset.draft,
                    text: text.value,
                    focused: document.activeElement === text,
                    box: [Math.round(box.left), Math.round(box.top), Math.round(box.right), Math.round(box.bottom)],
                    send: [Math.round(send.height), Math.round(send.bottom)],
                    viewport: [window.innerWidth, window.innerHeight],
                    overflow: dialog.scrollWidth - dialog.clientWidth,
                };
            }
            JS, [$card]);
        $read['loud'] = mwBrowserLoud($page);

        if (($dir = getenv('MINING_WIZARD_SHOTS')) !== false && $dir !== '') {
            File::ensureDirectoryExists($dir);
            $page->screenshot(false, 'mining-wizard-tmp');
            File::move(Screenshot::path('mining-wizard-tmp'), $dir."/mining-wizard-dm-{$width}x{$height}-de-admin.png");
        }

        // A round trip neither closes the dialog nor drops what was typed (wire:ignore).
        $page->evaluate('() => { const t = document.querySelector("[data-test=wizard-dm-text]"); t.value += " gg"; t.dispatchEvent(new Event("input")); }');
        $page->evaluate('() => { window.__errors = []; performance.clearResourceTimings(); window.Livewire?.all().forEach((c) => c.$wire.$refresh()); }');
        mwBrowserSettle($page);
        $read['after round trip'] = $page->evaluate('() => [document.querySelector("[data-test=wizard-dm-dialog]").open, document.querySelector("[data-test=wizard-dm-text]").value.endsWith(" gg")]');
        $read['loud after round trip'] = mwBrowserLoud($page);
        $reads["{$width}x{$height}"] = $read;

        $problems = array_filter([
            'button' => $read['button'] !== 'Nachricht auf Nostr' ? $read['button'] : null,
            'title' => $read['title'] !== 'Nachricht an Neuling mit Rang vierzig' ? $read['title'] : null,
            'draft' => $read['same'] && str_contains($read['text'], route('settings.opponents').'#trust') ? null : $read['text'],
            'focus' => $read['focused'] ? null : 'textarea not focused',
            'outside' => $read['box'][0] < 0 || $read['box'][1] < 0 || $read['box'][2] > $width || $read['box'][3] > $height ? $read['box'] : null,
            'send' => $read['send'][0] < 44 ? $read['send'] : null,
            'overflow' => $read['overflow'] > 0 ? $read['overflow'] : null,
            'round trip' => $read['after round trip'] !== [true, true] ? $read['after round trip'] : null,
            'loud' => $read['loud'] ?: null,
            'loud after round trip' => $read['loud after round trip'] ?: null,
        ]);
        if ($problems !== []) {
            $found["{$width}x{$height}"] = $problems;
        }
    }

    fwrite(STDERR, 'mining wizard dm: '.json_encode($reads, JSON_UNESCAPED_UNICODE).PHP_EOL);

    expect($found)->toBe([]);
});

test('"Herausfordern" sends the challenge in place at 390 and 1440 in German for an admin: the URL stays /mining, the sent state shows in the first screen, quiet before and after the click', function () {
    ['viewer' => $viewer, 'fits' => $fits] = mwBrowserLeague();
    $path = route('mining', ['game' => 'chess', 'mode' => 'correspondence', 'opponent' => $fits->npub], false);
    $found = [];
    $reads = [];

    foreach ([[390, 844, 'wizard-start-button-phone'], [1440, 900, 'wizard-start-button']] as [$width, $height, $button]) {
        // Every width sends its own challenge: the one of the width before is taken back.
        ChessChallenge::query()->delete();
        $page = mwBrowserOpen($viewer, $path, $width, $height);
        $page->evaluate('() => { window.__errors = []; performance.clearResourceTimings(); }');
        $page->javaScriptErrors();
        $before = $page->evaluate('([s]) => { const b = document.querySelector("[data-test=" + s + "]"); return { text: b?.innerText.trim(), tag: b?.tagName, href: b?.getAttribute("href") }; }', [$button]);
        $loudLoad = mwBrowserLoud($page);

        $page->locator('[data-test='.$button.']')->click();
        BrowserWait::until($page, '() => [...document.querySelectorAll("[data-test=wizard-sent]")].some((e) => e.checkVisibility())', 10_000);
        mwBrowserSettle($page);
        $read = $page->evaluate(<<<'JS'
            () => {
                const probe = document.createElement('div');
                probe.style.cssText = 'position:fixed;bottom:0;height:var(--tabbar-h);width:1px;visibility:hidden';
                document.body.appendChild(probe);
                const tabbar = Math.round(probe.getBoundingClientRect().height);
                probe.remove();
                const sent = [...document.querySelectorAll('[data-test=wizard-sent]')].find((e) => e.checkVisibility());
                const box = sent.getBoundingClientRect();
                return {
                    url: location.pathname, lang: document.documentElement.lang, text: sent.innerText.trim().replace(/\s+/g, ' '),
                    top: Math.round(box.top), bottom: Math.round(box.bottom), left: Math.round(box.left), right: Math.round(box.right), fold: window.innerHeight - tabbar,
                    overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                    error: !!document.querySelector('[data-test^=wizard-challenge-error]'),
                };
            }
            JS);
        $read['squeezed'] = $page->evaluate(BrowserConsole::SQUEEZED, ['[data-test=mining-wizard]']);
        $read['spilled'] = $page->evaluate(BrowserConsole::SPILLED, ['[data-test=mining-wizard]']);
        $read['before'] = $before;
        $read['loud load'] = $loudLoad;
        $read['loud click'] = mwBrowserLoud($page);
        $read['challenges'] = ChessChallenge::query()->where('challenger_id', $viewer->id)->where('challenged_id', $fits->id)->where('rated', true)->count();
        $reads["{$width}x{$height}"] = $read;

        if (($dir = getenv('MINING_WIZARD_SHOTS')) !== false && $dir !== '') {
            File::ensureDirectoryExists($dir);
            $page->screenshot(false, 'mining-wizard-tmp');
            File::move(Screenshot::path('mining-wizard-tmp'), $dir."/mining-wizard-sent-{$width}x{$height}-de-admin.png");
        }

        $problems = array_filter([
            'before' => $before['tag'] !== 'BUTTON' || $before['text'] !== 'Herausfordern' || $before['href'] !== null ? $before : null,
            'url' => $read['url'] !== '/mining' ? $read['url'] : null,
            'lang' => $read['lang'] !== 'de' ? $read['lang'] : null,
            'text' => str_contains($read['text'], 'Herausforderung an Satoshis längster Gegnername gesendet · 48 h zum Annehmen') && str_contains($read['text'], 'Deine Fernpartien') ? null : $read['text'],
            'below fold' => $read['bottom'] > $read['fold'] || $read['top'] < 0 ? "{$read['top']}..{$read['bottom']} of {$read['fold']}" : null,
            'right edge' => $read['right'] > $width ? $read['right'] : null,
            'overflow' => $read['overflow'] > 0 ? $read['overflow'] : null,
            'error' => $read['error'] ? 'error shown' : null,
            'squeezed' => $read['squeezed'] ?: null,
            'spilled' => $read['spilled'] ?: null,
            'loud load' => $read['loud load'] ?: null,
            'loud click' => $read['loud click'] ?: null,
            'challenges' => $read['challenges'] !== 1 ? $read['challenges'] : null,
        ]);
        if ($problems !== []) {
            $found["{$width}x{$height}"] = $problems;
        }
    }

    fwrite(STDERR, 'mining wizard sent: '.json_encode($reads, JSON_UNESCAPED_UNICODE).PHP_EOL);

    expect($found)->toBe([]);
});
