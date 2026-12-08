<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The variant a correspondence challenge asks for, in a game with variants
     * (VariantGame, Blockli Go's block breaker): one of the game's variants, or
     * `random` for a draw at the accept. Null for every other game, and for a
     * challenge from before: the game's default (`esports.board_games.games.*.variant`).
     */
    public function up(): void
    {
        Schema::table('board_challenges', function (Blueprint $table) {
            $table->string('variant', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('board_challenges', function (Blueprint $table) {
            $table->dropColumn('variant');
        });
    }
};
