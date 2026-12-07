<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupSettingsController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BrandingAssetController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ContractController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FirewallController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\NasController;
use App\Http\Controllers\OltController;
use App\Http\Controllers\OnuController;
use App\Http\Controllers\OperationsController;
use App\Http\Controllers\PayController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PortalDomainController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SoftwareUpdateController;
use App\Http\Controllers\UserController;
use App\Support\NasTables;
use Illuminate\Support\Facades\Route;

// Same paths as the legacy front controller (public/index.php), so bookmarks and scripts keep working.
// Coarse permissions are enforced here; controllers check finer ones (…manage) as the legacy code did.

Route::get('/uploads/branding/{file}', BrandingAssetController::class)->where('file', '[A-Za-z0-9._-]+');

// The public pay page: reached only on its own address (App\Http\Middleware\PayHost).
Route::prefix('/pay')->group(function () {
    Route::get('/', [PayController::class, 'page']);
    Route::post('/lookup', [PayController::class, 'lookup'])->middleware('throttle:10,1');
    Route::post('/forget', [PayController::class, 'forget']);
    Route::post('/start', [PayController::class, 'start'])->middleware('throttle:10,1');
    Route::get('/return/{token}', [PayController::class, 'back'])->where('token', '[a-f0-9]{40}')->middleware('throttle:30,1');
    Route::post('/webhook', [PayController::class, 'webhook'])->middleware('throttle:120,1');
});

Route::get('/login', [AuthController::class, 'loginPage']);
Route::post('/login', [AuthController::class, 'login']);
Route::get('/two-factor', [AuthController::class, 'twoFactorPage']);
Route::post('/two-factor', [AuthController::class, 'twoFactor']);
Route::get('/two-factor/setup', [AuthController::class, 'twoFactorSetupPage']);
Route::post('/two-factor/setup', [AuthController::class, 'twoFactorSetup']);
Route::post('/logout', [AuthController::class, 'logout']);

Route::middleware('frweb.auth')->group(function () {
    Route::get('/reauth', [AuthController::class, 'reauthPage']);
    Route::post('/reauth', [AuthController::class, 'reauth']);
    // "Register this server" (RequireRegistration): the console's only page once the grace is over unregistered.
    Route::get('/register', [SettingsController::class, 'register']);

    Route::middleware('permission:dashboard.view')->group(function () {
        Route::get('/', [DashboardController::class, 'dashboard']);
        Route::get('/dashboard', [DashboardController::class, 'dashboard']);
        Route::get('/fragments/{fragment}', [DashboardController::class, 'fragment'])->whereIn('fragment', ['dashboard-kpis', 'dashboard-fibre', 'dashboard-nas', 'dashboard-rejects']);
    });

    // The top bar's search; each kind of result checks its own permission.
    Route::get('/search', [SearchController::class, 'search']);

    // Profile (every signed-in operator).
    Route::get('/profile', [ProfileController::class, 'profile']);
    Route::post('/profile/save', [ProfileController::class, 'save']);
    Route::post('/profile/language', [ProfileController::class, 'language']);
    Route::middleware('recent-auth')->group(function () {
        Route::post('/profile/password', [ProfileController::class, 'password']);
        Route::get('/profile/2fa/setup', [ProfileController::class, 'twoFactorSetup']);
        Route::post('/profile/2fa/start', [ProfileController::class, 'twoFactorStart']);
        Route::post('/profile/2fa/enable', [ProfileController::class, 'twoFactorEnable']);
        Route::post('/profile/2fa/disable', [ProfileController::class, 'twoFactorDisable']);
    });

    // The user guide moved to pingomni.com: old links to /docs go there, for every operator.
    Route::get('/docs', [SettingsController::class, 'docs']);

    // Settings and portal users (settings.manage: superadmin).
    Route::middleware('permission:settings.manage')->group(function () {
        Route::get('/settings', [SettingsController::class, 'settings']);
        Route::get('/settings/notifications/{channel}', [SettingsController::class, 'legacyNotificationPage'])->whereIn('channel', ['general', 'sms', 'email']);
        Route::post('/settings/branding/name', [SettingsController::class, 'saveCompanyName']);
        Route::post('/settings/backups/run', [BackupSettingsController::class, 'runNow']);
        Route::post('/settings/update/check', [SoftwareUpdateController::class, 'check']);
        Route::get('/settings/update/status', [SoftwareUpdateController::class, 'status']);
        // The update buttons post here; a browser left on these addresses (a reload, Back, a reopened tab after the
        // update) lands on Settings instead of an error.
        Route::get('/settings/update/{action}', static fn () => redirect('/settings'))->whereIn('action', ['check', 'start', 'move']);
        Route::get('/settings/domain/status', [PortalDomainController::class, 'status']);
        Route::get('/settings/firewall/status', [FirewallController::class, 'status']);
        Route::post('/settings/firewall/confirm', [FirewallController::class, 'confirm']);
        Route::middleware('recent-auth')->prefix('/settings/firewall')->group(function () {
            Route::post('/management', [FirewallController::class, 'management']);
            Route::post('/rules', [FirewallController::class, 'addRule']);
            Route::post('/rules/{id}', [FirewallController::class, 'updateRule'])->whereNumber('id');
            Route::post('/rules/{id}/toggle', [FirewallController::class, 'toggleRule'])->whereNumber('id');
            Route::post('/rules/{id}/move', [FirewallController::class, 'moveRule'])->whereNumber('id');
            Route::post('/rules/{id}/delete', [FirewallController::class, 'deleteRule'])->whereNumber('id');
            Route::post('/template', [FirewallController::class, 'template']);
            Route::post('/enable', [FirewallController::class, 'enable']);
            Route::post('/disable', [FirewallController::class, 'disable']);
            Route::post('/apply', [FirewallController::class, 'apply']);
        });
        Route::middleware('recent-auth')->group(function () {
            Route::post('/settings/license', [SettingsController::class, 'saveLicense']);
            Route::post('/settings/retention', [SettingsController::class, 'saveRetention']);
            Route::post('/settings/currency', [SettingsController::class, 'saveCurrency']);
            Route::post('/settings/domain', [PortalDomainController::class, 'save']);
            Route::post('/settings/timezone', [SettingsController::class, 'saveTimezone']);
            Route::post('/settings/update/start', [SoftwareUpdateController::class, 'start']);
            Route::post('/settings/update/move', [SoftwareUpdateController::class, 'move']);
            Route::post('/settings/backups/local', [BackupSettingsController::class, 'local']);
        });

        // RadiusOne Pro (License::FEATURES): changes need an active licence.
        Route::middleware('pro:branding')->group(function () {
            Route::post('/settings/branding/logo', [SettingsController::class, 'saveLogo']);
            Route::post('/settings/branding/logo/delete', [SettingsController::class, 'deleteLogo']);
            Route::post('/settings/branding/logo/url', [SettingsController::class, 'saveLogoUrl']);
        });
        Route::middleware('pro:notifications')->group(function () {
            Route::post('/settings/notifications/templates', [SettingsController::class, 'saveNotificationTemplates']);
            Route::post('/settings/notifications/bulk-preview', [SettingsController::class, 'notificationBulkPreview']);
            Route::post('/settings/notifications/bulk-confirm', [SettingsController::class, 'notificationBulkConfirm']);
            Route::post('/settings/notifications/{channel}-test', [SettingsController::class, 'testGateway'])->whereIn('channel', ['email', 'sms']);
            Route::post('/settings/notifications/admin/telegram-chats', [SettingsController::class, 'telegramChats']);
            Route::post('/settings/notifications/admin/{kind}', [SettingsController::class, 'sendAdminAlert'])->whereIn('kind', ['test', 'report']);
            foreach (['general', 'sms-template', 'email-template', 'send-sms'] as $legacy) {
                Route::post('/settings/notifications/' . $legacy, [SettingsController::class, 'notificationLegacy']);
            }
            Route::middleware('recent-auth')->group(function () {
                Route::post('/settings/notifications/sms-gateway', [SettingsController::class, 'saveSmsGateway']);
                Route::post('/settings/notifications/email-gateway', [SettingsController::class, 'saveEmailGateway']);
                Route::post('/settings/notifications/admin', [SettingsController::class, 'saveAdminAlerts']);
            });
        });
        Route::middleware('pro:billing')->group(function () {
            Route::post('/settings/documents', [SettingsController::class, 'saveDocuments']);
            Route::get('/settings/documents/preview/{kind}', [SettingsController::class, 'previewDocument'])->whereIn('kind', ['request', 'receipt']);
        });
        Route::middleware('pro:contracts')->group(function () {
            Route::post('/settings/contracts', [SettingsController::class, 'saveContractTemplate']);
            Route::get('/settings/contracts/preview', [SettingsController::class, 'previewContract']);
            Route::post('/settings/pay/test/{provider}/{mode}', [SettingsController::class, 'testPayService'])->whereIn('provider', ['pok', 'stripe'])->whereIn('mode', ['test', 'live'])->middleware('recent-auth');
            Route::post('/settings/pay', [SettingsController::class, 'savePayPage'])->middleware('recent-auth');
        });
        Route::middleware('pro:backups')->group(function () {
            Route::post('/settings/backups/destinations/{id}/test', [BackupSettingsController::class, 'test'])->where('id', '[0-9a-f]{12}');
            Route::middleware('recent-auth')->group(function () {
                Route::post('/settings/backups/passphrase', [BackupSettingsController::class, 'passphrase']);
                Route::post('/settings/backups/destinations', [BackupSettingsController::class, 'save']);
                Route::post('/settings/backups/destinations/{id}/delete', [BackupSettingsController::class, 'delete'])->where('id', '[0-9a-f]{12}');
            });
        });

        foreach (['/settings/users', '/portal-users'] as $base) {
            Route::get($base, [UserController::class, 'index']);
            Route::get($base . '/create', [UserController::class, 'form']);
            Route::get($base . '/{id}/edit', [UserController::class, 'form'])->whereNumber('id');
            Route::middleware('recent-auth')->group(function () use ($base) {
                Route::post($base . '/save', [UserController::class, 'save']);
                Route::post($base . '/{id}/delete', [UserController::class, 'delete'])->whereNumber('id');
            });
        }
    });

    // Clients.
    Route::middleware('permission:clients.view')->group(function () {
        Route::get('/sessions', [SessionController::class, 'index']);
        Route::get('/clients', [ClientController::class, 'index']);
        Route::get('/clients/export', [ClientController::class, 'export']);
        Route::get('/clients/create', [ClientController::class, 'form']);
        Route::get('/clients/{username}/edit', [ClientController::class, 'form']);
        Route::get('/clients/{username}/overview', [ClientController::class, 'overview']);
        Route::get('/clients/{username}/panel', [ClientController::class, 'panel']);
        Route::get('/clients/{username}/line', [ClientController::class, 'lineCheck']);
        Route::get('/clients/{username}/usage', [ClientController::class, 'usage']);
        Route::get('/clients/{username}/traffic', [ClientController::class, 'traffic']);
        Route::get('/clients/{username}/diagnostics', [ClientController::class, 'diagnostics']);
        Route::post('/clients/save', [ClientController::class, 'save']);
        Route::post('/clients/bulk', [ClientController::class, 'bulk']);
        Route::post('/clients/bulk-purge', [ClientController::class, 'bulkPurge'])->middleware('recent-auth');
        Route::post('/clients/{username}/suspension', [ClientController::class, 'suspension'])->middleware('recent-auth');
        Route::post('/clients/{username}/delete', [ClientController::class, 'delete']);
        Route::post('/clients/{username}/device', [ClientController::class, 'device']);
        Route::post('/clients/{username}/restore', [ClientController::class, 'restore'])->middleware('recent-auth');
        Route::post('/clients/{username}/purge', [ClientController::class, 'purge'])->middleware('recent-auth');
        Route::post('/clients/{username}/disconnect', [ClientController::class, 'disconnect']);
        Route::post('/clients/{username}/reveal-password', [ClientController::class, 'revealPassword'])->middleware('recent-auth');
        Route::post('/documents/{id}/delete', [ClientController::class, 'documentDelete'])->whereNumber('id');
        Route::get('/documents/{id}/download', [ClientController::class, 'documentDownload'])->whereNumber('id');
    });

    // Network operations queue.
    Route::middleware('permission:operations.view')->group(function () {
        Route::get('/operations', [OperationsController::class, 'index']);
        Route::post('/operations/{id}/retry', [OperationsController::class, 'retry'])->whereNumber('id')->middleware('recent-auth');
    });

    // Services and static IP pools.
    Route::middleware('permission:services.view')->group(function () {
        Route::get('/services', [ServiceController::class, 'index']);
        Route::get('/services/create', [ServiceController::class, 'form']);
        Route::get('/services/{id}/edit', [ServiceController::class, 'form'])->whereNumber('id');
        Route::post('/services/save', [ServiceController::class, 'save']);
        Route::post('/services/{id}/delete', [ServiceController::class, 'delete'])->whereNumber('id');
        Route::get('/services/ip-pools', [ServiceController::class, 'pools']);
        Route::get('/services/ip-pools/create', [ServiceController::class, 'poolForm']);
        Route::get('/services/ip-pools/{id}/edit', [ServiceController::class, 'poolForm'])->whereNumber('id');
        Route::post('/services/ip-pools/save', [ServiceController::class, 'poolSave']);
        Route::post('/services/ip-pools/{id}/delete', [ServiceController::class, 'poolDelete'])->whereNumber('id');
    });

    // NAS devices and monitoring.
    // OLTs and their ONUs.
    Route::middleware('permission:nas.view')->group(function () {
        Route::get('/onus', [OnuController::class, 'index']);
        Route::get('/ports', [OltController::class, 'ports']);
        Route::get('/olts', [OltController::class, 'index']);
        Route::get('/olts/mapping', [OltController::class, 'mapping']);
        Route::get('/olts/changelog', [OltController::class, 'changelog']);
        Route::post('/clients/{username}/onu', [OltController::class, 'link']);
        Route::post('/clients/{username}/onu/unlink', [OltController::class, 'unlink']);
        Route::middleware('permission:nas.manage')->group(function () {
            Route::get('/olts/create', [OltController::class, 'form']);
            Route::get('/olts/{id}/edit', [OltController::class, 'form'])->whereNumber('id');
            Route::post('/olts/save', [OltController::class, 'save']);
            Route::post('/olts/{id}/save', [OltController::class, 'save'])->whereNumber('id');
            Route::post('/olts/{id}/test', [OltController::class, 'test'])->whereNumber('id');
            Route::post('/olts/{id}/sync', [OltController::class, 'sync'])->whereNumber('id');
            Route::post('/olts/{id}/delete', [OltController::class, 'delete'])->whereNumber('id');
            Route::post('/olts/{id}/backup', [OltController::class, 'backup'])->whereNumber('id');
            Route::post('/olts/{id}/write-config', [OltController::class, 'writeConfig'])->whereNumber('id');
            Route::get('/olts/{id}/cli', [OltController::class, 'cli'])->whereNumber('id');
            Route::post('/olts/{id}/terminal', [OltController::class, 'terminal'])->whereNumber('id');
            Route::post('/olts/{id}/console', [OltController::class, 'console'])->whereNumber('id');
            Route::post('/olts/{id}/console/{session}/{action?}', [OltController::class, 'console'])->whereNumber('id')->where('session', '[a-f0-9]{32}')->whereIn('action', ['close']);
            Route::post('/olts/{id}/settings/{what}', [OltController::class, 'setting'])->whereNumber('id')->whereIn('what', ['ntp', 'vlans', 'vlan-edit', 'uplink-vlans', 'uplink-desc']);
            Route::post('/olts/{id}/ports/{ifIndex}/{action}', [OltController::class, 'port'])->whereNumber(['id', 'ifIndex'])->whereIn('action', ['autofind-on', 'autofind-off', 'restart-onus', 'off', 'on']);
            Route::post('/olts/{id}/cards/{frame}/{slot}/restart', [OltController::class, 'card'])->whereNumber(['id', 'frame', 'slot']);
            Route::get('/olts/{id}/backups/{backup}', [OltController::class, 'backupFile'])->whereNumber(['id', 'backup']);
            // The only routes that change an OLT, and only for an OLT with "Allow changes from the portal" on.
            Route::get('/olts/{id}/provision', [OnuController::class, 'provision'])->whereNumber('id');
            Route::post('/olts/{id}/provision', [OnuController::class, 'add'])->whereNumber('id');
            Route::post('/olts/{id}/presets', [OnuController::class, 'preset'])->whereNumber('id');
            Route::post('/olts/{id}/presets/{preset}/delete', [OnuController::class, 'presetDelete'])->whereNumber(['id', 'preset']);
            Route::post('/onus/bulk', [OnuController::class, 'bulk']);
            Route::post('/olts/{id}/onus/{onu}/{action}', [OnuController::class, 'change'])->whereNumber(['id', 'onu'])->whereIn('action', ['reboot', 'disable', 'enable', 'describe', 'wan', 'bridge', 'add-speed', 'delete', 'factory-reset', 'move']);
            Route::post('/olts/{id}/onus/{onu}/{what}/{number}', [OnuController::class, 'setting'])->whereNumber(['id', 'onu', 'number'])->whereIn('what', ['service-ports', 'lan', 'lan-vlan', 'eth']);
        });
        Route::get('/olts/{id}/onus/{onu}', [OnuController::class, 'show'])->whereNumber(['id', 'onu']);
        Route::get('/olts/{id}/onus/{onu}/live', [OnuController::class, 'live'])->whereNumber(['id', 'onu']);
        Route::get('/olts/{id}/onus/{onu}/status', [OnuController::class, 'status'])->whereNumber(['id', 'onu']);
        Route::get('/olts/{id}/onus/{onu}/config', [OnuController::class, 'config'])->whereNumber(['id', 'onu']);
        Route::get('/olts/{id}/onus/{onu}/omci-options', [OnuController::class, 'omciOptions'])->whereNumber(['id', 'onu']);
        Route::get('/olts/{id}/onus/{onu}/graph', [OnuController::class, 'graph'])->whereNumber(['id', 'onu']);
        Route::get('/olts/{id}', [OltController::class, 'show'])->whereNumber('id');
        Route::get('/olts/{id}/graph', [OltController::class, 'graph'])->whereNumber('id');
        Route::get('/olts/{id}/macs.csv', [OltController::class, 'macs'])->whereNumber('id');
    });

    Route::middleware('permission:nas.view')->group(function () {
        Route::get('/nas', [NasController::class, 'index']);
        Route::get('/nas/health', [NasController::class, 'health']);
        Route::get('/nas/create', [NasController::class, 'form']);
        Route::get('/nas/{id}/edit', [NasController::class, 'form'])->whereNumber('id');
        Route::get('/nas/{id}/diagnostics', [NasController::class, 'diagnostics'])->whereNumber('id');
        Route::get('/nas/unknown-routers', [NasController::class, 'unknownRouters']);
        // The Access tab (access profiles) was removed; old links open the NAS page.
        Route::get('/nas/{id}/access', fn (string $id) => redirect('/nas/' . (int) $id . '/edit'))->whereNumber('id');
        Route::middleware('recent-auth')->group(function () {
            Route::post('/nas/{id}/snmp', [NasController::class, 'snmpSave'])->whereNumber('id')->middleware('pro:monitoring');
            Route::post('/nas/save', [NasController::class, 'save']);
            Route::post('/nas/{id}/diagnostics/capture', [NasController::class, 'startCapture'])->whereNumber('id');
            Route::post('/nas/{id}/delete', [NasController::class, 'delete'])->whereNumber('id');
        });

        Route::get('/devices', [MonitoringController::class, 'devices']);
        Route::get('/devices/inventory.csv', [MonitoringController::class, 'inventory']);
        Route::get('/monitoring', [MonitoringController::class, 'index']);
        Route::get('/monitoring/live', [MonitoringController::class, 'live']);
        Route::get('/monitoring/server', [MonitoringController::class, 'server']);
        Route::get('/monitoring/server/live', [MonitoringController::class, 'serverLive']);
        Route::post('/monitoring/server/restart', [MonitoringController::class, 'restartService'])->middleware(['permission:settings.manage', 'recent-auth']);
        // RadiusOne Pro: SNMP polling and each NAS's monitoring, tables and graphs.
        Route::middleware('pro:monitoring')->group(function () {
            Route::post('/monitoring/poll', [MonitoringController::class, 'poll']);
            Route::get('/nas/{id}/monitor', [MonitoringController::class, 'nas'])->whereNumber('id');
            Route::get('/nas/{id}/monitor/live', [MonitoringController::class, 'nasLive'])->whereNumber('id');
            Route::get('/nas/{id}/monitor/tables/{table}', [MonitoringController::class, 'nasTable'])->whereNumber('id')->whereIn('table', array_keys(NasTables::TABLES));
            Route::get('/nas/{id}/monitor/graph', [MonitoringController::class, 'trafficGraph'])->whereNumber('id');
            Route::get('/nas/{id}/monitor/health', [MonitoringController::class, 'healthGraph'])->whereNumber('id');
            Route::get('/nas/{id}/monitor/temperature', [MonitoringController::class, 'temperatureGraph'])->whereNumber('id');
        });
    });

    // Billing (RadiusOne Pro).
    Route::middleware(['permission:billing.view', 'pro:billing'])->group(function () {
        Route::get('/billing', [BillingController::class, 'index']);
        Route::get('/billing/export', [BillingController::class, 'export']);
        Route::get('/billing/invoices/create', [BillingController::class, 'form']);
        Route::get('/billing/invoices/{id}', [BillingController::class, 'show'])->whereNumber('id');
        Route::get('/billing/invoices/{id}/edit', [BillingController::class, 'form'])->whereNumber('id');
        Route::get('/billing/invoices/{id}/draft-pdf', [BillingController::class, 'draftPdf'])->whereNumber('id');
        Route::get('/billing/invoices/{id}/payment-pdf', [BillingController::class, 'paymentPdf'])->whereNumber('id');
        Route::post('/billing/invoices/save', [BillingController::class, 'save']);
        Route::post('/billing/invoices/{id}/payment', [BillingController::class, 'paymentSave'])->whereNumber('id');
        Route::post('/billing/invoices/{id}/payment/new', [BillingController::class, 'paymentStart'])->whereNumber('id');
        Route::post('/billing/invoices/{id}/classify', [BillingController::class, 'classify'])->whereNumber('id')->middleware('recent-auth');
        Route::post('/billing/invoices/{id}/void', [BillingController::class, 'void'])->whereNumber('id');
        Route::post('/billing/invoices/{id}/delete', [BillingController::class, 'delete'])->whereNumber('id');
        Route::post('/billing/generate', [BillingController::class, 'generate']);
    });

    // Contracts (RadiusOne Pro).
    Route::middleware(['permission:billing.view', 'pro:contracts'])->group(function () {
        Route::get('/contracts', [ContractController::class, 'index']);
        Route::get('/contracts/create', [ContractController::class, 'form']);
        Route::post('/contracts/save', [ContractController::class, 'save']);
        Route::get('/contracts/{id}', [ContractController::class, 'show'])->whereNumber('id');
        Route::get('/contracts/{id}/pdf', [ContractController::class, 'pdf'])->whereNumber('id');
        Route::post('/contracts/{id}/cancel', [ContractController::class, 'cancel'])->whereNumber('id');
        Route::get('/payments', [PaymentController::class, 'index']);
        Route::get('/payments/export', [PaymentController::class, 'export']);
        Route::get('/payments/{id}', [PaymentController::class, 'show'])->whereNumber('id');
        Route::post('/payments/{id}/check', [PaymentController::class, 'check'])->whereNumber('id')->middleware('throttle:20,1');
        Route::post('/payments/{id}/review', [PaymentController::class, 'review'])->whereNumber('id');
    });

    Route::get('/reports', [ReportsController::class, 'reports'])->middleware('permission:reports.view');
    Route::get('/logs', [ReportsController::class, 'logs'])->middleware('permission:logs.view');
});
