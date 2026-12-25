@extends('layouts.admin')

@section('title', 'سازنده ربات تلگرام')
@section('header', 'سازنده بصری ربات (متن‌ها، منوها، دستورات و جریان‌ها)')

@section('content')
    <div class="mb-6 rounded-2xl border border-indigo-400/20 bg-gradient-to-l from-indigo-700 via-indigo-900 to-[#0B1120] text-white p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 shadow-xl">
        <div>
            <h2 class="font-bold text-base">ساخت و شخصی‌سازی کامل ربات پدر از پنل وب</h2>
            <p class="text-xs text-indigo-100 mt-1">تمام تغییرات اینجا بلافاصله در ربات تلگرام و محیط تست لایو اعمال می‌شوند.</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @can('owner')
                <form method="POST" action="{{ route('admin.builder.sync-commands') }}">
                    @csrf
                    <button type="submit" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-white/15 hover:bg-white/25 text-white text-xs font-semibold border border-white/20 cursor-pointer transition">
                        <x-hb-icon name="refresh" class="w-3.5 h-3.5" />
                        <span>همگام‌سازی منوی دستورات با تلگرام</span>
                    </button>
                </form>
            @endcan
            <a href="{{ route('admin.simulator.index') }}" class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-white text-indigo-700 hover:bg-indigo-50 text-xs font-bold shadow-sm transition">
                <x-hb-icon name="play" class="w-3.5 h-3.5" />
                <span>تست لایو ربات در همین مرورگر</span>
            </a>
        </div>
    </div>

    <div class="grid lg:grid-cols-12 gap-6 items-start">
        {{-- ستون پیکربندی خوش‌آمدگویی و کیبورد اصلی --}}
        <div class="lg:col-span-5 space-y-6">
            <form method="POST" action="{{ route('admin.builder.config') }}"
                  class="hb-surface p-6 space-y-5"
                  x-data="{
                      buttons: @js($welcomeInline),
                      addBtn() {
                          this.buttons.push({ text: 'دکمه جدید', type: 'url', value: '{{ route('files.index') }}', row: this.buttons.length });
                      },
                      removeBtn(idx) {
                          this.buttons.splice(idx, 1);
                      }
                  }">
                @csrf
                <input type="hidden" name="welcome_inline_json" :value="JSON.stringify(buttons)">

                <h3 class="font-bold text-sm border-b border-slate-100 dark:border-white/[0.06] pb-3">پیام استارت و کیبورد اصلی کاربر</h3>

                <div>
                    <label class="block text-xs font-semibold mb-1.5">
                        متن پیام <code dir="ltr" class="font-mono">/start</code>
                        <span dir="ltr" class="text-slate-400 font-normal font-mono">({NAME} {DATE} {TIME} {BOTUSER} {SITE_URL} {BUNDLE_COUNT})</span>
                    </label>
                    <textarea name="start_text" rows="4" required class="hb-input text-sm">{{ old('start_text', $settings['start_text'] ?? '') }}</textarea>
                </div>

                <div class="space-y-3 pt-2 border-t border-slate-100 dark:border-white/[0.06]">
                    <div class="text-xs font-bold text-slate-700 dark:text-slate-200">دکمه‌های کیبورد پایین (Reply Keyboard):</div>

                    <div class="p-3 hb-subsurface space-y-2">
                        <label class="flex items-center justify-between text-xs font-semibold cursor-pointer">
                            <span>دکمه پربازدید / پردانلودترین‌ها</span>
                            <input type="checkbox" name="top_active" value="1" @checked(($settings['top_active'] ?? 'on') === 'on') class="rounded accent-indigo-500">
                        </label>
                        <input type="text" name="btn_top_label" value="{{ $settings['btn_top_label'] ?? '🌟 بیشترین دانلودی ها 🌟' }}" class="hb-input py-1.5 text-xs">
                    </div>

                    <div class="p-3 hb-subsurface space-y-2">
                        <label class="flex items-center justify-between text-xs font-semibold cursor-pointer">
                            <span>دکمه ارتباط با پشتیبانی</span>
                            <input type="checkbox" name="contact_active" value="1" @checked(($settings['contact_active'] ?? 'on') === 'on') class="rounded accent-indigo-500">
                        </label>
                        <input type="text" name="btn_contact_label" value="{{ $settings['btn_contact_label'] ?? '💬 ارتباط با ما' }}" class="hb-input py-1.5 text-xs">
                    </div>

                    <div class="p-3 hb-subsurface space-y-2">
                        <label class="flex items-center justify-between text-xs font-semibold cursor-pointer">
                            <span>دکمه معرفی وب‌سایت در منو</span>
                            <input type="checkbox" name="show_site_button" value="1" @checked(($settings['show_site_button'] ?? 'off') === 'on') class="rounded accent-indigo-500">
                        </label>
                        <input type="text" name="btn_site_label" value="{{ $settings['btn_site_label'] ?? '🌐 ورود به وب‌سایت' }}" class="hb-input py-1.5 text-xs">
                    </div>
                </div>

                {{-- سازنده دکمه‌های شیشه‌ای استارت --}}
                <div class="space-y-3 pt-2 border-t border-slate-100 dark:border-white/[0.06]">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-bold text-slate-700 dark:text-slate-200">دکمه‌های شیشه‌ای زیر پیام شروع (اختیاری)</span>
                        <button type="button" @click="addBtn()" class="px-2.5 py-1 rounded-lg bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 text-xs font-semibold hover:bg-indigo-100 dark:hover:bg-indigo-500/25 cursor-pointer">
                            + افزودن دکمه
                        </button>
                    </div>

                    <template x-if="buttons.length === 0">
                        <p class="text-xs text-slate-400">در حال حاضر دکمه شیشه‌ای برای استارت تنظیم نشده است.</p>
                    </template>

                    <div class="space-y-2">
                        <template x-for="(btn, idx) in buttons" :key="idx">
                            <div class="p-2.5 hb-subsurface grid grid-cols-1 sm:grid-cols-12 gap-2 items-center text-xs">
                                <input type="text" x-model="btn.text" placeholder="متن دکمه" class="sm:col-span-4 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1.5">
                                <select x-model="btn.type" class="sm:col-span-3 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1.5">
                                    <option value="url">لینک (URL)</option>
                                    <option value="site">آرشیو سایت</option>
                                    <option value="bundle">ارسال بسته (کد)</option>
                                    <option value="flow">اجرای جریان</option>
                                    <option value="callback">Callback</option>
                                </select>
                                <input type="text" x-model="btn.value" dir="ltr" placeholder="مقدار / کد / لینک" class="sm:col-span-3 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1.5 font-mono">
                                <input type="number" x-model.number="btn.row" min="0" max="10" title="شماره ردیف" class="sm:col-span-1 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-1 py-1.5 text-center">
                                <button type="button" @click="removeBtn(idx)" aria-label="حذف دکمه" class="sm:col-span-1 text-rose-500 hover:text-rose-400 p-1 rounded cursor-pointer">
                                    <x-hb-icon name="close" class="w-4 h-4 mx-auto" />
                                </button>
                            </div>
                        </template>
                    </div>
                </div>

                <div class="space-y-3 pt-2 border-t border-slate-100 dark:border-white/[0.06]">
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">پاسخ پیش‌فرض پیام‌های نامرتبط (خالی = بدون پاسخ)</label>
                        <input type="text" name="fallback_text" value="{{ $settings['fallback_text'] ?? '' }}" placeholder="مثلاً: لطفاً از دکمه‌های منو استفاده کنید." class="hb-input py-2 text-xs">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">فوتر خودکار پست‌های چنل رسانه (اختیاری)</label>
                        <input type="text" name="channel_post_footer" value="{{ $settings['channel_post_footer'] ?? '' }}" placeholder="@MyChannel" class="hb-input py-2 text-xs">
                    </div>
                </div>

                <button type="submit" class="hb-btn-primary w-full py-2.5 text-sm cursor-pointer">
                    ذخیره ساختار ربات
                </button>
            </form>
        </div>

        {{-- ستون ساخت و مدیریت دستورات و دکمه‌های سفارشی (BotFlows) --}}
        <div class="lg:col-span-7 space-y-6">
            <form method="POST" action="{{ route('admin.builder.flows.store') }}"
                  class="hb-surface p-6 space-y-4"
                  x-data="{
                      type: 'button',
                      inline: [],
                      addInline() {
                          this.inline.push({ text: 'دریافت فایل', type: 'bundle', value: '', row: this.inline.length });
                      }
                  }">
                @csrf
                <input type="hidden" name="inline_buttons_json" :value="JSON.stringify(inline)">

                <div class="flex items-center justify-between border-b border-slate-100 dark:border-white/[0.06] pb-3">
                    <h3 class="font-bold text-sm">ساخت دستور، دکمه منو یا پاسخگوی خودکار جدید</h3>
                    <span class="text-xs text-slate-400">بدون نیاز به کدنویسی</span>
                </div>

                <div class="grid sm:grid-cols-3 gap-3">
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">نام / توضیح کوتاه</label>
                        <input type="text" name="name" required placeholder="مثلاً: راهنمای استفاده" class="hb-input py-2 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-semibold mb-1.5">نوع محرک (Trigger)</label>
                        <select name="trigger_type" x-model="type" class="hb-input py-2 text-sm">
                            <option value="button">دکمه منوی اصلی (Button)</option>
                            <option value="command">دستور اسلش (/command)</option>
                            <option value="keyword">کلیدواژه داخل پیام</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-xs font-semibold mb-1.5" x-text="type === 'command' ? 'دستور (انگلیسی بدون /)' : (type === 'button' ? 'متن دقیق دکمه' : 'کلمه کلیدی')"></label>
                        <input type="text" name="trigger_value" required :placeholder="type === 'command' ? 'help' : (type === 'button' ? 'راهنما' : 'قیمت')" class="hb-input py-2 text-sm">
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-semibold mb-1.5">
                        متن پاسخ ربات (پشتیبانی از HTML تلگرام و <code dir="ltr" class="font-mono">{NAME}</code> <code dir="ltr" class="font-mono">{BOTUSER}</code> <code dir="ltr" class="font-mono">{SITE_URL}</code>)
                    </label>
                    <textarea name="response_text" rows="3" required placeholder="سلام {NAME} عزیز! ..." class="hb-input text-sm"></textarea>
                </div>

                <div class="space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">دکمه‌های شیشه‌ای زیر این پاسخ (اختیاری)</span>
                        <button type="button" @click="addInline()" class="hb-btn-ghost px-2.5 py-1 text-xs cursor-pointer">+ دکمه شیشه‌ای</button>
                    </div>
                    <template x-for="(b, i) in inline" :key="i">
                        <div class="p-2 hb-subsurface grid grid-cols-1 sm:grid-cols-12 gap-2 text-xs items-center">
                            <input type="text" x-model="b.text" placeholder="عنوان دکمه" class="sm:col-span-4 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1.5">
                            <select x-model="b.type" class="sm:col-span-3 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1.5">
                                <option value="bundle">ارسال بسته (کد)</option>
                                <option value="url">لینک (URL)</option>
                                <option value="site">آرشیو سایت</option>
                                <option value="flow">جریان دیگر</option>
                            </select>
                            <input type="text" x-model="b.value" dir="ltr" list="bundle-codes" placeholder="کد بسته یا لینک" class="sm:col-span-4 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1.5 font-mono">
                            <button type="button" @click="inline.splice(i, 1)" aria-label="حذف دکمه" class="sm:col-span-1 text-rose-500 hover:text-rose-400 p-1 rounded cursor-pointer">
                                <x-hb-icon name="close" class="w-4 h-4 mx-auto" />
                            </button>
                        </div>
                    </template>
                    <datalist id="bundle-codes">
                        @foreach($bundles as $b)
                            <option value="{{ $b->code }}">{{ $b->displayTitle() }}</option>
                        @endforeach
                    </datalist>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-4 pt-2 border-t border-slate-100 dark:border-white/[0.06] text-xs">
                    <div class="flex flex-wrap items-center gap-4">
                        <input type="hidden" name="is_active" value="1">
                        <label x-show="type === 'button'" class="flex items-center gap-1.5 font-medium cursor-pointer">
                            <input type="hidden" name="show_in_main_menu" value="0">
                            <input type="checkbox" name="show_in_main_menu" value="1" checked class="rounded accent-indigo-500">
                            <span>نمایش در منوی کیبورد <code dir="ltr" class="font-mono">/start</code></span>
                        </label>
                        <label x-show="type === 'command'" class="flex items-center gap-1.5 font-medium cursor-pointer">
                            <input type="hidden" name="show_in_bot_commands" value="0">
                            <input type="checkbox" name="show_in_bot_commands" value="1" checked class="rounded accent-indigo-500">
                            <span>ثبت در لیست دستورات تلگرام</span>
                        </label>
                        <label class="flex items-center gap-1.5">
                            <span>ترتیب:</span>
                            <input type="number" name="sort_order" value="0" min="0" dir="ltr" class="w-16 rounded-lg border border-slate-200 dark:border-white/10 bg-slate-50 dark:bg-[#080D1A] px-2 py-1 text-center">
                        </label>
                    </div>
                    <button type="submit" class="hb-btn-emerald px-5 py-2.5 text-sm cursor-pointer">
                        + افزودن به ربات
                    </button>
                </div>
            </form>

            {{-- لیست جریان‌های فعال و غیرفعال --}}
            <div class="hb-surface p-6">
                <h3 class="font-bold text-sm mb-4">جریان‌ها و دستورات ساخته‌شده ({{ $flows->count() }})</h3>
                <div class="space-y-3">
                    @forelse($flows as $flow)
                        <div class="rounded-xl border border-slate-200 dark:border-white/[0.08] p-4 {{ $flow->is_active ? 'bg-white dark:bg-[#0B1222]' : 'bg-slate-50 dark:bg-[#080D1A] opacity-70' }}">
                            <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                                <div class="flex items-center gap-2 text-xs">
                                    <span dir="ltr" class="px-2 py-0.5 rounded-md font-semibold font-mono
                                        {{ $flow->trigger_type === 'command' ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300' : ($flow->trigger_type === 'button' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300') }}">
                                        {{ $flow->trigger_type === 'command' ? '/'.$flow->trigger_value : $flow->trigger_value }}
                                    </span>
                                    <strong class="text-sm">{{ $flow->name }}</strong>
                                    @if($flow->show_in_main_menu)
                                        <span class="px-2 py-0.5 rounded-md bg-slate-100 text-slate-600 dark:bg-white/[0.06] dark:text-slate-300">دکمه منو</span>
                                    @endif
                                </div>
                                <div class="flex items-center gap-2 text-xs">
                                    <form method="POST" action="{{ route('admin.builder.flows.toggle', $flow) }}">
                                        @csrf
                                        <button type="submit" class="hb-btn-ghost px-2.5 py-1 text-xs cursor-pointer">
                                            {{ $flow->is_active ? 'توقف' : 'فعال' }}
                                        </button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.builder.flows.destroy', $flow) }}" onsubmit="return confirm('این جریان حذف شود؟')">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="px-2.5 py-1 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 cursor-pointer">حذف</button>
                                    </form>
                                </div>
                            </div>
                            <div class="text-xs text-slate-600 dark:text-slate-300 whitespace-pre-line hb-subsurface p-2.5">{{ $flow->response_text }}</div>
                            @if(! empty($flow->inline_buttons))
                                <div class="mt-2 flex flex-wrap gap-1.5">
                                    @foreach($flow->inline_buttons as $b)
                                        <span class="text-xs px-2 py-0.5 rounded-md bg-sky-50 text-sky-700 border border-sky-200 dark:bg-sky-500/15 dark:text-sky-300 dark:border-sky-400/20">
                                            {{ $b['text'] ?? '' }} ({{ $b['type'] ?? 'cb' }}: {{ $b['value'] ?? '' }})
                                        </span>
                                    @endforeach
                                </div>
                            @endif

                            <details class="mt-2.5">
                                <summary class="cursor-pointer text-xs text-indigo-600 dark:text-emerald-400 font-semibold select-none">ویرایش متن و تنظیمات</summary>
                                <form method="POST" action="{{ route('admin.builder.flows.update', $flow) }}"
                                      x-data="{ editInline: @js($flow->inline_buttons ?? []) }"
                                      class="mt-2.5 pt-2.5 border-t border-slate-100 dark:border-white/[0.06] space-y-2.5 text-xs">
                                    @csrf
                                    @method('PUT')
                                    <input type="hidden" name="trigger_type" value="{{ $flow->trigger_type }}">
                                    <input type="hidden" name="inline_buttons_json" :value="JSON.stringify(editInline)">
                                    <div class="grid sm:grid-cols-3 gap-2">
                                        <input type="text" name="name" value="{{ $flow->name }}" required class="hb-input px-2.5 py-1.5">
                                        <input type="text" name="trigger_value" value="{{ $flow->trigger_value }}" required class="hb-input px-2.5 py-1.5">
                                        <input type="number" name="sort_order" value="{{ $flow->sort_order }}" min="0" dir="ltr" class="hb-input px-2.5 py-1.5">
                                    </div>
                                    <textarea name="response_text" rows="2" required class="hb-input px-2.5 py-1.5">{{ $flow->response_text }}</textarea>
                                    <div class="space-y-1.5">
                                        <div class="flex items-center justify-between">
                                            <span class="text-slate-500 dark:text-slate-400">دکمه‌های شیشه‌ای:</span>
                                            <button type="button" @click="editInline.push({ text: 'دکمه جدید', type: 'url', value: '', row: editInline.length })" class="hb-btn-ghost px-2 py-0.5 text-[11px] cursor-pointer">+ افزودن</button>
                                        </div>
                                        <template x-for="(eb, ei) in editInline" :key="ei">
                                            <div class="grid grid-cols-1 sm:grid-cols-12 gap-1.5 items-center">
                                                <input type="text" x-model="eb.text" placeholder="عنوان" class="sm:col-span-4 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1">
                                                <select x-model="eb.type" class="sm:col-span-3 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1">
                                                    <option value="bundle">بسته (کد)</option>
                                                    <option value="url">لینک</option>
                                                    <option value="site">آرشیو</option>
                                                    <option value="flow">جریان</option>
                                                </select>
                                                <input type="text" x-model="eb.value" dir="ltr" list="bundle-codes" placeholder="مقدار" class="sm:col-span-4 rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1 font-mono">
                                                <button type="button" @click="editInline.splice(ei, 1)" aria-label="حذف دکمه" class="sm:col-span-1 text-rose-500 hover:text-rose-400 cursor-pointer">
                                                    <x-hb-icon name="close" class="w-3.5 h-3.5 mx-auto" />
                                                </button>
                                            </div>
                                        </template>
                                    </div>
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <div class="flex items-center gap-3">
                                            @if($flow->trigger_type === 'button')
                                                <label class="flex items-center gap-1 cursor-pointer">
                                                    <input type="hidden" name="show_in_main_menu" value="0">
                                                    <input type="checkbox" name="show_in_main_menu" value="1" @checked($flow->show_in_main_menu) class="rounded accent-indigo-500"> دکمه منو
                                                </label>
                                            @elseif($flow->trigger_type === 'command')
                                                <label class="flex items-center gap-1 cursor-pointer">
                                                    <input type="hidden" name="show_in_bot_commands" value="0">
                                                    <input type="checkbox" name="show_in_bot_commands" value="1" @checked($flow->show_in_bot_commands) class="rounded accent-indigo-500"> منوی دستورات
                                                </label>
                                            @endif
                                            <label class="flex items-center gap-1 cursor-pointer">
                                                <input type="hidden" name="is_active" value="0">
                                                <input type="checkbox" name="is_active" value="1" @checked($flow->is_active) class="rounded accent-emerald-500"> فعال
                                            </label>
                                        </div>
                                        <button type="submit" class="hb-btn-primary px-3 py-1 text-xs cursor-pointer">ذخیره ویرایش</button>
                                    </div>
                                </form>
                            </details>
                        </div>
                    @empty
                        <div class="text-center py-8 text-xs text-slate-400">
                            هنوز دستور یا دکمه سفارشی نساخته‌اید. از فرم بالا اولین جریان را بسازید و در تست لایو ببینید!
                        </div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
@endsection
