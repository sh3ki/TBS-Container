<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sftp_server_users', function (Blueprint $table) {
            $table->id('sftp_user_id');
            $table->string('username', 64)->unique();
            $table->string('client_code', 80)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->integer('created_by')->nullable();
            $table->foreign('created_by')->references('user_id')->on('users')->nullOnDelete();
            $table->timestamp('password_generated_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sftp_server_users');
    }
};
