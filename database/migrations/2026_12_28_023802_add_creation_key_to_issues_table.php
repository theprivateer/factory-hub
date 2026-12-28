<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The key is whatever made the issue chose for it, so that asking again after a lost answer finds
     * the issue instead of making another.
     */
    public function up(): void
    {
        Schema::table('issues', function (Blueprint $table) {
            $table->uuid('creation_key')->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table) {
            $table->dropUnique(['creation_key']);
            $table->dropColumn('creation_key');
        });
    }
};
