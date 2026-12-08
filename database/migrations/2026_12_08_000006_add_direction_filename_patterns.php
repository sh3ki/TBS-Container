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
            $table->string('filename_pattern', 180)->default('{client}{direction}{datetime}.{file_type}')->after('file_type');
        });

        DB::table('edi_profile_directions')->update(['filename_pattern' => '{client}{direction}{datetime}.{file_type}']);
    }

    public function down(): void
    {
        Schema::table('edi_profile_directions', function (Blueprint $table): void {
            $table->dropColumn('filename_pattern');
        });
    }
};
