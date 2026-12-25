<!DOCTYPE html>
<html lang="fa" dir="rtl"
      x-data="{
          sidebarOpen: false,
          dark: (window.hbSafeStorageGet ? window.hbSafeStorageGet('hb_theme', 'dark') : 'dark') !== 'light',
          fontMode: (window.hbSafeStorageGet ? window.hbSafeStorageGet('hb_font', 'sans') : 'sans') === 'naskh' ? 'naskh' : 'sans',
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
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'پنل مدیریت') — {{ config('hajibot.site.name') }}</title>
    <script>
        try {
            if (localStorage.getItem('hb_theme') !== 'light') document.documentElement.classList.add('dark');
            if (localStorage.getItem('hb_font') === 'naskh') document.documentElement.setAttribute('data-font', 'naskh');
        } catch (e) {
            document.documentElement.classList.add('dark');
        }
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-screen bg-slate-100 text-slate-900 dark:bg-[#070B14] dark:text-slate-100 hb-obsidian-backdrop antialiased flex"
      @keydown.escape.window="sidebarOpen = false">
    <!-- سایدبار دسکتاپ -->
    <aside class="hidden lg:flex lg:flex-col w-64 bg-[#0B1120] border-l border-white/[0.08] text-slate-100 shrink-0">
        <div class="h-16 px-5 flex items-center justify-between border-b border-white/[0.08]">
            <a href="{{ route('admin.dashboard') }}" class="font-extrabold text-sm text-white flex items-center gap-2.5">
                <span class="inline-flex items-center justify-center w-8 h-8 rounded-xl bg-gradient-to-br from-indigo-500 to-emerald-500 text-white shadow-md shadow-indigo-500/20">
                    <x-hb-icon name="shield" class="w-4 h-4" />
                </span>
                <span>مدیریت {{ config('hajibot.site.name') }}</span>
            </a>
        </div>
        @include('admin.partials.nav')
    </aside>

    <!-- سایدبار موبایل -->
    <div x-show="sidebarOpen" x-cloak class="fixed inset-0 z-40 lg:hidden flex">
        <div @click="sidebarOpen = false" class="fixed inset-0 bg-black/70 backdrop-blur-sm"></div>
        <aside class="relative w-64 max-w-full bg-[#0B1120] border-l border-white/[0.08] text-slate-100 flex flex-col z-50">
            <div class="h-16 px-5 flex items-center justify-between border-b border-white/[0.08]">
                <span class="font-bold text-white text-sm">منوی مدیریت</span>
                <button type="button" @click="sidebarOpen = false" aria-label="بستن منوی مدیریت" class="text-slate-400 hover:text-white p-1.5 rounded-lg hover:bg-white/[0.06] cursor-pointer">
                    <x-hb-icon name="close" class="w-4 h-4" />
                </button>
            </div>
            @include('admin.partials.nav')
        </aside>
    </div>

    <div class="flex-1 flex flex-col min-w-0">
        <header class="sticky top-0 z-20 h-16 bg-white/85 dark:bg-[#090F1D]/85 backdrop-blur-xl border-b border-slate-200 dark:border-white/[0.08] px-4 sm:px-6 flex items-center justify-between gap-4">
            <div class="flex items-center gap-3 min-w-0">
                <button type="button" @click="sidebarOpen = true" aria-label="باز کردن منوی مدیریت" class="lg:hidden p-2 rounded-lg border border-slate-200 dark:border-white/10 hover:bg-slate-50 dark:hover:bg-white/[0.06] text-slate-600 dark:text-slate-300 cursor-pointer">
                    <x-hb-icon name="menu" class="w-5 h-5" />
                </button>
                <h1 class="font-extrabold text-slate-800 dark:text-white text-sm sm:text-base truncate">@yield('header', 'داشبورد')</h1>
            </div>
            <div class="flex items-center gap-2 text-xs whitespace-nowrap shrink-0">
                <button type="button"
                        @click="toggleFont()"
                        aria-label="تغییر فونت بین وزیرمتن و نسخ"
                        title="تغییر فونت بین وزیرمتن و نسخ"
                        class="hidden sm:inline-flex items-center gap-1 px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-white/10 bg-white/70 dark:bg-white/[0.04] hover:bg-slate-100 dark:hover:bg-white/[0.08] text-slate-600 dark:text-slate-300 font-medium cursor-pointer">
                    <span class="font-bold text-indigo-500 dark:text-emerald-400">آ</span>
                    <span x-text="fontMode === 'naskh' ? 'نسخ' : 'وزیر'"></span>
                </button>
                <button type="button"
                        @click="toggleTheme()"
                        aria-label="تغییر تم تیره یا روشن"
                        title="تغییر تم تیره / روشن"
                        class="p-2 rounded-lg border border-slate-200 dark:border-white/10 bg-white/70 dark:bg-white/[0.04] hover:bg-slate-100 dark:hover:bg-white/[0.08] cursor-pointer">
                    <span x-show="dark"><x-hb-icon name="sun" class="w-4 h-4 text-amber-400" /></span>
                    <span x-show="!dark" x-cloak><x-hb-icon name="moon" class="w-4 h-4 text-indigo-600" /></span>
                </button>
                <span class="hidden md:inline-flex items-center gap-1.5 text-slate-500 dark:text-slate-300">
                    <span>{{ auth()->user()->name }}</span>
                    <span class="text-xs px-2 py-0.5 rounded-md bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 font-semibold">{{ auth()->user()->isOwner() ? 'مالک' : 'ادمین' }}</span>
                </span>
                <a href="{{ route('home') }}" class="hb-btn-ghost px-3 py-1.5 text-xs">مشاهده سایت</a>
                <form method="POST" action="{{ route('logout') }}" class="inline">
                    @csrf
                    <button type="submit" class="px-3 py-1.5 rounded-lg text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 font-medium cursor-pointer">خروج</button>
                </form>
            </div>
        </header>

        <main class="flex-1 p-4 sm:p-6 lg:p-8 max-w-7xl w-full mx-auto">
            @if(session('status'))
                <div role="status" class="mb-5 rounded-xl border border-emerald-200 dark:border-emerald-500/30 bg-emerald-50 dark:bg-emerald-500/10 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">
                    {{ session('status') }}
                </div>
            @endif
            @if(session('error'))
                <div role="alert" class="mb-5 rounded-xl border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
                    {{ session('error') }}
                </div>
            @endif
            @if($errors->any())
                <div role="alert" class="mb-5 rounded-xl border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
                    <ul class="list-disc list-inside space-y-1">
                        @foreach($errors->all() as $err)
                            <li>{{ $err }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @yield('content')
        </main>
    </div>
</body>
</html>
