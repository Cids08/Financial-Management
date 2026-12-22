<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfileController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\AccountSecurityController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\TitleController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\CollectorController;
use App\Http\Controllers\Api\CashAccountController;
use App\Http\Controllers\Api\ChartOfAccountController;
use App\Http\Controllers\Api\FixedAssetController;
use App\Http\Controllers\Api\AccountsReceivableController;
use App\Http\Controllers\Api\AccountsPayableController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\ExpenseCategoryController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\GeneralLedgerController;
use App\Http\Controllers\Api\TaxObligationController;
use App\Http\Controllers\Api\InvoiceScanController;
use App\Http\Controllers\Api\AiRecommendationController;
use App\Http\Controllers\Api\AiAdvisorController;
use App\Http\Controllers\Api\FinancialForecastController;
use App\Http\Controllers\Api\ServiceAreaController;
use App\Http\Controllers\Api\CollectionController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\DisbursementController;
use App\Http\Controllers\Api\BudgetRequestController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\PermanentDeleteController;
use App\Http\Controllers\Api\GeocodeController;
use Illuminate\Support\Facades\Broadcast;


Broadcast::routes(['middleware' => ['auth:sanctum']]);



// Auth
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1', 'honeypot');
Route::post('/login/verify-two-factor', [AuthController::class, 'verifyTwoFactor'])->middleware('throttle:5,1', 'honeypot');
Route::post('/login/resend-two-factor', [AuthController::class, 'resendTwoFactor'])->middleware('throttle:5,1');

Route::middleware(['auth:sanctum', 'require.password.change'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    // Profile
    Route::prefix('profile')->group(function () {
        Route::get('/', [ProfileController::class, 'show']);
        Route::put('/', [ProfileController::class, 'update']);
        Route::post('/avatar', [ProfileController::class, 'updateAvatar']);
        Route::delete('/avatar', [ProfileController::class, 'removeAvatar']);
    });

    // Notifications
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
        Route::get('/vapid-key', [NotificationController::class, 'vapidKey']);
        Route::post('/subscribe', [NotificationController::class, 'subscribe']);
        Route::patch('/subscribe', [NotificationController::class, 'updateSubscriptionPrivacy']);
        Route::delete('/subscribe', [NotificationController::class, 'unsubscribe']);
        Route::patch('/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::patch('/{notification}/read', [NotificationController::class, 'markAsRead']);
        Route::delete('/{notification}', [NotificationController::class, 'destroy']);
    });

    // Current user's own permissions
    Route::get('/me/permissions', [PermissionController::class, 'mine']);

    // Re-authentication consent for sensitive actions (role assignment, etc.)
    Route::post('/auth/verify-password', [AuthController::class, 'verifyPassword'])->middleware('throttle:5,1');

    // Global hybrid search (SearchBar.jsx's "DATABASE RESULTS" half).
    // Deliberately NOT gated by a single 'permission:' middleware — it
    // spans many modules with different permission slugs, so
    // SearchController checks each one individually per entity, the same
    // way PermissionController::mine() above is open to every
    // authenticated user but only ever returns that user's own data.
    Route::get('/search', [SearchController::class, 'index']);

    // Address-autocomplete fallback: free OSM/Nominatim geocoding so ANY
    // typed street resolves, not just the curated PSGC/municipality index.
    // GeocodeController caches results for 30 days; the throttle keeps us
    // polite to the public Nominatim instance.
    Route::get('/geocode', [GeocodeController::class, 'index'])->middleware('throttle:60,1');

    // Settings
    Route::prefix('settings')->group(function () {
        Route::get('/', [SettingsController::class, 'show']);
        Route::put('/', [SettingsController::class, 'update'])->middleware('permission:settings.manage');
        Route::post('/logo', [SettingsController::class, 'updateLogo'])->middleware('permission:settings.manage');
        Route::delete('/logo', [SettingsController::class, 'removeLogo'])->middleware('permission:settings.manage');

        Route::get('/sessions', [AccountSecurityController::class, 'sessions']);
        Route::delete('/sessions/{tokenId}', [AccountSecurityController::class, 'revokeSession']);
        Route::delete('/sessions', [AccountSecurityController::class, 'revokeOtherSessions']);

        Route::get('/activity', [AccountSecurityController::class, 'activity']);
        Route::post('/2fa/initiate', [AccountSecurityController::class, 'initiateTwoFactor']);
        Route::post('/2fa/confirm', [AccountSecurityController::class, 'confirmTwoFactor'])->middleware('throttle:5,1', 'honeypot');

        Route::middleware('throttle:10,1')->group(function () {
            Route::put('/password', [AccountSecurityController::class, 'updatePassword']);
            Route::delete('/2fa', [AccountSecurityController::class, 'disableTwoFactor']);
            Route::get('/2fa', [AccountSecurityController::class, 'status']);
        });
    });

    // Users
    Route::prefix('users')->group(function () {
        Route::get('/', [UserController::class, 'index'])->middleware('permission:users.view');
        Route::post('/', [UserController::class, 'store'])->middleware('permission:users.manage');
        Route::put('/{user}', [UserController::class, 'update'])->middleware('permission:users.manage');
        Route::delete('/{user}', [UserController::class, 'archive'])->middleware('permission:users.manage');
        Route::patch('/{user}/restore', [UserController::class, 'restore'])->middleware('permission:users.manage')->withTrashed();
    });

    // Roles
    Route::prefix('roles')->group(function () {
        Route::get('/', [RoleController::class, 'index'])->middleware('permission:roles.view');
        Route::get('/{role}', [RoleController::class, 'show'])->middleware('permission:roles.view');
        Route::post('/', [RoleController::class, 'store'])->middleware('permission:roles.manage');
        Route::put('/{role}', [RoleController::class, 'update'])->middleware('permission:roles.manage');
        Route::delete('/{role}', [RoleController::class, 'destroy'])->middleware('permission:roles.manage');
        Route::put('/{role}/permissions', [RoleController::class, 'updatePermissions'])->middleware('permission:roles.manage');
    });

    // Permissions list (Roles.jsx checkboxes)
    Route::get('/permissions', [PermissionController::class, 'index'])->middleware('permission:roles.view');

    // Departments
    Route::prefix('departments')->group(function () {
        Route::get('/stats', [DepartmentController::class, 'stats'])->middleware('permission:departments.view');
        Route::get('/', [DepartmentController::class, 'index'])->middleware('permission:departments.view');
        Route::post('/', [DepartmentController::class, 'store'])->middleware('permission:departments.manage');
        Route::put('/{department}', [DepartmentController::class, 'update'])->middleware('permission:departments.manage');
        Route::delete('/{department}', [DepartmentController::class, 'archive'])->middleware('permission:departments.manage');
        Route::patch('/{department}/restore', [DepartmentController::class, 'restore'])->middleware('permission:departments.manage')->withTrashed();
    });

    // Titles / Positions (job titles assigned to users; also drive the
    // signatory positions printed on Disbursement Vouchers & BIR 2307).
    Route::prefix('titles')->group(function () {
        Route::get('/', [TitleController::class, 'index'])->middleware('permission:users.view');
        Route::post('/', [TitleController::class, 'store'])->middleware('permission:users.manage');
        Route::put('/{title}', [TitleController::class, 'update'])->middleware('permission:users.manage');
        Route::patch('/{title}/archive', [TitleController::class, 'archive'])->middleware('permission:users.manage');
        Route::patch('/{title}/restore', [TitleController::class, 'restore'])->middleware('permission:users.manage')->withTrashed();
    });

    // Customers
    Route::prefix('customers')->group(function () {
        Route::get('/stats', [CustomerController::class, 'stats'])->middleware('permission:customers.view');
        Route::get('/', [CustomerController::class, 'index'])->middleware('permission:customers.view');
        Route::post('/', [CustomerController::class, 'store'])->middleware('permission:customers.manage');
        Route::put('/{customer}', [CustomerController::class, 'update'])->middleware('permission:customers.manage');
        Route::patch('/{customer}/archive', [CustomerController::class, 'archive'])->middleware('permission:customers.manage');
        Route::patch('/{customer}/restore', [CustomerController::class, 'restore'])->middleware('permission:customers.manage');
    });

    // Suppliers
    Route::prefix('suppliers')->group(function () {
        Route::get('/stats', [SupplierController::class, 'stats'])->middleware('permission:suppliers.view');
        Route::get('/', [SupplierController::class, 'index'])->middleware('permission:suppliers.view');
        Route::post('/', [SupplierController::class, 'store'])->middleware('permission:suppliers.manage');
        Route::put('/{supplier}', [SupplierController::class, 'update'])->middleware('permission:suppliers.manage');
        Route::patch('/{supplier}/archive', [SupplierController::class, 'archive'])->middleware('permission:suppliers.manage');
        Route::patch('/{supplier}/restore', [SupplierController::class, 'restore'])->middleware('permission:suppliers.manage');
    });

    // Collectors (master data)
    Route::prefix('collectors')->group(function () {
        Route::get('/', [CollectorController::class, 'index'])->middleware('permission:collectors.view');
        // Registered before any {collector} route so 'stats' can never be
        // bound as a collector id.
        Route::get('/stats', [CollectorController::class, 'stats'])->middleware('permission:collectors.view');
        Route::post('/', [CollectorController::class, 'store'])->middleware('permission:collectors.manage');
        Route::put('/{collector}', [CollectorController::class, 'update'])->middleware('permission:collectors.manage');
        Route::delete('/{collector}', [CollectorController::class, 'archive'])->middleware('permission:collectors.manage');
        Route::patch('/{collector}/restore', [CollectorController::class, 'restore'])->middleware('permission:collectors.manage');
        Route::get('/available-users', [CollectorController::class, 'availableUsers'])->middleware('permission:collectors.view');
        Route::get('/{collector}/efficiency', [CollectorController::class, 'efficiency'])->middleware('permission:collectors.view');
    });

    // Cash accounts
    Route::prefix('cash-accounts')->group(function () {
        Route::get('/', [CashAccountController::class, 'index'])->middleware('permission:cash-accounts.view');
        // Static route registered before any {cashAccount} binding.
        Route::get('/stats', [CashAccountController::class, 'stats'])->middleware('permission:cash-accounts.view');
        Route::post('/', [CashAccountController::class, 'store'])->middleware('permission:cash-accounts.manage');
        Route::put('/{cashAccount}', [CashAccountController::class, 'update'])->middleware('permission:cash-accounts.manage');
        Route::delete('/{cashAccount}', [CashAccountController::class, 'archive'])->middleware('permission:cash-accounts.manage');
        Route::patch('/{cashAccount}/restore', [CashAccountController::class, 'restore'])->middleware('permission:cash-accounts.manage');
    });

    // Chart of Accounts
    Route::prefix('chart-of-accounts')->group(function () {
        Route::get('/', [ChartOfAccountController::class, 'index'])->middleware('permission:chart-of-accounts.view');
        Route::get('/for-select', [ChartOfAccountController::class, 'dropdown'])->middleware('permission:chart-of-accounts.view');
        Route::post('/', [ChartOfAccountController::class, 'store'])->middleware('permission:chart-of-accounts.manage');
        Route::put('/{chartOfAccount}', [ChartOfAccountController::class, 'update'])->middleware('permission:chart-of-accounts.manage');
        Route::patch('/{chartOfAccount}/toggle-active', [ChartOfAccountController::class, 'toggleActive'])->middleware('permission:chart-of-accounts.manage');
    });

    // Fixed assets
    Route::prefix('fixed-assets')->group(function () {
        Route::get('/depreciation-preview', [FixedAssetController::class, 'depreciationPreview'])->middleware('permission:fixed-assets.view');
        Route::post('/execute-depreciation-run', [FixedAssetController::class, 'executeDepreciationRun'])->middleware('permission:fixed-assets.manage');
        Route::get('/', [FixedAssetController::class, 'index'])->middleware('permission:fixed-assets.view');
        Route::post('/', [FixedAssetController::class, 'store'])->middleware('permission:fixed-assets.manage');
        Route::put('/{fixedAsset}', [FixedAssetController::class, 'update'])->middleware('permission:fixed-assets.manage');
        Route::delete('/{fixedAsset}', [FixedAssetController::class, 'archive'])->middleware('permission:fixed-assets.manage');
        Route::patch('/{fixedAsset}/restore', [FixedAssetController::class, 'restore'])->middleware('permission:fixed-assets.manage');
    });


    // Expense categories
    Route::prefix('expense-categories')->group(function () {
        Route::get('/', [ExpenseCategoryController::class, 'index'])->middleware('permission:expense-categories.view');
        Route::post('/', [ExpenseCategoryController::class, 'store'])->middleware('permission:expense-categories.manage');
        Route::put('/{expenseCategory}', [ExpenseCategoryController::class, 'update'])->middleware('permission:expense-categories.manage');
        Route::patch('/{expenseCategory}/archive', [ExpenseCategoryController::class, 'archive'])->middleware('permission:expense-categories.manage');
        Route::patch('/{expenseCategory}/restore', [ExpenseCategoryController::class, 'restore'])->middleware('permission:expense-categories.manage')->withTrashed();
    });

    // Accounts receivable
    Route::middleware('permission:ar.view')->get('accounts-receivable', [AccountsReceivableController::class, 'index']);
    Route::middleware('permission:ar.manage')->post('accounts-receivable', [AccountsReceivableController::class, 'store']);
    // Aging & SOA — static routes MUST come before /{accountsReceivable} wildcard
    Route::middleware('permission:ar.view')->get('accounts-receivable/aging-summary', [AccountsReceivableController::class, 'agingSummary']);
    Route::middleware('permission:ar.view')->get('accounts-receivable/customer-soa/{customerId}', [AccountsReceivableController::class, 'customerSoa']);
    Route::middleware('permission:ar.view')->get('accounts-receivable/soa-batch', [AccountsReceivableController::class, 'soaBatch']);
    Route::middleware('permission:ar.manage')->patch('accounts-receivable/{accountsReceivable}/collector', [AccountsReceivableController::class, 'assignCollector']);
    // Wildcard routes follow
    Route::middleware('permission:ar.manage')->put('accounts-receivable/{accountsReceivable}', [AccountsReceivableController::class, 'update']);
    Route::middleware('permission:ar.manage')->post('accounts-receivable/{accountsReceivable}/toggle-archive', [AccountsReceivableController::class, 'toggleArchive']);
    Route::middleware('permission:ar.view')->get('accounts-receivable/{accountsReceivable}/document', [AccountsReceivableController::class, 'documentHistory']);
    Route::middleware('permission:ar.manage')->post('accounts-receivable/{accountsReceivable}/document', [AccountsReceivableController::class, 'attachDocument']);
    Route::middleware('permission:ar.view')->get('accounts-receivable/{accountsReceivable}/document/{document}/view', [AccountsReceivableController::class, 'viewDocument']);

    // Accounts payable
    Route::prefix('accounts-payable')->group(function () {
        Route::get('/stats', [AccountsPayableController::class, 'stats'])->middleware('permission:ap.view');
        Route::get('/', [AccountsPayableController::class, 'index'])->middleware('permission:ap.view');
        Route::post('/', [AccountsPayableController::class, 'store'])->middleware('permission:ap.manage');
        // Payment Wizard & Direct Bill Payment — static routes must come before /{accountsPayable} wildcard
        Route::get('/budget-options', [AccountsPayableController::class, 'budgetOptions'])->middleware('permission:ap.manage');
        Route::get('/payment-proposals', [AccountsPayableController::class, 'getPaymentProposals'])->middleware('permission:ap.view');
        Route::post('/execute-payment-run', [AccountsPayableController::class, 'executePaymentRun'])->middleware('permission:ap.approve|disbursements.approve|disbursements.release');
        Route::put('/{accountsPayable}', [AccountsPayableController::class, 'update'])->middleware('permission:ap.manage');

        Route::patch('/{accountsPayable}/approve', [AccountsPayableController::class, 'approve'])->middleware('permission:ap.approve');
        Route::patch('/{accountsPayable}/reject', [AccountsPayableController::class, 'reject'])->middleware('permission:ap.approve');
        Route::patch('/{accountsPayable}/archive', [AccountsPayableController::class, 'archive'])->middleware('permission:ap.manage');
        Route::patch('/{accountsPayable}/restore', [AccountsPayableController::class, 'restore'])->middleware('permission:ap.manage')->withTrashed();

        // Supporting documents — upload history and inline view
        Route::get('/{accountsPayable}/document', [AccountsPayableController::class, 'documentHistory'])->middleware('permission:ap.view');
        Route::post('/{accountsPayable}/document', [AccountsPayableController::class, 'attachDocument'])->middleware('permission:ap.manage');
        Route::get('/{accountsPayable}/document/{document}/view', [AccountsPayableController::class, 'viewDocument'])->middleware('permission:ap.view');
    });

    // Expenses
    Route::prefix('expenses')->group(function () {
        Route::get('/posting-accounts', [ExpenseController::class, 'postingAccounts'])->middleware('permission:expenses.manage|expenses.approve');
        Route::get('/stats', [ExpenseController::class, 'stats'])->middleware('permission:expenses.view');
        Route::get('/', [ExpenseController::class, 'index'])->middleware('permission:expenses.view');
        Route::get('/approval-proposals', [ExpenseController::class, 'getApprovalProposals'])->middleware('permission:expenses.view');
        Route::post('/batch-approve', [ExpenseController::class, 'batchApprove'])->middleware('permission:expenses.approve');
        Route::get('/{expense}', [ExpenseController::class, 'show'])->middleware('permission:expenses.view');
        Route::post('/', [ExpenseController::class, 'store'])->middleware('permission:expenses.manage');
        Route::put('/{expense}', [ExpenseController::class, 'update'])->middleware('permission:expenses.manage');
        Route::patch('/{expense}/approve', [ExpenseController::class, 'approve'])->middleware('permission:expenses.approve');
        Route::patch('/{expense}/reject', [ExpenseController::class, 'reject'])->middleware('permission:expenses.approve');
        Route::patch('/{expense}/archive', [ExpenseController::class, 'archive'])->middleware('permission:expenses.manage');
        Route::patch('/{expense}/restore', [ExpenseController::class, 'restore'])->middleware('permission:expenses.manage')->withTrashed();
        Route::post('/{expense}/receipt', [ExpenseController::class, 'uploadReceipt'])->middleware('permission:expenses.manage');
        Route::get('/{expense}/receipt/view', [ExpenseController::class, 'viewReceipt'])->middleware('permission:expenses.view');
        Route::get('/{expense}/receipts', [ExpenseController::class, 'receiptHistory'])->middleware('permission:expenses.view');
        Route::get('/{expense}/receipts/{document}/view', [ExpenseController::class, 'viewReceiptVersion'])->middleware('permission:expenses.view');
    });

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('permission:dashboard.view');
    Route::get('/dashboard/charts', [DashboardController::class, 'charts'])->middleware('permission:dashboard.view');
    Route::post('/dashboard/export', [DashboardController::class, 'exportPdf'])->middleware(['permission:dashboard.view', 'throttle:10,1']);
    Route::post('/exports/csv', [\App\Http\Controllers\Api\ProtectedExportController::class, 'csv'])->middleware('throttle:10,1');
    Route::post('/exports/pdf', [\App\Http\Controllers\Api\ProtectedExportController::class, 'pdf'])->middleware('throttle:10,1');

    // Invoice OCR scan
    Route::post('invoices/scan', [InvoiceScanController::class, 'scan'])->middleware('throttle:10,1');

    // General ledger
    Route::middleware('permission:general-ledger.view')->prefix('general-ledger')->group(function () {
        Route::get('/lines', [GeneralLedgerController::class, 'lines']);
        Route::get('/ledger', [GeneralLedgerController::class, 'ledger']);
        Route::get('/trial-balance', [GeneralLedgerController::class, 'trialBalance']);
        Route::get('/entries/{journalEntry}', [GeneralLedgerController::class, 'entryDetail']);
    });
    Route::get('/general-ledger/chart-of-accounts', [GeneralLedgerController::class, 'accounts'])
        ->middleware('permission:general-ledger.view|ap.view|ap.manage');

    // Tax obligations
    Route::prefix('tax-obligations')->group(function () {
        Route::get('/', [TaxObligationController::class, 'index'])->middleware('permission:tax.view');
        Route::get('/stats', [TaxObligationController::class, 'stats'])->middleware('permission:tax.view');
        Route::get('/calculate-base', [TaxObligationController::class, 'calculateBase'])->middleware('permission:tax.view');
        Route::post('/generate-schedule', [TaxObligationController::class, 'generateSchedule'])->middleware('permission:tax.manage');
        Route::post('/batch-pay', [TaxObligationController::class, 'batchRecordPayment'])->middleware('permission:tax.manage');
        Route::post('/', [TaxObligationController::class, 'store'])->middleware('permission:tax.manage');
        Route::put('/{taxObligation}', [TaxObligationController::class, 'update'])->middleware('permission:tax.manage');
        Route::post('/{taxObligation}/pay', [TaxObligationController::class, 'recordPayment'])->middleware('permission:tax.manage');
        Route::delete('/{taxObligation}', [TaxObligationController::class, 'archive'])->middleware('permission:tax.manage');
        Route::patch('/{taxObligation}/restore', [TaxObligationController::class, 'restore'])->middleware('permission:tax.manage');

        // Supporting documents — same singular "document" shape as
        // AccountsPayable's document routes above (history + upload share
        // one path, distinguished by HTTP verb; view takes the document id).
        Route::get('/{taxObligation}/document', [TaxObligationController::class, 'documentHistory'])->middleware('permission:tax.view');
        Route::post('/{taxObligation}/document', [TaxObligationController::class, 'attachDocument'])->middleware('permission:tax.manage');
        Route::get('/{taxObligation}/document/{document}/view', [TaxObligationController::class, 'viewDocument'])->middleware('permission:tax.view');
    });

    // AI recommendations
    Route::middleware('permission:ai.view')->prefix('ai-recommendations')->group(function () {
        Route::get('/', [AiRecommendationController::class, 'index']);
        Route::patch('/{aiRecommendation}/archive', [AiRecommendationController::class, 'archive']);
        Route::patch('/{aiRecommendation}/restore', [AiRecommendationController::class, 'restore'])->withTrashed();
    });

    // AI advisor
    Route::middleware('permission:ai.view')->prefix('ai-advisor')->group(function () {
        Route::get('/conversations', [AiAdvisorController::class, 'index']);
        Route::post('/conversations', [AiAdvisorController::class, 'start']);
        Route::get('/conversations/{conversation}', [AiAdvisorController::class, 'show']);
        Route::post('/conversations/{conversation}/messages', [AiAdvisorController::class, 'chat'])->middleware('throttle:20,1');
        Route::patch('/conversations/{conversation}/archive', [AiAdvisorController::class, 'archive']);
        Route::patch('/conversations/{conversation}/restore', [AiAdvisorController::class, 'restore'])->withTrashed();
        Route::delete('/conversations/{conversation}', [AiAdvisorController::class, 'destroy']);
    });

    // Forecasting
    Route::prefix('forecasts')->group(function () {
        Route::get('/', [FinancialForecastController::class, 'index'])->middleware('permission:forecasting.view');
        Route::get('/{financialForecast}', [FinancialForecastController::class, 'show'])->middleware('permission:forecasting.view');
        Route::post('/', [FinancialForecastController::class, 'store'])->middleware('permission:forecasting.manage');
        Route::patch('/{financialForecast}/archive', [FinancialForecastController::class, 'archive'])->middleware('permission:forecasting.manage');
        Route::patch('/{financialForecast}/restore', [FinancialForecastController::class, 'restore'])->middleware('permission:forecasting.manage')->withTrashed();
    });

    // Service areas
    Route::prefix('service-areas')->group(function () {
        Route::get('/', [ServiceAreaController::class, 'index'])->middleware('permission:service-areas.view');
        Route::post('/', [ServiceAreaController::class, 'store'])->middleware('permission:service-areas.manage');
        Route::put('/{serviceArea}', [ServiceAreaController::class, 'update'])->middleware('permission:service-areas.manage');
    });

    // Collections
    Route::prefix('collections')->group(function () {
        Route::get('/', [CollectionController::class, 'index'])->middleware('permission:collections.view');
        Route::post('/', [CollectionController::class, 'store'])->middleware('permission:collections.manage');
        Route::get('/efficiency', [CollectionController::class, 'efficiency'])->middleware('permission:collections.view');
        // Dropdown data for the Add/Edit form — includes cash accounts for
        // the deposit target, which collectors need but cash-accounts.view
        // is not granted to. Static route, must come before /{collection}.
        Route::get('/lookups', [CollectionController::class, 'lookups'])->middleware('permission:collections.view');

        // Parameterised routes — model-bound, must come after static routes above
        Route::put('/{collection}', [CollectionController::class, 'update'])->middleware('permission:collections.manage');
        Route::patch('/{collection}/verify-receipt', [CollectionController::class, 'verifyReceipt'])->middleware('permission:collections.confirm');
        Route::patch('/{collection}/confirm', [CollectionController::class, 'confirm'])->middleware('permission:collections.confirm');
        Route::patch('/{collection}/cancel', [CollectionController::class, 'cancel'])->middleware('permission:collections.confirm');
        Route::patch('/{collection}/archive', [CollectionController::class, 'archive'])->middleware('permission:collections.manage');
        Route::patch('/{collection}/restore', [CollectionController::class, 'restore'])->middleware('permission:collections.manage')->withTrashed();

        // Proof of receipt — upload history and inline view
        Route::get('/{collection}/proof', [CollectionController::class, 'proofHistory'])->middleware('permission:collections.view');
        Route::post('/{collection}/proof', [CollectionController::class, 'attachProof'])->middleware('permission:collections.manage');
        Route::get('/{collection}/proof/{document}/view', [CollectionController::class, 'viewProof'])->middleware('permission:collections.view');
    });

    Route::prefix('deposit-batches')->group(function () {
        $controller = \App\Http\Controllers\Api\DepositBatchController::class;
        Route::get('/', [$controller,'index'])->middleware('permission:collections.view');
        Route::get('/candidates', [$controller,'candidates'])->middleware('permission:collections.manage');
        Route::post('/', [$controller,'store'])->middleware('permission:collections.manage');
        Route::patch('/{depositBatch}/confirm', [$controller,'confirm'])->middleware('permission:collections.confirm');
        Route::patch('/{depositBatch}/cancel', [$controller,'cancel'])->middleware('permission:collections.manage');
        Route::get('/{depositBatch}/documents', [$controller,'documents'])->middleware('permission:collections.view');
        Route::post('/{depositBatch}/documents', [$controller,'upload'])->middleware('permission:collections.manage');
        Route::get('/{depositBatch}/documents/{document}/view', [$controller,'view'])->middleware('permission:collections.view');
    });

    // Reports
    Route::middleware('permission:reports.view')->prefix('reports')->group(function () {
        Route::get('/income-statement', [ReportController::class, 'incomeStatement']);
        Route::get('/cash-flow', [ReportController::class, 'cashFlow']);
        Route::get('/ar-aging', [ReportController::class, 'arAging']);
        Route::get('/ap-aging', [ReportController::class, 'apAging']);
        Route::get('/budget-vs-actual', [ReportController::class, 'budgetVsActual']);
    });

    // Budgets
    Route::prefix('budget-requests')->group(function () {
        Route::get('/stats', [BudgetRequestController::class, 'stats'])->middleware('permission:budgets.view');
        Route::get('/', [BudgetRequestController::class, 'index'])->middleware('permission:budgets.view');
        Route::post('/sync', [BudgetRequestController::class, 'sync'])->middleware('permission:budgets.manage');
        Route::post('/', [BudgetRequestController::class, 'store'])->middleware('permission:budgets.manage');
        Route::get('/{budgetRequest}', [BudgetRequestController::class, 'show'])->middleware('permission:budgets.view');
        Route::put('/{budgetRequest}', [BudgetRequestController::class, 'update'])->middleware('permission:budgets.manage');
        Route::post('/{budgetRequest}/plan', [BudgetRequestController::class, 'uploadPlan'])->middleware('permission:budgets.manage');
        Route::get('/{budgetRequest}/plan', [BudgetRequestController::class, 'downloadPlan'])->middleware('permission:budgets.view');
        Route::get('/{budgetRequest}/plan/view', [BudgetRequestController::class, 'viewPlan'])->middleware('permission:budgets.view');
        Route::get('/{budgetRequest}/plans', [BudgetRequestController::class, 'planHistory'])->middleware('permission:budgets.view');
        Route::get('/{budgetRequest}/plans/{document}', [BudgetRequestController::class, 'downloadPlanVersion'])->middleware('permission:budgets.view');
        Route::get('/{budgetRequest}/plans/{document}/view', [BudgetRequestController::class, 'viewPlanVersion'])->middleware('permission:budgets.view');
        Route::patch('/{budgetRequest}/under-review', [BudgetRequestController::class, 'markUnderReview'])->middleware('permission:budgets.approve');
        Route::patch('/{budgetRequest}/review', [BudgetRequestController::class, 'review'])->middleware('permission:budgets.approve');
        Route::patch('/{budgetRequest}/approve', [BudgetRequestController::class, 'approve'])->middleware('permission:budgets.approve');
        Route::patch('/{budgetRequest}/archive', [BudgetRequestController::class, 'archive'])->middleware('permission:budgets.manage');
        Route::patch('/{budgetRequest}/restore', [BudgetRequestController::class, 'restore'])->middleware('permission:budgets.manage')->withTrashed();
    });

    Route::prefix('budgets')->group(function () {
        Route::get('/allocation-accounts', [BudgetController::class, 'allocationAccounts'])->middleware('permission:budgets.manage');
        Route::put('/{budget}/account-allocations', [BudgetController::class, 'saveAllocations'])->middleware('permission:budgets.manage');
        Route::get('/{budget}/gl-utilization', [BudgetController::class, 'glUtilization'])->middleware('permission:budgets.view');
        Route::get('/stats', [BudgetController::class, 'stats'])->middleware('permission:budgets.view');
        Route::get('/', [BudgetController::class, 'index'])->middleware('permission:budgets.view');
        Route::get('/{budget}', [BudgetController::class, 'show'])->middleware('permission:budgets.view');
        Route::get('/{budget}/utilization', [BudgetController::class, 'utilization'])->middleware('permission:budgets.view');
        Route::post('/', [BudgetController::class, 'store'])->middleware('permission:budgets.manage');
        Route::put('/{budget}', [BudgetController::class, 'update'])->middleware('permission:budgets.manage');
        Route::post('/{budget}/plan', [BudgetController::class, 'uploadPlan'])->middleware('permission:budgets.manage');
        Route::get('/{budget}/plan', [BudgetController::class, 'downloadPlan'])->middleware('permission:budgets.view');
        Route::get('/{budget}/plans', [BudgetController::class, 'planHistory'])->middleware('permission:budgets.view');
        Route::get('/{budget}/plans/{document}', [BudgetController::class, 'downloadPlanVersion'])->middleware('permission:budgets.view');
        Route::patch('/{budget}/approve', [BudgetController::class, 'approve'])->middleware('permission:budgets.approve');
        Route::patch('/{budget}/reject', [BudgetController::class, 'reject'])->middleware('permission:budgets.approve');
        Route::patch('/{budget}/archive', [BudgetController::class, 'archive'])->middleware('permission:budgets.manage');
        Route::patch('/{budget}/restore', [BudgetController::class, 'restore'])->middleware('permission:budgets.manage')->withTrashed();
        Route::get('/{budget}/plan/view', [BudgetController::class, 'viewPlan'])->middleware('permission:budgets.view');
        Route::get('/{budget}/plans/{document}/view', [BudgetController::class, 'viewPlanVersion'])->middleware('permission:budgets.view');
    });

    // Disbursements
    Route::prefix('disbursements')->group(function () {
        Route::get('/stats', [DisbursementController::class, 'stats'])->middleware('permission:disbursements.view');
        Route::get('/next-voucher-number', [DisbursementController::class, 'nextVoucherNumber'])->middleware('permission:disbursements.manage');
        Route::get('/', [DisbursementController::class, 'index'])->middleware('permission:disbursements.view');
        Route::post('/payroll', [DisbursementController::class, 'storePayroll'])->middleware('permission:disbursements.manage');
        Route::get('/{disbursement}', [DisbursementController::class, 'show'])->middleware('permission:disbursements.view');
        Route::post('/', [DisbursementController::class, 'store'])->middleware('permission:disbursements.manage');
        Route::put('/{disbursement}', [DisbursementController::class, 'update'])->middleware('permission:disbursements.manage');
        Route::post('/{disbursement}/proof', [DisbursementController::class, 'uploadProof'])->middleware('permission:disbursements.manage');
        Route::get('/{disbursement}/proof', [DisbursementController::class, 'proofHistory'])->middleware('permission:disbursements.view');
        Route::get('/{disbursement}/proof/{document}/view', [DisbursementController::class, 'viewProof'])->middleware('permission:disbursements.view');
        // Printable Voucher & BIR 2307
        Route::get('/{disbursement}/printable-voucher', [DisbursementController::class, 'printableVoucher'])->middleware('permission:disbursements.view');
        Route::get('/{disbursement}/bir-2307', [DisbursementController::class, 'bir2307Data'])->middleware('permission:disbursements.view');
        Route::patch('/{disbursement}/approve', [DisbursementController::class, 'approve'])->middleware('permission:disbursements.approve');
        Route::patch('/{disbursement}/reject', [DisbursementController::class, 'reject'])->middleware('permission:disbursements.approve');
        Route::patch('/{disbursement}/release', [DisbursementController::class, 'release'])->middleware('permission:disbursements.approve|disbursements.release');
        Route::patch('/{disbursement}/archive', [DisbursementController::class, 'archive'])->middleware('permission:disbursements.approve|disbursements.release');
        Route::patch('/{disbursement}/restore', [DisbursementController::class, 'restore'])->middleware('permission:disbursements.approve|disbursements.release')->withTrashed();
    });


    // Audit logs
    Route::middleware('permission:audit-logs.view')->prefix('audit-logs')->group(function () {
        Route::get('/', [AuditLogController::class, 'index']);
        Route::get('/modules', [AuditLogController::class, 'modules']);
        Route::get('/export', [AuditLogController::class, 'export']);
    });

    // Permanent deletion of ARCHIVED records — Admin/Super Admin only (also
    // enforced inside PermanentDeleteController). One shared handler for
    // every entity; {slug} is a REAL route parameter (whitelisted below) so
    // the controller's destroy(Request, string $slug, string $id) resolves
    // both by name — no per-entity literal loops or ->defaults() tricks.
    // Permission gates vary per entity, so enforce the per-entity manage
    // permission inside the controller rather than per-route middleware.
    Route::delete('/{slug}/{id}/permanent', [PermanentDeleteController::class, 'destroy'])
        ->whereIn('slug', array_keys(PermanentDeleteController::ENTITIES));

    // Future modules go here.
});