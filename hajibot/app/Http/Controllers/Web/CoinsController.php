<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\CoinOrder;
use App\Models\User;
use App\Services\CoinEconomyService;
use App\Services\PaymentGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CoinsController extends Controller
{
    /** @var array<string, array{name: string, coins: int, price_toman: int}> */
    public const PACKAGES = [
        'bronze' => ['name' => 'بسته برنزی (۱۰۰ سکه)', 'coins' => 100, 'price_toman' => 20000],
        'silver' => ['name' => 'بسته نقره‌ای (۳۰۰ سکه)', 'coins' => 300, 'price_toman' => 50000],
        'gold' => ['name' => 'بسته طلایی (۱٬۰۰۰ سکه)', 'coins' => 1000, 'price_toman' => 150000],
    ];

    public function index(Request $request, PaymentGatewayService $gateway): View
    {
        $user = $request->user();
        $refCode = $user->ensureReferralCode();

        return view('web.coins', [
            'user' => $user,
            'refUrl' => url('/?ref='.$refCode),
            'referralsCount' => User::query()->where('referred_by', $user->id)->count(),
            'transactions' => $user->coinTransactions()->limit(25)->get(),
            'orders' => $user->coinOrders()->limit(15)->get(),
            'packages' => self::PACKAGES,
            'wheelCost' => CoinEconomyService::WHEEL_COST,
            'prizes' => CoinEconomyService::WHEEL_PRIZES,
            'gatewayDriver' => $gateway->activeDriver(),
        ]);
    }

    public function spinWheel(Request $request, CoinEconomyService $economy): JsonResponse|RedirectResponse
    {
        $res = $economy->spinWheel($request->user());
        if ($request->expectsJson()) {
            return response()->json($res, $res['ok'] ? 200 : 422);
        }

        return back()->with($res['ok'] ? 'status' : 'error', $res['message']);
    }

    public function transfer(Request $request, CoinEconomyService $economy): RedirectResponse
    {
        $data = $request->validate([
            'target' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1', 'max:1000000'],
        ]);

        $targetInput = trim($data['target']);
        $recipient = ctype_digit($targetInput)
            ? User::query()->where('telegram_id', (int) $targetInput)->orWhere('id', (int) $targetInput)->first()
            : User::query()->where('email', $targetInput)->orWhere('referral_code', $targetInput)->first();

        if (! $recipient) {
            return back()->withErrors(['target' => 'کاربر مقصد یافت نشد (ایمیل، کد معرف یا آیدی عددی تلگرام را وارد کنید).']);
        }

        $res = $economy->transfer($request->user(), $recipient, (int) $data['amount']);

        return back()->with($res['ok'] ? 'status' : 'error', $res['message']);
    }

    public function storeOrder(Request $request, PaymentGatewayService $gateway): RedirectResponse
    {
        $isGateway = $request->input('payment_method') === 'gateway';
        $data = $request->validate([
            'package' => ['required', 'in:bronze,silver,gold,custom'],
            'custom_coins' => ['nullable', 'integer', 'min:10', 'max:50000'],
            'payment_method' => ['required', 'in:receipt,gateway,manual'],
            'receipt_code' => [$isGateway ? 'nullable' : 'required', 'string', 'min:3', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($data['package'] === 'custom') {
            $coins = max(10, (int) ($data['custom_coins'] ?? 50));
            $price = $coins * 200;
            $pkgName = "بسته دلخواه ({$coins} سکه)";
        } else {
            $pkg = self::PACKAGES[$data['package']];
            $coins = $pkg['coins'];
            $price = $pkg['price_toman'];
            $pkgName = $pkg['name'];
        }

        $order = CoinOrder::query()->create([
            'user_id' => $request->user()->id,
            'package_name' => $pkgName,
            'coins_amount' => $coins,
            'price_toman' => $price,
            'payment_method' => $data['payment_method'],
            'receipt_code' => ! empty($data['receipt_code']) ? trim((string) $data['receipt_code']) : null,
            'note' => $data['note'] ?? null,
            'status' => 'pending',
        ]);

        if ($isGateway) {
            $init = $gateway->initiate($order, route('coins.gateway.callback'));
            if (! $init['ok'] || empty($init['redirect_url'])) {
                $order->status = 'rejected';
                $order->save();

                return back()->with('error', $init['error'] ?? 'اتصال به درگاه پرداخت ناموفق بود.');
            }

            return redirect()->away($init['redirect_url']);
        }

        return back()->with('status', "سفارش «{$pkgName}» ثبت شد و پس از تایید مدیر به موجودی سکه شما اضافه خواهد شد.");
    }

    public function sandboxCheckout(Request $request, string $authority, PaymentGatewayService $gateway): View
    {
        abort_if(! app()->environment(['local', 'testing']) || $gateway->activeDriver() !== 'sandbox', 404);

        $order = CoinOrder::query()
            ->where('user_id', $request->user()->id)
            ->where('authority', $authority)
            ->where('gateway', 'sandbox')
            ->firstOrFail();

        return view('web.gateway-sandbox', [
            'order' => $order,
            'authority' => $authority,
        ]);
    }

    public function sandboxSubmit(Request $request, string $authority, PaymentGatewayService $gateway): RedirectResponse
    {
        abort_if(! app()->environment(['local', 'testing']) || $gateway->activeDriver() !== 'sandbox', 404);

        $order = CoinOrder::query()
            ->where('user_id', $request->user()->id)
            ->where('authority', $authority)
            ->where('gateway', 'sandbox')
            ->firstOrFail();

        $action = $request->input('action') === 'ok' ? 'OK' : 'NOK';
        $res = $gateway->verify($order, $authority, $action);

        return redirect()->route('coins.index')->with($res['ok'] ? 'status' : 'error', $res['message']);
    }

    public function gatewayCallback(Request $request, PaymentGatewayService $gateway): RedirectResponse
    {
        $authority = trim((string) $request->query('Authority', ''));
        $statusParam = strtoupper(trim((string) $request->query('Status', 'NOK')));

        abort_if($authority === '', 404);

        $order = CoinOrder::query()
            ->where('authority', $authority)
            ->firstOrFail();

        $user = $request->user();
        if ($user && (int) $order->user_id !== (int) $user->id) {
            abort(403);
        }
        // Sandbox callbacks always require an authenticated session and local/testing env
        if ($order->gateway === 'sandbox') {
            abort_if(! app()->environment(['local', 'testing']) || ! $user, 404);
        }

        $res = $gateway->verify($order, $authority, $statusParam);

        if (! $user) {
            return redirect()->route('login')->with($res['ok'] ? 'status' : 'error', $res['message']);
        }

        return redirect()->route('coins.index')->with($res['ok'] ? 'status' : 'error', $res['message']);
    }
}
