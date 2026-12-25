@extends('layouts.admin')

@section('title', 'آپلود بسته جدید')
@section('header', 'آپلود فایل جدید از وب')

@section('content')
    <div class="max-w-3xl hb-surface p-6">
        <form method="POST" action="{{ route('admin.bundles.store') }}" enctype="multipart/form-data" class="space-y-5">
            @csrf

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold mb-1.5">عنوان نمایشی در سایت (اختیاری)</label>
                    <input type="text" name="title" value="{{ old('title') }}" class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">کد اختصاصی (خالی = تصادفی)</label>
                    <input type="text" name="code" value="{{ old('code') }}" dir="ltr" placeholder="MyPack2026" class="hb-input text-sm font-mono">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold mb-1.5">کپشن / توضیحات</label>
                <textarea name="caption" rows="3" class="hb-input text-sm">{{ old('caption') }}</textarea>
            </div>

            <div class="grid sm:grid-cols-3 gap-4">
                <div>
                    <label class="block text-xs font-semibold mb-1.5">دسته‌بندی</label>
                    <select name="category_id" class="hb-input text-sm">
                        <option value="">بدون دسته</option>
                        @foreach($categories as $cat)
                            <option value="{{ $cat->id }}" @selected(old('category_id') == $cat->id)>{{ $cat->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">رمز عبور (اختیاری)</label>
                    <input type="text" name="password" value="{{ old('password') }}" dir="ltr" class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">سقف دانلود (0 = نامحدود)</label>
                    <input type="number" name="max_downloads" min="0" value="{{ old('max_downloads', 0) }}" dir="ltr" class="hb-input text-sm">
                </div>
            </div>

            <div>
                <label class="block text-xs font-semibold mb-1.5">انتخاب فایل‌ها (حداکثر {{ $maxUploadMb }} مگابایت برای هر فایل)</label>
                <input type="file" name="files[]" multiple required class="w-full rounded-xl border border-dashed border-slate-300 dark:border-white/20 p-4 text-sm bg-slate-50 dark:bg-[#080D1A] text-slate-600 dark:text-slate-300">
            </div>

            <div class="flex flex-wrap gap-6 text-sm">
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="hidden" name="is_public" value="0">
                    <input type="checkbox" name="is_public" value="1" @checked(old('is_public', '1') == '1') class="rounded accent-indigo-500">
                    <span>نمایش عمومی در سایت</span>
                </label>
                <label class="flex items-center gap-2 cursor-pointer">
                    <input type="hidden" name="post_to_channel" value="0">
                    <input type="checkbox" name="post_to_channel" value="1" @checked(old('post_to_channel') == '1') class="rounded accent-emerald-500">
                    <span>ارسال خودکار به چنل رسانه تلگرام</span>
                </label>
            </div>

            <div class="pt-2 flex gap-3">
                <button type="submit" class="hb-btn-primary px-6 py-2.5 text-sm cursor-pointer">
                    آپلود و ساخت لینک
                </button>
                <a href="{{ route('admin.bundles.index') }}" class="hb-btn-ghost px-5 py-2.5 text-sm">انصراف</a>
            </div>
        </form>
    </div>
@endsection
