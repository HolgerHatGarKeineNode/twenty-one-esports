<?php

namespace App\Support\Board;

use App\Models\User;
use App\Support\SeasonChain\RatedTrustGate;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A board game action the server refuses: an illegal move, a move out of
 * turn or out of sync, an action on a game that is already over. `reason` is
 * a stable code the page maps to its message; the exception message is for
 * logs. The board game twin of App\Support\Chess\ChessRuleViolation, kept
 * apart so chess stays untouched (plan "Mühle und Dame").
 */
final class BoardRuleViolation extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }

    /**
     * What a player reads for this refusal of a correspondence challenge (send, accept, decline): the one wording of the
     * correspondence page (/games/{board}/correspondence) and the /mining wizard's in-place challenge. $opponent is
     * the player challenged, null where the page has none picked (the daily limit then names no time).
     */
    public function challengeMessage(User $challenger, ?User $opponent): string
    {
        return match ($this->reason) {
            'challenge_self' => __('You cannot challenge yourself.'),
            'challenge_open' => __('There is already an open challenge between the two of you.'),
            'cup_match_first' => __('Your cup match comes first.'),
            'opponent_in_cup' => $this->getMessage(),
            // A locked chess team match reserves its players the same way (plan "Schach Rapid und Clan").
            'team_match_first' => __('Your clan match comes first.'),
            'opponent_in_team_match' => $this->getMessage(),
            'challenge_closed' => __('That challenge is no longer open.'),
            'challenge_limit' => __('You sent as many challenges as a day allows. Try again in :time.', [
                'time' => $opponent === null ? '' : now()->addSeconds(BoardChallenges::availableIn($challenger, $opponent))->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE),
            ]),
            'rated_unavailable' => str_contains($this->getMessage(), ' ') ? $this->getMessage() : __('Rated play is not open for this game right now.'),
            'rated_pair' => RatedTrustGate::message($this->getMessage()),
            default => __('That did not work, please try again.'),
        };
    }
}
