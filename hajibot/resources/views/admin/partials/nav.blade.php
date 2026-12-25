<nav class="flex-1 p-3 space-y-1 text-xs font-medium overflow-y-auto">
    <a href="{{ route('admin.dashboard') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.dashboard') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
        <x-hb-icon name="chart" class="w-4 h-4 shrink-0" />
        <span>داشبورد و آمار</span>
    </a>

    @can('permission', 'media')
        <a href="{{ route('admin.bundles.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.bundles.index', 'admin.bundles.edit') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="files" class="w-4 h-4 shrink-0" />
            <span>مدیریت فایل‌ها</span>
        </a>
        <a href="{{ route('admin.categories.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.categories.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="tag" class="w-4 h-4 shrink-0" />
            <span>دسته‌بندی‌ها</span>
        </a>
    @endcan

    @can('permission', 'upload')
        <a href="{{ route('admin.bundles.create') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.bundles.create') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="upload" class="w-4 h-4 shrink-0" />
            <span>آپلود جدید از وب</span>
        </a>
    @endcan

    @can('permission', 'locks')
        <a href="{{ route('admin.locks.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.locks.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="lock" class="w-4 h-4 shrink-0" />
            <span>قفل عضویت و چنل</span>
        </a>
    @endcan

    @can('permission', 'ads')
        <a href="{{ route('admin.ads.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.ads.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="megaphone" class="w-4 h-4 shrink-0" />
            <span>تبلیغات و بنرها</span>
        </a>
    @endcan

    @can('permission', 'broadcast')
        <a href="{{ route('admin.broadcasts.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.broadcasts.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="send" class="w-4 h-4 shrink-0" />
            <span>ارسال همگانی</span>
        </a>
    @endcan

    @can('permission', 'tickets')
        <a href="{{ route('admin.tickets.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.tickets.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="ticket" class="w-4 h-4 shrink-0" />
            <span>تیکت‌های پشتیبانی</span>
        </a>
    @endcan

    @can('permission', 'users')
        <a href="{{ route('admin.users.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.users.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="users" class="w-4 h-4 shrink-0" />
            <span>کاربران و دسترسی‌ها</span>
        </a>
        <a href="{{ route('admin.orders.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.orders.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="coins" class="w-4 h-4 shrink-0" />
            <span>سفارش سکه و برداشت</span>
        </a>
    @endcan

    @can('permission', 'settings')
        <div class="my-2 border-t border-white/[0.06]"></div>
        <a href="{{ route('admin.bots.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.bots.*') ? 'bg-emerald-600 text-white shadow-md shadow-emerald-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="bot" class="w-4 h-4 shrink-0" />
            <span>ربات‌های ساخته‌شده</span>
        </a>
        <a href="{{ route('admin.builder.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.builder.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="studio" class="w-4 h-4 shrink-0" />
            <span>سازنده ربات پدر</span>
        </a>
        <a href="{{ route('admin.simulator.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.simulator.*') ? 'bg-sky-600 text-white shadow-md shadow-sky-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="play" class="w-4 h-4 shrink-0" />
            <span>تست لایو ربات پدر</span>
        </a>
        <a href="{{ route('admin.settings.index') }}" class="flex items-center gap-2.5 px-3 py-2.5 rounded-xl transition {{ request()->routeIs('admin.settings.*') ? 'bg-indigo-600 text-white shadow-md shadow-indigo-600/20' : 'text-slate-300 hover:bg-white/[0.06] hover:text-white' }}">
            <x-hb-icon name="settings" class="w-4 h-4 shrink-0" />
            <span>تنظیمات و وب‌هوک</span>
        </a>
    @endcan
</nav>
