<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The variant a live search or a live invite asks for, in a game with
     * variants (VariantGame, Blockli Go's block breaker): one of the game's
     * variants, or `random` (App\Support\Board\VariantChoice). Null for every
     * other game, and for a row from before: it counts as `random`.
     */
    public function up(): void
    {
        Schema::table('board_queue_entries', function (Blueprint $table) {
            $table->string('variant', 32)->nullable();
        });

        Schema::table('board_invites', function (Blueprint $table) {
            $table->string('variant', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('board_queue_entries', function (Blueprint $table) {
            $table->dropColumn('variant');
        });

        Schema::table('board_invites', function (Blueprint $table) {
            $table->dropColumn('variant');
        });
    }
};
