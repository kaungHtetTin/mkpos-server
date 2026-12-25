<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_receipts', function (Blueprint $table) {
            $table->foreignId('business_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->string('operation', 150);
            $table->unsignedBigInteger('record_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['business_id', 'user_id', 'request_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_receipts');
    }
};
