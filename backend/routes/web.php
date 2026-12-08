<?php
use App\Http\Controllers\CrmController;
use App\Http\Controllers\SessionController;
use App\Http\Middleware\CrmAuthenticated;
use Illuminate\Support\Facades\Route;
Route::prefix('api/accounting')->middleware([CrmAuthenticated::class, 'throttle:120,1,accounting'])->group(function () {
    $c = \App\Http\Controllers\AccountingController::class;
    Route::get('/', [$c, 'index']);
    Route::post('entities', [$c, 'entity']);
    Route::post('{entity}/memberships', [$c, 'membership'])->whereNumber('entity');
    Route::post('{entity}/configuration/{kind}', [$c, 'configure'])->whereNumber('entity');
    Route::post('{entity}/policies/{policy}/approve', [$c, 'policy'])->whereNumber(['entity', 'policy']);
    Route::post('{entity}/tax-versions/{tax}/approve', [$c, 'tax'])->whereNumber(['entity', 'tax']);
    Route::post('{entity}/journals/{journal}/reject', [$c, 'reject'])->whereNumber(['entity', 'journal']);
    Route::post('{entity}/journals/{journal}/correction', [$c, 'correct'])->whereNumber(['entity', 'journal']);
    Route::get('{entity}/sales/{deal}', [$c, 'sales'])->whereNumber(['entity', 'deal']);
    Route::post('{entity}/sales/{deal}/snapshots', [$c, 'captureSales'])->whereNumber(['entity', 'deal']);
    Route::get('{entity}/sales-ledger/{deal}', [$c, 'salesLedger'])->whereNumber(['entity', 'deal']);
    Route::post('{entity}/sales-sources/{kind}', [$c, 'prepareSales'])->whereNumber('entity')->whereIn('kind', ['enrollments', 'invoices', 'clearings', 'allocations', ...\App\Services\AccountingSalesAdjustments::KINDS]);
    Route::post('{entity}/sales-sources/{kind}/{source}/approve', [$c, 'approveSales'])->whereNumber(['entity', 'source'])->whereIn('kind', ['enrollments', 'invoices', 'clearings', 'allocations', ...\App\Services\AccountingSalesAdjustments::KINDS]);
    Route::post('{entity}/journals', [$c, 'draft'])->whereNumber('entity');
    Route::get('{entity}/journals/{journal}', [$c, 'journal'])->whereNumber(['entity', 'journal']);
    Route::post('{entity}/journals/{journal}/{action}', [$c, 'transition'])->whereNumber(['entity', 'journal'])->whereIn('action', ['submit', 'approve', 'post']);
    Route::get('{entity}/trial-balance', [$c, 'trialBalance'])->whereNumber('entity');
    Route::post('{entity}/periods/{period}/posting-lock', [$c, 'period'])->whereNumber(['entity', 'period']);
    Route::post('{entity}/journals/{journal}/reversal', [$c, 'reverse'])->whereNumber(['entity', 'journal']);
});
Route::prefix('api/commission-ledger')->middleware([CrmAuthenticated::class, 'throttle:120,1,commission-ledger'])->group(function () {
    $controller = \App\Http\Controllers\CommissionLedgerController::class;
    Route::get('/', [$controller, 'index']);
    Route::get('{id}/history', [$controller, 'history'])->whereNumber('id');
    Route::post('requests', [$controller, 'request']);
    Route::post('requests/{id}/review', [$controller, 'review'])->whereUuid('id');
});
Route::prefix('api/participant-administration')->middleware([CrmAuthenticated::class,'throttle:60,1,portal-staff'])->group(function(){
    Route::get('/',[\App\Http\Controllers\ParticipantAdministrationController::class,'index']);
    Route::post('command',[\App\Http\Controllers\ParticipantAdministrationController::class,'command']);
    Route::get('amendments/{id}',[\App\Http\Controllers\ParticipantAdministrationController::class,'amendment']);
    Route::get('requests/{id}',[\App\Http\Controllers\ParticipantAdministrationController::class,'requestDetails']);
    Route::get('amendments/{id}/files/{file}',[\App\Http\Controllers\ParticipantAdministrationController::class,'file']);
    Route::get('audit',[\App\Http\Controllers\ParticipantAdministrationController::class,'audit']);
});
Route::prefix('api')->group(function () {
    Route::post('password/forgot',[\App\Http\Controllers\SecurityController::class,'forgot'])->middleware('throttle:3,1,crm-recovery');
    Route::post('password/reset',[\App\Http\Controllers\SecurityController::class,'reset'])->middleware('throttle:5,1,crm-reset');
    Route::get('session',[SessionController::class,'show']);
    Route::post('login',[SessionController::class,'login'])->middleware('throttle:5,1');
    Route::post('logout',[SessionController::class,'logout'])->middleware(CrmAuthenticated::class);
    Route::middleware([CrmAuthenticated::class,\App\Http\Middleware\AuthorizeOperation::class,'throttle:300,1,crm-api'])->group(function () {
        $authorization=\App\Http\Controllers\AuthorizationController::class;
        Route::get('authorization/me',[$authorization,'me']);
        Route::get('authorization/registry',[$authorization,'catalog']);
        Route::get('authorization/users/{id}',[$authorization,'show']);
        Route::put('authorization/users/{id}',[$authorization,'update'])->middleware('throttle:10,1,authorization-change');
        Route::post('exports/records/{resource}',[\App\Http\Controllers\ExportController::class,'records'])->middleware('throttle:10,1,crm-export');
        Route::post('exports/report',[\App\Http\Controllers\ExportController::class,'report'])->middleware('throttle:10,1,crm-export');
        $cms=\App\Http\Controllers\WebsiteCmsController::class;
        Route::get('website-cms/sites',[$cms,'sites']);
        Route::post('website-cms/{site}/resources/{resource}',[$cms,'query'])->middleware('throttle:240,1,website-cms');
        Route::post('website-cms/{site}/uploads',[$cms,'upload'])->middleware('throttle:20,1,website-cms-upload');
        $workspace=\App\Http\Controllers\WorkspaceController::class;
        Route::get('workspace/search',[$workspace,'search']);
        Route::get('workspace/cash-movements',[$workspace,'cashMovements']);Route::get('workspace/backup-status',[$workspace,'backupStatus']);Route::post('workspace/backup',[$workspace,'backup'])->middleware('throttle:2,1,crm-backup');
        Route::get('workspace/floorplan',[$workspace,'floorplan']);Route::put('workspace/floorplan',[$workspace,'layout']);
        Route::get('workspace/finance',[$workspace,'finance']);
        Route::get('workspace/requests',[$workspace,'requests']);Route::post('workspace/requests',[$workspace,'request']);Route::post('workspace/requests/{id}/review',[$workspace,'review']);
        Route::get('workspace/collections',[$workspace,'collections']);Route::post('workspace/collection-notes',[$workspace,'collectionNote']);
        Route::get('workspace/timeline/{resource}/{id}',[$workspace,'timeline']);Route::get('workspace/audit',[$workspace,'audit']);
        Route::get('workspace/expenses',[$workspace,'expenses']);Route::post('workspace/expenses',[$workspace,'expense']);Route::get('workspace/profitability',[$workspace,'profitability']);
        Route::get('workspace/reminders',[$workspace,'reminders']);Route::post('workspace/reminders',[$workspace,'reminder']);Route::post('workspace/reminders/{id}/cancel',[$workspace,'cancelReminder']);Route::post('workspace/reminders/run',[$workspace,'runReminders']);
        Route::post('workspace/reservations/{id}',[$workspace,'reservation']);Route::get('workspace/access',[$workspace,'accessSettings']);Route::put('workspace/access/{id}',[$workspace,'setAccess']);Route::post('workspace/teams',[$workspace,'team']);
        Route::post('workspace/import/clients',[\App\Http\Controllers\ImportController::class,'clients']);
        $security=\App\Http\Controllers\SecurityController::class;Route::get('security',[$security,'show']);Route::post('security/enroll',[$security,'enroll'])->middleware('throttle:5,1,security-enroll');Route::post('security/confirm',[$security,'confirm'])->middleware('throttle:5,1,security-confirm');Route::post('security/disable',[$security,'disable'])->middleware('throttle:5,1,security-disable');Route::post('security/revoke',[$security,'revoke'])->middleware('throttle:5,1,security-revoke');
        Route::get('metadata',[CrmController::class,'metadata']);
        Route::get('dashboard',[CrmController::class,'dashboard']);
        Route::get('diagnostics',[CrmController::class,'diagnostics']);
        Route::get('exhibitors',[CrmController::class,'exhibitors']);
        Route::get('audit',[CrmController::class,'audit']);
        Route::get('notifications',[CrmController::class,'notifications']);
        Route::patch('notifications/read-all',[CrmController::class,'readAllNotifications']);
        Route::patch('notifications/{id}',[CrmController::class,'readNotification']);
        Route::put('settings',[CrmController::class,'settings']);
        Route::post('documents/{document}/attachments',[CrmController::class,'upload']);
        Route::get('attachments/{id}',[CrmController::class,'download']);
        Route::delete('attachments/{id}',[CrmController::class,'deleteAttachment']);
        Route::get('records/{resource}',[CrmController::class,'index']);
        Route::get('records/{resource}/{id}',[CrmController::class,'show']);
        Route::post('records/{resource}',[CrmController::class,'store']);
        Route::put('records/{resource}/{id}',[CrmController::class,'update']);
        Route::delete('records/{resource}/{id}',[CrmController::class,'destroy']);
    });
});

Route::prefix('api/sponsor-delivery')->middleware([CrmAuthenticated::class, 'throttle:120,1,sponsor-delivery'])->group(function () {
    $controller = \App\Http\Controllers\SponsorDeliveryController::class;
    Route::get('/', [$controller, 'index']);
    Route::get('{deal}', [$controller, 'show'])->whereNumber('deal');
    Route::get('{deal}/{item}/history', [$controller, 'history'])->whereNumber(['deal', 'item']);
    Route::post('{deal}', [$controller, 'command'])->whereNumber('deal');
});

// Dedicated controller enforces module + action + exhibition + record scope.
Route::prefix('api/b2b')->middleware([CrmAuthenticated::class,'throttle:120,1,b2b-staff'])->group(function () {
    $c=\App\Http\Controllers\B2BController::class;
    Route::get('/',[$c,'index']);
    Route::get('sources',[$c,'sources']);
    Route::get('followup-tasks/{id}',[\App\Http\Controllers\B2BOperationsController::class,'followupContext'])->whereNumber('id');
    Route::post('followup-tasks/{id}',[\App\Http\Controllers\B2BOperationsController::class,'createFollowup'])->whereNumber('id');
    Route::get('readiness/{event}',[\App\Http\Controllers\ExhibitorReadinessController::class,'index'])->whereNumber('event');
    Route::post('readiness/{event}/requirements',[\App\Http\Controllers\ExhibitorReadinessController::class,'configure'])->whereNumber('event');
    Route::post('readiness/{event}/{deal}/review',[\App\Http\Controllers\ExhibitorReadinessController::class,'review'])->whereNumber(['event','deal']);
    Route::post('readiness/{event}/{deal}/handover',[\App\Http\Controllers\ExhibitorReadinessController::class,'handover'])->whereNumber(['event','deal']);
    Route::get('readiness/{event}/{deal}/documents/{revision}',[\App\Http\Controllers\ExhibitorReadinessController::class,'document'])->whereNumber(['event','deal','revision']);
    Route::get('operations',[\App\Http\Controllers\B2BOperationsController::class,'index']);
    Route::post('operations/{action}/{id}',[\App\Http\Controllers\B2BOperationsController::class,'command'])->where('action','hosted|benefit|arrival|meeting')->whereNumber('id');
    Route::get('export',[$c,'export'])->middleware('throttle:5,1,b2b-export');
    Route::get('participants/{id}',[$c,'show'])->whereNumber('id');
    Route::post('{action}/{id?}',[$c,'command'])->where('action','enroll|profile|review|decision|generate|transition|schedule|meeting|program|category|location|window|representative|concierge')->whereNumber('id');
});

// Dedicated controller enforces module + action + exhibition + record scope.
Route::prefix('api/intake')->middleware([CrmAuthenticated::class,'throttle:120,1,intake-staff'])->group(function(){
    $attendance=\App\Http\Controllers\VisitorAttendanceController::class;
    $gate=\App\Http\Controllers\VisitorTicketController::class;
    Route::get('gate',[$gate,'policy']);Route::put('gate/policy',[$gate,'configure']);
    Route::post('gate/scan',[$gate,'scan'])->middleware('throttle:90,1,visitor-gate');
    Route::post('gate/lookup',[$gate,'lookup'])->middleware('throttle:10,1,visitor-gate-lookup');
    Route::post('gate/manual',[$gate,'manual'])->middleware('throttle:10,1,visitor-gate-manual');
    Route::post('tickets/{id}',[$gate,'change'])->whereNumber('id');
    Route::get('attendance',[$attendance,'index']);
    Route::get('attendance/exceptions',[$attendance,'exceptions']);
    Route::post('attendance/export',[$attendance,'export'])->middleware('throttle:5,1,attendance-export');
    Route::get('attendance/visitors/{id}',[$attendance,'history'])->whereNumber('id');
    Route::post('attendance/reviews/{id}',[$attendance,'review'])->whereNumber('id');
    $c=\App\Http\Controllers\IntakeController::class;
    Route::get('submissions',[$c,'index']);Route::get('submissions/{id}',[$c,'show'])->whereNumber('id');
    Route::get('submissions/{id}/staff',[$c,'staff'])->whereNumber('id');Route::post('submissions/{id}',[$c,'update'])->whereNumber('id');
    Route::get('organizations',[$c,'organizations']);Route::post('export',[$c,'export'])->middleware('throttle:5,1,intake-export');
    Route::get('controls',[$c,'controls']);Route::put('controls',[$c,'saveControls']);
    Route::get('deliveries',[$c,'deliveries']);Route::post('replay',[$c,'replay']);Route::post('reconcile',[$c,'reconcile']);
});
