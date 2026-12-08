<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('edi_profile_directions', function (Blueprint $table): void {
            $table->string('interchange_counter_prefix', 20)->default('REF')->after('filename_pattern');
            $table->string('message_counter_prefix', 20)->default('MSG')->after('interchange_counter_prefix');
            $table->unsignedTinyInteger('counter_padding')->default(4)->after('message_counter_prefix');
        });

        // Preserve the existing MSC references: REF0001 and MSC0002...
        $mscProfiles = DB::table('edi_profiles')->where('legacy_key', 'MSC')->pluck('profile_id');
        DB::table('edi_profile_directions')->whereIn('profile_id', $mscProfiles)->update([
            'interchange_counter_prefix' => 'REF',
            'message_counter_prefix' => 'MSC',
            'counter_padding' => 4,
        ]);
    }

    public function down(): void
    {
        Schema::table('edi_profile_directions', function (Blueprint $table): void {
            $table->dropColumn(['interchange_counter_prefix', 'message_counter_prefix', 'counter_padding']);
        });
    }
};
