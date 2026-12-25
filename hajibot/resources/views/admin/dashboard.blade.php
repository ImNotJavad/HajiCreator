@extends('layouts.admin')

@section('title', 'داشبورد مدیریت')
@section('header', 'داشبورد و وضعیت سیستم')

@section('content')
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
        <div class="hb-surface p-5">
            <div class="text-xs text-slate-500 dark:text-slate-400">کل کاربران</div>
            <div class="text-2xl font-extrabold mt-1">{{ number_format($summary['users_total']) }}</div>
            <div class="text-xs text-emerald-600 dark:text-emerald-400 mt-1">امروز: +{{ number_format($summary['today_users']) }}</div>
        </div>
        <div class="hb-surface p-5">
            <div class="text-xs text-slate-500 dark:text-slate-400">بسته‌ها / فایل‌ها</div>
            <div class="text-2xl font-extrabold mt-1">{{ number_format($summary['bundles_total']) }}</div>
            <div class="text-xs text-slate-400 mt-1">مجموع فایل‌ها: {{ number_format($summary['items_total']) }}</div>
        </div>
        <div class="hb-surface p-5">
            <div class="text-xs text-slate-500 dark:text-slate-400">دانلود کل / یکتا</div>
            <div class="text-2xl font-extrabold mt-1">{{ number_format($summary['downloads_total']) }}</div>
            <div class="text-xs text-indigo-600 dark:text-indigo-400 mt-1">یکتا: {{ number_format($summary['unique_downloads']) }}</div>
        </div>
        <div class="hb-surface p-5">
            <div class="text-xs text-slate-500 dark:text-slate-400">تیکت‌های باز</div>
            <div class="text-2xl font-extrabold mt-1">{{ number_format($summary['tickets_open']) }}</div>
            <div class="text-xs mt-1 {{ $botStatus === 'on' ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">
                وضعیت ربات: {{ $botStatus === 'on' ? 'روشن و فعال' : 'خاموش' }}
            </div>
        </div>
    </div>

    <div class="grid lg:grid-cols-3 gap-6 mb-6">
        <div class="lg:col-span-2 hb-surface p-6">
            <div class="flex items-center justify-between mb-4">
                <h2 class="font-bold">روند ۱۴ روز اخیر (کاربران جدید)</h2>
                <span class="text-xs text-slate-400">۷ روز اخیر: {{ number_format($summary['week_new_users']) }} کاربر جدید</span>
            </div>
            @if($chartRows->isEmpty())
                <div class="py-12 text-center text-xs text-slate-400">هنوز آمار روزانه‌ای ثبت نشده است (ثبت خودکار توسط موتور Rust <code dir="ltr" class="font-mono">haji-engine run-daily-stats</code> یا دکمه بروزرسانی در تنظیمات).</div>
            @else
                @php
                    $maxNew = max(1, (int) $chartRows->max('new_users'));
                @endphp
                <div class="h-44 flex items-end gap-2 pt-4 pb-5">
                    @foreach($chartRows as $row)
                        @php
                            $pct = max(6, (int) round(($row->new_users / $maxNew) * 100));
                        @endphp
                        <div class="flex-1 h-full flex flex-col justify-end items-center gap-1.5 group">
                            <div class="text-xs text-slate-500 dark:text-slate-300 opacity-0 group-hover:opacity-100 transition">{{ $row->new_users }}</div>
                            <div class="w-full flex-1 flex items-end">
                                <div class="w-full rounded-t-lg bg-indigo-500/85 hover:bg-emerald-400 transition-all" style="height: {{ $pct }}%"></div>
                            </div>
                            <div class="text-xs text-slate-400 rotate-45 origin-top-left whitespace-nowrap">{{ substr($row->date_jalali, 5) }}</div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="hb-surface p-6 space-y-4">
            <h2 class="font-bold">سلامت موتور Rust و وب‌هوک</h2>
            <div class="text-xs space-y-2.5">
                <div class="flex justify-between py-2 border-b border-slate-100 dark:border-white/[0.06]">
                    <span class="text-slate-500 dark:text-slate-400">موتور Rust (HajiEngine)</span>
                    @if(!empty($rustEngine['ok']))
                        <span class="text-emerald-600 dark:text-emerald-400 font-semibold">متصل • {{ number_format((int) ($rustEngine['webhooks_handled'] ?? 0)) }} وب‌هوک</span>
                    @else
                        <span class="text-amber-600 dark:text-amber-400">آفلاین / در انتظار سرویس</span>
                    @endif
                </div>
                <div class="flex justify-between py-2 border-b border-slate-100 dark:border-white/[0.06]">
                    <span class="text-slate-500 dark:text-slate-400">صف و کش وب</span>
                    <span dir="ltr" class="font-mono">{{ config('queue.default') }} / {{ config('cache.default') }}</span>
                </div>
                <div class="flex justify-between py-2 border-b border-slate-100 dark:border-white/[0.06]">
                    <span class="text-slate-500 dark:text-slate-400">آخرین کرون پاکسازی</span>
                    <span>{{ $lastCronCleaner > 0 ? \Illuminate\Support\Carbon::createFromTimestamp($lastCronCleaner)->diffForHumans() : 'ثبت نشده' }}</span>
                </div>
                <div class="flex justify-between py-2 border-b border-slate-100 dark:border-white/[0.06]">
                    <span class="text-slate-500 dark:text-slate-400">آپدیت‌های معوق وب‌هوک</span>
                    <span>{{ $webhookInfo['pending_update_count'] ?? '—' }}</span>
                </div>
                <div class="flex justify-between py-2">
                    <span class="text-slate-500 dark:text-slate-400">آخرین خطای وب‌هوک</span>
                    <span class="text-rose-600 dark:text-rose-400 truncate max-w-[160px]">{{ $webhookInfo['last_error_message'] ?? 'بدون خطا' }}</span>
                </div>
            </div>
            <div class="pt-2 flex flex-wrap gap-2">
                @can('permission', 'upload')
                    <a href="{{ route('admin.bundles.create') }}" class="hb-btn-primary px-3 py-2 text-xs">آپلود وب</a>
                @endcan
                @can('permission', 'settings')
                    <a href="{{ route('admin.builder.index') }}" class="hb-btn-emerald px-3 py-2 text-xs">سازنده ربات</a>
                    <a href="{{ route('admin.simulator.index') }}" class="inline-flex items-center gap-1 px-3 py-2 rounded-xl bg-sky-600 hover:bg-sky-500 text-white text-xs font-semibold transition">تست لایو</a>
                    <a href="{{ route('admin.settings.index') }}" class="hb-btn-ghost px-3 py-2 text-xs">تنظیم وب‌هوک</a>
                @endcan
            </div>
        </div>
    </div>

    <div class="grid lg:grid-cols-2 gap-6">
        <div class="hb-surface p-6">
            <h2 class="font-bold mb-4">تیکت‌های باز اخیر</h2>
            @forelse($recentTickets as $t)
                @can('permission', 'tickets')
                    <a href="{{ route('admin.tickets.show', $t) }}" class="flex items-center justify-between py-2.5 border-b border-slate-100 dark:border-white/[0.06] last:border-0 text-sm hover:text-indigo-500 dark:hover:text-emerald-400 transition">
                        <span>#{{ $t->id }} — {{ $t->user?->name ?? 'کاربر' }} ({{ $t->subject ?: 'پشتیبانی' }})</span>
                        <span class="text-xs text-slate-400">{{ $t->created_at?->diffForHumans() }}</span>
                    </a>
                @else
                    <div class="flex items-center justify-between py-2.5 border-b border-slate-100 dark:border-white/[0.06] last:border-0 text-sm">
                        <span>#{{ $t->id }} — {{ $t->user?->name ?? 'کاربر' }} ({{ $t->subject ?: 'پشتیبانی' }})</span>
                        <span class="text-xs text-slate-400">{{ $t->created_at?->diffForHumans() }}</span>
                    </div>
                @endcan
            @empty
                <p class="text-xs text-slate-400">تیکت بازی وجود ندارد.</p>
            @endforelse
        </div>

        <div class="hb-surface p-6">
            <h2 class="font-bold mb-4">محبوب‌ترین بسته‌ها</h2>
            @forelse($topBundles as $b)
                <div class="flex items-center justify-between py-2.5 border-b border-slate-100 dark:border-white/[0.06] last:border-0 text-sm">
                    @can('permission', 'media')
                        <a href="{{ route('admin.bundles.edit', $b) }}" class="font-medium hover:text-indigo-500 dark:hover:text-emerald-400 transition">
                            <span dir="ltr" class="font-mono text-xs text-slate-400">#{{ $b->code }}</span> {{ $b->displayTitle() }}
                        </a>
                    @else
                        <span class="font-medium">
                            <span dir="ltr" class="font-mono text-xs text-slate-400">#{{ $b->code }}</span> {{ $b->displayTitle() }}
                        </span>
                    @endcan
                    <span class="text-xs px-2.5 py-0.5 rounded-md bg-slate-100 dark:bg-white/[0.06]">{{ number_format($b->downloads_count) }} دانلود</span>
                </div>
            @empty
                <p class="text-xs text-slate-400">رسانه‌ای ثبت نشده است.</p>
            @endforelse
        </div>
    </div>
@endsection
