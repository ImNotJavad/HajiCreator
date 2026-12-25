<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode', 20)->default('web_text'); // copy | forward | web_text
            $table->text('message_text')->nullable();
            $table->bigInteger('from_chat_id')->nullable();
            $table->bigInteger('telegram_message_id')->nullable();
            $table->string('target_filter', 30)->default('all'); // all | active_recent | admins
            $table->string('status', 20)->default('pending')->index(); // pending | running | paused | completed | cancelled
            $table->unsignedBigInteger('last_user_id')->default(0);
            $table->unsignedInteger('total_targets')->default(0);
            $table->unsignedInteger('ok_count')->default(0);
            $table->unsignedInteger('fail_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('scheduled_deletions', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('chat_id');
            $table->bigInteger('message_id');
            $table->string('action', 20)->default('delete'); // delete | edit
            $table->timestamp('due_at')->index();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('daily_stats', function (Blueprint $table) {
            $table->string('date_jalali', 10)->primary();
            $table->date('date_gregorian')->index();
            $table->unsignedInteger('total_users')->default(0);
            $table->unsignedInteger('new_users')->default(0);
            $table->unsignedInteger('total_downloads')->default(0);
            $table->unsignedInteger('unique_downloads')->default(0);
            $table->timestamps();
        });

        Schema::create('bot_settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->text('value')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('web_login_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('telegram_id')->index();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_login_tokens');
        Schema::dropIfExists('bot_settings');
        Schema::dropIfExists('daily_stats');
        Schema::dropIfExists('scheduled_deletions');
        Schema::dropIfExists('broadcasts');
    }
};
