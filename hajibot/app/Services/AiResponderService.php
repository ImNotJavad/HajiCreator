<?php

namespace App\Services;

use App\Models\BotNode;
use App\Models\ManagedBot;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

class AiResponderService
{
    private const INTERACTIONS_ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/interactions';

    private const API_REVISION = '2026-05-20';

    /** @var array<string, string> */
    public const MODELS = [
        'gemini-4-hydrogen' => 'Gemini 4 Hydrogen (پیشنهادی • سریع و متعادل)',
        'gemini-4-argon' => 'Gemini 4 Argon (تحلیل و پاسخ‌گویی پیشرفته)',
        'gemini-4-neon' => 'Gemini 4 Neon (هوشمند با سرعت بالا)',
        'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash-Lite (فوق‌سبک و اقتصادی)',
    ];

    /**
     * @return array{ok: bool, text: string, interaction_id?: string, is_mock?: bool}
     */
    public function reply(
        ManagedBot $bot,
        BotNode $node,
        string $userMessage,
        ?string $previousInteractionId = null,
        bool $isSandbox = false
    ): array {
        $payload = is_array($node->payload_json) ? $node->payload_json : [];
        $model = (string) ($payload['ai_model'] ?? config('hajibot.ai.default_model', 'gemini-4-hydrogen'));
        if (! array_key_exists($model, self::MODELS)) {
            $model = 'gemini-4-hydrogen';
        }

        $systemPrompt = trim((string) ($payload['ai_system_prompt'] ?? ''));
        if ($systemPrompt === '') {
            $systemPrompt = "شما دستیار هوشمند و مودب ربات تلگرام «{$bot->name}» هستید. پاسخ‌های دقیق، کوتاه و کاربردی به زبان فارسی بنویسید.";
        }

        $maxTokens = max(128, min(4096, (int) ($payload['ai_max_tokens'] ?? 900)));
        $apiKey = $this->resolveApiKey($bot);

        if ($apiKey === '') {
            if ($isSandbox && (bool) config('hajibot.ai.sandbox_mock', true)) {
                $preview = mb_substr(trim($userMessage), 0, 120);

                return [
                    'ok' => true,
                    'is_mock' => true,
                    'interaction_id' => 'sbx_'.bin2hex(random_bytes(6)),
                    'text' => "[پیش‌نمایش شبیه‌ساز AI • {$model}]\nپاسخ آزمایشی به پیام «{$preview}» بر اساس دستورالعمل ربات.\n\n(برای پاسخ واقعی هوش مصنوعی، کلید GEMINI_API_KEY یا کلید اختصاصی AI را در تنظیمات ربات ثبت کنید.)",
                ];
            }

            return [
                'ok' => false,
                'text' => '⚠️ کلید API دستیار هوشمند برای این ربات تنظیم نشده است. لطفاً با مدیر ربات تماس بگیرید.',
            ];
        }

        $body = [
            'model' => $model,
            'input' => mb_substr(trim($userMessage), 0, 4000),
            'system_instruction' => mb_substr($systemPrompt, 0, 4000),
            'generation_config' => [
                'max_output_tokens' => $maxTokens,
            ],
        ];

        $singleTurn = ! empty($payload['ai_single_turn']);
        if (! $singleTurn && $previousInteractionId && ! str_starts_with($previousInteractionId, 'sbx_')) {
            $body['previous_interaction_id'] = $previousInteractionId;
        }

        try {
            $resp = Http::timeout(20)
                ->connectTimeout(5)
                ->withHeaders([
                    'x-goog-api-key' => $apiKey,
                    'Content-Type' => 'application/json',
                    'Api-Revision' => self::API_REVISION,
                ])
                ->post(self::INTERACTIONS_ENDPOINT, $body);

            if (! $resp->ok()) {
                return [
                    'ok' => false,
                    'text' => '❌ خطا در دریافت پاسخ از سرویس هوش مصنوعی (کد '.$resp->status().'). لطفاً کمی بعد دوباره تلاش کنید.',
                ];
            }

            $json = $resp->json();
            $text = is_array($json) ? $this->extractOutputText($json) : '';
            if ($text === '') {
                return [
                    'ok' => false,
                    'text' => '⚠️ پاسخی از مدل هوشمند دریافت نشد. لطفاً سوال خود را واضح‌تر بفرستید.',
                ];
            }

            return [
                'ok' => true,
                'text' => mb_substr($text, 0, 3800),
                'interaction_id' => is_array($json) && isset($json['id']) ? (string) $json['id'] : null,
            ];
        } catch (\Throwable) {
            return [
                'ok' => false,
                'text' => '❌ خطای موقت در ارتباط با سرور هوش مصنوعی.',
            ];
        }
    }

    public function resolveApiKey(ManagedBot $bot): string
    {
        $enc = (string) ($bot->setting('ai_api_key_enc', '') ?? '');
        if ($enc !== '') {
            try {
                $decrypted = Crypt::decryptString($enc);
                if (trim($decrypted) !== '') {
                    return trim($decrypted);
                }
            } catch (\Throwable) {
                // ignore invalid cipher
            }
        }

        return trim((string) config('hajibot.ai.gemini_api_key', ''));
    }

    public function hasCustomKey(ManagedBot $bot): bool
    {
        return trim((string) ($bot->setting('ai_api_key_enc', '') ?? '')) !== '';
    }

    public function encryptKey(string $plain): string
    {
        return Crypt::encryptString(trim($plain));
    }

    /**
     * استخراج متن نهایی مدل از ساختار steps در Gemini Interactions API.
     *
     * @param  array<string, mixed>  $json
     */
    private function extractOutputText(array $json): string
    {
        $steps = $json['steps'] ?? ($json['outputs'] ?? null);
        if (! is_array($steps)) {
            return '';
        }

        $chunks = [];
        foreach (array_reverse($steps) as $step) {
            if (! is_array($step)) {
                continue;
            }
            $stepType = (string) ($step['type'] ?? 'model_output');
            if ($stepType !== 'model_output' && isset($step['type'])) {
                if ($chunks !== []) {
                    break;
                }

                continue;
            }
            $content = $step['content'] ?? null;
            if (is_array($content)) {
                $stepTexts = [];
                foreach ($content as $part) {
                    if (is_array($part) && ($part['type'] ?? 'text') === 'text' && ! empty($part['text'])) {
                        $stepTexts[] = (string) $part['text'];
                    }
                }
                if ($stepTexts !== []) {
                    array_unshift($chunks, implode("\n", $stepTexts));
                }
            } elseif (isset($step['text']) && is_string($step['text'])) {
                array_unshift($chunks, $step['text']);
            }
        }

        return trim(implode("\n\n", $chunks));
    }
}
