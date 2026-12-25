<!DOCTYPE html>
<html lang="fa" dir="rtl"
      x-data="{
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
    <title>@yield('title', config('hajibot.site.name'))</title>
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
<body class="min-h-screen bg-slate-50 text-slate-900 dark:bg-[#070B14] dark:text-slate-100 hb-obsidian-backdrop antialiased flex flex-col selection:bg-indigo-500/30">
    @inject('settings', 'App\Services\SettingService')
    @inject('tg', 'App\Services\TelegramClient')
    @php
        $announcement = (string) $settings->raw('site_announcement', '');
        $botUsername = $tg->botUsername();
    @endphp

    @if($announcement !== '')
        <div class="bg-gradient-to-l from-indigo-600 via-indigo-500 to-emerald-600 text-white text-xs sm:text-sm py-2 px-4 text-center font-medium">
            {{ $announcement }}
        </div>
    @endif

    <header class="sticky top-0 z-30 border-b border-slate-200/80 dark:border-white/[0.08] bg-white/85 dark:bg-[#090F1D]/85 backdrop-blur-xl">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
            <div class="flex items-center gap-6 min-w-0">
                <a href="{{ route('home') }}" class="flex items-center gap-2.5 font-extrabold text-base text-slate-900 dark:text-white whitespace-nowrap shrink-0 group">
                    <span class="inline-flex items-center justify-center w-9 h-9 rounded-xl bg-gradient-to-br from-indigo-500 to-emerald-500 text-white shadow-md shadow-indigo-500/25 group-hover:scale-105 transition">
                        <x-hb-icon name="bot" class="w-5 h-5" />
                    </span>
                    <span>{{ config('hajibot.site.name') }}</span>
                </a>

                <nav class="hidden lg:flex items-center gap-1 text-[13px] font-medium whitespace-nowrap">
                    <a href="{{ route('home') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg transition {{ request()->routeIs('home') ? 'bg-indigo-50 text-indigo-700 dark:bg-white/[0.08] dark:text-white font-semibold' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white dark:hover:bg-white/[0.04]' }}">
                        <x-hb-icon name="home" class="w-4 h-4 opacity-80" />
                        <span>خانه</span>
                    </a>
                    <a href="{{ route('studio.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg transition {{ request()->routeIs('studio.*') ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300 font-semibold' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white dark:hover:bg-white/[0.04]' }}">
                        <x-hb-icon name="studio" class="w-4 h-4" />
                        <span>استودیو ربات</span>
                    </a>
                    <a href="{{ route('marketplace.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg transition {{ request()->routeIs('marketplace.*') ? 'bg-indigo-50 text-indigo-700 dark:bg-white/[0.08] dark:text-white font-semibold' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white dark:hover:bg-white/[0.04]' }}">
                        <x-hb-icon name="store" class="w-4 h-4 opacity-80" />
                        <span>فروشگاه</span>
                    </a>
                    <a href="{{ route('tools.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg transition {{ request()->routeIs('tools.*') ? 'bg-indigo-50 text-indigo-700 dark:bg-white/[0.08] dark:text-white font-semibold' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white dark:hover:bg-white/[0.04]' }}">
                        <x-hb-icon name="tools" class="w-4 h-4 opacity-80" />
                        <span>ابزارها</span>
                    </a>
                    <a href="{{ route('files.index') }}"
                       class="inline-flex items-center gap-1.5 px-3 py-2 rounded-lg transition {{ request()->routeIs('files.*') ? 'bg-indigo-50 text-indigo-700 dark:bg-white/[0.08] dark:text-white font-semibold' : 'text-slate-600 hover:text-slate-900 dark:text-slate-300 dark:hover:text-white dark:hover:bg-white/[0.04]' }}">
                        <x-hb-icon name="files" class="w-4 h-4 opacity-80" />
                        <span>آرشیو فایل</span>
                    </a>
                </nav>
            </div>

            <div class="flex items-center gap-2 text-xs whitespace-nowrap shrink-0">
                <button type="button"
                        @click="toggleFont()"
                        aria-label="تغییر فونت بین وزیرمتن و نسخ"
                        title="تغییر فونت بین وزیرمتن (مدرن) و نسخ (شبیه بی‌نازنین)"
                        class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-2 rounded-lg border border-slate-200 dark:border-white/10 bg-white/70 dark:bg-white/[0.04] hover:bg-slate-100 dark:hover:bg-white/[0.08] text-slate-600 dark:text-slate-300 font-medium transition cursor-pointer">
                    <span class="font-bold text-indigo-500 dark:text-emerald-400">آ</span>
                    <span x-text="fontMode === 'naskh' ? 'نسخ' : 'وزیر'"></span>
                </button>

                <button type="button"
                        @click="toggleTheme()"
                        aria-label="تغییر تم تیره یا روشن"
                        title="تغییر تم تیره / روشن"
                        class="p-2 rounded-lg border border-slate-200 dark:border-white/10 bg-white/70 dark:bg-white/[0.04] hover:bg-slate-100 dark:hover:bg-white/[0.08] text-slate-600 dark:text-slate-300 transition cursor-pointer">
                    <span x-show="dark"><x-hb-icon name="sun" class="w-4 h-4 text-amber-400" /></span>
                    <span x-show="!dark" x-cloak><x-hb-icon name="moon" class="w-4 h-4 text-indigo-600" /></span>
                </button>

                @auth
                    <a href="{{ route('coins.index') }}"
                       x-data="{ coins: {{ (int) auth()->user()->coins }} }"
                       @coins-updated.window="if ($event.detail && $event.detail.balance !== undefined) coins = Number($event.detail.balance)"
                       class="hidden sm:inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 font-bold border border-amber-200/80 dark:border-amber-400/20 hover:bg-amber-100/80 dark:hover:bg-amber-500/20 transition">
                        <x-hb-icon name="coins" class="w-4 h-4" />
                        <span x-text="coins.toLocaleString('en-US') + ' سکه'">{{ number_format(auth()->user()->coins) }} سکه</span>
                    </a>

                    <div class="relative" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
                        <button type="button" @click="open = !open" :aria-expanded="open" aria-haspopup="menu"
                                class="inline-flex items-center gap-2 px-3 py-2 rounded-xl border border-slate-200 dark:border-white/10 bg-slate-100/80 dark:bg-white/[0.06] hover:bg-slate-200/70 dark:hover:bg-white/[0.1] font-semibold text-slate-800 dark:text-slate-100 transition cursor-pointer">
                            <x-hb-icon name="user" class="w-4 h-4 text-indigo-500 dark:text-emerald-400" />
                            <span>{{ \Illuminate\Support\Str::limit(auth()->user()->name, 14) }}</span>
                            <x-hb-icon name="chevron-down" class="w-3.5 h-3.5 opacity-60" />
                        </button>

                        <div x-show="open" x-cloak x-transition
                             class="absolute left-0 mt-2 w-52 rounded-2xl border border-slate-200 dark:border-white/10 bg-white dark:bg-[#0E1629] shadow-2xl p-1.5 z-50 space-y-0.5 text-xs">
                            <a href="{{ route('account.index') }}" class="flex items-center gap-2 px-3 py-2 rounded-xl hover:bg-slate-100 dark:hover:bg-white/[0.06] font-medium">
                                <x-hb-icon name="user" class="w-4 h-4 text-slate-400" />
                                <span>حساب کاربری</span>
                            </a>
                            <a href="{{ route('studio.index') }}" class="flex items-center gap-2 px-3 py-2 rounded-xl hover:bg-slate-100 dark:hover:bg-white/[0.06] font-medium">
                                <x-hb-icon name="studio" class="w-4 h-4 text-emerald-400" />
                                <span>استودیو ساخت ربات</span>
                            </a>
                            <a href="{{ route('coins.index') }}" class="flex items-center gap-2 px-3 py-2 rounded-xl hover:bg-slate-100 dark:hover:bg-white/[0.06] font-medium">
                                <x-hb-icon name="coins" class="w-4 h-4 text-amber-400" />
                                <span>سکه و گردونه شانس</span>
                            </a>
                            <a href="{{ route('account.tickets.index') }}" class="flex items-center gap-2 px-3 py-2 rounded-xl hover:bg-slate-100 dark:hover:bg-white/[0.06] font-medium">
                                <x-hb-icon name="bolt" class="w-4 h-4 text-indigo-400" />
                                <span>تیکت‌های پشتیبانی</span>
                            </a>
                            @if(auth()->user()->isAdmin())
                                <div class="my-1 border-t border-slate-100 dark:border-white/[0.06]"></div>
                                <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2 px-3 py-2 rounded-xl text-amber-700 dark:text-amber-300 bg-amber-50/70 dark:bg-amber-500/10 hover:bg-amber-100 dark:hover:bg-amber-500/20 font-semibold">
                                    <x-hb-icon name="shield" class="w-4 h-4" />
                                    <span>پنل مدیریت</span>
                                </a>
                            @endif
                            <div class="my-1 border-t border-slate-100 dark:border-white/[0.06]"></div>
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="w-full text-right px-3 py-2 rounded-xl text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-500/10 font-medium cursor-pointer">
                                    خروج از حساب
                                </button>
                            </form>
                        </div>
                    </div>
                @else
                    <a href="{{ route('login') }}" class="hb-btn-primary text-xs px-4 py-2">
                        ورود با تلگرام / ایمیل
                    </a>
                @endauth
            </div>
        </div>

        <div class="lg:hidden border-t border-slate-200/70 dark:border-white/[0.06] px-4 py-2 flex items-center gap-3 overflow-x-auto text-xs font-medium whitespace-nowrap">
            <a href="{{ route('home') }}" class="px-2.5 py-1 rounded-lg {{ request()->routeIs('home') ? 'bg-indigo-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">خانه</a>
            <a href="{{ route('studio.index') }}" class="px-2.5 py-1 rounded-lg {{ request()->routeIs('studio.*') ? 'bg-emerald-600 text-white font-bold' : 'text-emerald-600 dark:text-emerald-400 font-semibold' }}">استودیو ربات</a>
            <a href="{{ route('marketplace.index') }}" class="px-2.5 py-1 rounded-lg {{ request()->routeIs('marketplace.*') ? 'bg-indigo-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">فروشگاه</a>
            <a href="{{ route('tools.index') }}" class="px-2.5 py-1 rounded-lg {{ request()->routeIs('tools.*') ? 'bg-indigo-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">ابزارها</a>
            <a href="{{ route('files.index') }}" class="px-2.5 py-1 rounded-lg {{ request()->routeIs('files.*') ? 'bg-indigo-600 text-white' : 'text-slate-600 dark:text-slate-300' }}">فایل‌ها</a>
            @auth
                <a href="{{ route('coins.index') }}"
                   x-data="{ coins: {{ (int) auth()->user()->coins }} }"
                   @coins-updated.window="if ($event.detail && $event.detail.balance !== undefined) coins = Number($event.detail.balance)"
                   class="px-2.5 py-1 rounded-lg text-amber-600 dark:text-amber-300 font-semibold">
                    <span x-text="coins.toLocaleString('en-US') + ' سکه'">{{ number_format(auth()->user()->coins) }} سکه</span>
                </a>
            @endauth
            <button type="button" @click="toggleFont()" class="px-2.5 py-1 rounded-lg border border-slate-200 dark:border-white/10 text-slate-600 dark:text-slate-300">
                فونت: <span x-text="fontMode === 'naskh' ? 'نسخ' : 'وزیر'"></span>
            </button>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8">
        @if(session('status'))
            <div role="status" class="mb-6 rounded-xl border border-emerald-200 dark:border-emerald-500/30 bg-emerald-50 dark:bg-emerald-500/10 px-4 py-3 text-sm text-emerald-800 dark:text-emerald-200">
                {{ session('status') }}
            </div>
        @endif
        @if(session('error'))
            <div role="alert" class="mb-6 rounded-xl border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
                {{ session('error') }}
            </div>
        @endif
        @if($errors->any())
            <div role="alert" class="mb-6 rounded-xl border border-rose-200 dark:border-rose-500/30 bg-rose-50 dark:bg-rose-500/10 px-4 py-3 text-sm text-rose-800 dark:text-rose-200">
                <ul class="list-disc list-inside space-y-1">
                    @foreach($errors->all() as $err)
                        <li>{{ $err }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')
    </main>

    <footer class="border-t border-slate-200 dark:border-white/[0.08] bg-white/80 dark:bg-[#090F1D]/90 py-6 mt-12">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-slate-500 dark:text-slate-400">
            <div class="flex items-center gap-2">
                <x-hb-icon name="bot" class="w-4 h-4 text-indigo-500 dark:text-emerald-400" />
                <span>{{ config('hajibot.site.name') }} — {{ config('hajibot.site.tagline') }}</span>
            </div>
            <div class="flex flex-wrap items-center gap-4">
                <a href="{{ route('studio.index') }}" class="hover:text-indigo-500 dark:hover:text-emerald-400 transition">ساخت ربات</a>
                <a href="{{ route('marketplace.index') }}" class="hover:text-indigo-500 dark:hover:text-emerald-400 transition">فروشگاه</a>
                <a href="{{ route('tools.index') }}" class="hover:text-indigo-500 dark:hover:text-emerald-400 transition">ابزارها</a>
                <a href="{{ route('files.index') }}" class="hover:text-indigo-500 dark:hover:text-emerald-400 transition">فایل‌ها</a>
                <a href="{{ route('account.tickets.index') }}" class="hover:text-indigo-500 dark:hover:text-emerald-400 transition">پشتیبانی</a>
                @if($botUsername !== 'bot')
                    <a href="https://t.me/{{ $botUsername }}" target="_blank" rel="noopener noreferrer" dir="ltr" class="hover:text-indigo-500 dark:hover:text-emerald-400 transition">{{ '@' . $botUsername }}</a>
                @endif
            </div>
        </div>
    </footer>
</body>
</html>
