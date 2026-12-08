<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('pages')
            ->where('page', 'edi-logs')
            ->update(['page_icon' => 'file-clock']);
    }

    public function down(): void
    {
        DB::table('pages')
            ->where('page', 'edi-logs')
            ->update(['page_icon' => 'fa fa-fw fa-file-text-o']);
    }
};
