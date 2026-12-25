<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_flows', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('trigger_type', 20)->default('button')->index(); // command | button | keyword
            $table->string('trigger_value', 120);
            $table->text('response_text');
            $table->json('inline_buttons')->nullable();
            $table->boolean('show_in_main_menu')->default(false)->index();
            $table->boolean('show_in_bot_commands')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();

            $table->unique(['trigger_type', 'trigger_value']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_flows');
    }
};
