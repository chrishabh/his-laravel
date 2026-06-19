<?php

namespace App\Http\Controllers;

use App\Services\CalendarService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CalendarController extends Controller
{
    public function __construct(private CalendarService $service) {}

    // GET /api/calendar/day?date=&facility_id=&provider=&pharma_id=
    // Mirrors: index.php?viewtype=day — returns all appointments for a day
    public function dayView(Request $request): JsonResponse
    {
        $date       = $request->query('date', date('Y-m-d'));
        $pharmaId   = $request->user()->pharmaID ?? '';
        $facilityId = (int) $request->query('facility_id', 0);
        $provider   = $request->query('provider', null);

        $events = $this->service->getDayView($date, $pharmaId, $provider, $facilityId ?: null);
        return response()->json(['date' => $date, 'events' => $events]);
    }

    // GET /api/calendar/form-options?date=&facility_id=&prov=&group=
    // Mirrors: add_edit_event.php initial load — all dropdowns, categories, providers
    public function formOptions(Request $request): JsonResponse
    {
        $user       = $request->user();
        $pharmaId   = $user->pharmaID ?? '';
        $facilityId = (int) $request->query('facility_id', 0);
        $date       = $request->query('date', date('Y-m-d'));
        $isProv     = filter_var($request->query('prov', false), FILTER_VALIDATE_BOOLEAN);
        $isGroup    = filter_var($request->query('group', false), FILTER_VALIDATE_BOOLEAN);

        return response()->json(
            $this->service->getFormOptions($facilityId, $pharmaId, $date, $isProv, $isGroup)
        );
    }

    // GET /api/calendar/events/{eid}
    // Mirrors: add_edit_event.php?eid= (edit load)
    public function show(int $eid, Request $request): JsonResponse
    {
        $event = $this->service->getEvent($eid);
        if (!$event) {
            return response()->json(['message' => 'Event not found.'], 404);
        }
        return response()->json($event);
    }

    // POST /api/calendar/events
    // Mirrors: add_edit_event.php form_action=save (new event)
    public function store(Request $request): JsonResponse
    {
        if (!$this->hasApptAccess($request)) {
            return response()->json(['message' => 'Access not allowed.'], 403);
        }

        $data   = $this->preparePayload($request);
        $result = $this->service->saveEvent($data, $request->user());

        return response()->json($result, 201);
    }

    // PUT /api/calendar/events/{eid}
    // Mirrors: add_edit_event.php form_action=save (edit event)
    public function update(int $eid, Request $request): JsonResponse
    {
        if (!$this->hasApptAccess($request)) {
            return response()->json(['message' => 'Access not allowed.'], 403);
        }

        $data          = $this->preparePayload($request);
        $data['eid']   = $eid;
        $result        = $this->service->saveEvent($data, $request->user());

        return response()->json($result);
    }

    // POST /api/calendar/events/{eid}/duplicate
    // Mirrors: form_action=duplicate
    public function duplicate(int $eid, Request $request): JsonResponse
    {
        if (!$this->hasApptAccess($request)) {
            return response()->json(['message' => 'Access not allowed.'], 403);
        }

        $data                 = $this->preparePayload($request);
        $data['eid']          = $eid;
        $data['form_action']  = 'duplicate';
        $result               = $this->service->saveEvent($data, $request->user());

        return response()->json($result, 201);
    }

    // DELETE /api/calendar/events/{eid}
    // Mirrors: form_action=delete (single / current / future / all)
    public function destroy(int $eid, Request $request): JsonResponse
    {
        if (!$this->hasApptAccess($request)) {
            return response()->json(['message' => 'Access not allowed.'], 403);
        }

        $recurrAffect = $request->input('recurr_affect', 'all');
        $selectedDate = $request->input('selected_date', date('Y-m-d'));

        $this->service->deleteEvent($eid, $recurrAffect, $selectedDate);
        return response()->json(['success' => true]);
    }

    // POST /api/calendar/events/{eid}/tracker
    // Mirrors: manage_tracker_status() — update patient tracker status/room
    public function updateTrackerStatus(int $eid, Request $request): JsonResponse
    {
        $request->validate([
            'apptdate'  => 'required|date_format:Y-m-d',
            'appttime'  => 'required|string',
            'pid'       => 'required|integer',
            'status'    => 'nullable|string|max:10',
            'room'      => 'nullable|string|max:50',
            'encounter' => 'nullable|integer',
        ]);

        $trackerId = $this->service->manageTrackerStatus(
            $request->input('apptdate'),
            $request->input('appttime'),
            $eid,
            (int) $request->input('pid'),
            $request->user()->username,
            $request->input('status', ''),
            $request->input('room', ''),
            $request->input('encounter') ? (int) $request->input('encounter') : null
        );

        return response()->json(['tracker_id' => $trackerId]);
    }

    // GET /api/calendar/specialities?facility_id=
    // Mirrors: get_speciality.php AJAX
    public function specialities(Request $request): JsonResponse
    {
        $facilityId = (int) $request->query('facility_id', 0);
        return response()->json([
            'specialities' => $this->service->getSpecialities($facilityId),
        ]);
    }

    // GET /api/calendar/units?facility_id=&speciality=&event_date=
    // Mirrors: get_unit_based_on_speciality.php AJAX
    public function units(Request $request): JsonResponse
    {
        $facilityId = (int) $request->query('facility_id', 0);
        $speciality = $request->query('speciality', '');
        $eventDate  = $request->query('event_date', date('Y-m-d'));

        return response()->json([
            'units' => $this->service->getUnitsForSpeciality($facilityId, $speciality, $eventDate),
        ]);
    }

    // POST /api/calendar/check-provider-limit
    // Mirrors: check_appt_provider_limit.php AJAX
    public function checkProviderLimit(Request $request): JsonResponse
    {
        $request->validate([
            'provider'      => 'required|integer',
            'facility'      => 'required|integer',
            'form_category' => 'nullable|integer',
            'form_date'     => 'required|string',
        ]);

        $result = $this->service->checkProviderLimit(
            (int) $request->input('provider'),
            (int) $request->input('facility'),
            (int) $request->input('form_category', 0),
            $request->input('form_date')
        );

        return response()->json($result);
    }

    // POST /api/calendar/check-clinic-limit
    // Mirrors: check_appt_visit_limit.php AJAX
    public function checkClinicLimit(Request $request): JsonResponse
    {
        $request->validate([
            'facility'   => 'required|integer',
            'speciality' => 'nullable|string',
            'unit'       => 'nullable|string',
            'form_date'  => 'required|string',
            'flag'       => 'nullable|string', // 'on' = return remaining count
        ]);

        $returnRemaining = $request->input('flag') === 'on';
        $result = $this->service->checkClinicLimit(
            (int) $request->input('facility'),
            $request->input('speciality', ''),
            $request->input('unit', ''),
            $request->input('form_date'),
            $returnRemaining
        );

        if ($returnRemaining && !$result['exceeded']) {
            return response()->json($result['remaining']);
        }

        return response()->json($result['exceeded'] ? 'true' : 'false');
    }

    // GET /api/calendar/available-slots?provider_id=&cat_id=&facility=&start_date=&eid=
    // Mirrors: find_appt_popup.php slot availability
    public function availableSlots(Request $request): JsonResponse
    {
        $result = $this->service->findAvailableSlots(
            (int) $request->query('provider_id', 0),
            (int) $request->query('cat_id', 0),
            (int) $request->query('facility', 0),
            $request->query('start_date', date('Y-m-d')),
            (int) $request->query('eid', 0)
        );
        return response()->json(['slots' => $result]);
    }

    // GET /api/calendar/visit-within-72h?pid=
    // Mirrors: is_visit_within_72_hours check in add_edit_event.php
    public function visitWithin72h(Request $request): JsonResponse
    {
        $pharmaId = $request->user()->pharmaID ?? '';
        $within   = $this->service->isVisitWithin72Hours(
            (int) $request->query('pid', 0),
            $pharmaId
        );
        return response()->json(['within_72h' => $within]);
    }

    // ─── Helpers ──────────────────────────────────────────────────────────────

    private function hasApptAccess(Request $request): bool
    {
        // Mirrors: acl_check('patients', 'appt', '', array('write','wsome'))
        // Admin always passes; otherwise check group membership
        $groups = $this->getUserGroups($request->user()->username ?? '');
        return in_array('Administrators', $groups, true)
            || in_array('admin', $groups, true)
            || $this->hasAclAccess($request->user()->id ?? 0, 'patients_appt');
    }

    private function getUserGroups(string $username): array
    {
        $rows = \Illuminate\Support\Facades\DB::select(
            "SELECT gag.name FROM users u
             JOIN gacl_aro ga ON u.username = ga.value
             JOIN gacl_groups_aro_map gaam ON ga.id = gaam.aro_id
             JOIN gacl_aro_groups gag ON gag.id = gaam.group_id
             WHERE u.username = ?",
            [$username]
        );
        return array_column(array_map(fn($r) => (array) $r, $rows), 'name');
    }

    private function hasAclAccess(int $userId, string $sectionIdentifier): bool
    {
        $row = \Illuminate\Support\Facades\DB::selectOne(
            "SELECT COUNT(*) AS cnt FROM module_acl_user_settings us
             JOIN module_acl_sections ms ON us.section_id = ms.section_id
             WHERE ms.section_identifier = ? AND us.user_id = ? AND us.allowed = 1",
            [$sectionIdentifier, $userId]
        );
        return (int) ($row?->cnt ?? 0) > 0;
    }

    private function preparePayload(Request $request): array
    {
        $data = $request->all();

        // Normalise date formats: yyyymmdd → yyyy-mm-dd
        if (!empty($data['form_date']) && strlen($data['form_date']) === 8 && !str_contains($data['form_date'], '-')) {
            $d = $data['form_date'];
            $data['form_date'] = substr($d, 0, 4) . '-' . substr($d, 4, 2) . '-' . substr($d, 6, 2);
        }

        // presenting_complaint array → implode
        if (isset($data['form_presenting_complaint']) && is_array($data['form_presenting_complaint'])) {
            $data['form_presenting_complaint'] = implode(',', $data['form_presenting_complaint']);
        }

        // Resolve form_title from category if not set
        if (empty($data['form_title']) && !empty($data['form_category'])) {
            $cat = \Illuminate\Support\Facades\DB::selectOne(
                "SELECT pc_catname FROM openemr_postcalendar_categories WHERE pc_catid = ?",
                [(int) $data['form_category']]
            );
            $data['form_title'] = $cat?->pc_catname ?? '';
        }

        // Default form_unit_list_speci from form_provider
        if (empty($data['form_unit_list_speci']) && !empty($data['form_provider'])) {
            $data['form_unit_list_speci'] = is_array($data['form_provider'])
                ? $data['form_provider'][0]
                : $data['form_provider'];
        }

        $data['form_action'] = $data['form_action'] ?? 'save';

        return $data;
    }
}
