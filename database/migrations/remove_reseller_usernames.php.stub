<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // SQLite must be able to disable foreign keys while rebuilding the users table.
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('username')->nullable()->change();
        });

        DB::table('users')
            ->whereIn('id', DB::table('resellers')->select('user_id'))
            ->update(['username' => null]);
    }

    public function down(): void
    {
        // Old usernames were removed. The email guard guarantees uniqueness in the same scope.
        DB::table('users')->whereNull('username')->update(['username' => DB::raw('email')]);

        Schema::table('users', function (Blueprint $table): void {
            $table->string('username')->nullable(false)->change();
        });
    }
};
