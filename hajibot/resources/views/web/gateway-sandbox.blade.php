@extends('layouts.app')

@section('title', 'درگاه پرداخت آزمایشی — ' . config('hajibot.site.name'))

@section('content')
    <div class="max-w-lg mx-auto hb-surface p-6 sm:p-8 space-y-6">
        <div class="flex items-center justify-between border-b border-slate-100 dark:border-white/[0.08] pb-4">
            <div class="flex items-center gap-3">
                <span class="inline-flex items-center justify-center w-10 h-10 rounded-xl bg-indigo-500/15 text-indigo-500 dark:text-emerald-400 border border-indigo-500/20">
                    <x-hb-icon name="shield" class="w-5 h-5" />
                </span>
                <div>
                    <h1 class="font-extrabold text-base">درگاه پرداخت آنلاین {{ config('hajibot.site.name') }}</h1>
                    <p class="text-xs text-slate-400">محیط شبیه‌سازی پرداخت (Sandbox Gateway)</p>
                </div>
            </div>
            <span dir="ltr" class="font-mono text-xs px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-white/[0.06]">{{ $authority }}</span>
        </div>

        <div class="hb-subsurface p-4 space-y-2.5 text-xs">
            <div class="flex justify-between">
                <span class="text-slate-500 dark:text-slate-400">عنوان سفارش:</span>
                <strong class="text-slate-800 dark:text-slate-100">{{ $order->package_name }}</strong>
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500 dark:text-slate-400">مقدار شارژ آنی:</span>
                <strong class="text-amber-600 dark:text-amber-300">{{ number_format($order->coins_amount) }} سکه</strong>
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500 dark:text-slate-400">مبلغ قابل پرداخت:</span>
                <strong class="text-emerald-600 dark:text-emerald-400 text-sm">{{ number_format($order->price_toman) }} تومان</strong>
            </div>
            <div class="flex justify-between">
                <span class="text-slate-500 dark:text-slate-400">وضعیت فعلی:</span>
                <span class="font-semibold">{{ $order->status === 'approved' ? 'پرداخت‌شده' : ($order->status === 'rejected' ? 'لغو‌شده' : 'در انتظار پرداخت') }}</span>
            </div>
        </div>

        @if($order->status === 'pending')
            <form method="POST" action="{{ route('coins.gateway.sandbox.submit', $authority) }}" class="grid sm:grid-cols-2 gap-3 text-xs font-bold">
                @csrf
                <button type="submit" name="action" value="ok" class="hb-btn-emerald py-3 justify-center">
                    <x-hb-icon name="bolt" class="w-4 h-4" />
                    <span>تایید پرداخت موفق (شارژ آنی)</span>
                </button>
                <button type="submit" name="action" value="cancel" class="px-4 py-3 rounded-xl border border-rose-300 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-300 hover:bg-rose-100 dark:hover:bg-rose-500/20 transition cursor-pointer">
                    انصراف از پرداخت
                </button>
            </form>
        @else
            <a href="{{ route('coins.index') }}" class="hb-btn-primary w-full py-2.5 text-xs">
                بازگشت به کیف پول سکه
            </a>
        @endif
    </div>
@endsection
