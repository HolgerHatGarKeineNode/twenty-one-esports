<?php

namespace App\Support\Pages;

use App\Enums\TournamentFormat;
use App\Games\Blockfill;
use App\Games\Blockli;
use App\Games\BlockliGo;
use App\Games\Blockspace;
use App\Games\BoardGame;
use App\Games\GameMode;
use App\Games\GameRegistry;
use App\Games\Go;
use App\Games\Go13;
use App\Games\Go19;
use App\Games\Go9;
use App\Games\Hyperbitcoinization;
use App\Games\NineMensMorris;
use App\Games\ProofOfPong;
use App\Games\TrackmaniaNationsForever;
use App\Models\Tournament;
use App\Support\Badges\BadgeCopy;
use App\Support\Board\BlockliGoRules;
use App\Support\Board\BlockliRules;
use App\Support\Board\BlockspaceRules;
use App\Support\Board\CheckersRules;
use App\Support\Board\GoRules;
use App\Support\Board\NineMensMorrisRules;
use App\Support\Chess\ChessModes;
use App\Support\Chess\ChessTeamMatches;
use App\Support\FairPlay\FairPlay;
use App\Support\GameNames;
use App\Support\Hyper\HyperGame;
use App\Support\Hyper\HyperMap;
use App\Support\Pong\PongRules;
use App\Support\PreSeason;
use App\Support\Prizes\PrizePool;
use App\Support\Rating\RatingSettings;
use App\Support\Scores\ScorePoints;
use App\Support\SeasonChain\ChainDraft;
use App\Support\SeasonChain\ChainOverview;
use App\Support\SeasonChain\RatedTrustGate;
use App\Support\SeasonChain\SeasonRelease;
use App\Support\SeasonChain\Seasons;
use App\Support\Series\Ladders;
use App\Support\Series\LobbyRules;
use App\Support\Settings\LeagueSettings;
use App\Support\Stacker\BlockfillRules;
use App\Support\Tournaments\CasualCups;
use App\Support\Tournaments\FormatOptions;
use App\Support\Tournaments\Lobbies;
use App\Support\Tournaments\NoShowDisqualifier;
use App\Support\Tournaments\TournamentDeadlines;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Every sentence of the rules page (P28, /rules) in one place, so its
 * wording can be reviewed and translated here and nowhere else. Every
 * number comes from the config or the code that applies it, read at render
 * time: the page states what the league does today and cannot drift from
 * it. Short sentences; no promises of what may come.
 *
 * A section: `id` (the anchor), `title`, `lead` (one sentence), and any of
 * `facts` (label and value, the numbers at a glance), `items` (the rules
 * as short sentences), `table` (head and rows) and `links` (label and URL
 * into the pages where the rule applies).
 *
 * @phpstan-type Section array{id: string, title: string, nav?: string, game?: string, lead: string, facts?: list<array{0: string, 1: string}>, items?: list<string>, table?: array{head: list<string>, rows: list<list<string>>, covers?: list<string>}, links?: list<array{0: string, 1: string}>}
 */
final class RulesPage
{
    /**
     * @return list<Section>
     */
    public static function sections(): array
    {
        return [
            self::league(),
            self::chain(),
            self::games(),
            self::casual(),
            self::chess(),
            self::teamMatches(),
            self::series(),
            ...self::ageOfEmpires2(),
            ...self::hyperbitcoinization(),
            ...self::proofOfPong(),
            ...self::blockfill(),
            ...self::tmnf(),
            ...self::scoreGames(),
            // Nine Men's Morris and Checkers last, as on every surface (user 2026-10-03).
            ...self::nineMensMorris(),
            ...self::checkers(),
            ...self::blockli(),
            ...self::blockliGo(),
            ...self::blockspace(),
            ...self::go(),
            self::tournaments(),
            self::cups(),
            self::prizes(),
            self::fairPlay(),
            self::chat(),
            ...self::music(),
        ];
    }

    /** "5 minutes", "2 hours", "3 days": a duration in the unit it is set in. */
    public static function minutes(int $minutes, ?string $locale = null): string
    {
        return match (true) {
            $minutes > 0 && $minutes % 1440 === 0 => trans_choice(':count day|:count days', intdiv($minutes, 1440), [], $locale),
            $minutes > 0 && $minutes % 60 === 0 => trans_choice(':count hour|:count hours', intdiv($minutes, 60), [], $locale),
            default => trans_choice(':count minute|:count minutes', $minutes, [], $locale),
        };
    }

    /**
     * "1 day" for 1920 minutes, "23 hours" for 1439: a time left in its
     * largest whole unit, rounded down, worded as {@see minutes()}.
     */
    public static function largestUnit(int $minutes, ?string $locale = null): string
    {
        $unit = match (true) {
            $minutes >= 1440 => 1440,
            $minutes >= 60 => 60,
            default => 1,
        };

        return self::minutes(intdiv($minutes, $unit) * $unit, $locale);
    }

    public static function seconds(int $seconds): string
    {
        return $seconds % 60 === 0 ? self::minutes(intdiv($seconds, 60)) : trans_choice(':count second|:count seconds', $seconds);
    }

    /**
     * @return Section
     */
    private static function league(): array
    {
        $season = Ladders::season();
        $rating = RatingSettings::inForce()['rating'];

        return [
            'id' => 'league',
            'title' => __('Casual and rated'),
            'lead' => $season === null
                ? __('Right now no season is live, so every match is casual.')
                : __(':season is live: rated matches count for its ladders.', ['season' => BadgeCopy::season($season)]),
            'facts' => [
                [__('Start rating'), (string) $rating['start']],
                [__('Rating change (K)'), (string) $rating['k']],
                [__('K for the first :count results', ['count' => $rating['provisional']]), (string) $rating['provisional_k']],
                [__('Trust rank for rated play'), (string) RatedTrustGate::minimum()],
            ],
            'items' => [
                __('Casual matches move only the casual rating. They never count for a season, a rank, Block Height or Clan Hashrate.'),
                __('Rated play opens with Block 0, the start of a season. Before Block 0 and between seasons every match is casual.'),
                __('A match stays what it was when it started: casual stays casual, even if it ends in a season.'),
                __('Rated play needs a Trusted account. Your trust rises when members or Trusted players list you as an opponent.'),
                __('The same two opponents count for a rated ladder at most :count times a day.', ['count' => (int) $rating['daily_pair_limit']]),
            ],
            'links' => [[__('The season and mining'), route('mining')], [__('How results are verified'), route('protocol')]],
        ];
    }

    /**
     * The season chain as it stands: the live season's genesis and rules in
     * force, else the board's draft for the next Block 0 (ChainDraft, P43).
     * The supply is the most that is paid out after the season, never money
     * held now (user decision 2026-09-28); before the board saved a draft it
     * is not named.
     *
     * @return Section
     */
    private static function chain(): array
    {
        $live = Seasons::live();
        $draft = ChainDraft::current();
        $rules = ChainDraft::inForce();
        $supply = $live->supply ?? PreSeason::potSats();
        $subsidy = $live->subsidy ?? $draft['subsidy'];
        $eras = $live->eras ?? $draft['eras'];
        $facts = [];

        if ($supply !== null) {
            $facts[] = [__('Supply, the most paid out after the season'), __(':sats sats', ['sats' => PreSeason::formatSats($supply)])];
        }

        $facts[] = [__('Reward per win in era 1, at weight 1'), __(':sats sats', ['sats' => PreSeason::formatSats($subsidy)])];
        $facts[] = [__('Eras'), (string) $eras];
        $facts[] = [__('Minimum moves (chess, board games)'), (string) $rules->moves];
        $rows = [];

        foreach ($rules->weights as $key => $milli) {
            [$game] = explode('/', $key, 2);
            $rows[] = [ChainOverview::keyLabel($key), SeasonRelease::factor($milli), ($rules->shares[$rules->shareKey($game)] ?? 0).' %', (string) ($rules->daily[$rules->shareKey($game)] ?? '–')];
        }

        return [
            'id' => 'season-chain',
            'title' => __('Mining'),
            'lead' => $live === null
                ? __('Before Block 0 these are the values the board plans for the next season. Block 0 fixes them.')
                : __('Every fair rated win of the live season mines a block. These are the values in force.'),
            'facts' => $facts,
            'table' => ['head' => [__('Game and mode'), __('Weight'), __('Share of the supply'), __('Blocks per player a day')], 'rows' => $rows],
            'items' => [
                __('The halving: the reward of a game halves each time that game has mined half of what its share still holds, by sats mined and never by a date. The sats are paid once, after the season review, to the Lightning address of each player.'),
                // The board games' share group only while one of them is switched on (plan "Mühle und Dame", P6).
                app(GameRegistry::class)->boards() === []
                    ? __('A game and mode without a weight does not mine. Both EA Sports FC editions share one share and one daily limit.')
                    : __("A game and mode without a weight does not mine. Both EA Sports FC editions share one share and one daily limit, and so do the board games nine men's morris and checkers."),
                __('The board can change weights, shares and limits during a season; a change only counts for blocks after it.'),
            ],
            'links' => [[__('The season and mining'), route('mining.chain')]],
        ];
    }

    /**
     * @return Section
     */
    private static function games(): array
    {
        $rows = [];
        // Each row's game, for its cover in the first cell (P53: the table read as text only).
        $covers = [];

        // The games with a ladder and series; a score game (plan "AoE2 und Trackmania", P4) has neither.
        foreach (app(GameRegistry::class)->versus() as $game) {
            foreach ($game->modes() as $mode) {
                /** @var GameMode $mode */
                $covers[] = $game->slug();
                $rows[] = [
                    GameNames::game($game->slug()),
                    __($mode->name),
                    $mode->bestOf === [] ? __('one game') : __('best of :list', ['list' => implode(' / ', $mode->bestOf)]),
                    $mode->rates === 'player' ? __('players') : __('clan lineups'),
                ];
            }
        }

        return [
            'id' => 'games',
            'title' => __('Games and modes'),
            'lead' => __('Each game and mode has its own ladder.'),
            'table' => ['head' => [__('Game'), __('Mode'), __('Series'), __('Ladder of')], 'rows' => $rows, 'covers' => $covers],
            'items' => [
                __('Clan lineups play the team modes. The captain picks who plays each series.'),
                __('A series ends as soon as one side has won the majority of its games.'),
            ],
            'links' => [[__('All games and modes'), route('play')], [__('Ladders'), route('ladder.show', ['chess', ChessModes::DEFAULT])]],
        ];
    }

    /**
     * @return Section
     */
    private static function casual(): array
    {
        $c = (array) LeagueSettings::get('esports.casual');
        $games = implode(', ', array_map(GameNames::game(...), (array) $c['games']));
        $excluded = collect((array) $c['crossplay_excluded'])->filter()->map(fn (array $platforms, string $game) => GameNames::game($game).': '.implode(', ', $platforms))->implode('; ');

        return [
            'id' => 'casual-1v1',
            'title' => __('Casual 1v1'),
            'lead' => __('A quick match without a clan in :games. Always casual.', ['games' => $games]),
            'facts' => [
                [__('Press Ready'), self::seconds((int) $c['ready_seconds'])],
                [__('Host shares the lobby'), self::minutes((int) $c['lobby_minutes'])],
                [__('Guest joins'), self::minutes((int) $c['join_minutes'])],
                [__('Answer a no-show claim'), self::minutes((int) $c['contest_minutes'])],
                [__('Report the result'), self::minutes((int) $c['report_minutes'])],
                [__('Answer the report'), self::minutes((int) $c['confirm_minutes'])],
            ],
            'items' => [
                __('Find an opponent, or invite a player who is looking to play. An invite stays open for :time.', ['time' => self::seconds((int) $c['invite_seconds'])]),
                __('You pair with the same platform, or with any platform when both allow crossplay. Never cross-platform: :list.', ['list' => $excluded]),
                __('Both press Ready in time, or the match is off. The one who was ready searches again, first in line.'),
                __('The host is drawn. The host shares the lobby (Rocket League, Age of Empires II) or the EA ID (EA FC) in the encrypted match chat. The league never sees it.'),
                __('The clock of each step runs from the step before. When the other side misses its step, you can claim a no-show; unanswered, it is a forfeit.'),
                __('Nobody reports: the match is void. A report nobody answers is confirmed by the league.'),
                __(':count forfeited no-shows within :hours pause casual 1v1 for :minutes.', ['count' => (int) $c['lock']['noshows'], 'hours' => self::minutes((int) $c['lock']['window_hours'] * 60), 'minutes' => self::minutes((int) $c['lock']['minutes'])]),
                __('A scheduled 1v1 names 1 to 3 times. The check-in opens :before before the start and closes :after after it; a side not checked in forfeits.', ['before' => self::minutes((int) $c['checkin_before_minutes']), 'after' => self::minutes((int) $c['checkin_after_minutes'])]),
                __('You can send :total scheduled challenges a day, :each to the same player.', ['total' => (int) $c['challenges_per_day'], 'each' => (int) $c['challenges_per_recipient_per_day']]),
                __('After a result the room offers a rematch for :time.', ['time' => self::minutes((int) $c['rematch_minutes'])]),
            ],
            'links' => [[__('Play 1v1 casual'), route('play')], [__('Schedule a 1v1'), route('challenges.casual')]],
        ];
    }

    /**
     * @return Section
     */
    private static function chess(): array
    {
        $c = (array) config('esports.chess');

        return [
            'id' => 'chess',
            'title' => __('Chess'),
            // Every chess mode from the registry (plan "Schach Rapid und Clan", P3): "Rapid 10+5, Blitz 5+3 live, or daily chess …".
            'lead' => __(':modes live, or daily chess with one move a day. Each mode has its own Elo.', ['modes' => implode(', ', array_map(ChessModes::label(...), ChessModes::live()))]),
            'facts' => [
                [__('First move'), self::seconds((int) $c['first_move_seconds'])],
                [__('Claim after a disconnect'), self::seconds((int) $c['disconnect_claim_seconds'])],
                [__('Answer a daily challenge'), self::minutes((int) $c['challenge_hours'] * 60)],
                [__('Live invite open'), self::seconds((int) $c['invite_seconds'])],
                [__('Switch hint after'), self::seconds((int) $c['queue']['switch_hint_seconds'])],
            ],
            'items' => [
                __('Each side makes its first move within the time above, or the game is aborted. In a tournament a missed first move loses by forfeit.'),
                __('A daily game gives the side to move one day. A missed day loses on time; before both first moves it aborts the game.'),
                __('If your opponent stays disconnected from a running live game, you can claim the win after the time above.'),
                __('The live queue starts near your rating and widens the range by :step every :seconds.', ['step' => (int) $c['queue']['range']['step'], 'seconds' => self::seconds((int) $c['queue']['range']['every_seconds'])]),
                __('The queue pairs only players who search the same mode. "Either" searches every live mode and takes the first opponent who fits; after the time above alone you see who searches another mode.'),
                __('You can send :total daily challenges a day, :each to the same player.', ['total' => (int) $c['challenges_per_day'], 'each' => (int) $c['challenges_per_recipient_per_day']]),
            ],
            'links' => [[__('Chess'), route('chess.lobby')]],
        ];
    }

    /**
     * Clan team matches in chess (plan "Schach Rapid und Clan", P6; NIP rev.
     * 9.22): rapid only, 2 or 3 boards, the lineup lock, the board order, the
     * first-move window with its floor on a late start, board forfeit and
     * void, the team draw, friendlies and the pair limit; every number from
     * config (App\Support\Chess\ChessTeamMatches). Blockli plays them by the
     * same rules while it is switched on (NIP rev. 9.25): one more sentence;
     * so does Go, in rapid on each size switched on (NIP rev. 9.28).
     *
     * @return Section
     */
    private static function teamMatches(): array
    {
        $lock = ChessTeamMatches::lockMinutes();
        $teamModes = app(GameRegistry::class)->teamMatchModes();
        $blockli = in_array('rapid', $teamModes[Blockli::SLUG] ?? [], true);
        // Blockli Go (2026-12-07) as Blockli: White moves first, one rapid lineup.
        $blockliGo = in_array('rapid', $teamModes[BlockliGo::SLUG] ?? [], true);
        // Go (NIP rev. 9.28): a size switched on plays them in rapid, each size with its own lineup and ladder.
        $mode = ['mode' => ChessModes::label('rapid')];
        // Go 19 x 19 rapid runs 15+10, so with Go the lead says "rapid" and the Go sentence names every size's clock.
        $goSlugs = collect([Go9::SLUG, Go13::SLUG, Go19::SLUG])->filter(fn (string $slug): bool => in_array('rapid', $teamModes[$slug] ?? [], true));
        $goMode = ['mode' => ChessModes::short('rapid')];
        $goClocks = $goSlugs->map(fn (string $slug): string => GameNames::game($slug).' '.Str::after(GameNames::mode($slug, 'rapid'), ' '))->join(', ');
        $go = $goSlugs->isNotEmpty();

        return [
            'id' => 'clan-team-match',
            'title' => __('Clan team match'),
            'lead' => match (true) {
                // With Blockli Go every game that plays them is listed: chess, Blockli, Blockli Go, Go.
                $blockliGo => __('Two clans play :games on 2 or 3 boards at the same time, all in :mode. The board points decide the team match.', [
                    'games' => self::orList([__('chess'), ...($blockli ? [GameNames::game(Blockli::SLUG)] : []), GameNames::game(BlockliGo::SLUG), ...($go ? ['Go'] : [])]),
                    ...($go ? $goMode : $mode),
                ]),
                $blockli && $go => __('Two clans play chess, Blockli or Go on 2 or 3 boards at the same time, all in :mode. The board points decide the team match.', $goMode),
                $go => __('Two clans play chess or Go on 2 or 3 boards at the same time, all in :mode. The board points decide the team match.', $goMode),
                $blockli => __('Two clans play chess or Blockli on 2 or 3 boards at the same time, all in :mode. The board points decide the team match.', $mode),
                default => __('Two clans play chess on 2 or 3 boards at the same time, all in :mode. The board points decide the team match.', $mode),
            },
            'facts' => [
                [__('Boards'), '2 / 3'],
                [__('Lineup lock'), __(':time before the start', ['time' => self::minutes($lock)])],
                [__('First move per board'), self::seconds(ChessTeamMatches::firstMoveSeconds())],
                [__('Rated team matches per clan pair'), __('1 per :time', ['time' => self::minutes((int) config('esports.team_matches.rated_pair_days', 7) * 1440)])],
            ],
            'items' => [
                __('Team matches are played in rapid only. The challenging captain picks 2 or 3 boards.'),
                __('Each captain names one player per board until :time before the start. A clan without a full lineup at the lock loses the whole team match by forfeit; if neither clan named one, it is void.', ['time' => self::minutes($lock)]),
                $go
                    ? __('At the lock the league orders each side by rapid Elo: the strongest player plays board 1. In chess and Blockli the challenging clan has White on boards 1 and 3.')
                    : __('At the lock the league orders each side by rapid Elo: the strongest player plays board 1. The challenging clan has White on boards 1 and 3.'),
                __('Every board starts on its own at the agreed time. The side to move has :seconds for the first move, or loses that board by forfeit. A board the league starts late still gives at least :floor from its actual start.', ['seconds' => self::seconds(ChessTeamMatches::firstMoveSeconds()), 'floor' => self::seconds(ChessTeamMatches::lateStartFloorSeconds())]),
                __('A board forfeit counts one point for the side that showed up. A board where neither side moved is void and counts for nobody.'),
                __('A win is 1 point, a draw ½. The clan with more board points wins the team match and its +5 hashrate bonus. Equal points are a team draw: each clan keeps the hashrate of its boards, without a bonus.'),
                __('In a rated team match every board is a rated solo game on the rapid ladder. A friendly is unrated and earns no hashrate.'),
                __('Two clans play one rated team match per :time. Friendlies are not limited.', ['time' => self::minutes((int) config('esports.team_matches.rated_pair_days', 7) * 1440)]),
                __('From the lock until the end the named players cannot start any other game.'),
                ...($blockli ? [__('Blockli team matches follow the same rules with a Blockli rapid lineup: the boards are ordered by Blockli rapid Elo, the challenging clan has the first move on boards 1 and 3, and in a rated team match every board is a rated solo game on the Blockli rapid ladder.')] : []),
                ...($blockliGo ? [__('Blockli Go team matches follow the same rules with a Blockli Go rapid lineup: the boards are ordered by Blockli Go rapid Elo, the challenging clan has the first move on boards 1 and 3, and in a rated team match every board is a rated solo game on the Blockli Go rapid ladder. Whether a board has the block breaker follows the league\'s default.')] : []),
                ...($go ? [__('Go team matches follow the same rules with one rapid lineup per board size, each board on that size\'s rapid clock (:clocks): the boards are ordered by that size\'s rapid Elo, the challenging clan has the first move, Black, on boards 1 and 3, and in a rated team match every board is a rated solo game on that size\'s rapid ladder.', ['clocks' => $goClocks])] : []),
            ],
            'links' => [[__('Clans'), route('clans.index')], [__('Matches'), route('matches.index', ['game' => 'team'])]],
        ];
    }

    /**
     * Hyperbitcoinization (plan "Hyperbitcoinization", P6), only while it is switched on: the goal, the three phases of
     * a turn, the units, the event cards, teams and the season, every number read from the rules core
     * (HyperGame, HyperMap) and `esports.hyper`. The full help is in the match (the ? button, key H).
     *
     * @return list<Section>
     */
    private static function hyperbitcoinization(): array
    {
        if (app(GameRegistry::class)->find(Hyperbitcoinization::SLUG) === null) {
            return [];
        }

        $c = (array) config('esports.hyper');
        $points = [];

        foreach ((array) ($c['season_points'] ?? []) as $seats => $row) {
            $points[] = [trans_choice(':count player|:count players', (int) $seats), implode(' · ', array_map(intval(...), (array) $row))];
        }

        $cards = array_map(fn (array $card): string => $card[0].': '.$card[1], [
            [__('Money Printer'), __('+8 free plebs. Next round everyone pays 50 % more per pleb.')],
            [__('51% Attack'), __('Take a neighbouring territory with at most 3 units without rolling.')],
            ['Lost Keys', __('The richest opponent loses 30 % of their sats.')],
            ['Diamond Hands', __('One of your territories defends with +1 until your next turn.')],
            [__('El Salvador Move'), __('Coin flip: your sats +25 % or −25 %.')],
            ['Exit Scam', __('An enemy central bank loses 2 units.')],
            [__('Pizza Day'), __('You lose 10 % of your sats but get 3 free plebs.')],
            [__('Lagarde’s Crystal Ball'), __('+3 fiat and a look at the next card.')],
            ['Buy the Dip', __('Plebs cost half this turn.')],
            ['Not Your Keys', __('An enemy territory with exactly 1 unit turns neutral.')],
        ]);

        return [[
            'id' => Hyperbitcoinization::SLUG,
            'title' => GameNames::game(Hyperbitcoinization::SLUG),
            'game' => Hyperbitcoinization::SLUG,
            'lead' => __('Risk with currency spaces: topple the central banks, take the map, collect sats as loot. Sats are game points, nobody pays anything.'),
            'facts' => [
                [__('Players'), '2–6'],
                [__('Territories'), (string) HyperMap::COUNT],
                [__('Currency spaces'), (string) count(HyperMap::ZONE_KEYS)],
                [__('Factions'), (string) count(HyperGame::FACTIONS)],
                [__('Live turn'), self::seconds((int) ($c['turn_seconds'] ?? 90))],
                [__('Correspondence turn'), self::minutes(60 * (int) ($c['correspondence_hours'] ?? 24))],
            ],
            'table' => [
                'head' => [__('Phase'), __('What you do')],
                'rows' => [
                    [__('Recruit'), __('Fiat comes from territories and central banks. Buy plebs and place them. Leftover fiat is eaten by inflation.')],
                    [__('Attack'), __('Tap a glowing territory, then a pulsing neighbour. You see the odds before the roll.')],
                    [__('Fortify'), __('Move troops once per turn into a neighbouring territory of yours, then end the turn.')],
                    [__('How to win'), __('Knock everyone out, or hold the most central banks at the round limit. Sats are loot: they buy maxis and ASICs and are credited to you.')],
                ],
            ],
            'items' => [
                __('Units: a Fiat pleb costs 1 fiat (more in inflation), a Bitcoin maxi :maxi M sats and adds 1 to the defence, an ASIC rig :asic M sats and adds 1 to the attack and cracks a central bank\'s defence.', ['maxi' => HyperGame::UNIT_SATS['maxi'], 'asic' => HyperGame::UNIT_SATS['asic']]),
                __('A central bank defends with +1, Swiss territory always. Holding a whole currency space gives its bonus: more fiat, cheaper plebs or more defence.'),
                __('Event cards (up to :max in hand): :cards.', ['max' => HyperGame::HAND_MAX, 'cards' => implode('; ', $cards)]),
                __('The six factions (Bitcoiner, Fed, ECB, Goldbug, Shitcoiner, Nocoiner) play by the same rules; later seats start with a few extra plebs, so every seat wins about as often.'),
                __('Clan against clan: 2v2 or 3v3, seats alternate between the clans. Teammates never attack each other; the last team standing, or the team with the most central banks at the round limit, wins.'),
                __('In a live season a match without bots is rated unless it was opened as a friendly match. Everyone for themselves scores points by place, 1v1 and team matches move the season Elo.'),
                __('Leaving a rated match, or letting :count turns in a row run out, forfeits it: a bot plays the seat on, you take the last place, 0 points, and your Elo counts it as a loss.', ['count' => (int) ($c['takeover_timeouts'] ?? 3)]),
                __('In a match the ? button (key H) explains every control.'),
            ],
            'links' => [[__('Open the lobby'), route('hyper.index')], [__('Season ladder'), route('hyper.ladder')]],
        ], [
            'id' => Hyperbitcoinization::SLUG.'-points',
            'title' => __('Hyperbitcoinization season points'),
            // The sidebar names it under "Hyperbitcoinization", the entry right above: "Season-Punkte" holds one line in 224 px.
            'nav' => __('Season points'),
            'lead' => __('Points of a rated match of everyone for themselves, by place.'),
            'table' => ['head' => [__('Table'), __('Places 1, 2, 3 …')], 'rows' => $points],
        ]];
    }

    /**
     * Proof of Pong (plan "Proof of Pong", P4), only while it is switched on: the scoring, the meme events, live 1v1
     * and its Elo, every number read from `esports.pong`.
     *
     * @return list<Section>
     */
    private static function proofOfPong(): array
    {
        if (app(GameRegistry::class)->find(ProofOfPong::SLUG) === null) {
            return [];
        }

        $c = (array) config('esports.pong');
        $points = (int) ($c['points_to_win'] ?? ProofOfPong::POINTS_TO_WIN);
        $winBy = (int) ($c['win_by'] ?? ProofOfPong::WIN_BY);

        return [[
            'id' => ProofOfPong::SLUG,
            'title' => GameNames::game(ProofOfPong::SLUG),
            'game' => ProofOfPong::SLUG,
            'lead' => __('Classic Pong in Bitcoin meme culture: pick a figure as your paddle and play a bot or a live 1v1 for Elo.'),
            'facts' => [
                [__('Points to win'), (string) $points],
                [__('Lead needed'), (string) $winBy],
                [__('Meme events in every :count rallies', ['count' => (int) ($c['event_block_rallies'] ?? 21)]), (string) count(PongRules::EVENTS)],
                [__('Invite open'), self::seconds((int) ($c['invite_seconds'] ?? 120))],
                [__('Back in time'), self::seconds((int) ($c['forfeit_seconds'] ?? 30))],
            ],
            'table' => [
                'head' => [__('Meme event'), __('What happens')],
                'rows' => [
                    [__('Halving'), __('The ball is half the size, its point counts double.')],
                    [__('Brrr'), __('The ball flies faster.')],
                    [__('Pizza Day'), __('Two balls at once.')],
                    [__('Difficulty Adjustment'), __('Both paddles are shorter.')],
                    [__('Taxation is Theft'), __('A tax office patrols the centre line; the ball bounces off it.')],
                    [__('Capital Controls'), __('A border wall with a moving gap; hit the wall and the ball comes back.')],
                    [__('Few understand'), __('The ball is invisible in the middle of the field.')],
                    [__('Proof of Work'), __('Each of your hits makes your paddle longer.')],
                    [__('Job Centre – Please wait'), __('At the centre line the ball draws a number and waits a second.')],
                ],
            ],
            'items' => [
                __('A game goes to :points points. At :tie all it goes on until one side is :lead points ahead.', ['points' => $points, 'tie' => $points - 1, 'lead' => $winBy]),
                __('A meme event is announced and the same for both sides; it never decides by chance.'),
                __('Invite a player who is looking to play. The match starts once both of you opened it; nobody served within :time, it is called off.', ['time' => self::seconds((int) ($c['start_seconds'] ?? 60))]),
                __('The server checks every hit. A player gone for more than :time loses the match.', ['time' => self::seconds((int) ($c['forfeit_seconds'] ?? 30))]),
                __('A live match between two players moves both players\' Elo. Games against a bot are practice and count for nothing.'),
                __('Proof of Pong mines no block and has no season: its Elo ladder is permanent.'),
                __('The background music is Blockfill\'s shuffled MIDI playlist; every track with its author and license is listed under Music.'),
            ],
            // Only while routed: a route table cached with the switch off has neither page.
            'links' => Route::has('pong.index') && Route::has('pong.ladder') ? [[__('Open the lobby'), route('pong.index')], [__('Elo ladder'), route('pong.ladder')]] : [],
        ]];
    }

    /**
     * Checkers by German rules (plan "Mühle und Dame", P4), once it is
     * playable: the variant chosen where German rule texts differ is in
     * App\Support\Board\CheckersRules.
     *
     * @return list<Section>
     */
    private static function checkers(): array
    {
        if (app(GameRegistry::class)->find('checkers') === null) {
            return [];
        }

        return [[
            'id' => 'checkers',
            'title' => __('Checkers'),
            'lead' => __('German rules on 8 × 8: men step diagonally forward, kings fly.'),
            'facts' => [
                // Correspondence only (user, 2026-10-07: fast modes are for chess).
                [__('Time control'), __('1 move a day')],
            ],
            'items' => [
                __('White moves first. Men step one square diagonally forward and capture forward and backward.'),
                __('Capturing is compulsory. A capture goes on as long as the piece can capture again, and the whole chain is one move.'),
                __('With several ways to capture you choose freely: neither the most pieces nor a king comes first.'),
                __('A man that reaches the far rank becomes a king. Reaching it by a capture ends the move there.'),
                __('A king moves any distance along a diagonal. It captures a single piece from any distance and lands on the square directly behind it.'),
                __('Captured pieces leave the board after the move, so no piece is jumped twice.'),
                __('You lose when you have no piece or no move left.'),
                __('A draw by agreement, by the same position with the same side to move for the third time, or after :moves moves of each side with only kings moving and nothing captured.', ['moves' => intdiv(CheckersRules::QUIET_PLY_LIMIT, 2)]),
                __('Squares are named as in chess, a1 in White\'s bottom left corner. A step reads c3-d4, a capture c3xe5xc7.'),
                ...self::takeBack(),
                self::correspondence(),
                __('Every game ends: men only step forward and every capture takes pieces off, so the quiet moves above run out.'),
            ],
        ]];
    }

    /**
     * Blockli, a race with blocks on 9 x 9 (Quoridor-type rules), only while
     * it is switched on: the rules of BlockliRules, its numbers read from there.
     *
     * @return list<Section>
     */
    private static function blockli(): array
    {
        if (app(GameRegistry::class)->find(Blockli::SLUG) === null) {
            return [];
        }

        return [[
            'id' => Blockli::SLUG,
            'title' => GameNames::game(Blockli::SLUG),
            // The credit under the title (plan "Blockli", P3).
            'game' => Blockli::SLUG,
            'lead' => __('A race on 9 × 9: bring your pawn to the far side first, and block the other pawn\'s way.'),
            'facts' => [
                // Blitz and rapid as chess has them, and one move a day (user, 2026-10-11).
                [__('Time control'), implode(', ', [__('Blitz 5+3'), __('Rapid 10+5'), __('1 move a day')])],
                [__('First move'), self::seconds((int) config('esports.board_games.first_move_seconds'))],
            ],
            'items' => [
                __('White starts on e1 and wins on rank 9, Black starts on e9 and wins on rank 1. White moves first.'),
                __('Each turn you either move your pawn or set one of your :blocks blocks.', ['blocks' => BlockliRules::BLOCKS]),
                __('The pawn steps one square up, down, left or right, never through a block. Facing the other pawn, it jumps straight over it; with a block or the edge behind that pawn, it steps beside it instead.'),
                __('A block is two squares long and lies in the groove between squares. It may not overlap or cross another block, and it may not cut either pawn off from its goal.'),
                __('Tap a marked square to move. For a block tap a groove, or Set a block: it shows where it lands. Tap it again or press Confirm; Rotate turns it.'),
                ...self::takeBack(),
                // 21 times, not three: a pawn cannot pass, so moving to and fro to wait is play (DerCaddy, 2026-10-09).
                __('A draw by agreement, when the same position with the same side to move has stood there :times times (the board warns one time before), or after :moves moves of each side without a new block. These draw rules are the league\'s, the published rules have none.', ['times' => BlockliRules::REPETITIONS, 'moves' => intdiv(BlockliRules::QUIET_PLY_LIMIT, 2)]),
                // The race standing (BlockliRules::standing()), with the decimal mark of the page's language.
                __('Beside the board the race is counted: each side has the steps its pawn still needs to its goal, minus :rate for every block it has left; the lower count leads.', ['rate' => app()->getLocale() === 'de' ? str_replace('.', ',', (string) BlockliRules::BLOCK_STEPS) : (string) BlockliRules::BLOCK_STEPS]),
                __('Squares are named as in chess, a1 in White\'s bottom left corner. A pawn move reads e2, a block e3h or e3v after the square left below its middle.'),
                self::correspondence(),
            ],
        ]];
    }

    /**
     * Blockli Go, blocks and territory on 7 x 7 (2026-12-07), only while it is switched on: the rules of
     * BlockliGoRules, its numbers read from there; whether a game has the block breaker from the config's default.
     *
     * @return list<Section>
     */
    private static function blockliGo(): array
    {
        if (app(GameRegistry::class)->find(BlockliGo::SLUG) === null) {
            return [];
        }

        return [[
            'id' => BlockliGo::SLUG,
            'title' => GameNames::game(BlockliGo::SLUG),
            'game' => BlockliGo::SLUG,
            'lead' => __('Blocks and territory on 7 × 7: move a pawn, set a block beside it, and close off more squares than the other side.'),
            'facts' => [
                [__('Time control'), implode(', ', [__('Blitz 5+3'), __('Rapid 10+5'), __('1 move a day')])],
                [__('Block breaker'), self::variantRule(BlockliGo::SLUG)],
                [__('First move'), self::seconds((int) config('esports.board_games.first_move_seconds'))],
            ],
            'items' => [
                __('Each side has :pawns pawns. White starts with pawns on b2 and f6, Black on f2 and b6. Then the sides take turns placing their other two pawns on any empty square, White first.', ['pawns' => BlockliGoRules::PAWNS]),
                __('Then each move is one pawn and one block: move one of your pawns up to :steps steps up, down, left or right, or leave it where it is. It may turn after the first step, but never moves onto or over a pawn or through a block.', ['steps' => BlockliGoRules::STEPS]),
                __('After moving, set a block on one side of the square your pawn stands on: a side without a block that is not the edge of the board.'),
                __('With the block breaker each side may once in the game break a block instead of setting one: a block on a side of the square its pawn stands on after moving, its own or the other side\'s. Without it every block stays. The board shows whether the game has the block breaker and the breaks each side has left.'),
                __('An area is a group of squares connected without crossing a block. The game ends as soon as no area holds pawns of both sides.'),
                __('Each side scores the squares of the areas that hold only its pawns; an area without pawns scores for nobody. More squares win. With equal squares the larger single area wins; if that is equal too, the game is drawn. A draw by agreement ends a game too.'),
                __('Tap a pawn, tap where it goes (tap it again to stay), then tap the side of that square for the block, and confirm. Tap a side with a block to break it. Squares you have closed off are tinted in your colour.'),
                __('Squares are named as in chess, a1 in White\'s bottom left corner. A move reads c3-c5←: the pawn from c3 to c5, the block on c5\'s left side as White sees the board; c3↑ keeps the pawn on c3 and blocks its upper side; c3-c5×← breaks the block there.'),
                ...self::takeBack(),
                self::correspondence(),
                __('Every game ends: every move but at most two breaks sets a block, and there are only :slots places for blocks.', ['slots' => BlockliGoRules::SLOTS]),
            ],
        ]];
    }

    /**
     * "a, b or c": names joined as a sentence lists them, in the page's language.
     *
     * @param  list<string>  $names
     */
    private static function orList(array $names): string
    {
        return count($names) < 2 ? implode('', $names) : implode(', ', array_slice($names, 0, -1)).' '.__('or').' '.$names[count($names) - 1];
    }

    /**
     * Whether a game of a game with variants (Blockli Go's block breaker) has its variant: a challenge, a search and an
     * invite choose for themselves (VariantChoice: a search pairs only choices that meet), a tournament's organizer for
     * all its games (a draw once per pairing), and where nobody chooses the league's default (BoardGame::defaultVariant()).
     */
    private static function variantRule(string $slug): string
    {
        $game = app(GameRegistry::class)->find($slug);

        return __('A challenge, a search or an invite chooses with, without or a draw; a search pairs only with one that chooses the same or a draw. A tournament\'s organizer chooses for all its games, a draw once per pairing. Where nobody chooses (team matches, invite links): :default.', [
            'default' => match ($game instanceof BoardGame ? $game->defaultVariant() : null) {
                'breaker' => __('with it'),
                'plain' => __('without it'),
                default => __('drawn for each game'),
            },
        ]);
    }

    /**
     * Blockspace, only while it is switched on: the rules of BlockspaceRules, its numbers read from there.
     *
     * @return list<Section>
     */
    private static function blockspace(): array
    {
        if (app(GameRegistry::class)->find(Blockspace::SLUG) === null) {
            return [];
        }

        return [[
            'id' => Blockspace::SLUG,
            'title' => GameNames::game(Blockspace::SLUG),
            'game' => Blockspace::SLUG,
            'lead' => __('Two miners fill one block of 9 × 21 cells from the mempool. Whoever collects the higher yield wins.'),
            'facts' => [
                [__('Time control'), implode(', ', [__('Blitz 5+3'), __('Rapid 10+5'), __('1 move a day')])],
                [__('First move'), self::seconds((int) config('esports.board_games.first_move_seconds'))],
            ],
            'items' => [
                __('The mempool holds each of the 21 forms of one to five cells twice, in a hidden order. :rungs of them stand on the ladder, the oldest on top.', ['rungs' => BlockspaceRules::RUNGS]),
                __('A transaction brings its size plus its rung: :bonus from the oldest to the newest. Everything behind what you take moves up a rung, and the next one comes in.', ['bonus' => implode(', ', BlockspaceRules::BONUS)]),
                __('The sides move Orange, Blue, Blue, Orange, again and again.'),
                __('Your first stones cover your start cell: e2 for Orange, e20 for Blue. After that your new stones touch your own at a corner and never along an edge. The other side\'s stones only take their cells.'),
                __('You may pass: the oldest transaction falls out and the turn goes on.'),
                __('A side with nothing to set sits its turn out. Nothing falls out for it, and it is back as soon as a transaction fits one of its corners. The move list notes every turn sat out.'),
                __('Blitz adds the fuse: at every second turn the oldest transaction falls out by itself. A glowing line along the bottom of the top transaction shows it is burning: it is gone after the turn being played, unless that player takes it.'),
                __('The game ends when the ladder is empty, when neither side can set, or after :passes passes in a row. The higher yield wins, an equal yield is a draw.', ['passes' => BlockspaceRules::PASS_LIMIT]),
                __('Take a transaction, turn it and set it. With a mouse: left click takes and sets, right click turns, a long right click mirrors. The board shows no places, finding them is the game.'),
                __('While transactions are still to come a move cannot be taken back: the next one would be known.'),
                __('Yield counts in sat, the points of this game. No real sats change hands.'),
                self::correspondence(),
            ],
        ]];
    }

    /**
     * Go (DerCaddy, 2026-10-27), one section for the sizes switched on: the
     * rules of GoRules, its numbers read from there; the time controls of each
     * size from its modes.
     *
     * @return list<Section>
     */
    private static function go(): array
    {
        $registry = app(GameRegistry::class);
        $sizes = array_keys($registry->members(Go::GROUP));

        if ($sizes === []) {
            return [];
        }

        $facts = array_map(function (string $slug) use ($registry): array {
            $modes = array_map(fn (string $mode): string => $mode === 'correspondence' ? __('1 move a day') : GameNames::mode($slug, $mode), array_keys($registry->find($slug)?->modes() ?? []));

            return [__('Time control').' · '.GameNames::game($slug), implode(', ', $modes)];
        }, $sizes);
        $komi = app()->getLocale() === 'de' ? str_replace('.', ',', (string) GoRules::KOMI) : (string) GoRules::KOMI;

        return [[
            'id' => 'go',
            'title' => 'Go',
            'lead' => __('The old game of surrounding: on 9 × 9, 13 × 13 or 19 × 19, played out and then counted.'),
            'facts' => [
                ...$facts,
                [__('Komi for White'), $komi],
                [__('First move'), self::seconds((int) config('esports.board_games.first_move_seconds'))],
            ],
            'items' => [
                __('Black moves first. In turn each side puts a stone on an empty intersection, or passes.'),
                __('Stones of one colour joined along the lines form a group. A group without an empty neighbouring point (a liberty) is captured and comes off the board.'),
                __('No stone may go where its group would have no liberty, unless it captures. A single stone just captured in a ko may not be taken back at once: play elsewhere first.'),
                __('Two passes in a row end the game. It is counted as it stands, with nothing marked dead: each side has its stones and the empty points that touch only its stones; White adds a komi of :komi. So capture dead stones before you pass: a stone in your own area costs you nothing.', ['komi' => $komi]),
                __('The same stones with the same side to move a third time draw the game; so does a draw by agreement. A game that reaches :limit moves per point of the board is drawn too, it is not counted.', ['limit' => GoRules::MOVE_LIMIT]),
                __('Beside the board the count as it stands is shown all the time, so you see what passing would mean. Show area marks each side\'s empty points.'),
                __('Tap a point: your stone shows there, tap it again or press Set stone. With a mouse a click places it. Before your first pass of a game and when your opponent has just passed, Pass asks once more, with the count the game would end in.'),
                __('Points are named as on a go board: files A to T without I, ranks from the bottom. The board stays the same way round for both players.'),
                ...self::takeBack(),
                self::correspondence(),
            ],
        ]];
    }

    /**
     * Nine men's morris (plan "Mühle und Dame", P3), only while it is
     * switched on: the rules of NineMensMorrisRules, its numbers read from there.
     *
     * @return list<Section>
     */
    private static function nineMensMorris(): array
    {
        if (app(GameRegistry::class)->find(NineMensMorris::SLUG) === null) {
            return [];
        }

        return [[
            'id' => 'nine-mens-morris',
            'title' => GameNames::game(NineMensMorris::SLUG),
            'lead' => __('Nine men\'s morris, one move a day. The server checks every move.'),
            'facts' => [
                [__('Men per side'), (string) NineMensMorrisRules::MEN],
                [__('Flying with'), (string) NineMensMorrisRules::FLYING_MEN],
                [__('Moves each without a mill to a draw'), (string) intdiv(NineMensMorrisRules::QUIET_PLY_LIMIT, 2)],
                [__('Time control'), __('1 move a day')],
            ],
            'items' => [
                __('White places first. Each side places its :men men one by one on empty points, then moves a man along a line to a neighbouring empty point.', ['men' => NineMensMorrisRules::MEN]),
                __('A side down to :men men flies: a man may move to any empty point.', ['men' => NineMensMorrisRules::FLYING_MEN]),
                __('Three men of one side on a line are a mill. Closing a mill removes one man of the other side, from a mill only when all its men stand in mills. Closing two mills at once removes one man.'),
                __('A side left with two men loses, and so does a side that cannot move.'),
                __('The same position a third time is a draw, and so are :moves moves each without a mill.', ['moves' => intdiv(NineMensMorrisRules::QUIET_PLY_LIMIT, 2)]),
                __('To move, click your man and then the point. After a mill, click the man you remove.'),
                ...self::takeBack(),
                self::correspondence(),
                __('Every game ends: once all men are placed, every mill takes a man off, and the moves without a mill above run out.'),
            ],
        ]];
    }

    /**
     * Taking a move back (BoardGameService::takeBack(); DerCaddy and the players, 2026-10-15), while the window is on.
     *
     * @return list<string>
     */
    private static function takeBack(): array
    {
        $seconds = (int) config('esports.board_games.take_back_seconds', 0);

        return $seconds > 0 ? [__('Take back: for :seconds seconds after your move, until your opponent answers it, Take back undoes it, without asking. The time since your move counts as yours, your opponent\'s clock loses nothing.', ['seconds' => $seconds])] : [];
    }

    /**
     * The correspondence line of a board game (plan "Mühle und Dame", P8).
     */
    private static function correspondence(): string
    {
        return __('Correspondence: each move has :hours h, and a reminder comes before the deadline. A missed deadline loses the game, or aborts it before both first moves. A challenge stays open for :open h.', [
            'hours' => 24,
            'open' => (int) config('esports.board_games.correspondence.challenge_hours'),
        ]);
    }

    /**
     * @return Section
     */
    private static function series(): array
    {
        $s = (array) config('esports.series');

        return [
            'id' => 'clan-series',
            'title' => __('Clan series'),
            'lead' => __('A clan lineup challenges another clan lineup to a series.'),
            'facts' => [
                [__('Latest answer'), self::minutes((int) $s['respond_max_days'] * 1440)],
                [__('Latest start'), self::minutes((int) $s['plan_max_days'] * 1440)],
                [__('No-show after the start'), self::minutes((int) $s['noshow_minutes'])],
                [__('Unanswered report to the admins'), self::minutes((int) config('esports.tournaments.unanswered_report_hours') * 60)],
            ],
            'items' => [
                __('The challenge suggests up to three times. The other captain accepts one or declines.'),
                __('Enter the result of each game after it; the score shows as provisional until both sides agree.'),
                __('One captain submits the final score, the other accepts it or reports a problem with evidence.'),
                __('A reported problem goes to the admins. Either side may submit a corrected score in the meantime.'),
            ],
            'links' => [[__('Challenge a clan'), route('challenges.create')], [__('Matches'), route('matches.index')]],
        ];
    }

    /**
     * The league's lobby defaults for Age of Empires II (LobbyRules, P9),
     * while the game is registered.
     *
     * @return list<Section>
     */
    private static function ageOfEmpires2(): array
    {
        $slug = 'age-of-empires-2';

        if (app(GameRegistry::class)->find($slug) === null || LobbyRules::for($slug) === null) {
            return [];
        }

        // The sidebar's label is the game's short name ("AoE2", as on the mempool cube), not "Age of Empires II: Definitive
        // Edition": 224 px hold it on one line, whole, and "…II-Turniere" no longer wraps at its hyphen.
        $nav = GameNames::cube($slug);

        $sections = [[
            'id' => $slug,
            'title' => GameNames::game($slug),
            'nav' => $nav,
            'lead' => __('The league\'s defaults for every Age of Empires II lobby, casual 1v1 and clan series. The host sets them when creating the lobby.'),
            'facts' => LobbyRules::facts($slug),
            'items' => LobbyRules::items($slug),
            'links' => [[__('Play 1v1 casual'), route('play')], [GameNames::game($slug), route('games.series', $slug)]],
        ]];

        // Its tournaments and cups are one lobby match (P10, Lobbies): the format and each lobby's settings.
        if (Lobbies::isLobbyGame($slug)) {
            $settings = Lobbies::settings($slug, Lobbies::maxPlayers($slug));
            $sections[] = [
                'id' => $slug.'-tournaments',
                'title' => __(':game tournaments', ['game' => GameNames::game($slug)]),
                'nav' => __(':game tournaments', ['game' => $nav]),
                'lead' => __('Every :game tournament and cup is one lobby match. The league sets each lobby at the draw; its settings follow its players.', ['game' => GameNames::game($slug)]),
                'facts' => [
                    [__('Players per lobby'), __(':min to :max', ['min' => min(Lobbies::minEntries($slug), Lobbies::maxPlayers($slug)), 'max' => Lobbies::maxPlayers($slug)])],
                    [__('Map size by players'), Lobbies::mapSizesLine($slug)],
                    ...array_values(array_filter(Lobbies::facts($settings), fn (array $fact): bool => $fact[0] !== __('Map size'))),
                ],
                'items' => Lobbies::rules($slug),
                'links' => [[__('Tournaments'), route('tournaments.index')]],
            ];
        }

        return $sections;
    }

    /**
     * Every registered score game (Blockfill and any later one) with its
     * modes: no series and no Elo, the best value in a leaderboard's window
     * counts and its places score points (ScorePoints). Read from the
     * registry, so a score game added later is named here with no change;
     * none while no score game is registered. The table of games and modes
     * (games()) keeps the games with a ladder and series.
     *
     * @return list<Section>
     */
    private static function scoreGames(): array
    {
        $rows = [];
        $covers = [];

        foreach (app(GameRegistry::class)->scores() as $game) {
            foreach ($game->modes() as $mode) {
                $covers[] = $game->slug();
                $rows[] = [GameNames::game($game->slug()), __($mode->name), $game->metric($mode)->lowerIsBetter() ? __('the fastest time wins') : __('the highest score wins'),
                    implode(' · ', ScorePoints::table($game))];
            }
        }

        if ($rows === []) {
            return [];
        }

        return [[
            'id' => 'score-games',
            'title' => __('Score games'),
            'lead' => __('Everyone plays alone, as often as they like, for the best value inside a leaderboard\'s window. No series and no Elo: the places of every finished leaderboard score points on the game\'s points ladder.'),
            'table' => ['head' => [__('Game'), __('Mode'), __('Best value'), __('Points per place')], 'rows' => $rows, 'covers' => $covers],
        ]];
    }

    /**
     * TrackMania Nations Forever on our own server (plan "Trackmania und
     * Restposten", P2), only while it is switched on: the weekly time attack,
     * how to join, the private link of a login and the look at outliers.
     * The numbers are the ones TmnfWeeks, TmnfLinks, TmnfOutliers and ScorePoints apply.
     *
     * @return list<Section>
     */
    private static function tmnf(): array
    {
        $game = app(GameRegistry::class)->find(TrackmaniaNationsForever::SLUG);

        if (! $game instanceof TrackmaniaNationsForever) {
            return [];
        }

        $points = ScorePoints::table($game);
        $links = Route::has('scores.show') ? [[__('This week, How to join and the points ladder'), route('scores.show', TrackmaniaNationsForever::SLUG)]] : [];

        return [[
            'id' => TrackmaniaNationsForever::SLUG,
            'title' => GameNames::game(TrackmaniaNationsForever::SLUG),
            'lead' => __('A weekly time attack on our own TMNF server: one track a week, drive it as often as you like, your best finish counts. No sign-up, no matches.'),
            'facts' => [
                [__('Mode'), __('Time attack')],
                [__('Week'), __('Monday 00:00 to Monday 00:00, Berlin time')],
                [__('Points'), __('Place 1 to :places: :points', ['places' => count($points), 'points' => implode(' / ', $points)])],
            ],
            'items' => [
                __('A new week starts every Monday at 00:00 Berlin time, on the track of the week. Your first finish on our server puts you on its leaderboard, no sign-up needed.'),
                __('Your best finish of the week counts. The fastest time wins; with the same time, the earlier finish is ahead.'),
                __('Only finishes of a linked login count. Save your TMNF login in your gamer tags, ask for a code, and type it in our server chat with that login. The login stays private: no page and no Nostr post shows it.'),
                __('Our server times every finish. A time more than :seconds seconds below the track\'s author time is looked at by an admin before it counts, if it would make the top :top.', ['seconds' => number_format(((int) config('esports.tmnf.outlier_margin_ms')) / 1000, 1), 'top' => (int) config('esports.tmnf.outlier_top')]),
                __('After the week, its places score points on the TMNF points ladder. A week is unrated: no Elo, no series, no season blocks.'),
            ],
            'links' => $links,
        ]];
    }

    /**
     * Blockfill (plan "Blockfill", P6), only while it is switched on: how a
     * week works, ranked runs and practice, and how the league checks a run.
     * The numbers are the ones StackerRuns, BlockfillWeeks and ScorePoints apply.
     *
     * @return list<Section>
     */
    private static function blockfill(): array
    {
        $game = app(GameRegistry::class)->find(Blockfill::SLUG);

        if (! $game instanceof Blockfill) {
            return [];
        }

        $points = ScorePoints::table($game);
        $links = [[__('Play Blockfill'), GameNames::page(Blockfill::SLUG)]];

        if (Route::has('scores.show')) {
            $links[] = [__('All weeks and the points ladder'), route('scores.show', Blockfill::SLUG)];
        }

        return [[
            'id' => Blockfill::SLUG,
            'title' => GameNames::game(Blockfill::SLUG),
            'lead' => __('The league\'s own stacking game: mine :blocks as fast as you can. One leaderboard a week, no sign-up, no matches.', ['blocks' => BlockfillRules::weeksBlocks()]),
            'facts' => [
                [__('Mode'), ucfirst(BlockfillRules::weeksBlocks())],
                [__('Week'), __('Monday 00:00 to Monday 00:00, Berlin time')],
                [__('Points'), __('Place 1 to :places: :points', ['places' => count($points), 'points' => implode(' / ', $points)])],
            ],
            'items' => [
                __('A new week starts every Monday at 00:00 Berlin time. Your first verified ranked run puts you on its leaderboard, no sign-up needed.'),
                __('Your best verified ranked run of the week counts. The fastest time wins; with the same time, the earlier run is ahead.'),
                __('Ranked runs need a login and a keyboard. Each one starts from a seed the league hands out right before the countdown.'),
                __('Practice runs are open to everyone, guests and phones included. They are played in the browser alone and never count.'),
                __('The league replays every ranked run from its seed and your inputs. Only a run that reaches the same time counts; a run the league could not check yet waits and counts once it is checked.'),
                __('Between the start of a ranked run and its submission at least its played time must pass, and at most :seconds seconds more, so a run played in slow motion does not count.', ['seconds' => (int) config('esports.blockfill.slack_seconds')]),
                __('After the week, its places score points on the Blockfill points ladder. A week is unrated: no Elo, no series, no season blocks.'),
                __('A replay shows that a run was possible, not that a person played it. Bots and tool-assisted runs cannot be ruled out completely.'),
            ],
            'links' => $links,
        ]];
    }

    /**
     * @return Section
     */
    private static function tournaments(): array
    {
        $t = (array) config('esports.tournaments');
        $defaults = TournamentDeadlines::defaults('3v3');
        $formats = implode(', ', array_map(fn (TournamentFormat $format) => $format->label(), TournamentFormat::cases()));

        return [
            'id' => 'tournaments',
            'title' => __('Tournaments'),
            'lead' => __('Each tournament page shows its own format, times and deadlines. The league defaults are these.'),
            'facts' => [
                ...array_map(fn (string $mode): array => [__('Chess first move, :mode', ['mode' => ChessModes::label($mode)]), self::seconds((int) ($t['first_move_seconds'][$mode] ?? config('esports.chess.first_move_seconds')))], ChessModes::live()),
                [__('Series no-show'), self::minutes($defaults['noshow_minutes'])],
                [__('Report due'), self::minutes($defaults['report_hours'] * 60)],
                [__('Answer a report'), self::minutes($defaults['response_minutes'])],
            ],
            'items' => [
                __('Formats: :formats.', ['formats' => $formats]),
                __('Sign up on the tournament page before sign-up closes. Rules and prizes are fixed from then on.'),
                __('Mixed teams and seeds are drawn from the hash of a Bitcoin block mined after sign-up closed, once it has :count confirmations. Anyone can check the draw.', ['count' => (int) config('esports.bitcoin.confirmations')]),
                __('A side that misses its first move or does not show up loses the match by forfeit. Both missing: the higher seed advances in a knockout, both lose in Swiss and round robin.'),
                __('In a board game only the side that moves first can miss the first move: the game starts once more with the same colours, and a second miss loses the pairing for that side.'),
                ...(NoShowDisqualifier::threshold() > 0 ? [__('An entry that loses :count matches of a tournament by not showing up is disqualified by the league; its open matches go to the opponents.', ['count' => NoShowDisqualifier::threshold()])] : []),
                __('A drawn knockout chess game is replayed with the colours swapped, at most :count times; then the higher seed advances.', ['count' => (int) $t['drawn_replays']]),
                __('A Blockli pairing plays two games with the colours swapped. In a knockout a third game decides at 1:1; if that one is drawn too, the tournament page says what follows: the race standing of its final position, or replays as for chess. In Swiss and in a round robin 1:1 is a draw, with no third game.'),
                __('In a Blockli round robin or round-robin group the organizer chooses one game per pairing or two, and whether the two count as one pairing (1:1 is a draw, no third game) or game by game (a win 1, a draw ½ each); the tournament page names both under Pairings.'),
                // A combined tournament (FormatOptions::$games; DerCaddy 2026-11-11, user: "dynamisch konfigurierbar").
                __('A combined tournament plays the games its organizer lined up, up to :count per pairing: chess and board games of one time control, a game may repeat, one game each, the colours alternating per game. In a knockout a level score goes to deciders, the games in turn or always the first, as the tournament page says under Pairings; in Swiss and a round robin it is a draw. Each game is rated on its own ladder.', ['count' => FormatOptions::maxSequence()]),
                __('A report or a no-show claim the other side does not answer in time is decided by the league.'),
                __('Players get reminders :list minutes before the league decides a waiting match.', ['list' => implode(', ', (array) $t['reminders'])]),
                __('In a tournament run by its directors, the directors enter every result; players report nothing.'),
                __('A one-day tournament of a minute game runs its deadlines from each match’s own start: no-show after :noshow, answer within :answer.', ['noshow' => self::minutes((int) $t['round_clock']['noshow_minutes']), 'answer' => self::minutes((int) $t['round_clock']['response_minutes'])]),
            ],
            'links' => [[__('Tournaments'), route('tournaments.index')]],
        ];
    }

    /**
     * @return Section
     */
    private static function cups(): array
    {
        $c = (array) LeagueSettings::get('esports.casual_cups');
        $e = (array) $c['evening'];
        $sizes = (array) $c['sizes'];
        // One slot per game (user, 2026-09-30), the same local time on each region's clock.
        $slots = array_map(function (string $game): array {
            $slot = CasualCups::slotOf($game);

            return [__('Start (:game)', ['game' => GameNames::game($game)]), __(':weekday :time', ['weekday' => __(ucfirst($slot['weekday'])), 'time' => sprintf('%02d:%02d', $slot['hour'], $slot['minute'])])];
        }, CasualCups::enabledGames());
        $clocks = implode(', ', array_map(fn (array $region): string => $region['label'].' '.__($region['timezone']), CasualCups::regions()));
        $labels = implode(', ', array_column(CasualCups::regions(), 'label'));

        return [
            'id' => 'casual-cups',
            'title' => __('Casual cups'),
            'lead' => __('The league opens a casual cup per game and region (:regions) on its own, one at a time each, numbered in order.', ['regions' => $labels]),
            'facts' => [
                [__('Places'), implode(' → ', $sizes)],
                ...$slots,
                [__('Time zones'), $clocks],
                [__('Sign-up'), __('at least :duration', ['duration' => self::minutes(CasualCups::minSignupHours() * 60)])],
                [__('Round window'), self::minutes((int) $c['window_hours'] * 60)],
                [__('Longest cup'), self::minutes((int) $c['max_days'] * 1440)],
            ],
            'items' => [
                __('Each cup starts at its game’s next start time on its region’s clock that leaves at least :duration of sign-up; sign-up closes at the start.', ['duration' => self::minutes(CasualCups::minSignupHours() * 60)]),
                __('A cup opens with :first places. When only one place is left, it grows to the next size, up to :last, until :freeze before sign-up closes.', ['first' => $sizes[0] ?? 0, 'last' => end($sizes) ?: 0, 'freeze' => self::minutes((int) $c['growth_freeze_minutes'])]),
                __('A full cup starts at once. At the close, :min to :rr players play a round robin that starts on time; more players play a double elimination, in a 16-slot bracket with byes for the top seeds.', ['min' => (int) $c['min_players'], 'rr' => CasualCups::roundRobinUpTo()]),
                __('2 to :max players play one live evening at :start in the cup’s region, the day after sign-up closed: 2 players one match, 3 to 5 a round robin, about :budget of play each.', ['max' => (int) $c['min_players'] - 1, 'start' => $e['start'], 'budget' => self::minutes((int) $e['max_play_minutes'])]),
                __('Fewer than 2 players: sign-up is extended once to the game’s next start time, then the cup is called off. The next cup opens :gap after a final or a call-off.', ['gap' => self::minutes((int) $c['gap_hours'] * 60)]),
                __('A round opens when the round before is done and lasts :window (:large with more than 8 players).', ['window' => self::minutes((int) $c['window_hours'] * 60), 'large' => self::minutes((int) $c['large_window_hours'] * 60)]),
                __('Rocket League and EA FC players propose one to three times in the window; the other answers within :answer. Without an agreement the match starts at :slot in the cup’s region on the window’s last evening.', ['answer' => self::minutes((int) $c['answer_hours'] * 60), 'slot' => $c['auto_slot']]),
                __('Cup matches are casual and use the casual 1v1 check-in and deadlines.'),
                // A lobby game's cups (P10, Lobbies) are one lobby match: they grow through their own sizes; no evening, no proposed times.
                ...array_map(fn (string $game): string => __(':game cups are one lobby match: they open with :first places and grow the same way, a full lobby of :lobby at a time above :lobby, up to :last. They play with :min or more at the close (fewer extend sign-up once, then call it off), and every lobby plays at the start.', [
                    'game' => GameNames::game($game), 'first' => Lobbies::cupSizes($game)[0], 'lobby' => Lobbies::maxPlayers($game), 'last' => Lobbies::cupCapacity($game), 'min' => Lobbies::minEntries($game),
                ]), array_values(array_filter(CasualCups::enabledGames(), Lobbies::isLobbyGame(...)))),
            ],
            'links' => [[__('Tournaments'), route('tournaments.index')]],
        ];
    }

    /**
     * @return Section
     */
    private static function prizes(): array
    {
        $presets = implode(', ', array_map(fn (array $split) => implode('/', $split), PrizePool::PRESETS));

        return [
            'id' => 'prizes',
            'title' => __('Prize pots and payouts'),
            'lead' => __('A prize pot is the tournament’s own Lightning wallet. The league’s own wallet is never used for it.'),
            'facts' => [
                [__('Default split'), implode(' / ', Tournament::DEFAULT_SPLIT).' %'],
                [__('Places with a prize'), __('up to :count', ['count' => PrizePool::MAX_PLACES])],
            ],
            'items' => [
                __('The pot shown is the pot as the tournament sets it, less what was already paid out.'),
                __('Prizes are a share per place (for example :presets) or fixed sats per place. They cannot change after sign-up closed.', ['presets' => $presets]),
                __('Tied places share their prizes equally. A team’s prize is split equally among its roster. Rounding is down to whole sats; the rest stays in the pot.'),
                __('After the tournament an admin checks the places and approves the payouts. Each player is paid to the Lightning address in their Nostr profile at that moment.'),
                __('Without a Lightning address the payout waits until you add one and an admin approves it. A changed address also needs an admin’s approval.'),
                __('A Lightning address is never shown publicly; only the admins who approve a payout see it.'),
            ],
            'links' => [[__('Tournaments'), route('tournaments.index')]],
        ];
    }

    /**
     * @return Section
     */
    private static function fairPlay(): array
    {
        return [
            'id' => 'fair-play',
            'title' => __('Fair play'),
            'lead' => __('Play every match you accept, and report only what happened.'),
            'facts' => [
                [__('False reports before a pause'), __(':count within :days days', ['count' => FairPlay::threshold(), 'days' => FairPlay::windowDays()])],
                [__('No rated play after that'), trans_choice(':count day|:count days', FairPlay::lockDays())],
            ],
            'items' => [
                __('A match you do not show up to is a forfeit, and in casual 1v1 it counts toward the pause above.'),
                __('For a dispute, keep a screenshot of the end screen or the match history. Only admins see evidence.'),
                __('Reports about players count for trust :count times per reporter and season.', ['count' => (int) config('esports.trust.reports_per_author')]),
                __('Admins decide disputes and can void or correct a result. Their decision is shown on the match.'),
                __('If an admin rules a disputed result report false, the reporting side loses the match and the captain who reported gets a confirmed false report.'),
                __(':count confirmed false reports within :days days mean no rated play for :lock days from the last one. Casual play stays open, and the page where rated play is refused says until when.', ['count' => FairPlay::threshold(), 'days' => FairPlay::windowDays(), 'lock' => FairPlay::lockDays()]),
                __('Agreed or deliberately lost games cost their blocks at the season review and can lock rated play.'),
                // Only while Hyperbitcoinization is switched on; the numbers are the settings in force (FairPlay).
                ...(app(GameRegistry::class)->find(Hyperbitcoinization::SLUG) === null ? [] : [
                    __('Leaving a rated Hyperbitcoinization match, or letting its turns run out, counts as a loss. From match no. :count you leave within :days days, rated play is locked in every game for :lock days.', ['count' => FairPlay::forfeitThreshold(), 'days' => FairPlay::forfeitWindowDays(), 'lock' => FairPlay::forfeitLockDays()]),
                ]),
                __('One player, one account in the league. An admin can link the accounts of one player: only the main account plays rated matches and wins prizes, and results between the accounts are void. Unlinking brings rated play and prizes back; voided results stay void.'),
            ],
            'links' => [[__('How results are verified'), route('protocol')]],
        ];
    }

    /**
     * @return Section
     */
    private static function chat(): array
    {
        return [
            'id' => 'chat',
            'title' => __('Chat'),
            'lead' => __('Be kind. Talk about the game, not about the person.'),
            'facts' => [
                [__('Characters per message'), (string) (int) config('esports.game_chat.max_length')],
                [__('Pause between messages'), self::seconds(intdiv((int) config('esports.game_chat.cooldown_ms'), 1000))],
            ],
            'items' => [
                __('The chats of a match room and of a game are end-to-end encrypted over Nostr: the league server never receives or stores these messages.'),
                __('The game channels and the stream chat are public Nostr messages. Anyone can read them.'),
                __('Mute a player to hide their messages; the mute is yours alone.'),
                __('Polls and votes in a game channel count only from members and players with a result in the league.'),
                __('No spam, no hate, no doxxing: never share another player’s account, address or real name.'),
            ],
            'links' => [[__('Live'), route('live')]],
        ];
    }

    /**
     * The background music of Blockfill, Hyperbitcoinization and Proof of Pong: every track of
     * public/music/midi/manifest.json with its author and license, and a link to
     * its source (CC-BY and OGA-BY require the credit). Only the games that are
     * on are named; nothing while all are off or without tracks.
     *
     * @return list<Section>
     */
    private static function music(): array
    {
        $path = public_path('music/midi/manifest.json');
        $manifest = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $tracks = array_values(array_filter(
            is_array($manifest) && is_array($manifest['tracks'] ?? null) ? $manifest['tracks'] : [],
            fn (mixed $track): bool => is_array($track) && is_string($track['title'] ?? null) && is_string($track['author'] ?? null) && is_string($track['license'] ?? null),
        ));

        $names = array_keys(array_filter(
            ['Blockfill' => Blockfill::SLUG, 'Hyperbitcoinization' => Hyperbitcoinization::SLUG, 'Proof of Pong' => ProofOfPong::SLUG],
            fn (string $slug): bool => app(GameRegistry::class)->find($slug) !== null,
        ));

        if ($tracks === [] || $names === []) {
            return [];
        }

        return [[
            'id' => 'music',
            'title' => __('Music'),
            'lead' => __('The background music of :games: free tracks from OpenGameArt.org, played by the game\'s own synthesizer.', [
                'games' => match (count($names)) {
                    1 => $names[0],
                    2 => __(':a and :b', ['a' => $names[0], 'b' => $names[1]]),
                    default => __(':a, :b and :c', ['a' => $names[0], 'b' => $names[1], 'c' => $names[2]]),
                },
            ]),
            'table' => [
                'head' => [__('Track'), __('Author'), __('License'), __('Style')],
                'rows' => array_map(fn (array $track): array => [$track['title'], $track['author'], $track['license'], ucfirst((string) ($track['genre'] ?? ''))], $tracks),
            ],
            'links' => array_values(array_map(
                fn (array $track): array => [$track['title'], $track['source']],
                array_filter($tracks, fn (array $track): bool => is_string($track['source'] ?? null) && str_starts_with($track['source'], 'https://')),
            )),
        ]];
    }
}
