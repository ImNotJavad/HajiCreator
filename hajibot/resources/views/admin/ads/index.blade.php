@extends('layouts.admin')

@section('title', 'مدیریت تبلیغات')
@section('header', 'مدیریت تبلیغات و بنرهای چرخشی')

@section('content')
    <div class="hb-surface p-5 mb-6">
        <form method="POST" action="{{ route('admin.ads.global') }}" class="flex flex-wrap items-center justify-between gap-4">
            @csrf
            <div class="flex flex-wrap items-center gap-6 text-sm">
                <label class="flex items-center gap-2 font-semibold cursor-pointer">
                    <input type="checkbox" name="ad_active" value="1" @checked($adActive) class="rounded accent-indigo-500">
                    <span>نمایش تبلیغات در ربات و سایت فعال باشد</span>
                </label>
                <div class="flex items-center gap-2 text-xs">
                    <span>جایگاه پیش‌فرض:</span>
                    <select name="ad_pos" class="hb-input w-auto px-2.5 py-1.5 text-xs">
                        <option value="back" @selected($defaultPos === 'back')>بعد از رسانه</option>
                        <option value="front" @selected($defaultPos === 'front')>قبل از رسانه</option>
                    </select>
                </div>
            </div>
            <button type="submit" class="hb-btn-emerald px-4 py-2 text-xs cursor-pointer">ذخیره وضعیت</button>
        </form>
    </div>

    <div class="grid lg:grid-cols-3 gap-6">
        <div class="hb-surface p-6">
            <h2 class="font-bold mb-4">+ افزودن بنر جدید</h2>
            <form method="POST" action="{{ route('admin.ads.store') }}" enctype="multipart/form-data" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold mb-1.5">نوع بنر</label>
                    <select name="kind" class="hb-input py-2 text-sm">
                        <option value="text">متنی (ربات + سایت)</option>
                        <option value="web_banner">بنر تصویری سایت + متن</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">عنوان دکمه / تیتر</label>
                    <input type="text" name="title" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن پیام (پشتیبانی از {NAME} {BOTUSER})</label>
                    <textarea name="text" rows="3" class="hb-input py-2 text-sm"></textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">لینک مقصد (اختیاری)</label>
                    <input type="url" name="target_url" dir="ltr" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">جایگاه</label>
                    <select name="position" class="hb-input py-2 text-sm">
                        <option value="back">بعد از رسانه</option>
                        <option value="front">قبل از رسانه</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">تصویر بنر (اختیاری)</label>
                    <input type="file" name="image" accept="image/*" class="w-full text-xs text-slate-500 dark:text-slate-300">
                </div>
                <button type="submit" class="hb-btn-primary w-full py-2.5 text-sm cursor-pointer">افزودن بنر</button>
            </form>
        </div>

        <div class="lg:col-span-2 grid sm:grid-cols-2 gap-4">
            @forelse($ads as $ad)
                <div class="hb-surface p-5 flex flex-col justify-between">
                    <div>
                        <div class="flex items-center justify-between text-xs mb-2">
                            <span class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-white/[0.06]">{{ $ad->kind }} • {{ $ad->position === 'front' ? 'قبل' : 'بعد' }}</span>
                            <span class="{{ $ad->is_active ? 'text-emerald-600 dark:text-emerald-400 font-semibold' : 'text-slate-400' }}">{{ $ad->is_active ? 'فعال' : 'خاموش' }}</span>
                        </div>
                        @if($ad->image_path)
                            <img src="{{ asset('storage/' . $ad->image_path) }}" alt="{{ $ad->title ?: 'بنر تبلیغاتی' }}" class="w-full h-28 object-cover rounded-xl mb-3">
                        @endif
                        @if($ad->title)
                            <div class="font-bold text-sm mb-1">{{ $ad->title }}</div>
                        @endif
                        <div class="text-xs text-slate-600 dark:text-slate-300 line-clamp-3">{{ $ad->text ?: 'بنر تلگرامی پیام #' . $ad->telegram_message_id }}</div>
                        @if($ad->safeTargetUrl())
                            <a href="{{ $ad->safeTargetUrl() }}" target="_blank" rel="noopener noreferrer" dir="ltr" class="mt-1.5 inline-block text-[11px] font-mono text-indigo-600 dark:text-emerald-400 hover:underline truncate max-w-full">{{ $ad->safeTargetUrl() }}</a>
                        @endif
                    </div>
                    <div class="mt-4 pt-3 border-t border-slate-100 dark:border-white/[0.06] flex justify-between text-xs">
                        <form method="POST" action="{{ route('admin.ads.toggle', $ad) }}">@csrf
                            <button type="submit" class="text-indigo-600 dark:text-emerald-400 hover:underline cursor-pointer">{{ $ad->is_active ? 'توقف' : 'فعال‌سازی' }}</button>
                        </form>
                        <form method="POST" action="{{ route('admin.ads.destroy', $ad) }}" onsubmit="return confirm('این بنر حذف شود؟')">@csrf @method('DELETE')
                            <button type="submit" class="text-rose-600 dark:text-rose-400 hover:underline cursor-pointer">حذف</button>
                        </form>
                    </div>
                </div>
            @empty
                <div class="sm:col-span-2 hb-surface p-8 text-center text-xs text-slate-400">
                    بنری در گالری وجود ندارد.
                </div>
            @endforelse
        </div>
    </div>
@endsection
