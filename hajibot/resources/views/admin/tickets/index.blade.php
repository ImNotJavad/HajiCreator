@extends('layouts.admin')

@section('title', 'تیکت‌های پشتیبانی')
@section('header', 'مدیریت تیکت‌های پشتیبانی (وب و تلگرام)')

@section('content')
    <div class="flex flex-wrap gap-2 mb-5 text-xs font-semibold">
        @foreach(['open' => 'باز', 'answered' => 'پاسخ‌داده‌شده', 'closed' => 'بسته', 'all' => 'همه'] as $key => $label)
            <a href="{{ route('admin.tickets.index', ['status' => $key]) }}"
               class="px-3.5 py-2 rounded-xl border transition {{ $status === $key ? 'bg-indigo-600 text-white border-indigo-600 shadow-md shadow-indigo-600/20' : 'bg-white dark:bg-white/[0.04] border-slate-200 dark:border-white/10 text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-white/[0.08]' }}">
                {{ $label }}
            </a>
        @endforeach
    </div>

    <div class="hb-table-wrap">
        <table class="w-full text-sm text-right">
            <thead class="hb-thead">
                <tr>
                    <th class="p-3.5">#</th>
                    <th class="p-3.5">کاربر</th>
                    <th class="p-3.5">موضوع</th>
                    <th class="p-3.5">کانال</th>
                    <th class="p-3.5">وضعیت</th>
                    <th class="p-3.5">تاریخ</th>
                </tr>
            </thead>
            <tbody class="hb-tbody">
                @forelse($tickets as $t)
                    <tr class="hover:bg-slate-50/70 dark:hover:bg-white/[0.02] transition">
                        <td dir="ltr" class="p-3.5 font-mono text-xs text-right">#{{ $t->id }}</td>
                        <td class="p-3.5">{{ $t->user?->name ?? 'کاربر' }} <span dir="ltr" class="text-xs text-slate-400 font-mono">{{ $t->user?->telegram_id }}</span></td>
                        <td class="p-3.5"><a href="{{ route('admin.tickets.show', $t) }}" class="text-indigo-600 dark:text-emerald-400 font-semibold hover:underline">{{ $t->subject ?: 'پشتیبانی' }}</a></td>
                        <td class="p-3.5 text-xs">{{ $t->channel === 'telegram' ? 'تلگرام' : 'سایت' }}</td>
                        <td class="p-3.5 text-xs">{{ $t->statusLabel() }}</td>
                        <td dir="ltr" class="p-3.5 text-xs text-slate-400 text-right">{{ $t->created_at?->format('Y/m/d H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="p-8 text-center text-xs text-slate-400">تیکتی یافت نشد.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $tickets->links() }}</div>
@endsection
