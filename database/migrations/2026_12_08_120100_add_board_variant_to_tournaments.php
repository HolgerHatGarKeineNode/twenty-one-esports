<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The variant a tournament's games of a game with variants are played in
     * (VariantGame, Blockli Go's block breaker): one of the game's variants,
     * or `random` for a draw per pairing, every game of a pairing the same.
     * Null for every other tournament, and for one from before: the game's
     * default (`esports.board_games.games.*.variant`).
     */
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->string('board_variant', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            $table->dropColumn('board_variant');
        });
    }
};
