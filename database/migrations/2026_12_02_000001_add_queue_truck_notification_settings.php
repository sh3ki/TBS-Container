<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->text('queue_notification_title')->nullable();
        });

        Schema::table('queue_status_messages', function (Blueprint $table): void {
            $table->text('notification_message')->nullable();
            $table->boolean('notification_enabled')->default(false);
        });

        Schema::table('queue_standby_status', function (Blueprint $table): void {
            $table->text('notification_message')->nullable();
            $table->boolean('notification_enabled')->default(false);
        });

        DB::table('app_settings')->where('setting_id', 1)->update([
            'queue_notification_title' => '<strong>Queue Notification</strong>',
        ]);

        DB::table('queue_status_messages')->update([
            'notification_message' => DB::raw('message'),
        ]);

        DB::table('queue_standby_status')->update([
            'notification_message' => DB::raw('message'),
        ]);

        Schema::create('queue_notifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('queue_entry_id')->constrained('queue_entries')->cascadeOnDelete();
            $table->string('queue_status', 30)->nullable()->index();
            $table->foreignId('standby_status_id')->nullable()->constrained('queue_standby_status')->nullOnDelete();
            $table->text('title')->nullable();
            $table->text('message');
            $table->timestamps();
            $table->index(['queue_entry_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('queue_notifications');
        Schema::table('queue_standby_status', function (Blueprint $table): void {
            $table->dropColumn(['notification_message', 'notification_enabled']);
        });
        Schema::table('queue_status_messages', function (Blueprint $table): void {
            $table->dropColumn(['notification_message', 'notification_enabled']);
        });
        Schema::table('app_settings', function (Blueprint $table): void {
            $table->dropColumn('queue_notification_title');
        });
    }
};
