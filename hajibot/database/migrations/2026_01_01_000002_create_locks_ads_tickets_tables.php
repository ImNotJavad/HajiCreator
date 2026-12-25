<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lock_channels', function (Blueprint $table) {
            $table->id();
            $table->string('channel_identifier', 120);
            $table->string('title', 200)->nullable();
            $table->string('invite_link', 500)->nullable();
            $table->string('kind', 20)->default('public'); // public | private | temp | seen
            $table->boolean('is_active')->default(true);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['kind', 'is_active', 'expires_at']);
        });

        Schema::create('ad_banners', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->default('text'); // text | telegram_media | web_banner
            $table->bigInteger('telegram_chat_id')->nullable();
            $table->bigInteger('telegram_message_id')->nullable();
            $table->string('title', 200)->nullable();
            $table->text('text')->nullable();
            $table->string('image_path', 500)->nullable();
            $table->string('target_url', 500)->nullable();
            $table->string('position', 10)->default('back'); // front | back
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'position']);
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('subject', 200)->nullable();
            $table->string('status', 20)->default('open'); // open | answered | closed
            $table->string('channel', 20)->default('telegram'); // telegram | web
            $table->timestamps();

            $table->index(['status', 'id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ticket_id')->constrained('tickets')->cascadeOnDelete();
            $table->foreignId('sender_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('sender_role', 20)->default('user'); // user | admin
            $table->text('body');
            $table->bigInteger('telegram_message_id')->nullable();
            $table->string('attachment_path', 500)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_messages');
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ad_banners');
        Schema::dropIfExists('lock_channels');
    }
};
