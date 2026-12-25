@extends('layouts.admin')

@section('title', 'ویرایش بسته ' . $bundle->code)
@section('header', 'ویرایش بسته #' . $bundle->code)

@section('content')
    <div class="grid lg:grid-cols-3 gap-6">
        <div class="lg:col-span-2 hb-surface p-6">
            <form method="POST" action="{{ route('admin.bundles.update', $bundle) }}" enctype="multipart/form-data" class="space-y-5">
                @csrf
                @method('PUT')

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">عنوان در سایت</label>
                        <input type="text" name="title" value="{{ old('title', $bundle->title) }}" class="hb-input text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">دسته‌بندی</label>
                        <select name="category_id" class="hb-input text-sm">
                            <option value="">بدون دسته</option>
                            @foreach($categories as $cat)
                                <option value="{{ $cat->id }}" @selected(old('category_id', $bundle->category_id) == $cat->id)>{{ $cat->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-semibold mb-1.5">کپشن</label>
                    <textarea name="caption" rows="4" class="hb-input text-sm">{{ old('caption', $bundle->caption) }}</textarea>
                </div>

                <div class="grid sm:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">سقف دانلود (0 = نامحدود)</label>
                        <input type="number" min="0" name="max_downloads" value="{{ old('max_downloads', $bundle->max_downloads) }}" dir="ltr" class="hb-input text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">تغییر رمز عبور {{ $bundle->hasPassword() ? '(فعلی فعال است)' : '(بدون رمز)' }}</label>
                        <input type="text" name="password" placeholder="خالی = بدون تغییر" dir="ltr" class="hb-input text-sm">
                    </div>
                </div>

                <div class="flex flex-wrap gap-6 text-sm">
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="hidden" name="is_public" value="0">
                        <input type="checkbox" name="is_public" value="1" @checked($bundle->is_public) class="rounded accent-indigo-500">
                        <span>عمومی در سایت</span>
                    </label>
                    <label class="flex items-center gap-2 cursor-pointer">
                        <input type="hidden" name="is_active" value="0">
                        <input type="checkbox" name="is_active" value="1" @checked($bundle->is_active) class="rounded accent-emerald-500">
                        <span>فعال برای دانلود</span>
                    </label>
                    @if($bundle->hasPassword())
                        <label class="flex items-center gap-2 text-rose-600 dark:text-rose-400 cursor-pointer"><input type="checkbox" name="clear_password" value="1" class="rounded accent-rose-500"><span>حذف رمز عبور فعلی</span></label>
                    @endif
                </div>

                <div>
                    <label class="block text-xs font-semibold mb-1.5">افزودن فایل جدید به بسته (اختیاری)</label>
                    <input type="file" name="new_files[]" multiple class="w-full rounded-xl border border-dashed border-slate-300 dark:border-white/20 p-3 text-sm bg-slate-50 dark:bg-[#080D1A]">
                </div>

                <button type="submit" class="hb-btn-primary px-6 py-2.5 text-sm cursor-pointer">
                    ذخیره تغییرات
                </button>
            </form>
        </div>

        <div class="space-y-5">
            <div class="hb-surface p-5 space-y-3">
                <h2 class="font-bold text-sm">عملیات سریع</h2>
                <form method="POST" action="{{ route('admin.bundles.channel', $bundle) }}">
                    @csrf
                    <button type="submit" class="w-full py-2.5 rounded-xl bg-sky-600 hover:bg-sky-500 text-white text-xs font-semibold cursor-pointer transition">
                        ارسال به چنل رسانه تلگرام
                    </button>
                </form>
                <a href="{{ route('files.show', $bundle->code) }}" target="_blank" rel="noopener noreferrer" class="hb-btn-ghost block text-center w-full py-2.5 text-xs">
                    مشاهده صفحه سایت
                </a>
                <form method="POST" action="{{ route('admin.bundles.destroy', $bundle) }}" onsubmit="return confirm('این بسته کامل حذف شود؟')">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="w-full py-2.5 rounded-xl bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-500/25 hover:bg-rose-100 dark:hover:bg-rose-500/20 text-xs font-semibold cursor-pointer transition">
                        حذف کامل بسته
                    </button>
                </form>
            </div>

            <div class="hb-surface p-5">
                <h2 class="font-bold text-sm mb-3">فایل‌های موجود ({{ $bundle->items->count() }})</h2>
                <ul class="space-y-2 text-xs">
                    @foreach($bundle->items as $item)
                        <li class="p-2.5 hb-subsurface flex items-center justify-between gap-2">
                            <div class="min-w-0">
                                <div class="truncate font-medium">{{ $item->original_name ?: $item->typeFa() }}</div>
                                <div dir="ltr" class="text-[11px] text-slate-400">{{ $item->typeFa() }} • {{ $item->humanSize() }}</div>
                            </div>
                            <form method="POST" action="{{ route('admin.bundles.items.destroy', [$bundle, $item]) }}" onsubmit="return confirm('این فایل از بسته حذف شود؟')" class="shrink-0">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="px-2 py-1 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 cursor-pointer">حذف</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </div>
@endsection
