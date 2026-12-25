<?php

namespace App\Services;

use App\Models\Broadcast;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Manages Master Bot Broadcast records in the shared DB and delegates delivery to Rust HajiEngine's Tokio worker.
 */
class BroadcastService
{
    public function __construct(
        private readonly RustEngineClient $engine,
    ) {}

    public function hasActiveBroadcast(): bool
    {
        return Broadcast::query()->whereIn('status', ['pending', 'running'])->exists();
    }

    public function targetQuery(string $filter = 'all', int $afterUserId = 0): Builder
    {
        $q = User::query()
            ->where('id', '>', $afterUserId)
            ->whereNotNull('telegram_id')
            ->where('is_banned', false)
            ->orderBy('id');

        if ($filter === 'admins') {
            $q->whereIn('role', ['admin', 'owner']);
        } elseif ($filter === 'active_recent') {
            $q->where('updated_at', '>=', now()->subDays(30));
        }

        return $q;
    }

    public function start(
        ?User $creator,
        string $mode,
        ?string $messageText = null,
        ?int $fromChatId = null,
        ?int $telegramMessageId = null,
        string $targetFilter = 'all'
    ): ?Broadcast {
        $lock = Cache::lock('hb:master_broadcast_start', 5);
        if (! $lock->get()) {
            return null;
        }

        try {
            if ($this->hasActiveBroadcast()) {
                return null;
            }

            $total = $this->targetQuery($targetFilter)->count();

            $broadcast = Broadcast::query()->create([
                'created_by' => $creator?->id,
                'mode' => $mode,
                'message_text' => $messageText,
                'from_chat_id' => $fromChatId,
                'telegram_message_id' => $telegramMessageId,
                'target_filter' => $targetFilter,
                'status' => $total === 0 ? 'completed' : 'pending',
                'last_user_id' => 0,
                'total_targets' => $total,
                'ok_count' => 0,
                'fail_count' => 0,
                'started_at' => $total === 0 ? now() : null,
                'finished_at' => $total === 0 ? now() : null,
            ]);

            if ($total > 0) {
                // Wake the Rust async broadcast worker immediately (also polls DB periodically as fallback)
                $this->engine->triggerMasterBroadcast($broadcast->id);
            }

            return $broadcast;
        } finally {
            $lock->release();
        }
    }

    public function cancel(Broadcast $broadcast): void
    {
        if (in_array($broadcast->status, ['pending', 'running', 'paused'], true)) {
            $broadcast->status = 'cancelled';
            $broadcast->finished_at = now();
            $broadcast->save();
        }
    }
}
