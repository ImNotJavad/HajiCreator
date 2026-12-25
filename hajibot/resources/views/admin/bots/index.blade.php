@extends('layouts.admin')

@section('title', 'ربات‌های ساخته‌شده')
@section('header', 'مدیریت تمام ربات‌های ساخته‌شده روی پلتفرم')

@section('content')
    <form method="GET" action="{{ route('admin.bots.index') }}" class="mb-5 flex flex-wrap gap-2">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="نام یا یوزرنیم ربات..."
               class="hb-input w-72 py-2 text-sm">
        <button type="submit" class="hb-btn-primary py-2 text-sm cursor-pointer">جستجو</button>
    </form>

    <div class="hb-table-wrap">
        <table class="w-full text-sm text-right">
            <thead class="hb-thead">
                <tr>
                    <th class="p-3.5">نام / یوزرنیم</th>
                    <th class="p-3.5">مالک</th>
                    <th class="p-3.5">نوع</th>
                    <th class="p-3.5">آمار</th>
                    <th class="p-3.5">وضعیت</th>
                    <th class="p-3.5">عملیات</th>
                </tr>
            </thead>
            <tbody class="hb-tbody">
                @forelse($bots as $bot)
                    <tr class="hover:bg-slate-50/70 dark:hover:bg-white/[0.02] transition">
                        <td class="p-3.5">
                            <div class="font-bold">{{ $bot->name }}</div>
                            <div dir="ltr" class="text-xs font-mono text-slate-400 text-right mt-0.5">{{ '@' . $bot->username }} • {{ $bot->blueprint_code }}</div>
                        </td>
                        <td class="p-3.5 text-xs">
                            <div>{{ $bot->owner?->name ?? '-' }}</div>
                            <div dir="ltr" class="text-slate-400 text-right font-mono">{{ $bot->owner?->email ?? $bot->owner?->telegram_id }}</div>
                        </td>
                        <td class="p-3.5 text-xs">
                            <span class="px-2 py-0.5 rounded-md {{ $bot->is_sandbox ? 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' }}">
                                {{ $bot->is_sandbox ? 'آزمایشی' : 'متصل' }}
                            </span>
                            <span dir="ltr" class="font-mono text-slate-400 mr-1">({{ $bot->template_slug }})</span>
                        </td>
                        <td class="p-3.5 text-xs text-slate-500 dark:text-slate-300">
                            گره: <strong>{{ $bot->nodes_count }}</strong> • عضو: <strong>{{ $bot->members_count }}</strong> • فایل: <strong>{{ $bot->bundles_count }}</strong>
                        </td>
                        <td class="p-3.5 text-xs">
                            <span class="px-2 py-0.5 rounded-md {{ $bot->is_active ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-white/[0.06] dark:text-slate-400' }}">
                                {{ $bot->is_active ? 'فعال' : 'متوقف' }}
                            </span>
                        </td>
                        <td class="p-3.5 text-xs space-x-2 space-x-reverse whitespace-nowrap">
                            @if(auth()->user()->isOwner() || (int) $bot->owner_id === (int) auth()->id())
                                <a href="{{ route('studio.bots.simulator', $bot) }}" class="text-sky-600 dark:text-sky-400 font-semibold hover:underline">تست لایو</a>
                                <a href="{{ route('studio.bots.show', $bot) }}" class="text-indigo-600 dark:text-indigo-400 font-semibold hover:underline">مدیریت</a>
                            @endif
                            <form method="POST" action="{{ route('admin.bots.toggle', $bot) }}" class="inline">@csrf
                                <button type="submit" class="text-amber-600 dark:text-amber-400 hover:underline cursor-pointer">{{ $bot->is_active ? 'توقف' : 'فعال' }}</button>
                            </form>
                            @can('owner')
                                <form method="POST" action="{{ route('admin.bots.destroy', $bot) }}" class="inline" onsubmit="return confirm('حذف شود؟')">@csrf @method('DELETE')
                                    <button type="submit" class="text-rose-600 dark:text-rose-400 hover:underline cursor-pointer">حذف</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="p-8 text-center text-xs text-slate-400">هنوز رباتی ساخته نشده است.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $bots->links() }}</div>
@endsection
