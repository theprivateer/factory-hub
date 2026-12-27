<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Issues that already exist get version 1 from their current description, actor and creation
     * time, which is accurate because nothing could edit a description before this.
     */
    public function up(): void
    {
        Schema::create('description_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->text('body')->nullable();
            $table->morphs('actor');
            $table->timestamp('created_at')->nullable();

            $table->unique(['issue_id', 'version']);
        });

        DB::table('description_versions')->insertUsing(
            ['issue_id', 'version', 'body', 'actor_type', 'actor_id', 'created_at'],
            DB::table('issues')->select(['id', DB::raw('1'), 'description', 'actor_type', 'actor_id', 'created_at']),
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('description_versions');
    }
};
