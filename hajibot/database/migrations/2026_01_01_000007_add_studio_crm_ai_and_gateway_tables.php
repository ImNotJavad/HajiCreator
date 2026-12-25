<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('managed_bots')->cascadeOnDelete();
            $table->foreignId('bot_member_id')->constrained('bot_members')->cascadeOnDelete();
            $table->string('sender_role', 20)->default('member'); // member | owner
            $table->text('body');
            $table->boolean('is_read')->default(false)->index();
            $table->timestamp('replied_at')->nullable();
            $table->timestamps();

            $table->index(['bot_id', 'is_read']);
            $table->index(['bot_member_id', 'id']);
        });

        Schema::create('bot_broadcasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bot_id')->constrained('managed_bots')->cascadeOnDelete();
            $table->string('audience', 30)->default('all'); // all | verified | with_coins
            $table->text('message_text');
            $table->string('button_text', 120)->nullable();
            $table->string('button_url', 500)->nullable();
            $table->unsignedInteger('total_targets')->default(0);
            $table->unsignedInteger('ok_count')->default(0);
            $table->unsignedInteger('fail_count')->default(0);
            $table->string('status', 30)->default('completed'); // completed | sandbox
            $table->timestamps();
        });

        Schema::table('coin_orders', function (Blueprint $table) {
            $table->string('gateway', 30)->nullable()->after('payment_method');
            $table->string('authority', 120)->nullable()->index()->after('gateway');
            $table->string('ref_id', 120)->nullable()->after('authority');
            $table->timestamp('paid_at')->nullable()->after('ref_id');
        });
    }

    public function down(): void
    {
        Schema::table('coin_orders', function (Blueprint $table) {
            $table->dropIndex(['authority']);
            $table->dropColumn(['gateway', 'authority', 'ref_id', 'paid_at']);
        });
        Schema::dropIfExists('bot_broadcasts');
        Schema::dropIfExists('bot_support_messages');
    }
};
