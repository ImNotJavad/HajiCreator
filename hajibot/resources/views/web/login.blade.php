@extends('layouts.app')

@section('title', 'ورود به حساب — ' . config('hajibot.site.name'))

@section('content')
    @php
        $initialLoginTab = 'telegram';
        if (old('name') || $errors->has('name') || $errors->has('password_confirmation')) {
            $initialLoginTab = 'register';
        } elseif (old('email') || $errors->has('email')) {
            $initialLoginTab = 'email';
        }
    @endphp
    <div class="max-w-lg mx-auto hb-surface p-6 sm:p-8"
         x-data="{ tab: @js($initialLoginTab) }">
        <div class="flex flex-col items-center text-center mb-6">
            <span class="inline-flex items-center justify-center w-12 h-12 rounded-2xl bg-gradient-to-br from-indigo-500 to-emerald-500 text-white shadow-lg shadow-indigo-500/25 mb-3">
                <x-hb-icon name="bot" class="w-6 h-6" />
            </span>
            <h1 class="text-2xl font-extrabold">ورود به {{ config('hajibot.site.name') }}</h1>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">با حساب تلگرام خود یا ایمیل و رمز عبور وارد استودیو شوید</p>
        </div>

        <div class="grid grid-cols-3 gap-1.5 p-1 rounded-xl bg-slate-100 dark:bg-[#080D1A] border border-slate-200/70 dark:border-white/[0.06] text-xs font-semibold mb-6">
            <button type="button" @click="tab = 'telegram'"
                    :class="tab === 'telegram' ? 'bg-white dark:bg-indigo-600 shadow text-indigo-600 dark:text-white' : 'text-slate-500 dark:text-slate-400'"
                    class="py-2 rounded-lg transition cursor-pointer">
                کد ربات تلگرام
            </button>
            <button type="button" @click="tab = 'email'"
                    :class="tab === 'email' ? 'bg-white dark:bg-indigo-600 shadow text-indigo-600 dark:text-white' : 'text-slate-500 dark:text-slate-400'"
                    class="py-2 rounded-lg transition cursor-pointer">
                ایمیل و رمز
            </button>
            <button type="button" @click="tab = 'register'"
                    :class="tab === 'register' ? 'bg-white dark:bg-indigo-600 shadow text-indigo-600 dark:text-white' : 'text-slate-500 dark:text-slate-400'"
                    class="py-2 rounded-lg transition cursor-pointer">
                ثبت‌نام
            </button>
        </div>

        <div x-show="tab === 'telegram'" class="space-y-5">
            <div class="rounded-xl bg-sky-50 dark:bg-sky-500/10 border border-sky-200 dark:border-sky-400/20 p-4 text-xs text-sky-900 dark:text-sky-200 leading-relaxed space-y-1">
                <div>۱) وارد ربات شوید و دستور <code dir="ltr" class="inline-block font-mono font-bold px-1.5 py-0.5 rounded bg-sky-200/60 dark:bg-sky-500/20">/weblogin</code> را بفرستید.</div>
                <div>۲) کد یک‌بارمصرف دریافتی را در کادر زیر وارد کنید.</div>
            </div>

            <form method="POST" action="{{ route('auth.otp') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-medium mb-1.5">کد ورود از ربات (مثال: <code dir="ltr" class="font-mono">A1B2C3D4</code>)</label>
                    <input type="text" name="code" required placeholder="A1B2C3D4" dir="ltr"
                           class="hb-input text-center font-mono tracking-widest uppercase">
                </div>
                <button type="submit" class="hb-btn-primary w-full py-3 text-sm">
                    ورود با کد تلگرام
                </button>
            </form>

            @if($widgetEnabled)
                <div class="pt-4 border-t border-slate-100 dark:border-white/[0.08] text-center">
                    <div class="text-xs text-slate-400 mb-3">یا ورود مستقیم با ویجت رسمی تلگرام:</div>
                    <script async src="https://telegram.org/js/telegram-widget.js?22"
                            data-telegram-login="{{ $botUsername }}"
                            data-size="large"
                            data-auth-url="{{ route('auth.telegram.callback') }}"
                            data-request-access="write"></script>
                </div>
            @endif
        </div>

        <div x-show="tab === 'email'" x-cloak>
            <form method="POST" action="{{ route('auth.login') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-medium mb-1.5">ایمیل</label>
                    <input type="email" name="email" required value="{{ old('email') }}" dir="ltr"
                           class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium mb-1.5">رمز عبور</label>
                    <input type="password" name="password" required dir="ltr"
                           class="hb-input text-sm">
                </div>
                <label class="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300">
                    <input type="checkbox" name="remember" value="1" class="rounded accent-indigo-600"> مرا به خاطر بسپار
                </label>
                <button type="submit" class="hb-btn-primary w-full py-3 text-sm">
                    ورود به حساب
                </button>
            </form>
        </div>

        <div x-show="tab === 'register'" x-cloak>
            <form method="POST" action="{{ route('auth.register') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-medium mb-1.5">نام نمایشی</label>
                    <input type="text" name="name" required value="{{ old('name') }}"
                           class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium mb-1.5">ایمیل</label>
                    <input type="email" name="email" required value="{{ old('email') }}" dir="ltr"
                           class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium mb-1.5">رمز عبور (حداقل ۸ کاراکتر)</label>
                    <input type="password" name="password" required dir="ltr"
                           class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium mb-1.5">تکرار رمز عبور</label>
                    <input type="password" name="password_confirmation" required dir="ltr"
                           class="hb-input text-sm">
                </div>
                <div>
                    <label class="block text-xs font-medium mb-1.5">کد معرف (اختیاری)</label>
                    <input type="text" name="ref" value="{{ old('ref', session('ref_code')) }}" dir="ltr" placeholder="HC..."
                           class="hb-input text-sm font-mono">
                </div>
                <button type="submit" class="hb-btn-emerald w-full py-3 text-sm">
                    ساخت حساب کاربری
                </button>
            </form>
        </div>
    </div>
@endsection
