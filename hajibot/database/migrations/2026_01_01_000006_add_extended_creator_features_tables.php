<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_nodes', function (Blueprint $table) {
            $table->json('payload_json')->nullable()->after('url');
            $table->unsignedInteger('max_clicks')->nullable()->after('coin_cost');
            $table->unsignedInteger('clicks_count')->default(0)->after('max_clicks');
            $table->timestamp('expires_at')->nullable()->after('clicks_count');
            $table->string('lock_code', 64)->nullable()->after('expires_at');
        });

        Schema::table('bot_members', function (Blueprint $table) {
            $table->string('phone', 32)->nullable()->after('username');
            $table->timestamp('phone_verified_at')->nullable()->after('phone');
            $table->timestamp('captcha_verified_at')->nullable()->after('phone_verified_at');
            $table->string('wallet_address', 180)->nullable()->after('captcha_verified_at');
            $table->bigInteger('score')->default(0)->after('coins');
            $table->unsignedInteger('warns_count')->default(0)->after('violations');
            $table->timestamp('muted_until')->nullable()->after('warns_count');
        });

        Schema::table('bot_listings', function (Blueprint $table) {
            $table->string('deal_type', 20)->default('coins')->after('listing_type'); // coins | free | negotiable | barter
        });

        Schema::table('scheduled_deletions', function (Blueprint $table) {
            $table->foreignId('bot_id')->nullable()->after('id')->constrained('managed_bots')->nullOnDelete();
        });

        Schema::create('bot_kv_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('managed_bots')->cascadeOnDelete();
            $table->string('scope', 20)->default('global'); // global | member | score
            $table->string('key', 64)->index();
            $table->foreignId('bot_member_id')->nullable()->constrained('bot_members')->cascadeOnDelete();
            $table->text('value')->nullable();
            $table->bigInteger('numeric_value')->default(0);
            $table->timestamps();

            $table->unique(['bot_id', 'scope', 'key', 'bot_member_id'], 'bot_kv_unique');
        });

        Schema::create('bot_text_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('managed_bots')->cascadeOnDelete();
            $table->string('rule_type', 20)->default('replace')->index(); // replace | filter
            $table->string('pattern', 200);
            $table->string('replacement', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('coin_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('package_name', 80);
            $table->unsignedInteger('coins_amount');
            $table->unsignedInteger('price_toman');
            $table->string('payment_method', 30)->default('receipt'); // receipt | gateway | manual
            $table->string('receipt_code', 120)->nullable();
            $table->text('note')->nullable();
            $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('airdrop_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('managed_bots')->cascadeOnDelete();
            $table->foreignId('bot_member_id')->constrained('bot_members')->cascadeOnDelete();
            $table->string('wallet_address', 180);
            $table->unsignedBigInteger('amount');
            $table->string('status', 20)->default('pending')->index(); // pending | paid | rejected
            $table->string('tx_hash', 180)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('airdrop_claims');
        Schema::dropIfExists('coin_orders');
        Schema::dropIfExists('bot_text_rules');
        Schema::dropIfExists('bot_kv_entries');

        Schema::table('scheduled_deletions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bot_id');
        });

        Schema::table('bot_listings', function (Blueprint $table) {
            $table->dropColumn('deal_type');
        });

        Schema::table('bot_members', function (Blueprint $table) {
            $table->dropColumn(['phone', 'phone_verified_at', 'captcha_verified_at', 'wallet_address', 'score', 'warns_count', 'muted_until']);
        });

        Schema::table('bot_nodes', function (Blueprint $table) {
            $table->dropColumn(['payload_json', 'max_clicks', 'clicks_count', 'expires_at', 'lock_code']);
        });
    }
};
