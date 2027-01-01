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
        Schema::create('github_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('delivery_id')->unique();

            // GitHub decides how long its text and how big its numbers are, so none has a limit that could refuse one.
            $table->text('action');
            $table->unsignedBigInteger('repository_id');
            $table->text('repository_name');
            $table->unsignedBigInteger('number');
            $table->text('title');
            $table->text('body')->nullable();
            $table->text('url');
            $table->text('head_branch');
            $table->text('state');
            $table->boolean('draft');
            $table->boolean('merged');
            $table->timestamp('pull_request_updated_at');

            $table->timestamp('handled_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('github_deliveries');
    }
};
