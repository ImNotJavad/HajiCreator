@extends('layouts.app')

@section('title', 'سکه، زیرمجموعه و گردونه شانس — ' . config('hajibot.site.name'))

@section('content')
    <div class="grid lg:grid-cols-3 gap-6 mb-8">
        {{-- کیف پول و لینک معرفی --}}
        <div class="hb-surface p-6 space-y-5">
            <div class="flex items-center justify-between">
                <h1 class="text-xl font-extrabold flex items-center gap-2">
                    <x-hb-icon name="coins" class="w-5 h-5 text-amber-500" />
                    <span>کیف پول سکه</span>
                </h1>
                <span class="text-2xl font-extrabold text-amber-500 dark:text-amber-400"
                      x-data="{ bal: {{ (int) $user->coins }} }"
                      @coins-updated.window="bal = $event.detail.balance"
                      x-text="Number(bal).toLocaleString()">{{ number_format($user->coins) }}</span>
            </div>

            <div class="hb-subsurface p-4 text-xs space-y-2.5">
                <div class="font-semibold">لینک دعوت زیرمجموعه‌گیری (+۱۵ سکه برای هر ثبت‌نام):</div>
                <div class="flex items-center gap-2">
                    <input type="text" readonly value="{{ $refUrl }}" dir="ltr" class="hb-input flex-1 px-2.5 py-1.5 font-mono text-xs">
                    <button type="button" data-copy="{{ $refUrl }}" class="hb-btn-primary px-3 py-1.5 text-xs shrink-0 cursor-pointer">کپی</button>
                </div>
                <div class="text-slate-500 dark:text-slate-400">تعداد زیرمجموعه‌های شما: <strong class="text-slate-700 dark:text-slate-200">{{ $referralsCount }}</strong> نفر</div>
            </div>

            <form method="POST" action="{{ route('coins.transfer') }}" class="space-y-3 pt-3 border-t border-slate-100 dark:border-white/[0.08]">
                @csrf
                <h2 class="font-bold text-sm">انتقال سکه به کاربر دیگر</h2>
                <input type="text" name="target" required placeholder="ایمیل، کد معرف یا آیدی تلگرام مقصد" class="hb-input py-2 text-xs">
                <input type="number" name="amount" min="1" required placeholder="تعداد سکه" dir="ltr" class="hb-input py-2 text-xs">
                <button type="submit" class="hb-btn-primary w-full py-2.5 text-xs cursor-pointer">
                    ارسال سکه
                </button>
            </form>
        </div>

        {{-- گردونه شانس --}}
        <div class="rounded-2xl border border-indigo-400/25 bg-gradient-to-br from-indigo-700 via-indigo-900 to-[#0B1226] text-white p-6 flex flex-col justify-between shadow-xl"
             x-data="{
                 spinning: false,
                 resultMsg: '',
                 balance: {{ $user->coins }},
                 async spin() {
                     if (this.spinning) return;
                     this.spinning = true;
                     this.resultMsg = 'در حال چرخش گردونه...';
                     try {
                         const r = await fetch('{{ route('coins.wheel') }}', {
                             method: 'POST',
                             headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json' },
                         });
                         const ct = r.headers.get('content-type') || '';
                         if (!ct.includes('application/json')) {
                             this.resultMsg = 'پاسخ غیرمنتظره از سرور دریافت شد.';
                             return;
                         }
                         const d = await r.json();
                         this.resultMsg = d.message || (r.ok ? 'انجام شد' : 'خطا در چرخش گردونه');
                         if (typeof d.balance !== 'undefined') {
                             this.balance = d.balance;
                             this.$dispatch('coins-updated', { balance: d.balance });
                         }
                     } catch (_) {
                         this.resultMsg = 'خطا در ارتباط با سرور. لطفاً دوباره تلاش کنید.';
                     } finally {
                         this.spinning = false;
                     }
                 }
             }">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <h2 class="text-xl font-extrabold flex items-center gap-2">
                        <x-hb-icon name="bolt" class="w-5 h-5 text-amber-300" />
                        <span>گردونه شانس</span>
                    </h2>
                    <span class="text-xs px-2.5 py-1 rounded-full bg-white/15 border border-white/10">هزینه: {{ $wheelCost }} سکه</span>
                </div>
                <p class="text-xs text-indigo-100 mb-5">شانس خود را برای بردن تا ۱۵۰ سکه جک‌پات امتحان کنید!</p>

                <div class="grid grid-cols-2 gap-2 text-xs mb-5">
                    @foreach($prizes as $p)
                        <div class="px-3 py-2 rounded-xl bg-white/10 border border-white/10 backdrop-blur">{{ $p['label'] }}</div>
                    @endforeach
                </div>
            </div>

            <div class="space-y-3">
                <template x-if="resultMsg">
                    <div class="p-3 rounded-xl bg-white/15 border border-white/15 text-xs font-bold text-center" x-text="resultMsg"></div>
                </template>
                <div class="text-xs text-center text-indigo-100">موجودی زنده: <strong class="text-amber-300" x-text="balance"></strong> سکه</div>
                <button type="button" @click="spin()" :disabled="spinning"
                        class="w-full py-3 rounded-xl bg-amber-400 hover:bg-amber-300 text-slate-900 font-extrabold text-sm shadow-lg disabled:opacity-60 transition cursor-pointer">
                    <span x-show="!spinning">چرخاندن گردونه</span>
                    <span x-show="spinning" x-cloak>در حال چرخش...</span>
                </button>
            </div>
        </div>

        {{-- تاریخچه تراکنش‌های سکه --}}
        <div class="hb-surface p-6">
            <h2 class="font-bold text-base mb-4">آخرین تراکنش‌ها</h2>
            <div class="space-y-2.5 max-h-96 overflow-y-auto">
                @forelse($transactions as $tx)
                    <div class="flex items-center justify-between py-2.5 border-b border-slate-100 dark:border-white/[0.06] last:border-0 text-xs">
                        <div>
                            <div class="font-medium">{{ $tx->description }}</div>
                            <div dir="ltr" class="text-xs text-slate-400 text-right">{{ $tx->created_at?->format('Y/m/d H:i') }}</div>
                        </div>
                        <span dir="ltr" class="font-mono font-bold {{ $tx->amount >= 0 ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-600 dark:text-rose-400' }}">
                            {{ $tx->amount >= 0 ? '+' : '' }}{{ $tx->amount }}
                        </span>
                    </div>
                @empty
                    <p class="text-xs text-slate-400 text-center py-8">هنوز تراکنشی ثبت نشده است.</p>
                @endforelse
            </div>
        </div>
    </div>

    {{-- خرید و شارژ سکه --}}
    <div class="grid lg:grid-cols-12 gap-6">
        <form method="POST" action="{{ route('coins.orders.store') }}"
              class="lg:col-span-5 hb-surface p-6 space-y-4 text-xs"
              x-data="{ pkg: 'bronze', method: @js($gatewayDriver === 'disabled' ? 'receipt' : 'gateway') }">
            @csrf
            <div class="flex items-center justify-between gap-2">
                <h2 class="font-bold text-base">خرید بسته سکه (آنلاین / فیش واریزی)</h2>
                <span class="px-2 py-0.5 rounded-md bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300 font-semibold">
                    {{ $gatewayDriver === 'zarinpal' ? 'زرین‌پال فعال' : ($gatewayDriver === 'sandbox' ? 'درگاه تست + کارت‌به‌کارت' : 'کارت‌به‌کارت و فیش') }}
                </span>
            </div>
            <div>
                <label class="block font-semibold mb-1.5">انتخاب بسته سکه</label>
                <select name="package" x-model="pkg" class="hb-input py-2">
                    @foreach($packages as $key => $pkg)
                        <option value="{{ $key }}">{{ $pkg['name'] }} — {{ number_format($pkg['price_toman']) }} تومان</option>
                    @endforeach
                    <option value="custom">تعداد سکه دلخواه (هر سکه ۲۰۰ تومان)</option>
                </select>
            </div>
            <div x-show="pkg === 'custom'" x-cloak>
                <label class="block font-semibold mb-1.5">تعداد سکه دلخواه</label>
                <input type="number" name="custom_coins" min="10" max="50000" value="50" dir="ltr" class="hb-input py-2">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div :class="method === 'gateway' ? 'col-span-2' : ''">
                    <label class="block font-semibold mb-1.5">روش پرداخت</label>
                    <select name="payment_method" x-model="method" class="hb-input py-2">
                        @if($gatewayDriver !== 'disabled')
                            <option value="gateway">درگاه پرداخت آنلاین (شارژ آنی خودکار)</option>
                        @endif
                        <option value="receipt">کارت به کارت / ثبت فیش</option>
                        <option value="manual">هماهنگی با پشتیبانی</option>
                    </select>
                </div>
                <div x-show="method !== 'gateway'" x-cloak>
                    <label class="block font-semibold mb-1.5">شماره پیگیری / ارجاع</label>
                    <input type="text" name="receipt_code" :required="method !== 'gateway'" dir="ltr" placeholder="TRX-984512" class="hb-input py-2">
                </div>
            </div>
            <textarea name="note" rows="2" placeholder="توضیحات اختیاری (شماره کارت مبدا یا زمان واریز)..." class="hb-input py-2"></textarea>
            <button type="submit" class="hb-btn-emerald w-full py-2.5 cursor-pointer">
                <span x-text="method === 'gateway' ? 'انتقال به درگاه پرداخت و شارژ آنی' : 'ثبت سفارش خرید سکه'"></span>
            </button>
        </form>

        <div class="lg:col-span-7 hb-surface p-6">
            <h2 class="font-bold text-base mb-4">سفارش‌های خرید سکه من</h2>
            <div class="space-y-2.5 text-xs">
                @forelse($orders as $order)
                    <div class="flex items-center justify-between p-3.5 hb-subsurface gap-3">
                        <div>
                            <div class="font-bold">{{ $order->package_name }} <span dir="ltr" class="text-slate-400 font-mono">(#{{ $order->id }})</span></div>
                            <div class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                @if($order->ref_id)
                                    رهگیری درگاه: <span dir="ltr" class="font-mono text-emerald-600 dark:text-emerald-400">{{ $order->ref_id }}</span>
                                @else
                                    کد پیگیری: <span dir="ltr" class="font-mono">{{ $order->receipt_code ?: '—' }}</span>
                                @endif
                                • {{ number_format($order->price_toman) }} تومان
                            </div>
                        </div>
                        <span class="px-2.5 py-1 rounded-lg font-semibold shrink-0 {{ $order->status === 'approved' ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-300' : ($order->status === 'rejected' ? 'bg-rose-50 text-rose-700 dark:bg-rose-500/15 dark:text-rose-300' : 'bg-amber-50 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300') }}">
                            {{ $order->status === 'approved' ? 'تایید و شارژ شد' : ($order->status === 'rejected' ? 'رد شد' : 'در انتظار تایید') }}
                        </span>
                    </div>
                @empty
                    <p class="text-xs text-slate-400 text-center py-8">هنوز سفارشی ثبت نکرده‌اید.</p>
                @endforelse
            </div>
        </div>
    </div>
@endsection
