@extends('layouts.app')

@section('title', 'تیکت‌های پشتیبانی — ' . config('hajibot.site.name'))

@section('content')
    <div class="grid lg:grid-cols-3 gap-6">
        <div class="hb-surface p-6">
            <h2 class="font-bold text-lg mb-4">ارسال تیکت جدید</h2>
            <form method="POST" action="{{ route('account.tickets.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-medium mb-1">موضوع</label>
                    <input type="text" name="subject" required class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium mb-1">متن پیام</label>
                    <textarea name="body" rows="4" required class="hb-input text-sm"></textarea>
                </div>
                <button type="submit" class="hb-btn-primary w-full py-2.5 text-sm cursor-pointer">
                    ارسال تیکت
                </button>
            </form>
        </div>

        <div class="lg:col-span-2 hb-surface p-6">
            <h1 class="font-bold text-lg mb-4">تیکت‌های من</h1>
            <div class="divide-y divide-slate-100 dark:divide-white/[0.06]">
                @forelse($tickets as $t)
                    <a href="{{ route('account.tickets.show', $t) }}" class="py-3.5 flex items-center justify-between hover:text-indigo-500 dark:hover:text-emerald-400 transition">
                        <div>
                            <div class="font-medium text-sm">#{{ $t->id }} — {{ $t->subject ?: 'پشتیبانی' }}</div>
                            <div class="text-xs text-slate-400 mt-0.5">{{ $t->created_at?->format('Y/m/d H:i') }} • {{ $t->channel === 'telegram' ? 'تلگرام' : 'سایت' }}</div>
                        </div>
                        <span class="text-xs px-2.5 py-1 rounded-lg bg-slate-100 dark:bg-white/[0.06]">{{ $t->statusLabel() }}</span>
                    </a>
                @empty
                    <p class="text-sm text-slate-400 py-6 text-center">تیکتی وجود ندارد.</p>
                @endforelse
            </div>
            <div class="mt-4">{{ $tickets->links() }}</div>
        </div>
    </div>
@endsection
