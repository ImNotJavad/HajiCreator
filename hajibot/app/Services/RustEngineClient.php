<?php

namespace App\Services;

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * HTTP Bridge Client between Laravel Web/Studio/Admin Panel and the Rust HajiEngine microservice.
 */
class RustEngineClient
{
    /** @var array<string, array<int, array<string, true>>> */
    private array $pendingByConnection = [];

    /** @var array<string, array<int, true>> */
    private array $scheduledTxByConnection = [];

    public function baseUrl(): string
    {
        return rtrim((string) config('hajibot.engine.url', 'http://127.0.0.1:8088'), '/');
    }

    public function secret(): string
    {
        return (string) config('hajibot.engine.secret', config('hajibot.bot.install_key', 'CHANGE-ME'));
    }

    public function timeoutSeconds(): int
    {
        return max(2, (int) config('hajibot.engine.timeout', 15));
    }

    /**
     * @return array{status: int, json: array<string, mixed>}
     */
    public function forwardMasterWebhook(string $rawBody, string $secretToken): array
    {
        try {
            $resp = Http::timeout($this->timeoutSeconds())
                ->connectTimeout(3)
                ->withHeaders(array_filter([
                    'X-Telegram-Bot-Api-Secret-Token' => $secretToken !== '' ? $secretToken : null,
                ]))
                ->withBody($rawBody, 'application/json')
                ->post($this->baseUrl().'/bot/webhook');

            $decoded = $resp->json();

            return [
                'status' => $resp->status(),
                'json' => is_array($decoded) ? $decoded : ['ok' => $resp->successful()],
            ];
        } catch (\Throwable $e) {
            Log::warning('RustEngine master webhook forward failed: '.$e->getMessage());

            return [
                'status' => 502,
                'json' => ['ok' => false, 'error' => 'rust_engine_unavailable'],
            ];
        }
    }

    /**
     * @return array{status: int, json: array<string, mixed>}
     */
    public function forwardChildWebhook(string $uuid, string $rawBody, string $secretToken): array
    {
        try {
            $resp = Http::timeout($this->timeoutSeconds())
                ->connectTimeout(3)
                ->withHeaders(array_filter([
                    'X-Telegram-Bot-Api-Secret-Token' => $secretToken !== '' ? $secretToken : null,
                ]))
                ->withBody($rawBody, 'application/json')
                ->post($this->baseUrl().'/bot/webhook/'.rawurlencode($uuid));

            $decoded = $resp->json();

            return [
                'status' => $resp->status(),
                'json' => is_array($decoded) ? $decoded : ['ok' => $resp->successful()],
            ];
        } catch (\Throwable $e) {
            Log::warning('RustEngine child webhook forward failed: '.$e->getMessage());

            return [
                'status' => 502,
                'json' => ['ok' => false, 'error' => 'rust_engine_unavailable'],
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $update
     * @return array<string, mixed>
     */
    public function simulateChild(
        int $botId,
        string $mode,
        string $fakeJoin,
        int $actorTgId,
        array $update,
        bool $dryRun = false
    ): array {
        try {
            $resp = Http::timeout($this->timeoutSeconds())
                ->connectTimeout(3)
                ->withHeaders(['X-Haji-Engine-Secret' => $this->secret()])
                ->post($this->baseUrl()."/internal/v1/simulate/child/{$botId}", [
                    'mode' => $mode,
                    'fake_join' => $fakeJoin,
                    'actor_tg_id' => $actorTgId,
                    'update' => $update,
                    'dry_run' => $dryRun,
                ]);

            $json = $resp->json();
            if (is_array($json)) {
                return $json;
            }
        } catch (\Throwable $e) {
            Log::warning('RustEngine simulateChild error: '.$e->getMessage());
        }

        return [
            'ok' => false,
            'error' => 'سرویس Rust HajiEngine در دسترس نیست. لطفاً اجرا بودن haji-engine را بررسی کنید.',
        ];
    }

    /**
     * @param  array<string, mixed>  $update
     * @return array<string, mixed>
     */
    public function simulateMaster(
        string $mode,
        string $fakeJoin,
        int $actorTgId,
        array $update,
        bool $dryRun = false
    ): array {
        try {
            $resp = Http::timeout($this->timeoutSeconds())
                ->connectTimeout(3)
                ->withHeaders(['X-Haji-Engine-Secret' => $this->secret()])
                ->post($this->baseUrl().'/internal/v1/simulate/master', [
                    'mode' => $mode,
                    'fake_join' => $fakeJoin,
                    'actor_tg_id' => $actorTgId,
                    'update' => $update,
                    'dry_run' => $dryRun,
                ]);

            $json = $resp->json();
            if (is_array($json)) {
                return $json;
            }
        } catch (\Throwable $e) {
            Log::warning('RustEngine simulateMaster error: '.$e->getMessage());
        }

        return [
            'ok' => false,
            'error' => 'سرویس Rust HajiEngine در دسترس نیست. لطفاً اجرا بودن haji-engine را بررسی کنید.',
        ];
    }

    public function triggerMasterBroadcast(int $broadcastId, bool $sync = false): bool
    {
        try {
            $url = $this->baseUrl()."/internal/v1/broadcasts/master/{$broadcastId}/trigger".($sync ? '?sync=true' : '');
            $resp = Http::timeout($sync ? 60 : 3)
                ->connectTimeout(2)
                ->withHeaders(['X-Haji-Engine-Secret' => $this->secret()])
                ->post($url);

            return $resp->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function triggerChildBroadcast(int $broadcastId, bool $sync = false): bool
    {
        try {
            $url = $this->baseUrl()."/internal/v1/broadcasts/child/{$broadcastId}/trigger".($sync ? '?sync=true' : '');
            $resp = Http::timeout($sync ? 60 : 3)
                ->connectTimeout(2)
                ->withHeaders(['X-Haji-Engine-Secret' => $this->secret()])
                ->post($url);

            return $resp->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Coalesced cache invalidation that waits for any open DB transaction to commit
     * (prevents N HTTP round-trips during bulk node imports and discards pending keys cleanly
     * on rollback — including sibling nested transactions at the same depth).
     */
    public function invalidateAfterCommit(?string $scope = null, ?int $botId = null): void
    {
        if (app()->runningUnitTests() && ! config('hajibot.engine.notify_in_tests', false)) {
            return;
        }

        $connName = DB::getDefaultConnection();
        $txRecord = null;
        if (app()->bound('db.transactions')) {
            /** @var DatabaseTransactionsManager $manager */
            $manager = app('db.transactions');
            $txRecord = $manager->callbackApplicableTransactions()
                ->filter(fn ($record) => $record->connection === $connName)
                ->last();
        }

        if ($txRecord !== null) {
            $txId = spl_object_id($txRecord);
            $key = ($scope ?? '').':'.($botId ?? '');
            $this->pendingByConnection[$connName][$txId][$key] = true;

            if (! isset($this->scheduledTxByConnection[$connName][$txId])) {
                $this->scheduledTxByConnection[$connName][$txId] = true;

                DB::afterRollBack(function () use ($connName, $txId): void {
                    unset(
                        $this->pendingByConnection[$connName][$txId],
                        $this->scheduledTxByConnection[$connName][$txId]
                    );
                });

                DB::afterCommit(function () use ($connName): void {
                    $byTx = $this->pendingByConnection[$connName] ?? [];
                    unset(
                        $this->pendingByConnection[$connName],
                        $this->scheduledTxByConnection[$connName]
                    );

                    if ($byTx === []) {
                        return;
                    }

                    $uniqueKeys = [];
                    foreach ($byTx as $entries) {
                        foreach ($entries as $k => $_) {
                            $uniqueKeys[$k] = true;
                        }
                    }

                    foreach (array_keys($uniqueKeys) as $k) {
                        [$s, $b] = explode(':', $k, 2);
                        $this->invalidateCache(
                            $s !== '' ? $s : null,
                            $b !== '' ? (int) $b : null
                        );
                    }
                });
            }

            return;
        }

        $this->invalidateCache($scope, $botId);
    }

    public function invalidateCache(?string $scope = null, ?int $botId = null): void
    {
        if (app()->runningUnitTests() && ! config('hajibot.engine.notify_in_tests', false)) {
            return;
        }

        try {
            Http::timeout(2)
                ->connectTimeout(1)
                ->withHeaders(['X-Haji-Engine-Secret' => $this->secret()])
                ->post($this->baseUrl().'/internal/v1/cache/invalidate', array_filter([
                    'scope' => $scope,
                    'bot_id' => $botId,
                ], fn ($v) => $v !== null));
        } catch (\Throwable) {
            // Best-effort cache invalidation; Rust TTL cache expires automatically
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function runMaintenance(string $task): array
    {
        try {
            $resp = Http::timeout(30)
                ->connectTimeout(3)
                ->withHeaders(['X-Haji-Engine-Secret' => $this->secret()])
                ->post($this->baseUrl().'/internal/v1/maintenance/'.rawurlencode($task));

            $json = $resp->json();

            return is_array($json) ? $json : ['ok' => $resp->successful()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function metrics(): ?array
    {
        if (app()->runningUnitTests() && ! config('hajibot.engine.notify_in_tests', false)) {
            return null;
        }

        try {
            $resp = Http::timeout(2)
                ->connectTimeout(1)
                ->withHeaders(['X-Haji-Engine-Secret' => $this->secret()])
                ->get($this->baseUrl().'/internal/v1/metrics');

            $json = $resp->json();

            return $resp->ok() && is_array($json) ? $json : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
