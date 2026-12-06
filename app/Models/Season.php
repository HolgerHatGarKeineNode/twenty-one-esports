<?php

namespace App\Models;

use App\Support\Rating\RatingSettings;
use App\Support\SeasonChain\ConsensusParameters;
use App\Support\SeasonChain\SeasonParameters;
use App\Support\SeasonChain\Seasons;
use Carbon\CarbonImmutable;
use Database\Factories\SeasonFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A released chain season (NIP "Season Genesis"), written once at Block 0.
 * The rows of App\Support\SeasonChain\SeasonChains are the only writers.
 *
 * @property int $id
 * @property string $slug
 * @property int|null $previous_season_id the season this one continues (P38, NIP "Season transition"); null for the Pre-Season
 * @property int|null $reset_factor_milli the carry-over factor f the release applied, in thousandths; null without a previous season
 * @property string $league_pubkey
 * @property int $supply
 * @property int $subsidy
 * @property int $eras the eras of every share key (`season-chain-v2`)
 * @property int $claim_seconds
 * @property int $minimum_trust
 * @property array{weights: array<string, int>, shares: array<string, int>, daily: array<string, int>, pairlimit: array{0: int, 1: int}, subtree: int, moves: int, groups?: array<string, list<string>>, solo?: array{0: int, 1: int, 2: int}, game_moves?: array<string, int>, subtree_pairlimit?: int} $parameters the genesis; `game_moves` and `subtree_pairlimit` from NIP rev. 9.30 on (absent: one minimum for all, a same-subtree pair never mines); `groups` from P43 on (NIP rev. 9.5), `solo` [entrants, window wins, review seconds] only when a score game mines in it (NIP rev. 9.18)
 * @property array{rating: array{start: int, k: int, provisional_k: int, provisional: int, scale: int, daily_pair_limit: int|null}, tiers: array<string, int>, hashrate: array{win: int, draw: int, loss: int, team_win_bonus: int}}|null $rating_parameters frozen at Block 0 (RatingSettings), null before P35
 * @property string $genesis_message
 * @property string $digest
 * @property Carbon $genesis_at
 * @property Carbon $ends_at
 * @property int|null $genesis_event_id
 * @property int|null $release_event_id
 * @property int|null $admin_list_event_id
 * @property int|null $announcement_event_id
 * @property int|null $released_by_id
 * @property string $released_by_pubkey
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $settlement_approved_at the admin approved who gets how much (P37); the review's voids end here
 * @property int|null $settlement_approved_by_id
 * @property-read NostrEvent|null $genesisEvent
 * @property-read User|null $releasedBy
 * @property-read Season|null $previousSeason
 */
#[Fillable([
    'slug', 'previous_season_id', 'reset_factor_milli', 'league_pubkey', 'supply', 'subsidy', 'eras', 'claim_seconds', 'minimum_trust', 'parameters', 'rating_parameters',
    'genesis_message', 'digest', 'genesis_at', 'ends_at', 'genesis_event_id', 'release_event_id', 'admin_list_event_id',
    'announcement_event_id', 'released_by_id', 'released_by_pubkey',
])]
class Season extends Model
{
    /** @use HasFactory<SeasonFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::saved(function (): void {
            RatingSettings::forget();
            Seasons::forget();
        });
        static::deleted(function (): void {
            RatingSettings::forget();
            Seasons::forget();
        });
    }

    protected function casts(): array
    {
        return [
            'reset_factor_milli' => 'integer',
            'supply' => 'integer',
            'subsidy' => 'integer',
            'eras' => 'integer',
            'claim_seconds' => 'integer',
            'minimum_trust' => 'integer',
            'parameters' => 'array',
            'rating_parameters' => 'array',
            'genesis_at' => 'datetime',
            'ends_at' => 'datetime',
            'settlement_approved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<NostrEvent, $this>
     */
    public function genesisEvent(): BelongsTo
    {
        return $this->belongsTo(NostrEvent::class, 'genesis_event_id');
    }

    /**
     * @return BelongsTo<Season, $this>
     */
    public function previousSeason(): BelongsTo
    {
        return $this->belongsTo(Season::class, 'previous_season_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function releasedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by_id');
    }

    /**
     * @return HasMany<SeasonParameterChange, $this>
     */
    public function parameterChanges(): HasMany
    {
        return $this->hasMany(SeasonParameterChange::class);
    }

    /**
     * @return HasMany<SeasonAttestation, $this>
     */
    public function attestations(): HasMany
    {
        return $this->hasMany(SeasonAttestation::class);
    }

    /**
     * @return HasMany<SeasonBlockVoid, $this>
     */
    public function blockVoids(): HasMany
    {
        return $this->hasMany(SeasonBlockVoid::class);
    }

    /**
     * @return HasMany<SeasonPayout, $this>
     */
    public function payouts(): HasMany
    {
        return $this->hasMany(SeasonPayout::class);
    }

    /** Block 0 <= $at < ends. */
    public function isLiveAt(CarbonImmutable $at): bool
    {
        return $at->getTimestamp() >= $this->genesis_at->getTimestamp() && $at->getTimestamp() < $this->ends_at->getTimestamp();
    }

    /** The genesis event id (hex): what block 1 names. */
    public function genesisId(): string
    {
        return (string) $this->genesisEvent?->event_id;
    }

    /**
     * The chain parameters of the engine: the genesis and every logged change,
     * in the order they apply.
     */
    public function chainParameters(): SeasonParameters
    {
        $p = $this->parameters;

        $season = new SeasonParameters(
            $this->slug,
            CarbonImmutable::instance($this->genesis_at),
            CarbonImmutable::instance($this->ends_at),
            $this->supply,
            $this->subsidy,
            $this->eras,
            new ConsensusParameters($p['weights'], $p['shares'], $p['daily'], $p['pairlimit'][0], $p['pairlimit'][1], $p['subtree'], $p['moves'], $p['groups'] ?? [],
                ...(isset($p['solo']) ? array_map(intval(...), $p['solo']) : []),
                // NIP rev. 9.30; a genesis signed before it has neither: one minimum for every game, rule 7 never mines.
                gameMoves: array_map(intval(...), $p['game_moves'] ?? []),
                subtreePairLimit: (int) ($p['subtree_pairlimit'] ?? 0)),
            $this->claim_seconds,
        );

        foreach ($this->parameterChanges()->orderBy('effective_at')->orderBy('signed_at')->orderBy('id')->get() as $change) {
            $season->addChange($change->toChange());
        }

        return $season;
    }
}
