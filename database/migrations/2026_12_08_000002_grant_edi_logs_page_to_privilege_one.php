<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $pageId = DB::table('pages')->where('page', 'edi-logs')->value('p_id');
        if ($pageId === null) return;

        DB::table('pages_access')->updateOrInsert(
            ['page_id' => $pageId, 'privilege' => 1],
            ['acs_edit' => 0, 'acs_delete' => 0]
        );
    }

    public function down(): void
    {
        $pageId = DB::table('pages')->where('page', 'edi-logs')->value('p_id');
        if ($pageId === null) return;

        DB::table('pages_access')
            ->where('page_id', $pageId)
            ->where('privilege', 1)
            ->delete();
    }
};
