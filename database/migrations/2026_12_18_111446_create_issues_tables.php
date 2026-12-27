<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('status')->default('triage');
            $table->unsignedTinyInteger('priority')->default(0);
            $table->foreignId('reporter_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('initiative_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->morphs('actor');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'number']);
            $table->index(['project_id', 'status']);
            $table->index('parent_id');
            $table->index('initiative_id');
        });

        Schema::create('issue_label', function (Blueprint $table) {
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('label_id')->constrained()->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['issue_id', 'label_id']);
        });

        Schema::create('issue_status_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->morphs('actor');
            $table->timestamp('created_at')->nullable();

            $table->index(['issue_id', 'to_status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('issue_status_changes');
        Schema::dropIfExists('issue_label');
        Schema::dropIfExists('issues');
    }
};
