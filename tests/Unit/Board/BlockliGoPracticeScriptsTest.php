<?php

use App\Support\Board\BlockliGoPractice;
use App\Support\Board\BlockliGoRules;
use Illuminate\Process\Factory;

/*
 * Blockli Go practice plays its bots and words its tips in the browser, on its own engine (resources/js/blockli-go),
 * while the server judges every move by BlockliGoRules. So the engine has to know the server's rules exactly: the
 * second case holds both to the same legal moves, the same count, the same position after a move and the same end of
 * the game in a thousand positions of random games, with and without the block breaker. The third plays the last
 * lesson out: White wins it against the Hodler by looking one move further than he does. The cases of the scripts
 * themselves are tests/js/blockli-go/*.test.mjs under node:test, 16 of them: 6 for the engine, 5 for the bots, 5 for the
 * tips.
 */
test('the blockli go practice engine, bots and tips keep their cases', function () {
    nodeTest('tests/js/blockli-go/*.test.mjs', 16, 240);
});

test('the engine of the blockli go practice knows the server\'s rules: the same legal moves, count and next position in a thousand positions', function () {
    mt_srand(21);
    $rules = new BlockliGoRules;
    $cases = [];

    while (count($cases) < 1000) {
        $position = $rules->startIn(count($cases) % 2 === 0 ? 'plain' : 'breaker');

        while (count($cases) < 1000 && $rules->outcome($position, []) === null) {
            $legal = $rules->legalMoves($position);
            // Now and then a break, while one is left, so the block breaker is in there.
            $breaks = array_values(array_filter($legal, fn (string $move): bool => str_contains($move, 'x')));
            $move = $breaks !== [] && mt_rand(0, 9) === 0 ? $breaks[mt_rand(0, count($breaks) - 1)] : $legal[mt_rand(0, count($legal) - 1)];

            if (mt_rand(0, 3) === 0) {
                sort($legal, SORT_STRING);
                $after = $rules->apply($position, $move);
                $cases[] = [
                    'text' => $rules->serialize($position),
                    'move' => $move,
                    'legal' => $legal,
                    'score' => $rules->score($position),
                    'next' => $rules->serialize($after),
                    'outcome' => $rules->outcome($after, []),
                ];
            }

            $position = $rules->apply($position, $move);
        }
    }

    $script = 'import("./resources/js/blockli-go/engine.js").then((e) => { let input = ""; process.stdin.on("data", (chunk) => (input += chunk));'
        .' process.stdin.on("end", () => console.log(JSON.stringify(JSON.parse(input).map((c) => { const s = e.fromText(c.text); const legal = e.legalTexts(s).sort();'
        .' const squares = e.score(s).squares; const next = e.apply(s, e.moveOf(s, c.move));'
        .' return { text: e.toText(s), legal, score: { w: squares[0], b: squares[1] }, next: e.toText(next), outcome: e.outcome(next) }; })))); })';
    $run = (new Factory)->path(dirname(__DIR__, 3))->timeout(120)->input((string) json_encode($cases))->run(['node', '-e', $script]);

    expect($run->successful())->toBeTrue($run->errorOutput());

    $engine = json_decode($run->output(), true);
    $server = array_map(fn (array $case): array => ['text' => $case['text'], 'legal' => $case['legal'], 'score' => $case['score'], 'next' => $case['next'], 'outcome' => $case['outcome']], $cases);

    expect($engine)->toHaveCount(1000)
        ->and(array_keys(array_filter($engine, fn (array $answer, int $i): bool => $answer != $server[$i], ARRAY_FILTER_USE_BOTH)))->toBe([])
        // Every end is in there, setting up and breaks too.
        ->and(array_count_values(array_map(fn (array $case): string => $case['outcome']['reason'] ?? 'running', $cases)))->toHaveKeys(['territory', 'running'])
        ->and(count(array_filter($cases, fn (array $case): bool => preg_match('/^[a-g][1-7]$/', $case['move']) === 1)))->toBeGreaterThan(20)
        ->and(count(array_filter($cases, fn (array $case): bool => str_contains($case['move'], 'x'))))->toBeGreaterThan(5);
});

test('the last lesson can be won against the Hodler, and is no walkover', function () {
    $lesson = collect(BlockliGoPractice::LESSONS)->firstWhere('id', 'game');

    // Twenty games each: the Miner (who looks at the answer too) as White, and the Hodler himself as White.
    $script = 'Promise.all([import("./resources/js/blockli-go/engine.js"), import("./resources/js/blockli-go/bots.js")]).then(([e, b]) => {'
        .' const play = (white, seed) => { const random = e.rng(seed); let text = process.argv[1];'
        .' while (!e.outcome(e.fromText(text))) { const s = e.fromText(text); text = e.toText(e.apply(s, e.moveOf(s, b.botMove(s.turn ? "hodler" : white, text, { random })))); }'
        .' return e.outcome(e.fromText(text)).result; };'
        .' const wins = (white) => Array.from({ length: 20 }, (_, i) => play(white, 100 + i)).filter((r) => r === "1-0").length;'
        .' console.log(JSON.stringify({ miner: wins("miner"), hodler: wins("hodler") })); })';
    $run = (new Factory)->path(dirname(__DIR__, 3))->timeout(120)->run(['node', '-e', $script, $lesson['position']]);

    expect($run->successful())->toBeTrue($run->errorOutput());
    $wins = json_decode($run->output(), true);

    expect($wins['miner'])->toBeGreaterThanOrEqual(18)
        ->and($wins['hodler'])->toBeLessThanOrEqual(16)->toBeGreaterThanOrEqual(4);
});
