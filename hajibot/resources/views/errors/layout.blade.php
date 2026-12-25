<!DOCTYPE html>
<html lang="fa" dir="rtl"
      x-data="{
          dark: window.hbSafeStorageGet ? window.hbSafeStorageGet('hb_theme', 'dark') !== 'light' : true,
          fontMode: window.hbSafeStorageGet && window.hbSafeStorageGet('hb_font') === 'naskh' ? 'naskh' : 'sans',
          toggleTheme() {
              this.dark = !this.dark;
              if (window.hbSafeStorageSet) window.hbSafeStorageSet('hb_theme', this.dark ? 'dark' : 'light');
          },
          toggleFont() {
              this.fontMode = this.fontMode === 'naskh' ? 'sans' : 'naskh';
              if (window.hbSafeStorageSet) window.hbSafeStorageSet('hb_font', this.fontMode);
          }
      }"
      :class="{ 'dark': dark }"
      :data-font="fontMode">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('code', 'خطا') — @yield('title', 'خطای سیستم') | {{ config('hajibot.site.name') }}</title>
    <script>
        try {
            if (localStorage.getItem('hb_theme') !== 'light') document.documentElement.classList.add('dark');
            if (localStorage.getItem('hb_font') === 'naskh') document.documentElement.setAttribute('data-font', 'naskh');
        } catch (e) {
            document.documentElement.classList.add('dark');
        }
    </script>
    @if(file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        <style>
            body { font-family: system-ui, -apple-system, sans-serif; background: #070B14; color: #F1F5F9; display: flex; min-height: 100vh; align-items: center; justify-content: center; margin: 0; padding: 1rem; }
            main { max-width: 32rem; width: 100%; background: #0F172A; border: 1px solid rgba(255,255,255,0.08); border-radius: 1rem; padding: 2rem; text-align: center; }
            a, button { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.6rem 1.2rem; border-radius: 0.75rem; background: #4F46E5; color: #fff; text-decoration: none; border: 0; cursor: pointer; font-weight: 600; }
        </style>
    @endif
</head>
<body class="min-h-screen bg-slate-50 text-slate-900 dark:bg-[#070B14] dark:text-slate-100 hb-obsidian-backdrop antialiased flex flex-col items-center justify-center p-4">
    <main class="w-full max-w-lg hb-surface p-7 sm:p-9 text-center space-y-6">
        <div class="flex items-center justify-between text-xs">
            <a href="{{ route('home') }}" class="inline-flex items-center gap-2 font-extrabold text-slate-800 dark:text-white">
                <span class="inline-flex items-center justify-center w-8 h-8 rounded-xl bg-gradient-to-br from-indigo-500 to-emerald-500 text-white shadow-md shadow-indigo-500/20">
                    <x-hb-icon name="bot" class="w-4 h-4" />
                </span>
                <span>{{ config('hajibot.site.name') }}</span>
            </a>

            <div class="flex items-center gap-1.5">
                <button type="button" @click="toggleFont()" aria-label="تغییر فونت"
                        class="px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-white/10 text-slate-600 dark:text-slate-300 cursor-pointer">
                    <span x-text="fontMode === 'naskh' ? 'نسخ' : 'وزیر'"></span>
                </button>
                <button type="button" @click="toggleTheme()" aria-label="تغییر تم"
                        class="p-1.5 rounded-lg border border-slate-200 dark:border-white/10 cursor-pointer">
                    <span x-show="dark"><x-hb-icon name="sun" class="w-4 h-4 text-amber-400" /></span>
                    <span x-show="!dark" x-cloak><x-hb-icon name="moon" class="w-4 h-4 text-indigo-600" /></span>
                </button>
            </div>
        </div>

        <div class="py-2 space-y-3">
            <div dir="ltr" class="inline-block font-mono text-5xl sm:text-6xl font-black tracking-tight bg-gradient-to-l from-indigo-500 to-emerald-400 bg-clip-text text-transparent">
                @yield('code', '500')
            </div>
            <h1 class="text-xl sm:text-2xl font-extrabold">@yield('heading', 'خطایی رخ داد')</h1>
            <p class="text-xs sm:text-sm text-slate-500 dark:text-slate-400 leading-relaxed">
                @yield('message', 'در پردازش درخواست شما مشکلی پیش آمد. لطفاً دوباره تلاش کنید.')
            </p>
        </div>

        <div class="flex flex-wrap items-center justify-center gap-3 pt-2 text-xs font-semibold">
            <a href="{{ route('home') }}" class="hb-btn-primary px-5 py-2.5">
                <x-hb-icon name="home" class="w-4 h-4" />
                <span>بازگشت به صفحه اصلی</span>
            </a>
            <button type="button" onclick="history.back()" class="hb-btn-ghost px-4 py-2.5 cursor-pointer">
                بازگشت به صفحه قبل
            </button>
        </div>
    </main>
</body>
</html>
