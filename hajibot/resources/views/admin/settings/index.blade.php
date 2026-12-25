@extends('layouts.admin')

@section('title', 'تنظیمات و وب‌هوک')
@section('header', 'تنظیمات جامع ربات و سایت')

@section('content')
    <div class="space-y-6">
        @can('owner')
            <div class="hb-surface p-6">
                <h2 class="font-bold mb-4">وب‌هوک تلگرام و نگهداری سیستم</h2>
                <div class="grid lg:grid-cols-2 gap-6">
                    <form method="POST" action="{{ route('admin.settings.webhook') }}" class="space-y-3">
                        @csrf
                        <div>
                            <label class="block text-xs font-semibold mb-1.5">آدرس وب‌هوک HTTPS</label>
                            <input type="url" name="url" dir="ltr" value="{{ ! empty($webhookInfo['url']) ? $webhookInfo['url'] : $webhookUrlDefault }}" class="hb-input py-2 text-sm font-mono">
                            <div class="text-xs text-slate-400 mt-1.5">
                                وضعیت <span dir="ltr" class="font-mono">secret token</span>: {{ $webhookSecretConfigured ? 'پیکربندی‌شده' : 'کلید install_key پیش‌فرض است' }}
                            </div>
                        </div>
                        <div class="flex gap-2">
                            <button type="submit" name="action" value="set" class="hb-btn-primary px-4 py-2 text-xs cursor-pointer">تنظیم وب‌هوک</button>
                            <button type="submit" name="action" value="delete" onclick="return confirm('وب‌هوک ربات حذف شود؟')" class="px-4 py-2 rounded-xl bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-500/25 text-xs font-semibold cursor-pointer">حذف وب‌هوک</button>
                        </div>
                    </form>

                    <div class="flex flex-wrap items-end gap-3">
                        <form method="POST" action="{{ route('admin.settings.maintenance') }}">@csrf
                            <button type="submit" name="task" value="stats" class="hb-btn-ghost px-4 py-2.5 text-xs cursor-pointer">
                                ثبت آمار روزانه همین الان
                            </button>
                        </form>
                        <form method="POST" action="{{ route('admin.settings.maintenance') }}">@csrf
                            <button type="submit" name="task" value="backup" class="hb-btn-emerald px-4 py-2.5 text-xs cursor-pointer">
                                گرفتن بکاپ دیتابیس
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        @endcan

        <form method="POST" action="{{ route('admin.settings.update') }}" class="hb-surface p-6 space-y-6">
            @csrf

            @can('owner')
                <div class="pb-4 border-b border-slate-100 dark:border-white/[0.06] flex items-center justify-between gap-4">
                    <div>
                        <div class="font-bold text-sm">وضعیت کلی ربات</div>
                        <div class="text-xs text-slate-400">در حالت خاموش فقط ادمین‌ها به ربات دسترسی دارند.</div>
                    </div>
                    <select name="status" class="hb-input w-auto py-2 text-sm">
                        <option value="on" @selected(($settings['status'] ?? 'on') === 'on')>روشن و فعال</option>
                        <option value="off" @selected(($settings['status'] ?? 'on') === 'off')>خاموش</option>
                    </select>
                </div>
            @endcan

            <div class="grid sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن استارت <span dir="ltr" class="font-mono text-slate-400">({NAME} {DATE} {TIME} {BOTUSER} {ID})</span></label>
                    <textarea name="start_text" rows="3" class="hb-input py-2 text-sm">{{ $settings['start_text'] ?? '' }}</textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن دعوت به عضویت <span dir="ltr" class="font-mono text-slate-400">({CHANNEL})</span></label>
                    <textarea name="join_text" rows="3" class="hb-input py-2 text-sm">{{ $settings['join_text'] ?? '' }}</textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">کپشن سراسری</label>
                    <textarea name="caption" rows="2" class="hb-input py-2 text-sm">{{ $settings['caption'] ?? '' }}</textarea>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">حالت اعمال کپشن سراسری</label>
                    <select name="caption_mode" class="hb-input py-2 text-sm">
                        <option value="off" @selected(($settings['caption_mode'] ?? 'off') === 'off')>خاموش</option>
                        <option value="all" @selected(($settings['caption_mode'] ?? 'off') === 'all')>همه رسانه‌ها</option>
                        <option value="nocaption" @selected(($settings['caption_mode'] ?? 'off') === 'nocaption')>فقط بدون‌کپشن‌ها</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن خروج از چنل</label>
                    <input type="text" name="lefts" value="{{ $settings['lefts'] ?? '' }}" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن خاموشی ربات</label>
                    <input type="text" name="off_text" value="{{ $settings['off_text'] ?? '' }}" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن دکمه «دریافت فایل» چنل</label>
                    <input type="text" name="getfile" value="{{ $settings['getfile'] ?? '' }}" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">اعلان بالای سایت (اختیاری)</label>
                    <input type="text" name="site_announcement" value="{{ $settings['site_announcement'] ?? '' }}" class="hb-input py-2 text-sm">
                </div>
            </div>

            <div class="grid sm:grid-cols-3 lg:grid-cols-6 gap-4">
                <div>
                    <label class="block text-xs font-semibold mb-1.5">تایمر حذف</label>
                    <select name="del_mode" class="hb-input px-2.5 py-2 text-sm">
                        <option value="off" @selected(($settings['del_mode'] ?? 'off') === 'off')>خاموش</option>
                        <option value="delete" @selected(($settings['del_mode'] ?? 'off') === 'delete')>حذف</option>
                        <option value="edit" @selected(($settings['del_mode'] ?? 'off') === 'edit')>ویرایش اطلاعیه</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">زمان حذف (ثانیه)</label>
                    <input type="number" name="del_time" min="1" value="{{ $settings['del_time'] ?? 30 }}" dir="ltr" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">سقف آپلود (MB)</label>
                    <input type="number" name="max_upload_mb" min="0" value="{{ $settings['max_upload_mb'] ?? 0 }}" dir="ltr" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">تعداد پر دانلودها</label>
                    <input type="number" name="top_limit" min="1" value="{{ $settings['top_limit'] ?? 20 }}" dir="ltr" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">فاصله ضداسپم (ثانیه)</label>
                    <input type="number" name="antispam_time" min="1" value="{{ $settings['antispam_time'] ?? 1 }}" dir="ltr" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">بن موقت اسپم (دقیقه)</label>
                    <input type="number" name="antispam_ban" min="0" value="{{ $settings['antispam_ban'] ?? 0 }}" dir="ltr" class="hb-input py-2 text-sm">
                </div>
            </div>

            <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs font-medium pt-2">
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="site_public_catalog" value="1" @checked(($settings['site_public_catalog'] ?? 'on') === 'on') class="rounded accent-indigo-500"> کاتالوگ عمومی سایت فعال</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="count_caption" value="1" @checked(($settings['count_caption'] ?? 'off') === 'on') class="rounded accent-indigo-500"> نمایش شمارنده در کپشن</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="like_active" value="1" @checked(($settings['like_active'] ?? 'off') === 'on') class="rounded accent-indigo-500"> دکمه لایک فعال</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="album" value="1" @checked(($settings['album'] ?? 'off') === 'on') class="rounded accent-indigo-500"> ارسال آلبومی تلگرام</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="top_active" value="1" @checked(($settings['top_active'] ?? 'on') === 'on') class="rounded accent-indigo-500"> بخش پر دانلودها فعال</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="contact_active" value="1" @checked(($settings['contact_active'] ?? 'on') === 'on') class="rounded accent-indigo-500"> ارتباط با ما / تیکت فعال</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="inline_search" value="1" @checked(($settings['inline_search'] ?? 'on') === 'on') class="rounded accent-indigo-500"> جستجوی اینلاین فعال</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="left_active" value="1" @checked(($settings['left_active'] ?? 'off') === 'on') class="rounded accent-indigo-500"> پیام خروج از چنل</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="antispam" value="1" @checked(($settings['antispam'] ?? 'off') === 'on') class="rounded accent-indigo-500"> انتی‌اسپم تشدیدی فعال</label>
                <label class="flex items-center gap-2 cursor-pointer"><input type="checkbox" name="shortlink" value="1" @checked(($settings['shortlink'] ?? 'off') === 'on') class="rounded accent-indigo-500"> کوتاه‌کننده لینک فعال</label>
            </div>

            <div>
                <button type="submit" class="hb-btn-primary px-6 py-2.5 text-sm cursor-pointer">
                    ذخیره تمام تنظیمات
                </button>
            </div>
        </form>
    </div>
@endsection
