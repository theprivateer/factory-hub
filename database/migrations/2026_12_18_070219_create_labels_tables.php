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
        Schema::create('label_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('type');
            $table->string('colour', 7);
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('label_group_id')->nullable()->constrained('label_groups')->restrictOnDelete();
            $table->string('name');
            $table->string('colour', 7);
            $table->text('description')->nullable();
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();
        });

        DB::statement('CREATE UNIQUE INDEX label_groups_name_lower_unique ON label_groups (lower(name))');
        DB::statement('CREATE UNIQUE INDEX labels_name_lower_unique ON labels (lower(name))');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('labels');
        Schema::dropIfExists('label_groups');
    }
};
