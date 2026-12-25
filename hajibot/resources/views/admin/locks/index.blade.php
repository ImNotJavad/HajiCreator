@extends('layouts.admin')

@section('title', 'مدیریت قفل‌ها و چنل‌ها')
@section('header', 'مدیریت قفل عضویت، چنل رسانه و قفل سین')

@section('content')
    <div class="grid lg:grid-cols-3 gap-6 mb-6">
        <div class="hb-surface p-6">
            <h2 class="font-bold mb-4">+ افزودن چنل قفل</h2>
            <form method="POST" action="{{ route('admin.locks.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold mb-1.5">آیدی چنل (@username یا عددی)</label>
                    <input type="text" name="channel_identifier" required dir="ltr" placeholder="@mychannel" class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">نوع قفل</label>
                    <select name="kind" class="hb-input py-2 text-sm">
                        <option value="public">عمومی (@username)</option>
                        <option value="private">خصوصی (عددی)</option>
                        <option value="temp">قفل موقت (زمان‌دار)</option>
                        <option value="seen">چنل قفل سین</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">لینک دعوت (اختیاری — برای چنل خصوصی)</label>
                    <input type="url" name="invite_link" dir="ltr" placeholder="https://t.me/+..." class="hb-input py-2 text-sm">
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">مدت قفل موقت (دقیقه)</label>
                    <input type="number" name="minutes" min="1" value="60" dir="ltr" class="hb-input py-2 text-sm">
                </div>
                <label class="flex items-center gap-2 text-xs cursor-pointer">
                    <input type="checkbox" name="verify_bot_admin" value="1" class="rounded accent-indigo-500">
                    <span>بررسی آنلاین ادمین‌بودن ربات در تلگرام</span>
                </label>
                <button type="submit" class="hb-btn-primary w-full py-2.5 text-sm cursor-pointer">ثبت قفل</button>
            </form>
        </div>

        <div class="lg:col-span-2 space-y-6">
            <div class="hb-surface p-6">
                <h2 class="font-bold mb-4">چنل رسانه و قفل سین پست</h2>
                <form method="POST" action="{{ route('admin.locks.settings') }}" class="grid sm:grid-cols-3 gap-4 items-end">
                    @csrf
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">چنل رسانه (@channel)</label>
                        <input type="text" name="media_channel" value="{{ $mediaChannel }}" dir="ltr" placeholder="@media_ch" class="hb-input py-2 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">زمان مشاهده قفل سین (ثانیه)</label>
                        <input type="number" name="seen_time" min="10" value="{{ $seenTime }}" dir="ltr" class="hb-input py-2 text-sm">
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <label class="flex items-center gap-2 text-xs font-medium cursor-pointer">
                            <input type="checkbox" name="seen_active" value="1" @checked($seenActive) class="rounded accent-indigo-500">
                            <span>قفل سین فعال</span>
                        </label>
                        <button type="submit" class="hb-btn-emerald px-4 py-2 text-xs cursor-pointer">ذخیره</button>
                    </div>
                </form>
            </div>

            <div class="hb-table-wrap">
                <table class="w-full text-sm text-right">
                    <thead class="hb-thead">
                        <tr>
                            <th class="p-3.5">شناسه چنل</th>
                            <th class="p-3.5">نوع</th>
                            <th class="p-3.5">انقضا</th>
                            <th class="p-3.5">وضعیت</th>
                            <th class="p-3.5">عملیات</th>
                        </tr>
                    </thead>
                    <tbody class="hb-tbody">
                        @forelse($locks as $lock)
                            <tr>
                                <td dir="ltr" class="p-3.5 font-mono text-xs text-right">{{ $lock->channel_identifier }}</td>
                                <td class="p-3.5 text-xs">{{ $lock->kind }}</td>
                                <td class="p-3.5 text-xs text-slate-500 dark:text-slate-400">{{ $lock->expires_at?->diffForHumans() ?? 'دائمی' }}</td>
                                <td class="p-3.5 text-xs">
                                    <span class="px-2 py-0.5 rounded-md {{ $lock->is_active ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-white/[0.06] dark:text-slate-400' }}">
                                        {{ $lock->is_active ? 'فعال' : 'خاموش' }}
                                    </span>
                                </td>
                                <td class="p-3.5 text-xs space-x-2 space-x-reverse">
                                    <form method="POST" action="{{ route('admin.locks.toggle', $lock) }}" class="inline">
                                        @csrf
                                        <button type="submit" class="text-indigo-600 dark:text-emerald-400 hover:underline cursor-pointer">{{ $lock->is_active ? 'خاموش' : 'روشن' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.locks.destroy', $lock) }}" class="inline" onsubmit="return confirm('این قفل کانال حذف شود؟')">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="text-rose-600 dark:text-rose-400 hover:underline cursor-pointer">حذف</button>
                                    </form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-6 text-center text-xs text-slate-400">قفل کانالی ثبت نشده است.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endsection
