@extends('layouts.admin')

@section('title', 'تیکت #' . $ticket->id)
@section('header', 'تیکت #' . $ticket->id . ' — ' . ($ticket->subject ?: 'پشتیبانی'))

@section('content')
    <div class="max-w-3xl space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="text-xs text-slate-500 dark:text-slate-400">
                کاربر: <strong class="text-slate-800 dark:text-slate-200">{{ $ticket->user?->name }}</strong>
                @if($ticket->user?->telegram_id)
                    (تلگرام: <span dir="ltr" class="font-mono">{{ $ticket->user->telegram_id }}</span>)
                @endif
                • وضعیت: <strong class="text-slate-800 dark:text-slate-200">{{ $ticket->statusLabel() }}</strong>
            </div>
            <div class="flex gap-2">
                @if($ticket->status !== 'closed')
                    <form method="POST" action="{{ route('admin.tickets.close', $ticket) }}">@csrf
                        <button type="submit" class="hb-btn-ghost px-3.5 py-1.5 text-xs cursor-pointer">بستن تیکت</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.tickets.reopen', $ticket) }}">@csrf
                        <button type="submit" class="px-3.5 py-1.5 rounded-xl bg-amber-600 hover:bg-amber-500 text-white text-xs cursor-pointer">بازگشایی</button>
                    </form>
                @endif
            </div>
        </div>

        <div class="hb-surface p-6 space-y-4">
            @foreach($ticket->messages as $msg)
                <div class="rounded-xl p-4 {{ $msg->sender_role === 'admin' ? 'bg-indigo-50 dark:bg-indigo-500/10 border border-indigo-200 dark:border-indigo-400/20' : 'hb-subsurface' }}">
                    <div class="flex justify-between text-xs text-slate-500 dark:text-slate-400 mb-1">
                        <span class="font-semibold">{{ $msg->sender_role === 'admin' ? ($msg->sender?->name ?? 'ادمین') : ($ticket->user?->name ?? 'کاربر') }}</span>
                        <span dir="ltr">{{ $msg->created_at?->format('Y/m/d H:i') }}</span>
                    </div>
                    <div class="text-sm leading-relaxed">{!! nl2br(e($msg->body)) !!}</div>
                </div>
            @endforeach
        </div>

        <form method="POST" action="{{ route('admin.tickets.reply', $ticket) }}" class="hb-surface p-6 space-y-4">
            @csrf
            <label class="block text-sm font-semibold">پاسخ ادمین (هم در سایت ثبت می‌شود و هم به تلگرام کاربر ارسال می‌شود)</label>
            <textarea name="body" rows="4" required class="hb-input text-sm"></textarea>
            <button type="submit" class="hb-btn-primary px-6 py-2.5 text-sm cursor-pointer">ارسال پاسخ</button>
        </form>
    </div>
@endsection
