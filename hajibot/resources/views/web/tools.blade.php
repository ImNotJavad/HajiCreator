@extends('layouts.app')

@section('title', 'ابزارهای هوشمند وب و ربات — ' . config('hajibot.site.name'))

@section('content')
    <div class="mb-6">
        <h1 class="text-2xl font-extrabold flex items-center gap-2.5">
            <span class="inline-flex items-center justify-center w-9 h-9 rounded-xl bg-indigo-500/15 text-indigo-500 dark:text-emerald-400 border border-indigo-500/20">
                <x-hb-icon name="tools" class="w-5 h-5" />
            </span>
            <span>جعبه ابزار وب {{ config('hajibot.site.name') }}</span>
        </h1>
        <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">
            جستجوی کانال تلگرام (JSON/XML)، کپچای تصویری و نمودار آمار PNG، بررسی کد ملی، مبدل فونت و فینگلیش، و شمارشگر نوروز به‌صورت یکپارچه.
        </p>
    </div>

    <div class="grid lg:grid-cols-2 gap-6 mb-8">
        {{-- جستجو در کانال تلگرام --}}
        <div class="hb-surface p-6 space-y-4">
            <h2 class="font-bold text-base">جستجو در کانال عمومی تلگرام</h2>
            <form method="GET" action="{{ route('tools.index') }}" class="grid sm:grid-cols-3 gap-2.5 text-xs">
                <input type="text" name="channel" required dir="ltr" value="{{ request('channel') }}" placeholder="@channel_username" class="hb-input py-2">
                <input type="text" name="q" required value="{{ request('q') }}" placeholder="عبارت جستجو..." class="hb-input py-2">
                <button type="submit" class="hb-btn-primary py-2 cursor-pointer">جستجو</button>
            </form>
            <div class="text-xs text-slate-500 dark:text-slate-400 flex flex-wrap items-center gap-2">
                <span>وب‌سرویس JSON/XML:</span>
                <code class="px-2 py-0.5 rounded bg-slate-100 dark:bg-white/[0.06] font-mono text-indigo-600 dark:text-indigo-300" dir="ltr">/tools/channel-search?username=durov&amp;search=telegram&amp;type=json</code>
                <code class="px-2 py-0.5 rounded bg-slate-100 dark:bg-white/[0.06] font-mono text-indigo-600 dark:text-indigo-300" dir="ltr">...&amp;type=xml</code>
            </div>

            @if($searchResult !== null)
                <div class="pt-3 border-t border-slate-100 dark:border-white/[0.06] space-y-2 text-xs">
                    @if(! $searchResult['ok'])
                        <div class="text-amber-700 dark:text-amber-300">{{ $searchResult['error'] ?? 'موردی یافت نشد.' }}</div>
                    @else
                        @foreach($searchResult['results'] as $item)
                            <div class="p-2.5 hb-subsurface flex items-center justify-between gap-2">
                                <span class="line-clamp-1">{{ $item['excerpt'] ?: 'پست #'.$item['message_id'] }}</span>
                                <a href="{{ $item['url'] }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 dark:text-emerald-400 font-mono shrink-0">مشاهده ↗</a>
                            </div>
                        @endforeach
                    @endif
                </div>
            @endif
        </div>

        {{-- کپچای تصویری و نمودار آمار PNG --}}
        <div class="hb-surface p-6 space-y-4">
            <h2 class="font-bold text-base">مولد تصویر کپچا و نمودار آمار (PNG خالص)</h2>
            <div class="grid sm:grid-cols-2 gap-4 items-center text-xs">
                <div class="p-3.5 hb-subsurface space-y-2 text-center">
                    <div class="font-semibold">پیش‌نمایش کپچا (<code dir="ltr" class="font-mono">{{ $captchaSeed }}</code>)</div>
                    <div class="p-2 rounded-lg bg-white inline-block border border-slate-200 dark:border-white/10">
                        <img src="{{ route('tools.captcha', ['cap' => $captchaSeed, 'style' => 1]) }}" alt="Captcha Preview" class="mx-auto rounded">
                    </div>
                    <div class="text-xs text-slate-400">در ربات‌های با قفل کپچا به‌صورت خودکار ارسال می‌شود.</div>
                </div>
                <div class="p-3.5 hb-subsurface space-y-2 text-center">
                    <div class="font-semibold">نمودار آمار میله‌ای PNG</div>
                    <div class="p-2 rounded-lg bg-white border border-slate-200 dark:border-white/10">
                        <img src="{{ route('tools.chart', ['dayamar' => ['D1' => 14, 'D2' => 28, 'D3' => 42, 'D4' => 35]]) }}" alt="Stats Chart PNG" class="mx-auto rounded max-h-32">
                    </div>
                    <div class="text-xs text-slate-400 font-mono" dir="ltr">/tools/chart.png</div>
                </div>
            </div>
        </div>

        {{-- بررسی کد ملی و شمارشگر عید --}}
        <div class="hb-surface p-6 space-y-4">
            <h2 class="font-bold text-base">اعتبارسنجی کد ملی و شمارشگر نوروز</h2>
            <form method="GET" action="{{ route('tools.index') }}" class="flex gap-2 text-xs">
                <input type="text" name="meli" value="{{ request('meli') }}" dir="ltr" placeholder="0084575948" class="hb-input flex-1 py-2 font-mono">
                <button type="submit" class="hb-btn-emerald px-4 py-2 cursor-pointer">بررسی</button>
            </form>
            @if($meliResult !== null)
                <div class="p-3 rounded-xl text-xs font-semibold {{ $meliResult['valid'] ? 'bg-emerald-50 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-400/20' : 'bg-rose-50 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300 border border-rose-200 dark:border-rose-400/20' }}">
                    {{ $meliResult['message'] }} (<span dir="ltr" class="font-mono">{{ $meliResult['normalized'] }}</span>)
                </div>
            @endif

            <div class="rounded-xl bg-indigo-50 dark:bg-indigo-500/10 border border-indigo-200/80 dark:border-indigo-400/20 p-4 text-xs flex items-center justify-between">
                <div>
                    <div class="font-bold text-indigo-800 dark:text-indigo-200">شمارشگر تا نوروز {{ $eid['target_jalali'] }}</div>
                    <div class="text-indigo-600 dark:text-indigo-300 mt-1">در ربات‌ها با دستور <code dir="ltr" class="font-mono">/eid</code> نیز فعال است.</div>
                </div>
                <div dir="ltr" class="font-mono font-extrabold text-sm text-indigo-700 dark:text-emerald-300">
                    {{ $eid['days'] }}d : {{ $eid['hours'] }}h : {{ $eid['minutes'] }}m
                </div>
            </div>
        </div>

        {{-- فونت زیبا و تبدیل فینگلیش --}}
        <div class="hb-surface p-6 space-y-4">
            <h2 class="font-bold text-base">مبدل فونت زیبا و فینگلیش به فارسی</h2>
            <div class="grid sm:grid-cols-2 gap-3 text-xs">
                <form method="GET" action="{{ route('tools.index') }}" class="flex gap-2">
                    <input type="text" name="font_text" value="{{ request('font_text') }}" dir="ltr" placeholder="English text..." class="hb-input flex-1 py-2">
                    <button type="submit" class="hb-btn-primary px-3.5 py-2 cursor-pointer">فونت</button>
                </form>
                <form method="GET" action="{{ route('tools.index') }}" class="flex gap-2">
                    <input type="text" name="finglish" value="{{ request('finglish') }}" dir="ltr" placeholder="Finglish -> فارسی" class="hb-input flex-1 py-2">
                    <button type="submit" class="px-3.5 py-2 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-semibold cursor-pointer">تبدیل</button>
                </form>
            </div>

            @if($fontResults)
                <div class="grid sm:grid-cols-2 gap-2 text-xs pt-2">
                    @foreach($fontResults as $styleName => $styled)
                        <div class="p-2.5 hb-subsurface flex items-center justify-between gap-2">
                            <span dir="ltr" class="truncate">{{ $styled }}</span>
                            <button type="button" data-copy="{{ $styled }}" class="text-indigo-600 dark:text-emerald-400 text-xs font-semibold shrink-0 cursor-pointer">کپی</button>
                        </div>
                    @endforeach
                </div>
            @endif

            @if($finglishResult !== null)
                <div class="p-3 rounded-xl bg-sky-50 dark:bg-sky-500/10 border border-sky-200 dark:border-sky-400/20 text-xs text-sky-900 dark:text-sky-200">
                    خروجی فارسی: <strong>{{ $finglishResult }}</strong>
                </div>
            @endif
        </div>
    </div>
@endsection
