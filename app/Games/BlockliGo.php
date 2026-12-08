<?php

namespace App\Games;

use App\Support\Board\BlockliGoRules;
use App\Support\Board\BoardRules;

/**
 * Blockli Go, blocks and territory on 7 x 7 (DerCaddy, 2026-12-07: "Blockli
 * Go soll es heißen. Von der Systematik kannst du dich an Blockli und Go
 * orientieren, sprich ebenfalls Rapid und Blitz"): move a pawn, set a block
 * beside it, and close off more squares than the other side, optionally with
 * one block breaker a side (chosen on the challenge, or drawn). Played on the
 * board game core; the rules are {@see BlockliGoRules}. Registered through
 * `config('esports.board_games.games.blockli-go')`, off until
 * ESPORTS_BOARD_GAME_BLOCKLI_GO switches it on.
 *
 * Blitz 5+3, rapid 10+5 and one move a day, as Blockli and Go 9×9, each its
 * own rating pool and ladder. Rapid also plays clan team matches over 2 or 3
 * boards, exactly as Blockli and Go rapid: a lineup is
 * `<clan>/blockli-go/rapid`, its boards are rated solo games on the rapid
 * ladder, a team match reports one result per board.
 */
final class BlockliGo extends BoardGame
{
    public const SLUG = 'blockli-go';

    public const RESULTS = ['1-0', '0-1', '1/2-1/2'];

    public function rules(): BoardRules
    {
        return new BlockliGoRules;
    }

    public function slug(): string
    {
        return self::SLUG;
    }

    public function name(): string
    {
        return 'Blockli Go';
    }

    public function modes(): array
    {
        return [
            // As Blockli's and Go 9×9's, in chess's order: each its own rating pool and ladder (blockli-go/blitz, blockli-go/rapid).
            'blitz' => new GameMode('blitz', 'Blitz 5+3', 1, [], [], 'player', true, '300+3'),
            // Rapid also plays clan team matches over 2 or 3 boards, as chess, Blockli and Go rapid.
            'rapid' => new GameMode('rapid', 'Rapid 10+5', 1, [], [2, 3], 'player', true, '600+5'),
            // Correspondence: one move per day; every move but at most two breaks sets a block, so every game ends.
            'correspondence' => new GameMode('correspondence', 'Correspondence', 1, [], [], 'player', true, '1/86400'),
        ];
    }

    public function resultSchema(GameMode $mode): array
    {
        // As Blockli: a team match reports one result per board, in the mode that has boards.
        if ($mode->boards === []) {
            return ['result' => 'one of '.implode(', ', self::RESULTS)];
        }

        return [
            'format' => 'solo | team',
            'result' => 'solo: one of '.implode(', ', self::RESULTS),
            'boards' => 'team: list of results, board 1 first, '.implode(' or ', $mode->boards).' boards',
        ];
    }

    public function validateResult(GameMode $mode, array $result): array
    {
        if ($mode->boards === []) {
            return in_array($result['result'] ?? null, self::RESULTS, true) ? [] : ['result'];
        }

        return match ($result['format'] ?? null) {
            'solo' => in_array($result['result'] ?? null, self::RESULTS, true) ? [] : ['result'],
            'team' => $this->validateTeamMatch($mode, $result['boards'] ?? null),
            default => ['format'],
        };
    }

    /**
     * @return list<string>
     */
    private function validateTeamMatch(GameMode $mode, mixed $boards): array
    {
        if (! is_array($boards) || ! array_is_list($boards) || ! $mode->allowsBoards(count($boards))) {
            return ['boards_not_allowed'];
        }

        $errors = [];

        foreach ($boards as $index => $board) {
            if (! in_array($board, self::RESULTS, true)) {
                $errors[] = 'board_'.($index + 1).'_result';
            }
        }

        return $errors;
    }

    /**
     * White places the first pawn and moves first: a tournament pairing plays
     * twice with the colours swapped, and at 1:1 a third game with drawn
     * colours decides, as Blockli.
     */
    public function playsTwoLegs(): bool
    {
        return true;
    }

    public function assets(): GameAssets
    {
        return new GameAssets('blockli-go', 'var(--color-edge)', 'var(--color-line)', 'Blockli Go', new GameCover('blockli-go'), $this->credit(), $this->creditUrl());
    }
}
