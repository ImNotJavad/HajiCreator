@extends('layouts.admin')

@section('title', 'مدیریت فایل‌ها')
@section('header', 'مدیریت بسته‌ها و رسانه‌ها')

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
        <form method="GET" action="{{ route('admin.bundles.index') }}" class="flex flex-wrap items-center gap-2">
            <input type="text" name="q" value="{{ request('q') }}" placeholder="کد، عنوان یا کپشن..."
                   class="hb-input w-56 py-2 text-sm">
            <select name="filter" class="hb-input w-auto py-2 text-sm">
                <option value="">همه</option>
                <option value="public" @selected(request('filter') === 'public')>عمومی در سایت</option>
                <option value="hidden" @selected(request('filter') === 'hidden')>فقط لینک مستقیم</option>
                <option value="password" @selected(request('filter') === 'password')>رمزدار</option>
            </select>
            <button type="submit" class="hb-btn-primary py-2 text-sm cursor-pointer">جستجو</button>
        </form>

        <div class="flex items-center gap-2">
            <a href="{{ route('admin.bundles.export') }}" class="hb-btn-ghost px-3.5 py-2 text-xs">
                خروجی CSV
            </a>
            @can('permission', 'upload')
                <a href="{{ route('admin.bundles.create') }}" class="hb-btn-emerald px-4 py-2 text-xs">
                    <x-hb-icon name="upload" class="w-4 h-4" />
                    <span>آپلود بسته جدید</span>
                </a>
            @endcan
        </div>
    </div>

    <form id="bulk-delete-form" method="POST" action="{{ route('admin.bundles.bulk-delete') }}" onsubmit="return confirm('بسته‌های انتخاب‌شده حذف شوند؟')">
        @csrf
        <div class="hb-table-wrap">
            <table class="w-full text-sm text-right">
                <thead class="hb-thead">
                    <tr>
                        <th class="p-3.5 w-8"><input type="checkbox" class="rounded accent-indigo-500" onclick="document.querySelectorAll('.row-chk').forEach(c => c.checked = this.checked)"></th>
                        <th class="p-3.5">کد</th>
                        <th class="p-3.5">عنوان / توضیحات</th>
                        <th class="p-3.5">فایل</th>
                        <th class="p-3.5">دانلود / سقف</th>
                        <th class="p-3.5">وضعیت</th>
                        <th class="p-3.5">عملیات</th>
                    </tr>
                </thead>
                <tbody class="hb-tbody">
                    @forelse($bundles as $b)
                        <tr class="hover:bg-slate-50/70 dark:hover:bg-white/[0.02] transition">
                            <td class="p-3.5"><input type="checkbox" name="ids[]" value="{{ $b->id }}" class="row-chk rounded accent-indigo-500"></td>
                            <td dir="ltr" class="p-3.5 font-mono text-xs text-right">{{ $b->code }}</td>
                            <td class="p-3.5">
                                <div class="font-medium">{{ $b->displayTitle() }}</div>
                                <div class="text-xs text-slate-400">{{ $b->category?->name ?? 'بدون دسته' }} • {{ $b->uploaded_jalali }}</div>
                            </td>
                            <td class="p-3.5 text-xs">{{ $b->items_count }} عدد</td>
                            <td dir="ltr" class="p-3.5 text-xs text-right">{{ $b->downloads_count }} / {{ $b->max_downloads ?: '∞' }}</td>
                            <td class="p-3.5 text-xs space-x-1 space-x-reverse">
                                <span class="px-2 py-0.5 rounded-md {{ $b->is_public ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-white/[0.06] dark:text-slate-300' }}">
                                    {{ $b->is_public ? 'عمومی' : 'مخفی' }}
                                </span>
                                @if($b->hasPassword())
                                    <span class="px-2 py-0.5 rounded-md bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300">رمزدار</span>
                                @endif
                            </td>
                            <td class="p-3.5 text-xs space-x-2 space-x-reverse whitespace-nowrap">
                                <a href="{{ route('admin.bundles.edit', $b) }}" class="text-indigo-600 dark:text-emerald-400 font-semibold hover:underline">ویرایش</a>
                                <a href="{{ route('files.show', $b->code) }}" target="_blank" rel="noopener noreferrer" class="text-slate-500 dark:text-slate-400 hover:underline">سایت</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-8 text-center text-slate-400 text-xs">هیچ بسته‌ای ثبت نشده است.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div class="mt-4 flex flex-wrap items-center justify-between gap-3">
            <button type="submit" class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-500 text-white text-xs font-semibold cursor-pointer">
                حذف انتخاب‌شده‌ها
            </button>
            <div>{{ $bundles->links() }}</div>
        </div>
    </form>
@endsection
