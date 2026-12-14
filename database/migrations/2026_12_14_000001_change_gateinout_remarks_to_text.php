<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pre_inventory', function (Blueprint $table): void {
            $table->text('remarks')->nullable()->change();
        });

        Schema::table('inventory', function (Blueprint $table): void {
            $table->text('remarks')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('pre_inventory', function (Blueprint $table): void {
            $table->string('remarks', 255)->nullable()->change();
        });

        Schema::table('inventory', function (Blueprint $table): void {
            $table->string('remarks', 255)->nullable()->change();
        });
    }
};
