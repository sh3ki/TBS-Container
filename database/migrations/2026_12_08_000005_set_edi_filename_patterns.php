<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('edi_profiles')
            ->where('filename_pattern', 'edi_{profile}_{datetime}.txt')
            ->update(['filename_pattern' => '{client}{direction}{datetime}.{file_type}']);
    }

    public function down(): void
    {
        DB::table('edi_profiles')
            ->where('filename_pattern', '{client}{direction}{datetime}.{file_type}')
            ->update(['filename_pattern' => 'edi_{profile}_{datetime}.txt']);
    }
};
