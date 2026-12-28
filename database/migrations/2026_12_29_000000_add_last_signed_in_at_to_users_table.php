<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. People who have signed in already get the time they last used a link, which was the only way in.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_signed_in_at')->nullable();
        });

        DB::statement('UPDATE users SET last_signed_in_at = (SELECT MAX(used_at) FROM login_tokens WHERE login_tokens.user_id = users.id)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_signed_in_at');
        });
    }
};
