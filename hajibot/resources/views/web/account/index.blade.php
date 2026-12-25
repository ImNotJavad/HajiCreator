@extends('layouts.app')

@section('title', 'حساب کاربری — ' . config('hajibot.site.name'))

@section('content')
    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 mb-8">
        <div>
            <h1 class="text-2xl font-extrabold">سلام {{ $user->name }}</h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                @if($user->telegram_id)
                    آیدی تلگرام: <span dir="ltr" class="font-mono">{{ $user->telegram_id }}</span>
                @endif
                @if($user->email)
                    • <span dir="ltr" class="font-mono">{{ $user->email }}</span>
                @endif
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('studio.index') }}" class="hb-btn-emerald text-xs px-4 py-2.5">
                <x-hb-icon name="studio" class="w-4 h-4" />
                <span>استودیو ساخت ربات</span>
            </a>
            <a href="{{ route('coins.index') }}" class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl bg-amber-500 hover:bg-amber-400 text-slate-950 text-xs font-bold shadow-sm transition">
                <x-hb-icon name="coins" class="w-4 h-4" />
                <span>سکه و گردونه ({{ number_format($user->coins) }})</span>
            </a>
            <a href="{{ route('account.tickets.index') }}" class="hb-btn-primary text-xs px-4 py-2.5">
                تیکت‌های پشتیبانی
            </a>
        </div>
    </div>

    <div class="grid lg:grid-cols-3 gap-6">
        <div class="hb-surface p-5">
            <h2 class="font-bold mb-4">آخرین دانلودها</h2>
            @forelse($downloads as $dl)
                @if($dl->bundle)
                    <a href="{{ route('files.show', $dl->bundle->code) }}" class="block py-2.5 border-b border-slate-100 dark:border-white/[0.06] last:border-0 text-sm hover:text-indigo-500 dark:hover:text-emerald-400 transition">
                        <div class="font-medium">{{ $dl->bundle->displayTitle() }}</div>
                        <div class="text-xs text-slate-400">#{{ $dl->bundle->code }} • {{ $dl->source === 'web' ? 'وب' : 'تلگرام' }}</div>
                    </a>
                @endif
            @empty
                <p class="text-xs text-slate-400">هنوز دانلودی ثبت نشده است.</p>
            @endforelse
        </div>

        <div class="hb-surface p-5">
            <h2 class="font-bold mb-4">فایل‌های نشان‌شده</h2>
            @forelse($bookmarks as $bm)
                @if($bm->bundle)
                    <a href="{{ route('files.show', $bm->bundle->code) }}" class="block py-2.5 border-b border-slate-100 dark:border-white/[0.06] last:border-0 text-sm hover:text-indigo-500 dark:hover:text-emerald-400 transition">
                        <div class="font-medium">{{ $bm->bundle->displayTitle() }}</div>
                        <div class="text-xs text-slate-400">#{{ $bm->bundle->code }}</div>
                    </a>
                @endif
            @empty
                <p class="text-xs text-slate-400">فایلی نشان نکرده‌اید.</p>
            @endforelse
        </div>

        <div class="hb-surface p-5">
            <div class="flex items-center justify-between mb-4">
                <h2 class="font-bold">آخرین تیکت‌ها</h2>
                <a href="{{ route('account.tickets.index') }}" class="text-xs text-indigo-600 dark:text-emerald-400 font-semibold">همه ←</a>
            </div>
            @forelse($tickets as $t)
                <a href="{{ route('account.tickets.show', $t) }}" class="block py-2.5 border-b border-slate-100 dark:border-white/[0.06] last:border-0 text-sm hover:text-indigo-500 dark:hover:text-emerald-400 transition">
                    <div class="flex items-center justify-between">
                        <span class="font-medium">#{{ $t->id }} — {{ $t->subject ?: 'پشتیبانی' }}</span>
                        <span class="text-xs px-2 py-0.5 rounded bg-slate-100 dark:bg-white/[0.06]">{{ $t->statusLabel() }}</span>
                    </div>
                </a>
            @empty
                <p class="text-xs text-slate-400">تیکتی ثبت نکرده‌اید.</p>
            @endforelse
        </div>
    </div>
@endsection
