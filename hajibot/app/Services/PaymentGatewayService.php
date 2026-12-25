<?php

namespace App\Services;

use App\Models\CoinOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class PaymentGatewayService
{
    public function __construct(
        private readonly CoinEconomyService $economy,
    ) {}

    private function isLocalOrTesting(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    public function activeDriver(): string
    {
        $driver = strtolower(trim((string) config('hajibot.gateway.driver', 'disabled')));

        if ($driver === 'zarinpal') {
            return trim((string) config('hajibot.gateway.zarinpal_merchant_id', '')) !== ''
                ? 'zarinpal'
                : 'disabled';
        }

        if ($driver === 'sandbox') {
            return $this->isLocalOrTesting() ? 'sandbox' : 'disabled';
        }

        return 'disabled';
    }

    /**
     * شروع پرداخت آنلاین و برگرداندن نشانی هدایت کاربر به درگاه.
     *
     * @return array{ok: bool, driver: string, redirect_url?: string, authority?: string, error?: string}
     */
    public function initiate(CoinOrder $order, string $callbackUrl): array
    {
        $driver = $this->activeDriver();

        if ($driver === 'disabled') {
            return [
                'ok' => false,
                'driver' => 'disabled',
                'error' => 'درگاه پرداخت آنلاین غیرفعال است یا هنوز پیکربندی نشده است.',
            ];
        }

        if ($driver === 'zarinpal') {
            $merchantId = trim((string) config('hajibot.gateway.zarinpal_merchant_id', ''));
            $isSandboxZp = (bool) config('hajibot.gateway.zarinpal_sandbox', false);
            $base = $isSandboxZp ? 'https://sandbox.zarinpal.com' : 'https://payment.zarinpal.com';
            $siteName = (string) config('hajibot.site.name', 'حاجی کریتور');

            try {
                $resp = Http::timeout(12)->post("{$base}/pg/v4/payment/request.json", [
                    'merchant_id' => $merchantId,
                    'amount' => $order->price_toman * 10, // ریال
                    'callback_url' => $callbackUrl,
                    'description' => "خرید {$order->package_name} در {$siteName} (#{$order->id})",
                ]);
                $json = $resp->json();
                $code = (int) ($json['data']['code'] ?? 0);
                $authority = (string) ($json['data']['authority'] ?? '');

                if ($resp->ok() && $code === 100 && $authority !== '') {
                    $order->gateway = 'zarinpal';
                    $order->authority = $authority;
                    $order->receipt_code = $authority;
                    $order->save();

                    return [
                        'ok' => true,
                        'driver' => 'zarinpal',
                        'authority' => $authority,
                        'redirect_url' => "{$base}/pg/StartPay/{$authority}",
                    ];
                }

                return [
                    'ok' => false,
                    'driver' => 'zarinpal',
                    'error' => (string) ($json['errors']['message'] ?? 'اتصال به درگاه زرین‌پال ناموفق بود.'),
                ];
            } catch (\Throwable) {
                return [
                    'ok' => false,
                    'driver' => 'zarinpal',
                    'error' => 'خطای موقت در اتصال به درگاه پرداخت.',
                ];
            }
        }

        if ($driver === 'sandbox' && $this->isLocalOrTesting()) {
            // درگاه آزمایشی داخلی (صرفاً در محیط local/testing)
            $authority = 'SBX-'.strtoupper(bin2hex(random_bytes(8)));
            $order->gateway = 'sandbox';
            $order->authority = $authority;
            $order->receipt_code = $authority;
            $order->save();

            return [
                'ok' => true,
                'driver' => 'sandbox',
                'authority' => $authority,
                'redirect_url' => route('coins.gateway.sandbox', ['authority' => $authority]),
            ];
        }

        return [
            'ok' => false,
            'driver' => 'disabled',
            'error' => 'درگاه پرداخت در دسترس نیست.',
        ];
    }

    /**
     * تایید تراکنش و شارژ اتمیک (Idempotent) سکه کاربر.
     *
     * @return array{ok: bool, status: string, message: string, ref_id?: string}
     */
    public function verify(CoinOrder $order, string $authority, string $gatewayStatus = 'OK'): array
    {
        if (! $order->authority || ! hash_equals((string) $order->authority, $authority)) {
            return ['ok' => false, 'status' => 'rejected', 'message' => 'کد مرجع پرداخت با سفارش هم‌خوانی ندارد.'];
        }

        if ($order->status === 'approved') {
            return ['ok' => true, 'status' => 'approved', 'message' => 'این سفارش قبلاً تایید و شارژ شده است.', 'ref_id' => (string) $order->ref_id];
        }

        if ($order->status === 'rejected') {
            return ['ok' => false, 'status' => 'rejected', 'message' => 'این سفارش قبلاً لغو یا رد شده است.'];
        }

        if (strtoupper($gatewayStatus) !== 'OK') {
            DB::transaction(function () use ($order): void {
                $locked = CoinOrder::query()->lockForUpdate()->findOrFail($order->id);
                if ($locked->status === 'pending') {
                    $locked->status = 'rejected';
                    $locked->reviewed_at = now();
                    $locked->save();
                }
            });

            return ['ok' => false, 'status' => 'rejected', 'message' => 'پرداخت توسط کاربر لغو شد یا ناموفق بود.'];
        }

        $refId = null;

        if ($order->gateway === 'zarinpal') {
            $merchantId = trim((string) config('hajibot.gateway.zarinpal_merchant_id', ''));
            if ($merchantId === '') {
                return ['ok' => false, 'status' => 'pending', 'message' => 'مرچنت کد زرین‌پال پیکربندی نشده است.'];
            }
            $isSandboxZp = (bool) config('hajibot.gateway.zarinpal_sandbox', false);
            $base = $isSandboxZp ? 'https://sandbox.zarinpal.com' : 'https://payment.zarinpal.com';

            try {
                $resp = Http::timeout(12)->post("{$base}/pg/v4/payment/verify.json", [
                    'merchant_id' => $merchantId,
                    'amount' => $order->price_toman * 10,
                    'authority' => $authority,
                ]);
                $json = $resp->json();
                $code = (int) ($json['data']['code'] ?? 0);
                if (! $resp->ok() || ! in_array($code, [100, 101], true)) {
                    return ['ok' => false, 'status' => 'pending', 'message' => 'تایید تراکنش توسط درگاه زرین‌پال انجام نشد.'];
                }
                $refId = (string) ($json['data']['ref_id'] ?? $authority);
            } catch (\Throwable) {
                return ['ok' => false, 'status' => 'pending', 'message' => 'خطا در استعلام تاییدیه از درگاه زرین‌پال.'];
            }
        } elseif ($order->gateway === 'sandbox' && $this->isLocalOrTesting()) {
            $refId = 'SBXREF-'.strtoupper(substr(hash('sha256', $authority.'|'.$order->id), 0, 10));
        } else {
            return ['ok' => false, 'status' => 'rejected', 'message' => 'درگاه پرداخت این سفارش معتبر یا مجاز نیست.'];
        }

        return DB::transaction(function () use ($order, $refId): array {
            /** @var CoinOrder $locked */
            $locked = CoinOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status === 'approved') {
                return ['ok' => true, 'status' => 'approved', 'message' => 'این سفارش قبلاً شارژ شده است.', 'ref_id' => (string) $locked->ref_id];
            }
            if ($locked->status !== 'pending') {
                return ['ok' => false, 'status' => $locked->status, 'message' => 'امکان تایید این سفارش وجود ندارد.'];
            }

            $locked->status = 'approved';
            $locked->ref_id = $refId;
            $locked->paid_at = now();
            $locked->reviewed_at = now();
            $locked->save();

            $user = $locked->user;
            if ($user) {
                $this->economy->credit(
                    $user,
                    $locked->coins_amount,
                    'gateway_purchase',
                    "شارژ آنلاین {$locked->package_name} (کد پیگیری: {$refId})",
                    ['order_id' => $locked->id, 'gateway' => $locked->gateway, 'ref_id' => $refId]
                );
            }

            return [
                'ok' => true,
                'status' => 'approved',
                'ref_id' => $refId,
                'message' => "پرداخت با موفقیت انجام شد (کد رهگیری: {$refId}) و {$locked->coins_amount} سکه به حساب شما اضافه شد!",
            ];
        });
    }
}
