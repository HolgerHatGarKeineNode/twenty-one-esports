<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\Nostr\NostrKeys;
use App\Support\SeasonChain\SeasonChains;
use App\Support\SeasonChain\SeasonReleaseRefused;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * A Parameter Change (`2158`) of the live season for the two parameters of
 * NIP rev. 9.30 that the admin season page has no field for: the rule 2
 * minimum per game (`--moves=blockli=10`) and the blocks a same-subtree
 * pairing mines per season (`--subtree-pairlimit=1`). It runs the same
 * path as the page (SeasonChains::changeParameters()): only a board member
 * on the public admin list, signed with the league key, never retroactive,
 * logged in the public change log. Without `--force` it asks first, and a
 * non-interactive run without it publishes nothing.
 */
#[Signature('season:change-rules
    {admin : npub or hex pubkey of a board member on the public admin list}
    {--moves=* : the rule 2 minimum per game as game=moves (e.g. blockli=10), repeatable}
    {--subtree-pairlimit= : blocks a pair in the same trust circle mines per season (0 = never)}
    {--effective= : when the change takes effect (ISO 8601, UTC); default now, never before the latest attestation}
    {--reason= : why, shown in the public change log}
    {--force : publish without asking}')]
#[Description('Sign a parameter change of the live season for per-game minimum moves and the trust-circle pairing limit')]
class SeasonChangeRulesCommand extends Command
{
    public function handle(SeasonChains $chains): int
    {
        $given = $this->argument('admin');
        $pubkey = is_string($given) ? NostrKeys::toHex($given) : null;
        $admin = $pubkey === null ? null : User::query()->where('pubkey', $pubkey)->first();

        if ($admin === null) {
            $this->error('No account with this pubkey.');

            return self::FAILURE;
        }

        $changes = [];

        foreach ((array) $this->option('moves') as $row) {
            if (! is_string($row) || preg_match('/^([a-z0-9-]+)=(\d{1,4})$/', $row, $match) !== 1) {
                $this->error('--moves takes game=moves, not '.json_encode($row).'.');

                return self::FAILURE;
            }

            $changes['game_moves'][$match[1]] = (int) $match[2];
        }

        $limit = $this->option('subtree-pairlimit');

        if ($limit !== null) {
            if (! is_string($limit) || preg_match('/^\d{1,4}$/', $limit) !== 1) {
                $this->error('--subtree-pairlimit takes a whole number.');

                return self::FAILURE;
            }

            $changes['subtree_pairlimit'] = (int) $limit;
        }

        try {
            $at = $this->option('effective');
            $effective = is_string($at) ? CarbonImmutable::parse($at, 'UTC') : CarbonImmutable::now();
        } catch (Throwable) {
            $this->error('--effective is not a time.');

            return self::FAILURE;
        }

        $reason = is_string($this->option('reason')) ? $this->option('reason') : '';

        $this->line('Change: '.json_encode($changes, JSON_UNESCAPED_SLASHES));
        $this->line('Effective: '.$effective->utc()->toIso8601ZuluString().' (now, if that lies earlier)');
        $this->line('By: '.$admin->displayName());

        if (! $this->option('force') && ! $this->confirm('Sign and publish this parameter change?')) {
            $this->warn('Nothing published.');

            return self::FAILURE;
        }

        try {
            $change = $chains->changeParameters($admin, $changes, $reason, $effective);
        } catch (SeasonReleaseRefused $refused) {
            $this->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->info('Published '.$change->nostrEvent?->event_id.', effective '.CarbonImmutable::instance($change->effective_at)->utc()->toIso8601ZuluString().'.');

        return self::SUCCESS;
    }
}
