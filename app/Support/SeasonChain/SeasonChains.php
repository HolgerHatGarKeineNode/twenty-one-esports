<?php

namespace App\Support\SeasonChain;

use App\Enums\BoardEndReason;
use App\Enums\BoardGameStatus;
use App\Enums\ChessEndReason;
use App\Enums\ChessGameStatus;
use App\Enums\HyperMatchStatus;
use App\Enums\SeriesResolution;
use App\Enums\TournamentFormat;
use App\Enums\TournamentStatus;
use App\Games\BoardGame as BoardGameDefinition;
use App\Games\GameRegistry;
use App\Models\BoardGame;
use App\Models\ChessGame;
use App\Models\Clan;
use App\Models\ClanDeparture;
use App\Models\ClanMember;
use App\Models\HyperMatch;
use App\Models\NostrEvent;
use App\Models\RatingChange;
use App\Models\ScoreRun;
use App\Models\Season;
use App\Models\SeasonAttestation;
use App\Models\SeasonParameterChange;
use App\Models\SeriesMatch;
use App\Models\SeriesMatchBoard;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Support\Board;
use App\Support\Hyper\HyperMining;
use App\Support\Hyper\HyperPublisher;
use App\Support\Hyper\HyperSeason;
use App\Support\Rating\RatingService;
use App\Support\Scores\ScoreLeaderboards;
use App\Support\Scores\ScoreRuns;
use App\Support\Scores\ScoreStanding;
use App\Support\Scores\ScoreWindow;
use App\Support\Series\Ladders;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The season chain of the app (P7c): every rated result inside a live chain
 * season becomes a League Attestation (`2154`), signed by the league key, in
 * attestation order. A result with a winner is a block candidate; the
 * consensus rules of `season-chain-v2` (ConsensusRules) decide, with the
 * parameters in force at its attestation, whether it mines. A block carries
 * `["block", "<height>", "<previous block id>"]`, a win that does not mine
 * `["block", "", "<tip id>"]` and the rule that rejected it is stored.
 *
 * The chain is rebuilt from season_attestations for every attestation (a
 * replay through BlockChain, as a reader of the relays would do it), under a
 * lock on the season row, so two results cannot race for the same height.
 * Called inside the transaction that writes the result and its rating
 * change, so result, rating and block commit together or not at all.
 */
final class SeasonChains
{
    /** The parameters a Parameter Change (`2158`) may name (NIP "Parameter changes", rev. 9.30). */
    public const CHANGEABLE = ['weights', 'daily', 'pairlimit', 'subtree', 'moves', 'game_moves', 'subtree_pairlimit'];

    public const ATTESTATION = 2154;

    public const GENESIS = 2156;

    public const PARAMETER_CHANGE = 2158;

    /** How long a readout stays cached; its key changes with every state it depends on anyway. */
    public const READOUT_TTL_HOURS = 24;

    /** Block times in the readout cache: UTC to the microsecond, so a forecast reads the same instant. */
    private const READOUT_TIME = 'Y-m-d H:i:s.u';

    /**
     * What the read pages show of a season's chain (home, /mining,
     * AdminSeason), from one replay, cached (performance plan P2, S3: every
     * visit replayed every attestation, /mining also loaded every block).
     *
     * The key is everything the replay reads: the newest attestation, the
     * newest parameter change (changeParameters() writes one without an
     * attestation) and the season row itself (its parameters, supply,
     * schedule and minimum trust). Attestations and parameter changes are
     * only ever added, never edited, so a new row is a new key. Plain arrays
     * only: the cache unserializes no objects (`cache.serializable_classes`).
     *
     * @return array{mined: int, mined_by_game_and_era: array<string, array<int, int>>, blocks: list<array{at: CarbonImmutable, reward: int, weight_key: string, game: string, winners: int}>, stored: array{times: list<int>, miner_count: int, miners: array<string, array{blocks: int, sats: int}>}}
     */
    public function readout(Season $season): array
    {
        $newest = DB::query()->selectRaw('(select max(id) from season_attestations where season_id = ?) as attestation, (select max(id) from season_parameter_changes where season_id = ?) as parameters', [$season->id, $season->id])->first();
        $key = 'season-chain:'.$season->id.':'.(int) ($newest->attestation ?? 0).':'.(int) ($newest->parameters ?? 0).':'.md5((string) json_encode($season->getAttributes()));

        /** @var array{mined: int, mined_by_game_and_era: array<string, array<int, int>>, blocks: list<array{at: string, reward: int, weight_key: string, game: string, winners: int}>, stored: array{times: list<int>, miner_count: int, miners: array<string, array{blocks: int, sats: int}>}} $cached */
        $cached = Cache::remember($key, now()->addHours(self::READOUT_TTL_HOURS), function () use ($season): array {
            $chain = $this->chain($season);
            $miners = [];
            $times = [];

            // The stored blocks (their heights as written), newest first as /mining listed them: their times (the
            // block count, the blocks of a day) and the top miners (ties keep this order).
            foreach ($season->attestations()->whereNotNull('height')->orderByDesc('height')->select(['attested_at', 'candidate', 'reward_per_player'])->toBase()->cursor() as $row) {
                $times[] = CarbonImmutable::parse((string) $row->attested_at, 'UTC')->getTimestamp();

                foreach ((array) (json_decode((string) $row->candidate, true)['winners'] ?? []) as $pubkey) {
                    $miners[(string) $pubkey] ??= ['blocks' => 0, 'sats' => 0];
                    $miners[(string) $pubkey]['blocks']++;
                    $miners[(string) $pubkey]['sats'] += (int) $row->reward_per_player;
                }
            }

            return [
                'mined' => $chain->mined(),
                'mined_by_game_and_era' => $chain->minedByGameAndEra(),
                'blocks' => array_map(fn (array $block): array => [...$block, 'at' => $block['at']->utc()->format(self::READOUT_TIME)], $chain->blockRows()),
                'stored' => ['times' => $times, 'miner_count' => count($miners), 'miners' => $miners],
            ];
        });

        return [...$cached, 'blocks' => array_map(fn (array $block): array => [...$block, 'at' => CarbonImmutable::parse($block['at'], 'UTC')], $cached['blocks'])];
    }

    /** The chain of a season, replayed from its stored attestations. */
    public function chain(Season $season): BlockChain
    {
        $chain = new BlockChain($season->chainParameters(), new ConsensusRules($season->minimum_trust));

        foreach ($season->attestations()->whereNotNull('candidate')->orderBy('id')->cursor() as $row) {
            $candidate = $row->toCandidate();

            if ($candidate !== null) {
                $chain->attest($candidate);
            }
        }

        return $chain;
    }

    /**
     * Attest a finished rated series. Null for a casual series, a series
     * without a result, or outside a live season (no ladder is open then,
     * and nothing belongs to a chain).
     */
    public function attestSeries(SeriesMatch $match): ?SeasonAttestation
    {
        if (! $match->rated || ! $match->status->hasResult() || $match->resolution === null) {
            return null;
        }

        $live = Seasons::live();
        $ladder = Ladders::address($match->game, $match->mode);

        // A series belongs to the ladder its challenge named (a tournament's frozen ladder), and
        // only while that ladder is open: never attested on a later season's ladder (NIP "Rest").
        if ($live === null || $ladder === null || $match->ladder_address !== $ladder) {
            return null;
        }

        // One writer at a time per season: heights and links follow the lock order.
        $season = Season::query()->whereKey($live->id)->lockForUpdate()->firstOrFail();

        $existing = $season->attestations()->where(['source' => SeasonAttestation::SERIES, 'source_id' => $match->id, 'board' => 1])->first();

        if ($existing !== null) {
            return $existing;
        }

        $league = LeagueKey::required();
        $match->loadMissing(['reports.event', 'reports.responseEvent', 'challengeEvent', 'answerEvent', 'latestReport']);
        $attestedAt = $this->nextAttestationTime($season);
        // Tournament matches never mine (user, 2026-09-26: "die Chain gehört zur Season").
        $candidate = $match->tournament_match_id === null ? $this->seriesCandidate($match, $attestedAt) : null;

        $row = [
            'season_id' => $season->id,
            'source' => SeasonAttestation::SERIES,
            'source_id' => $match->id,
            'board' => 1,
            'match_number' => $match->number,
            'label' => $match->label(),
            'game' => $match->game,
            'mode' => $match->mode,
            'ladder_address' => $ladder,
            'attested_at' => $attestedAt,
            'candidate' => $candidate?->toArray(),
        ];
        $block = null;

        if ($candidate !== null) {
            $verdict = $this->chain($season)->attest($candidate);
            $tip = $this->tip($season);

            $row += [
                'height' => $verdict->mines() ? ($tip['height'] ?? 0) + 1 : null,
                'rule' => $verdict->rule?->value,
                'reason' => $verdict->reason,
                'subject' => $verdict->subject === null ? null : mb_substr($verdict->subject, 0, 200),
                'era' => $verdict->era,
                'reward_per_player' => $verdict->rewardPerPlayer,
                'reward' => $verdict->mines() ? $verdict->reward : 0,
                'link_event_id' => $tip['id'],
            ];
            $block = ['block', $verdict->mines() ? (string) $row['height'] : '', $tip['id']];
        }

        $event = $league->publish(self::ATTESTATION, $this->seriesTags($match, $season, $ladder, $block), $this->publicReason($match), $attestedAt->getTimestamp());

        return SeasonAttestation::query()->create($row + ['event_id' => $event->event_id, 'nostr_event_id' => $event->id]);
    }

    /**
     * Attest a finished rated chess game (P7d): one `2154` on the player
     * ladder of its mode with one `board` row (NIP "League Attestation",
     * "Chess"). Null for a casual or unfinished game, or outside a live
     * season. A decisive game is a block candidate; a draw is not.
     *
     * The game was played on the league's server, which checked every move,
     * and no player signed a report or a response for it: the resolution is
     * `admin` and the content says so. When a player's final record (`64`)
     * exists already, it is referenced.
     *
     * A board of a chess team match (NIP rev. 9.22) is attested the same way
     * with its board number, the challenge's `match` and lineups, and
     * `challenger`/`challenged` by side, not by colour ({@see teamBoardTags()}).
     * A board forfeit is `forfeit` without `elo` or block, and a board where
     * nobody moved (aborted) is `void`; both only from the team result
     * (ChessTeamMatches::settle()).
     */
    public function attestChessGame(ChessGame $game): ?SeasonAttestation
    {
        $voidBoard = $game->series_match_id !== null && $game->status === ChessGameStatus::Aborted;

        if (! $game->rated || (! $voidBoard && ($game->status !== ChessGameStatus::Finished || ! in_array($game->result, ['1-0', '0-1', '1/2-1/2'], true)))) {
            return null;
        }

        $live = Seasons::live();
        $ladder = Ladders::address('chess', $game->mode);

        // Only on the ladder pinned when the game started, while it is still open (NIP rule 16).
        if ($live === null || $ladder === null || $game->ladder_address !== $ladder) {
            return null;
        }

        $season = Season::query()->whereKey($live->id)->lockForUpdate()->firstOrFail();
        $board = $game->series_match_id === null ? 1 : (int) $game->board;
        $existing = $season->attestations()->where(['source' => SeasonAttestation::CHESS, 'source_id' => $game->id, 'board' => $board])->first();

        if ($existing !== null) {
            return $existing;
        }

        $league = LeagueKey::required();
        $game->loadMissing(['white', 'black', 'recordEvent', 'tournamentMatch', 'seriesMatch.challengeEvent', 'seriesMatch.answerEvent']);
        $attestedAt = $this->nextAttestationTime($season);
        // Tournament games never mine (user, 2026-09-26: "die Chain gehört zur Season"), and neither does a
        // board the league decided, a forfeit or a void (NIP rev. 9.22: no `elo`, no block).
        $candidate = $game->tournament_match_id === null && ! $voidBoard && $game->end_reason !== ChessEndReason::Forfeit
            ? $this->chessCandidate($game, $attestedAt) : null;

        $row = [
            'season_id' => $season->id,
            'source' => SeasonAttestation::CHESS,
            'source_id' => $game->id,
            'board' => $board,
            'match_number' => $game->matchNumber(),
            'label' => $game->number(),
            'game' => 'chess',
            'mode' => $game->mode,
            'ladder_address' => $ladder,
            'attested_at' => $attestedAt,
            'candidate' => $candidate?->toArray(),
        ];
        $block = null;

        if ($candidate !== null) {
            $verdict = $this->chain($season)->attest($candidate);
            $tip = $this->tip($season);

            $row += [
                'height' => $verdict->mines() ? ($tip['height'] ?? 0) + 1 : null,
                'rule' => $verdict->rule?->value,
                'reason' => $verdict->reason,
                'subject' => $verdict->subject === null ? null : mb_substr($verdict->subject, 0, 200),
                'era' => $verdict->era,
                'reward_per_player' => $verdict->rewardPerPlayer,
                'reward' => $verdict->mines() ? $verdict->reward : 0,
                'link_event_id' => $tip['id'],
            ];
            $block = ['block', $verdict->mines() ? (string) $row['height'] : '', $tip['id']];
        }

        $content = match (true) {
            $voidBoard => 'Void: neither player made a first move on this board of the team match; no board point for either side.',
            $game->series_match_id !== null && $game->end_reason === ChessEndReason::Forfeit => 'Decided by forfeit: a player missed the first move on this board of the team match; unrated, one board point for the side that showed up.',
            $game->end_reason === ChessEndReason::Director => 'Entered by the tournament director; not played on the league server and not confirmed by the players.',
            $game->end_reason === ChessEndReason::Forfeit => 'Decided by forfeit: a player missed the first move or withdrew from the tournament; unrated.',
            default => 'Played on the league server, which checked every move; no signed report or response.',
        };
        $tags = $game->seriesMatch !== null ? $this->teamBoardTags($game, $game->seriesMatch, $season, $ladder, $block) : $this->chessTags($game, $season, $ladder, $block);
        $event = $league->publish(self::ATTESTATION, $tags, $content, $attestedAt->getTimestamp());

        return SeasonAttestation::query()->create($row + ['event_id' => $event->event_id, 'nostr_event_id' => $event->id]);
    }

    /**
     * The block candidate of a decisive rated game, or null (a draw). White
     * is the challenger, as in the rating (RatingService).
     */
    private function chessCandidate(ChessGame $game, CarbonImmutable $attestedAt): ?Candidate
    {
        if ($game->result === '1/2-1/2') {
            return null;
        }

        // A board of a team match: labelled `#<challenge>/<board>`, one challenge for all its boards.
        $label = $game->number();
        $match = $game->series_match_id === null ? 'chess:'.$game->id : 'series:'.$game->series_match_id;

        [$winner, $loser] = $game->result === '1-0' ? [$game->white->pubkey, $game->black->pubkey] : [$game->black->pubkey, $game->white->pubkey];
        $pin = GatePin::fromArray($game->gate_at_accept);
        $clans = $this->clans([$winner, $loser], $game->clans_at_accept);

        return new Candidate(
            $label,
            $match,
            'chess',
            'chess/'.$game->mode,
            $attestedAt,
            Resolution::Admin,
            intdiv($game->ply + 1, 2),
            [$winner],
            [$loser],
            $clans[$winner],
            [$game->white->pubkey, $game->black->pubkey],
            [$game->white->pubkey, $game->black->pubkey],
            $pin->connected ?? false,
            $pin?->ranks([$winner, $loser]) ?? [],
            $clans,
            $pin?->anchors([$winner, $loser]) ?? [],
        );
    }

    /**
     * The `2154` of a solo chess game: the players as challenger (White) and
     * challenged, one `board` row, `elo` per player, and the gate pinned at
     * the pairing.
     *
     * @param  list<string>|null  $block
     * @return list<list<string>>
     */
    private function chessTags(ChessGame $game, Season $season, string $ladder, ?array $block): array
    {
        $white = $game->white->pubkey;
        $black = $game->black->pubkey;
        $tags = [];

        if ($game->recordEvent !== null) {
            $tags[] = ['e', $game->recordEvent->event_id, '', $game->recordEvent->pubkey];
        }

        $tags[] = ['a', $ladder, ''];
        $tags[] = ['p', $white, '', 'challenger'];
        $tags[] = ['p', $black, '', 'challenged'];
        $tags[] = ['board', '1', $white, $black, (string) $game->result];
        // A director's no-show is a `forfeit` (NIP rev. 7, "Director results"), and so is a tournament game the
        // league decided against a side that missed its first move or withdrew (P18); every other chess result `admin`.
        $forfeit = $game->end_reason === ChessEndReason::Forfeit
            || ($game->end_reason === ChessEndReason::Director && (bool) ($game->tournamentMatch->result['forfeit'] ?? false));
        $tags[] = ['resolution', ($forfeit ? Resolution::Forfeit : Resolution::Admin)->value];
        $tags[] = ['winner', match ($game->result) {
            '1-0' => 'challenger',
            '0-1' => 'challenged',
            default => 'draw',
        }];

        $players = [$game->white_id => $white, $game->black_id => $black];
        $changes = RatingChange::query()->with('rating')->where('source', RatingChange::CHESS)->where('source_id', $game->id)->orderBy('id')->get();

        foreach ($changes as $change) {
            $userId = $change->rating->user_id;

            if ($userId !== null && isset($players[$userId])) {
                $tags[] = ['elo', $players[$userId], (string) $change->before, (string) $change->after];
            }
        }

        $previous = $season->attestations()->where('ladder_address', $ladder)->orderByDesc('id')->value('event_id');

        if (is_string($previous)) {
            $tags[] = ['prev', $previous];
        }

        $tags[] = ['match', (string) $game->number];

        foreach (GatePin::fromArray($game->gate_at_accept)?->tags([$white, $black]) ?? [] as $tag) {
            $tags[] = $tag;
        }

        foreach ($this->clans([$white, $black], $game->clans_at_accept) as $pubkey => $clan) {
            if ($clan !== null) {
                $tags[] = ['clan', $pubkey, $clan];
            }
        }

        array_push($tags, ...$this->tournamentTags($game->tournament_match_id));

        if ($block !== null) {
            $tags[] = $block;
        }

        $tags[] = ['alt', "Esports league attestation: match #{$game->number}, chess {$game->mode} {$game->result}"];

        return $tags;
    }

    /**
     * The `2154` of one board of a chess team match (NIP rev. 9.22, "League
     * Attestation", "Chess"): `e` to the challenge, the accepting answer and
     * the game record; the ladder and both lineup `a` with their roles; the
     * board's two players as roster entries by side with their lineup role;
     * one `board` row (`*` for a void board, which has no result); `winner`
     * by side; `elo` only for a rated result; the challenge's `match`. A
     * player whose account was deleted after the game is named by the key
     * frozen with the board. A board of a Blockli team match (NIP rev. 9.25)
     * has the same tags without a game record, which a board game has none of.
     *
     * @param  list<string>|null  $block
     * @return list<list<string>>
     */
    private function teamBoardTags(ChessGame|BoardGame $game, SeriesMatch $match, Season $season, string $ladder, ?array $block): array
    {
        $chess = $game instanceof ChessGame;
        $whiteSide = $game->board % 2 === 1 ? 'challenger' : 'challenged';
        $frozen = self::frozenBoardKeys($match, (int) $game->board);
        // A deleted side reads as the "Deleted player" default (pubkey of zeros, ChessGame::white()): never that one.
        $white = $game->white_id === null || $game->white === null ? (string) $frozen[$whiteSide] : $game->white->pubkey;
        $black = $game->black_id === null || $game->black === null ? (string) $frozen[SeriesMatch::otherSide($whiteSide)] : $game->black->pubkey;
        $void = $chess ? $game->status === ChessGameStatus::Aborted : $game->status === BoardGameStatus::Aborted;
        $forfeit = $chess ? $game->end_reason === ChessEndReason::Forfeit : $game->end_reason === BoardEndReason::Forfeit->value;

        $elo = [];
        $players = [$game->white_id => $white, $game->black_id => $black];
        $changes = RatingChange::query()->with('rating')->where('source', $chess ? RatingChange::CHESS : RatingChange::BOARD)->where('source_id', $game->id)->orderBy('id')->get();

        foreach ($changes as $change) {
            $userId = $change->rating->user_id;

            if ($userId !== null && isset($players[$userId])) {
                $elo[] = ['elo', $players[$userId], (string) $change->before, (string) $change->after];
            }
        }

        return $this->teamBoardTagList($match, $season, $ladder, (int) $game->board, $white, $black, [
            'result' => $void ? '*' : (string) $game->result,
            'resolution' => $void ? SeriesResolution::Void->value : ($forfeit ? Resolution::Forfeit : Resolution::Admin)->value,
            'winner' => match (true) {
                $void => 'none',
                $game->result === '1/2-1/2' => 'draw',
                $game->result === '1-0' => $whiteSide,
                default => SeriesMatch::otherSide($whiteSide),
            },
            'record' => $chess ? $game->recordEvent : null,
            'elo' => $elo,
            'gate' => $game->gate_at_accept,
            'clans' => $game->clans_at_accept,
        ], $block);
    }

    /**
     * Each side's key frozen with a board at the lock (series_match_boards),
     * kept after an account deletion.
     *
     * @return array{challenger: string|null, challenged: string|null}
     */
    private static function frozenBoardKeys(SeriesMatch $match, int $board): array
    {
        $keys = ['challenger' => null, 'challenged' => null];

        foreach (SeriesMatchBoard::query()->with('user')->where('series_match_id', $match->id)->where('board', $board)->get() as $seat) {
            if ($seat->side === 'challenger' || $seat->side === 'challenged') {
                $keys[$seat->side] = $seat->user->pubkey ?? $seat->pubkey;
            }
        }

        return $keys;
    }

    /**
     * The tag list of one board attestation of a team match, for a played
     * board and for one that never started alike.
     *
     * @param  array{result: string, resolution: string, winner: string, record: NostrEvent|null, elo: list<list<string>>, gate: array<string, mixed>|null, clans: array<string, string>|null}  $board
     * @param  list<string>|null  $block
     * @return list<list<string>>
     */
    private function teamBoardTagList(SeriesMatch $match, Season $season, string $ladder, int $number, string $white, string $black, array $board, ?array $block): array
    {
        $whiteSide = $number % 2 === 1 ? 'challenger' : 'challenged';
        $bySide = $whiteSide === 'challenger' ? ['challenger' => $white, 'challenged' => $black] : ['challenger' => $black, 'challenged' => $white];
        $tags = [];

        foreach ([$match->challengeEvent, $match->answerEvent, $board['record']] as $event) {
            if ($event !== null) {
                $tags[] = ['e', $event->event_id, '', $event->pubkey];
            }
        }

        $tags[] = ['a', $ladder, ''];
        $tags[] = ['a', $match->challenger_lineup_address, '', 'challenger'];
        $tags[] = ['a', $match->challenged_lineup_address, '', 'challenged'];

        // The lineup role each player had at the accept (the pin's eligible players), `player` if the pin has none.
        $roles = [];

        foreach (GatePin::fromArray($match->gate_at_accept)->sides ?? [] as $entries) {
            foreach ($entries as $entry) {
                $roles[(string) $entry['pubkey']] = (string) $entry['role'];
            }
        }

        foreach ($bySide as $side => $pubkey) {
            $tags[] = ['p', $pubkey, '', $side, $roles[$pubkey] ?? 'player'];
        }

        $tags[] = ['board', (string) $number, $white, $black, $board['result']];
        $tags[] = ['resolution', $board['resolution']];
        $tags[] = ['winner', $board['winner']];
        array_push($tags, ...$board['elo']);

        $previous = $season->attestations()->where('ladder_address', $ladder)->orderByDesc('id')->value('event_id');

        if (is_string($previous)) {
            $tags[] = ['prev', $previous];
        }

        $tags[] = ['match', (string) $match->number];

        foreach (GatePin::fromArray($board['gate'])?->tags([$white, $black]) ?? [] as $tag) {
            $tags[] = $tag;
        }

        foreach ($this->clans([$white, $black], $board['clans']) as $pubkey => $clan) {
            if ($clan !== null) {
                $tags[] = ['clan', $pubkey, $clan];
            }
        }

        if ($block !== null) {
            $tags[] = $block;
        }

        $tags[] = ['alt', "Esports league attestation: {$match->game} team match #{$match->number}, board {$number}, ".($board['resolution'] === SeriesResolution::Void->value ? 'void' : $board['result'])];

        return $tags;
    }

    /**
     * Attest a board of a rated team match that never started because a
     * player's account was deleted (ChessTeamMatches::settle()): a forfeit
     * for the side whose player is still there (`$winner`), `void` when both
     * are gone. Its players are named by the keys frozen with the board, the
     * `board` row carries the forfeit as `1-0`/`0-1` and a void as `*`; no
     * `elo`, no record (nothing was played), no block. Null for a friendly,
     * outside a live season or off the ladder the challenge pinned, as a
     * game of that match would be; and when a frozen key is missing.
     *
     * @param  array<string, string|null>  $pubkeys  side => frozen key
     */
    public function attestUnstartedBoard(SeriesMatch $match, int $board, array $pubkeys, ?string $winner): ?SeasonAttestation
    {
        $white = $board % 2 === 1 ? 'challenger' : 'challenged';
        $whiteKey = (string) ($pubkeys[$white] ?? '');
        $blackKey = (string) ($pubkeys[SeriesMatch::otherSide($white)] ?? '');

        if (! $match->rated || ! $match->isTeamMatch() || $whiteKey === '' || $blackKey === '') {
            return null;
        }

        $live = Seasons::live();
        $ladder = Ladders::address((string) $match->game, (string) $match->mode);

        // As a board game of this match: only on the ladder the challenge pinned, while it is open (NIP rule 16).
        if ($live === null || $ladder === null || $match->ladder_address !== $ladder) {
            return null;
        }

        $season = Season::query()->whereKey($live->id)->lockForUpdate()->firstOrFail();
        $existing = $season->attestations()->where(['source' => SeasonAttestation::SERIES, 'source_id' => $match->id, 'board' => $board])->first();

        if ($existing !== null) {
            return $existing;
        }

        $league = LeagueKey::required();
        $match->loadMissing(['challengeEvent', 'answerEvent']);
        $attestedAt = $this->nextAttestationTime($season);
        $forfeit = $winner === 'challenger' || $winner === 'challenged';

        $tags = $this->teamBoardTagList($match, $season, $ladder, $board, $whiteKey, $blackKey, [
            'result' => $forfeit ? ($winner === $white ? '1-0' : '0-1') : '*',
            'resolution' => $forfeit ? Resolution::Forfeit->value : SeriesResolution::Void->value,
            'winner' => $forfeit ? (string) $winner : 'none',
            'record' => null,
            'elo' => [],
            'gate' => $match->gate_at_accept,
            'clans' => $match->clans_at_accept,
        ], null);
        $content = $forfeit
            ? 'Decided by forfeit: a player\'s account was deleted before this board of the team match started; unrated, one board point for the other side.'
            : 'Void: both players\' accounts were deleted before this board of the team match started; no board point for either side.';
        $event = $league->publish(self::ATTESTATION, $tags, $content, $attestedAt->getTimestamp());

        return SeasonAttestation::query()->create([
            'season_id' => $season->id,
            'source' => SeasonAttestation::SERIES,
            'source_id' => $match->id,
            'board' => $board,
            'match_number' => $match->number,
            'label' => '#'.$match->number.'/'.$board,
            'game' => (string) $match->game,
            'mode' => (string) $match->mode,
            'ladder_address' => $ladder,
            'attested_at' => $attestedAt,
            'candidate' => null,
            'event_id' => $event->event_id,
            'nostr_event_id' => $event->id,
        ]);
    }

    /**
     * Attest a finished rated board game other than chess (plan "Mühle und
     * Dame", P6), as a rated chess game is attested: one `2154` on the player
     * ladder of its board game and mode with one `board` row. Null for a
     * casual or unfinished game, or outside a live season. A decisive game
     * is a block candidate; a draw is not, nor a tournament game.
     *
     * Played on the league's server, which checked every move, and signed
     * by no player: the resolution is `admin` (`forfeit` for a Black who
     * missed the first move of a tournament game) and the content says so.
     * A board game has no game record (`64`), so no `e` names one.
     *
     * A board of a Blockli team match (NIP rev. 9.25) is attested as a chess
     * team match board is ({@see attestChessGame()}): with its board number,
     * the challenge's `match` and lineups, `challenger`/`challenged` by side
     * ({@see teamBoardTags()}); a board forfeit is `forfeit` without `elo` or
     * block, a board where nobody moved (aborted) `void`, both only from the
     * team result (ChessTeamMatches::settle()).
     */
    public function attestBoardGame(BoardGame $game): ?SeasonAttestation
    {
        $team = $game->series_match_id !== null;
        $voidBoard = $team && $game->status === BoardGameStatus::Aborted;

        // A team board names a deleted player by the key frozen at the lock; a solo game needs both accounts.
        if (! $game->rated || (! $voidBoard && ($game->status !== BoardGameStatus::Finished || ! in_array($game->result, ['1-0', '0-1', '1/2-1/2'], true)))
            || (! $team && ($game->white_id === null || $game->black_id === null))) {
            return null;
        }

        $live = Seasons::live();
        $ladder = Ladders::address($game->game, $game->mode);

        // Only on the ladder pinned when the game started, while it is still open (NIP rule 16).
        if ($live === null || $ladder === null || $game->ladder_address !== $ladder) {
            return null;
        }

        $season = Season::query()->whereKey($live->id)->lockForUpdate()->firstOrFail();
        $board = $team ? (int) $game->board : 1;
        $existing = $season->attestations()->where(['source' => SeasonAttestation::BOARD, 'source_id' => $game->id, 'board' => $board])->first();

        if ($existing !== null) {
            return $existing;
        }

        $league = LeagueKey::required();
        $game->loadMissing(['white', 'black', 'seriesMatch.challengeEvent', 'seriesMatch.answerEvent']);
        $attestedAt = $this->nextAttestationTime($season);
        // Tournament games never mine (user, 2026-09-26: "die Chain gehört zur Season"), and neither does a board the
        // league decided, a forfeit or a void (NIP rev. 9.25, as rev. 9.22: no `elo`, no block).
        $candidate = $game->tournament_match_id === null && ! $voidBoard && ! ($team && $game->end_reason === BoardEndReason::Forfeit->value)
            ? $this->boardCandidate($game, $attestedAt) : null;

        $row = [
            'season_id' => $season->id,
            'source' => SeasonAttestation::BOARD,
            'source_id' => $game->id,
            'board' => $board,
            'match_number' => $game->matchNumber(),
            'label' => $team ? $game->number() : '#'.$game->number,
            'game' => $game->game,
            'mode' => $game->mode,
            'ladder_address' => $ladder,
            'attested_at' => $attestedAt,
            'candidate' => $candidate?->toArray(),
        ];
        $block = null;

        if ($candidate !== null) {
            $verdict = $this->chain($season)->attest($candidate);
            $tip = $this->tip($season);

            $row += [
                'height' => $verdict->mines() ? ($tip['height'] ?? 0) + 1 : null,
                'rule' => $verdict->rule?->value,
                'reason' => $verdict->reason,
                'subject' => $verdict->subject === null ? null : mb_substr($verdict->subject, 0, 200),
                'era' => $verdict->era,
                'reward_per_player' => $verdict->rewardPerPlayer,
                'reward' => $verdict->mines() ? $verdict->reward : 0,
                'link_event_id' => $tip['id'],
            ];
            $block = ['block', $verdict->mines() ? (string) $row['height'] : '', $tip['id']];
        }

        $content = match (true) {
            $voidBoard => 'Void: neither player made a first move on this board of the team match; no board point for either side.',
            $team && $game->end_reason === BoardEndReason::Forfeit->value => 'Decided by forfeit: a player missed the first move on this board of the team match; unrated, one board point for the side that showed up.',
            $game->end_reason === BoardEndReason::Forfeit->value => 'Decided by forfeit: a player missed the first move of a tournament game; unrated.',
            default => 'Played on the league server, which checked every move; no signed report or response.',
        };
        $tags = $game->seriesMatch !== null ? $this->teamBoardTags($game, $game->seriesMatch, $season, $ladder, $block) : $this->boardTags($game, $season, $ladder, $block);
        $event = $league->publish(self::ATTESTATION, $tags, $content, $attestedAt->getTimestamp());

        return SeasonAttestation::query()->create($row + ['event_id' => $event->event_id, 'nostr_event_id' => $event->id]);
    }

    /**
     * The block candidate of a decisive rated board game, or null (a draw).
     * White is the challenger, as in the rating (RatingService). `moves` are
     * the moves the board game counts for rule 2 (BoardGame::minedMoves()):
     * the full moves played, as for chess, and for Blockspace every
     * transaction a side set. A board game that is switched off by now
     * counts full moves.
     */
    private function boardCandidate(BoardGame $game, CarbonImmutable $attestedAt): ?Candidate
    {
        if ($game->result === '1/2-1/2' || $game->white === null || $game->black === null) {
            return null;
        }

        [$winner, $loser] = $game->result === '1-0' ? [$game->white->pubkey, $game->black->pubkey] : [$game->black->pubkey, $game->white->pubkey];
        $pin = GatePin::fromArray($game->gate_at_accept);
        $clans = $this->clans([$winner, $loser], $game->clans_at_accept);
        $definition = app(GameRegistry::class)->find($game->game);

        // A board of a team match: labelled `#<challenge>/<board>`, one challenge for all its boards (as chess).
        return new Candidate(
            $game->series_match_id === null ? '#'.$game->number : $game->number(),
            $game->series_match_id === null ? 'board:'.$game->id : 'series:'.$game->series_match_id,
            $game->game,
            $game->game.'/'.$game->mode,
            $attestedAt,
            $game->end_reason === BoardEndReason::Forfeit->value ? Resolution::Forfeit : Resolution::Admin,
            $definition instanceof BoardGameDefinition ? $definition->minedMoves(array_values($game->moves()->pluck('move')->all())) : intdiv($game->ply + 1, 2),
            [$winner],
            [$loser],
            $clans[$winner],
            [$game->white->pubkey, $game->black->pubkey],
            [$game->white->pubkey, $game->black->pubkey],
            $pin->connected ?? false,
            $pin?->ranks([$winner, $loser]) ?? [],
            $clans,
            $pin?->anchors([$winner, $loser]) ?? [],
        );
    }

    /**
     * The `2154` of a board game: the players as challenger (White) and
     * challenged, one `board` row, `elo` per player, and the gate pinned at
     * the pairing; the tags of a solo chess game without the record `e`.
     *
     * @param  list<string>|null  $block
     * @return list<list<string>>
     */
    private function boardTags(BoardGame $game, Season $season, string $ladder, ?array $block): array
    {
        $white = (string) $game->white?->pubkey;
        $black = (string) $game->black?->pubkey;
        $tags = [];

        $tags[] = ['a', $ladder, ''];
        $tags[] = ['p', $white, '', 'challenger'];
        $tags[] = ['p', $black, '', 'challenged'];
        $tags[] = ['board', '1', $white, $black, (string) $game->result];
        $tags[] = ['resolution', ($game->end_reason === BoardEndReason::Forfeit->value ? Resolution::Forfeit : Resolution::Admin)->value];
        $tags[] = ['winner', match ($game->result) {
            '1-0' => 'challenger',
            '0-1' => 'challenged',
            default => 'draw',
        }];

        $players = [$game->white_id => $white, $game->black_id => $black];
        $changes = RatingChange::query()->with('rating')->where('source', RatingChange::BOARD)->where('source_id', $game->id)->orderBy('id')->get();

        foreach ($changes as $change) {
            $userId = $change->rating->user_id;

            if ($userId !== null && isset($players[$userId])) {
                $tags[] = ['elo', $players[$userId], (string) $change->before, (string) $change->after];
            }
        }

        $previous = $season->attestations()->where('ladder_address', $ladder)->orderByDesc('id')->value('event_id');

        if (is_string($previous)) {
            $tags[] = ['prev', $previous];
        }

        $tags[] = ['match', (string) $game->number];

        foreach (GatePin::fromArray($game->gate_at_accept)?->tags([$white, $black]) ?? [] as $tag) {
            $tags[] = $tag;
        }

        foreach ($this->clans([$white, $black], $game->clans_at_accept) as $pubkey => $clan) {
            if ($clan !== null) {
                $tags[] = ['clan', $pubkey, $clan];
            }
        }

        array_push($tags, ...$this->tournamentTags($game->tournament_match_id));

        if ($block !== null) {
            $tags[] = $block;
        }

        $tags[] = ['alt', "Esports league attestation: match #{$game->number}, {$game->game} {$game->mode} {$game->result}"];

        return $tags;
    }

    /**
     * Attest a finished rated Hyperbitcoinization match while the game mines
     * (NIP rev. 9.26, draft): the league's one `2154` of the match, with the
     * tags of its result (HyperPublisher::resultTags()), the trust gate and
     * clans pinned at its start and the `block` tag. One block at most, for
     * the winner alone: a table candidate, checked against every other seat
     * (ConsensusRules).
     *
     * Null, and nothing signed here, unless the match is a rated
     * free-for-all or 1v1 of the live season outside a tournament
     * (HyperMining::eligible()) and the game has a weight in force now: the
     * result is then signed as before, by HyperPublisher, and mines nothing.
     * Once per match: a second call returns the stored attestation, and a
     * match whose result the league signed already is never attested again.
     * Call after the transaction that ended the match committed.
     */
    public function attestHyperMatch(int $matchId): ?SeasonAttestation
    {
        $live = Seasons::live();

        if ($live === null || LeagueKey::fromConfig() === null) {
            return null;
        }

        return DB::transaction(function () use ($matchId, $live): ?SeasonAttestation {
            $match = HyperMatch::query()->lockForUpdate()->find($matchId);

            if ($match === null || $match->status !== HyperMatchStatus::Finished || ! HyperMining::eligible($match)) {
                return null;
            }

            // Dark until the game has a weight: without one the season row is not even locked.
            if (HyperMining::weight($match->mode) === 0) {
                return null;
            }

            $season = Season::query()->whereKey($live->id)->lockForUpdate()->firstOrFail();
            $existing = $season->attestations()->where(['source' => SeasonAttestation::HYPER, 'source_id' => $match->id, 'board' => 1])->first();

            if ($existing !== null || $match->result_event_id !== null) {
                return $existing;
            }

            $attestedAt = $this->nextAttestationTime($season);

            if ($season->chainParameters()->inForceAt($attestedAt)->weightFor(HyperMining::GAME.'/'.$match->mode) === 0) {
                return null;
            }

            $match->load('seats.user');
            $candidate = $this->hyperCandidate($match, $attestedAt);
            $row = [
                'season_id' => $season->id,
                'source' => SeasonAttestation::HYPER,
                'source_id' => $match->id,
                'board' => 1,
                'match_number' => null,
                'label' => 'Hyper '.$match->id,
                'game' => HyperMining::GAME,
                'mode' => $match->mode,
                'ladder_address' => 'hyper:'.$match->ulid,
                'attested_at' => $attestedAt,
                'candidate' => $candidate?->toArray(),
            ];
            $block = null;

            if ($candidate !== null) {
                $verdict = $this->chain($season)->attest($candidate);
                $tip = $this->tip($season);

                $row += [
                    'height' => $verdict->mines() ? ($tip['height'] ?? 0) + 1 : null,
                    'rule' => $verdict->rule?->value,
                    'reason' => $verdict->reason,
                    'subject' => $verdict->subject === null ? null : mb_substr($verdict->subject, 0, 200),
                    'era' => $verdict->era,
                    'reward_per_player' => $verdict->rewardPerPlayer,
                    'reward' => $verdict->mines() ? $verdict->reward : 0,
                    'link_event_id' => $tip['id'],
                ];
                $block = ['block', $verdict->mines() ? (string) $row['height'] : '', $tip['id']];
            }

            $content = $match->seats->contains(HyperSeason::forfeited(...)) ? 'Forfeit: a player left the match or let their turns run out.' : '';
            $event = LeagueKey::required()->publish(self::ATTESTATION, $this->hyperTags($match, $candidate, $block), $content, $attestedAt->getTimestamp());
            $match->forceFill(['result_event_id' => $event->event_id])->save();

            return SeasonAttestation::query()->create($row + ['event_id' => $event->event_id, 'nostr_event_id' => $event->id]);
        });
    }

    /**
     * The table candidate of a finished Hyperbitcoinization match: its one
     * winner (HyperMining::winner()) against every other seat, or null when
     * nobody won alone. Trust ranks, anchors, the pairs that list each other
     * and the clans are those pinned at the match's start; a match without
     * a pin has none, so rule 1 refuses it as `not-pinned`. `forfeit` when
     * any seat forfeited (HyperMining::hadForfeit()). No move count: rule
     * 2's minimum is calibrated for chess and the board games; a table asks
     * for a conquest of the winner instead (HyperMining::conquests()).
     */
    private function hyperCandidate(HyperMatch $match, CarbonImmutable $attestedAt): ?Candidate
    {
        $seat = HyperMining::winner($match);

        if ($seat === null || $seat->user === null) {
            return null;
        }

        $winner = $seat->user->pubkey;
        $losers = [];

        foreach ($match->seats as $other) {
            // A seat without its player (a deleted account) has nobody to check: no candidate.
            if ($other->seat !== $seat->seat && $other->user === null) {
                return null;
            }

            if ($other->seat !== $seat->seat) {
                $losers[] = $other->user->pubkey;
            }
        }

        if ($losers === [] || in_array($winner, $losers, true)) {
            return null;
        }

        $pin = $match->gate_at_start;
        $players = [$winner, ...$losers];
        $trust = [];
        $anchors = [];
        $connected = [];

        foreach ($players as $pubkey) {
            if (isset($pin['players'][$pubkey])) {
                $trust[$pubkey] = (int) $pin['players'][$pubkey]['rank'];
            }

            $anchors[$pubkey] = $pin['players'][$pubkey]['anchor'] ?? null;
        }

        foreach ((array) ($pin['pairs'] ?? []) as $pair) {
            if (in_array($winner, [$pair[0], $pair[1]], true)) {
                $connected[] = $pair[0] === $winner ? $pair[1] : $pair[0];
            }
        }

        $clans = $this->clans($players, $pin['clans'] ?? null);

        return new Candidate(
            'Hyper '.$match->id,
            'hyper:'.$match->id,
            HyperMining::GAME,
            HyperMining::GAME.'/'.$match->mode,
            $attestedAt,
            HyperMining::hadForfeit($match) ? Resolution::Forfeit : Resolution::Admin,
            null,
            [$winner],
            $losers,
            $clans[$winner],
            [$winner, $losers[0]],
            [$winner, $losers[0]],
            false,
            $trust,
            $clans,
            $anchors,
            null,
            ['connected' => array_values(array_intersect($losers, $connected)), 'pinned' => $pin !== null, 'conquests' => HyperMining::conquests($match, $seat)],
        );
    }

    /**
     * The `2154` of a Hyperbitcoinization match that can mine: the tags of
     * its result, then the gate pinned at the start (`trust`, one `gate` row
     * per seat without a list id, one `listed` row per loser the winner and
     * they list each other, with the two list events), the pinned `clan`
     * rows, the winner's `conquests` and the `block` tag.
     *
     * @param  list<string>|null  $block
     * @return list<list<string>>
     */
    private function hyperTags(HyperMatch $match, ?Candidate $candidate, ?array $block): array
    {
        $tags = HyperPublisher::resultTags($match);
        $alt = array_pop($tags);
        $pin = $match->gate_at_start;

        if ($pin !== null && $candidate !== null) {
            if ($pin['trust_key'] !== '') {
                $tags[] = ['trust', $pin['trust_key'], (string) $pin['minimum']];
            }

            foreach ($candidate->players() as $pubkey) {
                if (isset($pin['players'][$pubkey])) {
                    $tags[] = ['gate', $pubkey, (string) $pin['players'][$pubkey]['rank'], (string) $pin['players'][$pubkey]['assertion'], ''];
                }
            }

            foreach ($pin['pairs'] as $pair) {
                if (in_array($candidate->winners[0], [$pair[0], $pair[1]], true)) {
                    $tags[] = ['listed', ...$pair];
                }
            }

            foreach ($candidate->clans as $pubkey => $clan) {
                if ($clan !== null) {
                    $tags[] = ['clan', $pubkey, $clan];
                }
            }

            $tags[] = ['conquests', $candidate->winners[0], (string) ($candidate->table['conquests'] ?? 0)];
        }

        if ($block !== null) {
            $tags[] = $block;
        }

        $tags[] = $alt;

        return $tags;
    }

    /**
     * Attest every score window that is due (plan "AoE2 und Trackmania", P7):
     * the finished leaderboards of a score game that the league opened itself
     * in the live season and that have no attestation yet. Each on its own:
     * one that fails is reported, the others go on. Called by `scores:tick`.
     *
     * @return int the attestations signed
     */
    public function attestDueScoreWindows(): int
    {
        $live = Seasons::live();
        $games = array_keys(app(GameRegistry::class)->scores());

        if ($live === null || $games === []) {
            return 0;
        }

        $attested = 0;
        $due = Tournament::query()->where('status', TournamentStatus::Finished)->where('format', TournamentFormat::Leaderboard)
            ->whereIn('game', $games)->where('opened_by_league', true)->whereNull('created_by_id')->where('starts_at', '>=', $live->genesis_at)
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('season_attestations')
                ->where('season_attestations.source', SeasonAttestation::SCORE)->whereColumn('season_attestations.source_id', 'tournaments.id'))
            ->orderBy('id')->get();

        foreach ($due as $tournament) {
            try {
                if ($this->attestScoreWindow($tournament) !== null) {
                    $attested++;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $attested;
    }

    /**
     * Attest the winner of a score window (NIP rev. 9.18, "Solo blocks"): one
     * `2154` on the window's `31923`, with the winner, the window, the trust
     * gate of the winner and the field pinned now, and the `block` tag; the
     * solo rules (ConsensusRules) decide whether it mines.
     *
     * Only a window the league opened itself (`opened_by_league`, set by the
     * league's own code only, such as a Blockfill week; and still without an
     * organizer) is a candidate: every other tournament never mines, an
     * organizer's leaderboard included, also once the organizer deleted the
     * account and `created_by_id` became null (audit F1). Null when
     * nothing is due: not such a window, not finished, its `31923` not
     * signed, no live season, a window that began before Block 0 (it belongs
     * to no chain), the review time `solo` after its end not over yet, its
     * top places not reviewed where the game asks for that
     * (ScoreGame::reviewedPlaces(): by the game's own check once the review
     * time is over, ScoreGame::reviewsItself(), or by an admin; the next tick
     * tries again for both), or nobody placed.
     */
    public function attestScoreWindow(Tournament $tournament): ?SeasonAttestation
    {
        if (! app(GameRegistry::class)->isScore($tournament->game) || $tournament->format !== TournamentFormat::Leaderboard
            || ! $tournament->opened_by_league || $tournament->created_by_id !== null || $tournament->status !== TournamentStatus::Finished) {
            return null;
        }

        $live = Seasons::live();
        $address = $tournament->loadMissing('event')->address();
        $window = ScoreWindow::of($tournament);

        if ($live === null || $address === null || $window->start->lt(CarbonImmutable::instance($live->genesis_at))) {
            return null;
        }

        // A game that asks for it (Blockfill, plan "Blockfill", P7): no attestation before its top places are reviewed,
        // by its own check after the review time or by an admin. Not a consensus rule: the league signs nothing yet,
        // and the next tick tries again.
        if (! app(ScoreLeaderboards::class)->reviewed($tournament)) {
            return null;
        }

        return DB::transaction(function () use ($tournament, $live, $address, $window): ?SeasonAttestation {
            $season = Season::query()->whereKey($live->id)->lockForUpdate()->firstOrFail();
            $existing = $season->attestations()->where(['source' => SeasonAttestation::SCORE, 'source_id' => $tournament->id, 'board' => 1])->first();

            if ($existing !== null) {
                return $existing;
            }

            $attestedAt = $this->nextAttestationTime($season);
            $parameters = $season->chainParameters()->inForceAt($attestedAt);

            // Solo rule 2: the league signs nothing about a window before its review time is over.
            if ($attestedAt->lt($window->end->addSeconds($parameters->soloReview))) {
                return null;
            }

            [$candidate, $pin] = $this->scoreCandidate($tournament, $window, $attestedAt) ?? [null, null];

            if ($candidate === null || $pin === null) {
                return null;
            }

            $verdict = $this->chain($season)->attest($candidate);
            $tip = $this->tip($season);
            $row = [
                'season_id' => $season->id,
                'source' => SeasonAttestation::SCORE,
                'source_id' => $tournament->id,
                'board' => 1,
                'match_number' => null,
                'label' => $candidate->label,
                'game' => $tournament->game,
                'mode' => $tournament->mode,
                'ladder_address' => $address,
                'attested_at' => $attestedAt,
                'candidate' => $candidate->toArray(),
                'height' => $verdict->mines() ? ($tip['height'] ?? 0) + 1 : null,
                'rule' => $verdict->rule?->value,
                'reason' => $verdict->reason,
                'subject' => $verdict->subject === null ? null : mb_substr($verdict->subject, 0, 200),
                'era' => $verdict->era,
                'reward_per_player' => $verdict->rewardPerPlayer,
                'reward' => $verdict->mines() ? $verdict->reward : 0,
                'link_event_id' => $tip['id'],
            ];
            $block = ['block', $verdict->mines() ? (string) $row['height'] : '', $tip['id']];
            $hours = intdiv($parameters->soloReview, 3600);
            $content = "Score window opened by the league: the best verified value set inside the window wins. Attested after a review of {$hours} hours; the values stay league data.";
            $event = LeagueKey::required()->publish(self::ATTESTATION, $this->scoreTags($candidate, $pin, $address, $block), $content, $attestedAt->getTimestamp());

            return SeasonAttestation::query()->create($row + ['event_id' => $event->event_id, 'nostr_event_id' => $event->id]);
        });
    }

    /**
     * The solo candidate of a finished score window: its first place, the
     * facts of the winning value, and the other placed entrants whose own
     * value a source verified inside the window (the field). Trust ranks and
     * anchors are pinned now, for the winner and the field, by the trust
     * gate of rated play (a player barred by fair play is left out, so he
     * counts as untrusted); clans are those of now, plus every clan held
     * since the window's start for the solo rules (audit F2). Null when
     * nobody placed, or while the live season has no trust facts (audit F3).
     *
     * @return array{0: Candidate, 1: GatePin}|null the candidate and the pin its `gate` rows show
     */
    private function scoreCandidate(Tournament $tournament, ScoreWindow $window, CarbonImmutable $attestedAt): ?array
    {
        $standings = array_values(array_filter(app(ScoreRuns::class)->standings($tournament), fn (ScoreStanding $standing): bool => $standing->place !== null));
        $first = array_values(array_filter($standings, fn (ScoreStanding $standing): bool => $standing->place === 1))[0] ?? null;

        if ($first === null || $first->participant->user_id === null) {
            return null;
        }

        $runs = ScoreRun::query()->whereKey(array_values(array_filter(array_map(fn (ScoreStanding $standing): ?int => $standing->runId, $standings))))->get()->keyBy('id');
        $users = User::query()->whereKey(array_values(array_filter(array_map(fn (ScoreStanding $standing): ?int => $standing->participant->user_id, $standings))))->pluck('pubkey', 'id');
        // A value counts when a source read it (never a director's entry), it is verified and not rejected, inside the window.
        $verified = function (ScoreStanding $standing) use ($runs, $window): bool {
            $run = $standing->runId === null ? null : $runs->get($standing->runId);

            // The run is the entry's own (audit N1): a standing never counts another player's value.
            return $run instanceof ScoreRun && $run->user_id !== null && $run->user_id === $standing->participant->user_id
                && $run->source !== ScoreRun::DIRECTOR && $run->verified_at !== null && $run->rejected_at === null
                && $run->value !== null && $window->contains($run->achieved_at);
        };

        $winner = (string) $users->get($first->participant->user_id);

        if ($winner === '') {
            return null;
        }

        $entrants = [];

        foreach ($standings as $standing) {
            $pubkey = (string) $users->get((int) $standing->participant->user_id);

            if ($standing !== $first && $pubkey !== '' && $pubkey !== $winner && $verified($standing)) {
                $entrants[] = $pubkey;
            }
        }

        $entrants = array_values(array_unique($entrants));
        $winningRun = $first->runId === null ? null : $runs->get($first->runId);
        $all = [$winner, ...$entrants];

        // Audit F3: without trust facts for the live season nothing is pinned or signed; the next tick tries again.
        if (! app(TrustFacts::class)->available()) {
            return null;
        }

        $pin = app(RatedTrustGate::class)->pin($all, [$winner, $winner]);
        $now = ClanMember::query()->with(['clan', 'user'])->whereIn('user_id', $users->keys()->all())->get()
            ->mapWithKeys(fn (ClanMember $member): array => [(string) $member->user->pubkey => $member->clan->address()])->all();
        $clans = $this->clans($all, $now);
        $held = $this->clansHeldSince($all, $now, $window->start);

        return [new Candidate(
            mb_substr($tournament->name, 0, 32),
            'score:'.$tournament->id,
            $tournament->game,
            $tournament->game.'/'.$tournament->mode,
            $attestedAt,
            Resolution::Admin,
            null,
            [$winner],
            [],
            $clans[$winner],
            [$winner, $winner],
            [$winner, $winner],
            false,
            $pin->ranks($all),
            $clans,
            $pin->anchors($all),
            [
                'start' => $window->start->utc()->toIso8601ZuluString(),
                'end' => $window->end->utc()->toIso8601ZuluString(),
                'achieved_at' => CarbonImmutable::instance($winningRun->achieved_at ?? $window->end)->utc()->toIso8601ZuluString(),
                'source' => (string) ($winningRun->source ?? ScoreRun::DIRECTOR),
                'verified' => $verified($first),
                'entrants' => $entrants,
                'clans' => $held,
            ],
        ), $pin];
    }

    /**
     * The `2154` of a score window (NIP rev. 9.18): the window's `31923`, the
     * game and mode, the winner, the window, the trust gate pinned at the
     * attestation for the winner and the field, their clans, and the block.
     * No `elo`, no `prev`, no `winner` side and no values: a score game has
     * no ladder, and its values stay league data.
     *
     * @param  list<string>  $block
     * @return list<list<string>>
     */
    private function scoreTags(Candidate $candidate, GatePin $pin, string $address, array $block): array
    {
        $winner = $candidate->winners[0];
        $field = array_values(array_unique([$winner, ...array_map(strval(...), (array) ($candidate->solo['entrants'] ?? []))]));
        [$game, $mode] = explode('/', $candidate->weightKey, 2);
        $tags = [
            ['a', $address, ''],
            ['game', $game],
            ['mode', $mode],
            ['p', $winner, '', 'winner'],
            ['resolution', Resolution::Admin->value],
            ['window', (string) $candidate->windowStart()->getTimestamp(), (string) $candidate->windowEnd()->getTimestamp()],
        ];

        foreach ($pin->tags($field) as $tag) {
            $tags[] = $tag;
        }

        // One row per clan a player held from the window's start to the attestation (audit F2), the clans rule 3 read.
        foreach ((array) ($candidate->solo['clans'] ?? array_map(fn (?string $clan): array => $clan === null ? [] : [$clan], $candidate->clans)) as $pubkey => $held) {
            foreach ((array) $held as $clan) {
                $tags[] = ['clan', (string) $pubkey, (string) $clan];
            }
        }

        $tags[] = $block;
        $tags[] = ['alt', "Esports league attestation: score window {$candidate->label}, {$game} {$mode}"];

        return $tags;
    }

    /**
     * A Parameter Change (`2158`) of the live season by a board admin: in
     * force for every attestation from `effective` on, never before (NIP
     * "Parameter changes"; the core refuses an `effective` at or before the
     * latest attestation). Only the parameters given change; the rest stay.
     * A change may add a mode, or a game whose share key has a share in the
     * genesis, with its weight and daily limit (validateChanges()). The
     * shares are fixed at Block 0 (`season-chain-v2`): a change that names
     * one is refused.
     *
     * A per-game `moves` row (`game_moves`, NIP rev. 9.30) replaces the
     * default minimum for that game; `subtree_pairlimit` (rev. 9.30) is the
     * blocks a same-subtree pairing mines per season, signed as the third
     * value of `subtree` with the threshold in force when the change leaves
     * the threshold as it is.
     *
     * @param  array{weights?: array<string, int>, daily?: array<string, int>, pairlimit?: array{0: int, 1: int}|null, subtree?: int|null, moves?: int|null, game_moves?: array<string, int>, subtree_pairlimit?: int|null}  $changes
     *
     * @throws SeasonReleaseRefused
     */
    public function changeParameters(User $admin, array $changes, string $reason, CarbonImmutable $effective): SeasonParameterChange
    {
        if (! Board::contains($admin->pubkey)) {
            throw new SeasonReleaseRefused(__('Only a board member on the public admin list can change the chain rules.'));
        }

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > SeasonRelease::MESSAGE_MAX) {
            throw new SeasonReleaseRefused(__('Say why you change it, up to :max characters. It is shown in the public change log.', ['max' => SeasonRelease::MESSAGE_MAX]));
        }

        if (array_diff(array_keys($changes), self::CHANGEABLE) !== []) {
            throw new SeasonReleaseRefused(__('Only weights, daily limits, pairing limits, the trust circle and the minimum moves can change during a season. The shares are fixed at Block 0.'));
        }

        $changes = array_filter($changes, fn (mixed $value): bool => $value !== null && $value !== []);

        if ($changes === []) {
            throw new SeasonReleaseRefused(__('Nothing changed.'));
        }

        $league = LeagueKey::fromConfig() ?? throw new SeasonReleaseRefused(__('The league key is not set on this server, so the rules cannot change.'));

        return DB::transaction(function () use ($admin, $changes, $reason, $effective, $league): SeasonParameterChange {
            $live = Seasons::live() ?? throw new SeasonReleaseRefused(__('No season is live. Rules change only during a season.'));
            $season = Season::query()->whereKey($live->id)->lockForUpdate()->firstOrFail();
            $effective = CarbonImmutable::createFromTimestamp(max($effective->getTimestamp(), now()->getTimestamp()));
            $this->validateChanges($season, $changes);

            // The `subtree` tag carries the threshold with the pairing limit (NIP rev. 9.30): the one in force when it stays.
            if (isset($changes['subtree_pairlimit']) && ! isset($changes['subtree'])) {
                $changes['subtree'] = $season->chainParameters()->inForceAt($effective)->subtree;
            }

            $change = new ParameterChange(CarbonImmutable::createFromTimestamp(now()->getTimestamp()), $effective, $admin->pubkey, $reason,
                $changes['weights'] ?? [], $changes['daily'] ?? [], $changes['pairlimit'] ?? null, $changes['subtree'] ?? null, $changes['moves'] ?? null,
                $changes['game_moves'] ?? [], $changes['subtree_pairlimit'] ?? null);

            try {
                $this->chain($season)->changeParameters($change);
            } catch (ChainViolation $violation) {
                throw new SeasonReleaseRefused(__('A rule change is never retroactive: it can only take effect after the latest saved result, and before the season ends.'), 0, $violation);
            }

            $adminList = app(SeasonRelease::class)->adminList($league);
            $tip = $this->tip($season);
            $tags = [
                ['e', $season->genesisId(), '', $season->league_pubkey],
                ['e', $adminList->event_id, '', $adminList->pubkey],
                ['effective', (string) $effective->getTimestamp()],
                ['tip', $tip['id']],
            ];

            foreach ($changes['weights'] ?? [] as $key => $milli) {
                $tags[] = ['weight', (string) $key, SeasonRelease::factor($milli)];
            }

            foreach ($changes['daily'] ?? [] as $game => $blocks) {
                $tags[] = ['daily', (string) $game, (string) $blocks];
            }

            if (isset($changes['pairlimit'])) {
                $tags[] = ['pairlimit', (string) $changes['pairlimit'][0], (string) $changes['pairlimit'][1]];
            }

            if (isset($changes['subtree'])) {
                $tags[] = ['subtree', (string) $changes['subtree'], ...(isset($changes['subtree_pairlimit']) ? [(string) $changes['subtree_pairlimit']] : [])];
            }

            if (isset($changes['moves'])) {
                $tags[] = ['moves', (string) $changes['moves']];
            }

            foreach ($changes['game_moves'] ?? [] as $game => $moves) {
                $tags[] = ['moves', (string) $game, (string) $moves];
            }

            $tags[] = ['p', $admin->pubkey, '', 'change'];
            $tags[] = ['alt', 'Esports season parameter change: '.$season->slug.', effective '.gmdate('Y-m-d H:i', $effective->getTimestamp()).' UTC'];

            $event = $league->publish(self::PARAMETER_CHANGE, $tags, $reason, $change->createdAt->getTimestamp());

            // A new version of every ladder with the standings so far (P7d). Without the
            // trust key there is no `trust` to repeat, and the ladders stay as they are.
            $trust = LeagueKey::trust();

            if ($trust !== null) {
                app(LadderEvents::class)->publish($season, $league, $trust->pubkey());
            }

            return SeasonParameterChange::query()->create([
                'season_id' => $season->id,
                'signed_at' => $change->createdAt,
                'effective_at' => $effective,
                'changed_by_id' => $admin->id,
                'changed_by_pubkey' => $admin->pubkey,
                'reason' => $reason,
                'parameters' => $changes,
                'tip_event_id' => $tip['id'],
                'nostr_event_id' => $event->id,
            ]);
        });
    }

    /**
     * The NIP ranges of each changeable parameter (ChainDraft::LIMITS; a
     * weight may be 0 to stop a game), for a game and mode or a share key
     * of the registry. A change may add a game or mode (NIP rev. 9.5: a
     * change "adds or replaces" a row): whatever mines after it needs a
     * daily limit for its share key, and a share in the genesis: the shares
     * are fixed at Block 0 (`season-chain-v2`), so a game whose share key
     * has none waits for the next season. The weights after it still halve
     * to the last era (ChainDraft::eraRefusal()).
     *
     * @param  array<string, mixed>  $changes
     *
     * @throws SeasonReleaseRefused
     */
    private function validateChanges(Season $season, array $changes): void
    {
        $limits = ChainDraft::LIMITS;
        $in = fn (mixed $value, string $limit, ?int $min = null): bool => is_int($value) && $value >= ($min ?? $limits[$limit][0]) && $value <= $limits[$limit][1];
        $current = $season->chainParameters()->inForceAt(CarbonImmutable::now());
        $registry = app(GameRegistry::class);
        $isShareKey = fn (mixed $key): bool => is_string($key) && (isset($current->groups[$key]) || ($registry->find($key) !== null && $current->shareKey($key) === $key));
        $ok = true;

        foreach ((array) ($changes['weights'] ?? []) as $key => $milli) {
            [$game, $mode] = array_pad(explode('/', (string) $key, 2), 2, '');
            $ok = $ok && $registry->mode($game, $mode) !== null && $in($milli, 'weight', 0);
        }

        foreach ((array) ($changes['daily'] ?? []) as $key => $blocks) {
            $ok = $ok && $isShareKey($key) && $in($blocks, 'daily');
        }

        if (isset($changes['pairlimit'])) {
            $pair = (array) $changes['pairlimit'];
            $ok = $ok && count($pair) === 2 && $in($pair[0] ?? null, 'pairlimit.day') && $in($pair[1] ?? null, 'pairlimit.season');
        }

        $ok = $ok && (! isset($changes['subtree']) || $in($changes['subtree'], 'subtree')) && (! isset($changes['moves']) || $in($changes['moves'], 'moves'))
            && (! isset($changes['subtree_pairlimit']) || $in($changes['subtree_pairlimit'], 'subtree_pairlimit'));

        // Rule 2 per game: only a game that counts its moves (chess, a board game) has a minimum.
        foreach ((array) ($changes['game_moves'] ?? []) as $game => $moves) {
            $ok = $ok && is_string($game) && ($game === 'chess' || $registry->isBoard($game)) && $in($moves, 'moves');
        }

        if (! $ok) {
            throw new SeasonReleaseRefused(__('A value is out of range. Check the limits next to each field.'));
        }

        $weights = array_replace($current->weights, (array) ($changes['weights'] ?? []));
        $daily = array_replace($current->daily, (array) ($changes['daily'] ?? []));

        foreach ($weights as $key => $milli) {
            $shareKey = $current->shareKey(explode('/', (string) $key, 2)[0]);

            if ($milli > 0 && ! isset($current->shares[$shareKey])) {
                // The board games' share group is plural: its own sentence.
                throw new SeasonReleaseRefused($shareKey === 'board-games'
                    ? __('Board games have no share in this season. The shares are fixed at Block 0, so they can mine from the next season on.')
                    : __(':game has no share in this season. The shares are fixed at Block 0, so it can mine from the next season on.', ['game' => ChainDraft::shareLabel($shareKey)]));
            }

            if ($milli > 0 && ! isset($daily[$shareKey])) {
                // The board games' share group is plural: its own sentence.
                throw new SeasonReleaseRefused($shareKey === 'board-games'
                    ? __('Board games mine, so they need a daily limit in the same change.')
                    : __(':game mines, so it needs a daily limit in the same change.', ['game' => ChainDraft::shareLabel($shareKey)]));
            }
        }

        $refusal = ChainDraft::eraRefusal($season->supply, $season->subsidy, $season->eras, $weights, $current->shares, $current->groups);

        if ($refusal !== null) {
            throw new SeasonReleaseRefused($refusal);
        }
    }

    /**
     * The newest block (or the genesis): its height and the id a `block` tag names.
     *
     * @return array{height: ?int, id: string}
     */
    public function tip(Season $season): array
    {
        $last = $season->attestations()->whereNotNull('height')->orderByDesc('height')->first();

        return $last === null ? ['height' => null, 'id' => $season->genesisId()] : ['height' => $last->height, 'id' => $last->event_id];
    }

    /**
     * Whole seconds, never before the previous attestation: the chain only
     * grows forward (BlockChain refuses anything older).
     */
    private function nextAttestationTime(Season $season): CarbonImmutable
    {
        $now = CarbonImmutable::createFromTimestamp(now()->getTimestamp());
        $latest = $season->attestations()->max('attested_at');

        if ($latest === null) {
            return $now;
        }

        $latest = CarbonImmutable::parse((string) $latest);

        return $now->lt($latest) ? $latest : $now;
    }

    /**
     * The block candidate of a series with a winner, or null (void, no winner).
     * Never for a chess team match: its only series attestation is the
     * whole-team forfeit or void, which is unrated and carries no block (NIP
     * "Draws, void and unrated attestations carry none"); its boards mine on
     * their own.
     */
    private function seriesCandidate(SeriesMatch $match, CarbonImmutable $attestedAt): ?Candidate
    {
        if ($match->isTeamMatch()) {
            return null;
        }

        if (! in_array($match->winner, SeriesMatch::SIDES, true) || $match->resolution === SeriesResolution::Void) {
            return null;
        }

        $roster = $this->roster($match);
        $winners = array_values(array_map(fn (array $entry): string => $entry['pubkey'], array_filter($roster, fn (array $entry): bool => $entry['side'] === $match->winner)));
        $losers = array_values(array_map(fn (array $entry): string => $entry['pubkey'], array_filter($roster, fn (array $entry): bool => $entry['side'] !== $match->winner)));
        // Rule 1 and 7 read the gate pinned at the accept, never live trust
        // facts (NIP "Nothing after the accept undoes the gate"). Without a
        // pin every player is unranked and nobody is connected: no block.
        $pin = GatePin::fromArray($match->gate_at_accept);
        $gatekeepers = $pin->gatekeepers ?? [(string) $match->createdBy?->pubkey, (string) $match->answeredBy?->pubkey];

        return new Candidate(
            $match->label(),
            'series:'.$match->id,
            $match->game,
            $match->game.'/'.$match->mode,
            $attestedAt,
            match ($match->resolution) {
                SeriesResolution::Confirmed => Resolution::Confirmed,
                SeriesResolution::Forfeit => Resolution::Forfeit,
                default => Resolution::Admin,
            },
            null,
            $winners,
            $losers,
            self::subjects($match)[$match->winner === 'challenger' ? 'challenger' : 'challenged'],
            [self::subjects($match)['challenger'], self::subjects($match)['challenged']],
            $gatekeepers,
            $pin->connected ?? false,
            $pin?->ranks([...$winners, ...$losers]) ?? [],
            $this->clans([...$winners, ...$losers], $match->clans_at_accept),
            $pin?->anchors([...$winners, ...$losers]) ?? [],
        );
    }

    /**
     * The roster the result counts: an admin decision's, else the latest
     * report's, as signed.
     *
     * @return list<array{user_id: int, pubkey: string, name: string, side: string, role: string}>
     */
    private function roster(SeriesMatch $match): array
    {
        return $match->countedRoster();
    }

    /**
     * Each player's clan address at the accept (stored on the series or game
     * then), null without a clan. A player the accept did not see has none:
     * a rated roster only lists players of the accept (SeriesService), and
     * the clan now is never read, so a clan change after the accept cannot
     * move a result in or out of rule 3.
     *
     * @param  list<string>  $pubkeys
     * @param  array<string, string>|null  $atAccept
     * @return array<string, ?string>
     */
    private function clans(array $pubkeys, ?array $atAccept): array
    {
        $clans = [];

        foreach ($pubkeys as $pubkey) {
            $clans[$pubkey] = $atAccept[$pubkey] ?? null;
        }

        return $clans;
    }

    /**
     * Every clan each player held from `$since` (a score window's start) to
     * now (audit F2): the clan they are in, and every clan they left since,
     * by account or pubkey, as TournamentInterest reads departures. Only
     * players with at least one clan; each list without repeats. A
     * departure without its address keeps the clan's id, so it still
     * matches nobody else's address but its own.
     *
     * @param  list<string>  $pubkeys
     * @param  array<string, string>  $now  pubkey => clan address now
     * @return array<string, list<string>>
     */
    private function clansHeldSince(array $pubkeys, array $now, CarbonImmutable $since): array
    {
        $held = [];

        foreach ($pubkeys as $pubkey) {
            if (isset($now[$pubkey])) {
                $held[$pubkey] = [$now[$pubkey]];
            }
        }

        $ids = User::query()->whereIn('pubkey', $pubkeys)->pluck('pubkey', 'id');
        $departures = ClanDeparture::query()->where('left_at', '>=', $since)
            ->where(fn ($query) => $query->whereIn('user_id', $ids->keys()->all())->orWhereIn('pubkey', $pubkeys))
            ->orderBy('id')->get();

        foreach ($departures as $departure) {
            $pubkey = (string) ($departure->pubkey ?? $ids->get((int) $departure->user_id) ?? '');
            $address = $departure->clan_address ?? Clan::query()->whereKey($departure->clan_id)->first()?->address() ?? 'clan-id:'.$departure->clan_id;

            if (in_array($pubkey, $pubkeys, true) && ! in_array($address, $held[$pubkey] ?? [], true)) {
                $held[$pubkey][] = $address;
            }
        }

        return $held;
    }

    /**
     * The `2154` of a series (NIP "League Attestation"), with the `trust` tag
     * and `gate` rows pinned at the accept.
     *
     * @param  list<string>|null  $block
     * @return list<list<string>>
     */
    private function seriesTags(SeriesMatch $match, Season $season, string $ladder, ?array $block): array
    {
        $tags = [];

        foreach ([$match->challengeEvent, $match->answerEvent] as $event) {
            if ($event !== null) {
                $tags[] = ['e', $event->event_id, '', $event->pubkey];
            }
        }

        // A chess team match decided as a whole (NIP rev. 9.22, "League Attestation": `e` for every event of the
        // chain): the league's record of every board that has one, in board order.
        if ($match->isTeamMatch()) {
            $records = ChessGame::query()->with('recordEvent')->where('series_match_id', $match->id)->whereNotNull('record_event_id')->orderBy('board')->get();

            foreach ($records as $game) {
                if ($game->recordEvent !== null) {
                    $tags[] = ['e', $game->recordEvent->event_id, '', $game->recordEvent->pubkey];
                }
            }
        }

        foreach ($match->reports as $report) {
            foreach ([$report->event, $report->responseEvent] as $event) {
                if ($event !== null) {
                    $tags[] = ['e', $event->event_id, '', $event->pubkey];
                }
            }
        }

        $tags[] = ['a', $ladder, ''];

        // A roster side (a tournament's RL 1v1 player, P8b) has no lineup: its players are the `p` roster.
        foreach (['challenger' => $match->challenger_lineup_address, 'challenged' => $match->challenged_lineup_address] as $side => $address) {
            if ($address !== '') {
                $tags[] = ['a', $address, '', $side];
            }
        }

        foreach ($this->roster($match) as $entry) {
            $tags[] = ['p', $entry['pubkey'], '', $entry['side'], $entry['role']];
        }

        foreach ($match->result_games ?? [] as $index => $game) {
            $score = ['score', (string) ($index + 1), $game['winner']];

            if ($game['challenger'] !== null && $game['challenged'] !== null) {
                $score[] = (string) $game['challenger'];
                $score[] = (string) $game['challenged'];
            }

            $tags[] = $score;
        }

        $tags[] = ['resolution', $match->resolution->value];
        $tags[] = ['winner', (string) $match->winner];

        $subjects = self::subjects($match);
        $entities = [];
        // A player subject (`user:<id>`) is named by its pubkey, as on a player ladder: the one the
        // counted roster or the pin recorded, so a deleted account keeps its entity (F3 class).
        $pubkeys = [];
        $pinnedSides = GatePin::fromArray($match->gate_at_accept)->sides ?? [];

        foreach ([...($pinnedSides['challenger'] ?? []), ...($pinnedSides['challenged'] ?? []), ...$this->roster($match)] as $entry) {
            $pubkeys[(int) $entry['user_id']] = (string) $entry['pubkey'];
        }

        foreach (['challenger' => $match->challenger_lineup_address, 'challenged' => $match->challenged_lineup_address] as $side => $address) {
            $userId = str_starts_with($subjects[$side], 'user:') ? (int) substr($subjects[$side], 5) : null;
            $entities[$subjects[$side]] = $userId === null ? $address
                : ($pubkeys[$userId] ?? (string) User::query()->whereKey($userId)->value('pubkey'));
        }
        $changes = RatingChange::query()->with('rating')->where('source', RatingChange::SERIES)->where('source_id', $match->id)->orderBy('id')->get();

        foreach ($changes as $change) {
            $subject = $change->rating->subject;

            if (isset($entities[$subject])) {
                $tags[] = ['elo', $entities[$subject], (string) $change->before, (string) $change->after];
            }
        }

        $previous = $season->attestations()->where('ladder_address', $ladder)->orderByDesc('id')->value('event_id');

        if (is_string($previous)) {
            $tags[] = ['prev', $previous];
        }

        $tags[] = ['match', (string) $match->number];

        foreach (GatePin::fromArray($match->gate_at_accept)?->tags(array_column($this->roster($match), 'pubkey')) ?? [] as $tag) {
            $tags[] = $tag;
        }

        foreach ($this->clans(array_column($this->roster($match), 'pubkey'), $match->clans_at_accept) as $pubkey => $clan) {
            if ($clan !== null) {
                $tags[] = ['clan', $pubkey, $clan];
            }
        }

        array_push($tags, ...$this->tournamentTags($match->tournament_match_id));

        if ($block !== null) {
            $tags[] = $block;
        }

        $tags[] = ['alt', "Esports league attestation: match #{$match->number}, {$match->game} {$match->mode}, ".($match->resolution->value)];

        return $tags;
    }

    /**
     * The two rated entities of a series, as RatingService rates them: the
     * players of a 1v1 (player ladder), else pinned at a rated accept, else
     * the lineups it names now.
     *
     * @return array{challenger: string, challenged: string}
     */
    private static function subjects(SeriesMatch $match): array
    {
        // The same entities the rating moved (a 1v1 player, a pinned or current lineup).
        return RatingService::seriesSubjects($match)
            ?? ['challenger' => 'lineup:'.$match->challenger_lineup_id, 'challenged' => 'lineup:'.$match->challenged_lineup_id];
    }

    /**
     * The tournament `a` of an attestation whose match a tournament paired
     * (NIP rev. 4), and for a result the tournament directors entered the
     * `entered-by` tag with the director's pubkey (open question 11, proposal
     * of the plan; for the nostr-specialist to confirm).
     *
     * @return list<list<string>>
     */
    private function tournamentTags(?int $tournamentMatchId): array
    {
        $match = $tournamentMatchId === null ? null : TournamentMatch::query()->with('tournament.event')->find($tournamentMatchId);

        if ($match === null) {
            return [];
        }

        $tags = [];
        $address = $match->tournament->address();

        if ($address === null) {
            return [];
        }

        $tags[] = ['a', $address, ''];

        // NIP rev. 7: `entered-by` only next to the tournament `a`.
        if ($match->isDirectorResult()) {
            $pubkey = User::query()->whereKey((int) ($match->result['corrected']['user_id'] ?? $match->result['user_id'] ?? 0))->value('pubkey');

            if (is_string($pubkey)) {
                $tags[] = ['entered-by', $pubkey];
            }
        }

        return $tags;
    }

    /** NIP: with `admin`, `forfeit` or `void` the content states the public reason. */
    private function publicReason(SeriesMatch $match): string
    {
        return $match->resolution === SeriesResolution::Confirmed ? '' : (string) $match->resolution_reason;
    }
}
