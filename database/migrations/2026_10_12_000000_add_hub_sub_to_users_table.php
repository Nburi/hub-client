<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remembers which hub account belongs to which local user (`sub` from the hub).
 * Nullable and additive: existing accounts keep working, they get linked on their first
 * "Mit nothing-to-do anmelden".
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'hub_sub')) {
            return; // published twice or added by hand: nothing to do
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('hub_sub', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'hub_sub')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['hub_sub']);
            $table->dropColumn('hub_sub');
        });
    }
};
