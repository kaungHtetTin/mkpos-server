<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_activity_days', function (Blueprint $table) {
            $table->id();
            $table->string('audience', 20);
            $table->unsignedBigInteger('user_id');
            $table->date('day');
            $table->unique(['audience', 'user_id', 'day']);
            $table->index(['audience', 'day', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_activity_days');
    }
};
