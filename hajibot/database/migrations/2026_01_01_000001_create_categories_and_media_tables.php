<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 120)->unique();
            $table->string('description', 500)->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('media_bundles', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('title', 200)->nullable();
            $table->text('caption')->nullable();
            $table->string('password')->nullable();
            $table->unsignedInteger('max_downloads')->default(0);
            $table->unsignedInteger('downloads_count')->default(0)->index();
            $table->unsignedInteger('likes_count')->default(0);
            $table->unsignedInteger('dislikes_count')->default(0);
            $table->boolean('is_public')->default(false)->index();
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->foreignId('uploader_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uploaded_jalali', 20)->nullable();
            $table->timestamps();
        });

        Schema::create('media_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_id')->constrained('media_bundles')->cascadeOnDelete();
            $table->string('source', 20)->default('telegram'); // telegram | web
            $table->string('type', 20); // document | video | photo | voice | audio | sticker | video_note
            $table->string('telegram_file_id', 255)->nullable()->index();
            $table->string('telegram_thumb_id', 255)->nullable();
            $table->string('storage_disk', 40)->nullable();
            $table->string('storage_path', 500)->nullable();
            $table->string('original_name', 255)->nullable();
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('file_size_bytes')->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['bundle_id', 'sort_order']);
        });

        Schema::create('media_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_id')->constrained('media_bundles')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('ip_hash', 64)->nullable()->index();
            $table->string('source', 20)->default('telegram'); // telegram | web
            $table->timestamp('created_at')->nullable()->index();

            $table->unique(['bundle_id', 'user_id']);
        });

        Schema::create('media_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_id')->constrained('media_bundles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->boolean('is_like');
            $table->timestamps();

            $table->unique(['bundle_id', 'user_id']);
        });

        Schema::create('media_bookmarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bundle_id')->constrained('media_bundles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['bundle_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_bookmarks');
        Schema::dropIfExists('media_reactions');
        Schema::dropIfExists('media_downloads');
        Schema::dropIfExists('media_items');
        Schema::dropIfExists('media_bundles');
        Schema::dropIfExists('categories');
    }
};
