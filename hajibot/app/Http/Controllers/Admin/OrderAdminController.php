<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AirdropClaim;
use App\Models\BotMember;
use App\Models\CoinOrder;
use App\Services\CoinEconomyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class OrderAdminController extends Controller
{
    public function index(): View
    {
        $orders = CoinOrder::query()
            ->with(['user', 'reviewer'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate(20);

        $claims = AirdropClaim::query()
            ->with(['bot', 'member'])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->paginate(20, ['*'], 'claims_page')
            ->withQueryString();

        return view('admin.orders.index', [
            'orders' => $orders,
            'claims' => $claims,
        ]);
    }

    public function decide(Request $request, CoinOrder $order, CoinEconomyService $economy): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['nullable', 'string', 'max:400'],
        ]);

        $msg = DB::transaction(function () use ($request, $order, $data, $economy): array {
            /** @var CoinOrder $locked */
            $locked = CoinOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($locked->status !== 'pending') {
                return ['ok' => false, 'msg' => 'این سفارش قبلاً بررسی شده است.'];
            }

            if ($data['decision'] === 'approve') {
                $locked->status = 'approved';
                $locked->reviewed_by = $request->user()->id;
                $locked->reviewed_at = now();
                if (! empty($data['note'])) {
                    $locked->note = $data['note'];
                }
                $locked->save();

                if ($locked->user) {
                    $economy->credit(
                        $locked->user,
                        $locked->coins_amount,
                        'coin_order',
                        "شارژ خرید سکه (#{$locked->id} — {$locked->package_name})",
                        ['order_id' => $locked->id]
                    );
                }

                return ['ok' => true, 'msg' => "سفارش #{$locked->id} تایید و {$locked->coins_amount} سکه به حساب کاربر اضافه شد."];
            }

            $locked->status = 'rejected';
            $locked->reviewed_by = $request->user()->id;
            $locked->reviewed_at = now();
            if (! empty($data['note'])) {
                $locked->note = $data['note'];
            }
            $locked->save();

            return ['ok' => true, 'msg' => "سفارش #{$locked->id} رد شد."];
        });

        return back()->with($msg['ok'] ? 'status' : 'error', $msg['msg']);
    }

    public function decideClaim(Request $request, AirdropClaim $claim): RedirectResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:paid,rejected'],
            'tx_hash' => ['nullable', 'string', 'max:180'],
        ]);

        $msg = DB::transaction(function () use ($claim, $data): array {
            /** @var AirdropClaim $locked */
            $locked = AirdropClaim::query()->lockForUpdate()->findOrFail($claim->id);
            if ($locked->status !== 'pending') {
                return ['ok' => false, 'msg' => 'این درخواست برداشت قبلاً تعیین وضعیت شده است.'];
            }

            $locked->status = $data['decision'];
            $locked->tx_hash = $data['tx_hash'] ?? null;
            $locked->processed_at = now();
            $locked->save();

            if ($data['decision'] === 'rejected' && $locked->bot_member_id) {
                $member = BotMember::query()->lockForUpdate()->find($locked->bot_member_id);
                if ($member) {
                    $member->coins += $locked->amount;
                    $member->save();
                }
            }

            return ['ok' => true, 'msg' => "درخواست برداشت #{$locked->id} به‌روزرسانی شد."];
        });

        return back()->with($msg['ok'] ? 'status' : 'error', $msg['msg']);
    }
}
