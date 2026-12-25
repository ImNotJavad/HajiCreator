@extends('layouts.app')

@section('title', 'استودیو ساخت ربات — ' . config('hajibot.site.name'))

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-extrabold flex items-center gap-2.5">
                <span class="inline-flex items-center justify-center w-9 h-9 rounded-xl bg-emerald-500/15 text-emerald-500 dark:text-emerald-400 border border-emerald-500/20">
                    <x-hb-icon name="studio" class="w-5 h-5" />
                </span>
                <span>استودیو ساخت و مدیریت ربات تلگرام</span>
            </h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">
                سهمیه رایگان شما: {{ $user->bot_slots }} ربات • ربات‌های فعلی: {{ $bots->count() }} •
                ربات‌های اضافه: {{ $extraCost }} سکه (موجودی فعلی: {{ number_format($user->coins) }} سکه)
            </p>
        </div>
        <a href="{{ route('coins.index') }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-amber-50 dark:bg-amber-500/10 text-amber-800 dark:text-amber-300 border border-amber-200 dark:border-amber-400/25 text-xs font-bold shrink-0">
            <x-hb-icon name="coins" class="w-4 h-4" />
            <span>{{ number_format($user->coins) }} سکه</span>
        </a>
    </div>

    <div class="grid lg:grid-cols-12 gap-6 items-start">
        {{-- فرم ساخت ربات جدید --}}
        <div class="lg:col-span-5 hb-surface p-6 space-y-4">
            <h2 class="font-bold text-base border-b border-slate-100 dark:border-white/[0.08] pb-3 flex items-center gap-2">
                <x-hb-icon name="bot" class="w-4 h-4 text-indigo-500 dark:text-emerald-400" />
                <span>ساخت ربات تلگرام جدید</span>
            </h2>

            <form method="POST" action="{{ route('studio.bots.store') }}" class="space-y-4" x-data="{ sandbox: @js((bool) old('is_sandbox', false)) }">
                @csrf
                <div>
                    <label class="block text-xs font-semibold mb-1.5">نام نمایشی ربات</label>
                    <input type="text" name="name" required value="{{ old('name') }}" placeholder="مثلاً: ربات فروشگاه من"
                           class="hb-input text-sm">
                </div>

                <div>
                    <label class="block text-xs font-semibold mb-1.5">انتخاب قالب آماده</label>
                    <select name="template_slug" class="hb-input text-sm">
                        @foreach($templates as $slug => $tpl)
                            <option value="{{ $slug }}" @selected(old('template_slug', request('template', 'creator_pro')) === $slug)>{{ $tpl['title'] }}</option>
                        @endforeach
                    </select>
                </div>

                <label class="flex items-center gap-2 text-xs font-medium text-indigo-700 dark:text-emerald-300 p-3 rounded-xl hb-subsurface cursor-pointer">
                    <input type="checkbox" name="is_sandbox" value="1" x-model="sandbox" class="rounded accent-emerald-500">
                    <span>ساخت آزمایشی بدون توکن BotFather (برای طراحی و تست لایو در وب)</span>
                </label>

                <div x-show="!sandbox">
                    <label class="block text-xs font-semibold mb-1.5">توکن دریافتی از <span dir="ltr" class="font-mono text-indigo-500 dark:text-indigo-400">@BotFather</span></label>
                    <input type="text" name="bot_token" dir="ltr" autocomplete="off" value="{{ old('bot_token') }}" placeholder="123456789:AAEEFF..."
                           class="hb-input text-xs font-mono">
                    <p class="text-xs text-slate-400 mt-1.5">توکن در دیتابیس به‌صورت رمزنگاری‌شده ذخیره و وب‌هوک خودکار متصل می‌شود.</p>
                </div>

                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن استارت <code dir="ltr" class="font-mono">/start</code> (اختیاری)</label>
                    <textarea name="welcome_text" rows="2" placeholder="خوش آمدید {NAME} عزیز..."
                              class="hb-input text-sm">{{ old('welcome_text') }}</textarea>
                </div>

                <button type="submit" class="hb-btn-emerald w-full py-3 text-sm">
                    <x-hb-icon name="bolt" class="w-4 h-4" />
                    <span>ساخت ربات</span>
                </button>
            </form>
        </div>

        {{-- لیست ربات‌های کاربر --}}
        <div class="lg:col-span-7 space-y-4">
            @forelse($bots as $bot)
                <div class="hb-surface p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 hover:border-indigo-400/50 dark:hover:border-emerald-400/35 transition">
                    <div class="min-w-0">
                        <div class="flex flex-wrap items-center gap-2 mb-2">
                            <h3 class="font-bold text-base">{{ $bot->name }}</h3>
                            <span dir="ltr" class="font-mono text-xs text-slate-500 dark:text-slate-400">{{ '@' . $bot->username }}</span>
                            <span class="text-xs px-2.5 py-0.5 rounded-lg font-medium {{ $bot->is_sandbox ? 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' }}">
                                {{ $bot->is_sandbox ? 'آزمایشی (وب)' : 'متصل به تلگرام' }}
                            </span>
                            @if(! $bot->is_active)
                                <span class="text-xs px-2.5 py-0.5 rounded-lg bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">متوقف</span>
                            @endif
                        </div>
                        <div class="text-xs text-slate-500 dark:text-slate-400 flex flex-wrap gap-x-4 gap-y-1">
                            <span>گره/منو: <strong class="text-slate-700 dark:text-slate-200">{{ $bot->nodes_count }}</strong></span>
                            <span>اعضا: <strong class="text-slate-700 dark:text-slate-200">{{ $bot->members_count }}</strong></span>
                            <span>فایل‌ها: <strong class="text-slate-700 dark:text-slate-200">{{ $bot->bundles_count }}</strong></span>
                            <span>کد رونوشت: <code dir="ltr" class="font-mono px-1.5 py-0.5 rounded bg-slate-100 dark:bg-white/[0.06] text-indigo-600 dark:text-indigo-300">{{ $bot->blueprint_code }}</code></span>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 text-xs shrink-0">
                        <a href="{{ route('studio.bots.simulator', $bot) }}" class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-semibold shadow-sm transition">
                            <x-hb-icon name="play" class="w-3.5 h-3.5" />
                            <span>تست لایو</span>
                        </a>
                        <a href="{{ route('studio.bots.show', $bot) }}" class="hb-btn-primary text-xs px-3.5 py-2">
                            <x-hb-icon name="settings" class="w-3.5 h-3.5" />
                            <span>منوساز و مدیریت</span>
                        </a>
                    </div>
                </div>
            @empty
                <div class="hb-surface p-10 text-center text-sm text-slate-500 dark:text-slate-400">
                    هنوز رباتی نساخته‌اید. از فرم سمت راست اولین ربات تلگرام خود را بسازید و بلافاصله در مرورگر تست کنید!
                </div>
            @endforelse
        </div>
    </div>
@endsection
