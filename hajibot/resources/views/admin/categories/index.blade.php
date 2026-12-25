@extends('layouts.admin')

@section('title', 'دسته‌بندی‌ها')
@section('header', 'مدیریت دسته‌بندی‌های سایت')

@section('content')
    <div class="grid lg:grid-cols-3 gap-6">
        <div class="hb-surface p-6">
            <h2 class="font-bold mb-4">افزودن دسته‌بندی</h2>
            <form method="POST" action="{{ route('admin.categories.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold mb-1.5">نام</label>
                    <input type="text" name="name" required class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">نامک (Slug لاتین — اختیاری)</label>
                    <input type="text" name="slug" dir="ltr" class="hb-input py-2 text-sm font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">ترتیب نمایش</label>
                    <input type="number" name="sort_order" value="0" min="0" dir="ltr" class="hb-input py-2 text-sm">
                </div>
                <button type="submit" class="hb-btn-primary w-full py-2.5 text-sm cursor-pointer">ایجاد</button>
            </form>
        </div>

        <div class="lg:col-span-2 hb-table-wrap">
            <table class="w-full text-sm text-right">
                <thead class="hb-thead">
                    <tr>
                        <th class="p-3.5">نام</th>
                        <th class="p-3.5">Slug</th>
                        <th class="p-3.5">بسته‌ها</th>
                        <th class="p-3.5">حذف</th>
                    </tr>
                </thead>
                <tbody class="hb-tbody">
                    @forelse($categories as $cat)
                        <tr>
                            <td class="p-3.5 font-medium">{{ $cat->name }}</td>
                            <td dir="ltr" class="p-3.5 font-mono text-xs text-slate-500 dark:text-slate-400 text-right">{{ $cat->slug }}</td>
                            <td class="p-3.5 text-xs">{{ $cat->bundles_count }}</td>
                            <td class="p-3.5">
                                <form method="POST" action="{{ route('admin.categories.destroy', $cat) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-xs text-rose-600 dark:text-rose-400 hover:underline cursor-pointer">حذف</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="p-6 text-center text-xs text-slate-400">دسته‌بندی وجود ندارد.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
