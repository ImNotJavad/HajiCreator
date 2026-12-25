<?php

namespace App\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramClient
{
    private const NOISE_ERRORS = [
        'message is not modified',
        'message to delete not found',
        "message can't be deleted",
        'message to edit not found',
        'bot was blocked by the user',
        'user is deactivated',
        'chat not found',
        'bot was kicked',
        'have no rights to send',
        'query is too old',
    ];

    /** @var array<string, mixed> */
    private array $chatCache = [];

    /** @var array<string, mixed> */
    private array $memberCache = [];

    private ?array $meCache = null;

    private int|string|null $defaultChatId = null;

    private ?string $defaultCallbackId = null;

    private int $lastRetryAfter = 0;

    private int $lastHttpCode = 0;

    private bool $sandboxMode = false;

    private bool $traceMode = false;

    private string $sandboxMemberStatus = 'member';

    private int $sandboxMessageSeq = 80000;

    private ?string $tokenOverride = null;

    /** @var array<int, array<string, mixed>> */
    private array $interceptedCalls = [];

    public function withToken(?string $token, callable $fn): mixed
    {
        // Clone instance so scoped token override never leaks across concurrent or nested calls
        $scoped = clone $this;
        $scoped->tokenOverride = $token;
        $scoped->defaultChatId = null;
        $scoped->defaultCallbackId = null;
        $scoped->clearCaches();

        return $fn($scoped);
    }

    private function activeToken(): string
    {
        return $this->tokenOverride !== null && $this->tokenOverride !== ''
            ? $this->tokenOverride
            : (string) config('hajibot.bot.token', '');
    }

    public function enableSandbox(string $fakeMemberStatus = 'member'): void
    {
        $this->sandboxMode = true;
        $this->traceMode = true;
        $this->sandboxMemberStatus = $fakeMemberStatus;
        $this->interceptedCalls = [];
        $this->clearCaches();
    }

    public function enableTrace(): void
    {
        $this->sandboxMode = false;
        $this->traceMode = true;
        $this->interceptedCalls = [];
    }

    public function disableIntercept(): void
    {
        $this->sandboxMode = false;
        $this->traceMode = false;
    }

    public function isSandbox(): bool
    {
        return $this->sandboxMode;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function flushInterceptedCalls(): array
    {
        $calls = $this->interceptedCalls;
        $this->interceptedCalls = [];

        return $calls;
    }

    public static function webhookSecret(): string
    {
        $explicit = (string) config('hajibot.bot.webhook_secret', '');
        if ($explicit !== '') {
            return $explicit;
        }
        $installKey = (string) config('hajibot.bot.install_key', '');
        $token = (string) config('hajibot.bot.token', '');
        if ($installKey === '' || $installKey === 'CHANGE-ME' || $token === '') {
            return '';
        }

        // حفظ فرمول سازگار با نسخه ۲
        return substr(hash('sha256', $installKey.$token), 0, 24);
    }

    public static function maskToken(string $text): string
    {
        $masked = preg_replace('/bot\d+:[A-Za-z0-9_-]{10,}/', 'bot[REDACTED]', $text) ?? $text;
        $masked = preg_replace('/\b\d{5,}(?::|%3A)[A-Za-z0-9_-]{20,}/i', '[REDACTED]', $masked) ?? $masked;
        $token = (string) config('hajibot.bot.token', '');
        if ($token !== '') {
            $masked = str_replace([$token, rawurlencode($token)], '[REDACTED]', $masked);
        }

        return str_replace(["\r", "\n"], ' ', $masked);
    }

    public static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }

    public static function truncateHtmlSafe(string $text, int $maxLength = 4090): string
    {
        if ($maxLength <= 10 || mb_strlen($text) <= $maxLength) {
            return $text;
        }

        $reserve = min(40, max(10, intdiv($maxLength, 5)));
        $slice = mb_substr($text, 0, max(1, $maxLength - $reserve));
        $slice = preg_replace('/<[^>]*$/u', '', $slice) ?? $slice;
        $slice = preg_replace('/&[a-zA-Z0-9#]*$/u', '', $slice) ?? $slice;

        if (preg_match_all('/<(\/?)(b|strong|i|em|u|ins|s|strike|del|span|code|pre|a|blockquote|tg-spoiler|tg-emoji)(?:\s+[^>]*)?>/iu', $slice, $matches, PREG_SET_ORDER)) {
            $open = [];
            foreach ($matches as $m) {
                $tag = strtolower($m[2]);
                if ($m[1] === '/') {
                    $pos = array_search($tag, array_reverse($open, true), true);
                    if ($pos !== false) {
                        unset($open[$pos]);
                    }
                } else {
                    $open[] = $tag;
                }
            }
            foreach (array_reverse($open) as $tag) {
                $slice .= "</{$tag}>";
            }
        }

        return rtrim($slice)."\n…";
    }

    public static function extractUploadedFileId(?array $res, string $field): ?string
    {
        if (! $res || empty($res['ok']) || empty($res['result'])) {
            return null;
        }
        $msg = $res['result'];
        if ($field === 'photo' && ! empty($msg['photo']) && is_array($msg['photo'])) {
            $last = end($msg['photo']);

            return is_array($last) ? ($last['file_id'] ?? null) : null;
        }

        return $msg[$field]['file_id'] ?? ($msg['document']['file_id'] ?? null);
    }

    public function setDefaults(int|string|null $chatId, ?string $callbackId = null): void
    {
        $this->defaultChatId = $chatId;
        $this->defaultCallbackId = $callbackId;
    }

    public function clearCaches(): void
    {
        $this->chatCache = [];
        $this->memberCache = [];
        $this->meCache = null;
    }

    public function lastRetryAfter(): int
    {
        return $this->lastRetryAfter;
    }

    public function lastHttpCode(): int
    {
        return $this->lastHttpCode;
    }

    /**
     * فراخوانی متد Bot API.
     *
     * @return array<string, mixed>|null
     */
    public function call(string $method, array $params = [], int $timeout = 15): ?array
    {
        $this->lastRetryAfter = 0;
        $this->lastHttpCode = 0;

        $cleanParams = [];
        foreach ($params as $k => $v) {
            if ($v !== null) {
                $cleanParams[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v;
            }
        }

        if ($this->sandboxMode) {
            $mock = $this->mockSandboxResponse($method, $cleanParams);
            $this->lastHttpCode = 200;
            $this->interceptedCalls[] = [
                'method' => $method,
                'params' => $cleanParams,
                'response' => $mock,
                'sandbox' => true,
            ];

            return $mock;
        }

        $token = $this->activeToken();
        if ($token === '') {
            return null;
        }

        $url = "https://api.telegram.org/bot{$token}/{$method}";

        try {
            /** @var Response $response */
            $response = Http::timeout($timeout)
                ->connectTimeout(5)
                ->asForm()
                ->post($url, $cleanParams);

            $this->lastHttpCode = $response->status();
            $data = $response->json();

            if (! is_array($data)) {
                Log::warning("tg {$method}: invalid JSON (HTTP {$this->lastHttpCode})");
                if ($this->traceMode) {
                    $this->interceptedCalls[] = ['method' => $method, 'params' => $cleanParams, 'response' => null, 'sandbox' => false];
                }

                return null;
            }

            if (empty($data['ok'])) {
                $code = (int) ($data['error_code'] ?? $this->lastHttpCode);
                if ($code === 429 && isset($data['parameters']['retry_after'])) {
                    $this->lastRetryAfter = (int) $data['parameters']['retry_after'];
                }
                $desc = (string) ($data['description'] ?? '');
                if (! $this->isNoiseError($desc)) {
                    Log::warning("tg {$method} ({$code}): ".self::maskToken($desc));
                }
            }

            if (in_array($method, ['setWebhook', 'deleteWebhook'], true)) {
                Cache::forget('tg.webhook_info.'.md5($token));
            }

            if ($this->traceMode) {
                $this->interceptedCalls[] = ['method' => $method, 'params' => $cleanParams, 'response' => $data, 'sandbox' => false];
            }

            return $data;
        } catch (\Throwable $e) {
            Log::warning("tg {$method} exception: ".self::maskToken($e->getMessage()));
            if ($this->traceMode) {
                $this->interceptedCalls[] = ['method' => $method, 'params' => $cleanParams, 'response' => ['ok' => false, 'description' => self::maskToken($e->getMessage())], 'sandbox' => false];
            }

            return null;
        }
    }

    public function sendMultipart(string $method, array $params, string $fileField, string $filePath, ?string $filename = null): ?array
    {
        $this->lastRetryAfter = 0;
        $this->lastHttpCode = 0;

        $fields = [];
        foreach ($params as $k => $v) {
            if ($v !== null) {
                $fields[$k] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (string) $v;
            }
        }

        if ($this->sandboxMode) {
            $fields['file_name'] = $filename ?: basename($filePath);
            $mock = $this->mockSandboxResponse($method, $fields);
            $this->lastHttpCode = 200;
            $this->interceptedCalls[] = ['method' => $method, 'params' => $fields, 'response' => $mock, 'sandbox' => true];

            return $mock;
        }

        $token = $this->activeToken();
        if ($token === '' || ! is_file($filePath)) {
            return null;
        }

        $url = "https://api.telegram.org/bot{$token}/{$method}";

        try {
            $stream = fopen($filePath, 'rb');
            if ($stream === false) {
                return null;
            }
            $req = Http::timeout(60)->connectTimeout(5)->attach($fileField, $stream, $filename ?: basename($filePath));
            $response = $req->post($url, $fields);
            if (is_resource($stream)) {
                @fclose($stream);
            }
            $this->lastHttpCode = $response->status();
            $data = $response->json();

            if ($this->traceMode) {
                $this->interceptedCalls[] = ['method' => $method, 'params' => $fields, 'response' => $data, 'sandbox' => false];
            }

            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            Log::warning("tg multipart {$method} exception: ".self::maskToken($e->getMessage()));

            return null;
        }
    }

    public function sendMessage(
        string $text,
        ?string $replyMarkup = null,
        ?int $replyToMessageId = null,
        int|string|null $chatId = null,
        string $parseMode = 'HTML'
    ): ?array {
        $target = $chatId ?? $this->defaultChatId;
        if ($target === null || $target === '' || $target === 0) {
            return null;
        }

        $safe = strtoupper($parseMode) === 'HTML' ? self::truncateHtmlSafe($text, 4090) : mb_substr($text, 0, 4090);

        return $this->call('sendMessage', [
            'chat_id' => $target,
            'text' => $safe,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => 'true',
            'reply_markup' => $replyMarkup,
            'reply_to_message_id' => $replyToMessageId,
        ]);
    }

    public function editMessageText(?int $messageId, string $text, ?string $replyMarkup = null, int|string|null $chatId = null): ?array
    {
        $target = $chatId ?? $this->defaultChatId;
        if (! $messageId || $target === null) {
            return null;
        }

        return $this->call('editMessageText', [
            'chat_id' => $target,
            'message_id' => $messageId,
            'text' => self::truncateHtmlSafe($text, 4090),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => 'true',
            'reply_markup' => $replyMarkup,
        ]);
    }

    public function editReplyMarkup(?int $messageId, ?string $replyMarkup = null, int|string|null $chatId = null): ?array
    {
        $target = $chatId ?? $this->defaultChatId;
        if (! $messageId || $target === null) {
            return null;
        }

        return $this->call('editMessageReplyMarkup', [
            'chat_id' => $target,
            'message_id' => $messageId,
            'reply_markup' => $replyMarkup,
        ]);
    }

    public function deleteMessage(?int $messageId, int|string|null $chatId = null): ?array
    {
        $target = $chatId ?? $this->defaultChatId;
        if (! $messageId || $target === null) {
            return null;
        }

        return $this->call('deleteMessage', [
            'chat_id' => $target,
            'message_id' => $messageId,
        ]);
    }

    public function answerCallbackQuery(?string $text = null, bool $showAlert = false, ?string $callbackId = null): ?array
    {
        $id = $callbackId ?? $this->defaultCallbackId;
        if (! $id) {
            return null;
        }

        return $this->call('answerCallbackQuery', [
            'callback_query_id' => $id,
            'text' => $text,
            'show_alert' => $showAlert ? 'true' : null,
        ]);
    }

    public function answerInlineQuery(string $queryId, array $results, bool $isPersonal = true, array $extra = []): ?array
    {
        return $this->call('answerInlineQuery', array_merge([
            'inline_query_id' => $queryId,
            'results' => json_encode($results, JSON_UNESCAPED_UNICODE),
            'is_personal' => $isPersonal ? 'true' : 'false',
        ], $extra));
    }

    public function sendMedia(string $type, array $params): ?array
    {
        $map = [
            'photo' => 'sendPhoto',
            'video' => 'sendVideo',
            'document' => 'sendDocument',
            'voice' => 'sendVoice',
            'audio' => 'sendAudio',
            'animation' => 'sendAnimation',
            'sticker' => 'sendSticker',
            'video_note' => 'sendVideoNote',
        ];

        return $this->call($map[$type] ?? 'sendDocument', $params);
    }

    public function sendMediaGroup(array $media, int|string $chatId): ?array
    {
        return $this->call('sendMediaGroup', [
            'chat_id' => $chatId,
            'media' => json_encode($media, JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function copyMessage(int|string $toChat, int|string $fromChat, int $messageId): ?array
    {
        return $this->call('copyMessage', [
            'chat_id' => $toChat,
            'from_chat_id' => $fromChat,
            'message_id' => $messageId,
        ]);
    }

    public function forwardMessage(int|string $toChat, int|string $fromChat, int $messageId): ?array
    {
        return $this->call('forwardMessage', [
            'chat_id' => $toChat,
            'from_chat_id' => $fromChat,
            'message_id' => $messageId,
        ]);
    }

    public function getMe(): ?array
    {
        if ($this->meCache !== null) {
            return $this->meCache;
        }
        $fetcher = function (): ?array {
            $res = $this->call('getMe');

            return ($res && ! empty($res['ok']) && is_array($res['result'] ?? null)) ? $res['result'] : null;
        };

        if ($this->sandboxMode) {
            return $this->meCache = $this->mockSandboxResponse('getMe', [])['result'];
        }

        $cacheKey = 'tg.me.'.md5($this->activeToken());
        $data = app()->runningUnitTests()
            ? $fetcher()
            : Cache::remember($cacheKey, now()->addMinutes(10), $fetcher);

        return $this->meCache = $data;
    }

    public function botUsername(): string
    {
        if ($this->tokenOverride === null) {
            $configured = (string) config('hajibot.bot.username', '');
            if ($configured !== '') {
                return $configured;
            }
        }
        $me = $this->getMe();

        return (string) ($me['username'] ?? 'bot');
    }

    public function botId(): int
    {
        $me = $this->getMe();
        if ($me && ! empty($me['id'])) {
            return (int) $me['id'];
        }
        $token = $this->activeToken();
        if (str_contains($token, ':')) {
            return (int) explode(':', $token, 2)[0];
        }

        return 0;
    }

    public function getChat(int|string $channel): ?array
    {
        $key = (string) $channel;
        if (array_key_exists($key, $this->chatCache)) {
            return $this->chatCache[$key];
        }
        $fetcher = function () use ($channel): ?array {
            $res = $this->call('getChat', ['chat_id' => $channel]);

            return ($res && ! empty($res['ok']) && is_array($res['result'] ?? null)) ? $res['result'] : null;
        };

        $data = app()->runningUnitTests()
            ? $fetcher()
            : Cache::remember('tg.chat.'.md5($key), now()->addSeconds(60), $fetcher);

        return $this->chatCache[$key] = $data;
    }

    public function getChatMember(int|string $channel, int $userId): ?array
    {
        $key = $channel.':'.$userId;
        if (array_key_exists($key, $this->memberCache)) {
            return $this->memberCache[$key];
        }
        $res = $this->call('getChatMember', [
            'chat_id' => $channel,
            'user_id' => $userId,
        ]);

        return $this->memberCache[$key] = (($res && ! empty($res['ok']) && is_array($res['result'] ?? null)) ? $res['result'] : null);
    }

    public function isMemberJoinedCached(int|string $channel, int $userId, bool $bypassCache = false, string $scope = 'master'): bool
    {
        $checkLive = function () use ($channel, $userId): bool {
            $member = $this->getChatMember($channel, $userId);

            return in_array($member['status'] ?? 'left', ['member', 'administrator', 'creator'], true);
        };

        if ($bypassCache || $this->sandboxMode || app()->runningUnitTests()) {
            return $checkLive();
        }

        $cacheKey = 'hb:join:'.md5("{$scope}|{$channel}|{$userId}");
        if (Cache::get($cacheKey) === true) {
            return true;
        }

        $joined = $checkLive();
        if ($joined) {
            Cache::put($cacheKey, true, now()->addSeconds(20));
        }

        return $joined;
    }

    public function botIsAdminOf(int|string $channel): bool
    {
        $botId = $this->botId();
        if ($botId <= 0) {
            return false;
        }
        $member = $this->getChatMember($channel, $botId);

        return in_array($member['status'] ?? '', ['administrator', 'creator'], true);
    }

    public function getWebhookInfo(bool $fresh = false): ?array
    {
        $fetcher = function (): ?array {
            $res = $this->call('getWebhookInfo');

            return ($res && ! empty($res['ok']) && is_array($res['result'] ?? null)) ? $res['result'] : null;
        };

        if ($fresh || $this->sandboxMode || app()->runningUnitTests()) {
            return $fetcher();
        }

        $cacheKey = 'tg.webhook_info.'.md5($this->activeToken());

        return Cache::remember($cacheKey, now()->addSeconds(30), $fetcher);
    }

    public function getFile(string $fileId): ?array
    {
        $res = $this->call('getFile', ['file_id' => $fileId]);

        return ($res && ! empty($res['ok']) && is_array($res['result'] ?? null)) ? $res['result'] : null;
    }

    public function downloadFile(string $filePath): ?Response
    {
        $token = $this->activeToken();
        if ($token === '' || $filePath === '') {
            return null;
        }
        try {
            // Stream response body directly without buffering up to 20 MiB into PHP RAM
            return Http::timeout(60)
                ->connectTimeout(5)
                ->withOptions(['stream' => true])
                ->get("https://api.telegram.org/file/bot{$token}/{$filePath}");
        } catch (\Throwable $e) {
            Log::warning('tg file download error: '.self::maskToken($e->getMessage()));

            return null;
        }
    }

    public function setMyCommands(array $commands): ?array
    {
        return $this->call('setMyCommands', [
            'commands' => json_encode($commands, JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function restrictChatMember(int|string $chatId, int $userId, bool $canSend = false, ?int $untilDate = null): ?array
    {
        return $this->call('restrictChatMember', array_filter([
            'chat_id' => $chatId,
            'user_id' => $userId,
            'permissions' => json_encode([
                'can_send_messages' => $canSend,
                'can_send_audios' => $canSend,
                'can_send_documents' => $canSend,
                'can_send_photos' => $canSend,
                'can_send_videos' => $canSend,
                'can_send_other_messages' => $canSend,
            ]),
            'until_date' => $untilDate,
        ], fn ($v) => $v !== null));
    }

    public function banChatMember(int|string $chatId, int $userId): ?array
    {
        return $this->call('banChatMember', [
            'chat_id' => $chatId,
            'user_id' => $userId,
        ]);
    }

    public function leaveChat(int|string $chatId): ?array
    {
        return $this->call('leaveChat', ['chat_id' => $chatId]);
    }

    public function sendPhotoBytes(int|string $chatId, string $binary, string $filename, ?string $caption = null, ?string $replyMarkup = null): ?array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hb_img_');
        if ($tmp === false) {
            return null;
        }
        file_put_contents($tmp, $binary);
        try {
            return $this->sendMultipart('sendPhoto', array_filter([
                'chat_id' => $chatId,
                'caption' => $caption,
                'parse_mode' => 'HTML',
                'reply_markup' => $replyMarkup,
            ], fn ($v) => $v !== null && $v !== ''), 'photo', $tmp, $filename);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function mockSandboxResponse(string $method, array $params): array
    {
        $seq = ++$this->sandboxMessageSeq;
        $configuredUsername = (string) config('hajibot.bot.username', '') ?: 'hajibot_sandbox';

        return match ($method) {
            'getMe' => ['ok' => true, 'result' => ['id' => 999999, 'is_bot' => true, 'username' => $configuredUsername, 'first_name' => 'SandboxBot']],
            'getChatMember' => ['ok' => true, 'result' => ['status' => $this->sandboxMemberStatus]],
            'getChat' => ['ok' => true, 'result' => ['id' => -100999888, 'title' => 'کانال شبیه‌ساز', 'invite_link' => 'https://t.me/+SandboxInvite']],
            'getWebhookInfo' => ['ok' => true, 'result' => ['url' => route('bot.webhook'), 'pending_update_count' => 0]],
            'sendMediaGroup' => ['ok' => true, 'result' => [['message_id' => $seq], ['message_id' => $seq + 1]]],
            'deleteMessage', 'answerCallbackQuery', 'answerInlineQuery', 'setMyCommands', 'restrictChatMember', 'banChatMember', 'leaveChat' => ['ok' => true, 'result' => true],
            default => ['ok' => true, 'result' => [
                'message_id' => $seq,
                'document' => ['file_id' => 'SBX_FILE_'.$seq],
                'photo' => [['file_id' => 'SBX_PHOTO_'.$seq]],
                'video' => ['file_id' => 'SBX_VIDEO_'.$seq],
                'audio' => ['file_id' => 'SBX_AUDIO_'.$seq],
            ]],
        };
    }

    private function isNoiseError(string $desc): bool
    {
        foreach (self::NOISE_ERRORS as $needle) {
            if (stripos($desc, $needle) !== false) {
                return true;
            }
        }

        return false;
    }
}
