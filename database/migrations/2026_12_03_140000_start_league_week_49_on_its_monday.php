<?php

use App\Games\Blockfill;
use App\Games\TrackmaniaNationsForever;
use App\Support\Scores\LeagueWeekDrafts;
use App\Support\Stacker\BlockfillWeeks;
use App\Support\Tmnf\TmnfWeeks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;

/**
 * Week 49 of 2026 (from Monday 2026-11-30) was approved by nobody, so
 * neither Blockfill nor TMNF opened it, and the runs of its players counted
 * on no board. It starts on its Monday now, on the rules they played
 * (LeagueWeekDrafts::backdate(); user 2026-12-03: "als wäre alles gut
 * gewesen"), and each board is read at once. Nothing once that week is over.
 *
 * Not reversible: the week's runs count on its board.
 */
return new class extends Migration
{
    public function up(): void
    {
        $start = CarbonImmutable::parse('2026-11-30 00:00', BlockfillWeeks::TIMEZONE);
        $drafts = app(LeagueWeekDrafts::class);

        foreach ([Blockfill::SLUG => BlockfillWeeks::class, TrackmaniaNationsForever::SLUG => TmnfWeeks::class] as $game => $weeks) {
            try {
                if ($drafts->backdate($game, $start) !== null) {
                    app($weeks)->sweep();
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    public function down(): void
    {
        //
    }
};
