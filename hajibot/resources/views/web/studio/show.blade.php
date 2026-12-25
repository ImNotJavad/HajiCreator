@extends('layouts.app')

@section('title', 'مدیریت ربات ' . $bot->name . ' — ' . config('hajibot.site.name'))

@section('content')
    <div class="flex flex-wrap items-center justify-between gap-4 mb-6">
        <div>
            <a href="{{ route('studio.index') }}" class="text-xs font-semibold text-indigo-600 dark:text-emerald-400 hover:underline">→ بازگشت به ربات‌های من</a>
            <div class="flex flex-wrap items-center gap-2.5 mt-1.5">
                <h1 class="text-2xl font-extrabold flex items-center gap-2">
                    <x-hb-icon name="bot" class="w-6 h-6 text-indigo-500 dark:text-emerald-400" />
                    <span>{{ $bot->name }}</span>
                </h1>
                <span dir="ltr" class="px-2.5 py-0.5 rounded-lg bg-slate-100 dark:bg-white/[0.06] border border-slate-200 dark:border-white/10 text-xs font-mono text-slate-500 dark:text-slate-300">
                    {{ '@' . $bot->username }}
                </span>
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-xs">
            @if(! $bot->is_sandbox)
                <form method="POST" action="{{ route('studio.bots.sync', $bot) }}">@csrf
                    <button type="submit" class="hb-btn-emerald text-xs px-3.5 py-2">
                        <x-hb-icon name="refresh" class="w-3.5 h-3.5" />
                        <span>همگام‌سازی وب‌هوک و دستورات</span>
                    </button>
                </form>
            @endif
            <a href="{{ route('studio.bots.simulator', $bot) }}" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-bold shadow-lg shadow-sky-600/20 transition">
                <x-hb-icon name="play" class="w-4 h-4" />
                <span>تست لایو ربات در مرورگر</span>
            </a>
        </div>
    </div>

    <div x-data="{
             tab: @js(request()->has('member_q') ? 'crm' : ''),
             viewMode: 'list',
             init() {
                 const allowed = ['menus', 'crm', 'files', 'moderation', 'database', 'settings'];
                 const qTab = new URLSearchParams(window.location.search).get('tab');
                 const saved = window.hbSafeStorageGet ? window.hbSafeStorageGet('hb_studio_tab_{{ $bot->id }}', '') : '';
                 if (!this.tab) {
                     this.tab = allowed.includes(qTab) ? qTab : (allowed.includes(saved) ? saved : 'menus');
                 }
                 this.$watch('tab', (v) => {
                     if (window.hbSafeStorageSet) window.hbSafeStorageSet('hb_studio_tab_{{ $bot->id }}', v);
                 });
             }
         }" class="space-y-6">
        <div class="flex flex-wrap gap-2 border-b border-slate-200 dark:border-white/[0.08] pb-3 text-xs font-semibold">
            <button type="button" @click="tab = 'menus'"
                    :class="tab === 'menus' ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/25' : 'bg-white dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-white/10 hover:bg-slate-50 dark:hover:bg-white/[0.08]'"
                    class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl transition cursor-pointer">
                <x-hb-icon name="studio" class="w-4 h-4" />
                <span>منوساز تو در تو و دستورات ({{ $nodes->count() }})</span>
            </button>
            <button type="button" @click="tab = 'crm'"
                    :class="tab === 'crm' ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/25' : 'bg-white dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-white/10 hover:bg-slate-50 dark:hover:bg-white/[0.08]'"
                    class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl transition cursor-pointer">
                <x-hb-icon name="users" class="w-4 h-4" />
                <span>اعضا، همگانی و پشتیبانی ({{ $bot->members_count }})</span>
                @if($unreadSupportCount > 0)
                    <span class="px-1.5 py-0.5 rounded-full bg-rose-500 text-white text-[10px] font-bold">{{ $unreadSupportCount }}</span>
                @endif
            </button>
            <button type="button" @click="tab = 'files'"
                    :class="tab === 'files' ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/25' : 'bg-white dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-white/10 hover:bg-slate-50 dark:hover:bg-white/[0.08]'"
                    class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl transition cursor-pointer">
                <x-hb-icon name="files" class="w-4 h-4" />
                <span>فایل‌ها و قفل عضویت ({{ $bundles->count() }} / {{ $locks->count() }})</span>
            </button>
            <button type="button" @click="tab = 'moderation'"
                    :class="tab === 'moderation' ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/25' : 'bg-white dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-white/10 hover:bg-slate-50 dark:hover:bg-white/[0.08]'"
                    class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl transition cursor-pointer">
                <x-hb-icon name="shield" class="w-4 h-4" />
                <span>امنیت، گروه و فیلتر متن ({{ $textRules->count() }})</span>
            </button>
            <button type="button" @click="tab = 'database'"
                    :class="tab === 'database' ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/25' : 'bg-white dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-white/10 hover:bg-slate-50 dark:hover:bg-white/[0.08]'"
                    class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl transition cursor-pointer">
                <x-hb-icon name="database" class="w-4 h-4" />
                <span>دیتابیس سفارشی و ایردراپ ({{ $kvEntries->count() }})</span>
            </button>
            <button type="button" @click="tab = 'settings'"
                    :class="tab === 'settings' ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/25' : 'bg-white dark:bg-white/[0.04] text-slate-600 dark:text-slate-300 border border-slate-200 dark:border-white/10 hover:bg-slate-50 dark:hover:bg-white/[0.08]'"
                    class="inline-flex items-center gap-1.5 px-4 py-2.5 rounded-xl transition cursor-pointer">
                <x-hb-icon name="settings" class="w-4 h-4" />
                <span>تنظیمات، نمودار، کد رونوشت و فروش</span>
            </button>
        </div>

        {{-- تب منوساز درختی تو در تو --}}
        <div x-show="tab === 'menus'" class="grid lg:grid-cols-12 gap-6 items-start">
            <form method="POST" action="{{ route('studio.bots.nodes.store', $bot) }}"
                  class="lg:col-span-5 hb-surface p-5 space-y-3.5 text-xs"
                  x-data="{ nodeType: 'message', displayMode: 'reply' }">
                @csrf
                <h2 class="font-bold text-sm border-b border-slate-100 dark:border-white/[0.06] pb-2.5">+ افزودن دکمه، زیرمنو یا دستور</h2>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold mb-1">والد (مسیر نمایش)</label>
                        <select name="parent_id" class="hb-input py-2">
                            <option value="">منوی اصلی (ریشه)</option>
                            @foreach($submenus as $sm)
                                <option value="{{ $sm->id }}">↳ داخل: {{ $sm->title }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">نوع نمایش</label>
                        <select name="display_mode" x-model="displayMode" class="hb-input py-2">
                            <option value="reply">دکمه کیبورد پایین (Reply)</option>
                            <option value="inline">دکمه شیشه‌ای زیر پیام (Inline)</option>
                        </select>
                    </div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold mb-1">عنوان دکمه / دستور</label>
                        <input type="text" name="title" required placeholder="مثلاً: دانلود VIP" class="hb-input py-2">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">عملکرد (Action)</label>
                        <select name="node_type" x-model="nodeType" class="hb-input py-2">
                            <option value="message">ارسال پیام متنی</option>
                            <option value="submenu">باز کردن زیرمنو (تو در تو)</option>
                            <option value="bundle">ارسال بسته فایل</option>
                            <option value="url">لینک (URL)</option>
                            <option value="command">دستور اسلش (/command)</option>
                            <option value="keyword">پاسخ کلیدواژه</option>
                            <option value="coins">کیف پول سکه و معرفی</option>
                            <option value="wheel">گردونه شانس</option>
                            <option value="support">پشتیبانی (ارسال پیام به مدیر)</option>
                            <option value="rss">خبرخوان RSS (XML)</option>
                            <option value="api">وب‌سرویس خارجی (API)</option>
                            <option value="leaderboard">جدول برترین‌ها (Leaderboard)</option>
                            <option value="chart">ارسال تصویر نمودار آمار PNG</option>
                            <option value="channel_search">جستجو در کانال تلگرام</option>
                            <option value="utility">ابزارهای هوشمند (کد ملی/فونت/نوروز)</option>
                            <option value="wallet">ثبت کیف پول (ایردراپ)</option>
                            <option value="withdraw">درخواست برداشت (ایردراپ)</option>
                            <option value="db_inc">افزایش/ثبت در دیتابیس سفارشی</option>
                            <option value="ai_chat">دستیار هوشمند (AI • Gemini)</option>
                        </select>
                    </div>
                </div>

                <div x-show="nodeType === 'ai_chat'" x-cloak class="p-3.5 hb-subsurface space-y-2.5 border border-indigo-400/25">
                    <div class="font-bold text-indigo-600 dark:text-emerald-400 flex items-center justify-between">
                        <span>تنظیمات دستیار هوشمند (Gemini AI)</span>
                        <span class="text-[11px] font-normal text-slate-400">
                            {{ $hasCustomAiKey ? 'کلید اختصاصی فعال' : ($hasGlobalAiKey ? 'کلید سرور فعال' : 'حالت شبیه‌ساز وب') }}
                        </span>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">مدل هوش مصنوعی</label>
                        <select name="ai_model" class="hb-input py-2">
                            @foreach($aiModels as $modelId => $modelLabel)
                                <option value="{{ $modelId }}">{{ $modelLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">پرامپت سیستم / شخصیت ربات</label>
                        <textarea name="ai_system_prompt" rows="2" placeholder="مثلاً: تو پشتیبان فروشگاه هستی و مودبانه به سوالات خریداران پاسخ می‌دهی." class="hb-input py-2"></textarea>
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <div>
                            <label class="block font-semibold mb-1">حداکثر توکن پاسخ</label>
                            <input type="number" name="ai_max_tokens" value="900" min="128" max="4096" dir="ltr" class="hb-input py-2">
                        </div>
                        <div>
                            <label class="block font-semibold mb-1">سکه هر سوال (اختیاری)</label>
                            <input type="number" name="ai_turn_cost" value="0" min="0" max="10000" dir="ltr" class="hb-input py-2">
                        </div>
                    </div>
                    <label class="flex items-center gap-2 cursor-pointer text-slate-600 dark:text-slate-300">
                        <input type="checkbox" name="ai_single_turn" value="1" class="rounded accent-indigo-500">
                        <span>حالت تک‌پاسخی بدون حفظ تاریخچه مکالمه قبلی</span>
                    </label>
                </div>

                <div x-show="['command', 'keyword', 'channel_search', 'db_inc'].includes(nodeType)">
                    <label class="block font-semibold mb-1"
                           x-text="nodeType === 'command' ? 'نام دستور انگلیسی (بدون /)' : (nodeType === 'channel_search' ? 'یوزرنیم کانال برای جستجو (@ch)' : (nodeType === 'db_inc' ? 'نام کلید دیتابیس (انگلیسی مثل POINTS)' : 'کلمه کلیدی داخل متن'))"></label>
                    <input type="text" name="trigger_value" dir="ltr" placeholder="help یا POINTS یا @channel" class="hb-input py-2">
                </div>

                <div x-show="nodeType === 'db_inc'" class="grid grid-cols-2 gap-2">
                    <div>
                        <label class="block font-semibold mb-1">دامنه دیتابیس</label>
                        <select name="payload_scope" class="hb-input py-2">
                            <option value="score">امتیازی کاربر</option>
                            <option value="member">متنی/عددی کاربر</option>
                            <option value="global">کلی ربات</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">مقدار افزایش (Delta)</label>
                        <input type="number" name="payload_delta" value="1" dir="ltr" class="hb-input py-2">
                    </div>
                </div>

                <div x-show="nodeType === 'leaderboard'">
                    <label class="block font-semibold mb-1">مبنای رتبه‌بندی</label>
                    <select name="payload_metric" class="hb-input py-2">
                        <option value="coins">تعداد سکه</option>
                        <option value="score">امتیاز دیتابیس (score)</option>
                    </select>
                </div>

                <div x-show="nodeType === 'bundle'">
                    <label class="block font-semibold mb-1">انتخاب بسته فایل</label>
                    <select name="bundle_id" class="hb-input py-2">
                        <option value="">انتخاب کنید...</option>
                        @foreach($bundles as $b)
                            <option value="{{ $b->id }}">#{{ $b->code }} — {{ $b->displayTitle() }}</option>
                        @endforeach
                    </select>
                </div>

                <div x-show="['url', 'rss', 'api'].includes(nodeType)">
                    <label class="block font-semibold mb-1" x-text="nodeType === 'rss' ? 'آدرس فید XML / RSS' : (nodeType === 'api' ? 'آدرس وب‌سرویس API (http/https)' : 'لینک مقصد (https:// یا tg://)')"></label>
                    <input type="url" name="url" dir="ltr" placeholder="https://example.com/feed.xml" class="hb-input py-2">
                </div>

                <div>
                    <label class="block font-semibold mb-1">متن پاسخ <span dir="ltr" class="font-mono text-slate-400">({NAME} {COIN} {SCORE} {WALLET} {GETDB_KEY} {TOP})</span></label>
                    <textarea name="response_text" rows="3" class="hb-input py-2"></textarea>
                </div>

                <div class="grid grid-cols-3 gap-2">
                    <div>
                        <label class="block font-semibold mb-1">قفل چنل دکمه</label>
                        <input type="text" name="required_channel" dir="ltr" placeholder="@ch" class="hb-input py-2 px-2.5">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">هزینه سکه</label>
                        <input type="number" name="coin_cost" value="0" min="0" dir="ltr" class="hb-input py-2 px-2.5">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">ردیف نمایش</label>
                        <input type="number" name="row_order" value="0" min="0" dir="ltr" class="hb-input py-2 px-2.5">
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-2">
                    <div>
                        <label class="block font-semibold mb-1">قفل رمز دکمه</label>
                        <input type="text" name="lock_code" dir="ltr" placeholder="اختیاری" class="hb-input py-2 px-2.5">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">سقف کلیک/نفر</label>
                        <input type="number" name="max_clicks" min="1" dir="ltr" placeholder="نامحدود" class="hb-input py-2 px-2.5">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">تاریخ انقضا</label>
                        <input type="datetime-local" name="expires_at" dir="ltr" class="hb-input py-2 px-2">
                    </div>
                </div>

                <label x-show="displayMode === 'inline'" class="flex items-center gap-2 cursor-pointer">
                    <input type="checkbox" name="auto_edit" value="1" class="rounded accent-indigo-500">
                    <span>اتوادیت پیام قبلی (بدون شلوغ کردن چت)</span>
                </label>

                <button type="submit" class="hb-btn-primary w-full py-2.5">
                    + افزودن گره
                </button>
            </form>

            <div class="lg:col-span-7 hb-surface p-5">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
                    <h2 class="font-bold text-sm">نقشه منوها و دستورات ربات</h2>
                    <div class="flex items-center gap-1.5 text-xs">
                        <button type="button" @click="viewMode = 'list'"
                                :class="viewMode === 'list' ? 'bg-indigo-600 text-white' : 'bg-slate-100 dark:bg-white/[0.06] text-slate-600 dark:text-slate-300'"
                                class="px-3 py-1.5 rounded-lg font-medium transition cursor-pointer">
                            نمای ویرایشی
                        </button>
                        <button type="button" @click="viewMode = 'tree'"
                                :class="viewMode === 'tree' ? 'bg-indigo-600 text-white' : 'bg-slate-100 dark:bg-white/[0.06] text-slate-600 dark:text-slate-300'"
                                class="px-3 py-1.5 rounded-lg font-medium transition cursor-pointer">
                            نمای درختی
                        </button>
                    </div>
                </div>

                {{-- نمای لیستی به‌همراه ویرایش کامل، توقف و کپی --}}
                <div x-show="viewMode === 'list'" class="space-y-2.5">
                    @forelse($nodes as $node)
                        @php $np = is_array($node->payload_json) ? $node->payload_json : []; @endphp
                        <div class="rounded-xl border border-slate-200 dark:border-white/[0.08] p-3.5 {{ $node->parent_id ? 'mr-6 bg-slate-50 dark:bg-white/[0.03]' : 'bg-white dark:bg-[#0B1222]' }} {{ ! $node->is_active ? 'opacity-65' : '' }}">
                            <div class="flex flex-wrap items-center justify-between gap-3">
                                <div class="text-xs space-y-1.5 min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <strong class="text-sm">{{ $node->title }}</strong>
                                        <span class="px-2 py-0.5 rounded-md bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 font-medium">{{ $node->typeLabel() }}</span>
                                        <span dir="ltr" class="px-2 py-0.5 rounded-md bg-slate-100 dark:bg-white/[0.06] font-mono">{{ $node->display_mode }}</span>
                                        @if(! $node->is_active)
                                            <span class="px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300 font-semibold">متوقف</span>
                                        @endif
                                        @if($node->required_channel)
                                            <span dir="ltr" class="px-2 py-0.5 rounded-md bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300 font-mono">{{ $node->required_channel }}</span>
                                        @endif
                                        @if($node->coin_cost > 0)
                                            <span class="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300 font-semibold">{{ $node->coin_cost }} سکه</span>
                                        @endif
                                        @if($node->lock_code)
                                            <span class="px-2 py-0.5 rounded-md bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300">رمزدار</span>
                                        @endif
                                        @if($node->max_clicks)
                                            <span class="px-2 py-0.5 rounded-md bg-purple-50 text-purple-700 dark:bg-purple-500/15 dark:text-purple-300">{{ $node->clicks_count }}/{{ $node->max_clicks }}</span>
                                        @endif
                                        @if($node->auto_edit)
                                            <span class="px-2 py-0.5 rounded-md bg-sky-50 text-sky-700 dark:bg-sky-500/15 dark:text-sky-300">اتوادیت</span>
                                        @endif
                                    </div>
                                    @if($node->response_text)
                                        <div class="text-slate-500 dark:text-slate-400 line-clamp-1">{{ $node->response_text }}</div>
                                    @endif
                                </div>

                                <div class="flex flex-wrap items-center gap-1.5 text-xs shrink-0">
                                    <form method="POST" action="{{ route('studio.bots.nodes.toggle', [$bot, $node]) }}">@csrf
                                        <button type="submit" class="hb-btn-ghost px-2.5 py-1 text-xs">{{ $node->is_active ? 'توقف' : 'فعال' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('studio.bots.nodes.duplicate', [$bot, $node]) }}">@csrf
                                        <button type="submit" class="hb-btn-ghost px-2.5 py-1 text-xs">کپی</button>
                                    </form>
                                    <form method="POST" action="{{ route('studio.bots.nodes.destroy', [$bot, $node]) }}" onsubmit="return confirm('این گره حذف شود؟')">@csrf @method('DELETE')
                                        <button type="submit" class="px-2.5 py-1 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 cursor-pointer">حذف</button>
                                    </form>
                                </div>
                            </div>

                            <details class="mt-2.5 pt-2 border-t border-slate-100 dark:border-white/[0.06]">
                                <summary class="text-xs font-semibold text-indigo-600 dark:text-emerald-400 select-none">ویرایش کامل گره</summary>
                                <form method="POST" action="{{ route('studio.bots.nodes.update', [$bot, $node]) }}" class="mt-3 space-y-2.5 text-xs" x-data="{ editType: @js($node->node_type) }">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="is_active_edit" value="1">
                                    <div class="grid sm:grid-cols-2 gap-2">
                                        <div>
                                            <label class="block text-[11px] text-slate-400 mb-1">عنوان</label>
                                            <input type="text" name="title" value="{{ $node->title }}" required class="hb-input py-1.5 text-xs">
                                        </div>
                                        <div>
                                            <label class="block text-[11px] text-slate-400 mb-1">والد</label>
                                            <select name="parent_id" class="hb-input py-1.5 text-xs">
                                                <option value="">منوی اصلی (ریشه)</option>
                                                @foreach($submenus as $sm)
                                                    @if($sm->id !== $node->id)
                                                        <option value="{{ $sm->id }}" @selected($node->parent_id === $sm->id)>↳ {{ $sm->title }}</option>
                                                    @endif
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>
                                    <div class="grid sm:grid-cols-3 gap-2">
                                        <div>
                                            <label class="block text-[11px] text-slate-400 mb-1">عملکرد</label>
                                            <select name="node_type" x-model="editType" class="hb-input py-1.5 text-xs">
                                                @foreach(['submenu' => 'زیرمنو', 'message' => 'پیام متنی', 'bundle' => 'ارسال فایل', 'url' => 'لینک', 'command' => 'دستور /', 'keyword' => 'کلیدواژه', 'coins' => 'سکه', 'wheel' => 'گردونه', 'support' => 'پشتیبانی', 'rss' => 'RSS', 'api' => 'API', 'leaderboard' => 'برترین‌ها', 'chart' => 'نمودار', 'channel_search' => 'جستجوی کانال', 'utility' => 'ابزارها', 'wallet' => 'ولت', 'withdraw' => 'برداشت', 'db_inc' => 'دیتابیس', 'ai_chat' => 'دستیار AI'] as $tk => $tv)
                                                    <option value="{{ $tk }}" @selected($node->node_type === $tk)>{{ $tv }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div>
                                            <label class="block text-[11px] text-slate-400 mb-1">نمایش</label>
                                            <select name="display_mode" class="hb-input py-1.5 text-xs">
                                                <option value="reply" @selected($node->display_mode === 'reply')>Reply</option>
                                                <option value="inline" @selected($node->display_mode === 'inline')>Inline</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label class="block text-[11px] text-slate-400 mb-1">محرک / کلید</label>
                                            <input type="text" name="trigger_value" value="{{ $node->trigger_value }}" dir="ltr" class="hb-input py-1.5 text-xs font-mono">
                                        </div>
                                    </div>
                                    <div x-show="editType === 'ai_chat'" class="p-2.5 rounded-lg bg-indigo-50/60 dark:bg-indigo-500/10 border border-indigo-200 dark:border-indigo-400/20 space-y-2">
                                        <div class="grid sm:grid-cols-3 gap-2">
                                            <select name="ai_model" class="hb-input py-1.5 text-xs">
                                                @foreach($aiModels as $mid => $mlab)
                                                    <option value="{{ $mid }}" @selected(($np['ai_model'] ?? 'gemini-4-hydrogen') === $mid)>{{ $mlab }}</option>
                                                @endforeach
                                            </select>
                                            <input type="number" name="ai_max_tokens" value="{{ $np['ai_max_tokens'] ?? 900 }}" min="128" max="4096" dir="ltr" placeholder="توکن" class="hb-input py-1.5 text-xs">
                                            <input type="number" name="ai_turn_cost" value="{{ $np['ai_turn_cost'] ?? 0 }}" min="0" dir="ltr" placeholder="سکه هر سوال" class="hb-input py-1.5 text-xs">
                                        </div>
                                        <textarea name="ai_system_prompt" rows="2" placeholder="پرامپت سیستم هوش مصنوعی..." class="hb-input py-1.5 text-xs">{{ $np['ai_system_prompt'] ?? '' }}</textarea>
                                        <input type="hidden" name="ai_single_turn" value="0">
                                        <label class="flex items-center gap-1.5 cursor-pointer text-[11px]">
                                            <input type="checkbox" name="ai_single_turn" value="1" @checked(! empty($np['ai_single_turn'])) class="rounded accent-indigo-500">
                                            <span>تک‌پاسخی بدون حفظ تاریخچه</span>
                                        </label>
                                    </div>
                                    <div x-show="editType === 'db_inc'" class="grid grid-cols-2 gap-2">
                                        <select name="payload_scope" class="hb-input py-1.5 text-xs">
                                            <option value="score" @selected(($np['scope'] ?? 'score') === 'score')>امتیازی کاربر</option>
                                            <option value="member" @selected(($np['scope'] ?? 'score') === 'member')>متنی/عددی کاربر</option>
                                            <option value="global" @selected(($np['scope'] ?? 'score') === 'global')>کلی ربات</option>
                                        </select>
                                        <input type="number" name="payload_delta" value="{{ $np['delta'] ?? 1 }}" dir="ltr" placeholder="مقدار افزایش" class="hb-input py-1.5 text-xs">
                                    </div>
                                    <div x-show="editType === 'leaderboard'">
                                        <select name="payload_metric" class="hb-input py-1.5 text-xs">
                                            <option value="coins" @selected(($np['metric'] ?? 'coins') === 'coins')>تعداد سکه</option>
                                            <option value="score" @selected(($np['metric'] ?? 'coins') === 'score')>امتیاز دیتابیس (score)</option>
                                        </select>
                                    </div>
                                    <div x-show="editType === 'bundle'">
                                        <select name="bundle_id" class="hb-input py-1.5 text-xs">
                                            <option value="">انتخاب بسته فایل...</option>
                                            @foreach($bundles as $b)
                                                <option value="{{ $b->id }}" @selected($node->bundle_id === $b->id)>#{{ $b->code }} — {{ $b->displayTitle() }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                    <div x-show="['url', 'rss', 'api'].includes(editType)">
                                        <input type="url" name="url" value="{{ $node->url }}" dir="ltr" placeholder="https://..." class="hb-input py-1.5 text-xs">
                                    </div>
                                    <textarea name="response_text" rows="2" placeholder="متن پاسخ..." class="hb-input py-1.5 text-xs">{{ $node->response_text }}</textarea>
                                    <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
                                        <input type="text" name="required_channel" value="{{ $node->required_channel }}" dir="ltr" placeholder="چنل قفل" class="hb-input py-1.5 text-xs">
                                        <input type="number" name="coin_cost" value="{{ $node->coin_cost }}" min="0" dir="ltr" placeholder="سکه" class="hb-input py-1.5 text-xs">
                                        <input type="text" name="lock_code" value="{{ $node->lock_code }}" dir="ltr" placeholder="رمز" class="hb-input py-1.5 text-xs">
                                        <input type="number" name="max_clicks" value="{{ $node->max_clicks }}" min="1" dir="ltr" placeholder="سقف کلیک" class="hb-input py-1.5 text-xs">
                                        <input type="number" name="row_order" value="{{ $node->row_order }}" min="0" dir="ltr" placeholder="ردیف" class="hb-input py-1.5 text-xs">
                                        <input type="number" name="col_order" value="{{ $node->col_order }}" min="0" dir="ltr" placeholder="ستون" class="hb-input py-1.5 text-xs">
                                        <input type="datetime-local" name="expires_at" value="{{ $node->expires_at?->format('Y-m-d\TH:i') }}" dir="ltr" class="hb-input py-1.5 text-xs sm:col-span-2">
                                    </div>
                                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                                        <div class="flex items-center gap-3">
                                            <input type="hidden" name="auto_edit" value="0">
                                            <label class="flex items-center gap-1 cursor-pointer">
                                                <input type="checkbox" name="auto_edit" value="1" @checked($node->auto_edit) class="rounded accent-indigo-500">
                                                <span>اتوادیت</span>
                                            </label>
                                            <input type="hidden" name="is_active" value="0">
                                            <label class="flex items-center gap-1 cursor-pointer">
                                                <input type="checkbox" name="is_active" value="1" @checked($node->is_active) class="rounded accent-emerald-500">
                                                <span>فعال</span>
                                            </label>
                                        </div>
                                        <button type="submit" class="hb-btn-primary px-3.5 py-1.5 text-xs">ذخیره تغییرات</button>
                                    </div>
                                </form>
                            </details>
                        </div>
                    @empty
                        <p class="text-xs text-slate-400 text-center py-8">هنوز هیچ دکمه یا دستوری تعریف نشده است.</p>
                    @endforelse
                </div>

                {{-- نمای درختی سلسله‌مراتبی --}}
                <div x-show="viewMode === 'tree'" x-cloak class="space-y-3">
                    @php
                        $rootMenuNodes = $nodes->whereNull('parent_id')->whereNotIn('node_type', ['command', 'keyword'])->values();
                        $triggerNodes = $nodes->whereIn('node_type', ['command', 'keyword'])->values();
                    @endphp
                    @forelse($rootMenuNodes as $rootNode)
                        @include('web.studio.partials.node-tree-branch', ['node' => $rootNode, 'allNodes' => $nodes, 'depth' => 0])
                    @empty
                        <p class="text-xs text-slate-400 text-center py-6">منویی در ریشه ربات تعریف نشده است.</p>
                    @endforelse

                    @if($triggerNodes->isNotEmpty())
                        <div class="pt-3 border-t border-slate-100 dark:border-white/[0.06] space-y-2">
                            <div class="text-xs font-bold text-slate-500 dark:text-slate-400">دستورات و کلیدواژه‌های سراسری:</div>
                            <div class="flex flex-wrap gap-2">
                                @foreach($triggerNodes as $tn)
                                    <span class="px-2.5 py-1 rounded-lg hb-subsurface text-xs">
                                        <code dir="ltr" class="font-mono text-indigo-500 dark:text-emerald-400">{{ $tn->node_type === 'command' ? '/'.$tn->trigger_value : $tn->trigger_value }}</code>
                                        — {{ $tn->title }}
                                    </span>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- تب اعضا، پیام همگانی و صندوق پشتیبانی ربات --}}
        <div x-show="tab === 'crm'" x-cloak class="grid lg:grid-cols-12 gap-6 items-start">
            <div class="lg:col-span-5 space-y-6">
                {{-- ارسال همگانی اختصاصی ربات --}}
                <div class="hb-surface p-5 space-y-4 text-xs">
                    <form method="POST" action="{{ route('studio.bots.broadcasts.store', $bot) }}" class="space-y-3.5">
                        @csrf
                        <h2 class="font-bold text-sm flex items-center gap-2 border-b border-slate-100 dark:border-white/[0.06] pb-2.5">
                            <x-hb-icon name="megaphone" class="w-4 h-4 text-emerald-500" />
                            <span>ارسال پیام همگانی به اعضای این ربات</span>
                        </h2>
                        <div>
                            <label class="block font-semibold mb-1">جامعه هدف</label>
                            <select name="audience" class="hb-input py-2">
                                <option value="all">همه اعضای فعال (غیرمسدود)</option>
                                <option value="verified">فقط اعضای تاییدشده (شماره / کپچا)</option>
                                <option value="with_coins">اعضای دارای سکه (&gt; 0)</option>
                            </select>
                        </div>
                        <div>
                            <label class="block font-semibold mb-1">متن پیام همگانی (پشتیبانی از HTML تلگرام)</label>
                            <textarea name="message_text" rows="3" required placeholder="سلام همراهان عزیز..." class="hb-input py-2"></textarea>
                        </div>
                        <div class="grid grid-cols-2 gap-2">
                            <input type="text" name="button_text" placeholder="عنوان دکمه شیشه‌ای (اختیاری)" class="hb-input py-2">
                            <input type="url" name="button_url" dir="ltr" placeholder="https://t.me/..." class="hb-input py-2">
                        </div>
                        <button type="submit" class="hb-btn-emerald w-full py-2.5">
                            ارسال به اعضای ربات
                        </button>
                    </form>

                    @if($broadcasts->isNotEmpty())
                        <div class="pt-3 border-t border-slate-100 dark:border-white/[0.06] space-y-2.5">
                            <div class="font-semibold text-slate-500 dark:text-slate-400">ارسال‌های اخیر:</div>
                            @foreach($broadcasts as $bc)
                                <div class="p-2.5 hb-subsurface space-y-1.5"
                                     x-data="{
                                         status: @js($bc->status),
                                         statusLabel: @js($bc->statusLabel()),
                                         ok: {{ (int) $bc->ok_count }},
                                         fail: {{ (int) $bc->fail_count }},
                                         total: {{ (int) $bc->total_targets }},
                                         percent: {{ (int) $bc->progressPercent() }},
                                         timer: null,
                                         init() {
                                             if (['pending', 'running'].includes(this.status)) {
                                                 this.timer = setInterval(() => this.poll(), 3000);
                                             }
                                         },
                                         destroy() {
                                             if (this.timer) { clearInterval(this.timer); this.timer = null; }
                                         },
                                         async poll() {
                                             try {
                                                 const r = await fetch(@js(route('studio.bots.broadcasts.status', [$bot, $bc])), { headers: { 'Accept': 'application/json' } });
                                                 if (!r.ok) return;
                                                 const ct = r.headers.get('content-type') || '';
                                                 if (!ct.includes('application/json')) return;
                                                 const d = await r.json();
                                                 this.status = d.status || this.status;
                                                 this.statusLabel = d.status_label || this.statusLabel;
                                                 this.ok = d.ok_count ?? this.ok;
                                                 this.fail = d.fail_count ?? this.fail;
                                                 this.total = d.total_targets ?? this.total;
                                                 this.percent = d.percent ?? this.percent;
                                                 if (!['pending', 'running'].includes(this.status)) this.destroy();
                                             } catch (_) {}
                                         }
                                     }">
                                    <div class="flex items-center justify-between gap-2">
                                        <div class="min-w-0">
                                            <div class="font-medium truncate">{{ $bc->message_text }}</div>
                                            <div class="text-[11px] text-slate-400">{{ $bc->audienceLabel() }} • <span x-text="statusLabel"></span></div>
                                        </div>
                                        <span dir="ltr" class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 font-mono shrink-0">
                                            <span x-text="ok"></span>/<span x-text="total"></span><template x-if="fail > 0"><span class="text-rose-500"> (<span x-text="fail"></span>×)</span></template>
                                        </span>
                                    </div>
                                    <div class="h-1.5 rounded-full bg-slate-200 dark:bg-white/10 overflow-hidden">
                                        <div class="h-full bg-emerald-500 transition-all duration-300" :style="`width: ${percent}%`"></div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                {{-- صندوق پیام‌های پشتیبانی ربات --}}
                <div class="hb-surface p-5 space-y-3 text-xs">
                    <h2 class="font-bold text-sm flex items-center justify-between border-b border-slate-100 dark:border-white/[0.06] pb-2.5">
                        <span>صندوق پیام‌های پشتیبانی</span>
                        @if($unreadSupportCount > 0)
                            <span class="px-2 py-0.5 rounded-full bg-rose-500/15 text-rose-600 dark:text-rose-300">{{ $unreadSupportCount }} خوانده‌نشده</span>
                        @endif
                    </h2>
                    <div class="space-y-3 max-h-96 overflow-y-auto">
                        @forelse($supportMessages as $smg)
                            <div class="p-3 rounded-xl border {{ $smg->sender_role === 'owner' ? 'border-emerald-300/40 bg-emerald-50/60 dark:bg-emerald-500/10' : 'border-slate-200 dark:border-white/[0.08] hb-subsurface' }} space-y-2">
                                <div class="flex items-center justify-between">
                                    <span class="font-bold">
                                        {{ $smg->sender_role === 'owner' ? 'پاسخ شما' : ($smg->member?->name ?? 'کاربر') }}
                                        @if($smg->sender_role === 'member' && $smg->member)
                                            <span dir="ltr" class="font-mono text-[11px] text-slate-400">({{ $smg->member->user_telegram_id }})</span>
                                        @endif
                                    </span>
                                    <span dir="ltr" class="text-[11px] text-slate-400">{{ $smg->created_at?->format('m/d H:i') }}</span>
                                </div>
                                <div class="text-slate-700 dark:text-slate-200 leading-relaxed whitespace-pre-line">{{ $smg->body }}</div>
                                @if($smg->sender_role === 'member')
                                    <form method="POST" action="{{ route('studio.bots.support.reply', [$bot, $smg]) }}" class="flex gap-1.5 pt-1">
                                        @csrf
                                        <input type="text" name="reply_text" required placeholder="پاسخ به این کاربر..." class="hb-input flex-1 py-1.5 text-xs">
                                        <button type="submit" class="hb-btn-primary px-3 py-1.5 text-xs shrink-0">ارسال</button>
                                    </form>
                                @endif
                            </div>
                        @empty
                            <p class="text-slate-400 text-center py-6">هنوز پیام پشتیبانی در این ربات ثبت نشده است.</p>
                        @endforelse
                    </div>
                </div>
            </div>

            {{-- جدول اعضای ربات --}}
            <div class="lg:col-span-7 hb-surface p-5 space-y-4 text-xs">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-bold text-sm">اعضای ربات ({{ $bot->members_count }})</h2>
                    <form method="GET" action="{{ route('studio.bots.show', $bot) }}" class="flex gap-2">
                        <input type="text" name="member_q" value="{{ $memberSearch }}" placeholder="نام، یوزرنیم یا آیدی..." class="hb-input w-48 py-1.5 text-xs">
                        <button type="submit" class="hb-btn-primary px-3 py-1.5 text-xs">جستجو</button>
                    </form>
                </div>

                <div class="space-y-2.5">
                    @forelse($members as $m)
                        <div class="p-3.5 hb-subsurface flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div class="space-y-1 min-w-0">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <strong class="text-sm">{{ $m->name }}</strong>
                                    @if($m->username)
                                        <span dir="ltr" class="font-mono text-slate-400">{{ '@' . $m->username }}</span>
                                    @endif
                                    <span dir="ltr" class="font-mono text-[11px] px-1.5 py-0.5 rounded bg-slate-200/70 dark:bg-white/[0.06]">{{ $m->user_telegram_id }}</span>
                                    @if($m->is_banned)
                                        <span class="px-2 py-0.5 rounded bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300 font-bold">مسدود</span>
                                    @endif
                                </div>
                                <div class="text-slate-500 dark:text-slate-400 flex flex-wrap gap-3">
                                    <span>سکه: <strong class="text-amber-500">{{ number_format($m->coins) }}</strong></span>
                                    <span>امتیاز: <strong class="text-indigo-500 dark:text-emerald-400">{{ number_format($m->score) }}</strong></span>
                                    <span>دعوت: <strong>{{ $m->referrals_count }}</strong></span>
                                </div>
                            </div>

                            <form method="POST" action="{{ route('studio.bots.members.adjust', [$bot, $m]) }}" class="flex flex-wrap items-center gap-1.5 shrink-0">
                                @csrf
                                <input type="number" name="coin_delta" placeholder="+/- سکه" dir="ltr" class="hb-input w-20 py-1.5 px-2 text-xs">
                                <input type="number" name="score_delta" placeholder="+/- امتیاز" dir="ltr" class="hb-input w-20 py-1.5 px-2 text-xs">
                                <button type="submit" class="hb-btn-primary px-2.5 py-1.5 text-xs">ثبت</button>
                                <button type="submit" name="toggle_ban" value="1"
                                        class="px-2.5 py-1.5 rounded-xl text-xs font-semibold cursor-pointer {{ $m->is_banned ? 'bg-emerald-600 text-white' : 'bg-rose-600 text-white' }}">
                                    {{ $m->is_banned ? 'آزادسازی' : 'مسدود' }}
                                </button>
                            </form>
                        </div>
                    @empty
                        <p class="text-slate-400 text-center py-8">هنوز عضوی در این ربات ثبت نشده است.</p>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- تب فایل‌ها و قفل‌ها --}}
        <div x-show="tab === 'files'" x-cloak class="grid lg:grid-cols-2 gap-6">
            <div class="hb-surface p-5 space-y-4">
                <h2 class="font-bold text-sm">آپلود فایل اختصاصی برای این ربات</h2>
                <form method="POST" action="{{ route('studio.bots.bundles.store', $bot) }}" enctype="multipart/form-data" class="space-y-3 text-xs">
                    @csrf
                    <input type="text" name="title" placeholder="عنوان فایل" class="hb-input py-2">
                    <textarea name="caption" rows="2" placeholder="کپشن فایل" class="hb-input py-2"></textarea>
                    <input type="text" name="password" dir="ltr" placeholder="رمز فایل (اختیاری)" class="hb-input py-2">
                    <input type="file" name="files[]" multiple required class="w-full text-xs text-slate-500 dark:text-slate-300">
                    <button type="submit" class="hb-btn-primary">آپلود و اتصال به ربات</button>
                </form>

                <div class="pt-3 border-t border-slate-100 dark:border-white/[0.06] space-y-2 text-xs">
                    @foreach($bundles as $b)
                        <div class="flex items-center justify-between py-1.5">
                            <span><code dir="ltr" class="font-mono text-indigo-500 dark:text-indigo-300">#{{ $b->code }}</code> — {{ $b->displayTitle() }}</span>
                            <a href="{{ route('files.show', $b->code) }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 dark:text-emerald-400 font-semibold">لینک</a>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="hb-surface p-5 space-y-4">
                <h2 class="font-bold text-sm">قفل عضویت اجباری اختصاصی ربات</h2>
                <form method="POST" action="{{ route('studio.bots.locks.store', $bot) }}" class="space-y-3 text-xs">
                    @csrf
                    <input type="text" name="channel_identifier" required dir="ltr" placeholder="@channel یا آیدی عددی" class="hb-input py-2">
                    <input type="url" name="invite_link" dir="ltr" placeholder="لینک دعوت (اختیاری)" class="hb-input py-2">
                    <button type="submit" class="hb-btn-emerald">افزودن قفل</button>
                </form>
                <div class="space-y-2 text-xs pt-2">
                    @foreach($locks as $l)
                        <div class="flex items-center justify-between py-2 border-b border-slate-100 dark:border-white/[0.06]">
                            <span dir="ltr" class="font-mono">{{ $l->channel_identifier }}</span>
                            <form method="POST" action="{{ route('studio.bots.locks.destroy', [$bot, $l]) }}" onsubmit="return confirm('این قفل کانال حذف شود؟')">@csrf @method('DELETE')
                                <button type="submit" class="text-rose-600 dark:text-rose-400">حذف</button>
                            </form>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- تب امنیت، مدیریت گروه و قوانین متن --}}
        <div x-show="tab === 'moderation'" x-cloak class="grid lg:grid-cols-12 gap-6 items-start">
            <form method="POST" action="{{ route('studio.bots.moderation', $bot) }}"
                  class="lg:col-span-7 hb-surface p-6 space-y-4 text-xs">
                @csrf
                <h2 class="font-bold text-sm">گیت کپچا/شماره و مدیریت گروه تلگرام</h2>
                <div class="grid sm:grid-cols-3 gap-3 p-3.5 hb-subsurface items-center">
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="captcha_enabled" value="1" @checked($bot->setting('captcha_enabled', false)) class="rounded accent-emerald-500">
                        <span>قفل کپچای تصویری</span>
                    </label>
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="phone_lock_enabled" value="1" @checked($bot->setting('phone_lock_enabled', false)) class="rounded accent-emerald-500">
                        <span>قفل احراز شماره تماس</span>
                    </label>
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="phone_iran_only" value="1" @checked($bot->setting('phone_iran_only', false)) class="rounded accent-emerald-500">
                        <span>فقط شماره ایران (+98)</span>
                    </label>
                    <div class="sm:col-span-3 pt-2 border-t border-slate-200/70 dark:border-white/[0.06] flex flex-wrap items-center gap-3">
                        <label class="font-semibold">سبک کپچا:</label>
                        <select name="captcha_style" class="hb-input w-auto py-1.5 text-xs">
                            <option value="1" @selected((string) $bot->setting('captcha_style', '1') !== '2')>حروف و اعداد تصویری — تم روشن</option>
                            <option value="2" @selected((string) $bot->setting('captcha_style', '1') === '2')>حروف و اعداد تصویری — تم تیره</option>
                        </select>
                    </div>
                </div>

                <div class="grid sm:grid-cols-3 gap-3 p-3.5 hb-subsurface">
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="anti_link" value="1" @checked($bot->setting('anti_link', false)) class="rounded accent-indigo-500">
                        <span>ضدلینک در گروه</span>
                    </label>
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="anti_username" value="1" @checked($bot->setting('anti_username', false)) class="rounded accent-indigo-500">
                        <span>ضدیوزرنیم (@)</span>
                    </label>
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="anti_forward" value="1" @checked($bot->setting('anti_forward', false)) class="rounded accent-indigo-500">
                        <span>ضدفوروارد در گروه</span>
                    </label>
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="hidden" name="word_filter_enabled" value="0">
                        <input type="checkbox" name="word_filter_enabled" value="1" @checked($bot->setting('word_filter_enabled', true)) class="rounded accent-indigo-500">
                        <span>فیلتر کلمات ممنوعه</span>
                    </label>
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="group_welcome_enabled" value="1" @checked($bot->setting('group_welcome_enabled', false)) class="rounded accent-indigo-500">
                        <span>خوش‌آمدگویی گروه</span>
                    </label>
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="leave_groups" value="1" @checked($bot->setting('leave_groups', false)) class="rounded accent-indigo-500">
                        <span>لفت خودکار از گروه</span>
                    </label>
                </div>

                <div class="grid sm:grid-cols-4 gap-3">
                    <div>
                        <label class="block font-semibold mb-1">حداکثر اخطار</label>
                        <input type="number" name="max_warns" min="1" max="20" value="{{ $bot->setting('max_warns', 3) }}" dir="ltr" class="hb-input py-2">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">اقدام پس از سقف اخطار</label>
                        <select name="warn_action" class="hb-input py-2">
                            <option value="mute" @selected($bot->setting('warn_action', 'mute') === 'mute')>سکوت (Mute)</option>
                            <option value="ban" @selected($bot->setting('warn_action', 'mute') === 'ban')>اخراج (Ban)</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">حذف خودکار گروه (ثانیه)</label>
                        <input type="number" name="group_autodel_seconds" min="0" value="{{ $bot->setting('group_autodel_seconds', 0) }}" dir="ltr" class="hb-input py-2">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">حذف خودکار پیوی (ثانیه)</label>
                        <input type="number" name="message_autodel_seconds" min="0" value="{{ $bot->setting('message_autodel_seconds', 0) }}" dir="ltr" class="hb-input py-2">
                    </div>
                </div>

                <div class="grid sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block font-semibold mb-1">حداقل برداشت ایردراپ</label>
                        <input type="number" name="min_withdraw" min="1" value="{{ $bot->setting('min_withdraw', 50) }}" dir="ltr" class="hb-input py-2">
                    </div>
                    <div>
                        <label class="block font-semibold mb-1">کانال پیش‌فرض جستجو</label>
                        <input type="text" name="default_search_channel" value="{{ $bot->setting('default_search_channel', '') }}" dir="ltr" placeholder="@channel" class="hb-input py-2">
                    </div>
                </div>

                <div>
                    <label class="block font-semibold mb-1">متن خوش‌آمدگویی عضو جدید گروه ({NAME})</label>
                    <input type="text" name="group_welcome_text" value="{{ $bot->setting('group_welcome_text', 'سلام {NAME} عزیز، به گروه خوش آمدید!') }}" class="hb-input py-2">
                </div>

                <button type="submit" class="hb-btn-primary">ذخیره تنظیمات امنیت و گروه</button>
            </form>

            <div class="lg:col-span-5 hb-surface p-6 space-y-4 text-xs">
                <h2 class="font-bold text-sm">فیلتر کلمات و جایگزینی خودکار متن</h2>
                <form method="POST" action="{{ route('studio.bots.rules.store', $bot) }}" class="space-y-3" x-data="{ rtype: 'replace' }">
                    @csrf
                    <select name="rule_type" x-model="rtype" class="hb-input py-2">
                        <option value="replace">جایگزینی خودکار عبارت در پیام‌های ربات</option>
                        <option value="filter">کلمه ممنوعه برای حذف خودکار در گروه</option>
                    </select>
                    <input type="text" name="pattern" required placeholder="عبارت هدف یا کلمه ممنوعه" class="hb-input py-2">
                    <input x-show="rtype === 'replace'" type="text" name="replacement" placeholder="عبارت جایگزین" class="hb-input py-2">
                    <button type="submit" class="hb-btn-emerald w-full py-2">+ افزودن قانون</button>
                </form>
                <div class="space-y-2 pt-2 max-h-72 overflow-y-auto">
                    @forelse($textRules as $rule)
                        <div class="flex items-center justify-between py-2 border-b border-slate-100 dark:border-white/[0.06]">
                            <div>
                                <span class="px-2 py-0.5 rounded-md {{ $rule->rule_type === 'filter' ? 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300' : 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300' }}">
                                    {{ $rule->rule_type === 'filter' ? 'فیلتر گروه' : 'جایگزینی' }}
                                </span>
                                <strong class="mr-1">{{ $rule->pattern }}</strong>
                                @if($rule->rule_type === 'replace')
                                    <span class="text-slate-400">← {{ $rule->replacement }}</span>
                                @endif
                            </div>
                            <form method="POST" action="{{ route('studio.bots.rules.destroy', [$bot, $rule]) }}" onsubmit="return confirm('این قانون حذف شود؟')">@csrf @method('DELETE')
                                <button type="submit" class="text-rose-600 dark:text-rose-400">حذف</button>
                            </form>
                        </div>
                    @empty
                        <p class="text-slate-400 text-center py-4">قانونی ثبت نشده است.</p>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- تب دیتابیس سفارشی و ایردراپ --}}
        <div x-show="tab === 'database'" x-cloak class="grid lg:grid-cols-12 gap-6 items-start">
            <div class="lg:col-span-5 hb-surface p-6 space-y-4 text-xs">
                <h2 class="font-bold text-sm">دیتابیس سفارشی ربات (<code dir="ltr" class="font-mono">{GETDB_KEY}</code>)</h2>
                <form method="POST" action="{{ route('studio.bots.kv.store', $bot) }}" class="space-y-3" x-data="{ kvScope: 'global' }">
                    @csrf
                    <div class="grid grid-cols-2 gap-2">
                        <select name="scope" x-model="kvScope" class="hb-input py-2">
                            <option value="global">سراسری (Global)</option>
                            <option value="member">کاربری (اختصاصی عضو)</option>
                            <option value="score">امتیازی (اختصاصی عضو)</option>
                        </select>
                        <input type="text" name="key" required dir="ltr" placeholder="NOTICE یا PRICE" class="hb-input py-2 font-mono">
                    </div>
                    <div x-show="kvScope !== 'global'" x-cloak>
                        <select name="bot_member_id" class="hb-input py-2">
                            <option value="">بدون انتخاب عضو (ذخیره به صورت سراسری Global)</option>
                            @foreach($members as $m)
                                <option value="{{ $m->id }}">{{ $m->name }} ({{ $m->user_telegram_id }})</option>
                            @endforeach
                        </select>
                    </div>
                    <input type="text" name="value" placeholder="مقدار متنی (اختیاری)" class="hb-input py-2">
                    <input type="number" name="numeric_value" value="0" dir="ltr" placeholder="مقدار عددی" class="hb-input py-2">
                    <button type="submit" class="hb-btn-primary w-full py-2">ذخیره کلید دیتابیس</button>
                </form>

                <div class="space-y-2 pt-2">
                    @forelse($kvEntries as $kv)
                        <div class="flex items-center justify-between py-2 border-b border-slate-100 dark:border-white/[0.06]">
                            <div>
                                <code dir="ltr" class="font-mono font-bold text-indigo-600 dark:text-emerald-400">{{ '{GETDB_'.$kv->key.'}' }}</code>
                                <span class="text-xs text-slate-400">({{ $kv->scope }}{{ $kv->member ? ' / '.$kv->member->name : '' }})</span>
                                <div class="text-slate-600 dark:text-slate-300 mt-0.5">{{ $kv->value ?: $kv->numeric_value }}</div>
                            </div>
                            <form method="POST" action="{{ route('studio.bots.kv.destroy', [$bot, $kv]) }}" onsubmit="return confirm('این کلید دیتابیس حذف شود؟')">@csrf @method('DELETE')
                                <button type="submit" class="text-rose-600 dark:text-rose-400">حذف</button>
                            </form>
                        </div>
                    @empty
                        <p class="text-slate-400 text-center py-4">کلید دیتابیسی تعریف نشده است.</p>
                    @endforelse
                </div>
            </div>

            <div class="lg:col-span-7 space-y-6">
                <div class="hb-surface p-6 text-xs">
                    <h2 class="font-bold text-sm mb-3">درخواست‌های برداشت ایردراپ این ربات</h2>
                    <div class="space-y-2.5">
                        @forelse($claims as $cl)
                            <div class="flex flex-wrap items-center justify-between gap-2 p-3 hb-subsurface">
                                <div>
                                    <div class="font-bold">{{ $cl->member?->name ?? 'کاربر' }} — {{ number_format($cl->amount) }}</div>
                                    <div dir="ltr" class="font-mono text-xs text-slate-500 dark:text-slate-400">{{ $cl->wallet_address }}</div>
                                </div>
                                @if($cl->status === 'pending')
                                    <div class="flex items-center gap-1.5">
                                        <form method="POST" action="{{ route('studio.bots.claims.decide', [$bot, $cl]) }}" class="flex gap-1">
                                            @csrf
                                            <input type="hidden" name="decision" value="paid">
                                            <input type="text" name="tx_hash" placeholder="TxHash" dir="ltr" class="w-24 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-emerald-600 text-white">پرداخت شد</button>
                                        </form>
                                        <form method="POST" action="{{ route('studio.bots.claims.decide', [$bot, $cl]) }}">@csrf
                                            <input type="hidden" name="decision" value="rejected">
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-rose-600 text-white">رد و برگشت</button>
                                        </form>
                                    </div>
                                @else
                                    <span class="font-semibold">{{ $cl->status === 'paid' ? 'پرداخت شد' : 'رد شد' }}</span>
                                @endif
                            </div>
                        @empty
                            <p class="text-slate-400 text-center py-4">درخواست برداشتی ثبت نشده است.</p>
                        @endforelse
                    </div>
                </div>

                <div class="hb-surface p-6 text-xs">
                    <h2 class="font-bold text-sm mb-3">جدول برترین اعضای ربات</h2>
                    <div class="space-y-1.5">
                        @forelse($topMembers as $idx => $tm)
                            <div class="flex items-center justify-between py-2 border-b border-slate-100 dark:border-white/[0.06] last:border-0">
                                <span>{{ $idx + 1 }}. {{ $tm->name }} <span dir="ltr" class="text-slate-400 font-mono">({{ $tm->user_telegram_id }})</span></span>
                                <span class="font-mono text-amber-600 dark:text-amber-300">{{ $tm->coins }} سکه • {{ $tm->score }} امتیاز</span>
                            </div>
                        @empty
                            <p class="text-slate-400 text-center py-3">هنوز عضوی در ربات وارد نشده است.</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        {{-- تب تنظیمات، نمودار، کد رونوشت و فروش --}}
        <div x-show="tab === 'settings'" x-cloak class="grid lg:grid-cols-2 gap-6">
            <form method="POST" action="{{ route('studio.bots.update', $bot) }}" class="hb-surface p-6 space-y-4 text-xs">
                @csrf @method('PUT')
                <h2 class="font-bold text-sm">تنظیمات، تغییر توکن و انتقال مالکیت</h2>
                <div>
                    <label class="block font-semibold mb-1">آدرس وب‌هوک اختصاصی ربات</label>
                    <div class="flex items-center gap-2">
                        <input type="text" readonly dir="ltr" value="{{ $webhookUrl }}" class="hb-input flex-1 py-2 font-mono text-xs opacity-80">
                        <button type="button" data-copy="{{ $webhookUrl }}" class="hb-btn-ghost px-3 py-2 text-xs shrink-0">کپی</button>
                    </div>
                </div>
                <div>
                    <label class="block font-semibold mb-1">نام ربات</label>
                    <input type="text" name="name" required value="{{ $bot->name }}" class="hb-input py-2">
                </div>
                <div>
                    <label class="block font-semibold mb-1">متن خوش‌آمدگویی <code dir="ltr" class="font-mono">/start</code></label>
                    <textarea name="welcome_text" rows="3" class="hb-input py-2">{{ $bot->welcome_text }}</textarea>
                </div>
                <div>
                    <label class="block font-semibold mb-1">پاسخ پیش‌فرض پیام‌های نامرتبط</label>
                    <input type="text" name="fallback_text" value="{{ $bot->fallback_text }}" class="hb-input py-2">
                </div>
                <div>
                    <label class="block font-semibold mb-1">تغییر توکن ربات (اختیاری)</label>
                    <input type="text" name="bot_token" dir="ltr" autocomplete="off" placeholder="برای اتصال واقعی یا تغییر توکن وارد کنید" class="hb-input py-2 font-mono">
                </div>
                <div class="p-3 hb-subsurface space-y-2">
                    <div class="flex items-center justify-between">
                        <label class="font-semibold">کلید اختصاصی Gemini API برای دستیار هوشمند</label>
                        <span class="text-[11px] {{ $hasCustomAiKey ? 'text-emerald-500' : 'text-slate-400' }}">
                            {{ $hasCustomAiKey ? 'تنظیم‌شده (رمزنگاری)' : 'استفاده از کلید پیش‌فرض' }}
                        </span>
                    </div>
                    <input type="password" name="ai_api_key" dir="ltr" autocomplete="off" placeholder="AIza... (در صورت نیاز به کلید اختصاصی)" class="hb-input py-2 font-mono">
                    @if($hasCustomAiKey)
                        <label class="flex items-center gap-2 text-rose-500 cursor-pointer">
                            <input type="checkbox" name="clear_ai_api_key" value="1" class="rounded accent-rose-500">
                            <span>حذف کلید اختصاصی AI</span>
                        </label>
                    @endif
                </div>
                <div>
                    <label class="block font-semibold mb-1">انتقال مالکیت ربات (ایمیل یا آیدی تلگرام مالک جدید — اختیاری)</label>
                    <input type="text" name="transfer_to" dir="ltr" placeholder="user@example.com یا 123456" class="hb-input py-2">
                </div>
                <div class="space-y-2">
                    <input type="hidden" name="is_active" value="0">
                    <label class="flex items-center gap-2 font-semibold cursor-pointer">
                        <input type="checkbox" name="is_active" value="1" @checked($bot->is_active) class="rounded accent-emerald-500">
                        <span>ربات روشن و فعال باشد</span>
                    </label>
                    <input type="hidden" name="allow_blueprint_share" value="0">
                    <label class="flex items-center gap-2 font-semibold cursor-pointer text-slate-600 dark:text-slate-300">
                        <input type="checkbox" name="allow_blueprint_share" value="1" @checked($bot->setting('allow_blueprint_share', false)) class="rounded accent-indigo-500">
                        <span>اجازه کپی‌کردن ساختار ربات با کد رونوشت توسط سایر کاربران</span>
                    </label>
                </div>
                <button type="submit" class="hb-btn-primary">ذخیره تغییرات</button>
            </form>

            <div class="space-y-6">
                {{-- نمودار زنده ربات --}}
                <div class="hb-surface p-6 text-xs space-y-3">
                    <h2 class="font-bold text-sm">نمودار آمار زنده ربات</h2>
                    <div class="p-2 rounded-xl bg-white border border-slate-200 dark:border-white/10">
                        <img src="{{ route('tools.chart', ['bot_id' => $bot->id]) }}" alt="Bot Stats Chart" class="rounded-lg w-full max-h-56 object-contain">
                    </div>
                </div>

                {{-- کد رونوشت --}}
                <div class="hb-surface p-6 space-y-3 text-xs">
                    <h2 class="font-bold text-sm">کد رونوشت (کپی ساختار کامل ربات)</h2>
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>کد رونوشت این ربات: <code dir="ltr" class="px-2 py-0.5 rounded bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 font-mono">{{ $bot->blueprint_code }}</code></div>
                        <button type="button" data-copy="{{ $bot->blueprint_code }}" class="hb-btn-ghost px-2.5 py-1 text-xs">کپی کد</button>
                    </div>
                    <textarea readonly rows="4" dir="ltr" class="hb-input p-2.5 font-mono text-xs">{{ $blueprintJson }}</textarea>
                    <form method="POST" action="{{ route('studio.bots.blueprint.import', $bot) }}" class="space-y-2 pt-2">
                        @csrf
                        <label class="block font-semibold">وارد کردن از کد رونوشت ربات دیگر (مثال: HC-...) یا JSON:</label>
                        <textarea name="blueprint_input" rows="2" required dir="ltr" class="hb-input p-2.5 font-mono text-xs"></textarea>
                        <button type="submit" class="hb-btn-ghost">اعمال کد رونوشت</button>
                    </form>
                </div>

                {{-- فروش ربات در فروشگاه --}}
                <form method="POST" action="{{ route('studio.bots.sell', $bot) }}" class="hb-surface p-6 space-y-3 text-xs" x-data="{ deal: 'coins' }">
                    @csrf
                    <h2 class="font-bold text-sm">ثبت ربات در بازارچه {{ config('hajibot.site.name') }}</h2>
                    <select name="deal_type" x-model="deal" class="hb-input py-2">
                        <option value="coins">فروش با سکه {{ config('hajibot.site.name') }}</option>
                        <option value="free">واگذاری رایگان</option>
                        <option value="negotiable">فروش توافقی</option>
                        <option value="barter">فقط معاوضه</option>
                    </select>
                    <input x-show="deal === 'coins'" type="number" name="price_coins" min="1" value="60" placeholder="قیمت فروش به سکه (مثلاً 100)" dir="ltr" class="hb-input py-2">
                    <textarea name="description" rows="2" placeholder="توضیحات امکانات ربات برای خریدار" class="hb-input py-2"></textarea>
                    <button type="submit" class="px-4 py-2.5 rounded-xl bg-amber-600 hover:bg-amber-500 text-white font-semibold transition">ثبت آگهی در فروشگاه</button>
                </form>

                <form method="POST" action="{{ route('studio.bots.destroy', $bot) }}" onsubmit="return confirm('این ربات و تمام منوهای آن حذف شود؟')">
                    @csrf @method('DELETE')
                    <button type="submit" class="w-full py-2.5 rounded-xl bg-rose-50 dark:bg-rose-500/10 hover:bg-rose-100 dark:hover:bg-rose-500/20 border border-rose-200 dark:border-rose-500/25 text-rose-700 dark:text-rose-300 font-bold text-xs transition cursor-pointer">حذف ربات</button>
                </form>
            </div>
        </div>
    </div>
@endsection
