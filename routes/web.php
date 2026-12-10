<?php

use App\Http\Controllers\Accounting\AccountController;
use App\Http\Controllers\Accounting as A;
use App\Http\Controllers\Accounting\ConsolidatedStatementController;
use App\Http\Controllers\Accounting\GeneralLedgerController;
use App\Http\Controllers\Accounting\JournalEntryController;
use App\Http\Controllers\Accounting\TrialBalanceController;
use App\Http\Controllers\ActiveContextController;
use App\Http\Controllers\ApprovalRuleController;
use App\Http\Controllers\AssemblyController;
use App\Http\Controllers\AssistantHookController;
use App\Http\Controllers\AssistantSettingsController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\LocalSetupController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\Bookings;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\Clinic;
use App\Http\Controllers\CompanySettingController;
use App\Http\Controllers\Contracts\ContractController;
use App\Http\Controllers\Contracts\ContractTemplateController;
use App\Http\Controllers\CreditNoteController;
use App\Http\Controllers\Crm;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\CustomerPaymentController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardWidgetController;
use App\Http\Controllers\DataTransferController;
use App\Http\Controllers\DocumentCancellationController;
use App\Http\Controllers\DocumentShareController;
use App\Http\Controllers\Equipment as EQ;
use App\Http\Controllers\FeatureRequestController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\Finance\BankAccountController;
use App\Http\Controllers\Finance\ExpenseController;
use App\Http\Controllers\Finance\PaymentRequestController;
use App\Http\Controllers\Finance\RevenueController;
use App\Http\Controllers\Finance\TransferController;
use App\Http\Controllers\FreeformTemplateController;
use App\Http\Controllers\Gym;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HR\AdminRequestController;
use App\Http\Controllers\HR\AdminRequestLineController;
use App\Http\Controllers\HR\EmployeeController;
use App\Http\Controllers\HR\HrOperationsController;
use App\Http\Controllers\HR\HrReportController;
use App\Http\Controllers\HR\HrSettingsController;
use App\Http\Controllers\HR\NationalityController;
use App\Http\Controllers\HR\PayrollController;
use App\Http\Controllers\HR\SelfServiceController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\InventoryOperationController;
use App\Http\Controllers\InventoryReportController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LineImportController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\LookupController;
use App\Http\Controllers\Manufacturing as Mfg;
use App\Http\Controllers\MessagingSettingsController;
use App\Http\Controllers\ModuleSettingsController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\NumberingController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\Portal;
use App\Http\Controllers\Portal\PortalUserController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\PosRegisterController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Projects as PR;
use App\Http\Controllers\PurchaseDraftController;
use App\Http\Controllers\PurchaseInvoiceController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\Purchases as P;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\RealEstate;
use App\Http\Controllers\RecycleBinController;
use App\Http\Controllers\ReleaseNotesController;
use App\Http\Controllers\RemoteAccessController;
use App\Http\Controllers\Reports\InsightsController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Reports\ReportExportController;
use App\Http\Controllers\Reports\ReportTemplateController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\Sales as S;
use App\Http\Controllers\Sales\CommissionController;
use App\Http\Controllers\Sales\CommissionPlanController;
use App\Http\Controllers\Sales\CustomerGroupController;
use App\Http\Controllers\Sales\PromotionController;
use App\Http\Controllers\Sales\RecurringInvoiceController;
use App\Http\Controllers\Sales\ServicePlanController;
use App\Http\Controllers\Sales\SubscriptionController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SectorPackController;
use App\Http\Controllers\SelfUpdateController;
use App\Http\Controllers\SidebarPreferenceController;
use App\Http\Controllers\StockCountController;
use App\Http\Controllers\StockInController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SuperAdmin\ImpersonationController;
use App\Http\Controllers\SuperAdmin\PlatformController;
use App\Http\Controllers\SuperAdmin\SuperAdminDashboardController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierPaymentController;
use App\Http\Controllers\Support\SupportSettingsController;
use App\Http\Controllers\Support\SurveyController;
use App\Http\Controllers\Support\TicketController;
use App\Http\Controllers\SyncStatusController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WarehouseController;
use App\Http\Controllers\WorkOrders;
use App\Http\Controllers\Workshop;
use App\Http\Controllers\ZatcaController;
use App\Models\PlatformPage;
use App\Models\SubscriptionPlan;
use App\Services\TenantManager;
use Illuminate\Support\Facades\Route;

// Home redirect
// Terms of service and privacy policy (public).
Route::get('/legal/{slug}', function (string $slug) {
    $page = PlatformPage::content($slug);

    return response()->view('legal.page', ['page' => $page, 'html' => PlatformPage::html($page['body'])]);
})->whereIn('slug', array_keys(PlatformPage::PAGES))->name('legal.show');

// Uptime monitoring (database, queue, scheduler heartbeat, backup age).
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');

// Payment provider callback: authenticated by its secret token and a read-back of the payment.
Route::post('/webhooks/moyasar', [PaymentController::class, 'webhook'])->middleware('throttle:payment-webhook')->name('webhooks.moyasar');

// AI assistant: Telegram and WhatsApp deliver incoming messages here (each proves itself with its secret / signature).
Route::middleware('throttle:240,1')->prefix('assistant/hooks')->name('assistant.hooks.')->group(function () {
    Route::post('/telegram/{key}', [AssistantHookController::class, 'telegram'])->name('telegram');
    Route::get('/whatsapp/{key}', [AssistantHookController::class, 'whatsappVerify'])->name('whatsapp.verify');
    Route::post('/whatsapp/{key}', [AssistantHookController::class, 'whatsapp'])->name('whatsapp');
});

Route::get('/', function () {
    if (auth()->check()) {
        if (auth()->user()->isSuperAdmin() && ! app(TenantManager::class)->isImpersonating()) {
            return redirect()->route('super-admin.dashboard');
        }

        return redirect()->route('dashboard');
    }

    // A local install has no landing page: first run sets the company up, then it is the login.
    if (config('app.local_install')) {
        return redirect()->route(LocalSetupController::isOpen() ? 'setup' : 'login');
    }

    // A company's own subdomain goes to its login; the platform domain shows the landing page.
    if (app(TenantManager::class)->getCompany()) {
        return redirect()->route('login');
    }

    return Inertia\Inertia::render('Landing', [
        'plans' => SubscriptionPlan::where('is_active', true)->orderBy('price_monthly')
            ->get(['id', 'name_ar', 'description_ar', 'price_monthly', 'price_yearly', 'max_users', 'max_branches', 'max_invoices_per_month', 'modules', 'is_popular', 'trial_days']),
        'countries' => count(config('countries')),
    ]);
})->name('home');

// Customer portal: its own sign-in (e-mailed code) and its own guard, the company in the path.
Route::prefix('portal/{company}')->whereNumber('company')->middleware('portal.tenant')->name('customer-portal.')->group(function () {
    Route::get('/login', [Portal\AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [Portal\AuthController::class, 'sendCode'])->middleware('throttle:20,1')->name('send-code');
    Route::get('/verify', [Portal\AuthController::class, 'showVerify'])->name('verify');
    Route::post('/verify', [Portal\AuthController::class, 'verify'])->middleware('throttle:20,1')->name('verify.check');

    Route::middleware('portal.auth')->group(function () {
        Route::post('/logout', [Portal\AuthController::class, 'logout'])->name('logout');
        Route::get('/', [Portal\AccountController::class, 'home'])->name('home');
        Route::get('/invoices', [Portal\AccountController::class, 'invoices'])->name('invoices.index');
        Route::get('/invoices/{invoice}', [Portal\AccountController::class, 'invoice'])->whereNumber('invoice')->name('invoices.show');
        Route::get('/statement', [Portal\AccountController::class, 'statement'])->name('statement');
        Route::get('/payments', [Portal\AccountController::class, 'payments'])->name('payments');
        Route::get('/tickets', [Portal\TicketController::class, 'index'])->name('tickets.index');
        Route::get('/tickets/create', [Portal\TicketController::class, 'create'])->name('tickets.create');
        Route::post('/tickets', [Portal\TicketController::class, 'store'])->middleware('throttle:portal-writes')->name('tickets.store');
        Route::get('/tickets/{ticket}', [Portal\TicketController::class, 'show'])->whereNumber('ticket')->name('tickets.show');
        Route::post('/tickets/{ticket}/reply', [Portal\TicketController::class, 'reply'])->middleware('throttle:portal-writes')->name('tickets.reply');
        Route::post('/tickets/{ticket}/rate', [Portal\TicketController::class, 'rate'])->middleware('throttle:portal-writes')->name('tickets.rate');
        Route::get('/contracts', [Portal\ContractController::class, 'index'])->name('contracts.index');
        Route::get('/contracts/{contract}', [Portal\ContractController::class, 'show'])->whereNumber('contract')->name('contracts.show');
        Route::post('/contracts/{contract}/accept', [Portal\ContractController::class, 'accept'])->middleware('throttle:portal-writes')->name('contracts.accept');
        Route::get('/subscriptions', [Portal\ServiceController::class, 'subscriptions'])->name('subscriptions.index');
        Route::get('/subscriptions/{subscription}', [Portal\ServiceController::class, 'subscription'])->whereNumber('subscription')->name('subscriptions.show');
        Route::post('/subscriptions/{subscription}/request', [Portal\ServiceController::class, 'requestChange'])->middleware('throttle:portal-writes')->name('subscriptions.request');
        Route::get('/bookings', [Portal\BookingController::class, 'index'])->name('bookings.index');
        Route::get('/bookings/new', [Portal\BookingController::class, 'create'])->name('bookings.create');
        Route::get('/bookings/slots', [Portal\BookingController::class, 'slots'])->name('bookings.slots');
        Route::post('/bookings', [Portal\BookingController::class, 'store'])->middleware('throttle:portal-writes')->name('bookings.store');
        Route::get('/bookings/{booking}', [Portal\BookingController::class, 'show'])->whereNumber('booking')->name('bookings.show');
        Route::post('/bookings/{booking}/cancel', [Portal\BookingController::class, 'cancel'])->whereNumber('booking')->middleware('throttle:portal-writes')->name('bookings.cancel');
        Route::get('/work-orders', [Portal\WorkOrderController::class, 'index'])->name('work-orders.index');
        Route::get('/work-orders/{order}', [Portal\WorkOrderController::class, 'show'])->whereNumber('order')->name('work-orders.show');
        Route::get('/projects', [Portal\ServiceController::class, 'projects'])->name('projects.index');
        Route::get('/projects/{project}', [Portal\ServiceController::class, 'project'])->whereNumber('project')->name('projects.show');
    });
});

// Localization Switcher
// Customer-facing signed links (no login): document PDF and account statement.
Route::middleware(['signed', 'throttle:60,1'])->prefix('share/{company}')->whereNumber('company')->name('share.')->group(function () {
    Route::get('/pdf/{type}/{id}', [DocumentShareController::class, 'sharedPdf'])->whereNumber('id')->name('pdf');
    Route::get('/statement/{customer}', [DocumentShareController::class, 'portal'])->whereNumber('customer')->name('statement');
    Route::get('/ticket-survey/{ticket}', [SurveyController::class, 'show'])->whereNumber('ticket')->name('ticket-survey');
    Route::post('/ticket-survey/{ticket}', [SurveyController::class, 'rate'])->whereNumber('ticket')->name('ticket-survey.rate');
});

Route::post('/locale/switch', [LocaleController::class, 'switch'])->name('locale.switch');

// Google OAuth
Route::get('/auth/google', [GoogleAuthController::class, 'redirectToGoogle'])->name('auth.google');
Route::get('/auth/google/callback', [GoogleAuthController::class, 'handleGoogleCallback'])->name('auth.google.callback');

// Authenticated ERP Routes
Route::middleware(['auth'])->group(function () {
    // 2. Profile
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Own two-factor authentication (profile page).
    Route::prefix('user/two-factor')->name('two-factor.')->middleware('throttle:20,1')->group(function () {
        Route::post('/enable', [TwoFactorController::class, 'enable'])->name('enable');
        Route::post('/confirm', [TwoFactorController::class, 'confirm'])->name('confirm');
        Route::post('/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('recovery-codes');
        Route::delete('/', [TwoFactorController::class, 'disable'])->name('disable');
    });

    // 3. Super Admin Routes
    Route::prefix('super-admin')->name('super-admin.')->group(function () {
        // Leave Impersonation route - requires auth + must be actually impersonating
        Route::post('/impersonate/leave', [ImpersonationController::class, 'leave'])
            ->name('impersonate.leave')
            ->middleware('super_admin');

        Route::middleware(['super_admin', 'two_factor'])->group(function () {
            Route::get('/dashboard', [SuperAdminDashboardController::class, 'index'])->name('dashboard');
            Route::post('/impersonate/{company}', [ImpersonationController::class, 'enter'])->name('impersonate.enter');
            Route::get('/companies/{company}', [PlatformController::class, 'company'])->name('companies.show');
            Route::put('/companies/{company}', [PlatformController::class, 'updateCompany'])->name('companies.update');
            Route::post('/companies/{company}/verify-domain', [PlatformController::class, 'verifyDomain'])->name('companies.verify-domain');
            Route::get('/plans', [PlatformController::class, 'plans'])->name('plans');
            Route::post('/plans', [PlatformController::class, 'savePlan'])->name('plans.store');
            Route::put('/plans/{plan}', [PlatformController::class, 'savePlan'])->name('plans.update');
            Route::get('/invoices', [PlatformController::class, 'invoices'])->name('invoices');
            Route::get('/invoices/{invoice}', [PlatformController::class, 'showInvoice'])->name('invoices.show');
            Route::get('/legal', [PlatformController::class, 'legal'])->name('legal');
            Route::put('/legal/{slug}', [PlatformController::class, 'updateLegal'])->name('legal.update');
            Route::post('/invoices/{invoice}/confirm', [PlatformController::class, 'confirmInvoice'])->name('invoices.confirm');
            Route::post('/invoices/{invoice}/void', [PlatformController::class, 'voidInvoice'])->name('invoices.void');
            Route::get('/audit', [PlatformController::class, 'audit'])->name('audit');
            Route::get('/backups', [PlatformController::class, 'backups'])->name('backups');
            Route::post('/backups', [PlatformController::class, 'runBackup'])->middleware('throttle:6,1')->name('backups.run');
        });
    });

});

// Company (tenant) ERP routes: authenticated user + resolved tenant required.
Route::middleware(['auth', 'verified', 'two_factor', 'tenant', 'plan', 'country.feature', 'erp.authorize', 'throttle:tenant-web'])->group(function () {
    // 1. Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/dashboard/widgets', [DashboardWidgetController::class, 'update'])->name('dashboard.widgets');
    Route::post('/preferences/sidebar', [SidebarPreferenceController::class, 'update'])->name('preferences.sidebar.update');
    Route::delete('/preferences/sidebar', [SidebarPreferenceController::class, 'reset'])->name('preferences.sidebar.reset');
    Route::get('/search', SearchController::class)->name('search');

    // Working branch and fiscal year (sidebar «سياق العمل» card).
    Route::post('/context', [ActiveContextController::class, 'update'])->name('context.update');
    Route::post('/context/branch', [ActiveContextController::class, 'branch'])->name('context.branch');
    Route::post('/context/fiscal-year', [ActiveContextController::class, 'fiscalYear'])->name('context.fiscal-year');
    Route::get('/system/update', [SelfUpdateController::class, 'status'])->name('system.update.status');
    Route::post('/system/update', [SelfUpdateController::class, 'apply'])->middleware('throttle:6,1')->name('system.update.apply');
    Route::get('/settings/sync', [SyncStatusController::class, 'index'])->name('settings.sync');
    Route::post('/settings/sync/hub', [SyncStatusController::class, 'enableHub'])->middleware('throttle:6,1')->name('settings.sync.hub');
    Route::post('/settings/sync/branches', [SyncStatusController::class, 'addBranch'])->middleware('throttle:20,1')->name('settings.sync.branches.add');
    Route::delete('/settings/sync/branches/{node}', [SyncStatusController::class, 'removeBranch'])->whereNumber('node')->name('settings.sync.branches.remove');
    Route::post('/settings/sync/connect', [SyncStatusController::class, 'connect'])->middleware('throttle:6,1')->name('settings.sync.connect');
    Route::post('/settings/sync/disconnect', [SyncStatusController::class, 'disconnect'])->middleware('throttle:6,1')->name('settings.sync.disconnect');
    Route::post('/settings/sync/conflicts/{id}/{action}', [SyncStatusController::class, 'resolve'])->whereNumber('id')->middleware('throttle:30,1')->name('settings.sync.resolve');
    Route::get('/settings/remote-access', [RemoteAccessController::class, 'edit'])->name('settings.remote-access');
    Route::get('/settings/remote-access/status', [RemoteAccessController::class, 'status'])->name('settings.remote-access.status');
    Route::post('/settings/remote-access', [RemoteAccessController::class, 'apply'])->middleware('throttle:6,1')->name('settings.remote-access.apply');

    // Type-ahead lookups for document forms (bounded results).
    Route::prefix('lookup')->name('lookup.')->group(function () {
        Route::get('/customers', [LookupController::class, 'customers'])->name('customers');
        Route::get('/products', [LookupController::class, 'products'])->name('products');
        Route::get('/suppliers', [LookupController::class, 'suppliers'])->name('suppliers');
        Route::get('/list/{name}', [LookupController::class, 'list'])->name('list');
        Route::get('/price', [LookupController::class, 'price'])->name('price');
        Route::post('/lines/import', [LineImportController::class, 'import'])->name('lines.import');
        Route::get('/lines/template', [LineImportController::class, 'template'])->name('lines.template');
    });

    // Files attached to documents (invoices, bills, vouchers, journals, quotations, orders).
    Route::post('/attachments/stage/{kind}', [AttachmentController::class, 'stage'])->name('attachments.stage');
    Route::get('/attachments/file/{attachment}', [AttachmentController::class, 'download'])->name('attachments.download');
    Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy'])->name('attachments.destroy');
    Route::get('/attachments/{kind}/{id}', [AttachmentController::class, 'index'])->name('attachments.index')->whereNumber('id');
    Route::post('/attachments/{kind}/{id}', [AttachmentController::class, 'store'])->name('attachments.store')->whereNumber('id');

    // Private tenant files (attachments) — streamed only to the owning company.
    Route::get('/files/{token}', [FileController::class, 'show'])
        ->where('token', '.*')
        ->name('files.show');

    // Official PDF and "send to customer" for every customer-facing document
    // (type checked against DocumentSharing::TYPES and its own permission).
    Route::prefix('documents/{type}/{id}')->whereNumber('id')->name('documents.')->group(function () {
        Route::get('/pdf', [DocumentShareController::class, 'pdf'])->name('pdf');
        Route::get('/dispatches', [DocumentShareController::class, 'dispatches'])->name('dispatches');
        Route::post('/send', [DocumentShareController::class, 'send'])->middleware('throttle:30,1')->name('send');
    });

    // Company logo, streamed by the app so it never depends on the public/storage symlink.
    Route::get('/company/logo', [CompanySettingController::class, 'showLogo'])->name('company.logo');

    // 4. Sales Module
    Route::prefix('sales')->name('sales.')->group(function () {
        // Invoices
        Route::get('/invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/create', [InvoiceController::class, 'create'])->name('invoices.create');
        Route::post('/invoices', [InvoiceController::class, 'store'])
            ->name('invoices.store')
            ->middleware('throttle:invoices');
        Route::get('/invoices/{invoice}', [InvoiceController::class, 'show'])->name('invoices.show');
        Route::get('/invoices/{invoice}/print', [InvoiceController::class, 'print'])->name('invoices.print');
        Route::get('/invoices/{invoice}/edit', [InvoiceController::class, 'edit'])->name('invoices.edit');
        Route::put('/invoices/{invoice}', [InvoiceController::class, 'update'])->name('invoices.update');
        Route::delete('/invoices/{invoice}', [InvoiceController::class, 'destroy'])->name('invoices.destroy');

        // Quotations
        Route::get('/quotations', [QuotationController::class, 'index'])->name('quotations.index');
        Route::get('/quotations/create', [QuotationController::class, 'create'])->name('quotations.create');
        Route::post('/quotations', [QuotationController::class, 'store'])->name('quotations.store');
        Route::get('/quotations/{quotation}', [QuotationController::class, 'show'])->name('quotations.show');
        Route::delete('/quotations/{quotation}', [QuotationController::class, 'destroy'])->name('quotations.destroy');
        Route::post('/quotations/{quotation}/convert', [QuotationController::class, 'convertToInvoice'])->name('quotations.convert');

        // Clients (Customers)
        Route::get('/customer-groups', [CustomerGroupController::class, 'index'])->name('customer-groups.index');
        Route::get('/customer-groups/create', [CustomerGroupController::class, 'create'])->name('customer-groups.create');
        Route::post('/customer-groups', [CustomerGroupController::class, 'store'])->name('customer-groups.store');
        Route::get('/customer-groups/{group}/edit', [CustomerGroupController::class, 'edit'])->name('customer-groups.edit');
        Route::put('/customer-groups/{group}', [CustomerGroupController::class, 'update'])->name('customer-groups.update');
        Route::delete('/customer-groups/{group}', [CustomerGroupController::class, 'destroy'])->name('customer-groups.destroy');
        Route::get('/promotions', [PromotionController::class, 'index'])->name('promotions.index');
        Route::get('/promotions/create', [PromotionController::class, 'create'])->name('promotions.create');
        Route::post('/promotions', [PromotionController::class, 'store'])->name('promotions.store');
        Route::get('/promotions/{promotion}/edit', [PromotionController::class, 'edit'])->name('promotions.edit');
        Route::put('/promotions/{promotion}', [PromotionController::class, 'update'])->name('promotions.update');
        Route::delete('/promotions/{promotion}', [PromotionController::class, 'destroy'])->name('promotions.destroy');
        Route::get('/commissions', [CommissionController::class, 'index'])->name('commissions.index');
        Route::post('/commissions/post', [CommissionController::class, 'post'])->name('commissions.post');
        Route::get('/commission-plans', [CommissionPlanController::class, 'index'])->name('commission-plans.index');
        Route::get('/commission-plans/create', [CommissionPlanController::class, 'create'])->name('commission-plans.create');
        Route::post('/commission-plans', [CommissionPlanController::class, 'store'])->name('commission-plans.store');
        Route::get('/commission-plans/{plan}/edit', [CommissionPlanController::class, 'edit'])->name('commission-plans.edit');
        Route::put('/commission-plans/{plan}', [CommissionPlanController::class, 'update'])->name('commission-plans.update');
        Route::delete('/commission-plans/{plan}', [CommissionPlanController::class, 'destroy'])->name('commission-plans.destroy');
        Route::get('/clients', [CustomerController::class, 'index'])->name('clients.index');
        Route::get('/clients/create', [CustomerController::class, 'create'])->name('clients.create');
        Route::post('/clients', [CustomerController::class, 'store'])->name('clients.store');
        Route::post('/clients/upload-attachment', [CustomerController::class, 'uploadAttachment'])->name('clients.upload-attachment');
        Route::get('/clients/{client}', [CustomerController::class, 'show'])->name('clients.show');
        Route::get('/clients/{client}/statement', [CustomerController::class, 'statement'])->name('clients.statement');
        Route::get('/clients/{client}/edit', [CustomerController::class, 'edit'])->name('clients.edit');
        Route::put('/clients/{client}', [CustomerController::class, 'update'])->name('clients.update');
        Route::delete('/clients/{client}', [CustomerController::class, 'destroy'])->name('clients.destroy');

        // Returns & Payments
        Route::get('/returns', [CreditNoteController::class, 'index'])->name('returns.index');
        Route::get('/returns/create', [CreditNoteController::class, 'create'])->name('returns.create');
        Route::post('/returns', [CreditNoteController::class, 'store'])->name('returns.store');
        Route::get('/returns/{creditNote}', [CreditNoteController::class, 'show'])->name('returns.show');
        Route::delete('/returns/{creditNote}', [CreditNoteController::class, 'destroy'])->name('returns.destroy');
        Route::get('/payments', [CustomerPaymentController::class, 'index'])->name('payments.index');
        Route::post('/payments', [CustomerPaymentController::class, 'store'])->name('payments.store');
        Route::get('/payments/open-invoices', [CustomerPaymentController::class, 'openInvoices'])->name('payments.open-invoices');

        Route::get('/subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
        Route::get('/subscriptions/create', [SubscriptionController::class, 'create'])->name('subscriptions.create');
        Route::post('/subscriptions', [SubscriptionController::class, 'store'])->name('subscriptions.store');
        Route::get('/subscriptions/{subscription}', [SubscriptionController::class, 'show'])->whereNumber('subscription')->name('subscriptions.show');
        Route::post('/subscriptions/{subscription}/pause', [SubscriptionController::class, 'pause'])->name('subscriptions.pause');
        Route::post('/subscriptions/{subscription}/resume', [SubscriptionController::class, 'resume'])->name('subscriptions.resume');
        Route::post('/subscriptions/{subscription}/change-plan', [SubscriptionController::class, 'changePlan'])->name('subscriptions.change-plan');
        Route::post('/subscriptions/{subscription}/cancel', [SubscriptionController::class, 'cancel'])->name('subscriptions.cancel');
        Route::post('/subscriptions/{subscription}/keep', [SubscriptionController::class, 'keep'])->name('subscriptions.keep');
        Route::delete('/subscriptions/{subscription}', [SubscriptionController::class, 'destroy'])->name('subscriptions.destroy');
        Route::get('/service-plans', [ServicePlanController::class, 'index'])->name('service-plans.index');
        Route::get('/service-plans/create', [ServicePlanController::class, 'create'])->name('service-plans.create');
        Route::post('/service-plans', [ServicePlanController::class, 'store'])->name('service-plans.store');
        Route::get('/service-plans/{plan}/edit', [ServicePlanController::class, 'edit'])->name('service-plans.edit');
        Route::put('/service-plans/{plan}', [ServicePlanController::class, 'update'])->name('service-plans.update');
        Route::delete('/service-plans/{plan}', [ServicePlanController::class, 'destroy'])->name('service-plans.destroy');

        Route::get('/recurring', [RecurringInvoiceController::class, 'index'])->name('recurring.index');
        Route::post('/recurring', [RecurringInvoiceController::class, 'store'])->name('recurring.store');
        Route::put('/recurring/{recurring}', [RecurringInvoiceController::class, 'update'])->name('recurring.update');
        Route::post('/recurring/{recurring}/toggle', [RecurringInvoiceController::class, 'toggle'])->name('recurring.toggle');
        Route::post('/recurring/{recurring}/run', [RecurringInvoiceController::class, 'run'])->name('recurring.run');
        Route::delete('/recurring/{recurring}', [RecurringInvoiceController::class, 'destroy'])->name('recurring.destroy');
        Route::post('/payments/{payment}/allocate', [CustomerPaymentController::class, 'allocate'])->name('payments.allocate');
        Route::post('/payments/{payment}/cancel', [DocumentCancellationController::class, 'customerPayment'])->name('payments.cancel');

        // Sales orders → delivery notes → invoices
        Route::get('/orders', [S\SalesOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/create', [S\SalesOrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [S\SalesOrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [S\SalesOrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/approve', [S\SalesOrderController::class, 'approve'])->name('orders.approve');
        Route::post('/orders/{order}/reject', [S\SalesOrderController::class, 'reject'])->name('orders.reject');
        Route::post('/orders/{order}/cancel', [S\SalesOrderController::class, 'cancel'])->name('orders.cancel');
        Route::delete('/orders/{order}', [S\SalesOrderController::class, 'destroy'])->name('orders.destroy');
        Route::post('/orders/{order}/deliver', [S\SalesOrderController::class, 'deliver'])->name('orders.deliver');
        Route::post('/orders/{order}/invoice', [S\SalesOrderController::class, 'invoice'])->name('orders.invoice');
        Route::get('/deliveries', [S\DeliveryNoteController::class, 'index'])->name('deliveries.index');
        Route::get('/deliveries/{delivery}', [S\DeliveryNoteController::class, 'show'])->name('deliveries.show');
        Route::post('/deliveries/{delivery}/invoice', [S\DeliveryNoteController::class, 'invoice'])->name('deliveries.invoice');
        Route::post('/deliveries/{delivery}/cancel', [DocumentCancellationController::class, 'deliveryNote'])->name('deliveries.cancel');
        Route::get('/debit-notes', [S\DebitNoteController::class, 'index'])->name('debit-notes.index');
        Route::post('/debit-notes', [S\DebitNoteController::class, 'store'])->name('debit-notes.store');
        Route::get('/price-lists', [S\PriceListController::class, 'index'])->name('price-lists.index');
        Route::post('/price-lists', [S\PriceListController::class, 'store'])->name('price-lists.store');
        Route::put('/price-lists/{priceList}', [S\PriceListController::class, 'update'])->name('price-lists.update');
        Route::delete('/price-lists/{priceList}', [S\PriceListController::class, 'destroy'])->name('price-lists.destroy');
    });

    // 5. POS Module
    Route::prefix('pos')->name('pos.')->group(function () {
        Route::get('/', [PosController::class, 'index'])->name('index');
        Route::post('/session/open', [PosController::class, 'openSession'])->name('session.open');
        Route::post('/session/{session}/close', [PosController::class, 'closeSession'])->name('session.close');
        Route::post('/order', [PosController::class, 'processOrder'])
            ->name('order.process')
            ->middleware('throttle:pos-orders');
        Route::post('/order/sync', [PosController::class, 'syncOrder'])
            ->name('order.sync')
            ->middleware('throttle:pos-sync');
        Route::get('/history', [PosController::class, 'history'])->name('history');
        Route::get('/orders/{order}/receipt', [PosController::class, 'receipt'])->whereNumber('order')->name('order.receipt');
        Route::get('/open-sessions', [PosController::class, 'managedSessions'])->name('open-sessions.index');
        Route::post('/open-sessions/{session}/close', [PosController::class, 'closeManagedSession'])->whereNumber('session')->name('open-sessions.close');
        Route::get('/products/search', [PosController::class, 'productSearch'])->name('products.search');
        Route::get('/registers', [PosRegisterController::class, 'index'])->name('registers.index');
        Route::get('/registers/create', [PosRegisterController::class, 'create'])->name('registers.create');
        Route::post('/registers', [PosRegisterController::class, 'store'])->name('registers.store');
        Route::get('/registers/{register}/edit', [PosRegisterController::class, 'edit'])->name('registers.edit');
        Route::put('/registers/{register}', [PosRegisterController::class, 'update'])->name('registers.update');
        Route::delete('/registers/{register}', [PosRegisterController::class, 'destroy'])->name('registers.destroy');
    });

    // 6. Inventory Module
    Route::prefix('inventory')->name('inventory.')->group(function () {
        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::delete('/products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
        Route::get('/products/{product}', [ProductController::class, 'show'])->name('products.show');
        Route::get('/products/{product}/image', [ProductController::class, 'image'])->name('products.image.show');
        Route::post('/products/{product}/image', [ProductController::class, 'uploadImage'])->name('products.image.upload');
        Route::delete('/products/{product}/image', [ProductController::class, 'deleteImage'])->name('products.image.delete');
        Route::post('/products/{product}/units', [ProductController::class, 'storeUnit'])->name('products.units.store');
        Route::delete('/products/{product}/units/{unit}', [ProductController::class, 'destroyUnit'])->name('products.units.destroy');
        Route::put('/products/{product}/kit', [ProductController::class, 'syncKit'])->name('products.kit');

        // Stock transfers (two-step)
        Route::get('/stock-transfers', [StockTransferController::class, 'index'])->name('stock-transfers.index');
        Route::post('/stock-transfers', [StockTransferController::class, 'store'])->name('stock-transfers.store');
        Route::get('/stock-transfers/{transfer}', [StockTransferController::class, 'show'])->name('stock-transfers.show');
        Route::post('/stock-transfers/{transfer}/send', [StockTransferController::class, 'send'])->name('stock-transfers.send');
        Route::post('/stock-transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->name('stock-transfers.receive');
        Route::post('/stock-transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->name('stock-transfers.cancel');

        // Assembly / BOM
        Route::get('/assembly', [AssemblyController::class, 'index'])->name('assembly.index');
        Route::post('/assembly/boms', [AssemblyController::class, 'storeBom'])->name('assembly.boms.store');
        Route::post('/assembly/orders', [AssemblyController::class, 'storeOrder'])->name('assembly.orders.store');

        // Inventory reports
        Route::get('/reports/item-card', [InventoryReportController::class, 'itemCard'])->name('reports.item-card');
        Route::get('/reports/valuation', [InventoryReportController::class, 'valuation'])->name('reports.valuation');
        Route::get('/reports/reorder', [InventoryReportController::class, 'reorder'])->name('reports.reorder');
        Route::get('/reports/slow-moving', [InventoryReportController::class, 'slowMoving'])->name('reports.slow-moving');
        Route::get('/reports/expiry', [InventoryReportController::class, 'expiry'])->name('reports.expiry');

        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::post('/units', [UnitController::class, 'store'])->name('units.store');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
        Route::get('/operations', [InventoryOperationController::class, 'index'])->name('operations.index');
        Route::get('/operations/transfer', [InventoryOperationController::class, 'transferForm'])->name('operations.transfer.create');
        Route::get('/operations/adjust', [InventoryOperationController::class, 'adjustForm'])->name('operations.adjust.create');
        Route::post('/operations/transfer', [InventoryOperationController::class, 'transfer'])->name('operations.transfer');
        Route::post('/operations/adjust', [InventoryOperationController::class, 'adjust'])->name('operations.adjust');
        Route::get('/warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
        Route::get('/warehouses/create', [WarehouseController::class, 'create'])->name('warehouses.create');
        Route::get('/warehouses/{warehouse}/edit', [WarehouseController::class, 'edit'])->name('warehouses.edit');
        Route::post('/warehouses', [WarehouseController::class, 'store'])->name('warehouses.store');
        Route::put('/warehouses/{warehouse}', [WarehouseController::class, 'update'])->name('warehouses.update');
        Route::delete('/warehouses/{warehouse}', [WarehouseController::class, 'destroy'])->name('warehouses.destroy');
        Route::get('/stock-in', [StockInController::class, 'index'])->name('stock-in.index');
        Route::get('/stock-in/create', [StockInController::class, 'create'])->name('stock-in.create');
        Route::post('/stock-in', [StockInController::class, 'store'])->name('stock-in.store');
        Route::get('/counts', [StockCountController::class, 'index'])->name('counts.index');
        Route::post('/counts', [StockCountController::class, 'store'])->name('counts.store');
        Route::get('/counts/{count}', [StockCountController::class, 'show'])->name('counts.show');
        Route::put('/counts/{count}', [StockCountController::class, 'update'])->name('counts.update');
        Route::post('/counts/{count}/approve', [StockCountController::class, 'approve'])->name('counts.approve');
        Route::post('/counts/{count}/cancel', [StockCountController::class, 'cancel'])->name('counts.cancel');
    });

    // 7. Purchases Module
    Route::prefix('purchases')->name('purchases.')->group(function () {
        // Suppliers
        Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
        Route::get('/suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create');
        Route::get('/suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->name('suppliers.edit');
        Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
        Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy'])->name('suppliers.destroy');
        Route::get('/suppliers/{supplier}/statement', [SupplierController::class, 'statement'])->name('suppliers.statement');
        Route::get('/supplier-groups', [P\SupplierGroupController::class, 'index'])->name('supplier-groups.index');
        Route::get('/supplier-groups/create', [P\SupplierGroupController::class, 'create'])->name('supplier-groups.create');
        Route::post('/supplier-groups', [P\SupplierGroupController::class, 'store'])->name('supplier-groups.store');
        Route::get('/supplier-groups/{group}/edit', [P\SupplierGroupController::class, 'edit'])->name('supplier-groups.edit');
        Route::put('/supplier-groups/{group}', [P\SupplierGroupController::class, 'update'])->name('supplier-groups.update');
        Route::delete('/supplier-groups/{group}', [P\SupplierGroupController::class, 'destroy'])->name('supplier-groups.destroy');

        // Purchase Invoices
        Route::get('/invoices', [PurchaseInvoiceController::class, 'index'])->name('invoices.index');
        Route::get('/invoices/create', [PurchaseInvoiceController::class, 'create'])->name('invoices.create');
        Route::get('/drafts', [PurchaseDraftController::class, 'index'])->name('drafts.index');
        Route::get('/drafts/{draft}/complete', [PurchaseDraftController::class, 'completeForm'])->name('drafts.complete-form');
        Route::post('/drafts/{draft}/complete', [PurchaseDraftController::class, 'complete'])->name('drafts.complete');
        Route::delete('/drafts/{draft}', [PurchaseDraftController::class, 'destroy'])->name('drafts.destroy');
        Route::get('/invoices/from-receipts', [PurchaseInvoiceController::class, 'fromReceipts'])->name('invoices.from-receipts');
        Route::post('/invoices/from-receipts', [PurchaseInvoiceController::class, 'storeFromReceipts'])->name('invoices.store-from-receipts');
        Route::post('/invoices', [PurchaseInvoiceController::class, 'store'])->name('invoices.store');
        Route::get('/invoices/{invoice}', [PurchaseInvoiceController::class, 'show'])->name('invoices.show');
        Route::delete('/invoices/{invoice}', [PurchaseInvoiceController::class, 'destroy'])->name('invoices.destroy');
        Route::get('/invoices/{invoice}/edit', [PurchaseInvoiceController::class, 'edit'])->name('invoices.edit');
        Route::put('/invoices/{invoice}', [PurchaseInvoiceController::class, 'update'])->name('invoices.update');

        // Purchase Orders
        Route::get('/orders', [PurchaseOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/create', [PurchaseOrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [PurchaseOrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [PurchaseOrderController::class, 'show'])->name('orders.show');
        Route::get('/orders/{order}/edit', [PurchaseOrderController::class, 'edit'])->name('orders.edit');
        Route::put('/orders/{order}', [PurchaseOrderController::class, 'update'])->name('orders.update');
        Route::post('/orders/{order}/submit', [PurchaseOrderController::class, 'submit'])->name('orders.submit');
        Route::post('/orders/{order}/approve', [PurchaseOrderController::class, 'approve'])->name('orders.approve');
        Route::post('/orders/{order}/reject', [PurchaseOrderController::class, 'reject'])->name('orders.reject');
        Route::post('/orders/{order}/cancel', [PurchaseOrderController::class, 'cancel'])->name('orders.cancel');
        Route::delete('/orders/{order}', [PurchaseOrderController::class, 'destroy'])->name('orders.destroy');
        Route::get('/orders/{order}/invoice', [PurchaseOrderController::class, 'invoiceForm'])->name('orders.invoice-form');
        Route::post('/orders/{order}/convert', [PurchaseOrderController::class, 'convertToInvoice'])->name('orders.convert');
        Route::post('/orders/{order}/receive', [P\GoodsReceiptController::class, 'store'])->name('orders.receive');

        // Purchase requests
        Route::get('/requests', [P\PurchaseRequestController::class, 'index'])->name('requests.index');
        Route::post('/requests', [P\PurchaseRequestController::class, 'store'])->name('requests.store');
        Route::get('/requests/{purchaseRequest}', [P\PurchaseRequestController::class, 'show'])->name('requests.show');
        Route::post('/requests/{purchaseRequest}/approve', [P\PurchaseRequestController::class, 'approve'])->name('requests.approve');
        Route::post('/requests/{purchaseRequest}/reject', [P\PurchaseRequestController::class, 'reject'])->name('requests.reject');
        Route::post('/requests/{purchaseRequest}/convert', [P\PurchaseRequestController::class, 'convert'])->name('requests.convert');

        // Goods receipts, returns, landed costs
        Route::get('/receipts', [P\GoodsReceiptController::class, 'index'])->name('receipts.index');
        Route::get('/receipts/{receipt}', [P\GoodsReceiptController::class, 'show'])->name('receipts.show');
        Route::post('/receipts/{receipt}/cancel', [DocumentCancellationController::class, 'goodsReceipt'])->name('receipts.cancel');
        Route::get('/returns', [P\PurchaseReturnController::class, 'index'])->name('returns.index');
        Route::get('/returns/create', [P\PurchaseReturnController::class, 'create'])->name('returns.create');
        Route::post('/returns', [P\PurchaseReturnController::class, 'store'])->name('returns.store');
        Route::get('/returns/{return}', [P\PurchaseReturnController::class, 'show'])->name('returns.show');
        Route::get('/landed-costs', [P\LandedCostController::class, 'index'])->name('landed-costs.index');
        Route::post('/landed-costs', [P\LandedCostController::class, 'store'])->name('landed-costs.store');

        // Supplier Payments
        Route::get('/payments', [SupplierPaymentController::class, 'index'])->name('payments.index');
        Route::get('/payments/create', [SupplierPaymentController::class, 'create'])->name('payments.create');
        Route::get('/payments/open-invoices', [SupplierPaymentController::class, 'openInvoices'])->name('payments.open-invoices');
        Route::post('/payments', [SupplierPaymentController::class, 'store'])->name('payments.store');
        Route::post('/payments/{payment}/cancel', [DocumentCancellationController::class, 'supplierPayment'])->name('payments.cancel');
    });

    // Contracting & projects
    Route::prefix('projects')->name('projects.')->group(function () {
        Route::get('/', [PR\ProjectController::class, 'index'])->name('index');
        Route::get('/create', [PR\ProjectController::class, 'create'])->name('create');
        Route::post('/', [PR\ProjectController::class, 'store'])->name('store');
        Route::post('/wip/post-all', [PR\ProjectController::class, 'postWipAll'])->name('wip.post-all');
        Route::get('/reports', [PR\ProjectReportController::class, 'index'])->name('reports.index');
        Route::get('/guarantees', [PR\GuaranteeController::class, 'index'])->name('guarantees.index');
        Route::post('/guarantees', [PR\GuaranteeController::class, 'store'])->name('guarantees.store');
        Route::put('/guarantees/{guarantee}', [PR\GuaranteeController::class, 'update'])->name('guarantees.update');
        Route::post('/guarantees/{guarantee}/extend', [PR\GuaranteeController::class, 'extend'])->name('guarantees.extend');
        Route::post('/guarantees/{guarantee}/release', [PR\GuaranteeController::class, 'release'])->name('guarantees.release');
        Route::post('/guarantees/{guarantee}/liquidate', [PR\GuaranteeController::class, 'liquidate'])->name('guarantees.liquidate');
        Route::put('/subcontracts/{subcontract}', [PR\ProjectCostController::class, 'updateSubcontract'])->name('subcontracts.update');
        Route::post('/subcontracts/{subcontract}/addenda', [PR\ProjectCostController::class, 'subcontractAddendum'])->name('subcontracts.addenda.store');
        Route::post('/subcontracts/{subcontract}/terminate', [PR\ProjectCostController::class, 'terminateSubcontract'])->name('subcontracts.terminate');
        Route::post('/subcontracts/{subcontract}/advance', [PR\ProjectCostController::class, 'subcontractAdvance'])->name('subcontracts.advance');
        Route::post('/subcontracts/{subcontract}/certify', [PR\ProjectCostController::class, 'certify'])->name('subcontracts.certify');
        Route::post('/subcontracts/{subcontract}/release-retention', [PR\ProjectCostController::class, 'releaseSubcontractRetention'])->name('subcontracts.release-retention');
        Route::post('/advances/{advance}/cancel', [PR\ProjectCancellationController::class, 'advance'])->name('advances.cancel');
        Route::post('/certificates/{certificate}/approve', [PR\ProjectCostController::class, 'approveCertificate'])->name('certificates.approve');
        Route::delete('/certificates/{certificate}', [PR\ProjectCostController::class, 'destroyCertificate'])->name('certificates.destroy');
        Route::post('/certificates/{certificate}/cancel', [PR\ProjectCancellationController::class, 'certificate'])->name('certificates.cancel');
        Route::post('/costs/{cost}/cancel', [PR\ProjectCancellationController::class, 'cost'])->name('costs.cancel');
        Route::post('/finance-events/{event}/cancel', [PR\ProjectCancellationController::class, 'event'])->name('finance-events.cancel');
        Route::get('/allocations', [PR\AllocationController::class, 'index'])->name('allocations.index');
        Route::get('/allocations/create', [PR\AllocationController::class, 'create'])->name('allocations.create');
        Route::post('/allocations', [PR\AllocationController::class, 'store'])->name('allocations.store');
        Route::get('/allocations/{run}', [PR\AllocationController::class, 'show'])->name('allocations.show');
        Route::delete('/allocations/{run}', [PR\AllocationController::class, 'destroy'])->name('allocations.destroy');
        Route::get('/{project}', [PR\ProjectController::class, 'show'])->name('show');
        Route::get('/{project}/edit', [PR\ProjectController::class, 'edit'])->name('edit');
        Route::put('/{project}', [PR\ProjectController::class, 'update'])->name('update');
        Route::put('/{project}/boq', [PR\ProjectController::class, 'updateBoq'])->name('boq.update');
        Route::put('/{project}/progress', [PR\ProjectController::class, 'updateProgress'])->name('progress.update');
        Route::put('/{project}/schedule', [PR\ProjectController::class, 'updateSchedule'])->name('schedule.update');
        Route::post('/{project}/wip', [PR\ProjectController::class, 'postWip'])->name('wip.post');
        Route::post('/{project}/advance', [PR\ProjectController::class, 'advance'])->name('advance');
        Route::post('/{project}/retention/release', [PR\ProjectController::class, 'releaseRetention'])->name('retention.release');
        Route::delete('/{project}', [PR\ProjectController::class, 'destroy'])->name('destroy');
        Route::post('/{project}/variations', [PR\ProjectController::class, 'storeVariation'])->name('variations.store');
        Route::post('/{project}/claims', [PR\ProjectClaimController::class, 'store'])->name('claims.store');
        Route::post('/{project}/claims/{claim}/decide', [PR\ProjectClaimController::class, 'decide'])->name('claims.decide');
        Route::post('/{project}/claims/{claim}/convert', [PR\ProjectClaimController::class, 'convert'])->name('claims.convert');
        Route::post('/{project}/variations/{variation}/approve', [PR\ProjectController::class, 'approveVariation'])->name('variations.approve');
        Route::post('/{project}/variations/{variation}/reject', [PR\ProjectController::class, 'rejectVariation'])->name('variations.reject');
        Route::post('/{project}/daily-reports', [PR\ProjectController::class, 'storeDailyReport'])->name('daily-reports.store');
        Route::post('/{project}/billings', [PR\ProjectBillingController::class, 'store'])->name('billings.store');
        Route::get('/{project}/billings/{billing}', [PR\ProjectBillingController::class, 'show'])->name('billings.show');
        Route::put('/{project}/billings/{billing}', [PR\ProjectBillingController::class, 'update'])->name('billings.update');
        Route::post('/{project}/billings/{billing}/approve', [PR\ProjectBillingController::class, 'approve'])->name('billings.approve');
        Route::post('/{project}/billings/{billing}/cancel', [PR\ProjectCancellationController::class, 'billing'])->name('billings.cancel');
        Route::delete('/{project}/billings/{billing}', [PR\ProjectBillingController::class, 'destroy'])->name('billings.destroy');
        Route::post('/{project}/timesheets', [PR\ProjectTimesheetController::class, 'store'])->name('timesheets.store');
        Route::delete('/{project}/timesheets/{timesheet}', [PR\ProjectTimesheetController::class, 'destroy'])->name('timesheets.destroy');
        Route::post('/{project}/budgets', [PR\ProjectBudgetController::class, 'store'])->name('budgets.store');
        Route::put('/{project}/budgets/{budget}', [PR\ProjectBudgetController::class, 'update'])->name('budgets.update');
        Route::post('/{project}/budgets/{budget}/approve', [PR\ProjectBudgetController::class, 'approve'])->name('budgets.approve');
        Route::delete('/{project}/budgets/{budget}', [PR\ProjectBudgetController::class, 'destroy'])->name('budgets.destroy');
        Route::post('/{project}/materials', [PR\ProjectCostController::class, 'materials'])->name('materials');
        Route::post('/{project}/material-requests', [PR\ProjectMaterialRequestController::class, 'store'])->name('material-requests.store');
        Route::post('/{project}/material-requests/{materialRequest}/decide', [PR\ProjectMaterialRequestController::class, 'decide'])->name('material-requests.decide');
        Route::post('/{project}/material-requests/{materialRequest}/issue', [PR\ProjectMaterialRequestController::class, 'issue'])->name('material-requests.issue');
        Route::post('/{project}/material-requests/{materialRequest}/purchase', [PR\ProjectMaterialRequestController::class, 'purchase'])->name('material-requests.purchase');
        Route::post('/{project}/material-requests/{materialRequest}/close', [PR\ProjectMaterialRequestController::class, 'close'])->name('material-requests.close');
        Route::post('/{project}/costs', [PR\ProjectCostController::class, 'store'])->name('costs.store');
        Route::post('/{project}/subcontracts', [PR\ProjectCostController::class, 'storeSubcontract'])->name('subcontracts.store');
    });

    // Equipment: rental, daily meter readings, periodic maintenance
    Route::prefix('equipment')->name('equipment.')->group(function () {
        Route::get('/', [EQ\EquipmentController::class, 'index'])->name('index');
        Route::post('/', [EQ\EquipmentController::class, 'store'])->name('store');
        Route::get('/readings', [EQ\ReadingController::class, 'index'])->name('readings.index');
        Route::post('/readings', [EQ\ReadingController::class, 'store'])->name('readings.store');
        Route::delete('/readings/{reading}', [EQ\ReadingController::class, 'destroy'])->name('readings.destroy');
        Route::get('/preparations', [EQ\PreparationController::class, 'index'])->name('preparations.index');
        Route::get('/preparations/create', [EQ\PreparationController::class, 'create'])->name('preparations.create');
        Route::post('/preparations', [EQ\PreparationController::class, 'store'])->name('preparations.store');
        Route::post('/preparations/bulk', [EQ\PreparationController::class, 'bulk'])->name('preparations.bulk');
        Route::get('/preparations/{preparation}/edit', [EQ\PreparationController::class, 'edit'])->name('preparations.edit');
        Route::put('/preparations/{preparation}', [EQ\PreparationController::class, 'update'])->name('preparations.update');
        Route::delete('/preparations/{preparation}', [EQ\PreparationController::class, 'destroy'])->name('preparations.destroy');
        Route::get('/rentals', [EQ\RentalController::class, 'index'])->name('rentals.index');
        Route::post('/rentals', [EQ\RentalController::class, 'store'])->name('rentals.store');
        Route::get('/rentals/{rental}', [EQ\RentalController::class, 'show'])->name('rentals.show');
        Route::put('/rentals/{rental}', [EQ\RentalController::class, 'update'])->name('rentals.update');
        Route::post('/rentals/{rental}/to-contract', [EQ\RentalController::class, 'toContract'])->name('rentals.to-contract');
        Route::post('/rentals/{rental}/close', [EQ\RentalController::class, 'close'])->name('rentals.close');
        Route::get('/rentals/{rental}/preview', [EQ\RentalController::class, 'preview'])->name('rentals.preview');
        Route::post('/rentals/{rental}/bill', [EQ\RentalController::class, 'bill'])->name('rentals.bill');
        Route::get('/billing/quote', [EQ\RentalController::class, 'billingQuote'])->name('billing.quote');
        // One contract for a group of equipment
        Route::get('/contracts/create', [EQ\ContractController::class, 'create'])->name('contracts.create');
        Route::post('/contracts', [EQ\ContractController::class, 'store'])->name('contracts.store');
        Route::get('/contracts/{contract}', [EQ\ContractController::class, 'show'])->name('contracts.show');
        Route::get('/contracts/{contract}/preview', [EQ\ContractController::class, 'preview'])->name('contracts.preview');
        Route::put('/contracts/{contract}', [EQ\ContractController::class, 'update'])->name('contracts.update');
        Route::post('/contracts/{contract}/bill', [EQ\ContractController::class, 'bill'])->name('contracts.bill');
        Route::post('/contracts/{contract}/close', [EQ\ContractController::class, 'close'])->name('contracts.close');
        Route::post('/contracts/{contract}/lines', [EQ\ContractController::class, 'addLine'])->name('contracts.lines.store');
        Route::get('/maintenance', [EQ\MaintenanceOrderController::class, 'index'])->name('maintenance.index');
        Route::get('/maintenance/dashboard', [EQ\MaintenanceOrderController::class, 'dashboard'])->name('maintenance.dashboard');
        Route::get('/maintenance/stock', [EQ\MaintenanceOrderController::class, 'stock'])->name('maintenance.stock');
        Route::post('/maintenance', [EQ\MaintenanceOrderController::class, 'store'])->name('maintenance.store');
        Route::get('/maintenance/{order}', [EQ\MaintenanceOrderController::class, 'show'])->name('maintenance.show');
        Route::post('/maintenance/{order}/issue', [EQ\MaintenanceOrderController::class, 'issue'])->name('maintenance.issue');
        Route::post('/maintenance/{order}/complete', [EQ\MaintenanceOrderController::class, 'complete'])->name('maintenance.complete');
        Route::delete('/maintenance/{order}', [EQ\MaintenanceOrderController::class, 'destroy'])->name('maintenance.destroy');
        // Daily maintenance: the company's item list, one record per equipment per day, and its report
        Route::get('/daily-maintenance', [EQ\DailyMaintenanceController::class, 'index'])->name('daily-maintenance.index');
        Route::get('/daily-maintenance/create', [EQ\DailyMaintenanceController::class, 'create'])->name('daily-maintenance.create');
        Route::post('/daily-maintenance', [EQ\DailyMaintenanceController::class, 'store'])->name('daily-maintenance.store');
        Route::get('/daily-maintenance/report', [EQ\DailyMaintenanceController::class, 'report'])->name('daily-maintenance.report');
        Route::get('/daily-maintenance/items', [EQ\DailyMaintenanceController::class, 'items'])->name('daily-maintenance.items.index');
        Route::post('/daily-maintenance/items', [EQ\DailyMaintenanceController::class, 'storeItem'])->name('daily-maintenance.items.store');
        Route::put('/daily-maintenance/items/{item}', [EQ\DailyMaintenanceController::class, 'updateItem'])->name('daily-maintenance.items.update');
        Route::delete('/daily-maintenance/items/{item}', [EQ\DailyMaintenanceController::class, 'destroyItem'])->name('daily-maintenance.items.destroy');
        Route::get('/daily-maintenance/{record}/edit', [EQ\DailyMaintenanceController::class, 'edit'])->name('daily-maintenance.edit');
        Route::put('/daily-maintenance/{record}', [EQ\DailyMaintenanceController::class, 'update'])->name('daily-maintenance.update');
        Route::delete('/daily-maintenance/{record}', [EQ\DailyMaintenanceController::class, 'destroy'])->name('daily-maintenance.destroy');
        Route::get('/reports', [EQ\EquipmentReportController::class, 'index'])->name('reports.index');
        Route::get('/reports/export', [EQ\EquipmentReportController::class, 'export'])->name('reports.export');
        Route::put('/schedules/{schedule}', [EQ\EquipmentController::class, 'updateSchedule'])->name('schedules.update');
        Route::delete('/schedules/{schedule}', [EQ\EquipmentController::class, 'destroySchedule'])->name('schedules.destroy');
        Route::get('/{equipment}', [EQ\EquipmentController::class, 'show'])->name('show');
        Route::put('/{equipment}', [EQ\EquipmentController::class, 'update'])->name('update');
        Route::delete('/{equipment}', [EQ\EquipmentController::class, 'destroy'])->name('destroy');
        Route::post('/{equipment}/schedules', [EQ\EquipmentController::class, 'storeSchedule'])->name('schedules.store');
        Route::post('/{equipment}/schedules/copy', [EQ\EquipmentController::class, 'copySchedules'])->name('schedules.copy');
        Route::get('/{equipment}/supplier-preview', [EQ\RentalController::class, 'supplierPreview'])->name('supplier.preview');
        Route::post('/{equipment}/supplier-bill', [EQ\RentalController::class, 'supplierBill'])->name('supplier.bill');
    });

    // 8. Finance Module
    Route::prefix('finance')->name('finance.')->group(function () {
        // Expenses
        Route::get('/payment-requests', [PaymentRequestController::class, 'index'])->name('payment-requests.index');
        Route::get('/payment-requests/create', [PaymentRequestController::class, 'create'])->name('payment-requests.create');
        Route::get('/payment-requests/open-invoices', [PaymentRequestController::class, 'openInvoices'])->name('payment-requests.open-invoices');
        Route::post('/payment-requests', [PaymentRequestController::class, 'store'])->name('payment-requests.store');
        Route::get('/payment-requests/{paymentRequest}', [PaymentRequestController::class, 'show'])->name('payment-requests.show');
        Route::get('/payment-requests/{paymentRequest}/edit', [PaymentRequestController::class, 'edit'])->name('payment-requests.edit');
        Route::put('/payment-requests/{paymentRequest}', [PaymentRequestController::class, 'update'])->name('payment-requests.update');
        Route::post('/payment-requests/{paymentRequest}/submit', [PaymentRequestController::class, 'submit'])->name('payment-requests.submit');
        Route::post('/payment-requests/{paymentRequest}/approve', [PaymentRequestController::class, 'approve'])->name('payment-requests.approve');
        Route::post('/payment-requests/{paymentRequest}/reject', [PaymentRequestController::class, 'reject'])->name('payment-requests.reject');
        Route::post('/payment-requests/{paymentRequest}/cancel', [PaymentRequestController::class, 'cancel'])->name('payment-requests.cancel');
        Route::delete('/payment-requests/{paymentRequest}', [PaymentRequestController::class, 'destroy'])->name('payment-requests.destroy');
        Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
        Route::get('/expenses/create', [ExpenseController::class, 'create'])->name('expenses.create');
        Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
        Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy'])->name('expenses.destroy');
        Route::get('/expenses/{expense}/edit', [ExpenseController::class, 'edit'])->name('expenses.edit');
        Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->name('expenses.update');

        // Revenues
        Route::get('/revenues', [RevenueController::class, 'index'])->name('revenues.index');
        Route::get('/revenues/create', [RevenueController::class, 'create'])->name('revenues.create');
        Route::post('/revenues', [RevenueController::class, 'store'])->name('revenues.store');
        Route::delete('/revenues/{revenue}', [RevenueController::class, 'destroy'])->name('revenues.destroy');
        Route::get('/revenues/{revenue}/edit', [RevenueController::class, 'edit'])->name('revenues.edit');
        Route::put('/revenues/{revenue}', [RevenueController::class, 'update'])->name('revenues.update');

        // Banks & Treasuries
        Route::get('/banks', [BankAccountController::class, 'index'])->name('banks.index');
        Route::get('/banks/create', [BankAccountController::class, 'create'])->name('banks.create');
        Route::post('/banks', [BankAccountController::class, 'store'])->name('banks.store');
        Route::delete('/banks/{bank}', [BankAccountController::class, 'destroy'])->name('banks.destroy');
        Route::get('/banks/{bank}/edit', [BankAccountController::class, 'edit'])->name('banks.edit');
        Route::put('/banks/{bank}', [BankAccountController::class, 'update'])->name('banks.update');

        Route::get('/transfers', [TransferController::class, 'index'])->name('transfers.index');
        Route::get('/transfers/create', [TransferController::class, 'create'])->name('transfers.create');
        Route::post('/transfers', [TransferController::class, 'store'])->name('transfers.store');
        Route::post('/transfers/{entry}/cancel', [DocumentCancellationController::class, 'transfer'])->name('transfers.cancel');
    });

    // 9. Accounting Module
    Route::prefix('accounting')->name('accounting.')->group(function () {
        // Chart of Accounts
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::get('/accounts/create', [AccountController::class, 'create'])->name('accounts.create');
        Route::get('/accounts/{account}/edit', [AccountController::class, 'edit'])->name('accounts.edit');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        Route::put('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');

        // Journal Entries
        Route::get('/journals', [JournalEntryController::class, 'index'])->name('journals.index');
        Route::post('/journals', [JournalEntryController::class, 'store'])->name('journals.store');
        Route::get('/journals/create', [JournalEntryController::class, 'create'])->name('journals.create');
        Route::get('/journals/{entry}', [JournalEntryController::class, 'show'])->name('journals.show');
        Route::post('/journals/{entry}/post', [JournalEntryController::class, 'post'])->name('journals.post');
        Route::post('/journals/{entry}/reverse', [JournalEntryController::class, 'reverse'])->name('journals.reverse');
        Route::delete('/journals/{entry}', [JournalEntryController::class, 'destroy'])->name('journals.destroy');

        // Recurring journals
        Route::get('/recurring', [A\RecurringJournalController::class, 'index'])->name('recurring.index');
        Route::post('/recurring', [A\RecurringJournalController::class, 'store'])->name('recurring.store');
        Route::put('/recurring/{recurring}', [A\RecurringJournalController::class, 'update'])->name('recurring.update');
        Route::delete('/recurring/{recurring}', [A\RecurringJournalController::class, 'destroy'])->name('recurring.destroy');

        // Cost centers
        Route::get('/cost-centers', [A\CostCenterController::class, 'index'])->name('cost-centers.index');
        Route::post('/cost-centers', [A\CostCenterController::class, 'store'])->name('cost-centers.store');
        Route::put('/cost-centers/{costCenter}', [A\CostCenterController::class, 'update'])->name('cost-centers.update');
        Route::delete('/cost-centers/{costCenter}', [A\CostCenterController::class, 'destroy'])->name('cost-centers.destroy');

        // Fiscal years & periods
        Route::get('/fiscal-years', [A\FiscalYearController::class, 'index'])->name('fiscal-years.index');
        Route::get('/fiscal-years/create', [A\FiscalYearController::class, 'create'])->name('fiscal-years.create');
        Route::get('/fiscal-years/preview', [A\FiscalYearController::class, 'preview'])->name('fiscal-years.preview');
        Route::post('/fiscal-years', [A\FiscalYearController::class, 'store'])->name('fiscal-years.store');
        Route::put('/fiscal-periods/{period}', [A\FiscalYearController::class, 'updatePeriod'])->name('fiscal-periods.update');
        Route::get('/fiscal-years/{year}/close', [A\FiscalYearController::class, 'closeForm'])->name('fiscal-years.close-form');
        Route::post('/fiscal-years/{year}/close', [A\FiscalYearController::class, 'close'])->name('fiscal-years.close');
        Route::post('/fiscal-years/{year}/reopen', [A\FiscalYearController::class, 'reopen'])->name('fiscal-years.reopen');
        Route::get('/fiscal-years/{year}/closing-report', [A\FiscalYearController::class, 'closingReport'])->name('fiscal-years.closing-report');

        // Account mapping
        Route::get('/mappings', [A\AccountMappingController::class, 'index'])->name('mappings.index');
        Route::put('/mappings', [A\AccountMappingController::class, 'update'])->name('mappings.update');
        Route::put('/mappings/dimensions', [A\AccountMappingController::class, 'dimensions'])->name('mappings.dimensions');
        Route::put('/mappings/chart-policy', [A\AccountMappingController::class, 'chartPolicy'])->name('mappings.chart-policy');

        // Fixed assets
        Route::get('/period-end', [A\PeriodEndController::class, 'index'])->name('period-end.index');
        Route::post('/period-end/revalue', [A\PeriodEndController::class, 'revalue'])->name('period-end.revalue');
        Route::post('/period-end/zakat', [A\PeriodEndController::class, 'zakat'])->name('period-end.zakat');
        Route::get('/fixed-assets', [A\FixedAssetController::class, 'index'])->name('fixed-assets.index');
        Route::post('/fixed-assets', [A\FixedAssetController::class, 'store'])->name('fixed-assets.store');
        Route::post('/fixed-assets/categories', [A\FixedAssetController::class, 'storeCategory'])->name('fixed-assets.categories.store');
        Route::post('/fixed-assets/depreciate', [A\FixedAssetController::class, 'depreciate'])->name('fixed-assets.depreciate');
        Route::get('/fixed-assets/register', [A\FixedAssetController::class, 'register'])->name('fixed-assets.register');
        Route::get('/fixed-assets/{asset}', [A\FixedAssetController::class, 'show'])->name('fixed-assets.show');
        Route::post('/fixed-assets/{asset}/dispose', [A\FixedAssetController::class, 'dispose'])->name('fixed-assets.dispose');
        Route::post('/fixed-assets/{asset}/usage', [A\FixedAssetController::class, 'storeUsage'])->name('fixed-assets.usage');
        Route::post('/fixed-assets/{asset}/impair', [A\FixedAssetController::class, 'impair'])->name('fixed-assets.impair');

        // Cheques
        Route::get('/cheques', [A\ChequeController::class, 'index'])->name('cheques.index');
        Route::post('/cheques', [A\ChequeController::class, 'store'])->name('cheques.store');
        Route::post('/cheques/{cheque}/transition', [A\ChequeController::class, 'transition'])->name('cheques.transition');

        // Bank reconciliation
        Route::get('/reconciliations', [A\BankReconciliationController::class, 'index'])->name('reconciliations.index');
        Route::post('/reconciliations', [A\BankReconciliationController::class, 'store'])->name('reconciliations.store');
        Route::get('/reconciliations/{reconciliation}', [A\BankReconciliationController::class, 'show'])->name('reconciliations.show');
        Route::put('/reconciliations/{reconciliation}', [A\BankReconciliationController::class, 'update'])->name('reconciliations.update');

        // Budgets
        Route::get('/budgets', [A\BudgetController::class, 'index'])->name('budgets.index');
        Route::post('/budgets', [A\BudgetController::class, 'store'])->name('budgets.store');
        Route::get('/budgets/{budget}', [A\BudgetController::class, 'show'])->name('budgets.show');
        Route::put('/budgets/{budget}', [A\BudgetController::class, 'updateLines'])->name('budgets.update');

        // Financial statements & statutory reports
        Route::get('/reports/income-statement', [A\FinancialReportController::class, 'incomeStatement'])->name('reports.income-statement');
        Route::get('/reports/balance-sheet', [A\FinancialReportController::class, 'balanceSheet'])->name('reports.balance-sheet');
        Route::get('/reports/cash-flow', [A\FinancialReportController::class, 'cashFlow'])->name('reports.cash-flow');
        Route::get('/reports/aging', [A\FinancialReportController::class, 'aging'])->name('reports.aging');
        Route::get('/reports/vat-return', [A\FinancialReportController::class, 'vatReturn'])->name('reports.vat-return');
        Route::get('/reports/withholding', [A\FinancialReportController::class, 'withholding'])->name('reports.withholding');
        Route::post('/reports/vat-return/settle', [A\FinancialReportController::class, 'settleVat'])->name('reports.vat-return.settle');
        Route::delete('/reports/vat-settlements/{settlement}', [A\FinancialReportController::class, 'cancelVatSettlement'])->name('reports.vat-settlements.cancel');

        // General Ledger
        Route::get('/ledger', [GeneralLedgerController::class, 'index'])->name('ledger.index');
        Route::get('/statements/consolidated', [ConsolidatedStatementController::class, 'index'])->name('statements.consolidated');

        // Control reports (exceptions, sub-ledger reconciliation, party balances, cash movement, dormant accounts)
        Route::get('/controls', [A\ControlReportsController::class, 'index'])->name('controls.index');
        Route::post('/controls/forecast-snapshot', [A\ControlReportsController::class, 'forecastSnapshot'])->name('controls.forecast-snapshot');
        Route::get('/controls/{report}', [A\ControlReportsController::class, 'show'])->name('controls.show')->where('report', 'controls-exceptions|party-reconciliation|customer-balances|supplier-balances|cash-movement|dormant-accounts|unusual-expenses|budget-dimensions|forecast-vs-actual|closing-checklist|year-reconciliation|inventory-reconciliation|chart-conflicts|approval-flow');

        // Trial Balance
        Route::get('/trial-balance', [TrialBalanceController::class, 'index'])->name('trial-balance.index');
    });

    // 10. Reports Module
    Route::prefix('reports')->name('reports.')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('/sales', [ReportController::class, 'sales'])->name('sales');
        Route::get('/purchases', [ReportController::class, 'purchases'])->name('purchases');
        Route::get('/insights', [InsightsController::class, 'index'])->name('insights');
        Route::get('/export/{report}/{format}', [ReportExportController::class, 'download'])->whereIn('format', ['xlsx', 'pdf'])->name('export');
        Route::get('/inventory', [ReportController::class, 'inventory'])->name('inventory');
        Route::get('/financial', [ReportController::class, 'financial'])->name('financial');
        Route::get('/vat', [ReportController::class, 'vat'])->name('vat');
    });

    // 11. Users & Roles
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])->name('users.create');
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::put('/users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::put('/users/{user}/permissions', [UserController::class, 'updatePermissions'])->name('users.permissions');
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');

    Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
    Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    Route::put('/roles/{role}/permissions', [RoleController::class, 'updatePermissions'])->name('roles.permissions');
    Route::post('/roles/{role}/duplicate', [RoleController::class, 'duplicate'])->name('roles.duplicate');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

    Route::get('/audit-log', [AuditLogController::class, 'index'])->name('audit.index');

    // Approval workflow rules
    Route::get('/approval-rules', [ApprovalRuleController::class, 'index'])->name('approval-rules.index');
    Route::post('/approval-rules', [ApprovalRuleController::class, 'store'])->name('approval-rules.store');
    Route::post('/approval-requests/{approvalRequest}/{decision}', [ApprovalRuleController::class, 'decide'])->name('approval-requests.decide');
    Route::delete('/approval-rules/{rule}', [ApprovalRuleController::class, 'destroy'])->name('approval-rules.destroy');

    // 12. HR Module
    Route::prefix('hr')->name('hr.')->group(function () {
        Route::get('/employees', [EmployeeController::class, 'index'])->name('employees.index');
        Route::get('/employees/create', [EmployeeController::class, 'create'])->name('employees.create');
        Route::post('/employees', [EmployeeController::class, 'store'])->name('employees.store');
        Route::get('/employees/{employee}', [EmployeeController::class, 'show'])->name('employees.show');
        Route::get('/employees/{employee}/edit', [EmployeeController::class, 'edit'])->name('employees.edit');
        Route::put('/employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');
        Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy'])->name('employees.destroy');
        Route::post('/employees/{employee}/documents', [EmployeeController::class, 'storeDocument'])->name('employees.documents.store');
        Route::delete('/employees/{employee}/documents/{document}', [EmployeeController::class, 'destroyDocument'])->name('employees.documents.destroy');
        Route::post('/employees/{employee}/pay-items', [EmployeeController::class, 'storePayItem'])->name('employees.pay-items.store');
        Route::delete('/employees/{employee}/pay-items/{item}', [EmployeeController::class, 'destroyPayItem'])->name('employees.pay-items.destroy');

        Route::get('/settings', [HrSettingsController::class, 'show'])->name('settings');
        Route::put('/settings/{group}', [HrSettingsController::class, 'update'])->name('settings.update');
        Route::delete('/settings/{group}', [HrSettingsController::class, 'reset'])->name('settings.reset');
        Route::put('/leave-types/{leaveType}', [HrSettingsController::class, 'updateLeaveType'])->name('leave-types.update');
        Route::post('/holidays', [HrSettingsController::class, 'storeHoliday'])->name('holidays.store');
        Route::delete('/holidays/{holiday}', [HrSettingsController::class, 'destroyHoliday'])->name('holidays.destroy');

        Route::get('/nationalities', [NationalityController::class, 'index'])->name('nationalities.index');
        Route::get('/nationalities/create', [NationalityController::class, 'create'])->name('nationalities.create');
        Route::post('/nationalities', [NationalityController::class, 'store'])->name('nationalities.store');
        Route::get('/nationalities/{nationality}/edit', [NationalityController::class, 'edit'])->name('nationalities.edit');
        Route::put('/nationalities/{nationality}', [NationalityController::class, 'update'])->name('nationalities.update');

        Route::get('/organization', [HrOperationsController::class, 'organization'])->name('organization');
        Route::post('/organization/departments', [HrOperationsController::class, 'storeDepartment'])->name('departments.store');
        Route::put('/organization/departments/{department}', [HrOperationsController::class, 'updateDepartment'])->name('departments.update');
        Route::delete('/organization/departments/{department}', [HrOperationsController::class, 'destroyDepartment'])->name('departments.destroy');
        Route::post('/organization/positions', [HrOperationsController::class, 'storePosition'])->name('positions.store');
        Route::put('/organization/positions/{position}', [HrOperationsController::class, 'updatePosition'])->name('positions.update');
        Route::delete('/organization/positions/{position}', [HrOperationsController::class, 'destroyPosition'])->name('positions.destroy');
        Route::post('/organization/shifts', [HrOperationsController::class, 'storeShift'])->name('shifts.store');
        Route::put('/organization/shifts/{shift}', [HrOperationsController::class, 'updateShift'])->name('shifts.update');
        Route::delete('/organization/shifts/{shift}', [HrOperationsController::class, 'destroyShift'])->name('shifts.destroy');
        Route::post('/organization/shift-assignments', [HrOperationsController::class, 'storeShiftAssignment'])->name('shift-assignments.store');
        Route::delete('/organization/shift-assignments/{assignment}', [HrOperationsController::class, 'destroyShiftAssignment'])->name('shift-assignments.destroy');

        Route::get('/attendance', [HrOperationsController::class, 'attendance'])->name('attendance.index');
        Route::post('/attendance', [HrOperationsController::class, 'storeAttendance'])->name('attendance.store');
        Route::post('/attendance/import', [HrOperationsController::class, 'importAttendance'])->name('attendance.import');
        Route::get('/attendance/overtime', [HrOperationsController::class, 'overtime'])->name('overtime.index');
        Route::post('/attendance/overtime', [HrOperationsController::class, 'decideOvertime'])->name('overtime.decide');

        Route::get('/leaves', [HrOperationsController::class, 'leaves'])->name('leaves.index');
        Route::post('/leaves', [HrOperationsController::class, 'storeLeave'])->name('leaves.store');
        Route::post('/leaves/{leave}/decide', [HrOperationsController::class, 'decideLeave'])->name('leaves.decide');
        Route::post('/leaves/{leave}/end', [HrOperationsController::class, 'endLeave'])->name('leaves.end');

        Route::get('/admin-requests', [AdminRequestController::class, 'index'])->name('admin-requests.index');
        Route::get('/admin-requests/inbox', [AdminRequestController::class, 'inbox'])->name('admin-requests.inbox');
        Route::get('/admin-requests/create', [AdminRequestController::class, 'create'])->name('admin-requests.create');
        Route::post('/admin-requests', [AdminRequestController::class, 'store'])->name('admin-requests.store');
        Route::get('/admin-requests/{adminRequest}', [AdminRequestController::class, 'show'])->whereNumber('adminRequest')->name('admin-requests.show');
        Route::get('/admin-requests/{adminRequest}/edit', [AdminRequestController::class, 'edit'])->whereNumber('adminRequest')->name('admin-requests.edit');
        Route::put('/admin-requests/{adminRequest}', [AdminRequestController::class, 'update'])->whereNumber('adminRequest')->name('admin-requests.update');
        Route::delete('/admin-requests/{adminRequest}', [AdminRequestController::class, 'destroy'])->whereNumber('adminRequest')->name('admin-requests.destroy');
        Route::post('/admin-requests/{adminRequest}/send', [AdminRequestController::class, 'send'])->whereNumber('adminRequest')->name('admin-requests.send');
        Route::post('/admin-requests/{adminRequest}/receive-all', [AdminRequestLineController::class, 'receiveAll'])->whereNumber('adminRequest')->name('admin-requests.receive-all');
        Route::post('/admin-requests/{adminRequest}/lines/{line}/receive', [AdminRequestLineController::class, 'receive'])->whereNumber(['adminRequest', 'line'])->name('admin-requests.lines.receive');
        Route::post('/admin-requests/{adminRequest}/lines/{line}/assign', [AdminRequestLineController::class, 'assign'])->whereNumber(['adminRequest', 'line'])->name('admin-requests.lines.assign');
        Route::post('/admin-requests/{adminRequest}/lines/{line}/notify', [AdminRequestLineController::class, 'notify'])->whereNumber(['adminRequest', 'line'])->name('admin-requests.lines.notify');
        Route::post('/admin-requests/{adminRequest}/lines/{line}/attendance', [AdminRequestLineController::class, 'attendance'])->whereNumber(['adminRequest', 'line'])->name('admin-requests.lines.attendance');
        Route::post('/admin-requests/{adminRequest}/lines/{line}/reopen', [AdminRequestLineController::class, 'reopen'])->whereNumber(['adminRequest', 'line'])->name('admin-requests.lines.reopen');

        Route::get('/loans', [HrOperationsController::class, 'loans'])->name('loans.index');
        Route::post('/loans', [HrOperationsController::class, 'storeLoan'])->name('loans.store');
        Route::post('/loans/{loan}/decide', [HrOperationsController::class, 'decideLoan'])->name('loans.decide');
        Route::post('/loans/{loan}/repay', [HrOperationsController::class, 'repayLoan'])->name('loans.repay');
        Route::post('/loans/{loan}/reschedule', [HrOperationsController::class, 'rescheduleLoan'])->name('loans.reschedule');
        Route::post('/loans/{loan}/cancel', [HrOperationsController::class, 'cancelLoan'])->name('loans.cancel');

        Route::get('/settlements', [HrOperationsController::class, 'settlements'])->name('settlements.index');
        Route::post('/settlements', [HrOperationsController::class, 'storeSettlement'])->name('settlements.store');
        Route::post('/settlements/{settlement}/approve', [HrOperationsController::class, 'approveSettlement'])->name('settlements.approve');
        Route::delete('/settlements/{settlement}', [HrOperationsController::class, 'cancelSettlement'])->name('settlements.cancel');
        Route::post('/settlements/{settlement}/unapprove', [HrOperationsController::class, 'unapproveSettlement'])->name('settlements.unapprove');
        Route::post('/settlements/{settlement}/pay', [HrOperationsController::class, 'paySettlement'])->name('settlements.pay');
        Route::post('/settlements/{settlement}/unpay', [HrOperationsController::class, 'unpaySettlement'])->name('settlements.unpay');
        Route::post('/settlements/provision', [HrOperationsController::class, 'accrueProvision'])->name('settlements.provision');

        Route::get('/payroll', [PayrollController::class, 'index'])->name('payroll.index');
        Route::post('/payroll', [PayrollController::class, 'store'])->name('payroll.store');
        Route::get('/payroll/{payroll}', [PayrollController::class, 'show'])->name('payroll.show');
        Route::post('/payroll/{payroll}/recalculate', [PayrollController::class, 'recalculate'])->name('payroll.recalculate');
        Route::post('/payroll/{payroll}/approve', [PayrollController::class, 'approve'])->name('payroll.approve');
        Route::post('/payroll/{payroll}/unapprove', [PayrollController::class, 'unapprove'])->name('payroll.unapprove');
        Route::post('/payroll/{payroll}/pay', [PayrollController::class, 'pay'])->name('payroll.pay');
        Route::post('/payroll/{payroll}/unpay', [PayrollController::class, 'unpay'])->name('payroll.unpay');
        Route::delete('/payroll/{payroll}', [PayrollController::class, 'destroy'])->name('payroll.destroy');
        Route::post('/payroll/{payroll}/adjustments', [PayrollController::class, 'storeAdjustment'])->name('payroll.adjustments.store');
        Route::delete('/payroll/{payroll}/adjustments/{adjustment}', [PayrollController::class, 'destroyAdjustment'])->name('payroll.adjustments.destroy');
        Route::get('/payroll/{payroll}/wps', [PayrollController::class, 'wps'])->name('payroll.wps');
        Route::get('/reports/gosi', [HrReportController::class, 'gosi'])->name('reports.gosi');
        Route::get('/reports/saudization', [HrReportController::class, 'saudization'])->name('reports.saudization');
        Route::get('/reports/documents', [HrReportController::class, 'documents'])->name('reports.documents');
        Route::get('/reports/payroll-summary', [HrReportController::class, 'payrollSummary'])->name('reports.payroll-summary');
        Route::get('/reports/leave-balances', [HrReportController::class, 'leaveBalances'])->name('reports.leave-balances');
        Route::get('/reports/loans', [HrReportController::class, 'loans'])->name('reports.loans');
        Route::get('/reports/attendance', [HrReportController::class, 'attendance'])->name('reports.attendance');
        Route::get('/payroll/{payroll}/payslips/{item}', [PayrollController::class, 'payslip'])->name('payroll.payslip');

        Route::get('/me', [SelfServiceController::class, 'index'])->name('me');
        Route::post('/me/leaves', [SelfServiceController::class, 'requestLeave'])->name('me.leaves');
        Route::post('/me/loans', [SelfServiceController::class, 'requestLoan'])->name('me.loans');
        Route::post('/me/leaves/{leave}/cancel', [SelfServiceController::class, 'cancelLeave'])->name('me.leaves.cancel');
        Route::post('/me/loans/{loan}/cancel', [SelfServiceController::class, 'cancelLoan'])->name('me.loans.cancel');
        Route::get('/me/payslips/{item}', [SelfServiceController::class, 'payslip'])->name('me.payslip');
        Route::post('/me/punch', [SelfServiceController::class, 'punch'])->name('me.punch');
        Route::post('/me/team-leaves/{leave}', [SelfServiceController::class, 'decideTeamLeave'])->name('me.team-leaves.decide');
    });

    // 13. Branches, Templates, Settings
    Route::get('/branches', [BranchController::class, 'index'])->name('branches.index');
    Route::post('/branches', [BranchController::class, 'store'])->name('branches.store');
    Route::put('/branches/{branch}', [BranchController::class, 'update'])->name('branches.update');
    Route::post('/branches/tax-rates', [BranchController::class, 'taxRates'])->name('branches.tax-rates');
    Route::delete('/branches/{branch}', [BranchController::class, 'destroy'])->name('branches.destroy');

    Route::get('/templates', [TemplateController::class, 'index'])->name('templates.index');
    Route::get('/templates/create', [TemplateController::class, 'create'])->name('templates.create');
    Route::post('/templates', [TemplateController::class, 'store'])->name('templates.store');
    // The print design of each report (the reports of the export catalog)
    Route::get('/templates/reports/{key}', [ReportTemplateController::class, 'open'])->name('templates.reports.open');
    Route::delete('/templates/reports/design/{template}', [ReportTemplateController::class, 'reset'])->name('templates.reports.reset');
    Route::get('/templates/{template}/designer', [TemplateController::class, 'designer'])->name('templates.designer');
    Route::put('/templates/{template}', [TemplateController::class, 'update'])->name('templates.update');
    Route::post('/templates/{template}/duplicate', [TemplateController::class, 'duplicate'])->name('templates.duplicate');
    Route::post('/templates/{template}/default', [TemplateController::class, 'setDefault'])->name('templates.default');
    Route::delete('/templates/{template}', [TemplateController::class, 'destroy'])->name('templates.destroy');
    Route::post('/templates/images', [FreeformTemplateController::class, 'upload'])->name('templates.images');
    Route::get('/templates/fonts/{font}', [FreeformTemplateController::class, 'font'])->name('templates.fonts');
    Route::get('/templates/images/{file}', [FreeformTemplateController::class, 'image'])->name('templates.image');
    Route::get('/templates/{template}/data', [FreeformTemplateController::class, 'data'])->name('templates.data');
    Route::post('/templates/{template}/preview', [FreeformTemplateController::class, 'preview'])->name('templates.preview');
    Route::get('/templates/{template}/preset', [FreeformTemplateController::class, 'preset'])->name('templates.preset');

    Route::get('/settings', [CompanySettingController::class, 'index'])->name('settings.index');
    Route::get('/settings/currencies', [CurrencyController::class, 'index'])->name('settings.currencies');
    Route::get('/settings/messaging', [MessagingSettingsController::class, 'edit'])->name('settings.messaging');
    Route::put('/settings/messaging', [MessagingSettingsController::class, 'update'])->name('settings.messaging.update');
    Route::post('/settings/messaging/test', [MessagingSettingsController::class, 'test'])->name('settings.messaging.test');
    Route::get('/settings/assistant', [AssistantSettingsController::class, 'index'])->name('settings.assistant');
    Route::put('/settings/assistant', [AssistantSettingsController::class, 'update'])->name('settings.assistant.update');
    Route::post('/settings/assistant/test', [AssistantSettingsController::class, 'test'])->name('settings.assistant.test');
    Route::post('/settings/assistant/telegram', [AssistantSettingsController::class, 'telegram'])->name('settings.assistant.telegram');
    Route::post('/settings/assistant/senders', [AssistantSettingsController::class, 'storeSender'])->name('settings.assistant.senders.store');
    Route::put('/settings/assistant/senders/{sender}', [AssistantSettingsController::class, 'updateSender'])->name('settings.assistant.senders.update');
    Route::delete('/settings/assistant/senders/{sender}', [AssistantSettingsController::class, 'destroySender'])->name('settings.assistant.senders.destroy');
    Route::post('/settings/assistant/messages/{message}/retry', [AssistantSettingsController::class, 'retry'])->name('settings.assistant.messages.retry');
    Route::post('/settings/assistant/messages/{message}/close', [AssistantSettingsController::class, 'close'])->name('settings.assistant.messages.close');
    Route::get('/settings/assistant/messages/{message}/file', [AssistantSettingsController::class, 'file'])->name('settings.assistant.messages.file');
    Route::get('/settings/modules', [ModuleSettingsController::class, 'index'])->name('settings.modules');
    Route::put('/settings/modules', [ModuleSettingsController::class, 'update'])->name('settings.modules.update');
    Route::get('/settings/numbering', [NumberingController::class, 'index'])->name('settings.numbering');
    Route::put('/settings/numbering/{type}/{year}', [NumberingController::class, 'update'])->whereNumber('year')->name('settings.numbering.update');
    Route::post('/settings/numbering/{type}', [NumberingController::class, 'add'])->name('settings.numbering.add');
    Route::delete('/settings/numbering/{type}/{year}', [NumberingController::class, 'destroy'])->whereNumber('year')->name('settings.numbering.destroy');
    Route::post('/settings/currencies', [CurrencyController::class, 'store'])->name('settings.currencies.store');
    Route::post('/settings/currencies/rates', [CurrencyController::class, 'storeRate'])->name('settings.currencies.rates');
    Route::delete('/settings/currencies/{currency}', [CurrencyController::class, 'destroy'])->name('settings.currencies.destroy');
    Route::put('/settings', [CompanySettingController::class, 'update'])->name('settings.update');
    Route::post('/settings/logo', [CompanySettingController::class, 'uploadLogo'])->name('settings.logo.upload');
    Route::delete('/settings/logo', [CompanySettingController::class, 'deleteLogo'])->name('settings.logo.delete');
    Route::post('/settings/zatca/onboard', [CompanySettingController::class, 'onboardZatca'])->name('settings.zatca.onboard');

    // Subscription, integrations, notifications, data transfer
    Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
    Route::get('/billing/invoices/{invoice}', [BillingController::class, 'invoice'])->name('billing.invoices.show');
    Route::post('/billing/invoices/{invoice}/pay', [PaymentController::class, 'checkout'])->name('billing.invoices.pay');
    Route::post('/billing/plan', [BillingController::class, 'requestPlan'])->name('billing.plan');
    Route::put('/billing/domain', [BillingController::class, 'updateDomain'])->name('billing.domain');
    Route::post('/billing/domain/verify', [BillingController::class, 'verifyDomain'])->name('billing.domain.verify');
    Route::post('/billing/export', [BillingController::class, 'exportData'])->name('billing.export');
    Route::get('/billing/export/{export}', [BillingController::class, 'downloadExport'])->name('billing.export.download');

    Route::get('/integrations', [IntegrationController::class, 'index'])->name('integrations.index');
    Route::post('/integrations/tokens', [IntegrationController::class, 'storeToken'])->name('integrations.tokens.store');
    Route::delete('/integrations/tokens/{token}', [IntegrationController::class, 'destroyToken'])->name('integrations.tokens.destroy');
    Route::post('/integrations/webhooks', [IntegrationController::class, 'storeWebhook'])->name('webhooks.store');
    Route::delete('/integrations/webhooks/{webhook}', [IntegrationController::class, 'destroyWebhook'])->name('webhooks.destroy');
    Route::post('/integrations/webhooks/{webhook}/test', [IntegrationController::class, 'testWebhook'])->name('webhooks.test');

    // The idle warning's «متابعة الجلسة» (any request counts as activity).
    Route::post('/session/keep-alive', fn () => response()->noContent())->name('session.keep-alive');
    Route::get('/recycle-bin', [RecycleBinController::class, 'index'])->name('recycle-bin.index');
    Route::post('/recycle-bin/{type}/{id}/restore', [RecycleBinController::class, 'restore'])->name('recycle-bin.restore');
    Route::delete('/recycle-bin/{type}/{id}', [RecycleBinController::class, 'purge'])->name('recycle-bin.purge');
    Route::get('/whats-new', [ReleaseNotesController::class, 'index'])->name('whats-new.index');
    Route::get('/feature-requests', [FeatureRequestController::class, 'index'])->name('feature-requests.index');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::get('/notifications/{id}', [NotificationController::class, 'read'])->name('notifications.read');

    Route::get('/data-transfer', [DataTransferController::class, 'index'])->name('data-transfer.index');
    Route::get('/data-transfer/{type}/export', [DataTransferController::class, 'export'])->name('data-transfer.export');
    Route::get('/data-transfer/{type}/template', [DataTransferController::class, 'template'])->name('data-transfer.template');
    Route::post('/data-transfer/{type}/import', [DataTransferController::class, 'import'])->name('data-transfer.import');

    // CRM
    Route::prefix('crm')->name('crm.')->group(function () {
        Route::get('/leads', [Crm\LeadController::class, 'index'])->name('leads.index');
        Route::post('/leads', [Crm\LeadController::class, 'store'])->name('leads.store');
        Route::get('/leads/{lead}', [Crm\LeadController::class, 'show'])->name('leads.show');
        Route::put('/leads/{lead}', [Crm\LeadController::class, 'update'])->name('leads.update');
        Route::post('/leads/{lead}/move', [Crm\LeadController::class, 'move'])->name('leads.move');
        Route::post('/leads/{lead}/activities', [Crm\LeadController::class, 'storeActivity'])->name('leads.activities.store');
        Route::post('/leads/{lead}/convert', [Crm\LeadController::class, 'convert'])->name('leads.convert');
    });

    // Customer portal accounts (staff side)
    Route::prefix('portal-users')->name('portal.users.')->group(function () {
        Route::get('/', [PortalUserController::class, 'index'])->name('index');
        Route::get('/create', [PortalUserController::class, 'create'])->name('create');
        Route::post('/', [PortalUserController::class, 'store'])->name('store');
        Route::put('/{portalUser}', [PortalUserController::class, 'update'])->name('update');
        Route::post('/{portalUser}/resend', [PortalUserController::class, 'resend'])->name('resend');
        Route::delete('/{portalUser}', [PortalUserController::class, 'destroy'])->name('destroy');
    });

    // Sector packs and the light sector modules
    Route::get('/settings/sector-packs', [SectorPackController::class, 'index'])->name('settings.sector-packs');
    Route::post('/settings/sector-packs/{pack}', [SectorPackController::class, 'apply'])->name('settings.sector-packs.apply');

    Route::prefix('clinic')->name('clinic.')->group(function () {
        Route::get('/patients', [Clinic\PatientController::class, 'index'])->name('patients.index');
        Route::get('/patients/create', [Clinic\PatientController::class, 'create'])->name('patients.create');
        Route::post('/patients', [Clinic\PatientController::class, 'store'])->name('patients.store');
        Route::get('/patients/{patient}', [Clinic\PatientController::class, 'show'])->whereNumber('patient')->name('patients.show');
        Route::get('/patients/{patient}/edit', [Clinic\PatientController::class, 'edit'])->whereNumber('patient')->name('patients.edit');
        Route::put('/patients/{patient}', [Clinic\PatientController::class, 'update'])->whereNumber('patient')->name('patients.update');
        Route::post('/patients/{patient}/visits', [Clinic\PatientController::class, 'storeVisit'])->whereNumber('patient')->name('visits.store');
        Route::post('/visits/{visit}', [Clinic\PatientController::class, 'updateVisit'])->whereNumber('visit')->name('visits.update');
    });

    Route::prefix('gym')->name('gym.')->group(function () {
        Route::get('/checkin', [Gym\CheckinController::class, 'index'])->name('checkin');
        Route::post('/checkin', [Gym\CheckinController::class, 'scan'])->middleware('throttle:120,1')->name('checkin.scan');
        Route::get('/attendance', [Gym\CheckinController::class, 'attendance'])->name('attendance');
    });

    Route::prefix('workshop')->name('workshop.')->group(function () {
        Route::get('/vehicles', [Workshop\VehicleController::class, 'index'])->name('vehicles.index');
        Route::get('/vehicles/create', [Workshop\VehicleController::class, 'create'])->name('vehicles.create');
        Route::post('/vehicles', [Workshop\VehicleController::class, 'store'])->name('vehicles.store');
        Route::get('/vehicles/{vehicle}', [Workshop\VehicleController::class, 'show'])->whereNumber('vehicle')->name('vehicles.show');
        Route::get('/vehicles/{vehicle}/edit', [Workshop\VehicleController::class, 'edit'])->whereNumber('vehicle')->name('vehicles.edit');
        Route::put('/vehicles/{vehicle}', [Workshop\VehicleController::class, 'update'])->whereNumber('vehicle')->name('vehicles.update');
        Route::delete('/vehicles/{vehicle}', [Workshop\VehicleController::class, 'destroy'])->whereNumber('vehicle')->name('vehicles.destroy');
    });

    Route::prefix('real-estate')->name('real-estate.')->group(function () {
        Route::get('/properties', [RealEstate\PropertyController::class, 'index'])->name('properties.index');
        Route::get('/properties/create', [RealEstate\PropertyController::class, 'create'])->name('properties.create');
        Route::post('/properties', [RealEstate\PropertyController::class, 'store'])->name('properties.store');
        Route::get('/properties/{property}', [RealEstate\PropertyController::class, 'show'])->whereNumber('property')->name('properties.show');
        Route::get('/properties/{property}/edit', [RealEstate\PropertyController::class, 'edit'])->whereNumber('property')->name('properties.edit');
        Route::put('/properties/{property}', [RealEstate\PropertyController::class, 'update'])->whereNumber('property')->name('properties.update');
        Route::delete('/properties/{property}', [RealEstate\PropertyController::class, 'destroy'])->whereNumber('property')->name('properties.destroy');
        Route::get('/units/create', [RealEstate\UnitController::class, 'create'])->name('units.create');
        Route::post('/units', [RealEstate\UnitController::class, 'store'])->name('units.store');
        Route::get('/units/{unit}/edit', [RealEstate\UnitController::class, 'edit'])->whereNumber('unit')->name('units.edit');
        Route::put('/units/{unit}', [RealEstate\UnitController::class, 'update'])->whereNumber('unit')->name('units.update');
        Route::delete('/units/{unit}', [RealEstate\UnitController::class, 'destroy'])->whereNumber('unit')->name('units.destroy');
        Route::get('/leases', [RealEstate\LeaseController::class, 'index'])->name('leases.index');
        Route::get('/leases/create', [RealEstate\LeaseController::class, 'create'])->name('leases.create');
        Route::post('/leases', [RealEstate\LeaseController::class, 'store'])->name('leases.store');
        Route::get('/leases/{lease}', [RealEstate\LeaseController::class, 'show'])->whereNumber('lease')->name('leases.show');
        Route::post('/leases/{lease}/end', [RealEstate\LeaseController::class, 'end'])->whereNumber('lease')->name('leases.end');
        Route::get('/report', [RealEstate\LeaseController::class, 'report'])->name('report');
    });

    // Field-service work orders
    Route::prefix('work-orders')->name('work-orders.')->group(function () {
        Route::get('/', [WorkOrders\WorkOrderController::class, 'index'])->name('index');
        Route::get('/board', [WorkOrders\WorkOrderController::class, 'board'])->name('board');
        Route::get('/create', [WorkOrders\WorkOrderController::class, 'create'])->name('create');
        Route::post('/', [WorkOrders\WorkOrderController::class, 'store'])->name('store');
        Route::get('/timesheet', [WorkOrders\ReportController::class, 'timesheet'])->name('timesheet');
        Route::get('/settings', [WorkOrders\ReportController::class, 'settings'])->name('settings');
        Route::put('/settings', [WorkOrders\ReportController::class, 'updateSettings'])->name('settings.update');

        Route::get('/types', [WorkOrders\WorkTypeController::class, 'index'])->name('types.index');
        Route::get('/types/create', [WorkOrders\WorkTypeController::class, 'create'])->name('types.create');
        Route::post('/types', [WorkOrders\WorkTypeController::class, 'store'])->name('types.store');
        Route::get('/types/{type}/edit', [WorkOrders\WorkTypeController::class, 'edit'])->name('types.edit');
        Route::put('/types/{type}', [WorkOrders\WorkTypeController::class, 'update'])->name('types.update');
        Route::delete('/types/{type}', [WorkOrders\WorkTypeController::class, 'destroy'])->name('types.destroy');

        // The technician's phone screen
        Route::get('/mine', [WorkOrders\MineController::class, 'index'])->name('mine.index');
        Route::get('/mine/products', [WorkOrders\MineController::class, 'products'])->name('mine.products');
        Route::get('/mine/{order}', [WorkOrders\MineController::class, 'show'])->whereNumber('order')->name('mine.show');
        Route::post('/mine/{order}/start', [WorkOrders\MineController::class, 'start'])->name('mine.start');
        Route::post('/mine/{order}/stop', [WorkOrders\MineController::class, 'stop'])->name('mine.stop');
        Route::post('/mine/{order}/hold', [WorkOrders\MineController::class, 'hold'])->name('mine.hold');
        Route::post('/mine/{order}/tasks/{task}', [WorkOrders\MineController::class, 'task'])->name('mine.task');
        Route::post('/mine/{order}/parts', [WorkOrders\MineController::class, 'part'])->name('mine.part');
        Route::post('/mine/{order}/photos', [WorkOrders\MineController::class, 'photo'])->name('mine.photo');
        Route::post('/mine/{order}/sign', [WorkOrders\MineController::class, 'sign'])->name('mine.sign');
        Route::post('/mine/{order}/complete', [WorkOrders\MineController::class, 'complete'])->name('mine.complete');

        Route::post('/time/{entry}/stop', [WorkOrders\WorkOrderController::class, 'stopTime'])->name('time.stop');
        Route::put('/time/{entry}', [WorkOrders\WorkOrderController::class, 'updateTime'])->name('time.update');
        Route::post('/parts/{part}/return', [WorkOrders\WorkOrderController::class, 'returnPart'])->name('parts.return');

        Route::get('/{order}', [WorkOrders\WorkOrderController::class, 'show'])->whereNumber('order')->name('show');
        Route::get('/{order}/edit', [WorkOrders\WorkOrderController::class, 'edit'])->whereNumber('order')->name('edit');
        Route::put('/{order}', [WorkOrders\WorkOrderController::class, 'update'])->whereNumber('order')->name('update');
        Route::delete('/{order}', [WorkOrders\WorkOrderController::class, 'destroy'])->whereNumber('order')->name('destroy');
        Route::post('/{order}/hold', [WorkOrders\WorkOrderController::class, 'hold'])->name('hold');
        Route::post('/{order}/complete', [WorkOrders\WorkOrderController::class, 'complete'])->name('complete');
        Route::post('/{order}/reopen', [WorkOrders\WorkOrderController::class, 'reopen'])->name('reopen');
        Route::post('/{order}/cancel', [WorkOrders\WorkOrderController::class, 'cancel'])->name('cancel');
        Route::post('/{order}/sign', [WorkOrders\WorkOrderController::class, 'sign'])->name('sign');
        Route::post('/{order}/invoice', [WorkOrders\WorkOrderController::class, 'invoice'])->name('invoice');
        Route::post('/{order}/time', [WorkOrders\WorkOrderController::class, 'storeTime'])->name('time.store');
        Route::post('/{order}/parts', [WorkOrders\WorkOrderController::class, 'storePart'])->name('parts.store');
        Route::post('/{order}/attachments', [WorkOrders\WorkOrderController::class, 'storeAttachment'])->name('attachments.store');
    });

    // Bookings & appointments
    Route::prefix('bookings')->name('bookings.')->group(function () {
        Route::get('/', [Bookings\BookingController::class, 'index'])->name('index');
        Route::get('/calendar', [Bookings\BookingController::class, 'calendar'])->name('calendar');
        Route::get('/slots', [Bookings\BookingController::class, 'slots'])->name('slots');
        Route::get('/create', [Bookings\BookingController::class, 'create'])->name('create');
        Route::post('/', [Bookings\BookingController::class, 'store'])->name('store');

        Route::get('/resources', [Bookings\ResourceController::class, 'index'])->name('resources.index');
        Route::get('/resources/create', [Bookings\ResourceController::class, 'create'])->name('resources.create');
        Route::post('/resources', [Bookings\ResourceController::class, 'store'])->name('resources.store');
        Route::get('/resources/{resource}/edit', [Bookings\ResourceController::class, 'edit'])->name('resources.edit');
        Route::put('/resources/{resource}', [Bookings\ResourceController::class, 'update'])->name('resources.update');
        Route::delete('/resources/{resource}', [Bookings\ResourceController::class, 'destroy'])->name('resources.destroy');

        Route::get('/services', [Bookings\BookableServiceController::class, 'index'])->name('services.index');
        Route::get('/services/create', [Bookings\BookableServiceController::class, 'create'])->name('services.create');
        Route::post('/services', [Bookings\BookableServiceController::class, 'store'])->name('services.store');
        Route::get('/services/{service}/edit', [Bookings\BookableServiceController::class, 'edit'])->name('services.edit');
        Route::put('/services/{service}', [Bookings\BookableServiceController::class, 'update'])->name('services.update');
        Route::delete('/services/{service}', [Bookings\BookableServiceController::class, 'destroy'])->name('services.destroy');

        Route::get('/packages', [Bookings\PackageController::class, 'index'])->name('packages.index');
        Route::get('/packages/create', [Bookings\PackageController::class, 'create'])->name('packages.create');
        Route::post('/packages', [Bookings\PackageController::class, 'store'])->name('packages.store');
        Route::get('/packages/sell', [Bookings\PackageController::class, 'sell'])->name('customer-packages.sell');
        Route::post('/packages/sell', [Bookings\PackageController::class, 'storeSold'])->name('customer-packages.store');
        Route::get('/packages/sold/{customerPackage}', [Bookings\PackageController::class, 'showSold'])->name('customer-packages.show');
        Route::post('/packages/sold/{customerPackage}/give-back', [Bookings\PackageController::class, 'giveBack'])->name('customer-packages.give-back');
        Route::get('/packages/{package}/edit', [Bookings\PackageController::class, 'edit'])->name('packages.edit');
        Route::put('/packages/{package}', [Bookings\PackageController::class, 'update'])->name('packages.update');
        Route::delete('/packages/{package}', [Bookings\PackageController::class, 'destroy'])->name('packages.destroy');

        Route::get('/settings', [Bookings\SettingsController::class, 'show'])->name('settings');
        Route::put('/settings', [Bookings\SettingsController::class, 'update'])->name('settings.update');

        Route::get('/{booking}', [Bookings\BookingController::class, 'show'])->whereNumber('booking')->name('show');
        Route::get('/{booking}/edit', [Bookings\BookingController::class, 'edit'])->whereNumber('booking')->name('edit');
        Route::put('/{booking}', [Bookings\BookingController::class, 'update'])->whereNumber('booking')->name('update');
        Route::post('/{booking}/confirm', [Bookings\BookingController::class, 'confirm'])->name('confirm');
        Route::post('/{booking}/complete', [Bookings\BookingController::class, 'complete'])->name('complete');
        Route::post('/{booking}/cancel', [Bookings\BookingController::class, 'cancel'])->name('cancel');
        Route::post('/{booking}/no-show', [Bookings\BookingController::class, 'noShow'])->name('no-show');
    });

    // Contracts
    Route::prefix('contracts')->name('contracts.')->group(function () {
        Route::get('/', [ContractController::class, 'index'])->name('index');
        Route::get('/create', [ContractController::class, 'create'])->name('create');
        Route::post('/', [ContractController::class, 'store'])->name('store');
        Route::post('/attachments', [ContractController::class, 'uploadAttachment'])->name('attachments.upload');
        Route::post('/obligations/{obligation}/toggle', [ContractController::class, 'toggleObligation'])->name('obligations.toggle');
        Route::get('/templates', [ContractTemplateController::class, 'index'])->name('templates.index');
        Route::get('/templates/create', [ContractTemplateController::class, 'create'])->name('templates.create');
        Route::post('/templates', [ContractTemplateController::class, 'store'])->name('templates.store');
        Route::get('/templates/{template}/edit', [ContractTemplateController::class, 'edit'])->name('templates.edit');
        Route::put('/templates/{template}', [ContractTemplateController::class, 'update'])->name('templates.update');
        Route::delete('/templates/{template}', [ContractTemplateController::class, 'destroy'])->name('templates.destroy');
        Route::get('/{contract}', [ContractController::class, 'show'])->whereNumber('contract')->name('show');
        Route::get('/{contract}/edit', [ContractController::class, 'edit'])->whereNumber('contract')->name('edit');
        Route::put('/{contract}', [ContractController::class, 'update'])->whereNumber('contract')->name('update');
        Route::delete('/{contract}', [ContractController::class, 'destroy'])->whereNumber('contract')->name('destroy');
        Route::post('/{contract}/submit', [ContractController::class, 'submit'])->name('submit');
        Route::post('/{contract}/approve', [ContractController::class, 'approve'])->name('approve');
        Route::post('/{contract}/reject', [ContractController::class, 'reject'])->name('reject');
        Route::post('/{contract}/activate', [ContractController::class, 'activate'])->name('activate');
        Route::post('/{contract}/terminate', [ContractController::class, 'terminate'])->name('terminate');
        Route::post('/{contract}/renew', [ContractController::class, 'renew'])->name('renew');
        Route::post('/{contract}/amend', [ContractController::class, 'amend'])->name('amend');
        Route::post('/{contract}/share', [ContractController::class, 'share'])->name('share');
    });

    // Customer support: tickets and SLA
    Route::prefix('support')->name('support.')->group(function () {
        Route::get('/tickets', [TicketController::class, 'index'])->name('tickets.index');
        Route::get('/tickets/create', [TicketController::class, 'create'])->name('tickets.create');
        Route::post('/tickets', [TicketController::class, 'store'])->name('tickets.store');
        Route::get('/tickets/{ticket}', [TicketController::class, 'show'])->whereNumber('ticket')->name('tickets.show');
        Route::patch('/tickets/{ticket}', [TicketController::class, 'update'])->name('tickets.update');
        Route::post('/tickets/{ticket}/reply', [TicketController::class, 'reply'])->name('tickets.reply');
        Route::get('/settings', [SupportSettingsController::class, 'index'])->name('settings.index');
        Route::put('/settings/sla', [SupportSettingsController::class, 'saveSla'])->name('settings.sla');
        Route::post('/settings/categories', [SupportSettingsController::class, 'storeCategory'])->name('settings.categories.store');
        Route::post('/settings/categories/{category}/toggle', [SupportSettingsController::class, 'toggleCategory'])->name('settings.categories.toggle');
        Route::delete('/settings/categories/{category}', [SupportSettingsController::class, 'destroyCategory'])->name('settings.categories.destroy');
    });

    // Manufacturing: work centres, BOMs, routings, production orders, process costing, MRP, quality, subcontracting
    Route::prefix('manufacturing')->name('manufacturing.')->group(function () {
        Route::get('/', [Mfg\DashboardController::class, 'index'])->name('dashboard');

        Route::get('/work-centers', [Mfg\WorkCenterController::class, 'index'])->name('work-centers.index');
        Route::get('/work-centers/create', [Mfg\WorkCenterController::class, 'create'])->name('work-centers.create');
        Route::post('/work-centers', [Mfg\WorkCenterController::class, 'store'])->name('work-centers.store');
        Route::get('/work-centers/{workCenter}/edit', [Mfg\WorkCenterController::class, 'edit'])->name('work-centers.edit');
        Route::put('/work-centers/{workCenter}', [Mfg\WorkCenterController::class, 'update'])->name('work-centers.update');
        Route::delete('/work-centers/{workCenter}', [Mfg\WorkCenterController::class, 'destroy'])->name('work-centers.destroy');

        Route::get('/boms', [Mfg\BomController::class, 'index'])->name('boms.index');
        Route::get('/boms/create', [Mfg\BomController::class, 'create'])->name('boms.create');
        Route::post('/boms', [Mfg\BomController::class, 'store'])->name('boms.store');
        Route::post('/boms/standard-costs', [Mfg\BomController::class, 'standardCosts'])->name('boms.standard-costs');
        Route::get('/boms/{bom}/edit', [Mfg\BomController::class, 'edit'])->name('boms.edit');
        Route::put('/boms/{bom}', [Mfg\BomController::class, 'update'])->name('boms.update');
        Route::delete('/boms/{bom}', [Mfg\BomController::class, 'destroy'])->name('boms.destroy');

        Route::get('/routings', [Mfg\RoutingController::class, 'index'])->name('routings.index');
        Route::get('/routings/create', [Mfg\RoutingController::class, 'create'])->name('routings.create');
        Route::post('/routings', [Mfg\RoutingController::class, 'store'])->name('routings.store');
        Route::get('/routings/{routing}/edit', [Mfg\RoutingController::class, 'edit'])->name('routings.edit');
        Route::put('/routings/{routing}', [Mfg\RoutingController::class, 'update'])->name('routings.update');
        Route::delete('/routings/{routing}', [Mfg\RoutingController::class, 'destroy'])->name('routings.destroy');

        Route::get('/orders', [Mfg\ProductionOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/create', [Mfg\ProductionOrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [Mfg\ProductionOrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [Mfg\ProductionOrderController::class, 'show'])->name('orders.show');
        Route::get('/orders/{order}/print', [Mfg\ProductionOrderController::class, 'print'])->name('orders.print');
        Route::post('/orders/{order}/release', [Mfg\ProductionOrderController::class, 'release'])->name('orders.release');
        Route::post('/orders/{order}/issue', [Mfg\ProductionOrderController::class, 'issue'])->name('orders.issue');
        Route::post('/orders/{order}/issue-all', [Mfg\ProductionOrderController::class, 'issueAll'])->name('orders.issue-all');
        Route::post('/orders/{order}/return', [Mfg\ProductionOrderController::class, 'return'])->name('orders.return');
        Route::post('/orders/{order}/time', [Mfg\ProductionOrderController::class, 'time'])->name('orders.time');
        Route::post('/orders/{order}/receive', [Mfg\ProductionOrderController::class, 'receive'])->name('orders.receive');
        Route::post('/orders/{order}/close', [Mfg\ProductionOrderController::class, 'close'])->name('orders.close');
        Route::post('/orders/{order}/cancel', [Mfg\ProductionOrderController::class, 'cancel'])->name('orders.cancel');
        Route::delete('/orders/{order}', [Mfg\ProductionOrderController::class, 'destroy'])->name('orders.destroy');

        Route::get('/shop-floor', [Mfg\ShopFloorController::class, 'index'])->name('shop-floor.index');
        Route::post('/shop-floor/log', [Mfg\ShopFloorController::class, 'log'])->name('shop-floor.log');

        Route::get('/process/stages', [Mfg\ProcessStageController::class, 'index'])->name('stages.index');
        Route::get('/process/stages/create', [Mfg\ProcessStageController::class, 'create'])->name('stages.create');
        Route::post('/process/stages', [Mfg\ProcessStageController::class, 'store'])->name('stages.store');
        Route::get('/process/stages/{stage}/edit', [Mfg\ProcessStageController::class, 'edit'])->name('stages.edit');
        Route::put('/process/stages/{stage}', [Mfg\ProcessStageController::class, 'update'])->name('stages.update');
        Route::delete('/process/stages/{stage}', [Mfg\ProcessStageController::class, 'destroy'])->name('stages.destroy');
        Route::get('/process/periods', [Mfg\ProcessPeriodController::class, 'index'])->name('periods.index');
        Route::get('/process/periods/create', [Mfg\ProcessPeriodController::class, 'create'])->name('periods.create');
        Route::post('/process/periods', [Mfg\ProcessPeriodController::class, 'store'])->name('periods.store');
        Route::get('/process/periods/{period}', [Mfg\ProcessPeriodController::class, 'show'])->name('periods.show');
        Route::post('/process/periods/{period}/issue', [Mfg\ProcessPeriodController::class, 'issue'])->name('periods.issue');
        Route::post('/process/periods/{period}/conversion', [Mfg\ProcessPeriodController::class, 'conversion'])->name('periods.conversion');
        Route::post('/process/periods/{period}/close', [Mfg\ProcessPeriodController::class, 'close'])->name('periods.close');

        Route::get('/mrp', [Mfg\MrpController::class, 'index'])->name('mrp.index');
        Route::post('/mrp/run', [Mfg\MrpController::class, 'run'])->name('mrp.run');
        Route::get('/mrp/runs/{run}/status', [Mfg\MrpController::class, 'status'])->name('mrp.status');
        Route::get('/mrp/runs/{run}/projection', [Mfg\MrpController::class, 'projection'])->name('mrp.projection');
        Route::post('/mrp/convert-purchase', [Mfg\MrpController::class, 'convertPurchase'])->name('mrp.convert-purchase');
        Route::post('/mrp/{suggestion}/convert-production', [Mfg\MrpController::class, 'convertProduction'])->name('mrp.convert-production');
        Route::post('/mrp/{suggestion}/dismiss', [Mfg\MrpController::class, 'dismiss'])->name('mrp.dismiss');
        Route::get('/capacity', [Mfg\MrpController::class, 'capacity'])->name('capacity.index');
        Route::post('/capacity/schedule', [Mfg\MrpController::class, 'schedule'])->name('capacity.schedule');
        Route::get('/trace', [Mfg\TraceController::class, 'index'])->name('trace.index');

        Route::get('/quality/plans', [Mfg\QcPlanController::class, 'index'])->name('plans.index');
        Route::get('/quality/plans/create', [Mfg\QcPlanController::class, 'create'])->name('plans.create');
        Route::post('/quality/plans', [Mfg\QcPlanController::class, 'store'])->name('plans.store');
        Route::get('/quality/plans/{plan}/edit', [Mfg\QcPlanController::class, 'edit'])->name('plans.edit');
        Route::put('/quality/plans/{plan}', [Mfg\QcPlanController::class, 'update'])->name('plans.update');
        Route::delete('/quality/plans/{plan}', [Mfg\QcPlanController::class, 'destroy'])->name('plans.destroy');
        Route::get('/quality/inspections', [Mfg\QcInspectionController::class, 'index'])->name('inspections.index');
        Route::get('/quality/inspections/create', [Mfg\QcInspectionController::class, 'create'])->name('inspections.create');
        Route::post('/quality/inspections', [Mfg\QcInspectionController::class, 'store'])->name('inspections.store');
        Route::get('/quality/inspections/{inspection}', [Mfg\QcInspectionController::class, 'show'])->name('inspections.show');
        Route::post('/quality/inspections/{inspection}/complete', [Mfg\QcInspectionController::class, 'complete'])->name('inspections.complete');

        Route::get('/subcontracts', [Mfg\SubcontractController::class, 'index'])->name('subcontracts.index');
        Route::get('/subcontracts/create', [Mfg\SubcontractController::class, 'create'])->name('subcontracts.create');
        Route::post('/subcontracts', [Mfg\SubcontractController::class, 'store'])->name('subcontracts.store');
        Route::get('/subcontracts/{order}', [Mfg\SubcontractController::class, 'show'])->name('subcontracts.show');
        Route::post('/subcontracts/{order}/send', [Mfg\SubcontractController::class, 'send'])->name('subcontracts.send');
        Route::post('/subcontracts/{order}/receive', [Mfg\SubcontractController::class, 'receive'])->name('subcontracts.receive');
        Route::post('/subcontracts/{order}/cancel', [Mfg\SubcontractController::class, 'cancel'])->name('subcontracts.cancel');

        Route::get('/reports', [Mfg\ReportController::class, 'index'])->name('reports.index');
    });

    // E-invoicing (ZATCA phase 2)
    Route::prefix('zatca')->name('zatca.')->group(function () {
        Route::get('/', [ZatcaController::class, 'index'])->name('index');
        Route::put('/seller', [ZatcaController::class, 'updateSeller'])->name('seller');
        Route::put('/tax-defaults', [ZatcaController::class, 'updateTaxDefaults'])->name('tax-defaults');
        Route::post('/devices', [ZatcaController::class, 'storeDevice'])->name('devices.store');
        Route::post('/devices/{device}/onboard', [ZatcaController::class, 'onboard'])->name('devices.onboard');
        Route::post('/devices/{device}/renew', [ZatcaController::class, 'renew'])->name('devices.renew');
        Route::post('/devices/{device}/revoke', [ZatcaController::class, 'revoke'])->name('devices.revoke');
        Route::post('/documents/submit-pending', [ZatcaController::class, 'submitPending'])->name('documents.submit-pending');
        Route::post('/documents/{document}/resubmit', [ZatcaController::class, 'resubmit'])->name('documents.resubmit');
        Route::get('/documents/{document}/xml', [ZatcaController::class, 'xml'])->name('documents.xml');
    });
});

require __DIR__.'/auth.php';
