@extends('layouts.app')

@section('title', 'فروشگاه ربات و بسته‌ها — ' . config('hajibot.site.name'))

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-6">
        <div>
            <h1 class="text-2xl font-extrabold flex items-center gap-2.5">
                <span class="inline-flex items-center justify-center w-9 h-9 rounded-xl bg-indigo-500/15 text-indigo-500 dark:text-indigo-400 border border-indigo-500/20">
                    <x-hb-icon name="store" class="w-5 h-5" />
                </span>
                <span>فروشگاه ربات و محصولات</span>
            </h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1.5">ربات‌های آماده ساخته‌شده توسط کاربران را با سکه {{ config('hajibot.site.name') }} خریداری کنید؛ مالکیت ربات بلافاصله به حساب شما منتقل می‌شود.</p>
        </div>
        @auth
            <a href="{{ route('coins.index') }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl bg-amber-50 dark:bg-amber-500/10 text-amber-800 dark:text-amber-300 border border-amber-200 dark:border-amber-400/25 text-xs font-bold shrink-0">
                <x-hb-icon name="coins" class="w-4 h-4" />
                <span>موجودی شما: {{ number_format(auth()->user()->coins) }} سکه</span>
            </a>
        @endauth
    </div>

    <form method="GET" action="{{ route('marketplace.index') }}" class="mb-8 hb-surface p-4 grid sm:grid-cols-5 gap-3 text-sm">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="جستجو در فروشگاه..."
               class="hb-input sm:col-span-2 py-2">
        <select name="type" class="hb-input py-2">
            <option value="">همه نوع‌ها</option>
            <option value="bot" @selected(request('type') === 'bot')>ربات آماده</option>
            <option value="bundle" @selected(request('type') === 'bundle')>بسته فایل</option>
        </select>
        <select name="deal" class="hb-input py-2">
            <option value="">همه شیوه‌های معامله</option>
            <option value="coins" @selected(request('deal') === 'coins')>فروش سکه‌ای</option>
            <option value="free" @selected(request('deal') === 'free')>رایگان</option>
            <option value="negotiable" @selected(request('deal') === 'negotiable')>توافقی</option>
            <option value="barter" @selected(request('deal') === 'barter')>فقط معاوضه</option>
        </select>
        <button type="submit" class="hb-btn-primary py-2">فیلتر</button>
    </form>

    @if($listings->isEmpty())
        <div class="hb-surface p-10 text-center text-sm text-slate-500 dark:text-slate-400">
            هنوز آگهی فعالی در فروشگاه ثبت نشده است. می‌توانید ربات خودتان را از استودیو برای فروش بگذارید!
        </div>
    @else
        <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-5">
            @foreach($listings as $item)
                <div class="hb-surface p-6 flex flex-col justify-between hover:border-indigo-400/50 dark:hover:border-emerald-400/35 transition">
                    <div>
                        <div class="flex items-center justify-between text-xs mb-3">
                            <span class="px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 font-semibold">
                                {{ $item->listing_type === 'bot' ? 'ربات آماده' : 'محصول فایل' }}
                            </span>
                            <span class="font-bold text-amber-600 dark:text-amber-300">{{ $item->dealLabel() }}</span>
                        </div>
                        <h2 class="font-bold text-lg mb-2">{{ $item->title }}</h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400 leading-relaxed mb-4">{{ $item->description }}</p>
                        <div class="text-xs text-slate-400 mb-4">
                            فروشنده: {{ $item->seller?->name ?? 'کاربر' }}
                            @if($item->seller?->telegram_username)
                                (<span dir="ltr" class="font-mono">{{ '@'.$item->seller->telegram_username }}</span>)
                            @endif
                        </div>
                    </div>

                    @if(auth()->check() && (int) auth()->id() === (int) $item->seller_id)
                        <div class="w-full py-2.5 px-3 rounded-xl bg-slate-100 dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 text-slate-600 dark:text-slate-300 text-xs font-semibold text-center">
                            آگهی ثبت‌شده توسط شما
                        </div>
                    @elseif(in_array($item->deal_type, ['negotiable', 'barter'], true))
                        <div class="space-y-2">
                            <div class="w-full py-2 px-3 rounded-xl bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-400/25 text-amber-800 dark:text-amber-300 text-xs font-semibold text-center">
                                {{ $item->deal_type === 'barter' ? 'معاوضه با ربات دیگر — هماهنگی با فروشنده' : 'فروش توافقی — هماهنگی با فروشنده' }}
                            </div>
                            @if($item->seller?->telegram_username)
                                <a href="https://t.me/{{ ltrim($item->seller->telegram_username, '@') }}" target="_blank" rel="noopener noreferrer"
                                   class="hb-btn-primary block text-center w-full py-2 text-xs">
                                    پیام به فروشنده در تلگرام ↗
                                </a>
                            @endif
                        </div>
                    @elseif(auth()->check())
                        <form method="POST" action="{{ route('marketplace.buy', $item) }}" onsubmit="return confirm('این مورد دریافت/خریداری شود؟')">
                            @csrf
                            <button type="submit" class="hb-btn-emerald w-full py-2.5 text-xs">
                                {{ $item->deal_type === 'free' ? 'دریافت رایگان و انتقال آنی' : 'خرید آنی با '.number_format($item->price_coins).' سکه' }}
                            </button>
                        </form>
                    @else
                        <a href="{{ route('login') }}" class="hb-btn-ghost block text-center w-full py-2.5 text-xs">
                            برای خرید وارد شوید
                        </a>
                    @endif
                </div>
            @endforeach
        </div>
        <div class="mt-8">{{ $listings->links() }}</div>
    @endif
@endsection
