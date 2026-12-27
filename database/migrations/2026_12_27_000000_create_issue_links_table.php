<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('issue_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('related_issue_id')->constrained('issues')->cascadeOnDelete();
            $table->string('type');
            $table->morphs('actor');
            $table->timestamp('created_at')->nullable();

            $table->unique(['issue_id', 'related_issue_id', 'type']);
            $table->index(['related_issue_id', 'type']);
        });

        // An issue has one original at most. The schema builder has no partial indexes; SQLite and Postgres both do.
        DB::statement("create unique index issue_links_one_original_unique on issue_links (issue_id) where type = 'duplicate_of'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('issue_links');
    }
};
