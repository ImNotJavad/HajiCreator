<?php

namespace App\Services;

use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TicketService
{
    public function __construct(
        private readonly TelegramClient $tg,
    ) {}

    public function create(User $user, string $body, string $channel = 'web', ?string $subject = null, ?int $telegramMessageId = null): Ticket
    {
        return DB::transaction(function () use ($user, $body, $channel, $subject, $telegramMessageId): Ticket {
            $ticket = Ticket::query()->create([
                'user_id' => $user->id,
                'subject' => $subject,
                'status' => 'open',
                'channel' => $channel,
            ]);

            $ticket->messages()->create([
                'sender_id' => $user->id,
                'sender_role' => 'user',
                'body' => $body,
                'telegram_message_id' => $telegramMessageId,
            ]);

            return $ticket;
        });
    }

    public function addUserReply(Ticket $ticket, User $user, string $body): TicketMessage
    {
        return DB::transaction(function () use ($ticket, $user, $body): TicketMessage {
            $msg = $ticket->messages()->create([
                'sender_id' => $user->id,
                'sender_role' => 'user',
                'body' => $body,
            ]);
            $ticket->status = 'open';
            $ticket->save();

            return $msg;
        });
    }

    /**
     * پاسخ ادمین از وب یا تلگرام: ثبت در تاریخچه + ارسال به تلگرام کاربر (در صورت اتصال تلگرام).
     */
    public function replyAsAdmin(Ticket $ticket, ?User $admin, string $body, bool $fromTelegramCopy = false, ?int $fromChatId = null, ?int $sourceMsgId = null): bool
    {
        $ticket->loadMissing('user');
        $recipient = $ticket->user;
        $deliveredToTelegram = false;

        if ($recipient && $recipient->telegram_id) {
            if ($fromTelegramCopy && $fromChatId && $sourceMsgId) {
                $res = $this->tg->copyMessage($recipient->telegram_id, $fromChatId, $sourceMsgId);
                $deliveredToTelegram = (bool) ($res && ! empty($res['ok']));
                if ($deliveredToTelegram) {
                    $this->tg->sendMessage("📩 پاسخ پشتیبانی برای تیکت #{$ticket->id} ارسال شد.", null, null, $recipient->telegram_id);
                }
            } else {
                $safeBody = htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
                $res = $this->tg->sendMessage(
                    "📩 <b>پاسخ پشتیبانی (تیکت #{$ticket->id}):</b>\n\n{$safeBody}",
                    null,
                    null,
                    $recipient->telegram_id
                );
                $deliveredToTelegram = (bool) ($res && ! empty($res['ok']));
            }
        } else {
            // کاربر وب‌محور بدون تلگرام: پاسخ در سایت ثبت می‌شود
            $deliveredToTelegram = true;
        }

        if ($deliveredToTelegram || $ticket->channel === 'web') {
            DB::transaction(function () use ($ticket, $admin, $body, $sourceMsgId): void {
                $ticket->messages()->create([
                    'sender_id' => $admin?->id,
                    'sender_role' => 'admin',
                    'body' => $body,
                    'telegram_message_id' => $sourceMsgId,
                ]);
                $ticket->status = 'answered';
                $ticket->save();
            });
        }

        return $deliveredToTelegram;
    }

    public function close(Ticket $ticket, bool $notifyTelegram = true): void
    {
        $ticket->status = 'closed';
        $ticket->save();

        $ticket->loadMissing('user');
        if ($notifyTelegram && $ticket->user && $ticket->user->telegram_id) {
            $this->tg->sendMessage("✅ تیکت #{$ticket->id} شما بسته شد.", null, null, $ticket->user->telegram_id);
        }
    }

    public function notifyAdminsNewTicket(Ticket $ticket, ?int $forwardFromChatId = null, ?int $forwardMessageId = null): void
    {
        $ticket->loadMissing('user');
        $latestMsg = $ticket->messages()->latest('id')->first();
        $user = $ticket->user;
        $tgId = (int) ($user?->telegram_id ?? 0);
        $safeName = htmlspecialchars((string) ($user?->name ?? 'کاربر'), ENT_QUOTES, 'UTF-8');
        $lastBody = htmlspecialchars((string) ($latestMsg?->body ?? ''), ENT_QUOTES, 'UTF-8');
        $isReply = $ticket->messages()->count() > 1;
        $title = $isReply ? 'پاسخ جدید کاربر در سایت' : 'تیکت جدید از سایت';

        $admins = $this->adminTelegramIds();
        foreach ($admins as $adminTgId) {
            if ($forwardFromChatId && $forwardMessageId) {
                $this->tg->forwardMessage($adminTgId, $forwardFromChatId, $forwardMessageId);
                $text = "💬 پیام جدید از کاربر <a href='tg://user?id={$tgId}'>{$safeName}</a> (ID: <code>{$tgId}</code>) — 🎫 تیکت #{$ticket->id}";
                $kb = json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => '↪ پاسخ به کاربر', 'callback_data' => "reply|{$tgId}"],
                            ['text' => '✅ بستن تیکت', 'callback_data' => "tktclose|{$ticket->id}"],
                        ],
                    ],
                ], JSON_UNESCAPED_UNICODE) ?: null;
            } else {
                $text = "🌐 {$title} (#{$ticket->id})\n👤 کاربر: {$safeName}\n💬 متن:\n{$lastBody}";
                $kb = $tgId > 0 ? (json_encode([
                    'inline_keyboard' => [
                        [
                            ['text' => '↪ پاسخ', 'callback_data' => "reply|{$tgId}"],
                            ['text' => '✅ بستن تیکت', 'callback_data' => "tktclose|{$ticket->id}"],
                        ],
                    ],
                ], JSON_UNESCAPED_UNICODE) ?: null) : null;
            }
            $this->tg->sendMessage($text, $kb, null, $adminTgId);
        }
    }

    /**
     * @return array<int, int>
     */
    public function adminTelegramIds(): array
    {
        $dbAdminIds = User::query()
            ->whereIn('role', ['owner', 'admin'])
            ->whereNotNull('telegram_id')
            ->pluck('telegram_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = array_merge(
            [(int) config('hajibot.bot.owner_id', 0)],
            (array) config('hajibot.bot.admin_ids', []),
            $dbAdminIds
        );

        return array_values(array_unique(array_filter($ids, fn (int $id) => $id > 0)));
    }
}
