<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks accounts the hub created from "Mit nothing-to-do anmelden": their password is random and
 * nobody chose it. "Von nothing-to-do trennen" waits until the person sets a real one
 * (HubAccounts::markPasswordSet()), otherwise they would lock themselves out.
 *
 * Additive and nullable-safe: existing accounts get `false` = "has a password of their own".
 * The column name is `accounts.password_unset_column` in config/hub-client.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'hub_password_unset')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('hub_password_unset')->default(false);
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'hub_password_unset')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('hub_password_unset');
        });
    }
};
