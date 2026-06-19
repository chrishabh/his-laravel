<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PatientDemographicsController;
use App\Http\Controllers\PatientDocumentController;
use App\Http\Controllers\PatientHistoryController;
use App\Http\Controllers\CalendarController;
use App\Http\Controllers\PatientIssueController;
use App\Http\Controllers\PatientRegistrationController;
use App\Http\Controllers\PatientSearchController;
use Illuminate\Support\Facades\Route;

// ─── HIS Staff (Passport Bearer token) ───────────────────────────────────────
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:openemr')->group(function () {

    // Auth
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me',      [AuthController::class, 'me']);

    // ─── Patient Demographics (demographics.php) ───────────────────────────────
    Route::prefix('patients/{pid}')->group(function () {
        Route::get('/demographics',          [PatientDemographicsController::class, 'show']);           // demographics.php load
        Route::put('/demographics',          [PatientDemographicsController::class, 'update']);         // demographics_save.php
        Route::get('/demographics/summary',  [PatientDemographicsController::class, 'summary']);        // progress notes summary
        Route::get('/demographics/edit',     [PatientDemographicsController::class, 'demographicsEditLoad']); // demographics_edit.php load
        Route::put('/demographics/edit',     [PatientDemographicsController::class, 'demographicsEditSave']); // demographics_edit_save.php
        Route::post('/ae-intake/{intakeId}/status', [PatientDemographicsController::class, 'aeIntakeStatusSave']); // ae_intake_status_helper.php
        Route::post('/surgery',              [PatientDemographicsController::class, 'saveSurgery']);    // savechemoAndSurgery.php surgery
        Route::post('/chemo',                [PatientDemographicsController::class, 'saveChemo']);      // savechemoAndSurgery.php chemo
        Route::post('/radiology',            [PatientDemographicsController::class, 'saveRadiology']);  // saveRadiologySummary.php
        Route::delete('/radiology/{id}',     [PatientDemographicsController::class, 'deleteRadiology']); // deleteRadiologySummary.php
        Route::post('/esign',                [PatientDemographicsController::class, 'esign']);          // esignAjax1.php
        Route::post('/lock',                 [PatientDemographicsController::class, 'toggleLock']);     // lock/unlock profile
        // ─── Documents (controller.php?document&...) ─────────────────────────────────
        Route::get('/documents/categories',              [PatientDocumentController::class, 'categories']);         // category tree
        Route::get('/documents',                         [PatientDocumentController::class, 'index']);              // list (list_action)
        Route::post('/documents',                        [PatientDocumentController::class, 'upload']);             // upload_action_process
        Route::get('/documents/{docId}',                 [PatientDocumentController::class, 'show']);               // view_action
        Route::put('/documents/{docId}',                 [PatientDocumentController::class, 'update']);             // update_action_process
        Route::delete('/documents/{docId}',              [PatientDocumentController::class, 'destroy']);            // soft-delete (docs_rm ACL)
        Route::get('/documents/{docId}/download',        [PatientDocumentController::class, 'retrieve']);          // retrieve_action
        Route::post('/documents/{docId}/note',           [PatientDocumentController::class, 'addNote']);           // note_action_process
        Route::put('/documents/{docId}/move',            [PatientDocumentController::class, 'move']);              // move_action_process
        Route::post('/documents/{docId}/tag-encounter',  [PatientDocumentController::class, 'tagEncounter']);      // tag_action_process
        Route::delete('/documents/{docId}/tag-encounter',[PatientDocumentController::class, 'clearEncounterTag']); // clear_encounter_tag_action
        Route::post('/documents/{docId}/tag-procedure',  [PatientDocumentController::class, 'tagProcedure']);      // image_procedure_action
        Route::delete('/documents/{docId}/tag-procedure',[PatientDocumentController::class, 'clearProcedureTag']); // clear_procedure_tag_action
        Route::post('/documents/{docId}/validate',       [PatientDocumentController::class, 'validateHash']);      // validate_action_process

        // ─── Patient Issues (stats_full.php / add_edit_issue.php) ──────────────────
        Route::get('/issues/types',                         [PatientIssueController::class, 'issueTypes']);         // $ISSUE_TYPES from issue_types table
        Route::get('/issues/type-options',                  [PatientIssueController::class, 'typeOptions']);        // aopts per type (list_options per type)
        Route::get('/issues/active-codes',                  [PatientIssueController::class, 'activeCodes']);        // ActiveIssueCodeRecycleFn
        Route::get('/issues/allergies/summary',             [PatientIssueController::class, 'allergySummary']);     // allergy banner string
        Route::get('/issues',                               [PatientIssueController::class, 'index']);              // stats_full.php list all types
        Route::post('/issues',                              [PatientIssueController::class, 'store']);              // add_edit_issue.php INSERT
        Route::post('/issues/none-check',                   [PatientIssueController::class, 'markNone']);           // lists_touch.php AJAX
        Route::get('/issues/{id}',                          [PatientIssueController::class, 'show']);               // add_edit_issue.php load
        Route::put('/issues/{id}',                          [PatientIssueController::class, 'update']);             // add_edit_issue.php UPDATE
        Route::delete('/issues/{id}',                       [PatientIssueController::class, 'destroy']);            // deleter.php (admin|super only)
        Route::get('/issues/{id}/encounters',               [PatientIssueController::class, 'linkedEncounters']);   // problem_encounter.php
        Route::post('/issues/{id}/encounters',              [PatientIssueController::class, 'linkEncounter']);      // issue_encounter INSERT
        Route::delete('/issues/{id}/encounters/{encounter}',[PatientIssueController::class, 'unlinkEncounter']);    // issue_encounter DELETE
        Route::get('/issues/{id}/forms',                    [PatientIssueController::class, 'linkedForms']);        // tabbed forms in add_edit_issue

        // ─── History & Lifestyle (history.php / history_full.php / history_save.php) ─
        Route::get('/history',               [PatientHistoryController::class, 'show']);                // history.php read-only
        Route::get('/history/edit',          [PatientHistoryController::class, 'edit']);                // history_full.php edit form load
        Route::put('/history',               [PatientHistoryController::class, 'save']);                // history_save.php
        Route::get('/history/chronic-types', [PatientHistoryController::class, 'chronicTypes']);        // get_chronic_type.php AJAX
        Route::get('/history/general-summary', [PatientHistoryController::class, 'generalSummary']);    // update_history_runner.php
    });

    // ─── Patient Registration (patient_registration.php) ────────────────────
    Route::prefix('patients/registration')->group(function () {
        Route::get('/form-options', [PatientRegistrationController::class, 'formOptions']); // list_options cache
        Route::get('/town-county',  [PatientRegistrationController::class, 'townCounty']);  // get_town_county_mapping.php
        Route::post('/',            [PatientRegistrationController::class, 'store']);       // patient_registration_save.php
    });

    // ─── Patient Search (quick_search.php + dynamic_finder_ajax_quick_search.php) ──
    Route::prefix('patients')->group(function () {
        Route::get('/search',          [PatientSearchController::class, 'search']);   // dynamic_finder_ajax_quick_search.php
        Route::get('/search/columns',  [PatientSearchController::class, 'columns']);  // quick_search.php column config
        Route::get('/search/history',  [PatientSearchController::class, 'history']);  // quick_search.php history
        Route::get('/{pid}/tkid',      [PatientSearchController::class, 'tkid']);     // tkid_mapping.php
    });

    // ─── Calendar (index.php + add_edit_event.php) ──────────────────────────────
    Route::prefix('calendar')->group(function () {
        Route::get('/day',                          [CalendarController::class, 'dayView']);           // index.php?viewtype=day
        Route::get('/form-options',                 [CalendarController::class, 'formOptions']);       // add_edit_event.php load
        Route::get('/events/{eid}',                 [CalendarController::class, 'show']);              // edit event load
        Route::post('/events',                      [CalendarController::class, 'store']);             // new event save
        Route::put('/events/{eid}',                 [CalendarController::class, 'update']);            // edit event save
        Route::post('/events/{eid}/duplicate',      [CalendarController::class, 'duplicate']);         // form_action=duplicate
        Route::delete('/events/{eid}',              [CalendarController::class, 'destroy']);           // form_action=delete
        Route::post('/events/{eid}/tracker',        [CalendarController::class, 'updateTrackerStatus']); // manage_tracker_status()
        Route::get('/specialities',                 [CalendarController::class, 'specialities']);      // get_speciality.php
        Route::get('/units',                        [CalendarController::class, 'units']);             // get_unit_based_on_speciality.php
        Route::post('/check-provider-limit',        [CalendarController::class, 'checkProviderLimit']); // check_appt_provider_limit.php
        Route::post('/check-clinic-limit',          [CalendarController::class, 'checkClinicLimit']);  // check_appt_visit_limit.php
        Route::get('/available-slots',              [CalendarController::class, 'availableSlots']);    // find_appt_popup.php
        Route::get('/visit-within-72h',             [CalendarController::class, 'visitWithin72h']);    // 72h visit check
    });

    // ─── Dashboard (main.php data) ────────────────────────────────────────────
    Route::prefix('dashboard')->group(function () {
        Route::get('/',                    [DashboardController::class, 'index']);
        Route::get('/users',               [DashboardController::class, 'users']);
        Route::get('/pharmacy-locations',  [DashboardController::class, 'pharmacyLocations']);
    });

    // ─── Notifications (ehr_notifications module) ─────────────────────────────
    Route::prefix('notifications')->group(function () {
        Route::get('/',                    [NotificationController::class, 'index']);       // fetch_notifications.php
        Route::get('/count',               [NotificationController::class, 'count']);       // fetch_notification_count.php
        Route::post('/',                   [NotificationController::class, 'store']);       // send_notification.php
        Route::post('/mark-read',          [NotificationController::class, 'markRead']);    // mark_notifications_read.php
        Route::get('/thread',              [NotificationController::class, 'thread']);      // fetch_notification_thread.php
        Route::put('/{id}/acknowledge',    [NotificationController::class, 'acknowledge']); // acknowledge_notification.php
        Route::put('/{id}/action',         [NotificationController::class, 'action']);      // action_notification.php
    });

});

// ─── Doctor (custom JWT) ──────────────────────────────────────────────────────
Route::post('/doc/auth',   [AuthController::class, 'doctorLogin']);
Route::post('/doc/logout', [AuthController::class, 'doctorLogout']);

// ─── Driver / Ambulance (custom JWT) ─────────────────────────────────────────
Route::post('/driver/auth',   [AuthController::class, 'driverLogin']);
Route::post('/driver/logout', [AuthController::class, 'driverLogout']);
