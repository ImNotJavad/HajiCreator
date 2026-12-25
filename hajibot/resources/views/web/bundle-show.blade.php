@extends('layouts.app')

@section('title', $bundle->displayTitle() . ' — ' . config('hajibot.site.name'))

@section('content')
    <div class="mb-5 text-xs text-slate-500 dark:text-slate-400 flex items-center gap-2">
        <a href="{{ route('home') }}" class="hover:text-indigo-500 dark:hover:text-emerald-400">خانه</a>
        <span>/</span>
        <a href="{{ route('files.index') }}" class="hover:text-indigo-500 dark:hover:text-emerald-400">فایل‌ها</a>
        <span>/</span>
        <span dir="ltr" class="font-mono text-slate-700 dark:text-slate-200">{{ $bundle->code }}</span>
    </div>

    @if($frontAd)
        <div class="mb-6 hb-surface p-4 flex items-center justify-between gap-4 border-indigo-200 dark:border-indigo-500/25">
            <div class="text-sm text-slate-700 dark:text-slate-200">{!! nl2br(e($frontAd->text ?? $frontAd->title ?? '')) !!}</div>
            @if($frontAd->safeTargetUrl())
                <a href="{{ $frontAd->safeTargetUrl() }}" target="_blank" rel="noopener noreferrer" class="hb-btn-primary text-xs px-3 py-1.5 shrink-0">مشاهده ↗</a>
            @endif
        </div>
    @endif

    <div class="grid lg:grid-cols-3 gap-6 items-start">
        <div class="lg:col-span-2 space-y-6">
            <div class="hb-surface p-6">
                <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
                    <div class="flex items-center gap-2">
                        <span dir="ltr" class="font-mono text-xs px-3 py-1 rounded-lg bg-slate-100 dark:bg-white/[0.06]">#{{ $bundle->code }}</span>
                        @if($bundle->category)
                            <span class="text-xs px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300">{{ $bundle->category->name }}</span>
                        @endif
                    </div>

                    <div class="flex items-center gap-2">
                        <button type="button" data-copy="{{ $pageUrl }}" class="hb-btn-ghost text-xs px-3 py-1.5 cursor-pointer">
                            کپی لینک
                        </button>
                        @auth
                            <form method="POST" action="{{ route('files.bookmark', $bundle->code) }}">
                                @csrf
                                <button type="submit" class="hb-btn-ghost text-xs px-3 py-1.5 cursor-pointer">
                                    <x-hb-icon :name="$bookmarked ? 'star' : 'star-outline'" class="w-3.5 h-3.5 {{ $bookmarked ? 'text-amber-400' : '' }}" />
                                    <span>{{ $bookmarked ? 'نشان‌شده' : 'نشان‌کردن' }}</span>
                                </button>
                            </form>
                        @endauth
                    </div>
                </div>

                <h1 class="text-2xl font-extrabold mb-4">{{ $bundle->displayTitle() }}</h1>

                @if($bundle->caption)
                    <div class="hb-subsurface p-4 text-sm leading-relaxed text-slate-700 dark:text-slate-300 mb-5">
                        {!! nl2br(e($bundle->caption)) !!}
                    </div>
                @endif

                <div class="flex flex-wrap items-center gap-5 text-xs text-slate-500 dark:text-slate-400">
                    <span>دانلودها: <strong class="text-slate-800 dark:text-slate-200">{{ number_format($bundle->downloads_count) }}</strong></span>
                    @if($bundle->remainingDownloads() !== null)
                        <span>مانده: <strong class="text-slate-800 dark:text-slate-200">{{ $bundle->remainingDownloads() }}</strong></span>
                    @endif
                    @if($bundle->uploaded_jalali)
                        <span>تاریخ: {{ $bundle->uploaded_jalali }}</span>
                    @endif
                </div>

                @if($likesEnabled)
                    <div class="mt-5 pt-5 border-t border-slate-100 dark:border-white/[0.06] flex items-center gap-3">
                        @auth
                            <form method="POST" action="{{ route('files.react', $bundle->code) }}" class="inline">
                                @csrf
                                <input type="hidden" name="is_like" value="1">
                                <button type="submit" aria-label="پسندیدن" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-sm border cursor-pointer transition {{ $userReaction && $userReaction->is_like ? 'bg-emerald-50 border-emerald-400 text-emerald-700 dark:bg-emerald-500/15 dark:border-emerald-400/40 dark:text-emerald-300' : 'border-slate-200 dark:border-white/10 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-white/[0.05]' }}">
                                    <x-hb-icon name="thumb-up" class="w-4 h-4" />
                                    <span>{{ $bundle->likes_count }}</span>
                                </button>
                            </form>
                            <form method="POST" action="{{ route('files.react', $bundle->code) }}" class="inline">
                                @csrf
                                <input type="hidden" name="is_like" value="0">
                                <button type="submit" aria-label="نپسندیدن" class="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-lg text-sm border cursor-pointer transition {{ $userReaction && !$userReaction->is_like ? 'bg-rose-50 border-rose-400 text-rose-700 dark:bg-rose-500/15 dark:border-rose-400/40 dark:text-rose-300' : 'border-slate-200 dark:border-white/10 text-slate-600 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-white/[0.05]' }}">
                                    <x-hb-icon name="thumb-down" class="w-4 h-4" />
                                    <span>{{ $bundle->dislikes_count }}</span>
                                </button>
                            </form>
                        @else
                            <span class="inline-flex items-center gap-3 text-xs text-slate-500 dark:text-slate-400">
                                <span class="inline-flex items-center gap-1"><x-hb-icon name="thumb-up" class="w-3.5 h-3.5 text-emerald-500" /> {{ $bundle->likes_count }}</span>
                                <span class="inline-flex items-center gap-1"><x-hb-icon name="thumb-down" class="w-3.5 h-3.5 text-rose-400" /> {{ $bundle->dislikes_count }}</span>
                                <span>(برای ثبت رای وارد شوید)</span>
                            </span>
                        @endauth
                    </div>
                @endif
            </div>

            @if(! $unlocked)
                <div class="rounded-2xl border border-amber-300 dark:border-amber-400/30 bg-amber-50 dark:bg-amber-500/10 p-6">
                    <h2 class="font-bold text-amber-900 dark:text-amber-200 mb-2">این بسته دارای رمز عبور است</h2>
                    <p class="text-sm text-amber-800 dark:text-amber-300 mb-4">برای مشاهده فایل‌ها و دریافت لینک دانلود، رمز عبور را وارد کنید.</p>
                    <form method="POST" action="{{ route('files.unlock', $bundle->code) }}" class="flex flex-col sm:flex-row gap-3">
                        @csrf
                        <input type="password" name="password" required placeholder="رمز عبور فایل..." class="hb-input flex-1 text-sm">
                        <button type="submit" class="px-5 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-semibold text-sm cursor-pointer">
                            باز کردن قفل
                        </button>
                    </form>
                </div>
            @elseif($bundle->isLimitReached())
                <div class="rounded-2xl border border-rose-200 bg-rose-50 dark:border-rose-500/25 dark:bg-rose-500/10 p-6 text-rose-800 dark:text-rose-200 text-sm font-medium">
                    محدودیت تعداد دانلود این بسته به پایان رسیده است.
                </div>
            @else
                <div class="hb-surface p-6">
                    <h2 class="font-bold text-lg mb-4">فایل‌های داخل بسته ({{ $bundle->items->count() }})</h2>
                    <div class="divide-y divide-slate-100 dark:divide-white/[0.06]">
                        @foreach($bundle->items as $idx => $item)
                            <div class="py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div>
                                    <div class="font-medium text-sm">
                                        {{ $idx + 1 }}. {{ $item->original_name ?: ($item->typeFa() . ' #' . ($idx + 1)) }}
                                    </div>
                                    <div class="text-xs text-slate-400 mt-0.5">
                                        {{ $item->typeFa() }} • {{ $item->humanSize() }}
                                    </div>
                                </div>
                                @if(isset($signedUrls[$item->id]))
                                    <a href="{{ $signedUrls[$item->id] }}" class="hb-btn-emerald text-xs px-4 py-2">
                                        دانلود مستقیم
                                    </a>
                                @else
                                    <span class="text-xs text-slate-400">دریافت از طریق ربات تلگرام</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        <div class="space-y-6">
            <div class="hb-surface p-6 text-center">
                <a href="{{ $telegramUrl }}" target="_blank" rel="noopener noreferrer"
                   class="w-full inline-flex items-center justify-center gap-2 px-5 py-3.5 rounded-xl bg-sky-500 hover:bg-sky-400 text-white font-bold text-sm shadow-lg shadow-sky-500/20 mb-5 transition">
                    <x-hb-icon name="send" class="w-4 h-4" />
                    <span>دریافت سریع در تلگرام</span>
                </a>

                <div class="text-xs text-slate-500 dark:text-slate-400 mb-3">اسکن QR Code برای بازکردن در موبایل:</div>
                <div class="mx-auto w-44 h-44 p-3 rounded-2xl bg-white border border-slate-200 dark:border-white/10">
                    <img src="{{ $qrDataUri }}" alt="کد QR دریافت بسته از تلگرام" class="w-full h-full object-contain">
                </div>
            </div>

            @if($backAd)
                <div class="hb-surface p-5">
                    @if($backAd->image_path)
                        <img src="{{ asset('storage/' . $backAd->image_path) }}" alt="{{ $backAd->title ?? 'تبلیغ' }}" class="w-full rounded-xl mb-3">
                    @endif
                    @if($backAd->title)
                        <div class="font-bold text-sm mb-1">{{ $backAd->title }}</div>
                    @endif
                    @if($backAd->text)
                        <div class="text-xs text-slate-600 dark:text-slate-300 leading-relaxed">{!! nl2br(e($backAd->text)) !!}</div>
                    @endif
                    @if($backAd->safeTargetUrl())
                        <a href="{{ $backAd->safeTargetUrl() }}" target="_blank" rel="noopener noreferrer" class="mt-3 inline-block text-xs text-indigo-600 dark:text-emerald-400 font-semibold">اطلاعات بیشتر ↗</a>
                    @endif
                </div>
            @endif
        </div>
    </div>
@endsection
