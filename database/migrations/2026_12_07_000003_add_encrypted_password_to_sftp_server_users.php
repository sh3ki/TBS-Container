<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sftp_server_users', function (Blueprint $table) {
            $table->text('password_encrypted')->nullable()->after('client_code');
        });
    }

    public function down(): void
    {
        Schema::table('sftp_server_users', function (Blueprint $table) {
            $table->dropColumn('password_encrypted');
        });
    }
};
