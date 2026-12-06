<?php

namespace App\Support\Chess;

use App\Models\User;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A chess action the server refuses: an illegal move, a move out of turn,
 * an action on a game that is already over. `reason` is a stable code the
 * client maps to its message; the exception message is for logs.
 */
final class ChessRuleViolation extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message = '')
    {
        parent::__construct($message !== '' ? $message : $reason);
    }

    /**
     * What a player who challenged or invited $opponent reads for this refusal: the one wording of the challenge page
     * (/chess/challenge) and the /mining wizard's in-place challenge.
     */
    public function challengeMessage(User $challenger, User $opponent): string
    {
        return match ($this->reason) {
            'rated_unavailable', 'rated_pair', 'rated_limit', 'not_looking' => $this->getMessage(),
            'invite_self' => __('You cannot challenge yourself.'),
            'already_playing' => __('You are in a live game. One live game at a time: finish it first.'),
            'casual_playing' => __('Finish your casual 1v1 first.'),
            'challenge_self' => __('You cannot challenge yourself.'),
            'challenge_open' => __('There is already an open challenge between the two of you.'),
            'cup_match_first' => __('Your cup match comes first.'),
            'opponent_in_cup' => $this->getMessage(),
            // A locked chess team match reserves its players the same way (plan "Schach Rapid und Clan").
            'team_match_first' => __('Your clan match comes first.'),
            'opponent_in_team_match' => $this->getMessage(),
            'challenge_limit' => __('You sent as many challenges as a day allows. Try again in :time.', [
                'time' => now()->addSeconds(DailyChallenges::availableIn($challenger, $opponent))->diffForHumans(syntax: CarbonInterface::DIFF_ABSOLUTE),
            ]),
            default => __('That did not work, please try again.'),
        };
    }
}
