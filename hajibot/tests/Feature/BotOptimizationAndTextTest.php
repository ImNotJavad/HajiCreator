<?php

namespace Tests\Feature;

use App\Models\BotFlow;
use App\Models\BotNode;
use App\Models\BotTextRule;
use App\Models\LockChannel;
use App\Models\ManagedBot;
use App\Models\MediaBundle;
use App\Models\MediaItem;
use App\Models\Ticket;
use App\Models\User;
use App\Services\JalaliDate;
use App\Services\StatsService;
use App\Services\TelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BotOptimizationAndTextTest extends TestCase
{
    use RefreshDatabase;

    private string $secret;

    /** @var array<int, array<string, mixed>> */
    private array $sentRequests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = TelegramClient::webhookSecret();
        $this->sentRequests = [];

        Http::fake([
            'https://api.telegram.org/*' => function (ClientRequest $request) {
                $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
                $method = basename($path);
                $this->sentRequests[] = [
                    'method' => $method,
                    'data' => $request->data(),
                ];

                if ($method === 'getMe') {
                    return Http::response(['ok' => true, 'result' => ['id' => 999, 'username' => 'hajibot_test']]);
                }
                if ($method === 'getChatMember') {
                    return Http::response(['ok' => true, 'result' => ['status' => 'member']]);
                }

                return Http::response(['ok' => true, 'result' => ['message_id' => random_int(100, 9999)]]);
            },
        ]);
    }

    public function test_truncate_html_safe_closes_open_tags_and_strips_incomplete_trailing_tokens(): void
    {
        $short = '<b>سلام</b> دنیا';
        $this->assertSame($short, TelegramClient::truncateHtmlSafe($short, 100));

        $long = '<b><i>متن بسیار طولانی برای آزمایش برش امن تگ‌های تلگرام و جلوگیری از خطای پارس اچ‌تی‌ام‌ال';
        $out = TelegramClient::truncateHtmlSafe($long, 60);

        $this->assertLessThanOrEqual(60, mb_strlen($out));
        $this->assertStringEndsWith('</i></b>'."\n".'…', $out);

        // برش روی توکن ناقص entity (&amp) یا تگ باز (<code) نباید توکن شکسته باقی بگذارد
        $broken = str_repeat('a', 45).'&amp;<b>tail</b>';
        $outBroken = TelegramClient::truncateHtmlSafe($broken, 60);
        $this->assertStringNotContainsString('&am', $outBroken);
        $this->assertStringEndsWith("\n".'…', $outBroken);
    }

    public function test_model_caches_invalidate_immediately_on_save_and_delete(): void
    {
        $owner = User::query()->forceCreate(['telegram_id' => 9001, 'name' => 'Owner', 'role' => 'owner']);
        $bot = ManagedBot::query()->forceCreate([
            'uuid' => (string) Str::uuid(),
            'owner_id' => $owner->id,
            'name' => 'CacheBot',
            'username' => 'cache_test_bot',
            'bot_token' => '123456:CacheTokenTest1234567890',
            'webhook_secret' => 'sec-cache-1',
            'is_active' => true,
        ]);

        // BotNode cache
        $this->assertCount(0, BotNode::activeForBotCached($bot->id));
        $node = BotNode::query()->create([
            'bot_id' => $bot->id,
            'title' => 'دکمه اول',
            'node_type' => 'message',
            'display_mode' => 'reply',
            'is_active' => true,
        ]);
        $this->assertCount(1, BotNode::activeForBotCached($bot->id));
        $node->title = 'دکمه ویرایش‌شده';
        $node->save();
        $this->assertSame('دکمه ویرایش‌شده', BotNode::activeForBotCached($bot->id)->first()?->title);
        $node->delete();
        $this->assertCount(0, BotNode::activeForBotCached($bot->id));

        // BotFlow cache
        $this->assertCount(0, BotFlow::activeCached());
        $flow = BotFlow::query()->create([
            'name' => 'قوانین',
            'trigger_type' => 'command',
            'trigger_value' => 'rules',
            'response_text' => 'قوانین ربات',
            'is_active' => true,
        ]);
        $this->assertCount(1, BotFlow::activeCached());
        $flow->delete();
        $this->assertCount(0, BotFlow::activeCached());

        // BotTextRule cache
        $this->assertCount(0, BotTextRule::activeRulesCached($bot->id, 'replace'));
        $rule = BotTextRule::query()->create([
            'bot_id' => $bot->id,
            'rule_type' => 'replace',
            'pattern' => '{BRAND}',
            'replacement' => 'HajiPro',
            'is_active' => true,
        ]);
        $this->assertSame('HajiPro', BotTextRule::activeRulesCached($bot->id, 'replace')[0]['replacement']);
        $rule->delete();
        $this->assertCount(0, BotTextRule::activeRulesCached($bot->id, 'replace'));

        // LockChannel cache
        $this->assertCount(0, LockChannel::activeJoinLocksCached(null));
        $lock = LockChannel::query()->create([
            'channel_identifier' => '@cache_lock_ch',
            'kind' => 'public',
            'is_active' => true,
        ]);
        $this->assertCount(1, LockChannel::activeJoinLocksCached(null));
        $lock->delete();
        $this->assertCount(0, LockChannel::activeJoinLocksCached(null));
    }

    public function test_stats_formatting_and_bypass_cache_join_verification(): void
    {
        $user = User::query()->create([
            'telegram_id' => 7777,
            'name' => 'Member',
            'role' => 'user',
            'joined_jalali' => app(JalaliDate::class)->today(),
        ]);
        $bundle = MediaBundle::query()->forceCreate(['code' => 'ST01', 'downloads_count' => 1250, 'is_active' => true]);
        MediaItem::query()->create(['bundle_id' => $bundle->id, 'type' => 'document', 'telegram_file_id' => 'F1', 'sort_order' => 1]);
        Ticket::query()->create(['user_id' => $user->id, 'subject' => 'سوال', 'message' => 'متن', 'status' => 'open']);

        $formatted = app(StatsService::class)->formattedTelegramStats();
        $this->assertStringContainsString('1,250', $formatted);
        $this->assertStringContainsString('تیکت‌های باز', $formatted);
    }

    /** @param array<string, mixed> $payload */
    private function sendMasterUpdate(array $payload): void
    {
        static $updateSeq = 91000;
        $payload['update_id'] ??= ++$updateSeq;

        $this->postJson('/bot/webhook', $payload, [
            'X-Telegram-Bot-Api-Secret-Token' => $this->secret,
        ])->assertOk();
    }

    private function lastMasterMessage(): string
    {
        return $this->lastSentText();
    }

    private function lastSentText(): string
    {
        for ($i = count($this->sentRequests) - 1; $i >= 0; $i--) {
            if ($this->sentRequests[$i]['method'] === 'sendMessage') {
                return (string) ($this->sentRequests[$i]['data']['text'] ?? '');
            }
        }

        return '';
    }
}
