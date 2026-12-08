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
            $table->string('filename_direction_code', 20)->default('GIE')->after('filename_pattern');
        });

        DB::table('edi_profile_directions')->where('direction', 'OUT')->update(['filename_direction_code' => 'GOE']);
    }

    public function down(): void
    {
        Schema::table('edi_profile_directions', function (Blueprint $table): void {
            $table->dropColumn('filename_direction_code');
        });
    }
};
