<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A rated chess challenge to one opponent (plan "mining wizard", P4):
     * `rated` on a live invite (rapid, blitz) and on a daily challenge asks
     * for a rated game, which the accept pins the trust gate for
     * (RatedChess::pin), as `board_challenges.rated` does for board games.
     */
    public function up(): void
    {
        Schema::table('chess_invites', function (Blueprint $table) {
            $table->boolean('rated')->default(false);
        });

        Schema::table('chess_challenges', function (Blueprint $table) {
            $table->boolean('rated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('chess_invites', function (Blueprint $table) {
            $table->dropColumn('rated');
        });

        Schema::table('chess_challenges', function (Blueprint $table) {
            $table->dropColumn('rated');
        });
    }
};
