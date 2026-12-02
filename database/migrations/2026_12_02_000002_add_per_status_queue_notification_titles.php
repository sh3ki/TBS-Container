<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('queue_status_messages', function (Blueprint $table): void {
            $table->text('notification_title')->nullable();
        });
        Schema::table('queue_standby_status', function (Blueprint $table): void {
            $table->text('notification_title')->nullable();
        });

        DB::table('queue_status_messages')->update(['notification_title' => DB::raw('UPPER(status)')]);
        DB::table('queue_standby_status')->update(['notification_title' => DB::raw('name')]);
    }

    public function down(): void
    {
        Schema::table('queue_standby_status', function (Blueprint $table): void {
            $table->dropColumn('notification_title');
        });
        Schema::table('queue_status_messages', function (Blueprint $table): void {
            $table->dropColumn('notification_title');
        });
    }
};
