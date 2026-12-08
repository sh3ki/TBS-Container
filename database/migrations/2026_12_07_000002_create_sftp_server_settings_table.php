<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sftp_server_settings', function (Blueprint $table) {
            $table->id('setting_id');
            $table->unsignedSmallInteger('port')->default(22);
            $table->timestamps();
        });

        DB::table('sftp_server_settings')->insert([
            'setting_id' => 1,
            'port' => 22,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('sftp_server_settings');
    }
};
