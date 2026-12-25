@extends('layouts.app')

@section('title', config('hajibot.site.name') . ' — ' . config('hajibot.site.tagline'))

@section('content')
    {{-- هیرو استودیو Obsidian Pro --}}
    <section class="relative overflow-hidden rounded-3xl border border-slate-200/80 dark:border-white/10 bg-gradient-to-bl from-slate-900 via-[#0E1529] to-[#080C18] text-white p-7 sm:p-10 lg:p-12 mb-12 shadow-2xl">
        <div class="pointer-events-none absolute -top-24 -left-24 w-72 h-72 rounded-full bg-indigo-500/20 blur-3xl"></div>
        <div class="pointer-events-none absolute -bottom-24 right-1/4 w-72 h-72 rounded-full bg-emerald-500/15 blur-3xl"></div>

        <div class="relative grid lg:grid-cols-12 gap-8 items-center">
            <div class="lg:col-span-7 space-y-5">
                <div class="inline-flex items-center gap-2 text-xs font-semibold px-3.5 py-1.5 rounded-full bg-white/[0.08] border border-white/10 text-emerald-300 backdrop-blur">
                    <x-hb-icon name="bolt" class="w-3.5 h-3.5" />
                    <span>پلتفرم ربات‌ساز تلگرام {{ config('hajibot.site.name') }}</span>
                    @if($botUsername !== 'bot')
                        <span dir="ltr" class="opacity-75 font-mono">{{ '@' . $botUsername }}</span>
                    @endif
                </div>

                <h1 class="text-2xl sm:text-4xl lg:text-[42px] font-extrabold leading-[1.28] tracking-tight">
                    ربات تلگرام اختصاصی خودت را <span class="bg-gradient-to-l from-emerald-400 to-teal-300 bg-clip-text text-transparent">بدون کدنویسی</span> بساز و لحظه‌ای تست کن!
                </h1>

                <p class="text-slate-300 text-sm sm:text-base leading-relaxed max-w-2xl">
                    توکن BotFather خود را وارد کنید یا بدون توکن در شبیه‌ساز آزمایشی طراحی کنید؛ منوهای تو در تو، قفل عضویت و کپچا روی تک‌تک دکمه‌ها، آپلودر VIP، گردونه سکه، ضدلینک گروه، کد رونوشت و تست لایو در مرورگر همه یکجا آماده است.
                </p>

                <div class="flex flex-wrap items-center gap-3 pt-1">
                    <a href="{{ route('studio.index') }}" class="hb-btn-emerald text-sm px-6 py-3">
                        <x-hb-icon name="studio" class="w-4 h-4" />
                        <span>ساخت ربات جدید</span>
                    </a>
                    <a href="{{ route('marketplace.index') }}" class="inline-flex items-center gap-2 px-5 py-3 rounded-xl bg-white/[0.08] hover:bg-white/[0.14] border border-white/10 text-white font-semibold text-sm transition backdrop-blur">
                        <x-hb-icon name="store" class="w-4 h-4 text-indigo-300" />
                        <span>فروشگاه ربات‌ها</span>
                    </a>
                    <a href="{{ route('tools.index') }}" class="inline-flex items-center gap-2 px-4 py-3 rounded-xl bg-indigo-500/15 hover:bg-indigo-500/25 border border-indigo-400/25 text-indigo-200 font-semibold text-sm transition">
                        <x-hb-icon name="tools" class="w-4 h-4" />
                        <span>ابزارهای وب</span>
                    </a>
                </div>
            </div>

            {{-- کارت پیش‌نمایش زنده جریان ربات --}}
            <div class="lg:col-span-5">
                <div class="rounded-2xl border border-white/10 bg-[#0A0F1F]/90 p-5 shadow-2xl space-y-3 backdrop-blur-md">
                    <div class="flex items-center justify-between border-b border-white/[0.08] pb-3 text-xs">
                        <div class="flex items-center gap-2 font-bold text-white">
                            <span class="w-2.5 h-2.5 rounded-full bg-emerald-400 animate-pulse"></span>
                            <span>ساختار زنده ربات‌ساز</span>
                        </div>
                        <span dir="ltr" class="font-mono text-slate-400">@BotFather Webhook</span>
                    </div>

                    <div class="space-y-2 text-xs">
                        <div class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-white/[0.04] border border-white/[0.06]">
                            <span class="font-semibold text-slate-200">منوی شروع و خوش‌آمدگویی</span>
                            <code dir="ltr" class="font-mono px-2 py-0.5 rounded bg-indigo-500/20 text-indigo-300">/start</code>
                        </div>
                        <div class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-white/[0.04] border border-white/[0.06]">
                            <span class="font-semibold text-slate-200">قفل چنل + کپچای تصویری PNG</span>
                            <span class="px-2 py-0.5 rounded bg-emerald-500/15 text-emerald-300 font-semibold">امنیت فعال</span>
                        </div>
                        <div class="flex items-center justify-between px-3.5 py-2.5 rounded-xl bg-white/[0.04] border border-white/[0.06]">
                            <span class="font-semibold text-slate-200">تحویل فایل VIP + کسر سکه</span>
                            <span class="px-2 py-0.5 rounded bg-amber-500/15 text-amber-300 font-semibold">۶ قالب آماده</span>
                        </div>
                    </div>

                    <div class="grid grid-cols-4 gap-2 pt-3 border-t border-white/[0.08] text-center">
                        <div class="p-2 rounded-xl bg-white/[0.03]">
                            <div class="text-base font-extrabold text-white">{{ number_format($botsCount) }}</div>
                            <div class="text-[11px] text-slate-400">ربات</div>
                        </div>
                        <div class="p-2 rounded-xl bg-white/[0.03]">
                            <div class="text-base font-extrabold text-white">{{ number_format($stats['users_total']) }}</div>
                            <div class="text-[11px] text-slate-400">کاربر</div>
                        </div>
                        <div class="p-2 rounded-xl bg-white/[0.03]">
                            <div class="text-base font-extrabold text-white">{{ number_format($stats['bundles_total']) }}</div>
                            <div class="text-[11px] text-slate-400">فایل</div>
                        </div>
                        <div class="p-2 rounded-xl bg-white/[0.03]">
                            <div class="text-base font-extrabold text-emerald-400">{{ number_format($stats['downloads_total']) }}</div>
                            <div class="text-[11px] text-slate-400">تحویل</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    @if($ad)
        <div class="mb-10 hb-surface p-5 flex flex-col sm:flex-row items-center justify-between gap-4 border-indigo-200/70 dark:border-indigo-500/25">
            <div class="flex items-center gap-4">
                @if($ad->image_path)
                    <img src="{{ asset('storage/' . $ad->image_path) }}" alt="{{ $ad->title ?? 'تبلیغ' }}" class="w-16 h-16 rounded-xl object-cover">
                @endif
                <div>
                    @if($ad->title)
                        <div class="font-bold text-slate-900 dark:text-white mb-1">{{ $ad->title }}</div>
                    @endif
                    @if($ad->text)
                        <div class="text-sm text-slate-600 dark:text-slate-300">{!! nl2br(e($ad->text)) !!}</div>
                    @endif
                </div>
            </div>
            @if($ad->safeTargetUrl())
                <a href="{{ $ad->safeTargetUrl() }}" target="_blank" rel="noopener noreferrer" class="hb-btn-primary text-xs shrink-0">
                    مشاهده ↗
                </a>
            @endif
        </div>
    @endif

    {{-- قالب‌های آماده ربات‌سازی --}}
    <section class="mb-12">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
            <div>
                <h2 class="text-xl font-bold flex items-center gap-2">
                    <x-hb-icon name="studio" class="w-5 h-5 text-emerald-500" />
                    <span>قالب‌های آماده ساخت ربات</span>
                </h2>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">قالب دلخواه را انتخاب کنید تا تمام دکمه‌ها، زیرمنوها و دستورات به‌صورت خودکار ساخته شوند.</p>
            </div>
            <a href="{{ route('studio.index') }}" class="text-xs font-semibold text-indigo-600 dark:text-emerald-400 hover:underline">باز کردن استودیو ←</a>
        </div>
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
            @foreach($templates as $slug => $tpl)
                <div class="hb-surface p-5 flex flex-col justify-between hover:border-indigo-400/60 dark:hover:border-emerald-400/40 transition group">
                    <div>
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <span class="text-xs font-bold px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 border border-indigo-200/60 dark:border-indigo-400/20">{{ $tpl['badge'] }}</span>
                            <span dir="ltr" class="font-mono text-xs text-slate-400">{{ $slug }}</span>
                        </div>
                        <h3 class="font-bold text-base mb-2 group-hover:text-indigo-600 dark:group-hover:text-emerald-300 transition">{{ $tpl['title'] }}</h3>
                        <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-4">{{ $tpl['description'] }}</p>
                        <ul class="space-y-1.5 text-xs text-slate-600 dark:text-slate-300 mb-5">
                            @foreach($tpl['features'] as $feat)
                                <li class="flex items-start gap-1.5">
                                    <span class="text-emerald-500 font-bold">✓</span>
                                    <span>{{ $feat }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                    <a href="{{ route('studio.index', ['template' => $slug]) }}"
                       class="block text-center py-2.5 rounded-xl bg-slate-900 hover:bg-indigo-600 dark:bg-white/[0.06] dark:hover:bg-emerald-600 border border-transparent dark:border-white/10 text-white text-xs font-semibold transition">
                        ساخت با این قالب
                    </a>
                </div>
            @endforeach
        </div>
    </section>

    {{-- فروشگاه ربات‌ها و محصولات --}}
    @if($featuredListings->isNotEmpty())
        <section class="mb-12">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-xl font-bold flex items-center gap-2">
                    <x-hb-icon name="store" class="w-5 h-5 text-indigo-500 dark:text-indigo-400" />
                    <span>فروشگاه ربات و پکیج‌ها</span>
                </h2>
                <a href="{{ route('marketplace.index') }}" class="text-xs font-semibold text-indigo-600 dark:text-indigo-400 hover:underline">مشاهده بازارچه ←</a>
            </div>
            <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
                @foreach($featuredListings as $item)
                    <div class="hb-surface p-5 flex flex-col justify-between hover:border-indigo-400/60 dark:hover:border-indigo-400/30 transition">
                        <div>
                            <div class="flex items-center justify-between text-xs mb-3">
                                <span class="px-2.5 py-1 rounded-lg bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300 font-semibold">
                                    {{ $item->listing_type === 'bot' ? 'ربات آماده' : 'بسته فایل' }}
                                </span>
                                <span class="font-bold text-indigo-600 dark:text-emerald-400">{{ $item->dealLabel() }}</span>
                            </div>
                            <h3 class="font-bold text-base mb-1.5">{{ $item->title }}</h3>
                            <p class="text-xs text-slate-500 dark:text-slate-400 line-clamp-2 mb-4 leading-relaxed">{{ $item->description }}</p>
                        </div>
                        <a href="{{ route('marketplace.index') }}" class="text-xs font-semibold text-indigo-600 dark:text-indigo-400 hover:underline">مشاهده و خرید ←</a>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    {{-- بخش آرشیو فایل‌های عمومی --}}
    @if($catalogEnabled && ($topBundles->isNotEmpty() || $latestBundles->isNotEmpty()))
        <section x-data="{ archiveTab: @js($latestBundles->isNotEmpty() ? 'latest' : 'top') }">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                <div class="flex items-center gap-3">
                    <h2 class="text-xl font-bold flex items-center gap-2">
                        <x-hb-icon name="files" class="w-5 h-5 text-sky-500" />
                        <span>آرشیو فایل‌ها و بسته‌های عمومی</span>
                    </h2>
                    @if($latestBundles->isNotEmpty() && $topBundles->isNotEmpty())
                        <div class="inline-flex rounded-xl p-0.5 bg-slate-100 dark:bg-white/[0.06] text-xs font-semibold">
                            <button type="button" @click="archiveTab = 'latest'" :class="archiveTab === 'latest' ? 'bg-white dark:bg-indigo-600 text-indigo-600 dark:text-white shadow-sm' : 'text-slate-500 dark:text-slate-300'" class="px-2.5 py-1 rounded-lg transition cursor-pointer">جدیدترین</button>
                            <button type="button" @click="archiveTab = 'top'" :class="archiveTab === 'top' ? 'bg-white dark:bg-indigo-600 text-indigo-600 dark:text-white shadow-sm' : 'text-slate-500 dark:text-slate-300'" class="px-2.5 py-1 rounded-lg transition cursor-pointer">محبوب‌ترین</button>
                        </div>
                    @endif
                </div>
                <a href="{{ route('files.index') }}" class="text-xs font-semibold text-indigo-600 dark:text-indigo-400 hover:underline">آرشیو کامل ←</a>
            </div>
            @if($latestBundles->isNotEmpty())
                <div x-show="archiveTab === 'latest'" class="grid sm:grid-cols-2 lg:grid-cols-4 gap-5">
                    @foreach($latestBundles as $bundle)
                        @include('web.partials.bundle-card', ['bundle' => $bundle])
                    @endforeach
                </div>
            @endif
            @if($topBundles->isNotEmpty())
                <div x-show="archiveTab === 'top'" x-cloak class="grid sm:grid-cols-2 lg:grid-cols-4 gap-5">
                    @foreach($topBundles as $bundle)
                        @include('web.partials.bundle-card', ['bundle' => $bundle])
                    @endforeach
                </div>
            @endif
        </section>
    @endif
@endsection
