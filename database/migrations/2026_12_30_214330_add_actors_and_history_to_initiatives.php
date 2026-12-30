<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. Initiatives share issues' `description_versions`, where the checks keep what issues had: a
     * version is always of one issue or one initiative, and an issue's always has its actor.
     *
     * Who made the initiatives that already exist isn't known, so they get no actor. Each gets version 1 from its current
     * description, dated when it was last updated, the latest that text can have been written.
     */
    public function up(): void
    {
        Schema::table('initiatives', function (Blueprint $table) {
            $table->nullableMorphs('actor');
        });

        Schema::create('initiative_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('initiative_id')->constrained()->cascadeOnDelete();
            $table->string('field');
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->morphs('actor');
            $table->timestamp('created_at')->nullable();

            $table->index(['initiative_id', 'id']);
        });

        Schema::table('description_versions', function (Blueprint $table) {
            $table->unsignedBigInteger('issue_id')->nullable()->change();
            $table->string('actor_type')->nullable()->change();
            $table->unsignedBigInteger('actor_id')->nullable()->change();
            $table->foreignId('initiative_id')->nullable()->constrained()->cascadeOnDelete();

            $table->unique(['initiative_id', 'version']);
        });

        DB::statement('ALTER TABLE description_versions ADD CONSTRAINT description_versions_owner_check CHECK (num_nonnulls(issue_id, initiative_id) = 1)');
        DB::statement('ALTER TABLE description_versions ADD CONSTRAINT description_versions_actor_check CHECK (num_nonnulls(actor_type, actor_id) = 2 OR (num_nonnulls(actor_type, actor_id) = 0 AND issue_id IS NULL))');

        DB::table('description_versions')->insertUsing(
            ['initiative_id', 'version', 'body', 'created_at'],
            DB::table('initiatives')->select(['id', DB::raw('1'), 'description', DB::raw('coalesce(updated_at, created_at)')])->orderBy('id'),
        );
    }

    /**
     * Reverse the migrations. The initiatives' history is lost: who made them, their changes and their versions. Issues'
     * versions stay as they are.
     */
    public function down(): void
    {
        DB::table('description_versions')->whereNotNull('initiative_id')->delete();

        DB::statement('ALTER TABLE description_versions DROP CONSTRAINT description_versions_owner_check, DROP CONSTRAINT description_versions_actor_check');

        Schema::table('description_versions', function (Blueprint $table) {
            $table->dropUnique(['initiative_id', 'version']);
            $table->dropConstrainedForeignId('initiative_id');

            $table->unsignedBigInteger('issue_id')->nullable(false)->change();
            $table->string('actor_type')->nullable(false)->change();
            $table->unsignedBigInteger('actor_id')->nullable(false)->change();
        });

        Schema::dropIfExists('initiative_changes');

        Schema::table('initiatives', function (Blueprint $table) {
            $table->dropMorphs('actor');
        });
    }
};
