<?php

namespace Tests\Unit;

use App\Services\JalaliDate;
use App\Services\QrCodeService;
use App\Services\SettingService;
use App\Services\TelegramClient;
use App\Services\TextFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CoreUtilitiesTest extends TestCase
{
    use RefreshDatabase;

    public function test_jalali_date_converts_gregorian_without_mutating_global_timezone(): void
    {
        $origTz = date_default_timezone_get();
        $jalali = app(JalaliDate::class);

        $this->assertSame([1403, 1, 1], $jalali->gregorianToJalali(2024, 3, 20));
        $this->assertSame([1404, 10, 11], $jalali->gregorianToJalali(2026, 1, 1));
        $this->assertSame($origTz, date_default_timezone_get());
    }

    public function test_text_formatter_strips_legacy_prefixes_escapes_html_and_csv_formulas(): void
    {
        $formatter = app(TextFormatter::class);
        app(SettingService::class)->set('caption', 'کپشن پیش‌فرض');

        $this->assertSame('abc123', $formatter->stripLegacyPrefix('GETFILEabc123'));
        $this->assertSame('code1', $formatter->stripLegacyPrefix('dl_code1'));
        $this->assertSame('code2', $formatter->stripLegacyPrefix('get_code2'));

        $filled = $formatter->fill('سلام {NAME}', null, '<b>Ali</b> & "x"');
        $this->assertStringContainsString('&lt;b&gt;Ali&lt;/b&gt; &amp; &quot;x&quot;', $filled);

        $skip = $formatter->parseCaptionInput('/skip');
        $this->assertTrue($skip['ok']);
        $this->assertNull($skip['caption']);

        $def = $formatter->parseCaptionInput('/text');
        $this->assertTrue($def['ok']);
        $this->assertSame('کپشن پیش‌فرض', $def['caption']);

        $tooLong = $formatter->parseCaptionInput(str_repeat('a', 501), 500);
        $this->assertFalse($tooLong['ok']);

        $this->assertSame("'=CMD()", TextFormatter::escapeCsvCell('=CMD()'));
        $this->assertSame("'+1+1", TextFormatter::escapeCsvCell('+1+1'));
        $this->assertSame('"\'=SUM(A1,B1)"', TextFormatter::escapeCsvCell('=SUM(A1,B1)'));
    }

    public function test_telegram_client_masks_tokens_and_computes_compatible_webhook_secret(): void
    {
        $masked = TelegramClient::maskToken("Err https://api.telegram.org/bot123456:AAEEFFGGHHIIJJKKLLMM/sendMessage\nnext");
        $this->assertStringNotContainsString('AAEEFFGGHHIIJJKKLLMM', $masked);
        $this->assertStringContainsString('bot[REDACTED]', $masked);
        $this->assertStringNotContainsString("\n", $masked);

        $expected = substr(hash('sha256', config('hajibot.bot.install_key').config('hajibot.bot.token')), 0, 24);
        $this->assertSame($expected, TelegramClient::webhookSecret());
    }

    public function test_qr_code_service_outputs_svg(): void
    {
        $svg = app(QrCodeService::class)->svg('https://t.me/hajibot_test?start=dl_abc123');
        $this->assertStringContainsString('<svg', $svg);
    }
}
