<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        Schema::table('managed_bots', function (Blueprint $table) {
            if (! Schema::hasColumn('managed_bots', 'token_hash')) {
                $table->string('token_hash', 64)->nullable()->unique()->after('bot_token');
            }
        });

        // Backfill `token_hash` for existing bots that already have a `bot_token` stored
        $seenHashes = [];
        DB::table('managed_bots')
            ->select(['id', 'bot_token', 'token_hash'])
            ->whereNotNull('bot_token')
            ->where('bot_token', '!=', '')
            ->orderBy('id')
            ->chunkById(100, function ($bots) use (&$seenHashes): void {
                foreach ($bots as $bot) {
                    if (! empty($bot->token_hash)) {
                        $seenHashes[$bot->token_hash] = true;

                        continue;
                    }
                    $raw = trim((string) $bot->bot_token);
                    $decodedOuter = base64_decode($raw, true);
                    $outerJson = is_string($decodedOuter) ? json_decode($decodedOuter, true) : null;
                    $looksEncrypted = is_array($outerJson)
                        && isset($outerJson['iv'], $outerJson['value'], $outerJson['mac']);

                    try {
                        $plain = Crypt::decryptString($raw);
                    } catch (Throwable) {
                        // Never hash undecryptable Laravel ciphertext as if it were a plaintext token
                        if ($looksEncrypted) {
                            continue;
                        }
                        $plain = $raw;
                    }
                    // Safely unwrap legacy PHP serialized string (`s:LEN:"...";`) without calling unserialize()
                    if (preg_match('/^s:(\d+):"(.*)";$/s', $plain, $m) && strlen($m[2]) === (int) $m[1]) {
                        $plain = $m[2];
                    }
                    $plain = trim($plain);
                    if ($plain === '') {
                        continue;
                    }
                    $hash = hash('sha256', $plain);
                    if (isset($seenHashes[$hash])) {
                        continue;
                    }
                    $seenHashes[$hash] = true;
                    DB::table('managed_bots')->where('id', $bot->id)->update(['token_hash' => $hash]);
                }
            });

        Schema::table('bot_broadcasts', function (Blueprint $table) {
            if (! Schema::hasColumn('bot_broadcasts', 'last_member_id')) {
                $table->unsignedBigInteger('last_member_id')->default(0)->after('button_url');
            }
            if (! Schema::hasColumn('bot_broadcasts', 'started_at')) {
                $table->timestamp('started_at')->nullable()->after('status');
            }
            if (! Schema::hasColumn('bot_broadcasts', 'finished_at')) {
                $table->timestamp('finished_at')->nullable()->after('started_at');
            }
            $table->index(['status', 'id'], 'bot_broadcasts_status_id_idx');
            $table->index(['bot_id', 'id'], 'bot_broadcasts_bot_id_idx');
        });

        if ($driver !== 'sqlite') {
            Schema::table('bot_broadcasts', function (Blueprint $table) {
                $table->string('status', 30)->default('pending')->change();
            });
        }

        Schema::table('bot_kv_entries', function (Blueprint $table) {
            if (! Schema::hasColumn('bot_kv_entries', 'member_scope_key')) {
                $table->unsignedBigInteger('member_scope_key')->default(0)->after('bot_member_id');
            }
        });

        DB::table('bot_kv_entries')
            ->whereNotNull('bot_member_id')
            ->update(['member_scope_key' => DB::raw('bot_member_id')]);

        // Deduplicate any pre-existing duplicate `(bot_id, scope, key, member_scope_key)` rows (keep newest ID)
        $duplicates = DB::table('bot_kv_entries')
            ->select('bot_id', 'scope', 'key', 'member_scope_key', DB::raw('MAX(id) as keep_id'), DB::raw('COUNT(*) as cnt'))
            ->groupBy('bot_id', 'scope', 'key', 'member_scope_key')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicates as $dup) {
            DB::table('bot_kv_entries')
                ->where('bot_id', $dup->bot_id)
                ->where('scope', $dup->scope)
                ->where('key', $dup->key)
                ->where('member_scope_key', $dup->member_scope_key)
                ->where('id', '!=', $dup->keep_id)
                ->delete();
        }

        Schema::table('bot_kv_entries', function (Blueprint $table) {
            $table->unique(['bot_id', 'scope', 'key', 'member_scope_key'], 'bot_kv_scope_unique');
        });

        Schema::table('coin_orders', function (Blueprint $table) {
            $table->dropIndex(['authority']);
            $table->unique('authority');
        });

        Schema::table('media_bundles', function (Blueprint $table) {
            $table->index(['is_public', 'is_active', 'bot_id'], 'media_bundles_public_lookup_idx');
        });

        Schema::table('lock_channels', function (Blueprint $table) {
            $table->index(['bot_id', 'is_active', 'expires_at'], 'lock_channels_bot_active_idx');
        });

        Schema::table('scheduled_deletions', function (Blueprint $table) {
            $table->index(['bot_id', 'due_at'], 'sched_del_bot_due_idx');
        });

        Schema::table('coin_transactions', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'coin_tx_user_created_idx');
        });

        Schema::table('bot_text_rules', function (Blueprint $table) {
            $table->index(['bot_id', 'is_active'], 'bot_text_rules_bot_active_idx');
        });

        // Upgrade bot_id FKs from SET NULL -> CASCADE on MySQL/MariaDB/PostgreSQL
        // so deleting a child bot never promotes child locks/timers/bundles to Master Bot.
        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            Schema::table('lock_channels', function (Blueprint $table) {
                $table->dropForeign(['bot_id']);
                $table->foreign('bot_id')->references('id')->on('managed_bots')->cascadeOnDelete();
            });

            Schema::table('scheduled_deletions', function (Blueprint $table) {
                $table->dropForeign(['bot_id']);
                $table->foreign('bot_id')->references('id')->on('managed_bots')->cascadeOnDelete();
            });

            Schema::table('media_bundles', function (Blueprint $table) {
                $table->dropForeign(['bot_id']);
                $table->foreign('bot_id')->references('id')->on('managed_bots')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            Schema::table('media_bundles', function (Blueprint $table) {
                $table->dropForeign(['bot_id']);
                $table->foreign('bot_id')->references('id')->on('managed_bots')->nullOnDelete();
            });
            Schema::table('scheduled_deletions', function (Blueprint $table) {
                $table->dropForeign(['bot_id']);
                $table->foreign('bot_id')->references('id')->on('managed_bots')->nullOnDelete();
            });
            Schema::table('lock_channels', function (Blueprint $table) {
                $table->dropForeign(['bot_id']);
                $table->foreign('bot_id')->references('id')->on('managed_bots')->nullOnDelete();
            });
        }

        Schema::table('bot_text_rules', function (Blueprint $table) {
            $table->dropIndex('bot_text_rules_bot_active_idx');
        });
        Schema::table('coin_transactions', function (Blueprint $table) {
            $table->dropIndex('coin_tx_user_created_idx');
        });
        Schema::table('scheduled_deletions', function (Blueprint $table) {
            $table->dropIndex('sched_del_bot_due_idx');
        });
        Schema::table('lock_channels', function (Blueprint $table) {
            $table->dropIndex('lock_channels_bot_active_idx');
        });
        Schema::table('media_bundles', function (Blueprint $table) {
            $table->dropIndex('media_bundles_public_lookup_idx');
        });

        Schema::table('coin_orders', function (Blueprint $table) {
            $table->dropUnique(['authority']);
            $table->index('authority');
        });

        Schema::table('bot_kv_entries', function (Blueprint $table) {
            $table->dropUnique('bot_kv_scope_unique');
            $table->dropColumn('member_scope_key');
        });

        Schema::table('bot_broadcasts', function (Blueprint $table) {
            $table->dropIndex('bot_broadcasts_status_id_idx');
            $table->dropIndex('bot_broadcasts_bot_id_idx');
            $table->dropColumn(['last_member_id', 'started_at', 'finished_at']);
        });

        Schema::table('managed_bots', function (Blueprint $table) {
            $table->dropUnique(['token_hash']);
            $table->dropColumn('token_hash');
        });
    }
};
