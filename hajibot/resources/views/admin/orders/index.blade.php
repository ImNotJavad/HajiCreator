@extends('layouts.admin')

@section('title', 'سفارش‌های خرید سکه و برداشت ایردراپ — پنل مدیریت')
@section('header', 'سفارش‌های خرید سکه و درخواست‌های برداشت')

@section('content')
    <div class="hb-surface p-5 mb-8">
        <h2 class="font-bold text-base mb-4">سفارش‌های شارژ سکه کاربران</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="text-slate-500 dark:text-slate-400 border-b border-slate-200 dark:border-white/[0.08]">
                    <tr>
                        <th class="py-2.5 text-right">#</th>
                        <th class="py-2.5 text-right">کاربر</th>
                        <th class="py-2.5 text-right">بسته / مبلغ</th>
                        <th class="py-2.5 text-right">کد پیگیری / فیش</th>
                        <th class="py-2.5 text-right">وضعیت</th>
                        <th class="py-2.5 text-right">عملیات</th>
                    </tr>
                </thead>
                <tbody class="hb-tbody">
                    @forelse($orders as $order)
                        <tr>
                            <td dir="ltr" class="py-3 font-mono text-right">#{{ $order->id }}</td>
                            <td class="py-3">
                                <div class="font-medium">{{ $order->user?->name ?? 'کاربر' }}</div>
                                <div dir="ltr" class="text-xs text-slate-400 text-right font-mono">{{ $order->user?->email ?? $order->user?->telegram_id }}</div>
                            </td>
                            <td class="py-3">
                                <strong>{{ $order->package_name }}</strong>
                                <div class="text-xs text-slate-400">{{ number_format($order->coins_amount) }} سکه / {{ number_format($order->price_toman) }} تومان</div>
                            </td>
                            <td class="py-3 font-mono">
                                <span dir="ltr">{{ $order->ref_id ?: ($order->receipt_code ?: '—') }}</span>
                                <div class="text-xs text-slate-400 font-sans">{{ $order->payment_method }}{{ $order->gateway ? ' ('.$order->gateway.')' : '' }}</div>
                            </td>
                            <td class="py-3">
                                @if($order->status === 'pending')
                                    <span class="px-2.5 py-0.5 rounded-md bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300 font-semibold">در انتظار</span>
                                @elseif($order->status === 'approved')
                                    <span class="px-2.5 py-0.5 rounded-md bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300 font-semibold">تایید شده</span>
                                @else
                                    <span class="px-2.5 py-0.5 rounded-md bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300 font-semibold">رد شده</span>
                                @endif
                            </td>
                            <td class="py-3">
                                @if($order->status === 'pending' && auth()->user()->isOwner())
                                    <div class="flex items-center gap-1.5">
                                        <form method="POST" action="{{ route('admin.orders.decide', $order) }}">
                                            @csrf
                                            <input type="hidden" name="decision" value="approve">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white font-semibold cursor-pointer">تایید و شارژ</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.orders.decide', $order) }}">
                                            @csrf
                                            <input type="hidden" name="decision" value="reject">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-600 hover:bg-rose-500 text-white font-semibold cursor-pointer">رد</button>
                                        </form>
                                    </div>
                                @else
                                    <span class="text-slate-400">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-8 text-center text-slate-400">سفارشی ثبت نشده است.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $orders->links() }}</div>
    </div>

    <div class="hb-surface p-5">
        <h2 class="font-bold text-base mb-4">درخواست‌های برداشت ایردراپ ربات‌ها</h2>
        <div class="overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="text-slate-500 dark:text-slate-400 border-b border-slate-200 dark:border-white/[0.08]">
                    <tr>
                        <th class="py-2.5 text-right">ربات</th>
                        <th class="py-2.5 text-right">عضو</th>
                        <th class="py-2.5 text-right">کیف پول</th>
                        <th class="py-2.5 text-right">مبلغ</th>
                        <th class="py-2.5 text-right">وضعیت</th>
                        <th class="py-2.5 text-right">عملیات</th>
                    </tr>
                </thead>
                <tbody class="hb-tbody">
                    @forelse($claims as $claim)
                        <tr>
                            <td class="py-3">{{ $claim->bot?->name ?? '—' }}</td>
                            <td class="py-3">{{ $claim->member?->name ?? 'کاربر' }}</td>
                            <td dir="ltr" class="py-3 font-mono text-xs text-right">{{ $claim->wallet_address }}</td>
                            <td class="py-3 font-mono font-bold">{{ number_format($claim->amount) }}</td>
                            <td class="py-3">
                                @if($claim->status === 'pending')
                                    <span class="px-2.5 py-0.5 rounded-md bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300 font-semibold">در انتظار</span>
                                @elseif($claim->status === 'paid')
                                    <span class="px-2.5 py-0.5 rounded-md bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300 font-semibold">پرداخت شد</span>
                                @else
                                    <span class="px-2.5 py-0.5 rounded-md bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300 font-semibold">رد شده</span>
                                @endif
                            </td>
                            <td class="py-3">
                                @if($claim->status === 'pending' && auth()->user()->isOwner())
                                    <div class="flex items-center gap-1.5">
                                        <form method="POST" action="{{ route('admin.orders.claims.decide', $claim) }}" class="flex gap-1">
                                            @csrf
                                            <input type="hidden" name="decision" value="paid">
                                            <input type="text" name="tx_hash" placeholder="TxHash" dir="ltr" class="w-24 rounded-lg border border-slate-200 dark:border-white/10 bg-slate-50 dark:bg-[#080D1A] px-2 py-1">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-emerald-600 text-white cursor-pointer">پرداخت شد</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.orders.claims.decide', $claim) }}">
                                            @csrf
                                            <input type="hidden" name="decision" value="rejected">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-600 text-white cursor-pointer">رد و برگشت</button>
                                        </form>
                                    </div>
                                @else
                                    <span dir="ltr" class="font-mono text-slate-400">{{ $claim->tx_hash ?: '—' }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-8 text-center text-slate-400">درخواست برداشتی ثبت نشده است.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $claims->links() }}</div>
    </div>
@endsection
