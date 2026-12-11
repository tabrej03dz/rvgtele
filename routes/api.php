<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DeviceTokenController;
use App\Http\Controllers\Api\LeadApiController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\WhatsappMessageTemplateController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\FollowUpApiController;
use App\Http\Controllers\Api\CallDispositionApiController;
use App\Http\Controllers\Api\CallingCrmController;
use App\Http\Controllers\Api\RenewalCallingController;
use App\Http\Controllers\Api\RenewalCallReminderController;
use App\Http\Controllers\Api\CallingSettingController;
use App\Http\Controllers\Api\DemoCityController;
use App\Http\Controllers\Api\DeviceCallLogController;
use App\Http\Controllers\Api\MobileApkController;
use App\Http\Controllers\Api\GetMoreLeadsController;
use App\Http\Controllers\EmployeePushController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\RenewalCallHistoryController;
use App\Http\Middleware\EnsureLeadWorkType;


Route::post('/login', [AuthController::class, 'login']);

Route::post('active-inactive-customer-category', [\App\Http\Controllers\Api\ActiveInactiveCustomerCategoryController::class, 'activeInactiveCustomerCategory']);


Route::post(
    'integrations/postimage/renewal-leads/sync',
    \App\Http\Controllers\Api\PostImageRenewalSyncController::class
)
    ->middleware('throttle:600,1')
    ->name('api.integrations.postimage.renewal-leads.sync');


Route::middleware('auth:sanctum')->group(function () {


    Route::prefix('renewal-call-history')
    ->name('api.renewal-call-history.')
    ->controller(RenewalCallHistoryController::class)
    ->group(function () {
        Route::get('/', 'apiIndex')->name('index');

        Route::get('/{history}/recording', 'recording')
            ->whereNumber('history')
            ->name('recording');
    });


    /*
    |--------------------------------------------------------------------------
    | Renewal Call Reminder APIs
    |--------------------------------------------------------------------------
    */

    Route::prefix('renewal-leads')
        ->name('api.renewal-leads.reminders.')
        ->controller(RenewalCallReminderController::class)
        ->group(function () {

            // Get due reminders
            Route::get(
                '/reminders/due',
                'due'
            )->name('due');

            // Dismiss reminder
            Route::post(
                '/reminders/{reminder}/dismiss',
                'dismiss'
            )
                ->whereNumber('reminder')
                ->name('dismiss');

            // Set reminder
            Route::post(
                '/{renewalLead}/reminders',
                'store'
            )
                ->whereNumber('renewalLead')
                ->name('store');

            // Get customer reminder history
            Route::get(
                '/{renewalLead}/reminders',
                'index'
            )
                ->whereNumber('renewalLead')
                ->name('index');
        });


    /*
    |--------------------------------------------------------------------------
    | Renewal Leads Calling APIs
    |--------------------------------------------------------------------------
    */

    Route::prefix('renewal-leads')
        ->name('api.renewal-leads.')
        ->controller(RenewalCallingController::class)
        ->group(function () {

            // All assigned renewal leads
            Route::get('/', 'index')
                ->name('index');

            // Get single active/inactive renewal lead
        Route::get('/next', 'nextLead')
            ->name('next');

        Route::get('/counts', 'counts')
            ->name('counts');

        Route::get('/by-number', 'findByNumber')
            ->middleware('permission:leads.view')
            ->name('by-number');

        // Packages expiring within next 30 days
        Route::get(
            '/next-expiring-soon',
            'nextExpiringSoon'
        )->name('next-expiring-soon');


        // Customers expired at least two months ago
        Route::get(
            '/next-expired-two-months',
            'nextExpiredTwoMonths'
        )->name('next-expired-two-months');
        

        // Save dialed/incoming renewal call history by phone number.
        Route::post('/call-status', 'callStatus')
            ->name('call-status-by-number');

        // Save renewal call history or CRM feedback with a lead ID.
        Route::post('/{renewalLead}/call-status', 'callStatus')
            ->whereNumber('renewalLead')
            ->name('call-status');

        Route::patch('/{renewalLead}/hot', 'updateHot')
            ->whereNumber('renewalLead')
            ->name('hot.update');

        // Get complete renewal call history
        Route::get(
            '/{renewalLead}/call-history',
            'history'
        )
            ->whereNumber('renewalLead')
            ->name('call-history');

        // Play renewal call recording
        Route::get(
            '/{renewalLead}/recording/{history}',
            'recording'
        )
            ->whereNumber([
                'renewalLead',
                'history'
            ])
            ->name('recording');

    });








    Route::post(
        'calling-activity/call-started',
        [\App\Http\Controllers\Api\CallingActivityController::class, 'callStarted'],
    )->middleware('throttle:60,1');

    Route::get(
        'employee-notifications',
        [EmployeePushController::class, 'inbox'],
    )->name('api.employee-notifications.inbox');

    Route::get(
        'employee-notifications/{notification}',
        [EmployeePushController::class, 'show'],
    )
        ->whereNumber('notification')
        ->name('api.employee-notifications.show');

    Route::get(
        'employee-notifications/{notification}/{kind}',
        [EmployeePushController::class, 'attachment'],
    )
        ->whereNumber('notification')
        ->whereIn('kind', ['image', 'video'])
        ->name('api.employee-notifications.attachment');

    Route::get('/dashboard', [DashboardController::class, 'index']);
        Route::get('/user', [AuthController::class, 'user']);
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get(
        '/leads/{lead}/communication-history',
        [LeadApiController::class, 'communicationHistory']
    );



    Route::get(
        'get-more-leads/states',
        [GetMoreLeadsController::class, 'states']
    );

    Route::post(
        'get-more-leads',
        [GetMoreLeadsController::class, 'store']
    );

    Route::get(
        'get-more-leads/call-history',
        [GetMoreLeadsController::class, 'history']
    );

    Route::get('lead-contacts/{category?}', [CallingCrmController::class, 'index']);
    Route::post('lead-contacts/call_status/{lead_contact?}', [CallingCrmController::class, 'callStatus']);
    Route::get('/lead-contacts/{id}/check_status', [CallingCrmController::class, 'checkCallStatus']);

    Route::get('categories', [\App\Http\Controllers\Api\CategoryController::class, 'index']);


    Route::get(
        '/mobile-apk/latest',
        [MobileApkController::class, 'latest']
    );


     /*
    |--------------------------------------------------------------------------
    | Demo Categories
    |--------------------------------------------------------------------------
    */

    Route::get(
        'categories',
        [DemoCityController::class, 'categories']
    );


    /*
    |--------------------------------------------------------------------------
    | Demo Cities
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/demo-cities',
        [DemoCityController::class, 'index']
    );


    Route::post(
        '/demo-cities',
        [DemoCityController::class, 'store']
    );


    Route::get(
        '/demo-cities/{demoCity}',
        [DemoCityController::class, 'show']
    );


    /*
    |--------------------------------------------------------------------------
    | Update
    |--------------------------------------------------------------------------
    |
    | POST ko bhi rakha hai because multipart file upload ke saath
    | mobile/Postman me POST easiest/reliable rahega.
    |
    */

    Route::match(
        ['put', 'patch', 'post'],
        '/demo-cities/{demoCity}/update',
        [DemoCityController::class, 'update']
    );


    /*
    |--------------------------------------------------------------------------
    | Upload Multiple Files
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/demo-cities/{demoCity}/media',
        [DemoCityController::class, 'uploadMedia']
    );


    /*
    |--------------------------------------------------------------------------
    | Upload ZIP
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/demo-cities/{demoCity}/zip',
        [DemoCityController::class, 'uploadZip']
    );


    /*
    |--------------------------------------------------------------------------
    | Single Media Download
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/demo-cities/{demoCity}/media/{mediaId}/download',
        [DemoCityController::class, 'downloadMedia']
    )
        ->name(
            'api.demo-cities.media.download'
        );


    /*
    |--------------------------------------------------------------------------
    | Delete Single Media
    |--------------------------------------------------------------------------
    */

    Route::delete(
        '/demo-cities/{demoCity}/media/{mediaId}',
        [DemoCityController::class, 'destroyMedia']
    );


    /*
    |--------------------------------------------------------------------------
    | Download Complete City ZIP
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/demo-cities/{demoCity}/download-all',
        [DemoCityController::class, 'downloadAll']
    )
        ->name(
            'api.demo-cities.download-all'
        );


    /*
    |--------------------------------------------------------------------------
    | Delete Complete City
    |--------------------------------------------------------------------------
    */

    Route::delete(
        '/demo-cities/{demoCity}',
        [DemoCityController::class, 'destroy']
    );


  /*
    |--------------------------------------------------------------------------
    | Employee Work SIM
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/calling-settings',
        [CallingSettingController::class, 'show']
    );

    Route::post(
        '/calling-settings',
        [CallingSettingController::class, 'store']
    );

    /*
    |--------------------------------------------------------------------------
    | Device Call Logs
    |--------------------------------------------------------------------------
    */

    Route::post(
        '/leads/{lead}/device-call-log',
        [DeviceCallLogController::class, 'store']
    );

    Route::put(
        '/call-logs/{callLog}',
        [DeviceCallLogController::class, 'update']
    );

    Route::get(
        '/leads/{lead}/call-history',
        [DeviceCallLogController::class, 'history']
    );





/*
|--------------------------------------------------------------------------
| Call Disposition APIs
|--------------------------------------------------------------------------
*/

Route::get(
    '/call-dispositions',
    [CallDispositionApiController::class, 'index']
);

Route::get(
    '/call-dispositions/{callDisposition}',
    [CallDispositionApiController::class, 'show']
);


/*
|--------------------------------------------------------------------------
| Follow-up APIs
|--------------------------------------------------------------------------
*/
Route::get('follow-ups/category/{category?}', [FollowUpApiController::class, 'followUpsByCategory']);
Route::prefix('follow-ups')
    ->controller(FollowUpApiController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::get('/summary', 'summary');
        Route::get('/reminders', 'reminders');
        Route::get('/nearest', 'nearest');

        Route::get('/{followUp}', 'show');

        Route::patch('/{followUp}/complete', 'complete');
        Route::patch('/{followUp}/snooze', 'snooze');
        Route::patch('/{followUp}/reschedule', 'reschedule');
        Route::patch('/{followUp}/cancel', 'cancel');

        

    });


 /*
    |--------------------------------------------------------------------------
    | WhatsApp Templates
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/whatsapp-templates',
        [WhatsappMessageTemplateController::class, 'index']
    );

    Route::post(
        '/whatsapp-templates',
        [WhatsappMessageTemplateController::class, 'store']
    );

    Route::get(
        '/whatsapp-templates/users',
        [WhatsappMessageTemplateController::class, 'users']
    );

    Route::get(
        '/whatsapp-templates/{whatsappTemplate}',
        [WhatsappMessageTemplateController::class, 'show']
    );

    Route::put(
        '/whatsapp-templates/{whatsappTemplate}',
        [WhatsappMessageTemplateController::class, 'update']
    );

    Route::patch(
        '/whatsapp-templates/{whatsappTemplate}',
        [WhatsappMessageTemplateController::class, 'update']
    );

    Route::delete(
        '/whatsapp-templates/{whatsappTemplate}',
        [WhatsappMessageTemplateController::class, 'destroy']
    );


    /*
    |--------------------------------------------------------------------------
    | Lead WhatsApp
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/leads/{lead}/whatsapp-templates',
        [WhatsappMessageTemplateController::class, 'selectable']
    );

    Route::post(
        '/leads/{lead}/whatsapp-message/render',
        [WhatsappMessageTemplateController::class, 'render']
    );





Route::get(
    '/firebase/health',
    [DeviceTokenController::class, 'firebaseHealth']
);

   Route::post(
        '/leads/{lead}/call-on-mobile',
        [LeadApiController::class, 'callOnMobile']
    );

    Route::prefix('leads')->controller(LeadApiController::class)->group(function () {
        Route::patch(
            '/{lead}/sale',
            [\App\Http\Controllers\LeadController::class, 'markAsSale']
        )
            ->whereNumber('lead')
            ->middleware('permission:leads.update')
            ->name('api.leads.sale');
        Route::get('/options', 'options');
        Route::get('/', 'index');
        Route::post('/', 'store');

        Route::post('/from-call-history', [LeadController::class, 'storeFromCallHistory'])
            ->middleware('permission:leads.create')
            ->name('api.leads.from-call-history');
        Route::get('/by-number', 'findByNumber');
        Route::get('/{lead}', 'show');
        Route::put('/{lead}', 'update');
        Route::patch('/{lead}', 'update');
        Route::delete('/{lead}', 'destroy');

        Route::post('/{lead}/assign', 'assign');
        Route::post('/bulk-assign', 'bulkAssign');
        Route::post('/{lead}/notes', 'addNote');

        Route::post('/labels', 'storeLabel');
        Route::delete('/labels/{label}', 'destroyLabel');
        Route::post('/{lead}/labels', 'addLabel');
        Route::delete('/{lead}/labels/{label}', 'removeLabel');

        Route::post(
    '/{lead}/call-result',
    'saveCallResult'
);

    });



    Route::prefix('device-tokens')
    ->controller(DeviceTokenController::class)
    ->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::delete('/', 'destroy');
        Route::delete('/all', 'destroyAll');
        Route::post('/test-notification', 'test');
    });

});
