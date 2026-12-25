<?php

namespace App\Http\Controllers\Bot;

use App\Http\Controllers\Controller;
use App\Services\RustEngineClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Fallback proxy forwarding Child Bot webhooks to Rust HajiEngine when Nginx is not fronting `/bot/webhook/{uuid}`.
 */
class ChildBotWebhookController extends Controller
{
    public function handle(Request $request, string $uuid, RustEngineClient $engine): JsonResponse
    {
        $rawContent = $request->getContent();
        if (strlen($rawContent) > 1048576) {
            return response()->json(['ok' => false, 'error' => 'payload too large'], 413);
        }

        $res = $engine->forwardChildWebhook(
            $uuid,
            $rawContent,
            (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '')
        );

        return response()->json($res['json'], $res['status']);
    }
}
