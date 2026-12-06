<?php

namespace App\Support\SeasonChain;

use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * What RatedPairCheck answers for one opponent: whether a win against them
 * would mine now (`fits`), would mine but only once more this season
 * because the two share a trust circle (`fits-once`, consensus rule 7 of
 * NIP rev. 9.30), or would not (`blocked`), with the first failing reason
 * code in consensus order and, per rule, `ok`, `bad` or `info` and the
 * facts a view names.
 *
 * Checked now with the facts as they are now: the gate pins the facts at
 * the accept, and the attestation reads the parameters at its own time, so
 * a later attestation can differ.
 *
 * @phpstan-type RuleCheck array{status: 'ok'|'bad'|'info', reason: ?string, subject: ?string, facts: array<string, mixed>}
 */
final readonly class RatedPairVerdict
{
    public const string FITS = 'fits';

    public const string FITS_ONCE = 'fits-once';

    public const string BLOCKED = 'blocked';

    /**
     * @param  self::FITS|self::FITS_ONCE|self::BLOCKED  $status
     * @param  ?string  $reason  the first failing reason code in consensus order (ConsensusRule::cases()); null unless blocked
     * @param  ?int  $rule  the rule of that reason
     * @param  array<int, RuleCheck>  $rules  rule number => its check, in consensus order (0, 1, 2, 3, 4, 5, 7, 8, 9)
     */
    public function __construct(
        public User $opponent,
        public string $game,
        public string $mode,
        public string $status,
        public ?string $reason,
        public ?int $rule,
        public array $rules,
        public CarbonImmutable $checkedAt,
    ) {}

    public function mines(): bool
    {
        return $this->status !== self::BLOCKED;
    }

    /**
     * @return RuleCheck|null
     */
    public function check(ConsensusRule $rule): ?array
    {
        return $this->rules[$rule->value] ?? null;
    }
}
