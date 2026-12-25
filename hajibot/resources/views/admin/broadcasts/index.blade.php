@extends('layouts.admin')

@section('title', 'ارسال همگانی')
@section('header', 'ارسال همگانی مقیاس‌پذیر (Queue Keyset)')

@section('content')
    <div class="grid lg:grid-cols-3 gap-6">
        <div class="hb-surface p-6">
            <h2 class="font-bold mb-4">ارسال جدید</h2>
            <form method="POST" action="{{ route('admin.broadcasts.store') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold mb-1.5">جامعه هدف</label>
                    <select name="target_filter" class="hb-input py-2 text-sm">
                        <option value="all">همه کاربران غیرمسدود</option>
                        <option value="active_recent">کاربران فعال ۳۰ روز اخیر</option>
                        <option value="admins">فقط ادمین‌ها</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold mb-1.5">متن پیام (پشتیبانی از HTML تلگرام)</label>
                    <textarea name="message_text" rows="5" required class="hb-input text-sm">{{ old('message_text') }}</textarea>
                </div>
                <button type="submit" class="hb-btn-primary w-full py-2.5 text-sm cursor-pointer">
                    شروع صف ارسال
                </button>
            </form>
        </div>

        <div class="lg:col-span-2 hb-surface p-6">
            <h2 class="font-bold mb-4">تاریخچه و صف‌های فعال</h2>
            <div class="space-y-4">
                @forelse($broadcasts as $bc)
                    <div class="p-4 hb-subsurface"
                         x-data="{
                            status: '{{ $bc->status }}',
                            ok: {{ $bc->ok_count }},
                            fail: {{ $bc->fail_count }},
                            total: {{ $bc->total_targets }},
                            pct: {{ $bc->progressPercent() }},
                            timer: null,
                            statusLabels: { pending: 'در صف', running: 'در حال ارسال', completed: 'تکمیل شده', cancelled: 'لغو شده', paused: 'متوقف' },
                            init() {
                                if (this.status === 'running' || this.status === 'pending') {
                                    this.timer = setInterval(async () => {
                                        try {
                                            const r = await fetch('{{ route('admin.broadcasts.status', $bc) }}', { headers: { 'Accept': 'application/json' } });
                                            if (!r.ok) return;
                                            const ct = (r.headers.get('content-type') || '').toLowerCase();
                                            if (!ct.includes('application/json')) return;
                                            const d = await r.json();
                                            this.status = d.status; this.ok = d.ok_count; this.fail = d.fail_count; this.total = d.total_targets; this.pct = d.percent;
                                            if (d.status !== 'running' && d.status !== 'pending') {
                                                clearInterval(this.timer);
                                                this.timer = null;
                                            }
                                        } catch {}
                                    }, 3000);
                                }
                            },
                            destroy() {
                                if (this.timer) clearInterval(this.timer);
                            }
                         }">
                        <div class="flex items-center justify-between text-xs mb-2">
                            <span class="font-bold">#{{ $bc->id }} — {{ $bc->mode === 'web_text' ? 'پیام متنی وب' : $bc->mode }} ({{ match($bc->target_filter) { 'admins' => 'ادمین‌ها', 'active_recent' => 'فعال ۳۰ روز اخیر', default => 'همه کاربران' } }})</span>
                            <span class="px-2 py-0.5 rounded-md bg-slate-200 dark:bg-white/[0.08]" x-text="statusLabels[status] || status"></span>
                        </div>
                        <p class="text-xs text-slate-600 dark:text-slate-300 mb-3 line-clamp-2">{{ $bc->message_text ?: 'پیام تلگرامی #' . $bc->telegram_message_id }}</p>
                        <div class="w-full h-2 rounded-full bg-slate-200 dark:bg-white/[0.08] overflow-hidden mb-2">
                            <div class="h-full bg-indigo-500 transition-all" :style="`width: ${pct}%`"></div>
                        </div>
                        <div class="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400">
                            <span>موفق: <strong x-text="ok"></strong> | خطا/بلاک: <strong x-text="fail"></strong> | کل: <strong x-text="total"></strong></span>
                            <template x-if="status === 'running' || status === 'pending'">
                                <form method="POST" action="{{ route('admin.broadcasts.cancel', $bc) }}" onsubmit="return confirm('این ارسال همگانی متوقف و لغو شود؟')">
                                    @csrf
                                    <button type="submit" class="text-rose-600 dark:text-rose-400 font-semibold hover:underline cursor-pointer">توقف</button>
                                </form>
                            </template>
                        </div>
                    </div>
                @empty
                    <p class="text-xs text-slate-400 text-center py-6">هنوز ارسال همگانی ثبت نشده است.</p>
                @endforelse
            </div>
            <div class="mt-4">{{ $broadcasts->links() }}</div>
        </div>
    </div>
@endsection
