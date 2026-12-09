<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queue_standby_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('standby_status_id')->constrained('queue_standby_status')->cascadeOnDelete();
            $table->enum('direction', ['IN', 'OUT']);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
            $table->unique(['standby_status_id', 'direction']);
            $table->index(['direction', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_standby_rules');
    }
};
