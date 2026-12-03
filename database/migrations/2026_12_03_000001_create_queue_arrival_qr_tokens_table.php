<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queue_arrival_qr_tokens', function (Blueprint $table): void {
            $table->id();
            $table->string('normalized_plate', 100)->index();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->unsignedBigInteger('created_by')->nullable()->index();
            $table->timestamp('consumed_at')->nullable()->index();
            $table->unsignedBigInteger('consumed_by')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_arrival_qr_tokens');
    }
};
