<?php

use App\Http\Controllers\Admin\AdAdminController;
use App\Http\Controllers\Admin\BotAdminController;
use App\Http\Controllers\Admin\BotBuilderController;
use App\Http\Controllers\Admin\BroadcastAdminController;
use App\Http\Controllers\Admin\BundleAdminController;
use App\Http\Controllers\Admin\CategoryAdminController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LockAdminController;
use App\Http\Controllers\Admin\OrderAdminController;
use App\Http\Controllers\Admin\SettingsAdminController;
use App\Http\Controllers\Admin\SimulatorController;
use App\Http\Controllers\Admin\TicketAdminController;
use App\Http\Controllers\Admin\UserAdminController;
use App\Http\Controllers\Bot\ChildBotWebhookController;
use App\Http\Controllers\Bot\HealthController;
use App\Http\Controllers\Bot\TelegramWebhookController;
use App\Http\Controllers\Web\AccountController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\BundleController;
use App\Http\Controllers\Web\CoinsController;
use App\Http\Controllers\Web\HomeController;
use App\Http\Controllers\Web\MarketplaceController;
use App\Http\Controllers\Web\StudioController;
use App\Http\Controllers\Web\ToolsController;
use Illuminate\Support\Facades\Route;

// ---------- وب‌هوک ربات پدر، ربات‌های فرزند و سلامت ----------
Route::post('/bot/webhook', [TelegramWebhookController::class, 'handle'])->name('bot.webhook');
Route::post('/bot/webhook/{uuid}', [ChildBotWebhookController::class, 'handle'])->name('bot.child.webhook');
Route::get('/health', [HealthController::class, 'show'])->name('bot.health');

// ---------- سایت عمومی ربات‌ساز ----------
Route::get('/', [HomeController::class, 'index'])->name('home');
Route::get('/marketplace', [MarketplaceController::class, 'index'])->name('marketplace.index');
Route::get('/files', [HomeController::class, 'catalog'])->name('files.index');
Route::get('/tools', [ToolsController::class, 'index'])->name('tools.index');
Route::get('/tools/captcha.png', [ToolsController::class, 'captchaPng'])
    ->middleware('throttle:60,1')
    ->name('tools.captcha');
Route::get('/tools/chart.png', [ToolsController::class, 'chartPng'])
    ->middleware('throttle:60,1')
    ->name('tools.chart');
Route::match(['get', 'post'], '/tools/channel-search', [ToolsController::class, 'channelSearch'])
    ->middleware('throttle:20,1')
    ->name('tools.channel-search');
Route::get('/f/{code}', [BundleController::class, 'show'])->name('files.show');
Route::post('/f/{code}/unlock', [BundleController::class, 'unlock'])
    ->middleware('throttle:12,1')
    ->name('files.unlock');
Route::get('/download/{bundle:code}/{item}', [BundleController::class, 'download'])
    ->middleware('signed')
    ->name('files.download');

// بازگشت درگاه پرداخت (قابل دسترس حتی در صورت انقضای سشن کاربر روی درگاه)
Route::get('/coins/gateway/callback', [CoinsController::class, 'gatewayCallback'])
    ->middleware('throttle:30,1')
    ->name('coins.gateway.callback');

// ---------- احراز هویت (تلگرام OTP / Login Widget + ایمیل/رمز) ----------
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/auth/otp', [AuthController::class, 'loginWithOtp'])->middleware('throttle:15,1')->name('auth.otp');
Route::get('/auth/telegram/callback', [AuthController::class, 'telegramWidgetCallback'])
    ->middleware('throttle:20,1')
    ->name('auth.telegram.callback');
Route::post('/auth/login', [AuthController::class, 'loginWithPassword'])->middleware('throttle:15,1')->name('auth.login');
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1')->name('auth.register');
Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

// ---------- استودیو ساخت ربات، سکه/گردونه، فروشگاه و پنل کاربری ----------
Route::middleware(['auth', 'not-banned'])->group(function (): void {
    Route::post('/marketplace/{listing}/buy', [MarketplaceController::class, 'buy'])
        ->middleware('throttle:15,1')
        ->name('marketplace.buy');

    Route::prefix('/studio')->name('studio.')->group(function (): void {
        Route::get('/', [StudioController::class, 'index'])->name('index');
        Route::post('/bots', [StudioController::class, 'store'])
            ->middleware('throttle:10,1')
            ->name('bots.store');
        Route::get('/bots/{bot}', [StudioController::class, 'show'])->name('bots.show');
        Route::middleware('throttle:40,1')->group(function (): void {
            Route::put('/bots/{bot}', [StudioController::class, 'updateBot'])->name('bots.update');
            Route::delete('/bots/{bot}', [StudioController::class, 'destroyBot'])->name('bots.destroy');
            Route::post('/bots/{bot}/nodes', [StudioController::class, 'storeNode'])->name('bots.nodes.store');
            Route::put('/bots/{bot}/nodes/{node}', [StudioController::class, 'updateNode'])->name('bots.nodes.update');
            Route::post('/bots/{bot}/nodes/{node}/toggle', [StudioController::class, 'toggleNode'])->name('bots.nodes.toggle');
            Route::post('/bots/{bot}/nodes/{node}/duplicate', [StudioController::class, 'duplicateNode'])->name('bots.nodes.duplicate');
            Route::delete('/bots/{bot}/nodes/{node}', [StudioController::class, 'destroyNode'])->name('bots.nodes.destroy');
            Route::post('/bots/{bot}/members/{member}/adjust', [StudioController::class, 'adjustMember'])->name('bots.members.adjust');
            Route::post('/bots/{bot}/support/{message}/reply', [StudioController::class, 'replySupport'])->name('bots.support.reply');
            Route::post('/bots/{bot}/locks', [StudioController::class, 'storeLock'])->name('bots.locks.store');
            Route::delete('/bots/{bot}/locks/{lock}', [StudioController::class, 'destroyLock'])->name('bots.locks.destroy');
            Route::post('/bots/{bot}/bundles', [StudioController::class, 'storeBundle'])->name('bots.bundles.store');
            Route::post('/bots/{bot}/blueprint', [StudioController::class, 'importBlueprint'])->name('bots.blueprint.import');
            Route::post('/bots/{bot}/sell', [StudioController::class, 'listForSale'])->name('bots.sell');
            Route::post('/bots/{bot}/sync', [StudioController::class, 'syncTelegram'])->name('bots.sync');
            Route::post('/bots/{bot}/moderation', [StudioController::class, 'updateModeration'])->name('bots.moderation');
            Route::post('/bots/{bot}/rules', [StudioController::class, 'storeTextRule'])->name('bots.rules.store');
            Route::delete('/bots/{bot}/rules/{rule}', [StudioController::class, 'destroyTextRule'])->name('bots.rules.destroy');
            Route::post('/bots/{bot}/kv', [StudioController::class, 'storeKvEntry'])->name('bots.kv.store');
            Route::delete('/bots/{bot}/kv/{entry}', [StudioController::class, 'destroyKvEntry'])->name('bots.kv.destroy');
            Route::post('/bots/{bot}/claims/{claim}', [StudioController::class, 'decideClaim'])->name('bots.claims.decide');
            Route::post('/bots/{bot}/simulator/reset', [StudioController::class, 'simulatorReset'])->name('bots.simulator.reset');
        });
        Route::post('/bots/{bot}/broadcasts', [StudioController::class, 'sendBroadcast'])
            ->middleware('throttle:10,1')
            ->name('bots.broadcasts.store');
        Route::get('/bots/{bot}/broadcasts/{broadcast}/status', [StudioController::class, 'broadcastStatus'])
            ->name('bots.broadcasts.status');
        Route::get('/bots/{bot}/simulator', [StudioController::class, 'simulator'])->name('bots.simulator');
        Route::post('/bots/{bot}/simulator/dispatch', [StudioController::class, 'simulatorDispatch'])
            ->middleware('throttle:60,1')
            ->name('bots.simulator.dispatch');
    });

    Route::prefix('/coins')->name('coins.')->group(function (): void {
        Route::get('/', [CoinsController::class, 'index'])->name('index');
        Route::post('/wheel', [CoinsController::class, 'spinWheel'])
            ->middleware('throttle:30,1')
            ->name('wheel');
        Route::post('/transfer', [CoinsController::class, 'transfer'])
            ->middleware('throttle:15,1')
            ->name('transfer');
        Route::post('/orders', [CoinsController::class, 'storeOrder'])
            ->middleware('throttle:15,1')
            ->name('orders.store');
        Route::get('/gateway/sandbox/{authority}', [CoinsController::class, 'sandboxCheckout'])->name('gateway.sandbox');
        Route::post('/gateway/sandbox/{authority}', [CoinsController::class, 'sandboxSubmit'])->name('gateway.sandbox.submit');
    });

    Route::post('/f/{code}/react', [BundleController::class, 'react'])
        ->middleware('throttle:30,1')
        ->name('files.react');
    Route::post('/f/{code}/bookmark', [BundleController::class, 'bookmark'])
        ->middleware('throttle:30,1')
        ->name('files.bookmark');

    Route::prefix('/account')->name('account.')->group(function (): void {
        Route::get('/', [AccountController::class, 'index'])->name('index');
        Route::get('/tickets', [AccountController::class, 'tickets'])->name('tickets.index');
        Route::post('/tickets', [AccountController::class, 'storeTicket'])
            ->middleware('throttle:10,1')
            ->name('tickets.store');
        Route::get('/tickets/{ticket}', [AccountController::class, 'showTicket'])->name('tickets.show');
        Route::post('/tickets/{ticket}/reply', [AccountController::class, 'replyTicket'])
            ->middleware('throttle:20,1')
            ->name('tickets.reply');
    });
});

// ---------- پنل مدیریت وب ----------
Route::prefix('/admin')->name('admin.')->middleware(['auth', 'not-banned', 'admin'])->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    Route::middleware('permission:media')->group(function (): void {
        Route::get('/bundles', [BundleAdminController::class, 'index'])->name('bundles.index');
        Route::get('/bundles/export/csv', [BundleAdminController::class, 'exportCsv'])->name('bundles.export');
        Route::post('/bundles/bulk-delete', [BundleAdminController::class, 'bulkDelete'])->name('bundles.bulk-delete');
        Route::get('/bundles/{bundle}/edit', [BundleAdminController::class, 'edit'])->name('bundles.edit');
        Route::put('/bundles/{bundle}', [BundleAdminController::class, 'update'])->name('bundles.update');
        Route::delete('/bundles/{bundle}', [BundleAdminController::class, 'destroy'])->name('bundles.destroy');
        Route::delete('/bundles/{bundle}/items/{item}', [BundleAdminController::class, 'destroyItem'])->name('bundles.items.destroy');
        Route::post('/bundles/{bundle}/channel', [BundleAdminController::class, 'postToChannel'])->name('bundles.channel');

        Route::get('/categories', [CategoryAdminController::class, 'index'])->name('categories.index');
        Route::post('/categories', [CategoryAdminController::class, 'store'])->name('categories.store');
        Route::delete('/categories/{category}', [CategoryAdminController::class, 'destroy'])->name('categories.destroy');
    });

    Route::middleware('permission:upload')->group(function (): void {
        Route::get('/bundles/create', [BundleAdminController::class, 'create'])->name('bundles.create');
        Route::post('/bundles', [BundleAdminController::class, 'store'])->name('bundles.store');
    });

    Route::middleware('permission:locks')->prefix('/locks')->name('locks.')->group(function (): void {
        Route::get('/', [LockAdminController::class, 'index'])->name('index');
        Route::post('/', [LockAdminController::class, 'store'])->name('store');
        Route::post('/settings', [LockAdminController::class, 'updateChannelsSettings'])->name('settings');
        Route::post('/{lock}/toggle', [LockAdminController::class, 'toggle'])->name('toggle');
        Route::delete('/{lock}', [LockAdminController::class, 'destroy'])->name('destroy');
    });

    Route::middleware('permission:ads')->prefix('/ads')->name('ads.')->group(function (): void {
        Route::get('/', [AdAdminController::class, 'index'])->name('index');
        Route::post('/', [AdAdminController::class, 'store'])->name('store');
        Route::post('/global', [AdAdminController::class, 'toggleGlobal'])->name('global');
        Route::post('/{ad}/toggle', [AdAdminController::class, 'toggle'])->name('toggle');
        Route::delete('/{ad}', [AdAdminController::class, 'destroy'])->name('destroy');
    });

    Route::middleware('permission:broadcast')->prefix('/broadcasts')->name('broadcasts.')->group(function (): void {
        Route::get('/', [BroadcastAdminController::class, 'index'])->name('index');
        Route::post('/', [BroadcastAdminController::class, 'store'])->name('store');
        Route::post('/{broadcast}/cancel', [BroadcastAdminController::class, 'cancel'])->name('cancel');
        Route::get('/{broadcast}/status', [BroadcastAdminController::class, 'statusJson'])->name('status');
    });

    Route::middleware('permission:tickets')->prefix('/tickets')->name('tickets.')->group(function (): void {
        Route::get('/', [TicketAdminController::class, 'index'])->name('index');
        Route::get('/{ticket}', [TicketAdminController::class, 'show'])->name('show');
        Route::post('/{ticket}/reply', [TicketAdminController::class, 'reply'])->name('reply');
        Route::post('/{ticket}/close', [TicketAdminController::class, 'close'])->name('close');
        Route::post('/{ticket}/reopen', [TicketAdminController::class, 'reopen'])->name('reopen');
    });

    Route::middleware('permission:users')->prefix('/users')->name('users.')->group(function (): void {
        Route::get('/', [UserAdminController::class, 'index'])->name('index');
        Route::post('/{user}/ban', [UserAdminController::class, 'toggleBan'])->name('ban');
        Route::post('/{user}/role', [UserAdminController::class, 'updateRole'])->middleware('can:owner')->name('role');
        Route::post('/{user}/economy', [UserAdminController::class, 'adjustEconomy'])->middleware('can:owner')->name('economy');
    });

    Route::middleware('permission:users')->prefix('/orders')->name('orders.')->group(function (): void {
        Route::get('/', [OrderAdminController::class, 'index'])->name('index');
        Route::post('/{order}/decide', [OrderAdminController::class, 'decide'])->middleware('can:owner')->name('decide');
        Route::post('/claims/{claim}/decide', [OrderAdminController::class, 'decideClaim'])->middleware('can:owner')->name('claims.decide');
    });

    Route::middleware('permission:settings')->prefix('/bots')->name('bots.')->group(function (): void {
        Route::get('/', [BotAdminController::class, 'index'])->name('index');
        Route::post('/{bot}/toggle', [BotAdminController::class, 'toggle'])->name('toggle');
        Route::delete('/{bot}', [BotAdminController::class, 'destroy'])->middleware('can:owner')->name('destroy');
    });

    Route::middleware('permission:settings')->prefix('/settings')->name('settings.')->group(function (): void {
        Route::get('/', [SettingsAdminController::class, 'index'])->name('index');
        Route::post('/', [SettingsAdminController::class, 'update'])->name('update');
        Route::post('/webhook', [SettingsAdminController::class, 'webhookAction'])->middleware('can:owner')->name('webhook');
        Route::post('/maintenance', [SettingsAdminController::class, 'runMaintenance'])->middleware('can:owner')->name('maintenance');
    });

    Route::middleware('permission:settings')->prefix('/builder')->name('builder.')->group(function (): void {
        Route::get('/', [BotBuilderController::class, 'index'])->name('index');
        Route::post('/config', [BotBuilderController::class, 'updateConfig'])->name('config');
        Route::post('/flows', [BotBuilderController::class, 'storeFlow'])->name('flows.store');
        Route::put('/flows/{flow}', [BotBuilderController::class, 'updateFlow'])->name('flows.update');
        Route::post('/flows/{flow}/toggle', [BotBuilderController::class, 'toggleFlow'])->name('flows.toggle');
        Route::delete('/flows/{flow}', [BotBuilderController::class, 'destroyFlow'])->name('flows.destroy');
        Route::post('/sync-commands', [BotBuilderController::class, 'syncCommands'])->middleware('can:owner')->name('sync-commands');
    });

    Route::middleware('permission:settings')->prefix('/simulator')->name('simulator.')->group(function (): void {
        Route::get('/', [SimulatorController::class, 'index'])->name('index');
        Route::post('/dispatch', [SimulatorController::class, 'dispatchUpdate'])
            ->middleware('throttle:60,1')
            ->name('dispatch');
        Route::post('/reset', [SimulatorController::class, 'resetSandbox'])->name('reset');
    });
});
