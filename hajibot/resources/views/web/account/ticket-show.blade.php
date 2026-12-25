@extends('layouts.app')

@section('title', 'تیکت #' . $ticket->id)

@section('content')
    <div class="max-w-3xl mx-auto">
        <div class="mb-4 flex items-center justify-between">
            <a href="{{ route('account.tickets.index') }}" class="text-sm text-indigo-600 dark:text-emerald-400 hover:underline">→ بازگشت به لیست تیکت‌ها</a>
            <span class="text-xs px-3 py-1 rounded-lg bg-slate-200 dark:bg-white/[0.08] font-medium">{{ $ticket->statusLabel() }}</span>
        </div>

        <div class="hb-surface p-6 mb-6">
            <h1 class="text-lg font-bold mb-6">#{{ $ticket->id }} — {{ $ticket->subject ?: 'پشتیبانی' }}</h1>

            <div class="space-y-4">
                @foreach($ticket->messages as $msg)
                    <div class="rounded-xl p-4 {{ $msg->sender_role === 'admin' ? 'bg-indigo-50 dark:bg-indigo-500/10 border border-indigo-200 dark:border-indigo-400/20' : 'hb-subsurface' }}">
                        <div class="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400 mb-1.5">
                            <span class="font-semibold">{{ $msg->sender_role === 'admin' ? 'پشتیبانی' : ($msg->sender?->name ?? 'شما') }}</span>
                            <span dir="ltr">{{ $msg->created_at?->format('Y/m/d H:i') }}</span>
                        </div>
                        <div class="text-sm leading-relaxed">{!! nl2br(e($msg->body)) !!}</div>
                    </div>
                @endforeach
            </div>
        </div>

        <form method="POST" action="{{ route('account.tickets.reply', $ticket) }}" class="hb-surface p-6 space-y-4">
            @csrf
            <label class="block text-sm font-semibold">ارسال پاسخ جدید</label>
            <textarea name="body" rows="3" required class="hb-input text-sm"></textarea>
            <button type="submit" class="hb-btn-primary px-5 py-2.5 text-sm cursor-pointer">ارسال</button>
        </form>
    </div>
@endsection
