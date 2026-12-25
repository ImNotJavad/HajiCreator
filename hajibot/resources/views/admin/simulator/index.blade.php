@extends('layouts.admin')

@section('title', 'تست لایو ربات')
@section('header', 'استودیو تست لایو ربات پدر (شبیه‌ساز وب + ارسال زنده به تلگرام)')

@section('content')
    <div class="grid lg:grid-cols-12 gap-6 items-start"
         x-data="botSimulator({
             dispatchUrl: '{{ route('admin.simulator.dispatch') }}',
             resetUrl: '{{ route('admin.simulator.reset') }}',
             csrf: '{{ csrf_token() }}',
             liveEligible: {{ $liveEligible ? 'true' : 'false' }},
             initialStep: @js($sandboxUser?->step),
             initialPayload: @js($sandboxUser?->step_payload),
         })">

        {{-- پنجره چت شبیه‌ساز تلگرام --}}
        <div class="lg:col-span-7 hb-surface overflow-hidden flex flex-col">
            {{-- هدر چت --}}
            <div class="bg-slate-900 dark:bg-[#17212B] text-white px-5 py-3.5 flex items-center justify-between gap-3 border-b border-white/[0.08]">
                <div class="flex items-center gap-3 min-w-0">
                    <div class="w-9 h-9 rounded-full bg-gradient-to-br from-sky-500 to-indigo-600 flex items-center justify-center shrink-0">
                        <x-hb-icon name="bot" class="w-5 h-5 text-white" />
                    </div>
                    <div class="min-w-0">
                        <div class="font-bold text-sm flex flex-wrap items-center gap-2">
                            <span>{{ config('hajibot.site.name') }}</span>
                            <span class="text-xs px-2 py-0.5 rounded-full"
                                  :class="mode === 'live' ? 'bg-rose-500/25 text-rose-200 border border-rose-400/40' : 'bg-emerald-500/25 text-emerald-200 border border-emerald-400/40'"
                                  x-text="mode === 'live' ? 'تلگرام واقعی (Live)' : 'شبیه‌ساز ایزوله (Sandbox)'"></span>
                        </div>
                        <div class="text-xs text-slate-400 truncate" x-text="`نقش تست: ${actorLabel} | استپ فعلی: ${userState?.step || 'آزاد'}`"></div>
                    </div>
                </div>
                <div class="flex items-center gap-2 text-xs shrink-0">
                    <button type="button" @click="clearMessages()" class="px-2.5 py-1.5 rounded-lg bg-white/10 hover:bg-white/20 text-slate-200 cursor-pointer transition">پاک‌کردن</button>
                    <button type="button" @click="resetSandbox()" class="px-2.5 py-1.5 rounded-lg bg-amber-500/20 hover:bg-amber-500/30 text-amber-200 cursor-pointer transition">ریست استپ</button>
                </div>
            </div>

            {{-- نوار میانبر تست سریع --}}
            <div class="px-4 py-2.5 bg-slate-50 dark:bg-[#0D1422] border-b border-slate-200 dark:border-white/[0.06] flex flex-wrap items-center gap-1.5 text-xs">
                <button type="button" dir="ltr" @click="sendText('/start')" class="px-2.5 py-1 rounded-lg bg-white dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 hover:border-indigo-400 font-mono cursor-pointer">/start</button>
                <button type="button" dir="ltr" @click="sendText('/panel')" class="px-2.5 py-1 rounded-lg bg-white dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 hover:border-indigo-400 font-mono cursor-pointer">/panel</button>
                <button type="button" dir="ltr" @click="sendText('/weblogin')" class="px-2.5 py-1 rounded-lg bg-white dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 hover:border-indigo-400 font-mono cursor-pointer">/weblogin</button>
                @foreach($flows as $fl)
                    <button type="button" dir="{{ $fl->trigger_type === 'command' ? 'ltr' : 'auto' }}"
                            @click="sendText(@js($fl->trigger_type === 'command' ? '/'.$fl->trigger_value : $fl->trigger_value))"
                            class="px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 border border-indigo-200 dark:bg-indigo-500/15 dark:text-indigo-300 dark:border-indigo-400/25 hover:bg-indigo-100 dark:hover:bg-indigo-500/25 cursor-pointer">
                        {{ $fl->trigger_type === 'command' ? '/'.$fl->trigger_value : $fl->trigger_value }}
                    </button>
                @endforeach
                <button type="button" @click="sendMedia('document')" class="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200 dark:bg-emerald-500/15 dark:text-emerald-300 dark:border-emerald-400/25 cursor-pointer">فایل تستی</button>
                <button type="button" @click="sendMedia('photo')" class="px-2.5 py-1 rounded-lg bg-emerald-50 text-emerald-700 border border-emerald-200 dark:bg-emerald-500/15 dark:text-emerald-300 dark:border-emerald-400/25 cursor-pointer">عکس تستی</button>
                <button type="button" @click="sendLeave()" class="px-2.5 py-1 rounded-lg bg-rose-50 text-rose-700 border border-rose-200 dark:bg-rose-500/15 dark:text-rose-300 dark:border-rose-400/25 cursor-pointer">شبیه‌سازی لفت</button>
                @if($bundles->isNotEmpty())
                    <select @change="if($event.target.value){ sendText('/start dl_' + $event.target.value); $event.target.value=''; }"
                            class="rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1 text-xs">
                        <option value="">تست دریافت بسته...</option>
                        @foreach($bundles as $b)
                            <option value="{{ $b->code }}">{{ $b->code }} — {{ $b->displayTitle() }}</option>
                        @endforeach
                    </select>
                @endif
            </div>

            {{-- تاریخچه پیام‌های چت --}}
            <div x-ref="chatBox" class="h-[460px] overflow-y-auto p-4 sm:p-5 space-y-3 tg-chat-wallpaper">
                <template x-if="messages.length === 0">
                    <div class="h-full flex flex-col items-center justify-center text-center gap-2">
                        <div class="px-4 py-3 rounded-2xl bg-white/85 dark:bg-[#17212B]/90 border border-slate-200 dark:border-white/10 text-xs text-slate-600 dark:text-slate-300 shadow-sm">
                            برای شروع <code dir="ltr" class="font-mono font-bold text-indigo-600 dark:text-emerald-400">/start</code> بزنید یا یکی از دکمه‌های بالا را انتخاب کنید تا پاسخ واقعی ربات را لحظه‌ای ببینید.
                        </div>
                    </div>
                </template>

                <template x-for="m in messages" :key="m.id">
                    <div class="flex flex-col" :class="m.side === 'out' ? 'items-start' : 'items-end'">
                        <div class="max-w-[85%] rounded-2xl px-4 py-2.5 shadow-sm text-sm leading-relaxed border"
                             :class="m.side === 'out'
                                 ? 'bg-emerald-600 text-white border-emerald-500/40 dark:bg-[#2B5278] dark:text-white dark:border-sky-400/20 rounded-tr-sm'
                                 : 'bg-white text-slate-800 border-slate-200/80 dark:bg-[#182533] dark:text-slate-100 dark:border-white/[0.08] rounded-tl-sm'">
                            <template x-if="m.badge">
                                <div dir="ltr" class="text-xs font-mono px-2 py-0.5 mb-1.5 rounded bg-sky-50 text-sky-700 border border-sky-200 dark:bg-sky-500/15 dark:text-sky-300 dark:border-sky-400/25 inline-block" x-text="m.badge"></div>
                            </template>
                            <div class="break-words" :dir="m.text && m.text.trim().startsWith('/') ? 'ltr' : 'auto'" x-html="window.renderTgHtml(m.text)"></div>
                            <div class="mt-1 flex items-center justify-between gap-4 text-xs opacity-60">
                                <span x-text="m.meta || ''"></span>
                                <span dir="ltr" x-text="m.time"></span>
                            </div>
                        </div>

                        {{-- دکمه‌های شیشه‌ای زیر پیام ربات --}}
                        <template x-if="m.inlineRows && m.inlineRows.length > 0">
                            <div class="mt-1.5 w-[85%] max-w-md space-y-1.5">
                                <template x-for="(row, rIdx) in m.inlineRows" :key="rIdx">
                                    <div class="grid gap-1.5" :style="`grid-template-columns: repeat(${row.length}, minmax(0, 1fr))`">
                                        <template x-for="(btn, bIdx) in row" :key="bIdx">
                                            <button type="button"
                                                    @click="handleInlineClick(btn)"
                                                    class="px-2.5 py-2 rounded-xl bg-slate-800/85 hover:bg-slate-900 dark:bg-[#22303F]/95 dark:hover:bg-[#2B3E52] border border-white/10 text-white text-xs font-medium backdrop-blur truncate transition cursor-pointer"
                                                    :title="btn.url ? btn.url : btn.callback_data"
                                                    x-text="btn.url ? `${btn.text} ↗` : btn.text"></button>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            {{-- کیبورد Reply پویا (دکمه‌های پایین ربات) --}}
            <template x-if="replyKeyboard.length > 0">
                <div class="bg-slate-100 dark:bg-[#121A26] border-t border-slate-200 dark:border-white/[0.08] p-2.5 max-h-40 overflow-y-auto space-y-1.5">
                    <template x-for="(row, rIdx) in replyKeyboard" :key="rIdx">
                        <div class="grid gap-1.5" :style="`grid-template-columns: repeat(${row.length}, minmax(0, 1fr))`">
                            <template x-for="(btn, bIdx) in row" :key="bIdx">
                                <button type="button" @click="sendText(btn.text)"
                                        class="px-2.5 py-2 rounded-xl bg-white hover:bg-indigo-50 dark:bg-[#1E293B] dark:hover:bg-[#26354B] border border-slate-200 dark:border-white/[0.08] text-xs font-medium text-slate-800 dark:text-slate-100 truncate cursor-pointer"
                                        x-text="btn.text"></button>
                            </template>
                        </div>
                    </template>
                </div>
            </template>

            {{-- ورودی پیام و اینلاین --}}
            <form @submit.prevent="submitInput()" class="p-3 bg-white dark:bg-[#17212B] border-t border-slate-200 dark:border-white/[0.08] flex items-center gap-2">
                <input type="text" x-model="inputText" :disabled="loading"
                       placeholder="پیام، دستور (/start) یا نام بسته برای اینلاین..."
                       class="hb-input flex-1 px-4 py-2.5 text-sm">
                <button type="button" @click="sendInlineSearch()" :disabled="loading" title="تست جستجوی اینلاین"
                        class="hb-btn-ghost px-3.5 py-2.5 text-xs shrink-0 cursor-pointer">
                    اینلاین
                </button>
                <button type="submit" :disabled="loading" class="hb-btn-primary px-5 py-2.5 text-sm disabled:opacity-50 shrink-0 cursor-pointer">
                    <span x-show="!loading">ارسال</span>
                    <span x-show="loading" x-cloak>...</span>
                </button>
            </form>
        </div>

        {{-- پنل کنترل و Inspector فنی --}}
        <div class="lg:col-span-5 space-y-5">
            <div class="hb-surface p-5 space-y-4">
                <h3 class="font-bold text-sm border-b border-slate-100 dark:border-white/[0.06] pb-2.5">تنظیمات محیط تست</h3>

                <div>
                    <label class="block text-xs font-semibold mb-1.5">حالت اجرا</label>
                    <div class="grid grid-cols-2 gap-2 text-xs font-semibold">
                        <button type="button" @click="mode = 'sandbox'"
                                :class="mode === 'sandbox' ? 'bg-emerald-600 text-white border-emerald-600' : 'bg-slate-50 dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border-slate-200 dark:border-white/10'"
                                class="py-2 rounded-xl border cursor-pointer">شبیه‌ساز ایزوله</button>
                        <button type="button" @click="if(liveEligible){ mode = 'live'; actor = 'owner'; }"
                                :disabled="!liveEligible"
                                :class="mode === 'live' ? 'bg-rose-600 text-white border-rose-600' : 'bg-slate-50 dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border-slate-200 dark:border-white/10 disabled:opacity-45'"
                                class="py-2 rounded-xl border cursor-pointer"
                                :title="liveEligible ? 'ارسال پاسخ همزمان به اکانت تلگرام واقعی شما' : 'نیازمند نقش مالک + تنظیم توکن و telegram_id'">
                            تلگرام واقعی (Live)
                        </button>
                    </div>
                    @if(! $liveEligible)
                        <p class="text-xs text-amber-700 dark:text-amber-300 mt-1.5">برای فعال‌سازی ارسال روی تلگرام واقعی، با اکانت مالک متصل به تلگرام و توکن معتبر وارد شوید.</p>
                    @endif
                </div>

                <div class="grid grid-cols-2 gap-3 text-xs">
                    <div>
                        <label class="block font-semibold mb-1.5">کاربر تست‌کننده</label>
                        <select x-model="actor" :disabled="mode === 'live'" class="hb-input py-2 disabled:opacity-50">
                            <option value="user">کاربر عادی</option>
                            <option value="admin">ادمین ثانویه</option>
                            @if(auth()->user()?->isOwner())
                                <option value="owner">مالک ربات</option>
                            @endif
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1.5">وضعیت عضویت کانال (Mock)</label>
                        <select x-model="fakeJoin" :disabled="mode === 'live'" class="hb-input py-2 disabled:opacity-50">
                            <option value="member">عضو کانال‌ها هست</option>
                            <option value="left">عضو نیست (تست قفل)</option>
                        </select>
                    </div>
                </div>

                <label x-show="mode === 'sandbox'" class="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-400 cursor-pointer">
                    <input type="checkbox" x-model="dryRun" class="rounded accent-emerald-500">
                    <span>حالت بدون تغییر دیتابیس (Dry-Run — تنها وضعیت step حفظ می‌شود)</span>
                </label>

                <div class="hb-subsurface p-3 text-xs space-y-1.5">
                    <div class="flex justify-between"><span class="text-slate-500 dark:text-slate-400">آیدی تلگرام فعال:</span><span dir="ltr" class="font-mono" x-text="userState?.telegram_id ?? '-'"></span></div>
                    <div class="flex justify-between"><span class="text-slate-500 dark:text-slate-400">مرحله فعلی (Step):</span><span dir="ltr" class="font-mono text-indigo-600 dark:text-emerald-400" x-text="userState?.step || 'null'"></span></div>
                    <div class="flex justify-between"><span class="text-slate-500 dark:text-slate-400">Payload مرحله:</span><span dir="ltr" class="font-mono" x-text="userState?.step_payload || '-'"></span></div>
                    <div class="flex justify-between"><span class="text-slate-500 dark:text-slate-400">زمان پاسخ:</span><span dir="ltr" class="font-mono" x-text="lastDuration + ' ms'"></span></div>
                </div>
            </div>

            {{-- ردیاب زنده Bot API --}}
            <div class="hb-surface p-5">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="font-bold text-sm">Trace زنده متدهای Bot API</h3>
                    <span class="text-xs text-slate-400 font-mono" x-text="traces.length + ' Trace'"></span>
                </div>
                <div class="max-h-80 overflow-y-auto space-y-2 text-xs" dir="ltr">
                    <template x-if="traces.length === 0">
                        <p dir="rtl" class="text-slate-400 text-center py-6">هنوز درخواستی ثبت نشده است.</p>
                    </template>
                    <template x-for="(tr, i) in traces" :key="i">
                        <div class="p-3 rounded-xl bg-slate-900 dark:bg-[#070B14] border border-slate-800 dark:border-white/[0.06] text-slate-100 font-mono text-xs space-y-1">
                            <div class="flex items-center justify-between text-emerald-400 font-bold">
                                <span x-text="tr.method"></span>
                                <span x-text="tr.sandbox ? 'SANDBOX' : 'LIVE'"></span>
                            </div>
                            <div class="text-slate-300 whitespace-pre-wrap break-all" x-text="JSON.stringify(tr.params)"></div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>

    <script>
        function botSimulator(cfg) {
            return {
                mode: 'sandbox',
                dryRun: true,
                actor: 'user',
                fakeJoin: 'member',
                inputText: '',
                loading: false,
                lastDuration: 0,
                userState: { step: cfg.initialStep, step_payload: cfg.initialPayload },
                messages: [],
                replyKeyboard: [],
                traces: [],
                msgSeq: 1,

                get actorLabel() {
                    return { user: 'کاربر عادی', admin: 'ادمین', owner: 'مالک' }[this.actor] || 'کاربر';
                },

                clearMessages() {
                    this.messages = [];
                    this.traces = [];
                },

                async resetSandbox() {
                    try {
                        const r = await fetch(cfg.resetUrl, {
                            method: 'POST',
                            headers: { 'X-CSRF-TOKEN': cfg.csrf, 'Accept': 'application/json' },
                        });
                        if (r.ok) {
                            this.userState = { ...this.userState, step: null, step_payload: null };
                            this.replyKeyboard = [];
                            this.pushBubble('in', 'وضعیت مرحله (step) و محدودیت کاربر تست پاکسازی شد.', null, [], 'سیستم');
                        } else {
                            this.pushBubble('in', 'خطا در ریست وضعیت تست.', 'ERROR');
                        }
                    } catch {
                        this.pushBubble('in', 'خطای ارتباط با سرور.', 'ERROR');
                    }
                },

                submitInput() {
                    const txt = this.inputText.trim();
                    if (!txt) return;
                    this.inputText = '';
                    this.sendText(txt);
                },

                sendText(txt) {
                    this.pushBubble('out', txt);
                    this.dispatch({ input_type: 'text', text: txt });
                },

                sendMedia(kind) {
                    const badge = kind === 'photo' ? 'ارسال عکس آزمایشی' : 'ارسال فایل آزمایشی';
                    this.pushBubble('out', '', badge);
                    this.dispatch({ input_type: kind });
                },

                sendLeave() {
                    this.pushBubble('out', 'رویداد خروج از کانال (-100777888)', 'chat_member: left');
                    this.dispatch({ input_type: 'leave' });
                },

                sendInlineSearch() {
                    const q = this.inputText.trim();
                    this.pushBubble('out', q || '(خالی)', 'inline_query');
                    this.dispatch({ input_type: 'inline_query', inline_query: q });
                },

                handleInlineClick(btn) {
                    if (btn.url) {
                        if (/^(https?:\/\/|tg:\/\/)/i.test(btn.url)) {
                            window.open(btn.url, '_blank', 'noopener,noreferrer');
                        }
                        return;
                    }
                    if (btn.callback_data) {
                        this.pushBubble('out', btn.text, `callback: ${btn.callback_data}`);
                        this.dispatch({ input_type: 'callback', callback_data: btn.callback_data });
                    }
                },

                async dispatch(extra) {
                    this.loading = true;
                    try {
                        const r = await fetch(cfg.dispatchUrl, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': cfg.csrf,
                            },
                            body: JSON.stringify({
                                mode: this.mode,
                                dry_run: this.dryRun,
                                actor: this.actor,
                                fake_join: this.fakeJoin,
                                ...extra,
                            }),
                        });
                        const ct = (r.headers.get('content-type') || '').toLowerCase();
                        const data = ct.includes('application/json') ? await r.json() : { ok: false, error: `پاسخ نامعتبر از سرور (HTTP ${r.status})` };
                        if (!r.ok || !data.ok) {
                            this.pushBubble('in', data.error || data.message || 'خطا در اجرا', 'ERROR');
                            return;
                        }
                        this.lastDuration = data.duration_ms || 0;
                        this.userState = data.user_state || this.userState;
                        this.renderBotCalls(data.calls || []);
                    } catch {
                        this.pushBubble('in', 'خطا در برقراری ارتباط با سرور شبیه‌ساز.', 'ERROR');
                    } finally {
                        this.loading = false;
                        this.$nextTick(() => {
                            if (this.$refs.chatBox) this.$refs.chatBox.scrollTop = this.$refs.chatBox.scrollHeight;
                        });
                    }
                },

                renderBotCalls(calls) {
                    this.traces = [...calls, ...this.traces].slice(0, 40);
                    for (const c of calls) {
                        const p = c.params || {};
                        let inlineRows = [];
                        if (p.reply_markup) {
                            try {
                                const rm = typeof p.reply_markup === 'string' ? JSON.parse(p.reply_markup) : p.reply_markup;
                                if (Array.isArray(rm.inline_keyboard)) inlineRows = rm.inline_keyboard;
                                if (Array.isArray(rm.keyboard)) this.replyKeyboard = rm.keyboard;
                                if (rm.remove_keyboard === true) this.replyKeyboard = [];
                            } catch {}
                        }

                        if (['sendMessage', 'editMessageText'].includes(c.method)) {
                            const badge = c.method === 'editMessageText' ? 'editMessageText' : null;
                            this.pushBubble('in', p.text || '', badge, inlineRows, c.sandbox ? 'Sandbox' : 'Live');
                        } else if (c.method === 'editMessageReplyMarkup') {
                            this.pushBubble('in', 'دکمه‌های زیر پیام به‌روز شدند.', c.method, inlineRows);
                        } else if (['sendDocument', 'sendPhoto', 'sendVideo', 'sendAudio', 'sendVoice', 'sendAnimation', 'sendSticker', 'sendVideoNote'].includes(c.method)) {
                            const fid = p.document || p.photo || p.video || p.audio || p.voice || p.animation || p.sticker || p.video_note || p.file_name || 'MEDIA';
                            this.pushBubble('in', p.caption || '(رسانه بدون کپشن)', `${c.method}: ${fid}`, inlineRows);
                        } else if (c.method === 'sendMediaGroup') {
                            this.pushBubble('in', 'آلبوم رسانه‌ای ارسال شد.', 'sendMediaGroup');
                        } else if (c.method === 'answerCallbackQuery' && p.text) {
                            this.pushBubble('in', p.text, p.show_alert ? 'Alert Popup' : 'Toast');
                        } else if (c.method === 'answerInlineQuery') {
                            let res = [];
                            try { res = JSON.parse(p.results || '[]'); } catch {}
                            const summary = res.length ? res.map(x => `• ${x.title}`).join('\n') : 'نتیجه‌ای یافت نشد.';
                            this.pushBubble('in', summary, `${res.length} نتیجه اینلاین`);
                        } else if (c.method === 'deleteMessage') {
                            this.pushBubble('in', `پیام #${p.message_id} حذف شد.`, 'deleteMessage');
                        }
                    }
                },

                pushBubble(side, text, badge = null, inlineRows = [], meta = '') {
                    const now = new Date();
                    const time = now.toTimeString().slice(0, 5);
                    this.messages.push({ id: this.msgSeq++, side, text, badge, inlineRows, meta, time });
                    this.$nextTick(() => {
                        if (this.$refs.chatBox) this.$refs.chatBox.scrollTop = this.$refs.chatBox.scrollHeight;
                    });
                },
            };
        }
    </script>
@endsection
