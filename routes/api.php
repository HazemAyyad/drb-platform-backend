<?php

use App\Http\Controllers\API\AccountingController;
use App\Http\Controllers\API\AssetLogs;
use App\Http\Controllers\API\CategoryController;
use App\Http\Controllers\API\CheckNotificationRulesController;
use App\Http\Controllers\API\Assets;
use App\Http\Controllers\API\AttendanceController;
use App\Http\Controllers\API\AdminNotificationCenterController;
use App\Http\Controllers\API\AdminNotificationSettingsController;
use App\Http\Controllers\API\AdminPasswordResetCodeController;
use App\Http\Controllers\API\AdminUiPreferencesController;
use App\Http\Controllers\API\AppSettingsController;

use App\Http\Controllers\API\AppDevelopmentTaskController;
use App\Http\Controllers\API\AppUpdateController;
use App\Http\Controllers\API\AppVersionController;
use App\Http\Controllers\API\AdminAttendanceSettingsController;
use App\Http\Controllers\API\AdminEmployeeAttendanceController;
use App\Http\Controllers\API\EmployeeAttendanceOvertimeController;
use App\Http\Controllers\API\AdminAttendanceDevicesController;
use App\Http\Controllers\API\AdminFingerprintDevicesController;
use App\Http\Controllers\API\AdminFingerprintUsersController;
use App\Http\Controllers\API\FingerprintPushController;
use App\Http\Controllers\API\Authentication;
use App\Http\Controllers\API\BanksController;
use App\Http\Controllers\API\Bills;
use App\Http\Controllers\API\Boxes;
use App\Http\Controllers\API\BoxLogs;
use App\Http\Controllers\API\Customers;
use App\Http\Controllers\API\DatabaseBackupController;
use App\Http\Controllers\API\Debts;
use App\Http\Controllers\API\DebtLedger;
use App\Http\Controllers\API\Deposits;
use App\Http\Controllers\API\Destructions;
use App\Http\Controllers\API\Draws;
use App\Http\Controllers\API\EmployeeAttendanceReportController;
use App\Http\Controllers\API\EmployeeDetails;
use App\Http\Controllers\API\EmployeePermissionDelegationController;
use App\Http\Controllers\API\EmployeeOrders;
use App\Http\Controllers\API\EmployeeActivityLogController;
use App\Http\Controllers\API\EmployeePointCategoryController;
use App\Http\Controllers\API\EmployeePointRuleController;
use App\Http\Controllers\API\EmployeePointsController;
use App\Http\Controllers\API\EmployeeRewardRuleController;
use App\Http\Controllers\API\EmployeeRemindersController;
use App\Http\Controllers\API\EmployeeSuggestionsController;
use App\Http\Controllers\API\SupportConversationController;
use App\Http\Controllers\API\SupportAttachmentController;
use App\Http\Controllers\API\Employees\EmployeeData;
use App\Http\Controllers\API\Employees\EmployeePerformanceController;
use App\Http\Controllers\API\Employees\EmployeeOwnTasks;
use App\Http\Controllers\API\Employees\OrdersAPI;
use App\Http\Controllers\API\EmployeeTasks;
use App\Http\Controllers\API\EmployeeTaskOperationsController;
use App\Http\Controllers\API\ExpensesAPI;
use App\Http\Controllers\API\SalaryPayrollController;
use App\Http\Controllers\API\EmployeeSignatureController;
use App\Http\Controllers\API\FileBoxes;
use App\Http\Controllers\API\Files;
use App\Http\Controllers\API\FollowupAPI;
use App\Http\Controllers\API\Goals;
use App\Http\Controllers\API\IncomingChecks;
use App\Http\Controllers\API\InstantSales;
use App\Http\Controllers\API\PersonProfileController;
use App\Http\Controllers\API\PersonProductSettingsController;
use App\Http\Controllers\API\SuspendedInstantSaleController;
use App\Http\Controllers\API\SalesOrdersController;
use App\Http\Controllers\API\SalesReturnsController;
use App\Http\Controllers\API\PartnerAddressesController;
use App\Http\Controllers\API\ShiplyController;
use App\Http\Controllers\API\ShiplyWebhookController;
use App\Http\Controllers\API\CitiesController;
use App\Http\Controllers\API\SalesDailySessionController;
use App\Http\Controllers\API\SalesSettingsController;
use App\Http\Controllers\API\DeliveryCompanyAccountsController;
use App\Http\Controllers\API\DeliveryCompaniesController;
use App\Http\Controllers\API\OldInstanBuyingsAPI;
use App\Http\Controllers\API\Invoices;
use App\Http\Controllers\API\LegacyStoreImageController;
use App\Http\Controllers\API\OnlineStore\ContentMediaController as OnlineStoreContentMediaController;
use App\Http\Controllers\API\OnlineStore\ListingController as OnlineStoreListingController;
use App\Http\Controllers\API\OnlineStore\ListingMediaController as OnlineStoreListingMediaController;
use App\Http\Controllers\API\OnlineStore\StorefrontContentController as OnlineStoreContentController;
use App\Http\Controllers\API\OnlineStore\AccountLinkController as OnlineStoreAccountLinkController;
use App\Http\Controllers\API\OnlineStore\PromotionController as OnlineStorePromotionController;
use App\Http\Controllers\API\OnlineStore\CouponController as OnlineStoreCouponController;
use App\Http\Controllers\API\OnlineStore\CreditPolicyController as OnlineStoreCreditPolicyController;
use App\Http\Controllers\API\OnlineStore\StoreGovernanceController as OnlineStoreGovernanceController;
use App\Http\Controllers\API\OnlineStore\ReviewController as OnlineStoreReviewController;
use App\Http\Controllers\API\OnlineStore\NotificationController as OnlineStoreNotificationController;
use App\Http\Controllers\API\OnlineStore\PopupCampaignController as OnlineStorePopupCampaignController;
use App\Http\Controllers\API\OnlineStore\StoreNotificationBroadcastController as OnlineStoreNotificationBroadcastController;
use App\Http\Controllers\API\Logs;
use App\Http\Controllers\API\MaintenanceAPI;
use App\Http\Controllers\API\MaintenanceServiceController;
use App\Http\Controllers\API\Notifications;
use App\Http\Controllers\API\NotesController;
use App\Http\Controllers\API\OfferPackageController;
use App\Http\Controllers\API\Orders;
use App\Http\Controllers\API\OutgoingChecks;
use App\Http\Controllers\API\Papers;
use App\Http\Controllers\API\Partners;
use App\Http\Controllers\API\Partnerships;
use App\Http\Controllers\API\PaymentAndRecieve;
use App\Http\Controllers\API\Pictures;
use App\Http\Controllers\API\ProductDevelopmentApi;
use App\Http\Controllers\API\Products;
use App\Http\Controllers\API\ProductAssemblyController;
use App\Http\Controllers\API\ProductTagController;
use App\Http\Controllers\API\StoreSectionController;
use App\Http\Controllers\API\Profile;
use App\Http\Controllers\API\ProfitSales;
use App\Http\Controllers\API\Projects;
use App\Http\Controllers\API\SpecialTasks;
use App\Http\Controllers\API\TaskConversionController;
use App\Models\EmployeeOrder;
use App\Http\Controllers\API\ProjectExpensesAPI;
use App\Http\Controllers\API\Reports;
use App\Http\Controllers\API\ReturnsAPI;
use App\Http\Controllers\API\ProductStockController;
use App\Http\Controllers\API\Stocks;
use App\Http\Controllers\API\Treasuries;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\API\WhatsAppController;
use App\Http\Controllers\API\WhatsAppTemplateController;
use App\Http\Controllers\API\WhatsAppSettingsController;
use App\Http\Controllers\API\WhatsAppWebhookController;
use App\Http\Controllers\API\MetaCatalogController;
use App\Http\Controllers\API\MetaMessagingWebhookController;
use App\Http\Controllers\API\SocialCenterController;
use App\Http\Controllers\API\SmartHomeController;
use App\Http\Controllers\API\SmartSceneController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

// public routes

Route::match(['post', 'delete'], '/platform-devices', [\App\Http\Controllers\API\PlatformPushController::class, 'handle'])->middleware('auth:sanctum');
Route::get('/platform-media/{store}/{token}/{path}', [\App\Http\Controllers\Platform\EmployeePrivateMediaController::class, 'show'])
    ->whereUuid(['store', 'token'])->where('path', '.+');
Route::get('/platform-realtime', [\App\Http\Controllers\API\PlatformRealtimeController::class, 'handle'])->middleware('auth:sanctum');
Route::post('/platform-realtime/auth', [\App\Http\Controllers\API\PlatformRealtimeController::class, 'handle'])->middleware('auth:sanctum');
Route::match(['get', 'post'], '/platform-employee-support/conversations', [\App\Http\Controllers\API\PlatformEmployeeSupportController::class, 'handle'])->middleware('auth:sanctum');
Route::get('/platform-employee-support/conversations/unread-count', [\App\Http\Controllers\API\PlatformEmployeeSupportController::class, 'handle'])->defaults('conversation', 'unread-count')->middleware('auth:sanctum');
Route::get('/platform-employee-support/conversations/{conversation}', [\App\Http\Controllers\API\PlatformEmployeeSupportController::class, 'handle'])->whereNumber('conversation')->middleware('auth:sanctum');
Route::post('/platform-employee-support/conversations/{conversation}/{action}', [\App\Http\Controllers\API\PlatformEmployeeSupportController::class, 'handle'])->whereNumber('conversation')->whereIn('action', ['messages', 'read', 'typing', 'presence'])->middleware('auth:sanctum');
Route::post('/platform-employee-support/conversations/{conversation}/messages/{message}/reaction', [\App\Http\Controllers\API\PlatformEmployeeSupportController::class, 'reaction'])->whereNumber(['conversation', 'message'])->middleware('auth:sanctum');
Route::put('/platform-employee-support/conversations/{conversation}/{action}', [\App\Http\Controllers\API\PlatformEmployeeSupportController::class, 'handle'])->whereNumber('conversation')->where('action', 'status')->middleware('auth:sanctum');
Route::get('/platform-support/conversations', [\App\Http\Controllers\API\PlatformSupportController::class, 'handle'])->middleware('auth:sanctum');
Route::get('/platform-support/conversations/{conversation}', [\App\Http\Controllers\API\PlatformSupportController::class, 'handle'])->whereNumber('conversation')->middleware('auth:sanctum');
Route::post('/platform-support/conversations/{conversation}/{action}', [\App\Http\Controllers\API\PlatformSupportController::class, 'handle'])->whereNumber('conversation')->whereIn('action', ['messages', 'read', 'typing', 'presence'])->middleware('auth:sanctum');
Route::post('/platform-support/conversations/{conversation}/messages/{message}/reaction', [\App\Http\Controllers\API\PlatformSupportController::class, 'reaction'])->whereNumber(['conversation','message'])->middleware('auth:sanctum');
Route::put('/platform-support/conversations/{conversation}/{action}', [\App\Http\Controllers\API\PlatformSupportController::class, 'handle'])->whereNumber('conversation')->where('action', 'status')->middleware('auth:sanctum');

Route::get('/online-store/sales-policy', [\App\Http\Controllers\API\OnlineStore\SalesPolicyController::class, 'show'])->middleware('auth:sanctum');
Route::put('/online-store/sales-policy', [\App\Http\Controllers\API\OnlineStore\SalesPolicyController::class, 'update'])->middleware('auth:sanctum');

    Route::get('/whatsapp/webhook', [WhatsAppWebhookController::class, 'verify']);
    Route::post('/whatsapp/webhook', [WhatsAppWebhookController::class, 'handle']);
    Route::get('/meta/messaging/webhook', [MetaMessagingWebhookController::class, 'verify']);
    Route::post('/meta/messaging/webhook', [MetaMessagingWebhookController::class, 'handle']);

    /** صور المتجر القديم (.NET) — بروكسي لـ Flutter Web (CORS) */
    Route::get('/legacy-store-image', [LegacyStoreImageController::class, 'show']);
    Route::get('/app/update-check', [AppUpdateController::class, 'check']);
    Route::get('/support/attachments/{attachment}', [SupportAttachmentController::class, 'show'])
        ->middleware('signed')
        ->whereNumber('attachment')
        ->name('support.attachments.download');

    // Fingerprint ADMS / Push receiver (public)
    Route::match(['GET', 'POST'], '/fingerprint/push/attendance', [FingerprintPushController::class, 'attendance']);
    Route::match(['GET', 'POST'], '/iclock/cdata', [FingerprintPushController::class, 'iclockCdata']);
    Route::match(['GET', 'POST'], '/iclock/getrequest', [FingerprintPushController::class, 'iclockGetRequest']);
    Route::match(['GET', 'POST'], '/iclock/devicecmd', [FingerprintPushController::class, 'iclockDevicecmd']);

    Route::post('/webhooks/shiply', [ShiplyWebhookController::class, 'handle']);

    //auth


    Route::post('/login' , [Authentication::class,'login']);
    Route::post('/forgot-password', [Authentication::class, 'sendResetLinkEmail']);
    Route::post('/reset-password', [Authentication::class, 'reset']);







Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

Route::middleware('auth:sanctum')->get('/payroll/verify/{hash}', [SalaryPayrollController::class, 'verify'])
    ->where('hash', '[A-Fa-f0-9]{64}');


// private auth routes
Route::group(['middleware'=>['auth:sanctum','refresh.token.expiry']] , function() {

    Route::post('/logout' , [Authentication::class,'logout']);
    Route::post('/change/password' , [Authentication::class,'changePassword']);
    Route::post('/update/profile' , [Profile::class,'updatePersonalInformation']);
    Route::post('/me' , [Authentication::class,'me']);
    Route::get('/admin/ui-preferences' , [AdminUiPreferencesController::class,'show']);
    Route::put('/admin/ui-preferences' , [AdminUiPreferencesController::class,'update']);
    Route::post('/update/fcm-token' , [Authentication::class,'updateFcmToken']);
    Route::post('/app/version-seen', [AppVersionController::class, 'seen']);

    Route::get('/notes/users', [NotesController::class, 'users']);
    Route::get('/notes', [NotesController::class, 'index']);
    Route::post('/notes', [NotesController::class, 'store']);
    Route::get('/notes/{id}', [NotesController::class, 'show'])->whereNumber('id');
    Route::put('/notes/{id}', [NotesController::class, 'update'])->whereNumber('id');
    Route::delete('/notes/{id}', [NotesController::class, 'destroy'])->whereNumber('id');
    Route::post('/notes/{id}/sharing', [NotesController::class, 'syncSharing'])->whereNumber('id');
    Route::post('/notes/{id}/attachments', [NotesController::class, 'storeAttachment'])->whereNumber('id');
    Route::delete('/notes/{id}/attachments/{attachmentId}', [NotesController::class, 'destroyAttachment'])
        ->whereNumber('id')
        ->whereNumber('attachmentId');

    Route::prefix('smart-home')->middleware('check.permission:Smart Home')->group(function () {
        Route::get('/bootstrap', [SmartHomeController::class, 'bootstrap']);
        Route::get('/tuya-user', [SmartHomeController::class, 'tuyaUser']);
        Route::put('/tuya-user', [SmartHomeController::class, 'updateTuyaUser'])->middleware('admin');

        Route::get('/owners', [SmartHomeController::class, 'owners']);
        Route::get('/homes', [SmartHomeController::class, 'homes']);
        Route::post('/homes', [SmartHomeController::class, 'storeHome'])->middleware('admin');
        Route::get('/homes/{id}', [SmartHomeController::class, 'showHome'])->whereNumber('id');
        Route::put('/homes/{id}', [SmartHomeController::class, 'updateHome'])->whereNumber('id')->middleware('admin');
        Route::delete('/homes/{id}', [SmartHomeController::class, 'destroyHome'])->whereNumber('id')->middleware('admin');

        Route::get('/homes/{id}/rooms', [SmartHomeController::class, 'rooms'])->whereNumber('id');
        Route::post('/homes/{id}/rooms', [SmartHomeController::class, 'storeRoom'])->whereNumber('id')->middleware('admin');
        Route::put('/rooms/{id}', [SmartHomeController::class, 'updateRoom'])->whereNumber('id')->middleware('admin');
        Route::delete('/rooms/{id}', [SmartHomeController::class, 'destroyRoom'])->whereNumber('id')->middleware('admin');

        Route::get('/devices', [SmartHomeController::class, 'devices']);
        Route::get('/devices/{id}', [SmartHomeController::class, 'showDevice'])->whereNumber('id');
        Route::post('/devices/sync', [SmartHomeController::class, 'syncDevices'])->middleware('admin');
        Route::post('/devices/register', [SmartHomeController::class, 'registerDevice'])->middleware('admin');
        Route::put('/devices/reorder', [SmartHomeController::class, 'reorderDevices'])->middleware('admin');
        Route::patch('/devices/{id}', [SmartHomeController::class, 'updateDevice'])->whereNumber('id')->middleware('admin');
        Route::patch('/devices/{id}/location', [SmartHomeController::class, 'moveDevice'])->whereNumber('id')->middleware('admin');
        Route::delete('/devices/{id}', [SmartHomeController::class, 'destroyDevice'])->whereNumber('id')->middleware('admin');
        Route::get('/devices/{id}/functions', [SmartHomeController::class, 'deviceFunctions'])->whereNumber('id');
        Route::patch('/devices/{deviceId}/functions/{functionId}', [SmartHomeController::class, 'updateDeviceFunction'])->whereNumber('deviceId')->whereNumber('functionId')->middleware('admin');
        Route::get('/devices/{id}/schedules', [SmartHomeController::class, 'deviceSchedules'])->whereNumber('id');
        Route::post('/devices/{id}/schedules', [SmartHomeController::class, 'storeDeviceSchedule'])->whereNumber('id');
        Route::put('/devices/{deviceId}/schedules/{scheduleId}', [SmartHomeController::class, 'updateDeviceSchedule'])->whereNumber('deviceId')->whereNumber('scheduleId');
        Route::delete('/devices/{deviceId}/schedules/{scheduleId}', [SmartHomeController::class, 'destroyDeviceSchedule'])->whereNumber('deviceId')->whereNumber('scheduleId');
        Route::post('/devices/{id}/status', [SmartHomeController::class, 'updateDeviceStatus'])->whereNumber('id');
        Route::post('/devices/{id}/activity-log', [SmartHomeController::class, 'storeActivityLog'])->whereNumber('id');
        Route::post('/devices/{id}/control-log', [SmartHomeController::class, 'storeControlLog'])->whereNumber('id');
        Route::get('/devices/{id}/activity', [SmartHomeController::class, 'deviceActivity'])->whereNumber('id');
        Route::get('/devices/{id}/permissions', [SmartHomeController::class, 'devicePermissions'])->whereNumber('id')->middleware('admin');
        Route::put('/devices/{id}/permissions', [SmartHomeController::class, 'syncDevicePermissions'])->whereNumber('id')->middleware('admin');
        Route::get('/employees/{employeeId}/devices', [SmartHomeController::class, 'employeeDevices'])->whereNumber('employeeId')->middleware('admin');
        Route::put('/employees/{employeeId}/devices', [SmartHomeController::class, 'syncEmployeeDevices'])->whereNumber('employeeId')->middleware('admin');
        Route::get('/event-logs', [SmartHomeController::class, 'eventLogs']);
        Route::post('/event-logs', [SmartHomeController::class, 'storeEventLog']);

        Route::get('/scenes', [SmartSceneController::class, 'index'])->middleware('admin');
        Route::post('/scenes', [SmartSceneController::class, 'store'])->middleware('admin');
        Route::get('/scenes/{id}', [SmartSceneController::class, 'show'])->whereNumber('id')->middleware('admin');
        Route::put('/scenes/{id}', [SmartSceneController::class, 'update'])->whereNumber('id')->middleware('admin');
        Route::delete('/scenes/{id}', [SmartSceneController::class, 'destroy'])->whereNumber('id')->middleware('admin');
        Route::post('/scenes/{id}/executions', [SmartSceneController::class, 'recordExecution'])->whereNumber('id')->middleware('admin');
    });

    // only for customers
    // orders
    Route::post('/add/order' , [Orders::class,'addOrder']);
    Route::get('/my/pending/orders' , [Orders::class,'pendingOrders']);
    Route::get('/my/completed/orders' , [Orders::class,'completedOrders']);
    Route::get('/my/canceled/orders' , [Orders::class,'canceledOrders']);
    Route::post('/cancel/my/order' , [Orders::class,'cancelOrder']);

    //only for customers
    // instant buyings
    Route::post('/add/instant/buying' , [OldInstanBuyingsAPI::class,'addInstantBuying']);
    Route::get('/all/instant/buyings' , [OldInstanBuyingsAPI::class,'allInstantBuyings']);







});

Route::group(['middleware'=>['auth:sanctum','check.permission:Special Tasks','refresh.token.expiry']] , function() {

      // special tasks
    Route::post('/create/special/task' , [SpecialTasks::class,'createSpecialTask']);
    Route::get('/completed/special/tasks' , [SpecialTasks::class,'completedSpecialTasks']);
    Route::get('/ongoing/special/tasks' , [SpecialTasks::class,'ongoingSpecialTasks']);
    Route::get('/canceled/special/tasks' , [SpecialTasks::class,'canceledSpecialTasks']);
    Route::post('/cancel/special/task' , [SpecialTasks::class,'cancelSpecialTask']);
    Route::post('/restore/special/task' , [SpecialTasks::class,'restoreSpecialTask']);
    Route::post('/show/special/task' , [SpecialTasks::class,'showSpecialTaskDetails']);
    Route::post('/cancel/special/task/with/repitition' , [SpecialTasks::class,'cancelSpecialTaskWithRepition']);
    Route::get('/no-date/special/tasks' , [SpecialTasks::class,'noDateTasks']);
    Route::post('/change/special/task/to/completed' , [SpecialTasks::class,'changeSpecialTaskToCompleted']);
    Route::post('/change/sub/special/task/to/completed' ,
     [SpecialTasks::class,'changeSubTaskToCompleted'])
    ;
    Route::post('/change/sub/special/task/to/pending' , [SpecialTasks::class,'changeSubTaskToPending']);
    Route::post('/cancel/sub/special/task' , [SpecialTasks::class,'cancelSubTask']);
    Route::post('/transfer/special/task' , [SpecialTasks::class,'transerTask']);
    Route::post('/update/special/task' , [SpecialTasks::class,'updateTask']);
    Route::post('/convert/special/task/to/employee' , [TaskConversionController::class,'specialToEmployee']);

});

Route::group(['middleware'=>['auth:sanctum','refresh.token.expiry']] , function() {
    // employees
    Route::post('/create/employee' , [EmployeeDetails::class,'addEmployee'])
        ->middleware('check.permission:Employees Create');
    Route::get('/working/times' , [EmployeeDetails::class,'workingTimes'])
        ->middleware('check.permission:Employees Attendance View');
    Route::get('/financial/dues' , [EmployeeDetails::class,'financialDues'])
        ->middleware('check.permission:Employees Financial View');
    Route::post('/edit/employee' , [EmployeeDetails::class,'editEmployee'])
        ->middleware('check.permission:Employees Edit Basic');
    Route::post('/employee/change-password' , [EmployeeDetails::class,'changeEmployeePassword'])
        ->middleware('check.permission:Employees Password Manage');
    Route::post('/delete/employee' , [EmployeeDetails::class,'deleteEmployee'])
        ->middleware('check.permission:Employees Delete');
    Route::post('/suspend/employee' , [EmployeeDetails::class,'suspendEmployee'])
        ->middleware('check.permission:Employees Delete');
    Route::post('/restore/suspended/employee' , [EmployeeDetails::class,'restoreSuspendedEmployee'])
        ->middleware('check.permission:Employees Delete');
    Route::get('/all/permissions' , [EmployeeDetails::class,'allPermissions']);
    Route::post('/employee/permissions' , [EmployeeDetails::class,'getEmployeePermissions'])
        ->middleware('check.permission:Employees View,Employees Edit Basic,Employees Delete,Employees Permissions View,Employees Permissions Manage');
    Route::post('/permissions/grant-policy' , [EmployeeDetails::class,'updatePermissionGrantPolicy'])
        ->middleware('admin');
    Route::get('/employees/{employee}/permission-context', [EmployeePermissionDelegationController::class, 'context'])
        ->whereNumber('employee');
    Route::patch('/employees/{employee}/permissions', [EmployeePermissionDelegationController::class, 'sync'])
        ->whereNumber('employee');
    Route::patch('/admin/employees/{employee}/permission-delegation', [EmployeePermissionDelegationController::class, 'setDelegation'])
        ->whereNumber('employee')
        ->middleware('admin');

    Route::post('/show/employee/financial/details' , [EmployeeDetails::class,'showFinancialDetails'])
        ->middleware('check.permission:Employees Financial View');
    Route::post('/pay/employee/salary' , [EmployeeDetails::class,'paySalary'])
        ->middleware('check.permission:Employees Salary Pay');
    Route::get('/payroll/employees', [SalaryPayrollController::class, 'employees'])
        ->middleware('check.permission:Employees Financial View,Employees Salary Pay');
    Route::get('/payroll/boxes', [SalaryPayrollController::class, 'boxes'])
        ->middleware('check.permission:Employees Salary Pay');
    Route::post('/payroll/preview', [SalaryPayrollController::class, 'preview'])
        ->middleware('check.permission:Employees Financial View,Employees Salary Pay');
    Route::post('/payroll/pay', [SalaryPayrollController::class, 'pay'])
        ->middleware('check.permission:Employees Salary Pay');
    Route::get('/payroll/periods', [SalaryPayrollController::class, 'index'])
        ->middleware('check.permission:Employees Financial View,Employees Salary Pay');
    Route::get('/payroll/periods/{period}', [SalaryPayrollController::class, 'showPeriod'])
        ->whereNumber('period')
        ->middleware('check.permission:Employees Financial View,Employees Salary Pay');
    Route::get('/payroll/report', [SalaryPayrollController::class, 'report'])
        ->middleware('check.permission:Employees Financial View,Employees Salary Pay');
    Route::get('/payroll/batches/{batch}', [SalaryPayrollController::class, 'showBatch'])
        ->whereNumber('batch')
        ->middleware('check.permission:Employees Financial View,Employees Salary Pay');
    Route::get('/payroll/receipts/{item}', [SalaryPayrollController::class, 'adminReceipt'])
        ->whereNumber('item')
        ->middleware('check.permission:Employees Financial View,Employees Salary Pay');
    Route::post('/get/employee/financial/data/report' , [EmployeeDetails::class,'employeeReportData'])
        ->middleware('check.permission:Employees Financial View');

    Route::get('/employee/logs' , [Logs::class,'getEmployeesLogs'])
        ->middleware('check.permission:Employees Logs View');
    Route::get('/employees/{employee}/activity-logs', [EmployeeActivityLogController::class, 'index'])
        ->whereNumber('employee')
        ->middleware('check.permission:Employees Logs View,Employees View');
    Route::get('/employee/attendance/history', [EmployeeDetails::class, 'employeeAttendanceHistory'])
        ->middleware('check.permission:Employees Attendance View');
    Route::get('/admin/attendance-corrections', [\App\Http\Controllers\API\EmployeeAttendanceCorrectionController::class, 'index'])
        ->middleware('check.permission:Employees Attendance Manage');
    Route::post('/admin/attendance-corrections/{correction}/review', [\App\Http\Controllers\API\EmployeeAttendanceCorrectionController::class, 'review'])
        ->whereNumber('correction')->middleware('check.permission:Employees Attendance Manage');
    Route::get('/employee/attendance/weekly-off-import-candidates', [EmployeeDetails::class, 'weeklyOffAttendanceImportCandidates'])
        ->middleware('check.permission:Employees Attendance Manage');
    Route::post('/employee/attendance/import-weekly-off-day', [EmployeeDetails::class, 'importWeeklyOffAttendanceDay'])
        ->middleware('check.permission:Employees Attendance Manage');
    Route::post('/admin/employees/{employeeId}/attendance/manual-checkout', [AdminEmployeeAttendanceController::class, 'manualCheckout'])
        ->whereNumber('employeeId')
        ->middleware('check.permission:Employees Attendance Manage');
    Route::put('/admin/employees/{employeeId}/attendance/day', [AdminEmployeeAttendanceController::class, 'updateDay'])
        ->whereNumber('employeeId')
        ->middleware('check.permission:Employees Attendance Manage');
    Route::get('/employee/attendance/overtime-requests', [EmployeeAttendanceOvertimeController::class, 'index'])
        ->middleware('check.permission:Employees Attendance View,Employees Orders Manage');
    Route::post('/employee/attendance/overtime-requests/{requestId}/approve', [EmployeeAttendanceOvertimeController::class, 'approve'])
        ->whereNumber('requestId')
        ->middleware('check.permission:Employees Attendance Manage,Employees Orders Manage');
    Route::post('/employee/attendance/overtime-requests/{requestId}/reject', [EmployeeAttendanceOvertimeController::class, 'reject'])
        ->whereNumber('requestId')
        ->middleware('check.permission:Employees Attendance Manage,Employees Orders Manage');
    Route::get('/employee-attendance/reports', [EmployeeAttendanceReportController::class, 'index'])
        ->middleware('check.permission:Employees Attendance View');

    // Employee points and rewards (manual management)
    Route::get('/employees/points/categories', [EmployeePointsController::class, 'categories'])
        ->middleware('check.permission:Employees Points View,Employees Points Manage');
    Route::post('/employees/{employee}/points/add', [EmployeePointsController::class, 'add'])
        ->whereNumber('employee')
        ->middleware('check.permission:Employees Points Manage');
    Route::post('/employees/{employee}/points/deduct', [EmployeePointsController::class, 'deduct'])
        ->whereNumber('employee')
        ->middleware('check.permission:Employees Points Manage');
    Route::get('/employees/{employee}/points/logs', [EmployeePointsController::class, 'logs'])
        ->whereNumber('employee')
        ->middleware('check.permission:Employees Points View,Employees Points Manage');
    Route::get('/employees/{employee}/points/monthly-summary', [EmployeePointsController::class, 'monthlySummary'])
        ->whereNumber('employee')
        ->middleware('check.permission:Employees Points View,Employees Points Manage');

    // Global points (admin only manages all employees in one place)
    Route::get('/employee-points/employees', [EmployeePointsController::class, 'globalEmployees'])
        ->middleware('check.permission:Employees Points View,Employees Points Manage');
    Route::get('/employee-points/reports', [EmployeePointsController::class, 'globalReport'])
        ->middleware('check.permission:Employees Points View,Employees Points Manage');

    // The active rewards guide is readable by every authenticated employee.
    // Mutating reward rules remains restricted to the management permission.
    Route::get('/employee-reward-rules', [EmployeeRewardRuleController::class, 'index']);
    Route::post('/employee-reward-rules', [EmployeeRewardRuleController::class, 'store'])
        ->middleware('check.permission:Employees Rewards Rules Manage');
    Route::put('/employee-reward-rules/{id}', [EmployeeRewardRuleController::class, 'update'])
        ->whereNumber('id')
        ->middleware('check.permission:Employees Rewards Rules Manage');
    Route::delete('/employee-reward-rules/{id}', [EmployeeRewardRuleController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('check.permission:Employees Rewards Rules Manage');

    // The guide uses the read endpoint; category mutations remain permission-protected.
    Route::get('/employee-point-categories', [EmployeePointCategoryController::class, 'index']);
    Route::post('/employee-point-categories', [EmployeePointCategoryController::class, 'store'])
        ->middleware('check.permission:Employees Points Manage');
    Route::put('/employee-point-categories/{id}', [EmployeePointCategoryController::class, 'update'])
        ->whereNumber('id')
        ->middleware('check.permission:Employees Points Manage');
    Route::delete('/employee-point-categories/{id}', [EmployeePointCategoryController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('check.permission:Employees Points Manage');

    // Automatic point rules and per-employee overrides
    Route::get('/employee-point-rules', [EmployeePointRuleController::class, 'index'])
        ->middleware('check.permission:Employees Points View,Employees Points Manage');
    Route::post('/employee-point-rules', [EmployeePointRuleController::class, 'store'])
        ->middleware('check.permission:Employees Points Manage');
    Route::put('/employee-point-rules/{id}', [EmployeePointRuleController::class, 'update'])
        ->whereNumber('id')
        ->middleware('check.permission:Employees Points Manage');
    Route::delete('/employee-point-rules/{id}', [EmployeePointRuleController::class, 'destroy'])
        ->whereNumber('id')
        ->middleware('check.permission:Employees Points Manage');
    Route::post('/employee-point-rules/run', [EmployeePointRuleController::class, 'run'])
        ->middleware('check.permission:Employees Points Manage');
    Route::post('/employee-point-rules/{id}/run', [EmployeePointRuleController::class, 'run'])
        ->whereNumber('id')
        ->middleware('check.permission:Employees Points Manage');
    Route::get('/employees/{employee}/point-rule-overrides', [EmployeePointRuleController::class, 'employeeOverrides'])
        ->whereNumber('employee')
        ->middleware('check.permission:Employees Points View,Employees Points Manage');
    Route::post('/employees/{employee}/point-rule-overrides', [EmployeePointRuleController::class, 'upsertEmployeeOverride'])
        ->whereNumber('employee')
        ->middleware('check.permission:Employees Points Manage');
    Route::delete('/employees/{employee}/point-rule-overrides/{override}', [EmployeePointRuleController::class, 'deleteEmployeeOverride'])
        ->whereNumber(['employee', 'override'])
        ->middleware('check.permission:Employees Points Manage');

    // Banks (checks)
    Route::get('/banks', [BanksController::class, 'index'])
        ->middleware('check.permission:Employees Section');
    Route::post('/banks', [BanksController::class, 'store'])
        ->middleware('check.permission:Employees Section');
    Route::post('/banks/find-or-create', [BanksController::class, 'findOrCreate'])
        ->middleware('check.permission:Employees Section');
    Route::put('/banks/{id}', [BanksController::class, 'update'])->whereNumber('id')
        ->middleware('check.permission:Employees Section');
    Route::delete('/banks/{id}', [BanksController::class, 'destroy'])->whereNumber('id')
        ->middleware('check.permission:Employees Section');


       // employee orders
      Route::get('/employee/loan/orders' , [EmployeeOrders::class,'employeeLoanOrders'])
          ->middleware('check.permission:Employees Orders Manage');
      Route::get('/employee/overtime/orders' , [EmployeeOrders::class,'employeeOvertimeOrders'])
          ->middleware('check.permission:Employees Orders Manage');
      Route::get('/employees/{employee}/advances' , [EmployeeOrders::class,'employeeAdvancesByMonth'])
          ->whereNumber('employee')
          ->middleware('check.permission:Employees Financial View,Employees Orders Manage');
      Route::post('/employees/{employee}/advances' , [EmployeeOrders::class,'createEmployeeAdvance'])
          ->whereNumber('employee')
          ->middleware('check.permission:Employees Orders Manage');

      Route::post('/approve/employee/loan/order' , [EmployeeOrders::class,'approveLoanRequest'])
          ->middleware('check.permission:Employees Orders Manage');
      Route::post('/cancel/employee/loan/order' , [EmployeeOrders::class,'cancelApprovedAdvance'])
          ->middleware('check.permission:Employees Orders Manage');
      Route::post('/edit/employee/loan/order' , [EmployeeOrders::class,'updateApprovedAdvance'])
          ->middleware('check.permission:Employees Orders Manage');
      Route::post('/reject/employee/order' , [EmployeeOrders::class,'reject'])
          ->middleware('check.permission:Employees Orders Manage');
   
      Route::post('/show/employee/loan/order' , [EmployeeOrders::class,'showLoanOrder'])
          ->middleware('check.permission:Employees Orders Manage');
      Route::post('/show/employee/overtime/order' , [EmployeeOrders::class,'showOvertimeOrder'])
          ->middleware('check.permission:Employees Orders Manage');
      Route::post('/approve/employee/overtime/order' , [EmployeeOrders::class,'approveOvertimeRequest'])
          ->middleware('check.permission:Employees Orders Manage');

    // qr generation
    Route::get('/qr-generation', [AttendanceController::class, 'generateQr'])
        ->middleware('check.permission:Employees Attendance Manage');
    Route::get('/qr-history', [AttendanceController::class, 'qrHistory'])
        ->middleware('check.permission:Employees Attendance View,Employees Attendance Manage');


});

Route::group(['middleware'=>['auth:sanctum','check.permission:Employee Impersonation','refresh.token.expiry']] , function() {
    Route::post('/employee/impersonate/{employeeId}', [\App\Http\Controllers\API\EmployeeImpersonationController::class, 'impersonate'])
        ->whereNumber('employeeId');
});

Route::group(['middleware'=>['auth:sanctum','check.permission:Employee Tasks','refresh.token.expiry']] , function() {

      // employee tasks
 
    Route::post('/create/employee/task' , [EmployeeTasks::class,'createEmployeeTask']);
    // تعديل مهمة موظف يتطلب (بالإضافة لصلاحية "مهام الموظفين") صلاحية "تعديل مهمة موظف" — والأدمن يتجاوزهما.
    Route::post('/edit/employee/task' , [EmployeeTasks::class,'updateEmployeeTask'])
        ->middleware('check.permission:Edit Employee Task');
 
    Route::get('/employee/completed/tasks' , [EmployeeTasks::class,'completedTasks']);
    Route::get('/employee/ongoing/tasks' , [EmployeeTasks::class,'ongoingTasks']);
    Route::get('/employee/canceled/tasks' , [EmployeeTasks::class,'canceledTasks']);
    Route::get('/employee/paused/tasks', [EmployeeTasks::class, 'pausedTasks']);
    Route::post('/employee/task/pause', [\App\Http\Controllers\API\EmployeeTaskPauseController::class, 'update'])
        ->middleware('check.permission:Edit Employee Task');
    Route::get('/employee/tasks/export/future' , [EmployeeTasks::class,'exportFutureEmployeeTasks']);
    Route::get('/employee/tasks/clear/preview' , [EmployeeTasks::class,'clearEmployeeTasksPreview'])
        ->middleware('admin');
    Route::post('/employee/tasks/clear' , [EmployeeTasks::class,'clearEmployeeTasks'])
        ->middleware('admin');
    Route::post('/employee/task/send-reminder' , [EmployeeTasks::class,'sendEmployeeTaskReminder'])
        ->middleware('admin');
    Route::post('/cancel/employee/task' , [EmployeeTasks::class,'cancelEmployeeTask']);
    Route::post('/restore/employee/task' , [EmployeeTasks::class,'restoreEmployeeTask']);
    Route::post('/cancel/employee/task/with/repetition' , [EmployeeTasks::class,'cancelEmployeeTaskWithRepetition']);

    Route::post('/create/employee/task/v2', [EmployeeTaskOperationsController::class, 'createWithTemplate']);
    Route::post('/employee/task/start', [EmployeeTaskOperationsController::class, 'startTask']);
    Route::post('/employee/task/submit', [EmployeeTaskOperationsController::class, 'submitTask']);
    Route::post('/employee/task/approve', [EmployeeTaskOperationsController::class, 'approveTask']);
    Route::post('/employee/task/reject', [EmployeeTaskOperationsController::class, 'rejectTask']);
    Route::post('/employee/task/reopen', [EmployeeTaskOperationsController::class, 'reopenTask']);
    Route::post('/admin/change/sub/employee/task/to/rejected' ,
     [EmployeeTasks::class,'rejectSubTask']);
    Route::post('/admin/change/sub/employee/occurrence/task/to/rejected',
     [EmployeeTaskOperationsController::class, 'rejectOccurrenceSubtask']);
    Route::post('/employee/task/timeline', [EmployeeTaskOperationsController::class, 'getTimeline']);
    Route::get('/employee/task/performance', [EmployeeTaskOperationsController::class, 'getPerformance']);
    Route::post('/convert/employee/task/to/special', [TaskConversionController::class, 'employeeToSpecial']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Employee Tasks','refresh.token.expiry']] , function() {
    Route::get('/employee-reminders', [EmployeeRemindersController::class, 'index']);
    Route::post('/employee-reminders', [EmployeeRemindersController::class, 'store']);
    Route::put('/employee-reminders/{reminder}', [EmployeeRemindersController::class, 'update'])
        ->whereNumber('reminder');
    Route::get('/employee-reminders/{reminder}/history', [EmployeeRemindersController::class, 'history'])
        ->whereNumber('reminder');
    Route::delete('/employee-reminders/{reminder}', [EmployeeRemindersController::class, 'destroy'])
        ->whereNumber('reminder');
});

Route::group(['middleware'=>['auth:sanctum','check.permission:Projects and Purchases Management','refresh.token.expiry']] , function() {

      // projects
    Route::post('/create/project' , [Projects::class,'createProject']);
    Route::post('/show/project' , [Projects::class,'showProjectDetails']);
    Route::get('/ongoing/project' , [Projects::class,'ongoingProjects']);
    Route::get('/completed/project' , [Projects::class,'completedProjects']);
    Route::post('/edit/project' , [Projects::class,'editProject']);
    Route::post('/complete/a/project' , [Projects::class,'completeProject']);
    Route::post('/project/sales' , [Projects::class,'projectSales']);
    Route::post('/add/product/to/project' , [Projects::class,'addProductToProject']);

   //partners
   Route::get('/all/partners' , [Partners::class,'allPartners']);
        //project expenses
    Route::post('/add/project/expense' , [ProjectExpensesAPI::class,'addExpenses']);
    Route::post('/get/project/expenses' , [ProjectExpensesAPI::class,'projectExpenses']);


});

Route::group(['middleware'=>['auth:sanctum','check.permission:General Data,Data Completion,Sales,Maintenance','refresh.token.expiry']] , function() {

      //customers
    Route::post('/create/person' , [Customers::class,'store']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:General Data,Data Completion,Sales','refresh.token.expiry']] , function() {

      //customers
    Route::post('/show/person' , [Customers::class,'showCustomer']);
    Route::post('/cancel/customer' , [Customers::class,'deleteCustomer']);
    Route::post('/restore/customer' , [Customers::class,'restoreCustomer']);
    Route::post('/edit/person' , [Customers::class,'editPerson']);
    Route::post('/delete/person' , [Customers::class,'deletePerson']);


    Route::get('/main/page/customers' , [Customers::class,'getCustomersForMainPage']);
    Route::get('/main/page/sellers' , [Customers::class,'getSellersForMainPage']);
    Route::get('/main/page/incomplete/persons' , [Customers::class,'getIncompletePersons']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Sales','refresh.token.expiry']] , function() {

      Route::get('/sales/settings', [SalesSettingsController::class, 'show'])
          ->middleware('check.permission:Sales Settings');
      Route::put('/sales/settings', [SalesSettingsController::class, 'update'])
          ->middleware('check.permission:Sales Settings');
      Route::get('/sales/delivery-companies', [DeliveryCompaniesController::class, 'index']);
      Route::post('/sales/delivery-companies', [DeliveryCompaniesController::class, 'store']);
      Route::put('/sales/delivery-companies/{deliveryCompany}', [DeliveryCompaniesController::class, 'update'])
          ->middleware('check.permission:Sales Settings');
      Route::get('/sales/delivery-company-accounts', [DeliveryCompanyAccountsController::class, 'index'])
          ->middleware('check.permission:Delivery Company Accounts');
      Route::get('/sales/delivery-company-account', [DeliveryCompanyAccountsController::class, 'show'])
          ->middleware('check.permission:Delivery Company Accounts');
      Route::post('/sales/delivery-company-account/settle', [DeliveryCompanyAccountsController::class, 'settle'])
          ->middleware('check.permission:Delivery Company Accounts');


       // deposits
   Route::post('/add/deposit' , [Deposits::class,'store']);

       // instant sales
      Route::get('/all/instant/sales' , [InstantSales::class,'getInstantSales']);
      Route::get('/show/instant/sale' , [InstantSales::class,'showInstantSale']);
      Route::post('/create/instant/sale' , [InstantSales::class,'store']);
      Route::get('/offer/packages/for-sale' , [OfferPackageController::class,'forSale']);
      Route::post('/edit/instant/sale' , [InstantSales::class,'edit']);
      Route::post('/cancel/instant/sale' , [InstantSales::class,'cancel']);

      Route::post('/get/product/projects' , [InstantSales::class,'getProjectsOfProduct']);
      Route::post('/get/subsales' , [InstantSales::class,'getSubSales']);
      Route::post('/get/instant/sale/invoice' , [InstantSales::class,'invoiceDetails']);
      Route::get('/instant/sale/customer-product-prices', [InstantSales::class, 'customerProductPriceHistory']);

      // direct sales returns — فواتير مرتجع المبيعات
      Route::get('/sales/returns/people', [SalesReturnsController::class, 'people']);
      Route::get('/sales/returns/available-items', [SalesReturnsController::class, 'availableItems']);
      Route::get('/sales/returns', [SalesReturnsController::class, 'index']);
      Route::get('/sales/return', [SalesReturnsController::class, 'show']);
      Route::post('/sales/return', [SalesReturnsController::class, 'store']);
      Route::put('/sales/return', [SalesReturnsController::class, 'update']);
      Route::post('/sales/return/cancel', [SalesReturnsController::class, 'cancel']);

      // suspended (pending) instant sales — الفواتير العالقة
      Route::get('/suspended/instant/sales', [SuspendedInstantSaleController::class, 'index']);
      Route::get('/suspended/instant/sales/count', [SuspendedInstantSaleController::class, 'count']);
      Route::get('/suspended/instant/sale', [SuspendedInstantSaleController::class, 'show']);
      Route::get('/suspended/instant/sale/history', [SuspendedInstantSaleController::class, 'history']);
      Route::post('/suspended/instant/sale', [SuspendedInstantSaleController::class, 'store']);
      Route::post('/suspended/instant/sale/note', [SuspendedInstantSaleController::class, 'addNote']);
      Route::post('/suspended/instant/sale/complete', [SuspendedInstantSaleController::class, 'complete']);
      Route::post('/suspended/instant/sale/cancel', [SuspendedInstantSaleController::class, 'cancel']);

      // sales orders — الطلبيات
      Route::get('/sales/orders', [SalesOrdersController::class, 'index']);
      Route::get('/sales/order', [SalesOrdersController::class, 'show']);
      Route::post('/sales/order', [SalesOrdersController::class, 'store']);
      Route::post('/sales/order/check-stock', [SalesOrdersController::class, 'checkStock']);
      Route::post('/sales/order/stock-availability', [SalesOrdersController::class, 'stockAvailability']);
      Route::post('/sales/order/update', [SalesOrdersController::class, 'update']);
      Route::post('/sales/order/confirm', [SalesOrdersController::class, 'confirm']);
      Route::post('/sales/order/ready', [SalesOrdersController::class, 'markReady']);
      Route::post('/sales/order/cancel', [SalesOrdersController::class, 'cancel']);
      Route::post('/sales/order/delete', [SalesOrdersController::class, 'destroy']);
      Route::get('/sales/order/delete-preview', [SalesOrdersController::class, 'deletionPreview']);
      Route::post('/sales/order/note', [SalesOrdersController::class, 'addNote']);
      Route::post('/sales/order/revert', [SalesOrdersController::class, 'revertStatus']);
      Route::post('/sales/order/postpone', [SalesOrdersController::class, 'postpone']);
      Route::post('/sales/order/handover', [SalesOrdersController::class, 'handover']);
      Route::post('/sales/order/deliver', [SalesOrdersController::class, 'deliver']);
      Route::post('/sales/order/settle', [SalesOrdersController::class, 'settle']);
      Route::post('/sales/order/archive', [SalesOrdersController::class, 'archive']);
      Route::post('/sales/order/media', [SalesOrdersController::class, 'uploadMedia']);
      Route::post('/sales/order/partial-deliver', [SalesOrdersController::class, 'partialDeliver']);
      Route::post('/sales/order/follow-up', [SalesOrdersController::class, 'followUp']);
      Route::post('/sales/order/partial-return', [SalesOrdersController::class, 'partialReturn']);
      Route::post('/sales/order/alternative-return', [SalesOrdersController::class, 'alternativeReturn']);
      Route::post('/sales/order/mark-stuck', [SalesOrdersController::class, 'markStuck']);
      Route::post('/sales/order/resolve-stuck', [SalesOrdersController::class, 'resolveStuck']);
      Route::post('/sales/orders/bulk-status', [SalesOrdersController::class, 'bulkStatus']);
      Route::get('/sales/orders/purge/preview', [SalesOrdersController::class, 'purgePreview'])
          ->middleware('admin');
      Route::post('/sales/orders/purge', [SalesOrdersController::class, 'purge'])
          ->middleware('admin');
      Route::get('/sales/orders/purge/backups', [SalesOrdersController::class, 'purgeBackups'])
          ->middleware('admin');
      Route::post('/sales/orders/purge/backups/{backupId}/restore', [SalesOrdersController::class, 'restorePurgeBackup'])
          ->whereNumber('backupId')
          ->middleware('admin');
      Route::get('/sales/order/statement', [SalesOrdersController::class, 'statement']);
      Route::get('/partner/addresses', [PartnerAddressesController::class, 'index']);
      Route::post('/partner/address', [PartnerAddressesController::class, 'store']);
      Route::post('/partner/address/update', [PartnerAddressesController::class, 'update']);
      Route::post('/partner/address/delete', [PartnerAddressesController::class, 'destroy']);
      Route::get('/cities', [CitiesController::class, 'index']);
      Route::get('/delivery/companies', [CitiesController::class, 'deliveryCompanies']);
      Route::get('/shiply/address-options', [ShiplyController::class, 'addressOptions']);
      Route::post('/shiply/calculate-delivery-fee', [ShiplyController::class, 'calculateDeliveryFee']);
      Route::get('/shiply/print-parcel', [ShiplyController::class, 'printParcel']);

      //Route::post('/attach/project/of/product/to/sale' , [InstantSales::class,'attachProjectToProductInSale']);

    // profit sales
      Route::get('/all/profit/sales' , [ProfitSales::class,'getProfitSales']);
      Route::get('/show/profit/sale' , [ProfitSales::class,'showProfitSale']);
      Route::post('/create/profit/sale' , [ProfitSales::class,'store']);
      Route::post('/cancel/profit/sale' , [ProfitSales::class,'cancel']);
      Route::post('/edit/profit/sale' , [ProfitSales::class,'edit']);

      // sales daily session / cash drawer
      Route::get('/sales/daily-session/current', [SalesDailySessionController::class, 'current']);
      Route::post('/sales/daily-session/open', [SalesDailySessionController::class, 'open']);
      Route::get('/sales/daily-sessions/open', [SalesDailySessionController::class, 'openSessions']);
      Route::get('/sales/daily-sessions/today-overview', [SalesDailySessionController::class, 'todayOverview']);
      Route::get('/sales/daily-sessions', [SalesDailySessionController::class, 'index']);
      Route::get('/sales/daily-sessions/{sessionId}', [SalesDailySessionController::class, 'show']);
      Route::get('/sales/daily-sessions/{sessionId}/close-payload', [SalesDailySessionController::class, 'closePayload']);
      Route::post('/sales/daily-closing/request', [SalesDailySessionController::class, 'requestClosing']);
      Route::get('/sales/daily-closing/pending', [SalesDailySessionController::class, 'pendingClosing']);
      Route::post('/sales/daily-closing/direct', [SalesDailySessionController::class, 'directClose']);
      Route::post('/sales/daily-closing/approve', [SalesDailySessionController::class, 'approveClosing']);
      Route::post('/sales/daily-closing/reject', [SalesDailySessionController::class, 'rejectClosing']);
      Route::post('/sales/daily-closing/correct-transfer', [SalesDailySessionController::class, 'correctTransfer']);
      Route::post('/sales/daily-reopen/request', [SalesDailySessionController::class, 'requestReopen']);
      Route::get('/sales/daily-reopen/pending', [SalesDailySessionController::class, 'pendingReopen']);
      Route::post('/sales/daily-reopen/approve', [SalesDailySessionController::class, 'approveReopen']);
      Route::post('/sales/daily-reopen/reject', [SalesDailySessionController::class, 'rejectReopen']);
      Route::post('/sales/cancellation/request', [SalesDailySessionController::class, 'requestCancellation']);
      Route::get('/sales/cancellation/pending', [SalesDailySessionController::class, 'pendingCancellations']);
      Route::post('/sales/cancellation/approve', [SalesDailySessionController::class, 'approveCancellation']);
      Route::post('/sales/cancellation/reject', [SalesDailySessionController::class, 'rejectCancellation']);

});


Route::group(['middleware'=>['auth:sanctum','check.permission:Follow-up Section','refresh.token.expiry']] , function() {
      // followups
    Route::post('/add/followup' , [FollowupAPI::class,'storeFollowup']);
    Route::get('/get/initial/followups' , [FollowupAPI::class,'getInitialFollowups']);
    Route::get('/get/inform/person/followups' , [FollowupAPI::class,'getSecondStepFollowups']);
    Route::get('/get/finish/and/agreement/followups' , [FollowupAPI::class,'getThirdStepFollowups']);
    Route::get('/get/archived/followups' , [FollowupAPI::class,'getArchivedFollowups']);
    Route::get('/get/delivered/followups' , [FollowupAPI::class,'getDeliveredFollowups']);
    Route::get('/get/deleted/followups' , [FollowupAPI::class,'getDeletedFollowups']);

    Route::get('/canceled/followup' , [FollowupAPI::class,'getCanceledFollowups']);
   
    Route::post('/cancel/followup' , [FollowupAPI::class,'cancelFollowUp']);
    Route::post('/delete/followup' , [FollowupAPI::class,'deleteFollowup']);

    Route::post('/update/followup' , [FollowupAPI::class,'updateFollowup']);
    Route::post('/show/followup' , [FollowupAPI::class,'showFollowup']);

    
    Route::post('/update/followup/step/three' , [FollowupAPI::class,'updateFollowupStep3']);
    Route::post('/followup/store/customer' , [FollowupAPI::class,'storeCustomer']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Maintenance','refresh.token.expiry']] , function() {

      //maintenance
    Route::post('/add/maintenance' , [MaintenanceAPI::class,'store']);
    Route::get('/get/new/maintenances' , [MaintenanceAPI::class,'getNewMaintenances']);
    Route::get('/get/ongoing/maintenances' , [MaintenanceAPI::class,'getPendingMaintenances']);
    Route::get('/get/ready/maintenances' , [MaintenanceAPI::class,'getReadyMaintenances']);
    Route::get('/get/delivered/maintenances' , [MaintenanceAPI::class,'getDoneMaintenances']);
    Route::get('/get/archived/maintenances' , [MaintenanceAPI::class,'getArchivedMaintenances']);
    Route::post('/change/maintenance/to/ongoing' , [MaintenanceAPI::class,'changeToPending']);
    Route::post('/change/maintenance/to/ready' , [MaintenanceAPI::class,'changeToReady']);
    Route::post('/change/maintenance/to/delivered' , [MaintenanceAPI::class,'changeToDone']);
    Route::post('/show/maintenance' , [MaintenanceAPI::class,'showMaintenance']);
    Route::post('/delete/maintenance' , [MaintenanceAPI::class,'deleteMaintenance']);
    Route::post('/change/maintenance/status' , [MaintenanceAPI::class,'commonUpdate']);
    Route::post('/maintenance/sync/products' , [MaintenanceAPI::class,'syncProducts']);
    Route::post('/maintenance/deliver' , [MaintenanceAPI::class,'deliver']);
    Route::post('/maintenance/payment' , [MaintenanceAPI::class,'addPayment']);
    Route::post('/maintenance/activity-log' , [MaintenanceAPI::class,'activityLog']);
    Route::post('/maintenance/invoice' , [MaintenanceAPI::class,'invoiceData']);
    Route::post('/maintenance/invoice/pdf' , [MaintenanceAPI::class,'invoicePdf']);
    Route::get('/maintenance/services' , [MaintenanceServiceController::class,'index']);
    Route::get('/maintenance/services/search' , [MaintenanceServiceController::class,'search']);
    Route::post('/maintenance/services' , [MaintenanceServiceController::class,'store'])
        ->middleware('check.permission:Maintenance Services Settings');
    Route::get('/maintenance/services/{service}' , [MaintenanceServiceController::class,'show'])
        ->whereNumber('service')
        ->middleware('check.permission:Maintenance Services Settings');
    Route::post('/maintenance/services/{service}' , [MaintenanceServiceController::class,'update'])
        ->whereNumber('service')
        ->middleware('check.permission:Maintenance Services Settings');
    Route::delete('/maintenance/services/{service}' , [MaintenanceServiceController::class,'destroy'])
        ->whereNumber('service')
        ->middleware('check.permission:Maintenance Services Settings');
    Route::post('/maintenance/daily-box' , [MaintenanceAPI::class,'dailyBox']);
    Route::get('/maintenance/daily-session/current' , [MaintenanceAPI::class,'dailySessionCurrent']);
    Route::post('/maintenance/daily-session/open' , [MaintenanceAPI::class,'dailySessionOpen']);
    Route::post('/maintenance/daily-session/request-closing' , [MaintenanceAPI::class,'dailySessionRequestClosing']);
    Route::get('/maintenance/daily-sessions/open' , [MaintenanceAPI::class,'dailySessionOpenSessions']);
    Route::get('/maintenance/daily-sessions' , [MaintenanceAPI::class,'dailySessions']);
    Route::get('/maintenance/daily-sessions/{sessionId}' , [MaintenanceAPI::class,'dailySessionShow']);
    Route::get('/maintenance/daily-closing/pending' , [MaintenanceAPI::class,'dailySessionPendingClosing']);
    Route::post('/maintenance/daily-closing/direct' , [MaintenanceAPI::class,'dailySessionDirectClose']);
    Route::post('/maintenance/daily-closing/approve' , [MaintenanceAPI::class,'dailySessionApproveClosing']);
    Route::post('/maintenance/daily-closing/reject' , [MaintenanceAPI::class,'dailySessionRejectClosing']);

  

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Boxes Section','refresh.token.expiry']] , function() {

     // boxes
   Route::post('/add/box' , [Boxes::class,'addBox']);
   Route::post('/edit/box' , [Boxes::class,'editBox']);
   Route::post('/show/box' , [Boxes::class,'showBox']);
   Route::post('/add/box/balance' , [Boxes::class,'addBalance']);
   Route::post('/transfer/box/balance' , [Boxes::class,'transferBalance']);
   Route::post('/delete/box' , [Boxes::class,'deleteBox']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Boxes Section,Daily Boxes','refresh.token.expiry']] , function() {

  Route::post('/box/logs/report' , [BoxLogs::class,'boxLogsReport']);
  Route::post('/box/logs/data' , [BoxLogs::class,'boxLogsData']);

   Route::get('/get/hidden/boxes' , [Boxes::class,'getHiddentBoxes']);

  //box logs
  Route::get('/all/box/logs' , [BoxLogs::class,'allBoxLogs']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Debts','refresh.token.expiry']] , function() {

   // Legacy/deprecated debt endpoints. Kept for old app compatibility only;
   // new debt writes must use debt_transactions through /debt-ledger/*.
   Route::post('/add/debt' , [Debts::class,'store']);
   Route::post('/show/debt' , [Debts::class,'showDebt']);
   Route::post('/edit/debt' , [Debts::class,'editDebt']);
   Route::get('/total/debts/owed/to/us' , [Debts::class,'getDebtsOwedToUsTotal']);
   Route::get('/total/debts/we/owe' , [Debts::class,'getDebtsWeOweTotal']);
   Route::get('/get/debts/we/owe' , [Debts::class,'getDebtsWeOwe']);
   Route::get('/get/debts/owed/to/us' , [Debts::class,'getDebtsOwedToUs']);
   Route::post('/person/debts' , [Debts::class,'customerDebts']);
   Route::post('/get/debts/reports' , [Debts::class,'debtReports']);

   // debt ledger (Konnash-style account book)
   Route::get('/debt-ledger/summary', [DebtLedger::class, 'summary']);
   Route::get('/debt-ledger/people', [DebtLedger::class, 'people']);
   Route::get('/debt-ledger/people-picker', [DebtLedger::class, 'peoplePicker']);
   Route::get('/debt-ledger/categories', [DebtLedger::class, 'categories']);
   Route::post('/debt-ledger/categories', [DebtLedger::class, 'storeCategory']);
   Route::post('/debt-ledger/categories/{id}/update', [DebtLedger::class, 'updateCategory']);
   Route::post('/debt-ledger/categories/{id}/delete', [DebtLedger::class, 'deleteCategory']);
   Route::get('/debt-ledger/person', [DebtLedger::class, 'person']);
   Route::post('/debt-ledger/person/meta', [DebtLedger::class, 'updatePersonMeta']);
   Route::post('/debt-ledger/person/share-link', [DebtLedger::class, 'createPersonShareLink']);
   Route::get('/debt-ledger/person/archive', [DebtLedger::class, 'personArchive']);
   Route::get('/debt-ledger/person/deleted', [DebtLedger::class, 'personDeleted']);
   Route::post('/debt-ledger/transactions/archive', [DebtLedger::class, 'archiveTransactionsBulk']);
   Route::post('/debt-ledger/transactions/restore', [DebtLedger::class, 'restoreTransactionsBulk']);
   Route::post('/debt-ledger/transaction', [DebtLedger::class, 'storeTransaction']);
   Route::get('/debt-ledger/transaction/{id}', [DebtLedger::class, 'showTransaction']);
   Route::get('/debt-ledger/transaction/{id}/activity', [DebtLedger::class, 'transactionActivity']);
   Route::get('/debt-ledger/person/activity', [DebtLedger::class, 'personActivity']);
   Route::post('/debt-ledger/transaction/{id}/update', [DebtLedger::class, 'updateTransaction']);
   Route::post('/debt-ledger/transaction/{id}/archive', [DebtLedger::class, 'archiveTransaction']);
   Route::post('/debt-ledger/transaction/{id}/delete', [DebtLedger::class, 'deleteTransaction']);
   Route::post('/debt-ledger/person/report', [DebtLedger::class, 'personReport']);

});

Route::group(['middleware'=>['auth:sanctum','refresh.token.expiry']] , function() {
      //outgoing checks
      Route::post('/add/outgoing/check' , [OutgoingChecks::class,'store'])
          ->middleware('check.permission:Checks Outgoing Create');
      Route::post('/add/outgoing/checks/batch' , [OutgoingChecks::class,'storeBatch'])
          ->middleware('check.permission:Checks Outgoing Create');
      Route::post('/cancel/an/outgoing/check' , [OutgoingChecks::class,'cancelCheck'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::post('/return/an/outgoing/check' , [OutgoingChecks::class,'returnCheck'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::post('/cash/an/outgoing/check' , [OutgoingChecks::class,'cashCheck'])
          ->middleware('check.permission:Checks Outgoing View');

      Route::post('/cash/an/outgoing/check/to/person' , [OutgoingChecks::class,'cashCheckToPerson'])
          ->middleware('check.permission:Checks Outgoing View');

      Route::get('/not-cashed/outgoing/checks' , [OutgoingChecks::class,'notCashedChecks'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::get('/partially-paid/outgoing/checks' , [OutgoingChecks::class,'partiallyPaidChecks'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::get('/cashed/to/person/outgoing/checks' , [OutgoingChecks::class,'cashedToPersonChecks'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::get('/cancelled/outgoing/checks' , [OutgoingChecks::class,'cancelledChecks'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::get('/returned/outgoing/checks' , [OutgoingChecks::class,'returnedChecks'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::get('/general/outgoing/checks/data' , [OutgoingChecks::class,'generalOutgoingChecksData'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::get('/general/checks/data/first/page' , [OutgoingChecks::class,'generalDataFirstPage'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View,Checks');
      Route::get('/cashed/outgoing/checks' , [OutgoingChecks::class,'cashedChecks'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::get('/archived/outgoing/checks' , [OutgoingChecks::class,'archive'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::post('/edit/outgoing/check' , [OutgoingChecks::class,'editCheck'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::post('/delete/outgoing/check' , [OutgoingChecks::class,'deleteCheck'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::post('/cash/outgoing/check/from/box' , [OutgoingChecks::class,'cashFromBox'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::post('/outgoing/checks/partial-settlement' , [OutgoingChecks::class,'partialSettlement'])
          ->middleware('check.permission:Checks Outgoing View');
      Route::post('/outgoing/checks/update-schedule' , [OutgoingChecks::class,'updateSchedule'])
          ->middleware('check.permission:Checks Outgoing View');


    //incoming checks
      Route::post('/add/incoming/check' , [IncomingChecks::class,'store'])
          ->middleware('check.permission:Checks Incoming Create');
      Route::post('/add/incoming/checks/batch' , [IncomingChecks::class,'storeBatch'])
          ->middleware('check.permission:Checks Incoming Create');
      Route::get('/check-notification-rules' , [CheckNotificationRulesController::class,'index'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View');
      Route::post('/check-notification-rules' , [CheckNotificationRulesController::class,'store'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View');
      Route::get('/check-notification-rules/check-owner' , [CheckNotificationRulesController::class,'checkOwner'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View');
      Route::put('/check-notification-rules/check-owner-phone' , [CheckNotificationRulesController::class,'updateCheckOwnerPhone'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View');
      Route::put('/check-notification-rules/{rule}' , [CheckNotificationRulesController::class,'update'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View');
      Route::delete('/check-notification-rules/{rule}' , [CheckNotificationRulesController::class,'destroy'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View');
      Route::post('/cash/incoming/check/to/person' , [IncomingChecks::class,'cashCheckToPerson'])
          ->middleware('check.permission:Checks Incoming View');
      Route::post('/cash/incoming/check/to/box' , [IncomingChecks::class,'cashCheckToBox'])
          ->middleware('check.permission:Checks Incoming View');

      Route::post('/cancel/an/incoming/check' , [IncomingChecks::class,'cancelCheck'])
          ->middleware('check.permission:Checks Incoming View');
      Route::post('/return/an/incoming/check' , [IncomingChecks::class,'returnCheck'])
          ->middleware('check.permission:Checks Incoming View');
      Route::post('/cash/an/incoming/check' , [IncomingChecks::class,'cashCheck'])
          ->middleware('check.permission:Checks Incoming View');
      Route::post('/show/check' , [IncomingChecks::class,'showCheck'])
          ->middleware('check.permission:Checks Incoming View,Checks Outgoing View');
      Route::post('/edit/incoming/check' , [IncomingChecks::class,'editCheck'])
          ->middleware('check.permission:Checks Incoming View');
      Route::post('/delete/incoming/check' , [IncomingChecks::class,'deleteCheck'])
          ->middleware('check.permission:Checks Incoming View');


      Route::get('/not-cashed/incoming/checks' , [IncomingChecks::class,'notCashedChecks'])
          ->middleware('check.permission:Checks Incoming View');
      Route::get('/cashed/to/person/incoming/checks' , [IncomingChecks::class,'cashedToPersonChecks'])
          ->middleware('check.permission:Checks Incoming View');
      Route::get('/cancelled/incoming/checks' , [IncomingChecks::class,'cancelledChecks'])
          ->middleware('check.permission:Checks Incoming View');
      Route::get('/returned/incoming/checks' , [IncomingChecks::class,'returnedChecks'])
          ->middleware('check.permission:Checks Incoming View');
      Route::get('/cashed/incoming/checks' , [IncomingChecks::class,'cashedChecks'])
          ->middleware('check.permission:Checks Incoming View');
      Route::get('/general/incoming/checks/data' , [IncomingChecks::class,'generalIncomingChecksData'])
          ->middleware('check.permission:Checks Incoming View');
      Route::get('/cashed/to/box/incoming/checks' , [IncomingChecks::class,'cashedToBoxChecks'])
          ->middleware('check.permission:Checks Incoming View');

      Route::get('/archived/incoming/checks' , [IncomingChecks::class,'archive'])
          ->middleware('check.permission:Checks Incoming View');

});

Route::group(['middleware'=>['auth:sanctum','refresh.token.expiry']] , function() {

      // assets
    Route::post('/add/asset' , [Assets::class,'store'])
        ->middleware('check.permission:Financial Assets Manage');
    Route::get('/get/all/assets' , [Assets::class,'getAssets'])
        ->middleware('check.permission:Financial Assets View');
    Route::post('/depreciate/all/assets' , [Assets::class,'depreciatAllAssets'])
        ->middleware('check.permission:Financial Assets Depreciate');
    Route::get('/assets/depreciation/preview' , [Assets::class,'depreciationPreview'])
        ->middleware('check.permission:Financial Assets Depreciate');
    Route::post('/show/asset' , [Assets::class,'showAsset'])
        ->middleware('check.permission:Financial Assets View');
    Route::post('/edit/asset' , [Assets::class,'editAsset'])
        ->middleware('check.permission:Financial Assets Manage');
    Route::post('/delete/asset' , [Assets::class,'deleteAsset'])
        ->middleware('check.permission:Financial Assets Delete');
    Route::post('/depreciate/one/asset' , [Assets::class,'depreciateOneAsset'])
        ->middleware('check.permission:Financial Assets Depreciate');

  // asset logs
    Route::get('/get/all/asset/logs' , [AssetLogs::class,'getAllLogs'])
        ->middleware('check.permission:Financial Assets View');
    Route::post('/get/asset/logs' , [AssetLogs::class,'getAssetLogs'])
        ->middleware('check.permission:Financial Assets View');
    Route::get('/get/all/asset/logs/report' , [AssetLogs::class,'getAllLogsReport'])
        ->middleware('check.permission:Financial Assets Reports');


    // expenses
      Route::get('/expenses/available-boxes' , [ExpensesAPI::class,'availableBoxes'])
          ->middleware('check.permission:Financial Expenses Create');
      Route::get('/expenses/report' , [ExpensesAPI::class,'report'])
          ->middleware('check.permission:Financial Expenses Reports');
      Route::get('/expenses/report/export/{format}' , [ExpensesAPI::class,'exportReport'])
          ->whereIn('format', ['pdf', 'xlsx', 'csv', 'data'])
          ->middleware('check.permission:Financial Expenses Reports');
      Route::post('/store/expense' , [ExpensesAPI::class,'store'])
          ->middleware('check.permission:Financial Expenses Create');
      Route::get('/get/all/expenses' , [ExpensesAPI::class,'getExpenses'])
          ->middleware('check.permission:Financial Expenses View');
      Route::post('/show/expense' , [ExpensesAPI::class,'showExpense'])
          ->middleware('check.permission:Financial Expenses View');
      Route::post('/edit/expense' , [ExpensesAPI::class,'editExpense'])
          ->middleware('check.permission:Financial Expenses Edit');

    // destructions
      Route::post('/store/destruction' , [Destructions::class,'store'])
          ->middleware('check.permission:Financial Destructions Manage');
      Route::post('/store/destructions/batch' , [Destructions::class,'storeBatch'])
          ->middleware('check.permission:Financial Destructions Manage');
      Route::get('/destructions/cost-layers' , [Destructions::class,'costLayers'])
          ->middleware('check.permission:Financial Destructions Manage');
      Route::get('/get/all/destructions' , [Destructions::class,'getDestructions'])
          ->middleware('check.permission:Financial Destructions View');
      Route::post('/show/destruction' , [Destructions::class,'showDestruction'])
          ->middleware('check.permission:Financial Destructions View');
      Route::post('/edit/destruction' , [Destructions::class,'editDestruction'])
          ->middleware('check.permission:Financial Destructions Manage');

   
   
   
    // treasuries
    Route::post('/store/treasury', [Treasuries::class, 'store'])
        ->middleware('check.permission:Financial Official Papers Manage');
    Route::get('/get/all/treasuries', [Treasuries::class, 'getTreasuries'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/cancel/treasury', [Treasuries::class, 'cancelTreasury'])
        ->middleware('check.permission:Financial Official Papers Delete');

        // fileBoxes
    Route::post('/store/file-box', [FileBoxes::class, 'store'])
        ->middleware('check.permission:Financial Official Papers Manage');
    Route::get('/all/file-boxes', [FileBoxes::class, 'allFileBoxes'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/file-box/details', [FileBoxes::class, 'fileBoxDetails'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/cancel/file-box', [FileBoxes::class, 'cancelFileBox'])
        ->middleware('check.permission:Financial Official Papers Delete');

        // files
    Route::post('/store/file', [Files::class, 'store'])
        ->middleware('check.permission:Financial Official Papers Manage');
    Route::post('/delete/file', [Files::class, 'cancelFile'])
        ->middleware('check.permission:Financial Official Papers Delete');
    Route::get('/get/all/files', [Files::class, 'allFiles'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/file/papers', [Files::class, 'getFileDetails'])
        ->middleware('check.permission:Financial Official Papers View');

    // pictures
    Route::post('/store/picture', [Pictures::class, 'store'])
        ->middleware('check.permission:Financial Official Papers Manage');
    Route::get('/get/all/pictures', [Pictures::class, 'getAllPictures'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/show/picture', [Pictures::class, 'showPicture'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/edit/picture', [Pictures::class, 'editPicture'])
        ->middleware('check.permission:Financial Official Papers Manage');
    Route::post('/delete/picture', [Pictures::class, 'deletePicture'])
        ->middleware('check.permission:Financial Official Papers Delete');

    // papers
    Route::post('/store/paper', [Papers::class, 'store'])
        ->middleware('check.permission:Financial Official Papers Manage');
    Route::get('/get/all/papers', [Papers::class, 'getPapers'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/cancel/paper', [Papers::class, 'cancelPaper'])
        ->middleware('check.permission:Financial Official Papers Delete');
    Route::post('/get/paper/details', [Papers::class, 'showPaper'])
        ->middleware('check.permission:Financial Official Papers View');
    Route::post('/edit/paper', [Papers::class, 'editPaper'])
        ->middleware('check.permission:Financial Official Papers Manage');


});



Route::group(['middleware'=>['auth:sanctum','check.permission:Goal Creation','refresh.token.expiry']] , function() {

      // goals
    Route::post('/add/goal' , [Goals::class,'createGoal']);
    Route::post('/show/goal' , [Goals::class,'showGoal']);
    // Route::get('/public/goals' , [Goals::class,'publicGoals']);
    // Route::get('/private/goals' , [Goals::class,'privateGoals']);
    // Route::get('/completed/goals' , [Goals::class,'completedGoals']);
//    Route::get('/canceled/goals' , [Goals::class,'canceledGoals']);

    Route::get('/get/all/goals' , [Goals::class,'getGoals']);
 
    Route::post('/cancel/goal' , [Goals::class,'cancelGoal']);
    Route::post('/transfer/goal' , [Goals::class,'transferGoal']);
    Route::post('/edit/goal' , [Goals::class,'editGoal']);
    Route::post('/share/goal' , [Goals::class,'shareGoal']);
    Route::post('/recalculate/goal' , [Goals::class,'recalculateGoal']);
    Route::post('/delete/goal' , [Goals::class,'deleteGoal']);

    //Route::post('/restore/goal' , [Goals::class,'restoreGoal']);
});


// MUTUAL ROUTES
Route::group(['middleware' => ['auth:sanctum','check.permission:Sales,Follow-up Section,Projects and Purchases Management,Purchasing Section','refresh.token.expiry']], function () {
      //products
    Route::get('/all/products' , [Products::class,'allproducts']);

    Route::post('/product/retail-price' , [Products::class,'updateRetailPrice']);
    Route::post('/products/paste-suggestions' , [Products::class,'pasteSuggestions']);
    Route::post('/products/sentence-transcription', [Products::class, 'transcribeSaleSentence'])
        ->middleware('check.permission:Sales');
    Route::post('/products/paste-alias' , [Products::class,'storePasteAlias']);
    Route::post('/products/ocr-text' , [Products::class,'ocrText']);
  });

Route::group(['middleware' => ['auth:sanctum','check.permission:General Data,Sales','refresh.token.expiry']], function () {
      Route::get('/person-product-settings', [PersonProductSettingsController::class, 'index']);
      Route::post('/person-product-settings', [PersonProductSettingsController::class, 'store']);
      Route::post('/person-product-settings/delete', [PersonProductSettingsController::class, 'destroy']);
      Route::get('/person/profile', [PersonProfileController::class, 'show']);
      Route::get('/person/profile/product-history', [PersonProfileController::class, 'productHistory']);
});

Route::group(['middleware' => ['auth:sanctum','check.permission:Boxes Section,Daily Boxes,Checks,Sales,Goal Creation','refresh.token.expiry']], function () {

   Route::get('/get/shown/boxes' , [Boxes::class,'getShownBoxes']);

  });

Route::group(['middleware' => ['auth:sanctum','check.permission:General Data,Debts,Checks,Maintenance,Follow-up Section,Goal Creation,Projects and Purchases Management,Sales','refresh.token.expiry']], function () {

    //customers
    Route::get('/all/customers' , [Customers::class,'allCustomers']);
  });

Route::group(['middleware' => ['auth:sanctum','check.permission:General Data,Checks,Debts,Maintenance,Follow-up Section,Goal Creation,Projects and Purchases Management,Purchasing Section,Sales','refresh.token.expiry']], function () {

    //sellers
    Route::get('/all/sellers' , [Customers::class,'allSellers']);
  });

Route::group(['middleware' => ['auth:sanctum','check.permission:Sales','refresh.token.expiry']], function () {

   // deposits
   Route::post('/add/deposit' , [Deposits::class,'store']);
  });

Route::group(['middleware' => ['auth:sanctum','check.permission:Employees View,Employees Edit Basic,Employees Delete,Employees Password Manage,Employees Section,Employee Tasks,Goal Creation','refresh.token.expiry']], function () {
    Route::get('/employees' , [EmployeeDetails::class,'employeesList']);
    Route::get('/employees/suspended' , [EmployeeDetails::class,'suspendedEmployeesList'])
        ->middleware('auth:sanctum', 'refresh.token.expiry', 'check.permission:Employees View,Employees Delete');
    Route::get('/admin/employees/wifi-presence/history' , [EmployeeDetails::class,'wifiPresenceHistory']);

  });

Route::group(['middleware' => ['auth:sanctum','check.permission:Stock,Sales','refresh.token.expiry']], function () {
    Route::get('/get/all/projects' , [Stocks::class,'allProjects']);

  });

// Route::group(['middleware' => ['auth:sanctum','check.permission:General Data,Data Completion','refresh.token.expiry']], function () {
//     Route::post('/edit/person' , [Customers::class,'editPerson']);
//     Route::get('/main/page/incomplete/persons' , [Customers::class,'getIncompletePersons']);

// });
//end mutual

Route::group(['middleware'=>['auth:sanctum','check.permission:Stock,Stock Inventory Settings','refresh.token.expiry']] , function() {
    Route::get('/products/export-csv' , [Stocks::class,'exportProductsCsv']);
    Route::post('/products/images-zip-exports' , [Stocks::class,'startProductsImagesZipExport']);
    Route::get('/products/images-zip-exports' , [Stocks::class,'listProductsImagesZipExports']);
    Route::get('/products/images-zip-exports/latest' , [Stocks::class,'latestProductsImagesZipExport']);
    Route::get('/products/images-zip-exports/{export}' , [Stocks::class,'showProductsImagesZipExport'])->whereNumber('export');
    Route::get('/products/images-zip-exports/{export}/download' , [Stocks::class,'downloadProductsImagesZipExport'])->whereNumber('export');
    Route::delete('/products/images-zip-exports/{export}' , [Stocks::class,'deleteProductsImagesZipExport'])->whereNumber('export');
    Route::post('/products/import-csv/preview' , [Stocks::class,'previewProductsCsvImport']);
    Route::post('/products/import-csv' , [Stocks::class,'importProductsCsv']);
    Route::get('/stock/size-option-presets' , [Stocks::class,'sizeOptionPresets']);
    Route::put('/stock/size-option-presets' , [Stocks::class,'updateSizeOptionPresets']);
    Route::get('/store/sections' , [StoreSectionController::class,'index']);
    Route::post('/store/sections' , [StoreSectionController::class,'store']);
    Route::post('/store/sections/update' , [StoreSectionController::class,'update']);
    Route::post('/store/sections/deactivate' , [StoreSectionController::class,'deactivate']);
    Route::post('/store/sections/delete' , [StoreSectionController::class,'destroy']);
    Route::get('/products/by/location' , [StoreSectionController::class,'productsByLocation']);
    Route::post('/products/location/move' , [StoreSectionController::class,'moveProducts']);
    Route::post('/products/location/swap' , [StoreSectionController::class,'swapProductLocations']);
});

Route::group(['middleware'=>['auth:sanctum','check.permission:Stock,Product Quick Edit','refresh.token.expiry']] , function() {
    Route::get('/products/quick-edit' , [Stocks::class,'quickEditProducts']);
    Route::post('/products/quick-edit/update' , [Stocks::class,'updateQuickEditProduct']);
    Route::post('/products/quick-edit/price' , [Stocks::class,'updateQuickEditProductPrice']);
    Route::post('/products/quick-edit/mark' , [Stocks::class,'markQuickEditProduct']);
});

Route::group(['middleware'=>['auth:sanctum','check.permission:Stock','refresh.token.expiry']] , function() {

    Route::prefix('meta/catalog')->group(function () {
        Route::get('/accounts', [MetaCatalogController::class, 'accounts']);
        Route::get('/sync-sources', [MetaCatalogController::class, 'syncSources']);
        Route::get('/status', [MetaCatalogController::class, 'status']);
        Route::get('/products', [MetaCatalogController::class, 'products']);
        Route::get('/sync-log', [MetaCatalogController::class, 'syncLog']);
        Route::get('/product-sets', [MetaCatalogController::class, 'productSets']);
        Route::post('/sync-hierarchy', [MetaCatalogController::class, 'syncHierarchy']);
        Route::post('/queue-hierarchy-sync', [MetaCatalogController::class, 'queueHierarchySync']);
        Route::post('/products/{id}/sync', [MetaCatalogController::class, 'syncProduct']);
        Route::post('/products/{id}/resync', [MetaCatalogController::class, 'resyncProduct']);
        Route::post('/products/{id}/disable', [MetaCatalogController::class, 'disableProduct']);
        Route::post('/variants/{id}/sync', [MetaCatalogController::class, 'syncVariant']);
        Route::post('/variants/{id}/resync', [MetaCatalogController::class, 'syncVariant']);
        Route::post('/variants/{id}/disable', [MetaCatalogController::class, 'disableVariant']);
        Route::post('/bulk-sync', [MetaCatalogController::class, 'bulkSync']);
        Route::post('/test-product', [MetaCatalogController::class, 'testProduct']);
        Route::get('/settings', [MetaCatalogController::class, 'settings']);
        Route::post('/settings', [MetaCatalogController::class, 'saveSettings']);
    });

    Route::get('/get/products/list' , [Stocks::class,'allProducts']);
    Route::get('/get/deleted/products' , [Stocks::class,'deletedProducts']);
    Route::get('/get/product/size-options' , [Stocks::class,'productSizeOptions']);
    Route::post('/get/product/details' , [Stocks::class,'showProduct']);
    Route::post('/product/sale-status', [\App\Http\Controllers\API\ProductSaleStatusController::class, 'update'])
        ->middleware('check.permission:Stock');
    Route::post('/edit/product' , [Stocks::class,'editProduct']);
    /** إنشاء/تعديل منتج بالحقول الكاملة + صور (مثل صفحة الاختبار): save_scope، وسائط multipart */
    Route::post('/create/product' , [Stocks::class,'createProduct']);
    Route::post('/update/product/full' , [Stocks::class,'updateProductFull']);
    Route::post('/delete/products' , [Stocks::class,'deleteProducts']);
    Route::post('/product/stock/movements' , [ProductStockController::class,'movements']);
    Route::post('/product/inventory/summary' , [ProductStockController::class,'summary']);
    Route::get('/product/stock/negative' , [ProductStockController::class,'negativeStock']);
    Route::get('/product/assembly/recipes' , [ProductAssemblyController::class,'recipes']);
    Route::get('/product/assembly/operations' , [ProductAssemblyController::class,'operations']);
    Route::get('/product/assembly/products' , [ProductAssemblyController::class,'products']);
    Route::post('/product/assembly/execute' , [ProductAssemblyController::class,'assemble']);
    Route::post('/product/assembly/disassemble' , [ProductAssemblyController::class,'disassemble']);
    Route::post('/add/product/to/closeouts' , [Stocks::class,'addProductToCloseout']);
    Route::post('/archive/closeout' , [Stocks::class,'archiveCloseout']);

    Route::get('/get/unarchived/closeouts' , [Stocks::class,'getUnArchivedCloseoutes']);
    Route::get('/get/archived/closeouts' , [Stocks::class,'getArchivedCloseoutes']);

    Route::post('/add/combination' , [Stocks::class,'addCombination']);
    Route::get('/get/all/combinations' , [Stocks::class,'getCombinations']);

    Route::get('/offer/packages' , [OfferPackageController::class,'index']);
    Route::get('/offer/packages/show' , [OfferPackageController::class,'show']);
    Route::post('/offer/packages' , [OfferPackageController::class,'store']);
    Route::post('/offer/packages/update' , [OfferPackageController::class,'update']);
    Route::post('/offer/packages/delete' , [OfferPackageController::class,'destroy']);


    Route::post('/search/products/by/name' , [Stocks::class,'searchProduct']);

    Route::get('/product/tags' , [ProductTagController::class,'index']);
    Route::post('/product/tags' , [ProductTagController::class,'store']);
    Route::post('/product/tags/update' , [ProductTagController::class,'update']);
    Route::post('/product/tags/deactivate' , [ProductTagController::class,'deactivate']);
    Route::post('/product/tags/attach' , [ProductTagController::class,'attach']);
    Route::post('/product/tags/detach' , [ProductTagController::class,'detach']);
    Route::get('/products/by/tag' , [ProductTagController::class,'productsByTag']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Adjust Stock','refresh.token.expiry']] , function() {
    Route::post('/product/stock/adjust' , [ProductStockController::class,'adjust']);
});

Route::group(['middleware'=>['auth:sanctum','check.permission:Adjust Inventory Cost','refresh.token.expiry']] , function() {
    Route::post('/product/inventory/revalue' , [ProductStockController::class,'revalue']);
    Route::post('/product/inventory/initialize-cost' , [ProductStockController::class,'initializeCost']);
    Route::get('/product/inventory/missing-sales-cost' , [ProductStockController::class,'missingSalesCostPreview']);
    Route::post('/product/inventory/initialize-sales-cost' , [ProductStockController::class,'initializeSalesCost']);
    // Legacy URI retained as a compatibility alias; it now creates an audited revaluation.
    Route::post('/product/cost-price' , [ProductStockController::class,'revalue']);
});

Route::group(['middleware'=>['auth:sanctum','check.permission:Manage Purchases,Purchasing Section','refresh.token.expiry']] , function() {
      //bills
    Route::post('/add/bill' , [Bills::class,'createBill']);
    Route::get('/purchase/products/quick-create-options' , [Bills::class,'purchaseProductOptions']);
    Route::post('/purchase/products/quick-create' , [Bills::class,'quickCreateProduct']);
    Route::post('/purchase/products/variants' , [Bills::class,'createPurchaseVariant']);
    Route::post('/purchase/products/create-full' , [Stocks::class,'createPurchaseProduct']);
    Route::post('/purchase/receive' , [Bills::class,'receivePurchase']);
    Route::post('/purchase/update-draft' , [Bills::class,'updateDraftPurchase']);
    Route::post('/purchase/delete-draft' , [Bills::class,'deleteDraftPurchase']);
    Route::post('/purchase/purge' , [Bills::class,'purgePurchaseInvoice'])
        ->middleware('check.permission:Delete Purchase Invoices');
    Route::post('/purchase/finalize' , [Bills::class,'finalizePurchase']);
    Route::post('/purchase/payment' , [Bills::class,'payPurchase']);
    Route::post('/purchase/account/payment' , [Bills::class,'paySupplierAccount']);
    Route::get('/purchase/account/open-bills' , [Bills::class,'purchaseAccountOpenBills']);
    Route::post('/purchase/attachments' , [Bills::class,'uploadPurchaseAttachment']);
    Route::post('/purchase/amanat/purchase' , [Bills::class,'purchaseAmanat']);
    Route::post('/purchase/amanat/return' , [Bills::class,'returnAmanat']);
    Route::post('/purchase/issue/resolve' , [Bills::class,'resolvePurchaseIssue']);
    Route::get('/purchase/timeline' , [Bills::class,'purchaseTimeline']);
    Route::get('/purchase/price-intelligence' , [Bills::class,'purchasePriceIntelligence']);
    Route::get('/purchase/amanat' , [Bills::class,'purchaseAmanatIndex']);
    Route::get('/purchase/discrepancies' , [Bills::class,'purchaseDiscrepanciesIndex']);
    Route::get('/unfinished/bills' , [Bills::class,'getUnfinishedBills']);
    Route::post('/change/product/status' , [Bills::class,'changeProductStatus']);
    Route::post('/get/bill/details' , [Bills::class,'getBillDetails']);
    Route::get('/unmatched/bills' , [Bills::class,'getUnmatchedBills']);
    Route::get('/securities/bills' , [Bills::class,'getSecuritiesBills']);
    Route::get('/finished/bills' , [Bills::class,'getFinishedBills']);
    Route::get('/archived/bills' , [Bills::class,'getArchivedBills']);
    Route::post('/deliver/one/product' , [Bills::class,'deliverOneProduct']);
    Route::post('/purchase/extra/products' , [Bills::class,'purchaseExtraProducts']);
    Route::post('/purchase/new/price' , [Bills::class,'purchaseProdcutsNewPrice']);
    Route::post('/cancel/bill' , [Bills::class,'cancelBill']);
    Route::post('/deliver/whole/bill' , [Bills::class,'deliverBill']);
    Route::post('/bill/report' , [Bills::class,'downloadBill']);



    Route::post('/add/quantity/bill' , [Bills::class,'createBillQuantity']);
   
    // Purchase returns workflow
    Route::get('/purchase/returns', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'index']);
    Route::post('/purchase/returns', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'store']);
    Route::get('/purchase/returns/returnable-bills', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'returnableBills']);
    Route::get('/purchase/returns/direct-options', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'directOptions']);
    Route::get('/purchase/returns/bills/{bill}/available-items', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'availableItems']);
    Route::get('/purchase/returns/{purchaseReturn}', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'show']);
    Route::put('/purchase/returns/{purchaseReturn}', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'update']);
    Route::delete('/purchase/returns/{purchaseReturn}', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'destroy']);
    Route::post('/purchase/returns/{purchaseReturn}/confirm', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'confirm']);
    Route::post('/purchase/returns/{purchaseReturn}/deliver', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'deliver']);
    Route::post('/purchase/returns/{purchaseReturn}/settle', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'settle']);
    Route::post('/purchase/returns/{purchaseReturn}/cancel', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'cancel']);
    Route::post('/purchase/returns/{purchaseReturn}/attachments', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'uploadAttachments']);
    Route::get('/purchase/returns/{purchaseReturn}/print', [\App\Http\Controllers\API\PurchaseReturnsController::class, 'print']);

});

Route::group(['middleware'=>['auth:sanctum','check.permission:Messages Section','refresh.token.expiry']] , function() {
    // Social Center — unified inbox for WhatsApp, Facebook, and Instagram.
    Route::get('/social/dashboard', [SocialCenterController::class, 'dashboard']);
    Route::get('/social/products', [WhatsAppController::class, 'products']);
    Route::get('/social/link-preview', [SocialCenterController::class, 'linkPreview'])
        ->middleware('throttle:30,1');
    Route::get('/social/conversations', [SocialCenterController::class, 'conversations']);
    Route::get('/social/conversations/{channel}/{id}', [SocialCenterController::class, 'showConversation'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber('id');
    Route::post('/social/conversations/{channel}/{id}/send', [SocialCenterController::class, 'sendToConversation'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber('id')
        ->middleware('throttle:20,1');
    Route::post('/social/conversations/{channel}/{id}/send-media', [SocialCenterController::class, 'sendMediaToConversation'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber('id')
        ->middleware('throttle:10,1');
    Route::post('/social/conversations/{channel}/{id}/send-products', [SocialCenterController::class, 'sendProductsToConversation'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber('id')
        ->middleware('throttle:10,1');
    Route::post('/social/conversations/whatsapp/{id}/messages/{messageId}/prepare-commerce', [SocialCenterController::class, 'prepareWhatsAppCommerceDraft'])
        ->whereNumber(['id', 'messageId'])
        ->middleware('throttle:10,1');
    Route::post('/social/conversations/{channel}/{id}/messages/{messageId}/resend', [SocialCenterController::class, 'resendMessage'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber(['id', 'messageId'])
        ->middleware('throttle:20,1');
    Route::post('/social/conversations/{channel}/{id}/messages/{messageId}/action', [SocialCenterController::class, 'messageAction'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber(['id', 'messageId']);
    Route::post('/social/conversations/{channel}/{id}/messages/{messageId}/forward', [SocialCenterController::class, 'forwardMessage'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber(['id', 'messageId'])
        ->middleware('throttle:20,1');
    Route::post('/social/conversations/{channel}/{id}/assign', [SocialCenterController::class, 'assignConversation'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber('id');
    Route::post('/social/conversations/{channel}/{id}/tags', [SocialCenterController::class, 'updateTags'])
        ->whereIn('channel', ['whatsapp', 'facebook', 'instagram'])
        ->whereNumber('id');

    // WhatsApp-specific tools kept for QR, templates, product sharing, media, and compatibility.
    Route::get('/whatsapp/dashboard', [WhatsAppController::class, 'dashboard'])->middleware('check.permission:Social Center WhatsApp');
    Route::get('/whatsapp/conversations', [WhatsAppController::class, 'conversations'])->middleware('check.permission:Social Center WhatsApp');
    Route::get('/whatsapp/conversations/{id}', [WhatsAppController::class, 'showConversation'])->whereNumber('id')->middleware('check.permission:Social Center WhatsApp');
    Route::post('/whatsapp/conversations/{id}/send', [WhatsAppController::class, 'sendToConversation'])->whereNumber('id')->middleware(['check.permission:Social Center WhatsApp', 'throttle:20,1']);
    Route::post('/whatsapp/conversations/{id}/request-continuation', [WhatsAppController::class, 'requestContinuation'])->whereNumber('id')->middleware(['check.permission:Social Center WhatsApp', 'throttle:5,1']);
    Route::post('/whatsapp/conversations/{id}/send-media', [WhatsAppController::class, 'sendMediaToConversation'])->whereNumber('id')->middleware(['check.permission:Social Center WhatsApp', 'throttle:10,1']);
    Route::post('/whatsapp/conversations/{id}/typing', [WhatsAppController::class, 'typing'])->whereNumber('id')->middleware(['check.permission:Social Center WhatsApp', 'throttle:12,1']);
    Route::get('/whatsapp/products', [WhatsAppController::class, 'products'])->middleware('check.permission:Social Center WhatsApp');
    Route::post('/whatsapp/conversations/{id}/send-products', [WhatsAppController::class, 'sendProducts'])->whereNumber('id')->middleware(['check.permission:Social Center WhatsApp', 'throttle:10,1']);
    Route::delete('/whatsapp/conversations/{id}/messages/{messageId}', [WhatsAppController::class, 'hideMessage'])->whereNumber(['id', 'messageId'])->middleware('check.permission:Social Center WhatsApp');
    Route::post('/whatsapp/conversations/{id}/link-person', [WhatsAppController::class, 'linkPerson'])->whereNumber('id')->middleware('check.permission:Social Center WhatsApp');
    Route::get('/whatsapp/messages/{id}/media', [WhatsAppController::class, 'media'])->whereNumber('id')->middleware('check.permission:Social Center WhatsApp');
    Route::get('/whatsapp/qr', [WhatsAppController::class, 'qr'])->middleware('check.permission:Social Center WhatsApp');
    Route::get('/whatsapp/qr/a4', [WhatsAppController::class, 'qrA4'])->middleware('check.permission:Social Center WhatsApp');
    Route::post('/whatsapp/send-text', [WhatsAppController::class, 'sendText'])->middleware(['check.permission:Social Center WhatsApp', 'throttle:20,1']);
    Route::post('/whatsapp/send-template', [WhatsAppController::class, 'sendTemplate'])->middleware(['check.permission:Social Center WhatsApp', 'throttle:20,1']);
    Route::get('/whatsapp/messages', [WhatsAppController::class, 'messages'])->middleware('check.permission:Social Center WhatsApp');
    Route::get('/whatsapp/templates', [WhatsAppTemplateController::class, 'index'])->middleware('check.permission:Social Center WhatsApp');
    Route::post('/whatsapp/templates', [WhatsAppTemplateController::class, 'store'])->middleware('check.permission:Social Center WhatsApp');
    Route::put('/whatsapp/templates/{id}', [WhatsAppTemplateController::class, 'update'])->whereNumber('id')->middleware('check.permission:Social Center WhatsApp');
    Route::delete('/whatsapp/templates/{id}', [WhatsAppTemplateController::class, 'destroy'])->whereNumber('id')->middleware('check.permission:Social Center WhatsApp');
    Route::get('/whatsapp/settings', [WhatsAppSettingsController::class, 'show']);
    Route::post('/whatsapp/settings', [WhatsAppSettingsController::class, 'store']);
    Route::post('/whatsapp/settings/employees', [WhatsAppSettingsController::class, 'updateEmployees']);
    Route::post('/whatsapp/test-message', [WhatsAppController::class, 'testMessage'])->middleware(['check.permission:Social Center WhatsApp', 'throttle:10,1']);
});

// admin routes
Route::group(['middleware'=>['auth:sanctum','admin','refresh.token.expiry']] , function() {






    //product dev
    Route::get('/get/all/product/developments' , [ProductDevelopmentApi::class,'allProDevs']);
    Route::post('/update/product/development/step' , [ProductDevelopmentApi::class,'updateDev']);
    Route::post('/create/product/development' , [ProductDevelopmentApi::class,'create']);
    Route::post('/show/product/development' , [ProductDevelopmentApi::class,'showProDev']);
    Route::post('/delete/product/development' , [ProductDevelopmentApi::class,'deleteDev']);


  // reports
    Route::get('/admin/accounting-reports/sales', \App\Http\Controllers\API\SalesAccountingReportController::class);
    Route::get('/admin/accounting-reports/sales-profit', [\App\Http\Controllers\API\FinancialAccountingReportController::class, 'salesProfit']);
    Route::get('/admin/accounting-reports/account-statement/people', [\App\Http\Controllers\API\FinancialAccountingReportController::class, 'accountStatementPeople']);
    Route::get('/admin/accounting-reports/account-statement', [\App\Http\Controllers\API\FinancialAccountingReportController::class, 'accountStatement']);
    Route::get('/admin/accounting-reports/sales-purchases-expenses', [\App\Http\Controllers\API\FinancialAccountingReportController::class, 'salesPurchasesExpenses']);
    Route::get('/admin/accounting-reports/{type}', [\App\Http\Controllers\API\FinancialAccountingReportController::class, 'report'])->whereIn('type', ['expenses', 'expenses-summary', 'income']);
    Route::get('/admin/accounting-reports/movement/{kind}/{id}', [\App\Http\Controllers\API\FinancialAccountingReportController::class, 'detail'])->whereIn('kind', ['journal', 'expense', 'project', 'depreciation'])->whereNumber('id');
    Route::get('/get/all/report/information' , [Reports::class,'mainData']);
    Route::post('/get/reprot/by/type' , [Reports::class,'getReport']);
    Route::get('/admin/reports/sales' , [Reports::class,'salesReport']);
    Route::get('/admin/reports/analytics' , [Reports::class,'analyticsDashboard']);
    Route::get('/admin/reports/data' , [Reports::class,'reportData']);
    Route::get('/admin/reports/people' , [Reports::class,'reportPeople']);

    Route::prefix('admin/accounting')->group(function () {
        Route::get('/accounts', [AccountingController::class, 'accounts']);
        Route::post('/accounts', [AccountingController::class, 'storeAccount']);
        Route::put('/accounts/{id}', [AccountingController::class, 'updateAccount'])->whereNumber('id');
        Route::get('/periods', [AccountingController::class, 'periods']);
        Route::post('/periods', [AccountingController::class, 'storePeriod']);
        Route::post('/periods/{id}/close', [AccountingController::class, 'closePeriod'])->whereNumber('id');
        Route::post('/journal', [AccountingController::class, 'postManualJournal']);
        Route::get('/journal', [AccountingController::class, 'journal']);
        Route::post('/journal/{id}/reverse', [AccountingController::class, 'reverseJournal'])->whereNumber('id');
        Route::get('/trial-balance', [AccountingController::class, 'trialBalance']);
        Route::get('/general-ledger', [AccountingController::class, 'generalLedger']);
        Route::get('/income-statement', [AccountingController::class, 'incomeStatement']);
        Route::get('/balance-sheet', [AccountingController::class, 'balanceSheet']);
        Route::get('/cash-flow', [AccountingController::class, 'cashFlow']);
        Route::get('/aging', [AccountingController::class, 'aging']);
        Route::get('/quality', [AccountingController::class, 'quality']);
        Route::get('/reconciliation', [AccountingController::class, 'reconciliation']);
    });








  //  // orders
  //  Route::get('/all/orders' , [Orders::class,'allOrders']);

  //  //invoices
  //  Route::get('/all/invoices' , [Invoices::class,'allInvoices']);



   // partnerships
   Route::post('/add/partnership' , [Partnerships::class,'createPartnership']);
   Route::get('/ongoing/partnerships' , [Partnerships::class,'getOngoingPartnerships']);
   Route::get('/completed/partnerships' , [Partnerships::class,'getCompletedPartnerships']);
   Route::post('/show/partnership' , [Partnerships::class,'showPartnership']);
   Route::post('/edit/partnership' , [Partnerships::class,'editPartnership']);








   // draws
   Route::post('/add/draw' , [Draws::class,'store']);
   //logs
      Route::get('/all/logs' , [Logs::class,'getAllLogs']);
      Route::get('/activity/summary' , [Logs::class,'activitySummary']);
      Route::post('/cancel/log' , [Logs::class,'cancelLog']);
      Route::post('/show/log' , [Logs::class,'showLog']);
      Route::get('/admin/home/page/data' , [Logs::class,'homeData']);

    Route::get('/admin/notifications', [AdminNotificationCenterController::class, 'index']);
    Route::get('/admin/notifications/unread-count', [AdminNotificationCenterController::class, 'unreadCount']);
    Route::post('/admin/notifications/mark-all-read', [AdminNotificationCenterController::class, 'markAllRead']);
    Route::post('/admin/notifications/{id}/read', [AdminNotificationCenterController::class, 'markRead']);
    Route::delete('/admin/notifications/{id}', [AdminNotificationCenterController::class, 'destroy']);
    Route::post('/admin/notifications/{id}/delivery-event', [AdminNotificationCenterController::class, 'deliveryEvent']);
    Route::post('/admin/notifications/{id}/retry', [AdminNotificationCenterController::class, 'retryDelivery']);
    Route::post('/admin/device-token', [AdminNotificationCenterController::class, 'storeDeviceToken']);
    Route::delete('/admin/device-token', [AdminNotificationCenterController::class, 'destroyDeviceToken']);
    Route::get('/admin/notification-catalog', [AdminNotificationSettingsController::class, 'catalog']);
    Route::get('/admin/notification-policies', [AdminNotificationSettingsController::class, 'policies']);
    Route::put('/admin/notification-policies/{type}', [AdminNotificationSettingsController::class, 'updatePolicy']);
    Route::post('/admin/notification-policies/{type}/reset', [AdminNotificationSettingsController::class, 'resetPolicy']);
    Route::get('/admin/notification-templates', [AdminNotificationSettingsController::class, 'templates']);
    Route::put('/admin/notification-templates/{type}', [AdminNotificationSettingsController::class, 'updateTemplate']);
    Route::get('/admin/notification-sounds', [AdminNotificationSettingsController::class, 'sounds']);
    Route::post('/admin/notification-sounds', [AdminNotificationSettingsController::class, 'storeSound']);
    Route::put('/admin/notification-sounds/{sound}', [AdminNotificationSettingsController::class, 'updateSound']);
    Route::delete('/admin/notification-sounds/{sound}', [AdminNotificationSettingsController::class, 'destroySound']);
    Route::get('/admin/notification-sounds/{sound}/file', [AdminNotificationSettingsController::class, 'soundFile']);
    Route::get('/admin/notification-sounds-manifest', [AdminNotificationSettingsController::class, 'soundManifest']);
    Route::post('/admin/notification-device-sounds/sync', [AdminNotificationSettingsController::class, 'syncDeviceSounds']);
    Route::get('/admin/notification-devices', [AdminNotificationSettingsController::class, 'devices']);
    Route::get('/admin/notification-deliveries', [AdminNotificationSettingsController::class, 'deliveries']);
    Route::post('/admin/notification-deliveries/{attempt}/retry', [AdminNotificationSettingsController::class, 'retryDelivery']);
    Route::get('/admin/notification-audience-options', [AdminNotificationSettingsController::class, 'audienceOptions']);
    Route::get('/admin/notification-employee-options', [AdminNotificationSettingsController::class, 'employeeAudienceOptions']);
    Route::post('/admin/notifications/manual-employees', [AdminNotificationSettingsController::class, 'sendManualEmployeeNotification'])
        ->middleware('throttle:10,1');
    Route::get('/admin/notification-audits', [AdminNotificationSettingsController::class, 'audits']);
    Route::get('/admin/password-reset-codes', [AdminPasswordResetCodeController::class, 'index']);

    Route::get('/admin/cron-job-logs', [\App\Http\Controllers\API\CronJobLogController::class, 'index']);
    Route::get('/admin/cron-job-logs/{id}', [\App\Http\Controllers\API\CronJobLogController::class, 'show']);
    Route::get('/admin/database-backups', [DatabaseBackupController::class, 'index']);
    Route::get('/admin/database-backups/{filename}/download', [DatabaseBackupController::class, 'download'])
        ->where('filename', '[^/]+');

    Route::get('/admin/employee-suggestions', [EmployeeSuggestionsController::class, 'adminIndex']);
    Route::put('/admin/employee-suggestions/{suggestion}', [EmployeeSuggestionsController::class, 'update'])
        ->whereNumber('suggestion');

    Route::post('/admin/impersonate-employee/{employeeId}', [\App\Http\Controllers\API\AdminImpersonationController::class, 'impersonate']);

    Route::get('/admin/users', [\App\Http\Controllers\API\AdminUsersController::class, 'index']);
    Route::get('/admin/users/{id}/sections', [\App\Http\Controllers\API\AdminSectionPermissionsController::class, 'show'])->whereNumber('id');
    Route::put('/admin/users/{id}/sections', [\App\Http\Controllers\API\AdminSectionPermissionsController::class, 'update'])->whereNumber('id');
    Route::post('/admin/users', [\App\Http\Controllers\API\AdminUsersController::class, 'store']);
    Route::post('/admin/users/{id}/edit', [\App\Http\Controllers\API\AdminUsersController::class, 'update'])->whereNumber('id');
    Route::post('/admin/users/{id}/development-role', [\App\Http\Controllers\API\AdminUsersController::class, 'updateDevelopmentRole'])->whereNumber('id');
    Route::post('/admin/users/{id}/delete', [\App\Http\Controllers\API\AdminUsersController::class, 'destroy'])->whereNumber('id');
    Route::post('/admin/users/{id}/toggle-block', [\App\Http\Controllers\API\AdminUsersController::class, 'toggleBlock'])->whereNumber('id');

    Route::get('/admin/app-development/metadata', [AppDevelopmentTaskController::class, 'metadata']);
    Route::get('/admin/app-development/tasks', [AppDevelopmentTaskController::class, 'index']);
    Route::post('/admin/app-development/tasks', [AppDevelopmentTaskController::class, 'store']);
    Route::get('/admin/app-development/tasks/{id}', [AppDevelopmentTaskController::class, 'show'])->whereNumber('id');
    Route::post('/admin/app-development/tasks/{id}', [AppDevelopmentTaskController::class, 'update'])->whereNumber('id');
    Route::post('/admin/app-development/tasks/{id}/status', [AppDevelopmentTaskController::class, 'updateStatus'])->whereNumber('id');
    Route::post('/admin/app-development/tasks/{id}/messages', [AppDevelopmentTaskController::class, 'storeMessage'])->whereNumber('id');
    Route::post('/admin/app-development/tasks/{id}/messages/{messageId}/reaction', [AppDevelopmentTaskController::class, 'reactToMessage'])
        ->whereNumber('id')
        ->whereNumber('messageId');

    Route::get('/app/settings', [AppSettingsController::class, 'show']);
    Route::put('/app/settings', [AppSettingsController::class, 'update']);
    Route::get('/app/version-report', [AppVersionController::class, 'report']);

    // Attendance settings (QR/Fingerprint)
    Route::get('/admin/settings/attendance', [AdminAttendanceSettingsController::class, 'show']);
    Route::post('/admin/settings/attendance', [AdminAttendanceSettingsController::class, 'update']);

    // Attendance devices (fingerprint)
    Route::get('/admin/attendance-devices', [AdminAttendanceDevicesController::class, 'index']);
    Route::post('/admin/attendance-devices', [AdminAttendanceDevicesController::class, 'store']);
    Route::put('/admin/attendance-devices/{id}', [AdminAttendanceDevicesController::class, 'update'])->whereNumber('id');
    Route::delete('/admin/attendance-devices/{id}', [AdminAttendanceDevicesController::class, 'destroy'])->whereNumber('id');
    Route::post('/admin/attendance-devices/{id}/test-connection', [AdminAttendanceDevicesController::class, 'testConnection'])->whereNumber('id');
    Route::post('/admin/attendance-devices/{id}/sync-users', [AdminFingerprintDevicesController::class, 'syncUsers'])->whereNumber('id');
    Route::post('/admin/attendance-devices/{id}/sync-logs', [AdminFingerprintDevicesController::class, 'syncLogs'])->whereNumber('id');
    Route::get('/admin/attendance-devices/{id}/users', [AdminFingerprintDevicesController::class, 'users'])->whereNumber('id');
    Route::get('/admin/attendance-devices/{id}/logs', [AdminFingerprintDevicesController::class, 'logs'])->whereNumber('id');
    Route::get('/admin/fingerprint/activity-log', [AdminFingerprintDevicesController::class, 'activityLog']);

    // Fingerprint device users mapping
    Route::get('/admin/fingerprint/users', [AdminFingerprintUsersController::class, 'index']);
    Route::post('/admin/fingerprint/users/{deviceUserId}/link', [AdminFingerprintUsersController::class, 'link']);
    Route::post('/admin/fingerprint/users/{deviceUserId}/unlink', [AdminFingerprintUsersController::class, 'unlink']);

});

   Route::group(['middleware'=>['auth:sanctum','refresh.token.expiry']] , function() {
    Route::get('/support/conversations', [SupportConversationController::class, 'index']);
    Route::post('/support/conversations', [SupportConversationController::class, 'store']);
    Route::get('/support/conversations/unread-count', [SupportConversationController::class, 'unreadCount']);
    Route::get('/support/conversations/{conversation}', [SupportConversationController::class, 'show'])
        ->whereNumber('conversation');
    Route::post('/support/conversations/{conversation}/messages', [SupportConversationController::class, 'sendMessage'])
        ->whereNumber('conversation');
    Route::post('/support/conversations/{conversation}/messages/{message}/reaction', [SupportConversationController::class, 'reactToMessage'])
        ->whereNumber('conversation')
        ->whereNumber('message');
    Route::post('/support/conversations/{conversation}/read', [SupportConversationController::class, 'markRead'])
        ->whereNumber('conversation');
    Route::post('/support/conversations/{conversation}/typing', [SupportConversationController::class, 'typing'])
        ->whereNumber('conversation')
        ->middleware('throttle:120,1');
    Route::post('/support/conversations/{conversation}/presence', [SupportConversationController::class, 'presence'])
        ->whereNumber('conversation')
        ->middleware('throttle:120,1');
    Route::put('/support/conversations/{conversation}/status', [SupportConversationController::class, 'updateStatus'])
        ->whereNumber('conversation');
});

   Route::post('/send/notification' , [Notifications::class,'pushNotification']);



   Route::group(['middleware'=>['auth:sanctum','employee','refresh.token.expiry']] , function() {
  
   Route::post('/order/by/employee' , [EmployeeOrders::class,'create']);
      //QR attendence
    Route::post('/qr-scan', [AttendanceController::class, 'scanQr']);

    // employee home page
    Route::get('/employee/home/data', [EmployeeData::class, 'getEmployeeData']);
    Route::get('/employee/performance', [EmployeePerformanceController::class, 'show']);
    Route::post('/employee/wifi-presence', [EmployeeDetails::class, 'updateWifiPresence']);
    Route::get('/employee/my/attendance/history', [EmployeeDetails::class, 'employeeMyAttendanceHistory']);
    Route::get('/employee/attendance-corrections', [\App\Http\Controllers\API\EmployeeAttendanceCorrectionController::class, 'mine']);
    Route::post('/employee/attendance-corrections', [\App\Http\Controllers\API\EmployeeAttendanceCorrectionController::class, 'store']);
    Route::get('/get/attendance/details', [EmployeeData::class, 'attendanceReport']);

    Route::get('/employee/notifications', [\App\Http\Controllers\API\EmployeeNotificationCenterController::class, 'index']);
    Route::get('/employee/payroll/receipts/pending', [SalaryPayrollController::class, 'pendingReceipts']);
    Route::get('/employee/payroll/receipts', [SalaryPayrollController::class, 'myReceipts']);
    Route::get('/employee/payroll/receipts/{item}', [SalaryPayrollController::class, 'employeeReceipt'])->whereNumber('item');
    Route::post('/employee/payroll/receipts/{item}/acknowledge', [SalaryPayrollController::class, 'acknowledge'])->whereNumber('item');
    Route::post('/employee/payroll/receipts/{item}/dispute', [SalaryPayrollController::class, 'dispute'])->whereNumber('item');
    Route::get('/employee/signatures', [EmployeeSignatureController::class, 'index']);
    Route::post('/employee/signatures', [EmployeeSignatureController::class, 'store']);
    Route::patch('/employee/signatures/{signature}', [EmployeeSignatureController::class, 'update'])->whereNumber('signature');
    Route::delete('/employee/signatures/{signature}', [EmployeeSignatureController::class, 'destroy'])->whereNumber('signature');
    Route::get('/employee/notifications/unread-count', [\App\Http\Controllers\API\EmployeeNotificationCenterController::class, 'unreadCount']);
    Route::post('/employee/notifications/mark-all-read', [\App\Http\Controllers\API\EmployeeNotificationCenterController::class, 'markAllRead']);
    Route::post('/employee/notifications/{id}/read', [\App\Http\Controllers\API\EmployeeNotificationCenterController::class, 'markRead']);
    Route::delete('/employee/notifications/{id}', [\App\Http\Controllers\API\EmployeeNotificationCenterController::class, 'destroy']);

    Route::get('/employee/reminders', [EmployeeRemindersController::class, 'employeeIndex']);
    Route::post('/employee/reminders/{occurrence}/done', [EmployeeRemindersController::class, 'markDone'])
        ->whereNumber('occurrence');
    Route::post('/employee/reminders/{occurrence}/snooze', [EmployeeRemindersController::class, 'snooze'])
        ->whereNumber('occurrence');

    Route::get('/employee/suggestions', [EmployeeSuggestionsController::class, 'employeeIndex']);
    Route::post('/employee/suggestions', [EmployeeSuggestionsController::class, 'store']);
    Route::put('/employee/suggestions/{suggestion}', [EmployeeSuggestionsController::class, 'employeeUpdate'])
        ->whereNumber('suggestion');
    Route::delete('/employee/suggestions/{suggestion}', [EmployeeSuggestionsController::class, 'employeeDestroy'])
        ->whereNumber('suggestion');

    // employee tasks
    Route::post('/employee/edit/employee/task/images', [EmployeeOwnTasks::class, 'editEmployeeTasksImages']);
    Route::post('/employee/edit/occurrence/task/images', [EmployeeOwnTasks::class, 'editOccurrenceTaskImages']);
    Route::post('/employee/edit/employee/sub/task/images', [EmployeeOwnTasks::class, 'editEmployeeSubTasksImages']);
    Route::post('/employee/edit/occurrence/sub/task/images', [EmployeeOwnTasks::class, 'editOccurrenceSubtaskImages']);

    // employee orders
    Route::post('/employee/add/overtime/order', [OrdersAPI::class, 'createOverTimeOrder']);
    Route::post('/employee/add/loan/order', [OrdersAPI::class, 'createLoanOrder']);
    Route::get('/employee/orders', [OrdersAPI::class, 'getMyOrders']);

    //employee tasks // mw for checking if the subtask belongs to the employee requesting the route
    Route::post('/change/sub/employee/task/to/completed' ,
     [EmployeeTasks::class,'changeSubTaskToCompleted']);
    Route::post('/change/sub/employee/occurrence/task/to/completed',
     [EmployeeTaskOperationsController::class, 'completeOccurrenceSubtask'])
    ;
    Route::post('/change/sub/employee/task/to/pending',
     [EmployeeTasks::class, 'undoSubTaskCompletion']);
    Route::post('/change/sub/employee/occurrence/task/to/pending',
     [EmployeeTaskOperationsController::class, 'undoOccurrenceSubtaskCompletion']);
    Route::post('/change/sub/employee/task/to/rejected' ,
     [EmployeeTasks::class,'rejectSubTask']);
    Route::post('/change/sub/employee/occurrence/task/to/rejected',
     [EmployeeTaskOperationsController::class, 'rejectOccurrenceSubtask']);

    Route::post('/employee/task/start', [EmployeeTaskOperationsController::class, 'startTask']);
    Route::post('/employee/task/submit', [EmployeeTaskOperationsController::class, 'submitTask']);

});


   Route::group(['middleware'=>['auth:sanctum','refresh.token.expiry']] , function() {
        Route::post('/show/employee/task' , [EmployeeTasks::class,'showEmployeeTaskDetails'])
        ->middleware('check.self.owner.or.permission:employeeTask,employee_task_id,Employee Tasks');
    
        Route::post('/change/employee/task/to/completed' , [EmployeeTasks::class,'changeEmployeeTaskToCompleted'])
        ->middleware('check.self.owner.or.permission:employeeTask,employee_task_id,Employee Tasks');
        
          //payment and receive
      Route::post('/add/transaction' , [PaymentAndRecieve::class,'handlePayment']);

   });



    Route::get('/get/all/subcategories' , [Stocks::class,'allSubCategories']);
    Route::get('/get/all/categories' , [Stocks::class,'allCategories']);

    // Category & SubCategory management (admin CRUD)
    Route::get('/admin/categories',                         [CategoryController::class, 'getAllCategories']);
    Route::post('/admin/category/store',                    [CategoryController::class, 'storeCategory']);
    Route::post('/admin/category/update',                   [CategoryController::class, 'updateCategory']);
    Route::post('/admin/category/toggle-status',            [CategoryController::class, 'toggleCategoryStatus']);
    Route::post('/admin/subcategories/by-category',         [CategoryController::class, 'getSubCategoriesByCategory']);
    Route::post('/admin/subcategory/store',                 [CategoryController::class, 'storeSubCategory']);
    Route::post('/admin/subcategory/update',                [CategoryController::class, 'updateSubCategory']);
    Route::post('/admin/subcategory/toggle-status',         [CategoryController::class, 'toggleSubCategoryStatus']);

/*
|--------------------------------------------------------------------------
| Online Store Admin boundary
|--------------------------------------------------------------------------
|
| Phase 2 establishes the authenticated prefix and permission hooks only.
| Resource routes are added by their later user-story tasks inside the
| matching permission group; no legacy Store route is moved or replaced.
|
*/
Route::prefix('online-store')
    ->name('online-store.')
    ->middleware(['auth:sanctum', 'refresh.token.expiry'])
    ->group(function () {
        Route::get('/listings', [OnlineStoreListingController::class, 'index'])->name('listings.index');
        Route::post('/listings', [OnlineStoreListingController::class, 'store'])->name('listings.store');
        Route::get('/listings/{listing}', [OnlineStoreListingController::class, 'show'])->name('listings.show');
        Route::patch('/listings/{listing}', [OnlineStoreListingController::class, 'update'])->name('listings.update');
        Route::post('/listings/{listing}/transition', [OnlineStoreListingController::class, 'transition'])->name('listings.transition');
        Route::get('/products/{product}/store-readiness', [OnlineStoreListingController::class, 'readiness'])->name('products.readiness');
        Route::get('/listings/{listing}/media', [OnlineStoreListingMediaController::class, 'show'])->name('listings.media.show');
        Route::post('/listings/{listing}/media/initialize', [OnlineStoreListingMediaController::class, 'initialize'])->name('listings.media.initialize');
        Route::put('/listings/{listing}/media', [OnlineStoreListingMediaController::class, 'replace'])->name('listings.media.replace');
        Route::get('/categories', [OnlineStoreContentController::class, 'categories'])->name('categories.index');
        Route::post('/categories', [OnlineStoreContentController::class, 'storeCategory'])->name('categories.store');
        Route::post('/categories/reorder', [OnlineStoreContentController::class, 'reorderCategories'])->name('categories.reorder');
        Route::get('/categories/{category}', [OnlineStoreContentController::class, 'category'])->name('categories.show');
        Route::patch('/categories/{category}', [OnlineStoreContentController::class, 'updateCategory'])->name('categories.update');
        Route::delete('/categories/{category}', [OnlineStoreContentController::class, 'deleteCategory'])->name('categories.destroy');
        Route::put('/categories/{category}/listings', [OnlineStoreContentController::class, 'replaceCategoryListings'])->name('categories.listings.replace');
        Route::get('/home-sections', [OnlineStoreContentController::class, 'sections'])->name('home-sections.index');
        Route::post('/home-sections', [OnlineStoreContentController::class, 'storeSection'])->name('home-sections.store');
        Route::post('/home-sections/reorder', [OnlineStoreContentController::class, 'reorderSections'])->name('home-sections.reorder');
        Route::get('/home-sections/{section}', [OnlineStoreContentController::class, 'section'])->name('home-sections.show');
        Route::patch('/home-sections/{section}', [OnlineStoreContentController::class, 'updateSection'])->name('home-sections.update');
        Route::delete('/home-sections/{section}', [OnlineStoreContentController::class, 'deleteSection'])->name('home-sections.destroy');
        Route::put('/home-sections/{section}/items', [OnlineStoreContentController::class, 'replaceSectionItems'])->name('home-sections.items.replace');
        Route::post('/content-images', [OnlineStoreContentMediaController::class, 'store'])->name('content-images.store');
        Route::post('/product-images', [OnlineStoreContentMediaController::class, 'storeProductImage'])->name('product-images.store');
        Route::post('/product-media', [OnlineStoreContentMediaController::class, 'storeProductMedia'])->name('product-media.store');
        Route::get('/banners', [OnlineStoreContentController::class, 'banners'])->name('banners.index');
        Route::post('/banners', [OnlineStoreContentController::class, 'storeBanner'])->name('banners.store');
        Route::post('/banners/reorder', [OnlineStoreContentController::class, 'reorderBanners'])->name('banners.reorder');
        Route::get('/banners/{banner}', [OnlineStoreContentController::class, 'banner'])->name('banners.show');
        Route::patch('/banners/{banner}', [OnlineStoreContentController::class, 'updateBanner'])->name('banners.update');
        Route::delete('/banners/{banner}', [OnlineStoreContentController::class, 'deleteBanner'])->name('banners.destroy');
        Route::get('/popup-campaigns', [OnlineStorePopupCampaignController::class, 'index'])->name('popup-campaigns.index');
        Route::post('/popup-campaigns', [OnlineStorePopupCampaignController::class, 'store'])->name('popup-campaigns.store');
        Route::get('/popup-campaigns/{popupCampaign}', [OnlineStorePopupCampaignController::class, 'show'])->name('popup-campaigns.show');
        Route::patch('/popup-campaigns/{popupCampaign}', [OnlineStorePopupCampaignController::class, 'update'])->name('popup-campaigns.update');
        Route::post('/popup-campaigns/{popupCampaign}/activate', [OnlineStorePopupCampaignController::class, 'activate'])->name('popup-campaigns.activate');
        Route::post('/popup-campaigns/{popupCampaign}/deactivate', [OnlineStorePopupCampaignController::class, 'deactivate'])->name('popup-campaigns.deactivate');
        Route::delete('/popup-campaigns/{popupCampaign}', [OnlineStorePopupCampaignController::class, 'destroy'])->name('popup-campaigns.destroy');
        Route::get('/notification-broadcasts', [OnlineStoreNotificationBroadcastController::class, 'index'])->name('notification-broadcasts.index');
        Route::post('/notification-broadcasts', [OnlineStoreNotificationBroadcastController::class, 'store'])->name('notification-broadcasts.store');
        Route::get('/promotions', [OnlineStorePromotionController::class, 'index']);
        Route::post('/promotions', [OnlineStorePromotionController::class, 'store']);
        Route::get('/promotions/{promotion}', [OnlineStorePromotionController::class, 'show']);
        Route::get('/promotions/{promotion}/redemptions', [OnlineStorePromotionController::class, 'redemptions']);
        Route::patch('/promotions/{promotion}', [OnlineStorePromotionController::class, 'update']);
        Route::post('/promotions/{promotion}/activate', [OnlineStorePromotionController::class, 'activate']);
        Route::post('/promotions/{promotion}/deactivate', [OnlineStorePromotionController::class, 'deactivate']);
        Route::delete('/promotions/{promotion}', [OnlineStorePromotionController::class, 'destroy']);
        Route::post('/pricing/preview', [OnlineStorePromotionController::class, 'preview']);
        Route::get('/coupons', [OnlineStoreCouponController::class, 'index']);
        Route::post('/coupons', [OnlineStoreCouponController::class, 'store']);
        Route::get('/coupons/{coupon}', [OnlineStoreCouponController::class, 'show']);
        Route::patch('/coupons/{coupon}', [OnlineStoreCouponController::class, 'update']);
        Route::post('/coupons/{coupon}/activate', [OnlineStoreCouponController::class, 'activate']);
        Route::post('/coupons/{coupon}/deactivate', [OnlineStoreCouponController::class, 'deactivate']);
        Route::delete('/coupons/{coupon}', [OnlineStoreCouponController::class, 'destroy']);
        Route::get('/coupons/{coupon}/redemptions', [OnlineStoreCouponController::class, 'redemptions']);
        Route::get('/accounts', [OnlineStoreAccountLinkController::class, 'accounts'])->name('accounts.index');
        Route::get('/account-links', [OnlineStoreAccountLinkController::class, 'index']);
        Route::post('/account-links', [OnlineStoreAccountLinkController::class, 'store']);
        Route::patch('/account-links/{link}', [OnlineStoreAccountLinkController::class, 'update']);
        Route::put('/account-links/{link}/credit-policy', [OnlineStoreCreditPolicyController::class, 'update'])->name('account-links.credit-policy.update');
        Route::get('/account-links/{link}/credit', [OnlineStoreCreditPolicyController::class, 'show'])->name('account-links.credit.show');
        Route::get('/settings', [OnlineStoreGovernanceController::class, 'settings'])->name('settings.show');
        Route::put('/settings', [OnlineStoreGovernanceController::class, 'updateSettings'])->name('settings.update');
        Route::get('/audit-events', [OnlineStoreGovernanceController::class, 'auditEvents'])->name('audit-events.index');
        Route::get('/dashboard', [OnlineStoreGovernanceController::class, 'dashboard'])->name('dashboard');
        Route::get('/reports', [OnlineStoreGovernanceController::class, 'report'])->name('reports.index');
        Route::get('/reviews', [OnlineStoreReviewController::class, 'index'])->name('reviews.index');
        Route::get('/reviews/{review}', [OnlineStoreReviewController::class, 'show'])->name('reviews.show');
        Route::post('/reviews/{review}/moderate', [OnlineStoreReviewController::class, 'moderate'])->name('reviews.moderate');
        Route::post('/notifications/promotions/{promotion}', [OnlineStoreNotificationController::class, 'promotion'])->name('notifications.promotions.send');
        Route::middleware('check.permission:Online Store View')->group(function () {
            // Dashboard, report, and resource read routes are registered in later phases.
        });
        Route::middleware('check.permission:Online Store Products Manage')->group(function () {
            // Listing and media mutation routes are registered in later phases.
        });
        Route::middleware('check.permission:Online Store Categories Manage')->group(function () {
            // Category mutation routes are registered in later phases.
        });
        Route::middleware('check.permission:Online Store Content Manage')->group(function () {
            // Home-section and banner routes are registered in later phases.
        });
        Route::middleware('check.permission:Online Store Promotions Manage')->group(function () {
            // Promotion and coupon routes are registered in later phases.
        });
        Route::middleware('check.permission:Online Store Reviews Manage')->group(function () {
            // Review routes enforce this exact permission in ReviewController
            // so inaccessible resources retain the approved 404 behavior.
        });
        Route::middleware('check.permission:Online Store Settings Manage')->group(function () {
            // Settings, account-link, and credit-policy routes are registered in later phases.
        });
    });
    Route::get('/get/all/projects' , [Stocks::class,'allProjects']);
    Route::get('/employees' , [EmployeeDetails::class,'employeesList']);
    Route::get('/all/sellers' , [Customers::class,'allSellers']);
    Route::get('/all/customers' , [Customers::class,'allCustomers']);
    Route::get('/all/products' , [Products::class,'allproducts']);
