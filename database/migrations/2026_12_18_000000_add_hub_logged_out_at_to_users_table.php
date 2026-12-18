<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Überall abmelden" (back-channel logout, OpenID Connect Back-Channel Logout 1.0): when the hub says a
 * person signed out, the app stores *when* here. Every session of that person that started at or before
 * this moment is ended by the `hub.session` middleware, whatever the session driver is
 * (HubAccounts::endSessions()).
 *
 * Additive and nullable: nobody is logged out by adding the column. The column name is
 * `logout.backchannel.column` in config/hub-client.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'hub_logged_out_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('hub_logged_out_at')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'hub_logged_out_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('hub_logged_out_at');
        });
    }
};
