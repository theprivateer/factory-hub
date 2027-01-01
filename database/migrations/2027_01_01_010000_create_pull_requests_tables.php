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
        Schema::create('pull_requests', function (Blueprint $table) {
            $table->id();

            // As in github_deliveries, none of GitHub's text or numbers has a limit that could refuse one.
            $table->unsignedBigInteger('repository_id');
            $table->text('repository_name');
            $table->unsignedBigInteger('number');
            $table->text('title');
            $table->text('url');
            $table->text('state');
            $table->timestamp('pull_request_updated_at');
            $table->timestamps();

            $table->unique(['repository_id', 'number']);
        });

        Schema::create('issue_pull_request', function (Blueprint $table) {
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pull_request_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->primary(['issue_id', 'pull_request_id']);
            $table->index('pull_request_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('issue_pull_request');
        Schema::dropIfExists('pull_requests');
    }
};
