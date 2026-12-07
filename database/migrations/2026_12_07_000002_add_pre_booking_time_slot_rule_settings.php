<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->boolean('prein_booking_time_slot_rule_enabled')->default(true)->after('booking_time_slot_rule_enabled');
            $table->boolean('preout_booking_time_slot_rule_enabled')->default(true)->after('prein_booking_time_slot_rule_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn(['prein_booking_time_slot_rule_enabled', 'preout_booking_time_slot_rule_enabled']);
        });
    }
};
