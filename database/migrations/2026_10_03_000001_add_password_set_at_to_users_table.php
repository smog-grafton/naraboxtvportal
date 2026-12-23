<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'password_set_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->timestamp('password_set_at')->nullable()->after('password');
            });
        }

        // Existing accounts without social identities were created with a
        // user-chosen password. Social accounts are marked when a password is
        // successfully used or reset, avoiding treating generated secrets as passwords.
        DB::table('users')->whereNull('password_set_at')->where('email', 'not like', '%@phone-auth.local')->whereNotExists(function ($query) {
            $query->selectRaw('1')->from('social_accounts')->whereColumn('social_accounts.user_id', 'users.id');
        })->update(['password_set_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'password_set_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('password_set_at');
            });
        }
    }
};
