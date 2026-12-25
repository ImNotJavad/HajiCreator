@extends('layouts.admin')

@section('title', 'مدیریت کاربران')
@section('header', 'مدیریت کاربران و سطح دسترسی ادمین‌ها')

@section('content')
    <form method="GET" action="{{ route('admin.users.index') }}" class="mb-5 flex flex-wrap gap-2">
        <input type="text" name="q" value="{{ request('q') }}" placeholder="نام، ایمیل، یوزرنیم یا آیدی عددی تلگرام..."
               class="hb-input w-72 py-2 text-sm">
        <select name="role" class="hb-input w-auto py-2 text-sm">
            <option value="">همه نقش‌ها</option>
            <option value="user" @selected(request('role') === 'user')>کاربر عادی</option>
            <option value="admin" @selected(request('role') === 'admin')>ادمین</option>
            <option value="owner" @selected(request('role') === 'owner')>مالک</option>
        </select>
        <button type="submit" class="hb-btn-primary py-2 text-sm cursor-pointer">فیلتر</button>
    </form>

    <div class="hb-table-wrap">
        <table class="w-full text-sm text-right">
            <thead class="hb-thead">
                <tr>
                    <th class="p-3.5">کاربر</th>
                    <th class="p-3.5">تلگرام / ایمیل</th>
                    <th class="p-3.5">نقش</th>
                    <th class="p-3.5">آمار</th>
                    <th class="p-3.5">وضعیت</th>
                    <th class="p-3.5">عملیات</th>
                </tr>
            </thead>
            <tbody class="hb-tbody">
                @foreach($users as $u)
                    <tr>
                        <td class="p-3.5 font-medium">{{ $u->name }}</td>
                        <td dir="ltr" class="p-3.5 text-xs font-mono text-slate-500 dark:text-slate-400 text-right">
                            {{ $u->telegram_id ?: '-' }} {{ $u->telegram_username ? '(@' . $u->telegram_username . ')' : '' }}
                            @if($u->email)<div>{{ $u->email }}</div>@endif
                        </td>
                        <td class="p-3.5 text-xs">
                            <span class="px-2 py-0.5 rounded-md {{ $u->isOwner() ? 'bg-amber-50 text-amber-700 dark:bg-amber-500/15 dark:text-amber-300 font-semibold' : ($u->isAdmin() ? 'bg-indigo-50 text-indigo-700 dark:bg-indigo-500/15 dark:text-indigo-300 font-semibold' : 'bg-slate-100 text-slate-600 dark:bg-white/[0.06] dark:text-slate-300') }}">
                                {{ $u->isOwner() ? 'مالک' : ($u->isAdmin() ? 'ادمین' : 'کاربر') }}
                            </span>
                        </td>
                        <td class="p-3.5 text-xs text-slate-500 dark:text-slate-300">
                            دانلود: {{ $u->downloads_count }} • تیکت: {{ $u->tickets_count }} • سکه: {{ $u->coins }} • اسلات: {{ $u->bot_slots }}
                        </td>
                        <td class="p-3.5 text-xs">
                            {!! $u->is_banned ? '<span class="text-rose-600 dark:text-rose-400 font-semibold">مسدود</span>' : '<span class="text-emerald-600 dark:text-emerald-400 font-semibold">فعال</span>' !!}
                        </td>
                        <td class="p-3.5 text-xs space-y-2">
                            @if(! $u->isOwner())
                                <form method="POST" action="{{ route('admin.users.ban', $u) }}" class="inline">
                                    @csrf
                                    <button type="submit" class="px-2.5 py-1 rounded-lg cursor-pointer {{ $u->is_banned ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300' }}">
                                        {{ $u->is_banned ? 'آزادسازی' : 'مسدود' }}
                                    </button>
                                </form>

                                @can('owner')
                                    <form method="POST" action="{{ route('admin.users.role', $u) }}" class="mt-2 p-2.5 hb-subsurface space-y-2">
                                        @csrf
                                        <div class="flex items-center gap-2">
                                            <select name="role" class="rounded-lg border border-slate-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1 text-xs">
                                                <option value="user" @selected($u->role === 'user')>کاربر عادی</option>
                                                <option value="admin" @selected($u->role === 'admin')>ادمین</option>
                                            </select>
                                            <button type="submit" class="px-2.5 py-1 rounded-lg bg-indigo-600 text-white text-xs cursor-pointer">اعمال</button>
                                        </div>
                                        <div class="flex flex-wrap gap-2 text-xs">
                                            @foreach($allPermissions as $perm)
                                                <label class="flex items-center gap-1 cursor-pointer">
                                                    <input type="checkbox" name="permissions[]" value="{{ $perm }}" @checked($u->role === 'admin' && ($u->permissions === null || in_array($perm, $u->permissions, true))) class="rounded accent-indigo-500">
                                                    <span>{{ $perm }}</span>
                                                </label>
                                            @endforeach
                                        </div>
                                    </form>
                                @endcan
                            @endif

                            @can('owner')
                                <form method="POST" action="{{ route('admin.users.economy', $u) }}" class="mt-2 p-2.5 rounded-xl bg-amber-50/70 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-400/20 flex flex-wrap items-center gap-1.5 text-xs">
                                    @csrf
                                    <input type="number" name="coin_delta" value="0" placeholder="+/- سکه" dir="ltr" class="w-20 rounded-lg border border-amber-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1">
                                    <input type="number" name="bot_slots" value="{{ $u->bot_slots }}" min="0" title="سقف ساخت ربات" dir="ltr" class="w-16 rounded-lg border border-amber-200 dark:border-white/10 bg-white dark:bg-[#080D1A] px-2 py-1">
                                    <button type="submit" class="px-2.5 py-1 rounded-lg bg-amber-600 hover:bg-amber-500 text-white font-semibold cursor-pointer">سکه/اسلات</button>
                                </form>
                            @endcan
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $users->links() }}</div>
@endsection
