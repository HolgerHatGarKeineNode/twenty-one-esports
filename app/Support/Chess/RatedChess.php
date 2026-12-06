<?php

namespace App\Support\Chess;

use App\Models\ClanMember;
use App\Models\User;
use App\Support\FairPlay\FairPlay;
use App\Support\GameNames;
use App\Support\SeasonChain\ChainOverview;
use App\Support\SeasonChain\GatePin;
use App\Support\SeasonChain\RatedTrustGate;
use App\Support\SeasonChain\Seasons;
use App\Support\Series\Ladders;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Rated chess through the same trust gate and season chain as a rated
 * series (P7d). A rated blitz game is a league pairing (the queue): the
 * pairing is its accept, so the gate is checked and pinned then
 * ({@see GatePin}), with each player's clan.
 *
 * Open only while the season is live (a chess ladder is open) and trust
 * ranks exist; casual play is untouched. The queue pairs two rated players
 * only if both are Trusted AND list each other: the NIP lets league
 * pairings skip the mutual listing, but the plan's decision ("Gewertete
 * Partien nur bei gegenseitigem Folgen") and consensus rule 1 (no block
 * without it) ask for it, and a queue pairing can be steered by two players
 * who join at the same moment.
 */
final class RatedChess
{
    public function __construct(private RatedTrustGate $gate) {}

    /**
     * Why this player cannot search a rated game in this mode now, or null.
     */
    public function refusal(User $user, string $mode): ?string
    {
        return $this->reason($user, $mode)['message'] ?? null;
    }

    /**
     * The refusal with its class, so a view can name the kind of reason in
     * a word: `season` (no season live), `later` (a running season without
     * this mode yet), `closed` (rated chess off, or trust ranks not computed
     * yet), `barred` (fair play), `standard` (below the profile standard, no
     * bar: the player can fix it), `held` (an impersonation check waits for
     * an admin; no reason given) or `trust` (below the trust minimum). Null
     * while rated chess is open for this player in this mode.
     *
     * @return array{kind: 'season'|'later'|'closed'|'barred'|'standard'|'held'|'trust', message: string}|null
     */
    public function reason(User $user, string $mode): ?array
    {
        if (! Ladders::isOpen('chess', $mode)) {
            // A season live since before this mode joined (chess rapid, NIP rev. 9.22): its ladder opens with the board's next rule change.
            return Seasons::live() !== null
                ? ['kind' => 'later', 'message' => __('Rated :game starts when the board adds it to the running season.', ['game' => GameNames::full('chess', $mode)])]
                : ['kind' => 'season', 'message' => Seasons::restMessage($user)];
        }

        if (! self::offered()) {
            return ['kind' => 'closed', 'message' => __('Rated chess is not open yet. Rapid and blitz games are casual for now.')];
        }

        if (! $this->gate->isAvailable()) {
            return ['kind' => 'closed', 'message' => RatedTrustGate::message(RatedTrustGate::NOT_COMPUTED)];
        }

        // Fair play (P41): a linked second account or a lock after false reports; the message says until when.
        if (($barred = FairPlay::message($user->pubkey, $user)) !== null) {
            $kind = FairPlay::barred([$user->pubkey])[$user->pubkey]['kind'] ?? null;

            return ['kind' => in_array($kind, ['standard', 'held'], true) ? $kind : 'barred', 'message' => $barred];
        }

        if (! $this->gate->pin([$user->pubkey], [$user->pubkey, $user->pubkey])->isEligible($user->pubkey)) {
            return ['kind' => 'trust', 'message' => __('Rated chess needs a Trusted account (trust rank :minimum or more). It rises when members or Trusted players list you as an opponent.', ['minimum' => RatedTrustGate::minimum()])];
        }

        return null;
    }

    /**
     * What a rated win mines right now per mode (sats per winner), daily
     * chess included since the rated challenge reaches it, for the lobby's
     * chip and the /mining wizard: the reward in the era chess itself stands in (it
     * halves by what chess mined, whatever the other games did), the same
     * figure /mining shows (ChainOverview::live()). Empty without a live
     * season or while chess does not mine. Cached for a minute, scalars
     * only (the cache unserializes no objects).
     *
     * @return array<string, int>
     */
    public static function rewardsNow(): array
    {
        $season = Seasons::live();

        if ($season === null || ! self::offered()) {
            return [];
        }

        $read = function () use ($season): array {
            $now = app(ChainOverview::class)->live($season)['rewards_now'];
            $rewards = [];

            foreach (ChessModes::all() as $mode) {
                if (Ladders::isOpen('chess', $mode) && ($sats = (int) ($now['chess/'.$mode] ?? 0)) > 0) {
                    $rewards[$mode] = $sats;
                }
            }

            return $rewards;
        };

        try {
            /** @var array<string, int> $rewards */
            $rewards = Cache::remember('chess:rewards-now:v2:'.$season->id, 60, $read);
        } catch (Throwable $e) {
            report($e);
            $rewards = $read();
        }

        return $rewards;
    }

    /**
     * Whether rated blitz is offered at all (`esports.chess.rated_queue`):
     * off until the lobby has a Rated choice. While off no chess win can
     * mine, and the mining views say so instead of showing chess rewards as
     * achievable (ChainOverview::mines()).
     */
    public static function offered(): bool
    {
        return (bool) config('esports.chess.rated_queue');
    }

    /**
     * The gate of a rated pairing, pinned with the game; null when the two
     * cannot play rated against each other now.
     */
    public function pin(User $white, User $black): ?GatePin
    {
        if (! self::offered() || ! $this->gate->isAvailable()) {
            return null;
        }

        $pin = $this->gate->pin([$white->pubkey, $black->pubkey], [$white->pubkey, $black->pubkey]);

        return $pin->refusal() === null ? $pin : null;
    }

    /**
     * Why the challenger cannot ask this player for a rated game in this
     * mode now, or null (plan "mining wizard", P4): a rated live invite or
     * daily challenge to one opponent asks what the rated queue asks. The
     * challenger's own refusal (`rated_unavailable`, the sentence of
     * reason(), with its `kind`), the pair's (`rated_pair`, with the
     * RatedTrustGate `code`; NOT_CONNECTED is the "list each other" case), or the daily
     * pairing limit (`rated_limit`, esports.chess.pairing_limit_per_day).
     * Asked when the challenge is sent and again at the accept, which pins
     * the gate: nothing the challenge carries replaces the check then.
     *
     * @return array{reason: 'rated_unavailable'|'rated_pair'|'rated_limit', message: string, kind?: string, code?: string}|null
     */
    public function challengeRefusal(User $challenger, User $challenged, string $mode): ?array
    {
        $own = $this->reason($challenger, $mode);

        if ($own !== null) {
            return ['reason' => 'rated_unavailable', 'message' => $own['message'], 'kind' => $own['kind']];
        }

        $pair = $this->gate->refusal([$challenger->pubkey, $challenged->pubkey], [$challenger->pubkey, $challenged->pubkey]);

        if ($pair !== null) {
            return ['reason' => 'rated_pair', 'message' => self::pairMessage($pair, $challenger, $challenged), 'code' => $pair];
        }

        if (ChessQueue::pairingLimitReached($challenger, $challenged, true)) {
            return ['reason' => 'rated_limit', 'message' => __('You two played as many rated chess games today as a day allows. Again tomorrow.')];
        }

        return null;
    }

    /**
     * A pair refusal of the trust gate in the words of a chess game between
     * two players (RatedTrustGate::message() speaks of captains).
     */
    public static function pairMessage(string $code, User $one, User $other): string
    {
        return match ($code) {
            RatedTrustGate::NOT_CONNECTED => __('Rated chess needs both players to list each other as opponents.'),
            RatedTrustGate::NOT_TRUSTED => __('Rated chess needs both players to be Trusted (trust rank :minimum or more).', ['minimum' => RatedTrustGate::minimum()]),
            default => RatedTrustGate::message($code, [$one->pubkey, $other->pubkey]),
        };
    }

    /**
     * Where the viewer challenges this opponent to rated chess in this mode
     * (blitz, rapid or correspondence): the challenge page with the opponent
     * and rated picked. Null without a logged-in viewer, against oneself, for
     * an unknown mode, or while rated chess in this mode is not open for the
     * viewer (reason()); the pair itself is checked on the page.
     */
    public static function challengeUrl(User $opponent, string $mode): ?string
    {
        $viewer = auth()->user();

        if (! $viewer instanceof User || $viewer->is($opponent) || ! in_array($mode, ChessModes::all(), true)) {
            return null;
        }

        if (app(self::class)->reason($viewer, $mode) !== null) {
            return null;
        }

        return route('chess.challenge', ['to' => $opponent->npub, 'mode' => $mode, 'rated' => 1]);
    }

    /**
     * Each player's clan at the pairing (pubkey => clan address), for
     * consensus rule 3 and the 2154 `clan` rows.
     *
     * @return array<string, string>
     */
    public static function clans(User $white, User $black): array
    {
        return self::clansOf([$white, $black]);
    }

    /**
     * The same reading for any number of players, in one read (the pair
     * check before a match lists dozens of opponents, RatedPairCheck): a
     * player without a clan has no entry.
     *
     * @param  iterable<User>  $players
     * @return array<string, string>
     */
    public static function clansOf(iterable $players): array
    {
        $ids = [];

        foreach ($players as $player) {
            $ids[] = $player->id;
        }

        $clans = [];

        foreach (ClanMember::query()->with(['clan', 'user'])->whereIn('user_id', $ids)->get() as $member) {
            $clans[$member->user->pubkey] = $member->clan->address();
        }

        return $clans;
    }
}
