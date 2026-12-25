@extends('layouts.app')

@section('title', 'تست لایو ' . $bot->name . ' — ' . config('hajibot.site.name'))

@section('content')
    <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
        <div>
            <a href="{{ route('studio.bots.show', $bot) }}" class="inline-flex items-center gap-1.5 text-xs font-semibold text-indigo-600 dark:text-emerald-400 hover:underline">
                <span>→ بازگشت به منوساز ربات</span>
            </a>
            <div class="flex flex-wrap items-center gap-2.5 mt-1.5">
                <h1 class="text-xl sm:text-2xl font-extrabold flex items-center gap-2">
                    <x-hb-icon name="play" class="w-5 h-5 text-emerald-500" />
                    <span>شبیه‌ساز لایو: {{ $bot->name }}</span>
                </h1>
                <span dir="ltr" class="px-2.5 py-0.5 rounded-lg bg-slate-100 dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 text-xs font-mono text-slate-600 dark:text-slate-300">
                    {{ '@' . $bot->username }}
                </span>
            </div>
        </div>
    </div>

    <div class="grid lg:grid-cols-12 gap-6 items-start"
         x-data="childBotSim({
             dispatchUrl: '{{ route('studio.bots.simulator.dispatch', $bot) }}',
             resetUrl: '{{ route('studio.bots.simulator.reset', $bot) }}',
             csrf: '{{ csrf_token() }}',
             canLive: {{ $canLive ? 'true' : 'false' }},
             initialCoins: {{ $member?->coins ?? 20 }}
         })">

        {{-- پنجره تلگرام واقعی --}}
        <div class="lg:col-span-7 hb-surface overflow-hidden">
            {{-- نوار بالای چت تلگرام --}}
            <div class="bg-slate-900 dark:bg-[#17212B] text-white px-5 py-3 flex items-center justify-between border-b border-white/[0.08]">
                <div class="flex items-center gap-3 min-w-0">
                    <span class="w-9 h-9 rounded-full bg-gradient-to-br from-emerald-500 to-teal-600 flex items-center justify-center shadow shrink-0">
                        <x-hb-icon name="bot" class="w-5 h-5 text-white" />
                    </span>
                    <div class="min-w-0">
                        <div class="font-bold text-sm truncate">{{ $bot->name }}</div>
                        <div class="text-xs text-slate-400 flex items-center gap-2">
                            <span class="inline-flex items-center gap-1 text-emerald-400">
                                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400"></span>
                                آنلاین
                            </span>
                            <span>•</span>
                            <span>سکه در ربات: <strong class="text-amber-300" x-text="memberState?.coins ?? 20"></strong></span>
                        </div>
                    </div>
                </div>
                <button type="button" @click="resetSim()"
                        class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-amber-500/15 hover:bg-amber-500/25 border border-amber-400/25 text-amber-200 text-xs font-medium transition cursor-pointer shrink-0">
                    <x-hb-icon name="refresh" class="w-3.5 h-3.5" />
                    <span>ریست مکالمه</span>
                </button>
            </div>

            {{-- نوار دستورات سریع --}}
            <div class="px-4 py-2.5 bg-slate-50 dark:bg-[#0D1422] border-b border-slate-200 dark:border-white/[0.06] flex flex-wrap items-center gap-1.5 text-xs">
                <span class="text-slate-400 ml-1">دستورات سریع:</span>
                <button type="button" dir="ltr" @click="sendText('/start')"
                        class="px-2.5 py-1 rounded-lg bg-white dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 hover:border-indigo-400 font-mono text-slate-700 dark:text-slate-200 cursor-pointer transition">/start</button>
                <button type="button" dir="ltr" @click="sendText('/coins')"
                        class="px-2.5 py-1 rounded-lg bg-white dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 hover:border-indigo-400 font-mono text-slate-700 dark:text-slate-200 cursor-pointer transition">/coins</button>
                @foreach($nodes->where('node_type', 'command') as $cmd)
                    <button type="button" dir="ltr" @click="sendText(@js('/'.ltrim((string) $cmd->trigger_value, '/')))"
                            class="px-2.5 py-1 rounded-lg bg-indigo-50 dark:bg-indigo-500/15 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-400/25 font-mono cursor-pointer transition">/{{ ltrim((string)$cmd->trigger_value, '/') }}</button>
                @endforeach
            </div>

            {{-- بوم مکالمه تلگرام --}}
            <div x-ref="chatBox" class="h-[430px] overflow-y-auto p-4 sm:p-5 space-y-3.5 tg-chat-wallpaper">
                <template x-if="messages.length === 0">
                    <div class="h-full flex flex-col items-center justify-center text-center gap-3">
                        <div class="px-4 py-3 rounded-2xl bg-white/85 dark:bg-[#17212B]/90 border border-slate-200/80 dark:border-white/10 text-xs text-slate-600 dark:text-slate-300 shadow-sm backdrop-blur">
                            روی دستور <code dir="ltr" class="inline-block font-mono font-bold text-indigo-600 dark:text-emerald-400 mx-1">/start</code> کلیک کنید تا منوها و زیرمنوهای ساخته‌شده را لحظه‌ای تست کنید.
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
                                <div dir="ltr" class="text-[11px] font-mono px-2 py-0.5 mb-1.5 rounded bg-sky-50 text-sky-700 border border-sky-200 dark:bg-sky-500/15 dark:text-sky-300 dark:border-sky-400/25 inline-block" x-text="m.badge"></div>
                            </template>
                            <div class="break-words" :dir="m.text && m.text.trim().startsWith('/') ? 'ltr' : 'auto'" x-html="window.renderTgHtml(m.text)"></div>
                        </div>
                        <template x-if="m.inlineRows && m.inlineRows.length">
                            <div class="mt-1.5 w-[85%] max-w-md space-y-1.5">
                                <template x-for="(row, rIdx) in m.inlineRows" :key="rIdx">
                                    <div class="grid gap-1.5" :style="`grid-template-columns: repeat(${row.length}, minmax(0, 1fr))`">
                                        <template x-for="(btn, bIdx) in row" :key="bIdx">
                                            <button type="button" @click="clickInline(btn)"
                                                    class="px-3 py-2 rounded-xl bg-slate-800/90 hover:bg-slate-700 dark:bg-[#22303F]/95 dark:hover:bg-[#2B3E52] border border-white/10 text-white text-xs font-medium truncate backdrop-blur transition cursor-pointer shadow-sm"
                                                    x-text="btn.url ? btn.text + ' ↗' : btn.text"></button>
                                        </template>
                                    </div>
                                </template>
                            </div>
                        </template>
                    </div>
                </template>
            </div>

            {{-- کیبورد پایین ربات (ReplyKeyboard) --}}
            <template x-if="replyKeyboard.length > 0">
                <div class="bg-slate-100 dark:bg-[#121A26] border-t border-slate-200 dark:border-white/[0.08] p-2.5 space-y-1.5">
                    <template x-for="(row, rIdx) in replyKeyboard" :key="rIdx">
                        <div class="grid gap-1.5" :style="`grid-template-columns: repeat(${row.length}, minmax(0, 1fr))`">
                            <template x-for="(btn, bIdx) in row" :key="bIdx">
                                <button type="button" @click="clickReplyBtn(btn)"
                                        class="px-3 py-2.5 rounded-xl bg-white hover:bg-indigo-50 dark:bg-[#1E293B] dark:hover:bg-[#26354B] border border-slate-200 dark:border-white/[0.08] text-xs font-medium text-slate-800 dark:text-slate-100 truncate transition cursor-pointer"
                                        x-text="btn.text"></button>
                            </template>
                        </div>
                    </template>
                </div>
            </template>

            {{-- نوار ارسال پیام --}}
            <form @submit.prevent="submit()" class="p-3 bg-white dark:bg-[#17212B] border-t border-slate-200 dark:border-white/[0.08] flex gap-2">
                <input type="text" x-model="inputText" :disabled="loading" placeholder="پیام یا دستور را بنویسید..." class="hb-input flex-1 py-2.5 text-sm">
                <button type="submit" :disabled="loading" class="hb-btn-primary px-5 py-2.5 text-sm shrink-0 disabled:opacity-50">
                    <x-hb-icon name="send" class="w-4 h-4" />
                    <span x-text="loading ? '...' : 'ارسال'">ارسال</span>
                </button>
            </form>
        </div>

        {{-- کنترل‌ها و Trace API --}}
        <div class="lg:col-span-5 space-y-4">
            <div class="hb-surface p-5 space-y-3.5 text-xs">
                <h2 class="font-bold text-sm flex items-center gap-2">
                    <x-hb-icon name="settings" class="w-4 h-4 text-indigo-500 dark:text-emerald-400" />
                    <span>تنظیمات شبیه‌ساز این ربات</span>
                </h2>
                <div class="grid grid-cols-2 gap-2 font-semibold">
                    <button type="button" @click="mode = 'sandbox'"
                            :class="mode === 'sandbox' ? 'bg-emerald-600 text-white shadow-md shadow-emerald-600/20' : 'bg-slate-100 dark:bg-white/[0.05] text-slate-700 dark:text-slate-300'"
                            class="py-2.5 rounded-xl transition cursor-pointer">شبیه‌ساز وب</button>
                    <button type="button" @click="if(canLive) mode = 'live'" :disabled="!canLive"
                            :class="mode === 'live' ? 'bg-rose-600 text-white shadow-md shadow-rose-600/20' : 'bg-slate-100 dark:bg-white/[0.05] text-slate-700 dark:text-slate-300 disabled:opacity-45'"
                            class="py-2.5 rounded-xl transition cursor-pointer">تلگرام واقعی</button>
                </div>
                <div>
                    <label class="block font-semibold mb-1.5">وضعیت عضویت کانال (Mock در حالت وب)</label>
                    <select x-model="fakeJoin" :disabled="mode === 'live'" class="hb-input py-2">
                        <option value="member">عضو کانال هست</option>
                        <option value="left">عضو نیست (تست قفل اجباری)</option>
                    </select>
                </div>
                <label x-show="mode === 'sandbox'" class="flex items-center gap-2 text-slate-500 dark:text-slate-400 cursor-pointer">
                    <input type="checkbox" x-model="dryRun" class="rounded accent-emerald-500">
                    <span>حالت Dry-Run (بدون تغییر آمار واقعی فایل‌ها)</span>
                </label>
            </div>

            <div class="hb-surface p-5">
                <h3 class="font-bold text-sm mb-3 flex items-center justify-between">
                    <span class="flex items-center gap-2">
                        <x-hb-icon name="bolt" class="w-4 h-4 text-emerald-500" />
                        <span>لاگ زنده فراخوانی‌های Bot API</span>
                    </span>
                    <span class="text-xs font-mono text-slate-400" x-text="traces.length + ' Trace'"></span>
                </h3>
                <div class="max-h-72 overflow-y-auto space-y-2 text-xs font-mono" dir="ltr">
                    <template x-if="traces.length === 0">
                        <div class="p-4 rounded-xl hb-subsurface text-center text-slate-400 font-sans" dir="rtl">
                            پس از ارسال دستور، جزئیات متدهای Telegram API در اینجا نمایش داده می‌شود.
                        </div>
                    </template>
                    <template x-for="(t, i) in traces" :key="i">
                        <div class="p-3 rounded-xl bg-slate-900 dark:bg-[#070B14] border border-slate-800 dark:border-white/[0.06] text-slate-100 space-y-1">
                            <div class="text-emerald-400 font-bold" x-text="t.method"></div>
                            <div class="text-slate-300 break-all leading-relaxed" x-text="JSON.stringify(t.params)"></div>
                        </div>
                    </template>
                </div>
            </div>
        </div>
    </div>

    <script>
        function childBotSim(cfg) {
            return {
                canLive: Boolean(cfg.canLive),
                mode: 'sandbox',
                dryRun: true,
                fakeJoin: 'member',
                inputText: '',
                loading: false,
                messages: [],
                replyKeyboard: [],
                traces: [],
                memberState: { coins: cfg.initialCoins },
                seq: 1,
                submit() {
                    const t = this.inputText.trim();
                    if (!t) return;
                    this.inputText = '';
                    this.sendText(t);
                },
                sendText(txt) {
                    this.messages.push({ id: this.seq++, side: 'out', text: txt, inlineRows: [] });
                    this.callSim({ input_type: 'text', text: txt });
                },
                clickReplyBtn(btn) {
                    if (btn.request_contact) {
                        this.messages.push({ id: this.seq++, side: 'out', text: 'ارسال شماره تماس (+989121234567)', inlineRows: [] });
                        this.callSim({ input_type: 'contact', phone_number: '+989121234567' });
                        return;
                    }
                    this.sendText(btn.text);
                },
                clickInline(btn) {
                    if (btn.url) {
                        if (/^(https?:\/\/|tg:\/\/)/i.test(btn.url)) window.open(btn.url, '_blank', 'noopener,noreferrer');
                        return;
                    }
                    if (btn.callback_data) {
                        this.messages.push({ id: this.seq++, side: 'out', text: btn.text, inlineRows: [] });
                        this.callSim({ input_type: 'callback', callback_data: btn.callback_data });
                    }
                },
                async resetSim() {
                    try {
                        const r = await fetch(cfg.resetUrl, { method: 'POST', headers: { 'X-CSRF-TOKEN': cfg.csrf, 'Accept': 'application/json' } });
                        if (r.ok) {
                            this.replyKeyboard = [];
                            this.messages.push({ id: this.seq++, side: 'in', text: 'مکالمه ریست شد.', inlineRows: [] });
                        } else {
                            this.messages.push({ id: this.seq++, side: 'in', badge: 'ERROR', text: 'خطا در ریست شبیه‌ساز.', inlineRows: [] });
                        }
                    } catch {
                        this.messages.push({ id: this.seq++, side: 'in', badge: 'ERROR', text: 'خطا در ارتباط با سرور.', inlineRows: [] });
                    }
                },
                async callSim(extra) {
                    this.loading = true;
                    try {
                        const r = await fetch(cfg.dispatchUrl, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf },
                            body: JSON.stringify({ mode: this.mode, dry_run: this.dryRun, fake_join: this.fakeJoin, ...extra }),
                        });
                        const ct = (r.headers.get('content-type') || '').toLowerCase();
                        const d = ct.includes('application/json') ? await r.json() : { ok: false, error: `پاسخ نامعتبر از سرور (HTTP ${r.status})` };
                        if (!r.ok || !d.ok) {
                            this.messages.push({ id: this.seq++, side: 'in', badge: 'ERROR', text: d.error || d.message || 'خطا', inlineRows: [] });
                            return;
                        }
                        if (d.member_state) this.memberState = d.member_state;
                        this.traces = [...(d.calls || []), ...this.traces].slice(0, 30);
                        for (const c of (d.calls || [])) {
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
                                this.messages.push({ id: this.seq++, side: 'in', badge: c.method === 'editMessageText' ? 'editMessageText' : null, text: p.text || '', inlineRows });
                            } else if (['sendDocument', 'sendPhoto', 'sendVideo', 'sendAudio', 'sendVoice', 'sendAnimation', 'sendSticker', 'sendVideoNote'].includes(c.method)) {
                                const badge = c.method + (p.file_name ? ': ' + p.file_name : '');
                                this.messages.push({ id: this.seq++, side: 'in', badge, text: p.caption || 'رسانه ارسال شد.', inlineRows });
                            } else if (c.method === 'answerCallbackQuery' && p.text) {
                                this.messages.push({ id: this.seq++, side: 'in', badge: p.show_alert ? 'Alert' : 'Toast', text: p.text, inlineRows: [] });
                            }
                        }
                    } catch {
                        this.messages.push({ id: this.seq++, side: 'in', badge: 'ERROR', text: 'خطا در برقراری ارتباط با سرور شبیه‌ساز.', inlineRows: [] });
                    } finally {
                        this.loading = false;
                        this.$nextTick(() => {
                            if (this.$refs.chatBox) this.$refs.chatBox.scrollTop = this.$refs.chatBox.scrollHeight;
                        });
                    }
                }
            };
        }
    </script>
@endsection
