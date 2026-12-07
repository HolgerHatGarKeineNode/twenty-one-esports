<?php

namespace App\Support\Navigation;

use App\Enums\InviteStatus;
use App\Enums\TournamentStatus;
use App\Games\Blockfill;
use App\Games\BlockliGo;
use App\Games\Blockspace;
use App\Games\Contracts\Game;
use App\Games\Contracts\PlayedOnOwnCopy;
use App\Games\GameKind;
use App\Games\GameRegistry;
use App\Games\Go;
use App\Games\Hyperbitcoinization;
use App\Games\ProofOfPong;
use App\Models\BoardGame;
use App\Models\ChessGame;
use App\Models\ClanInvite;
use App\Models\SeriesMatch;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Chess\ChessModes;
use App\Support\Dock\UpcomingEvents;
use App\Support\Engagement\HomeBoard;
use App\Support\GameNames;
use App\Support\Matches\MempoolStrip;
use App\Support\RequestMemo;
use App\Support\SeasonChain\Seasons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Throwable;

/**
 * Every list of the shell navigation (header concept B, "game tabs"), built
 * once per page by <x-shell.header>: the game tabs of row 1, the context bar
 * of the active game (row 2), the game hub, the account menu and the mobile
 * tab bar and sheets all read these lists, so a page linked in one of them
 * is linked in the others (P16, tests/Browser/NavigationMenusTest.php).
 *
 * The active game is the game of the current page; on a page that belongs
 * to no game (clans, tournaments, a profile, admin) it is the game last
 * opened in this session, then the viewer's last played game, then the first
 * registered game. Row 2 always shows the active game, so the rule is the
 * same on every page and row 2 always names the game it is about.
 *
 * @phpstan-type NavLink array{key: string, href: string, label: string, short: string, icon: string, test: ?string, mobileTest: ?string, tab: ?string, routes?: list<string>, count?: int}
 * @phpstan-type NavGame array{slug: string, name: string, short: string, colour: string, formats: string, kinds: list<string>, page: string, played: bool, lastAt: ?string, browser: bool, kind: string, meta: string, actions: list<NavLink>}
 */
final class ShellNavigation
{
    /** The game last opened in this session, for pages that belong to no game. */
    public const SESSION_KEY = 'nav.game';

    /** Game tabs in row 1 at the widest tier; fewer at narrower widths (app.css `.gtab`). */
    public const TABS = 3;

    /** Cache key of the open-for-sign-up count behind the Tournaments badge. */
    public const OPEN_TOURNAMENTS_KEY = 'shell:tournaments-open';

    /** Cache key of the waiting count behind the Mempool badge. */
    public const MEMPOOL_KEY = 'shell:mempool-waiting';

    /** Cache key of the open cases behind the admin badge ({@see openCases()}). */
    public const OPEN_CASES_KEY = 'shell:open-cases';

    public readonly bool $isAdmin;

    public readonly bool $isOrganizer;

    /** @var list<NavGame>|null */
    private ?array $games = null;

    private ?string $pageGame = null;

    private bool $pageGameResolved = false;

    private ?string $seasonTag = null;

    private bool $seasonTagResolved = false;

    public function __construct(
        public readonly ?User $user,
        private readonly Request $request,
        private readonly GameRegistry $registry,
    ) {
        // Asked once per page: the gate reads the admins table (P5g).
        $this->isAdmin = (bool) $user?->can('admin');
        $this->isOrganizer = ! $this->isAdmin && (bool) $user?->isTournamentOrganizer();
    }

    /**
     * The navigation of this request: the header, home's game list and /play
     * share one instance, so its gate checks and lists are worked out once (P2).
     */
    public static function current(): self
    {
        $user = auth()->user();
        $user = $user instanceof User ? $user : null;

        return RequestMemo::remember('shell-navigation.'.($user->id ?? 'guest'), fn (): self => new self($user, request(), app(GameRegistry::class)));
    }

    /**
     * Every registered game in the registry's display order (`esports.game_order`, rule R19: the browser games
     * first, Proof of Pong second, then the own-copy games), each marked with whether and when the viewer last
     * played it. The order no longer moves with what the viewer played (revamp P4, user 2026-10-10): the games
     * menu shows the viewer's games apart, as "Zuletzt gespielt" (recent()).
     *
     * @return list<NavGame>
     */
    public function games(): array
    {
        if ($this->games !== null) {
            return $this->games;
        }

        $lastPlayed = $this->lastPlayed();
        // A group of games (Go's sizes) is one entry: its home, under the group's name, played when any member was.
        $last = fn (Game $game): ?string => max([null, ...array_map(fn (string $slug): ?string => $lastPlayed[$slug] ?? null, $this->registry->covered($game->slug()))]);

        return $this->games = array_map(fn (Game $game): array => $this->describe($game, $last($game), true), array_values($this->registry->listed()));
    }

    /**
     * The viewer's last played games, newest first (the games menu's "Zuletzt gespielt", GamesMenu20.dc.html).
     *
     * @return list<NavGame>
     */
    public function recent(int $limit = 3): array
    {
        $played = array_values(array_filter($this->games(), fn (array $game): bool => $game['lastAt'] !== null));
        usort($played, fn (array $a, array $b): int => strcmp((string) $b['lastAt'], (string) $a['lastAt']));

        return array_slice($played, 0, $limit);
    }

    /**
     * The fixed tabs of a game's bar (rule R5, GameLobby.dc.html `.sn`): Spielen, Matches, Ladder (Blockfill: its
     * leaderboard and replays), Turniere, Regeln, always in this order; a tab the game does not have is left out,
     * never moved. Built from the game's own links (actions()), so the bar never promises a page the menus do not
     * reach. Keys stay those of the old context bar (`ctx-<key>` test hooks).
     *
     * @return list<NavLink>
     */
    public function gameTabs(string $slug): array
    {
        $game = $this->registry->find($slug);

        if ($game === null) {
            return [];
        }

        /** @var array<string, NavLink> $actions */
        $actions = [];
        foreach ($this->actions($game) as $link) {
            $actions[$link['key']] = $link;
        }

        $tabs = [];
        if (isset($actions['play'])) {
            $tabs[] = [...$actions['play'], 'label' => __('Play'), 'short' => __('Play')];
        }
        if (isset($actions['matches'])) {
            $tabs[] = $actions['matches'];
        }
        if (isset($actions['ladder'])) {
            $tabs[] = [...$actions['ladder'], 'label' => __('Ladder')];
        } elseif (isset($actions['leaderboard'])) {
            $tabs[] = [...$actions['leaderboard'], 'label' => __('Leaderboard')];
        }
        if (isset($actions['replays'])) {
            $tabs[] = $actions['replays'];
        }
        // Every game's tournaments are the list filtered to it (Rocket League's "Tournaments & prizes" is this tab).
        if ($game->kind() !== GameKind::Score || $slug === Blockfill::SLUG) {
            $tabs[] = self::link('tournaments', route('tournaments.index', ['game' => $slug]), __('Tournaments'), 'trophy');
        }
        $tabs[] = self::link('rules', route('rules').'#'.$slug, __('Rules'), 'shield-check');

        return $tabs;
    }

    /**
     * The switch between the games of this game's group (Go's sizes), for its game pages (x-game.group-switch): one
     * chip per member switched on, named as the group names it ("13×13"), leading to the same tab of that game where
     * it has one (`$active`: play, ladder, …) and to its page otherwise; the ladder keeps its mode where the other
     * game plays it. Empty for a game on its own and for a group with one member on.
     *
     * @return list<array{key: string, label: string, href: string, active: bool}>
     */
    public function groupSwitch(string $slug, string $active = 'play', ?string $mode = null): array
    {
        $group = $this->registry->groupOf($slug);
        $members = $group === null ? [] : $this->registry->members($group->slug);

        if (count($members) < 2) {
            return [];
        }

        $chips = [];

        foreach ($members as $member) {
            $tabs = array_column($this->gameTabs($member->slug()), 'href', 'key');
            $href = $tabs[$active] ?? GameNames::page($member->slug());

            if ($active === 'ladder' && $mode !== null && $member->mode($mode) !== null) {
                $href = route('ladder.show', [$member->slug(), $mode]);
            }

            $chips[] = ['key' => $member->slug(), 'label' => $member->groupLabel(), 'href' => $href, 'active' => $member->slug() === $slug];
        }

        return $chips;
    }

    /**
     * The order /play, home and the header list the games in: games(), the registry's display order.
     *
     * @return list<NavGame>
     */
    public function playOrder(): array
    {
        return $this->games();
    }

    /**
     * The game tabs of row 1: the active game first, then the next games in
     * their usual order, TABS in all. Narrower widths hide tabs from the end
     * (the gtab-N tiers), so the active game has to hold the first slot to
     * stay visible at every width.
     *
     * @return list<NavGame>
     */
    public function tabs(): array
    {
        $active = $this->activeGame();
        $others = array_values(array_filter($this->games(), fn (array $game): bool => $game['slug'] !== $this->registry->entry($active['slug'])));

        return [$active, ...array_slice($others, 0, self::TABS - 1)];
    }

    /** @return NavGame */
    public function activeGame(): array
    {
        $games = $this->games();
        $bySlug = array_column($games, null, 'slug');
        $remembered = $this->request->hasSession() ? $this->request->session()->get(self::SESSION_KEY) : null;

        foreach ([$this->pageGame(), $remembered] as $slug) {
            if (is_string($slug) && isset($bySlug[$slug])) {
                return $bySlug[$slug];
            }

            // A member of a group that is not the group's entry (Go 13×13): the bar is this game's own, by its own name.
            if (is_string($slug) && ($game = $this->registry->find($slug)) !== null) {
                return $this->describe($game, null);
            }
        }

        // The viewer's last played game is first in games(); without any, the first registered game.
        return $games[0];
    }

    /** Whether the current page belongs to the active game (its tab is then `aria-current="page"`). */
    public function onGamePage(): bool
    {
        return $this->pageGame() !== null;
    }

    /** Remember the game of this page for the pages that belong to no game. */
    public function remember(): void
    {
        $slug = $this->pageGame();

        if ($slug !== null && $this->request->hasSession() && $this->request->session()->get(self::SESSION_KEY) !== $slug) {
            $this->request->session()->put(self::SESSION_KEY, $slug);
        }
    }

    /**
     * The game the current page belongs to, or null for a page of every game.
     */
    public function pageGame(): ?string
    {
        if ($this->pageGameResolved) {
            return $this->pageGame;
        }

        $this->pageGameResolved = true;
        $request = $this->request;
        $route = $request->route();
        $name = is_object($route) ? $route->getName() : null;
        $known = fn (mixed $slug): ?string => is_string($slug) && $this->registry->find($slug) !== null ? $slug : null;

        return $this->pageGame = match (true) {
            $name === null => null,
            str_starts_with($name, 'chess.'), in_array($name, ['games.index', 'games.show', 'me.correspondence', 'settings.chess'], true) => $known('chess'),
            $name === 'games.rocket-league' => $known('rocket-league'),
            $name === 'games.series' => $known($route->parameter('slug')),
            $name === 'ladder.show' => $known($route->parameter('game')),
            // A board game's lobby and its games (plan "Mühle und Dame", P5): their own context bar, never chess's.
            $name === 'board.lobby', $name === 'board.correspondence', $name === 'board.practice' => $known($route->parameter('board')),
            $name === 'board.blockspace-practice' => $known(Blockspace::SLUG),
            $name === 'board.blockli-go-practice' => $known(BlockliGo::SLUG),
            // Go's practice (DerCaddy, 2026-10-27): one page for all sizes, with the context bar of the smallest one on.
            $name === 'board.go-practice' => $known(Go::home()),
            $name === 'board.show' => $known($this->gameOfBoardGame($route->parameter('boardGame'))),
            $name === 'scores.show' => $known($route->parameter('game')),
            // Blockfill's game page (plan "Blockfill", P6): its own context bar, never the one of the game opened last.
            $name === 'stacker.play', $name === 'stacker.replay', $name === 'stacker.replays', $name === 'stacker.moment' => $known(Blockfill::SLUG),
            // Hyperbitcoinization's lobby and season ladder (P6); its match pages have no shell.
            str_starts_with($name, 'hyper.') => $known(Hyperbitcoinization::SLUG),
            // Proof of Pong's lobby and Elo ladder (plan "Proof of Pong", P4); its match pages have no shell.
            str_starts_with($name, 'pong.') => $known(ProofOfPong::SLUG),
            // The match list files board games too (plan "Mempool-Streifen", P2), but a board game's filter keeps row 2
            // on the game opened last: a board game's context bar has no Matches link, its games are in its lobby.
            $name === 'matches.index' => $this->registry->isBoard((string) $request->query('game')) ? null : $known($request->query('game')),
            $name === 'challenges.create' => $known($request->query('game')) ?? array_key_first($this->registry->series()),
            in_array($name, ['matches.show', 'matches.room'], true) => $this->gameOfMatch($route->parameter('match')),
            str_starts_with($name, 'tournaments.') && $route->parameter('tournament') !== null => $this->gameOfTournament($route->parameter('tournament')),
            default => null,
        };
    }

    /**
     * The main-navigation item the page on screen belongs to (Header.dc.html and the page boards, plan "Canvas and
     * live alignment", P1, G4): `games` (the Spiele menu) for a game's own pages, `mempool` for the match pages and
     * the list of running games, `season` for the season, its ladders and the strongest players, `tournaments` for the
     * tournament pages, null elsewhere. The boards: GameScore, BlockfillReplays, LadderHyper and LadderPong mark
     * Spiele, and so does ChallengeCreate (P4); GamesIndex and MatchShow mark Mempool; LadderPage and LadderStrongest mark Season.
     *
     * @return 'games'|'mempool'|'season'|'tournaments'|null
     */
    public function group(?string $section): ?string
    {
        $request = $this->request;

        return match (true) {
            $request->routeIs('scores.show', 'challenges.create') => 'games',
            $request->routeIs('games.index', 'matches.show', 'matches.index') => 'mempool',
            $request->routeIs('ladder.show', 'ladder.strongest') || $section === 'mining' => 'season',
            $section === 'tournaments' => 'tournaments',
            $this->onGamePage() && ! $request->routeIs('matches.room', 'tournaments.*', 'challenges.*') => 'games',
            default => null,
        };
    }

    /**
     * Cross-game destinations of row 1 besides the chain rail: Clans.
     *
     * @return list<array{key: string, href: string, label: string}>
     */
    public function community(): array
    {
        return [
            ['key' => 'clans', 'href' => route('clans.index'), 'label' => __('Clans')],
        ];
    }

    /**
     * The chain rail of row 1 (plan "Mempool-Streifen", P4) and its links
     * under Everywhere on phones: the mempool (/matches, the matches of every
     * game), the season chain (/mining, where rated wins mine blocks) and
     * the casual matches (/matches?chain=casual), which never mine. The
     * mempool carries how many matches wait in it, one cached count like
     * the Tournaments badge: it runs on every page.
     *
     * `name` is the accessible name (it holds the visible `label`),
     * `current` whether the link is the page on screen.
     *
     * @return list<array{key: string, href: string, label: string, name: string, icon: string, current: bool, count: int|null, tag: string|null}>
     */
    public function chain(?string $section = null): array
    {
        $waiting = (int) Cache::remember(self::MEMPOOL_KEY, 60, fn (): int => MempoolStrip::waiting());
        $onMatches = $this->request->routeIs('matches.index');
        $chain = $onMatches ? $this->request->query('chain') : null;
        $filtered = $onMatches && $this->request->query('game') !== null;
        $tag = $this->seasonTag();

        return [
            [
                'key' => 'mempool', 'href' => route('matches.index'), 'label' => __('Mempool'),
                'name' => $waiting > 0 ? __('Mempool').', '.trans_choice(':count match waiting|:count matches waiting', $waiting) : __('Mempool'),
                'icon' => 'matches', 'current' => $onMatches && $chain === null && ! $filtered, 'count' => $waiting > 0 ? $waiting : null, 'tag' => null,
            ],
            [
                'key' => 'mining', 'href' => route('mining'), 'label' => __('Season'), 'name' => $tag === null ? __('Season chain') : __('Season chain').', '.$tag,
                'icon' => 'mining', 'current' => $section === 'mining', 'count' => null, 'tag' => $tag,
            ],
            [
                'key' => 'casual', 'href' => route('matches.index', ['chain' => 'casual']), 'label' => __('Casual'), 'name' => __('Casual chain'),
                // A plain match cube in grey, not the season's blocks: a casual match never mines one.
                'icon' => 'matches', 'current' => $chain === 'casual' && ! $filtered, 'count' => null, 'tag' => null,
            ],
        ];
    }

    /**
     * Tournaments, a top-level entry of row 1 and the tab bar, with the
     * number of tournaments open for sign-up right now (0: no badge). One
     * count query, cached for a minute: it runs on every page.
     *
     * @return array{href: string, label: string, open: int}
     */
    public function tournaments(): array
    {
        $open = (int) Cache::remember(self::OPEN_TOURNAMENTS_KEY, 60, fn (): int => Tournament::query()
            ->where('status', TournamentStatus::Signup)
            ->where('signup_closes_at', '>', now())
            ->count());

        return ['href' => route('tournaments.index'), 'label' => __('Tournaments'), 'open' => $open];
    }

    /**
     * "Block 0 soon" before the first season, "Live now" while one runs,
     * nothing between seasons. Asked once per page: the chain rail and the
     * phone's sheet both show it, and the state is a query.
     */
    public function seasonTag(): ?string
    {
        if ($this->seasonTagResolved) {
            return $this->seasonTag;
        }

        $this->seasonTagResolved = true;
        $state = Seasons::state();

        if ($state === 'between') {
            return $this->seasonTag = null;
        }

        return $this->seasonTag = $state === 'live' ? __('Live now') : __('Block 0 soon');
    }

    /**
     * The admin entry of row 1, with the number of open cases (disputes waiting), for admins only.
     *
     * @return array{href: string, count: int}|null
     */
    public function admin(): ?array
    {
        return $this->isAdmin ? ['href' => route('admin.disputes'), 'count' => self::openCases()] : null;
    }

    /**
     * The open cases (SeriesMatch::openCase()) for the admin badge on every
     * page an admin opens: Cache::flexible, fresh 30 s, then served while one
     * request recounts, up to 60 s (performance plan P2, S9). A series moving
     * into or out of a case and a new report forget it ({@see forgetOpenCases()}:
     * SeriesMatch and SeriesReport model events, and the guarded status
     * updates of SeriesService and AccountLinks, which write past the model).
     * A report turning old enough to be a case writes nothing: that shows
     * within the minute. A failing cache store is reported and the count is
     * taken directly.
     */
    public static function openCases(): int
    {
        $count = fn (): int => SeriesMatch::query()->openCase()->count();

        try {
            return (int) Cache::flexible(self::OPEN_CASES_KEY, [30, 60], $count);
        } catch (Throwable $e) {
            report($e);

            return $count();
        }
    }

    /** The admin badge counts anew, once the write is committed. */
    public static function forgetOpenCases(): void
    {
        DB::afterCommit(function (): void {
            try {
                Cache::forget(self::OPEN_CASES_KEY);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * The account menu of a logged-in player (the "You" section on phones).
     *
     * @return list<NavLink>
     */
    public function account(): array
    {
        $user = $this->user;

        if ($user === null) {
            return [];
        }

        // The clan a player is in, else an invite waiting for their answer (P16: both were only a notification away).
        // The same query a lazy read would run; explicit, so a viewer hydrated in a list (a test's actingAs) passes the guard.
        $clan = $user->loadMissing('clanMember.clan')->clanMember?->clan;
        $invite = $clan === null
            ? ClanInvite::query()->where('invitee_id', $user->id)->where('status', InviteStatus::Pending)->with('clan')->latest()->first()
            : null;

        return array_values(array_filter([
            // The own hub (P30); the public player page is one click from there.
            self::link('page', route('dashboard'), __('Your page'), 'user', 'account-page', 'mobile-page'),
            $this->upcoming($user),
            // The player's desks, game chats and match rooms in one list (DerCaddy, 2026-10-18), right below their matches.
            filled($user->pubkey) ? self::link('chats', route('me.chats'), __('Your chats'), 'chat-sheet', 'account-chats', 'mobile-chats') : null,
            match (true) {
                $clan !== null => self::link('clan', route('clans.show', $clan), __('Your clan'), 'clans', 'account-clan', 'mobile-clan'),
                $invite !== null => self::link('invite', route('invites.show', $invite), __('Clan invite from :clan', ['clan' => $invite->clan->name]), 'clans', 'account-clan-invite', 'mobile-clan-invite'),
                default => null,
            },
            // "Invite a friend": the picker, with the game of the context bar picked (InviteGames::contextGame()).
            self::link('invite-friend', route('invites.create'), __('Invite a friend'), 'link', 'account-invite', 'mobile-invite'),
            // Every correspondence game of the player, chess and board games alike (DerCaddy, 2026-11-12: "Deine Fernschachpartien" said chess alone).
            self::link('daily', route('me.correspondence'), __('Your correspondence games'), 'calendar'),
            self::link('settings', route('gaming.edit'), __('Settings'), 'settings', null, 'mobile-settings'),
            // Name, picture and Lightning address: the way in for players without a Nostr app (user 2026-10-25).
            self::link('profile', route('settings.profile'), $user->profile_event_at === null || $user->lud16 === null ? __('Set up name and Lightning') : __('Name and Lightning'), 'bolt', 'account-profile', 'mobile-profile'),
            self::link('notifications', route('settings.notifications'), __('Notifications'), 'bell', 'account-menu-notifications', 'mobile-notifications'),
            // Not "Chess settings": the account menu is the same for every game (DerCaddy, 2026-11-12). The page also holds the
            // sounds and the volume of every game, so it stays one click away under a name that fits them all.
            self::link('board-sounds', route('settings.chess'), __('Board and sounds'), 'settings', null, 'mobile-board-sounds'),
            self::link('badges', route('settings.badges'), __('Badges and sharing'), 'award', 'account-badges', 'mobile-badges'),
            $this->isAdmin || $this->isOrganizer ? self::link('tournaments', route('admin.tournaments'), __('Your tournaments'), 'trophy', 'account-tournaments', 'mobile-tournaments') : null,
        ]));
    }

    /**
     * The viewer's open match rooms and registered tournaments
     * (UpcomingEvents, 2026-10-02) with their count: the one event itself,
     * or home's "Your next match" card for several. Null with none.
     *
     * @return NavLink|null
     */
    public function upcoming(User $user): ?array
    {
        $items = app(UpcomingEvents::class)->for($user);

        if ($items->isEmpty()) {
            return null;
        }

        $href = $items->count() === 1 ? $items->first()->href : route('home').'#upcoming-h';

        return [...self::link('upcoming', $href, __('Your matches and events'), 'calendar', 'account-upcoming', 'mobile-upcoming'), 'count' => $items->count()];
    }

    /**
     * The strongest players across every game (P40), beside each game's
     * ladder in the context bar. It is one page for all games, so the game
     * hub leaves it out of the cards (it would repeat on each) and the phone
     * lists it once under Everywhere.
     *
     * @return NavLink
     */
    public static function strongest(): array
    {
        return self::link('strongest', route('ladder.strongest'), __('Strongest players'), 'award', null, 'mobile-strongest', __('Strongest'));
    }

    /**
     * Whether a link is the page on screen (`aria-current="page"` in the
     * context bar and the tab bar): its own URL, or a page of its `routes`
     * (the Replays tab on a replay, a week picked on the replays page).
     *
     * @param  NavLink  $link
     */
    public static function isCurrent(array $link): bool
    {
        $request = request();

        return $link['href'] === $request->fullUrl() || (($link['routes'] ?? []) !== [] && $request->routeIs(...$link['routes']));
    }

    /** @return NavLink */
    public static function link(string $key, string $href, string $label, string $icon, ?string $test = null, ?string $mobileTest = null, ?string $short = null, ?string $tab = null): array
    {
        return ['key' => $key, 'href' => $href, 'label' => $label, 'short' => $short ?? $label, 'icon' => $icon, 'test' => $test, 'mobileTest' => $mobileTest, 'tab' => $tab];
    }

    /**
     * @param  bool  $listed  the entry of a list of games: a group's home goes by the group's name and names its members
     * @return NavGame
     */
    private function describe(Game $game, ?string $lastAt, bool $listed = false): array
    {
        $slug = $game->slug();
        $modes = $game->modes();

        // Chess in ChessModes order: rapid, the default, first (plan "Schach Rapid und Clan", P3).
        if ($slug === 'chess') {
            $modes = array_map(fn (string $mode) => $modes[$mode], array_combine(ChessModes::all(), ChessModes::all()));
        }

        $kinds = array_values(array_filter([
            array_filter($modes, fn ($mode) => $mode->rates === 'player') !== [] ? 'solo' : null,
            array_filter($modes, fn ($mode) => $mode->rates === 'lineup' || $mode->boards !== []) !== [] ? 'clan' : null,
        ]));

        return [
            'slug' => $slug,
            'name' => $listed ? GameNames::listed($slug) : GameNames::game($slug),
            'short' => __($game->assets()->shortLabel),
            'colour' => $game->assets()->colour,
            'formats' => implode(', ', array_map(fn ($mode): string => __($mode->name), array_values($modes))),
            'kinds' => $kinds,
            'page' => GameNames::page($slug),
            'played' => $lastAt !== null,
            'lastAt' => $lastAt,
            // Played right here in the browser, or with the player's own copy of the game (PlayedOnOwnCopy).
            'browser' => ! $game instanceof PlayedOnOwnCopy,
            'kind' => $game->kind()->value,
            'meta' => ($listed ? HomeBoard::groupLine($slug) : null) ?? HomeBoard::menuLine($slug, $game->kind()),
            'actions' => $this->actions($game),
        ];
    }

    /**
     * What a player does in one game: the context bar of row 2, the game's
     * links in the hub and the first three tabs of the phone's tab bar
     * (`tab`: play, matches, ladder). These are the links of the games menu
     * before concept B, with their test hooks.
     *
     * @return list<NavLink>
     */
    private function actions(Game $game): array
    {
        $slug = $game->slug();
        $user = $this->user;
        $series = array_keys($this->registry->series());
        $firstSeries = ($series[0] ?? null) === $slug;
        $matches = route('matches.index', ['game' => $slug]);

        if ($slug === 'chess') {
            return array_values(array_filter([
                self::link('play', route('chess.lobby'), __('Play live'), 'bolt', null, null, __('Play'), 'play'),
                $user ? self::link('daily', route('me.correspondence'), __('Daily games'), 'calendar', null, null, __('Daily')) : null,
                $user ? self::link('challenge', route('chess.challenge'), __('Challenge a player'), 'send', 'games-menu-challenge', 'mobile-challenge-player', __('Challenge')) : null,
                self::link('watch', route('games.index'), __('Watch live'), 'eye', 'games-menu-live', 'mobile-live-games', __('Watch')),
                self::link('matches', $matches, __('Matches'), 'matches', null, null, null, 'matches'),
                // The rapid ladder first (user, 2026-10-05); blitz and daily by the ladder page's mode switch.
                self::link('ladder', route('ladder.show', ['chess', ChessModes::DEFAULT]), __('Ladder'), 'ladder', null, null, null, 'ladder'),
                self::strongest(),
                $user ? self::link('settings', route('settings.chess'), __('Chess settings'), 'settings', null, null, __('Settings')) : null,
            ]));
        }

        if ($game->kind() === GameKind::Board) {
            return array_values(array_filter([
                // A board game with live modes (Blockli: blitz and rapid, user 2026-10-11) plays them live on its page, as chess;
                // without them (nine men's morris, checkers: correspondence only) the page is where correspondence is played.
                $game instanceof \App\Games\BoardGame && $game->liveModes() !== []
                    ? self::link('play', GameNames::page($slug), __('Play live'), 'bolt', null, null, __('Play'), 'play')
                    : self::link('play', GameNames::page($slug), __('Play correspondence'), 'calendar', null, null, __('Play'), 'play'),
                // Correspondence (P8): one move a day, on its own page, for a board game that has the mode next to live ones.
                // Only while the page is routed: a route table cached with the switch off has none, and every page would answer 500.
                $game instanceof \App\Games\BoardGame && $game->liveModes() !== [] && $game->mode('correspondence') !== null && Route::has('board.correspondence') ? self::link('daily', route('board.correspondence', $slug), __('Correspondence'), 'calendar') : null,
                self::link('ladder', route('ladder.show', [$slug, array_key_first($game->modes())]), __('Ladder'), 'ladder', null, null, null, 'ladder'),
                self::link('rules', route('rules').'#'.$slug, __('Rules'), 'shield-check'),
                self::strongest(),
            ]));
        }

        // Blockfill (plan "Blockfill", P6): the game page first, then its weekly leaderboards in the ladder's place
        // (the tab bar is the same on both pages), its replays (a tab of their own on phones), and how a week works.
        if ($slug === Blockfill::SLUG && Route::has('stacker.play') && Route::has('scores.show')) {
            return array_values(array_filter([
                self::link('play', route('stacker.play'), __('Play'), 'bolt', null, null, __('Play'), 'play'),
                self::link('leaderboard', route('scores.show', $slug), __('Leaderboard'), 'trophy', null, null, null, 'ladder'),
                // Every replay the viewer may watch; the replay viewer and a shared moment (a replay too) mark this tab.
                Route::has('stacker.replays') ? [...self::link('replays', route('stacker.replays'), __('Replays'), 'play', null, null, null, 'replays'), 'routes' => ['stacker.replays', 'stacker.replay', 'stacker.moment']] : null,
                self::link('rules', route('rules').'#'.$slug, __('Rules'), 'shield-check'),
            ]));
        }

        // Hyperbitcoinization (plan "Hyperbitcoinization", P6): its lobby, its matches in the list, its own season
        // ladder (FFA points and Elo, never the Rating ladder of ladder.show) and its rules. Only while routed.
        if ($game->kind() === GameKind::Strategy && Route::has('hyper.index') && Route::has('hyper.ladder')) {
            return [
                self::link('play', route('hyper.index'), __('Play'), 'bolt', null, null, __('Play'), 'play'),
                self::link('matches', $matches, __('Matches'), 'matches', null, null, null, 'matches'),
                [...self::link('ladder', route('hyper.ladder'), __('Season ladder'), 'ladder', null, null, __('Ladder'), 'ladder'), 'routes' => ['hyper.ladder']],
                self::link('rules', route('rules').'#'.$slug, __('Rules'), 'shield-check'),
            ];
        }

        // Proof of Pong (plan "Proof of Pong", P4): its lobby, its matches in the list, its own Elo ladder (never the
        // Rating ladder of ladder.show) and its rules. Only while routed.
        if ($game->kind() === GameKind::Arcade && Route::has('pong.index') && Route::has('pong.ladder')) {
            return [
                self::link('play', route('pong.index'), __('Play'), 'bolt', null, null, __('Play'), 'play'),
                self::link('matches', $matches, __('Matches'), 'matches', null, null, null, 'matches'),
                [...self::link('ladder', route('pong.ladder'), __('Ladder'), 'ladder', null, null, null, 'ladder'), 'routes' => ['pong.ladder']],
                self::link('rules', route('rules').'#'.$slug, __('Rules'), 'shield-check'),
            ];
        }

        // A score game (plan "AoE2 und Trackmania", P4): its leaderboards and points ladder on one page; no matches,
        // no challenge, no Elo ladder.
        if ($game->kind() === GameKind::Score) {
            return [self::link('play', GameNames::page($slug), __('Leaderboards'), 'trophy', null, null, __('Play'), 'play')];
        }

        if (in_array($slug, $series, true)) {
            return array_values(array_filter([
                // Rocket League leads with its tournaments and prizes (user, 2026-10-07: one game bar, no second tab row on the page).
                $slug === 'rocket-league' ? [...self::link('prizes', route('tournaments.index', ['game' => $slug]), __('Tournaments & prizes'), 'trophy', null, null, __('Prizes')), 'accent' => true] : null,
                self::link('play', GameNames::page($slug), __('Overview'), 'trophy', null, null, __('Play'), 'play'),
                self::link('matches', $matches, __('Matches'), 'matches', null, null, null, 'matches'),
                $user ? self::link('challenge', route('challenges.create', $firstSeries ? [] : ['game' => $slug]), __('Challenge a clan'), 'send',
                    $firstSeries ? 'games-menu-challenge-clan' : 'games-menu-challenge-clan-'.$slug, $firstSeries ? 'mobile-challenge-clan' : 'mobile-challenge-clan-'.$slug, __('Challenge')) : null,
                self::link('ladder', route('ladder.show', [$slug, array_key_first($game->modes())]), __('Ladder'), 'ladder', null, null, null, 'ladder'),
                self::strongest(),
            ]));
        }

        // A registered game without its own pages yet: its page is the only link.
        return [self::link('play', GameNames::page($slug), __('Overview'), 'trophy', null, null, __('Play'), 'play')];
    }

    /**
     * When the viewer last played each game: one query for chess, one for the
     * series games (by the lineups they sit in). Empty for guests.
     *
     * @return array<string, string>
     */
    private function lastPlayed(): array
    {
        $user = $this->user;

        if ($user === null) {
            return [];
        }

        $last = [];
        $chess = ChessGame::query()->where(fn ($query) => $query->where('white_id', $user->id)->orWhere('black_id', $user->id))->max('created_at');

        if ($chess !== null) {
            $last['chess'] = (string) $chess;
        }

        $series = DB::table('series_matches')
            ->join('lineup_seats', fn ($join) => $join->on('lineup_seats.lineup_id', '=', 'series_matches.challenger_lineup_id')->orOn('lineup_seats.lineup_id', '=', 'series_matches.challenged_lineup_id'))
            ->where('lineup_seats.user_id', $user->id)
            ->groupBy('series_matches.game')
            ->selectRaw('series_matches.game as game, max(series_matches.created_at) as last_at')
            ->pluck('last_at', 'game');

        foreach ($series as $game => $at) {
            $last[(string) $game] = (string) $at;
        }

        // The board games next to chess (plan "Mühle und Dame", P5), one query for all of them.
        if ($this->registry->boards() !== []) {
            $boards = DB::table('board_games')->where(fn ($query) => $query->where('white_id', $user->id)->orWhere('black_id', $user->id))
                ->groupBy('game')->selectRaw('game, max(created_at) as last_at')->pluck('last_at', 'game');

            foreach ($boards as $game => $at) {
                $last[(string) $game] = (string) $at;
            }
        }

        // Hyperbitcoinization (P6): the seats the viewer took, one query.
        if ($this->registry->find(Hyperbitcoinization::SLUG) !== null) {
            $hyper = DB::table('hyper_seats')->where('user_id', $user->id)->max('created_at');

            if ($hyper !== null) {
                $last[Hyperbitcoinization::SLUG] = (string) $hyper;
            }
        }

        // Proof of Pong (P4): the live matches the viewer played, one query.
        if ($this->registry->find(ProofOfPong::SLUG) !== null) {
            $pong = DB::table('pong_matches')->where(fn ($query) => $query->where('left_id', $user->id)->orWhere('right_id', $user->id))->max('created_at');

            if ($pong !== null) {
                $last[ProofOfPong::SLUG] = (string) $pong;
            }
        }

        return $last;
    }

    private function gameOfBoardGame(mixed $boardGame): ?string
    {
        if ($boardGame instanceof BoardGame) {
            return $boardGame->game;
        }

        return is_numeric($boardGame) ? BoardGame::query()->whereKey((int) $boardGame)->value('game') : null;
    }

    /** The room's `{match}` arrives bound (its mount takes a SeriesMatch), the match page's as the number. */
    private function gameOfMatch(mixed $number): ?string
    {
        if ($number instanceof SeriesMatch) {
            return $number->game;
        }

        if (! is_numeric($number)) {
            return null;
        }

        $game = SeriesMatch::query()->where('number', (int) $number)->value('game');

        return is_string($game) ? $game : (ChessGame::query()->where('number', (int) $number)->exists() ? 'chess' : null);
    }

    private function gameOfTournament(mixed $tournament): ?string
    {
        $game = $tournament instanceof Tournament ? $tournament->game : (is_numeric($tournament) ? Tournament::query()->whereKey((int) $tournament)->value('game') : null);

        return is_string($game) && $this->registry->find($game) !== null ? $game : null;
    }
}
