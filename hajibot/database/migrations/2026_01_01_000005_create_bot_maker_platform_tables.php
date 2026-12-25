<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('coins')->default(50)->after('violations');
            $table->foreignId('referred_by')->nullable()->after('coins')->constrained('users')->nullOnDelete();
            $table->string('referral_code', 32)->nullable()->unique()->after('referred_by');
            $table->unsignedInteger('bot_slots')->default(2)->after('referral_code');
        });

        Schema::create('managed_bots', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('username', 100)->index();
            $table->text('bot_token')->nullable(); // encrypted via model cast
            $table->string('webhook_secret', 64);
            $table->string('template_slug', 40)->default('blank');
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('is_sandbox')->default(false);
            $table->text('welcome_text')->nullable();
            $table->text('fallback_text')->nullable();
            $table->json('settings')->nullable();
            $table->string('blueprint_code', 40)->nullable()->unique();
            $table->unsignedInteger('members_count')->default(0);
            $table->timestamp('last_update_at')->nullable();
            $table->timestamps();
        });

        Schema::create('bot_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('managed_bots')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('bot_nodes')->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('node_type', 25)->default('message'); // submenu | message | bundle | url | command | keyword | coins | wheel | support
            $table->string('display_mode', 15)->default('reply'); // reply | inline
            $table->string('trigger_value', 120)->nullable()->index();
            $table->text('response_text')->nullable();
            $table->foreignId('bundle_id')->nullable()->constrained('media_bundles')->nullOnDelete();
            $table->string('url', 500)->nullable();
            $table->string('required_channel', 120)->nullable();
            $table->unsignedInteger('coin_cost')->default(0);
            $table->boolean('auto_edit')->default(false);
            $table->unsignedInteger('row_order')->default(0);
            $table->unsignedInteger('col_order')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->index(['bot_id', 'parent_id', 'is_active']);
        });

        Schema::create('bot_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('managed_bots')->cascadeOnDelete();
            $table->unsignedBigInteger('user_telegram_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120)->default('کاربر');
            $table->string('username', 100)->nullable();
            $table->string('role', 20)->default('user'); // user | admin | owner
            $table->string('step', 100)->nullable();
            $table->text('step_payload')->nullable();
            $table->unsignedBigInteger('current_menu_id')->nullable();
            $table->bigInteger('coins')->default(0);
            $table->unsignedInteger('referrals_count')->default(0);
            $table->unsignedBigInteger('referred_by_tg_id')->nullable();
            $table->boolean('is_banned')->default(false);
            $table->unsignedInteger('violations')->default(0);
            $table->timestamp('flood_until')->nullable();
            $table->timestamps();

            $table->unique(['bot_id', 'user_telegram_id']);
        });

        Schema::create('bot_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('bot_id')->nullable()->constrained('managed_bots')->nullOnDelete();
            $table->foreignId('bundle_id')->nullable()->constrained('media_bundles')->nullOnDelete();
            $table->string('title', 160);
            $table->text('description')->nullable();
            $table->unsignedInteger('price_coins')->default(0);
            $table->unsignedInteger('price_toman')->default(0);
            $table->string('listing_type', 20)->default('bot'); // bot | bundle | template
            $table->string('status', 20)->default('active')->index(); // active | sold | paused
            $table->foreignId('buyer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();
        });

        Schema::create('coin_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->integer('amount');
            $table->unsignedBigInteger('balance_after');
            $table->string('type', 30)->index();
            $table->string('description', 255);
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::table('media_bundles', function (Blueprint $table) {
            $table->foreignId('bot_id')->nullable()->after('uploader_id')->constrained('managed_bots')->nullOnDelete();
        });

        Schema::table('lock_channels', function (Blueprint $table) {
            $table->foreignId('bot_id')->nullable()->after('id')->constrained('managed_bots')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('lock_channels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bot_id');
        });
        Schema::table('media_bundles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bot_id');
        });
        Schema::dropIfExists('coin_transactions');
        Schema::dropIfExists('bot_listings');
        Schema::dropIfExists('bot_members');
        Schema::dropIfExists('bot_nodes');
        Schema::dropIfExists('managed_bots');
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('referred_by');
            $table->dropColumn(['coins', 'referral_code', 'bot_slots']);
        });
    }
};
