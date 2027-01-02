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
        // What each thing in Linear became in Hub. Several can become one, such as a label that several teams have.
        Schema::create('linear_records', function (Blueprint $table) {
            $table->id();
            $table->string('linear_id')->unique();
            $table->morphs('record');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('linear_records');
    }
};
