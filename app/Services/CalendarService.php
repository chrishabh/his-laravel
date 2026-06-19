<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class CalendarService
{
    // ─── Form options ──────────────────────────────────────────────────────────

    public function getFormOptions(int $facilityId, string $pharmaId, string $date, bool $isProv, bool $isGroup): array
    {
        // Categories
        $cattype = $isProv ? 1 : ($isGroup ? 3 : 0);
        $cats = DB::select(
            "SELECT pc_catid, pc_catname, pc_cattype, pc_recurrtype, pc_duration, pc_end_all_day
             FROM openemr_postcalendar_categories WHERE pc_active = 1 ORDER BY pc_seq"
        );

        $catoptions    = [];
        $prefcatoptions = [['value' => 0, 'label' => '-- None --']];
        foreach ($cats as $c) {
            $duration = $c->pc_end_all_day ? 1440 : (int) round($c->pc_duration / 60);
            if ($duration) {
                $prefcatoptions[] = ['value' => $c->pc_catid, 'label' => $c->pc_catname, 'duration' => $duration];
            }
            if ((int) $c->pc_cattype !== $cattype) continue;
            $catoptions[] = [
                'value'    => $c->pc_catid,
                'label'    => $c->pc_catname,
                'duration' => $duration,
            ];
        }

        // Facilities scoped by pharma
        $facilities = DB::select(
            "SELECT f.id, f.name FROM pharmacy_list pl
             JOIN list_options lo ON pl.facility_list = lo.list_id
             JOIN facility f ON lo.option_id = f.id
             WHERE lo.activity = 1 AND pl.pharmacy_id = ? ORDER BY f.name",
            [$pharmaId]
        );

        // Providers for the selected facility
        $providers = $this->getProvidersForFacility($facilityId, $date);

        // Provider (doctor) list scoped by pharma location
        $doctors = DB::select(
            "SELECT u.id, u.fname, u.mname, u.lname, u.facility_id
             FROM users u
             INNER JOIN gacl_group_pharmacy_location_access g ON u.username = g.username
             WHERE u.facility_id = 3 AND u.calendar = 1 AND u.active = 1
               AND g.pharmacy_location = ?
             ORDER BY u.fname, u.mname, u.lname",
            [$pharmaId]
        );

        // List options
        $purposeList    = DB::select("SELECT seq AS value, title FROM list_options WHERE list_id = 'purpose_List_value' ORDER BY seq");
        $triageList     = DB::select("SELECT seq AS value, title FROM list_options WHERE list_id = 'triage' ORDER BY seq");
        $complaintList  = DB::select("SELECT option_id AS value, title FROM list_options WHERE list_id = 'complaints' AND activity = 1 ORDER BY title");
        $apptstatList   = DB::select("SELECT option_id AS value, title, toggle_setting_1, toggle_setting_2 FROM list_options WHERE list_id = 'apptstat' AND activity = 1 ORDER BY seq");
        $groupstatList  = DB::select("SELECT option_id AS value, title FROM list_options WHERE list_id = 'groupstat' AND activity = 1 ORDER BY seq");

        // Holiday check
        $isHoliday   = false;
        $holidayDesc = '';
        $holiday = DB::selectOne(
            "SELECT name FROM openemr_holidays WHERE date = ?",
            [$date]
        );
        if ($holiday) {
            $isHoliday   = true;
            $holidayDesc = $holiday->name;
        }

        return [
            'categories'      => $catoptions,
            'pref_categories' => $prefcatoptions,
            'facilities'      => array_map(fn($r) => (array) $r, $facilities),
            'providers'       => $providers,
            'doctors'         => array_map(fn($r) => (array) $r, $doctors),
            'purpose_list'    => array_map(fn($r) => (array) $r, $purposeList),
            'triage_list'     => array_map(fn($r) => (array) $r, $triageList),
            'complaint_list'  => array_map(fn($r) => (array) $r, $complaintList),
            'apptstat_list'   => array_map(fn($r) => (array) $r, $apptstatList),
            'groupstat_list'  => array_map(fn($r) => (array) $r, $groupstatList),
            'is_holiday'      => $isHoliday,
            'holiday_desc'    => $holidayDesc,
        ];
    }

    // ─── Load existing event ───────────────────────────────────────────────────

    public function getEvent(int $eid): ?array
    {
        $row = DB::selectOne(
            "SELECT e.*, u.fname, u.mname, u.lname
             FROM openemr_postcalendar_events e
             LEFT JOIN users u ON u.id = e.pc_informant
             WHERE e.pc_eid = ?",
            [$eid]
        );
        if (!$row) return null;

        $r = (array) $row;

        // Unserialize recurrspec
        $rspecs = @unserialize($r['pc_recurrspec'] ?? '');
        if (!is_array($rspecs)) $rspecs = @unserialize((string)$rspecs) ?: [];

        // Unserialize additional_info
        $addInfo = @unserialize($r['pc_additional_info'] ?? '') ?: [];

        // Adjust repeat types 1/2 → display types 5/6
        $repeats    = (int) $r['pc_recurrtype'];
        $repeattype = $rspecs['event_repeat_freq_type'] ?? '0';
        $repeatfreq = $rspecs['event_repeat_freq'] ?? '0';
        if ($repeats === 2) {
            $repeatfreq = $rspecs['event_repeat_on_freq'] ?? '0';
            $repeattype = ((int)($rspecs['event_repeat_on_num'] ?? 0) < 5) ? '5' : '6';
        }

        // Hometext strip prefix
        $hometext = $r['pc_hometext'] ?? '';
        if (str_starts_with($hometext, ':text:')) {
            $hometext = substr($hometext, 6);
        }

        // Resolve associated provider (from assoc_eid)
        $providerVal = '';
        if (!empty($addInfo['assoc_eid'])) {
            $pq = DB::selectOne(
                "SELECT pc_aid FROM openemr_postcalendar_events WHERE pc_eid = ?",
                [$addInfo['assoc_eid']]
            );
            $providerVal = $pq?->pc_aid ?? '';
        }

        return array_merge($r, [
            'recurrspec'      => $rspecs,
            'additional_info' => $addInfo,
            'repeats'         => $repeats,
            'repeattype'      => $repeattype,
            'repeatfreq'      => $repeatfreq,
            'repeatexdate'    => $rspecs['exdate'] ?? '',
            'hometext'        => $hometext,
            'informant_name'  => trim(($r['fname'] ?? '') . ' ' . ($r['mname'] ?? '') . ' ' . ($r['lname'] ?? '')),
            'provider_val'    => $providerVal,
            'recurrence_end_date' => ($r['pc_endDate'] && $r['pc_endDate'] !== '0000-00-00') ? $r['pc_endDate'] : null,
        ]);
    }

    // ─── Calendar day view ─────────────────────────────────────────────────────

    public function getDayView(string $date, string $pharmaId, ?string $provider = null, ?int $facilityId = null): array
    {
        $query = "SELECT e.*, u.fname, u.mname, u.lname AS provider_lname,
                         p.fname AS pat_fname, p.lname AS pat_lname, p.pid,
                         c.pc_catname, c.pc_catcolor
                  FROM openemr_postcalendar_events e
                  LEFT JOIN users u ON u.id = e.pc_aid
                  LEFT JOIN patient_data p ON p.pid = e.pc_pid
                  LEFT JOIN openemr_postcalendar_categories c ON c.pc_catid = e.pc_catid
                  WHERE e.pc_eventDate = ?
                    AND e.pc_recurrtype = 0";

        $params = [$date];

        if ($facilityId) {
            $query .= " AND e.pc_facility = ?";
            $params[] = $facilityId;
        }

        if ($provider) {
            $query .= " AND u.username = ?";
            $params[] = $provider;
        }

        $query .= " ORDER BY e.pc_startTime, e.pc_aid";

        $events = DB::select($query, $params);

        return array_map(function ($e) {
            $r = (array) $e;
            $addInfo = @unserialize($r['pc_additional_info'] ?? '') ?: [];
            $r['additional_info'] = $addInfo;
            $r['is_unit'] = ($addInfo['unit'] ?? 0) == 1;

            // Tracker status
            $tracker = DB::selectOne(
                "SELECT pte.status, pte.room
                 FROM patient_tracker pt
                 JOIN patient_tracker_element pte ON pte.pt_tracker_id = pt.id AND pt.lastseq = pte.seq
                 WHERE pt.eid = ? AND pt.pid = ?",
                [$r['pc_eid'], $r['pc_pid']]
            );
            $r['tracker_status'] = $tracker?->status ?? '';
            $r['tracker_room']   = $tracker?->room ?? '';

            return $r;
        }, $events);
    }

    // ─── Save (insert/update) event ────────────────────────────────────────────

    public function saveEvent(array $data, $user): array
    {
        $eid       = (int) ($data['eid'] ?? 0);
        $action    = $data['form_action'] ?? 'save';
        $isProv    = (bool) ($data['is_prov'] ?? false);

        // Compute times
        ['starttime' => $starttime, 'endtime' => $endtime, 'duration' => $duration] = $this->computeTimes($data);

        // Compute event date and recurrence spec
        ['event_date' => $eventDate, 'recurrtype' => $recurrtype, 'recurrspec' => $recurrspec, 'my_recurrtype' => $myRecurrtype]
            = $this->computeRecurrence($data, $duration);

        // Location spec (serialized empty array — OpenEMR carries this legacy field)
        $locationspec = serialize([
            'event_location' => '', 'event_street1' => '', 'event_street2' => '',
            'event_city' => '', 'event_state' => '', 'event_postal' => '',
        ]);

        // Determine unit flag from facility
        $primaryFacilities = $this->getPrimaryFacilityIds();
        $additionalInfo    = $this->buildAdditionalInfo($data, $primaryFacilities, $eid);

        $args = array_merge($data, [
            'event_date'              => $eventDate,
            'duration'                => $duration * 60,
            'starttime'               => $starttime,
            'endtime'                 => $endtime,
            'recurrspec'              => $recurrspec,
            'locationspec'            => $locationspec,
            'my_recurrtype'           => $myRecurrtype,
            'last_updated_by'         => $user->username,
            'form_pc_additional_info' => $additionalInfo,
        ]);

        if ($action === 'duplicate') {
            $newEid = $this->insertEventFull($args, $isProv);
            $this->handlePostSave($newEid, $eventDate, $starttime, $data, $user, false);
            return ['eid' => $newEid, 'action' => 'duplicated'];
        }

        if ($action === 'save') {
            if ($eid) {
                $resultEid = $this->updateEvent($eid, $args, $user, $myRecurrtype, $eventDate, $starttime, $endtime, $duration, $recurrspec, $primaryFacilities);
                $this->handlePostSave($resultEid, $eventDate, $starttime, $data, $user, false);
                return ['eid' => $resultEid, 'action' => 'updated'];
            } else {
                $newEid = $this->insertEventFull($args, $isProv);
                $this->handlePostSave($newEid, $eventDate, $starttime, $data, $user, false);
                return ['eid' => $newEid, 'action' => 'created'];
            }
        }

        return ['eid' => $eid, 'action' => 'none'];
    }

    // ─── Delete event ──────────────────────────────────────────────────────────

    public function deleteEvent(int $eid, string $recurrAffect, string $selectedDate): void
    {
        $row = DB::selectOne(
            "SELECT pc_multiple, pc_recurrtype FROM openemr_postcalendar_events WHERE pc_eid = ?",
            [$eid]
        );

        $whereClause = $row?->pc_multiple
            ? "pc_multiple = " . (int) $row->pc_multiple
            : "pc_eid = $eid";

        if ($recurrAffect === 'current') {
            $orig = DB::selectOne("SELECT pc_recurrspec FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
            $rspec = @unserialize($orig->pc_recurrspec ?? '') ?: [];
            $excDate = date('Ymd', strtotime($selectedDate));
            $rspec['exdate'] = trim(($rspec['exdate'] ?? '') . ',' . $excDate, ',');
            DB::statement(
                "UPDATE openemr_postcalendar_events SET pc_recurrspec = ? WHERE $whereClause",
                [serialize($rspec)]
            );
        } elseif ($recurrAffect === 'future') {
            $cutDate = date('Y-m-d', strtotime($selectedDate) - 86400);
            if ($selectedDate === (DB::selectOne("SELECT pc_eventDate FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid])?->pc_eventDate ?? '')) {
                DB::statement("DELETE FROM openemr_postcalendar_events WHERE $whereClause");
            } else {
                DB::statement("UPDATE openemr_postcalendar_events SET pc_endDate = ? WHERE $whereClause", [$cutDate]);
            }
        } else {
            DB::statement("DELETE FROM openemr_postcalendar_events WHERE $whereClause");
        }
    }

    // ─── Speciality list ──────────────────────────────────────────────────────

    public function getSpecialities(int $facilityId): array
    {
        $rows = DB::select(
            "SELECT DISTINCT lo.option_id AS value, lo.title
             FROM list_options lo
             WHERE lo.list_id = 'speciality' AND lo.activity = 1
             ORDER BY lo.title"
        );
        return array_map(fn($r) => (array) $r, $rows);
    }

    // ─── Units based on speciality ─────────────────────────────────────────────

    public function getUnitsForSpeciality(int $facilityId, string $speciality, string $eventDate): array
    {
        $dayOfWeek = date('l', strtotime($eventDate));
        $rows = DB::select(
            "SELECT u.id AS value, u.fname, u.mname, u.lname,
                    CONCAT(u.fname,' ',IFNULL(u.mname,''),' ',u.lname) AS title,
                    lo.option_id AS unit_name
             FROM users u
             JOIN list_options lo ON lo.list_id = 'unit' AND lo.option_id = u.id
             WHERE u.facility_id = ? AND u.active = 1
               AND u.authorized != 0
               AND (? = '' OR u.info LIKE ?)
             ORDER BY u.lname, u.fname",
            [$facilityId, $speciality, "%$speciality%"]
        );
        return array_map(fn($r) => (array) $r, $rows);
    }

    // ─── Appointment limit checks ─────────────────────────────────────────────

    public function checkProviderLimit(int $providerId, int $facilityId, int $catId, string $date): array
    {
        $limit = DB::selectOne(
            "SELECT daily_limit FROM appointment_limit
             WHERE provider_id = ? AND facility_id = ? AND limit_type = 'provider' AND active = 1
             LIMIT 1",
            [$providerId, $facilityId]
        );

        if (!$limit) return ['exceeded' => false, 'remaining' => null];

        $booked = (int) DB::selectOne(
            "SELECT COUNT(*) AS cnt FROM openemr_postcalendar_events
             WHERE pc_aid = ? AND pc_eventDate = ? AND pc_facility = ?
               AND pc_recurrtype = 0",
            [$providerId, $date, $facilityId]
        )?->cnt;

        $remaining = max(0, $limit->daily_limit - $booked);
        return ['exceeded' => $remaining <= 0, 'remaining' => $remaining];
    }

    public function checkClinicLimit(int $facilityId, string $speciality, string $unit, string $date, bool $returnRemaining = false): array
    {
        $limit = DB::selectOne(
            "SELECT daily_limit FROM appointment_limit
             WHERE facility_id = ? AND speciality = ? AND unit = ? AND limit_type = 'clinic' AND active = 1
             LIMIT 1",
            [$facilityId, $speciality, $unit]
        );

        if (!$limit) return ['exceeded' => false, 'remaining' => null];

        $booked = (int) DB::selectOne(
            "SELECT COUNT(*) AS cnt FROM openemr_postcalendar_events
             WHERE pc_facility = ? AND spl_dep_name = ? AND spl_unit = ?
               AND pc_eventDate = ? AND pc_recurrtype = 0",
            [$facilityId, $speciality, $unit, $date]
        )?->cnt;

        $remaining = max(0, $limit->daily_limit - $booked);
        return ['exceeded' => $remaining <= 0, 'remaining' => $remaining];
    }

    // ─── Find available slots ─────────────────────────────────────────────────

    public function findAvailableSlots(int $providerId, int $catId, int $facilityId, string $startDate, int $eid = 0): array
    {
        $cat = DB::selectOne(
            "SELECT pc_duration FROM openemr_postcalendar_categories WHERE pc_catid = ?",
            [$catId]
        );
        $slotDuration = $cat ? (int) round($cat->pc_duration / 60) : 15;

        $slots = [];
        for ($i = 0; $i < 7; $i++) {
            $checkDate = date('Y-m-d', strtotime("+$i days", strtotime($startDate)));

            // Check holiday
            $holiday = DB::selectOne("SELECT name FROM openemr_holidays WHERE date = ?", [$checkDate]);
            if ($holiday) continue;

            // Existing bookings for this provider on this date
            $booked = DB::select(
                "SELECT pc_startTime, pc_endTime FROM openemr_postcalendar_events
                 WHERE pc_aid = ? AND pc_eventDate = ? AND pc_recurrtype = 0" .
                ($eid ? " AND pc_eid != $eid" : ''),
                [$providerId, $checkDate]
            );

            $bookedSlots = array_map(fn($b) => [
                'start' => strtotime($checkDate . ' ' . $b->pc_startTime),
                'end'   => strtotime($checkDate . ' ' . $b->pc_endTime),
            ], $booked);

            // Working hours 07:00 – 17:00
            $dayStart = strtotime($checkDate . ' 07:00:00');
            $dayEnd   = strtotime($checkDate . ' 17:00:00');
            $slotSec  = $slotDuration * 60;

            for ($t = $dayStart; $t + $slotSec <= $dayEnd; $t += $slotSec) {
                $slotEnd = $t + $slotSec;
                $available = true;
                foreach ($bookedSlots as $b) {
                    if ($t < $b['end'] && $slotEnd > $b['start']) {
                        $available = false;
                        break;
                    }
                }
                if ($available) {
                    $slots[] = [
                        'date'    => $checkDate,
                        'time'    => date('H:i', $t),
                        'time_ts' => $t,
                    ];
                }
            }
        }
        return $slots;
    }

    // ─── 72-hour visit check ──────────────────────────────────────────────────

    public function isVisitWithin72Hours(int $pid, string $pharmaId): bool
    {
        $last = DB::selectOne(
            "SELECT date FROM form_encounter WHERE pid = ? AND pharma_id = ? ORDER BY id DESC LIMIT 1",
            [$pid, $pharmaId]
        );
        if (!$last) return false;
        $diff = time() - strtotime($last->date);
        return $diff > 0 && $diff <= 3 * 24 * 3600;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function computeTimes(array $data): array
    {
        if (!empty($data['form_allday'])) {
            return ['starttime' => '0:0:00', 'endtime' => '0:0:00', 'duration' => 1440];
        }
        $h = (int) ($data['form_hour'] ?? 0);
        $m = (int) ($data['form_minute'] ?? 0);
        if (($data['form_ampm'] ?? '1') == '2' && $h < 12) $h += 12;
        $duration = abs((int) ($data['form_duration'] ?? 15));
        $starttime = "$h:$m:00";
        $m += $duration;
        while ($m >= 60) { $m -= 60; $h++; }
        return ['starttime' => $starttime, 'endtime' => "$h:$m:00", 'duration' => $duration];
    }

    private function computeRecurrence(array $data, int $duration): array
    {
        $eventDate   = $data['form_date'] ?? date('Y-m-d');
        $myRecurrtype = 0;
        $repeatFreq   = (int) ($data['form_repeat_freq'] ?? 0);
        $repeatType   = (int) ($data['form_repeat_type'] ?? 0);
        $repeatOnNum  = 1;
        $repeatOnDay  = 0;
        $repeatOnFreq = 0;

        if (!empty($data['days_every_week'])) {
            $myRecurrtype = 3;
            $days = [];
            for ($i = 1; $i <= 7; $i++) {
                if (!empty($data["day_$i"])) $days[] = $i;
            }
            $repeatFreq = implode(',', $days);
            $repeatType = 6;
            $eventDate  = $this->getFirstOccurrence($eventDate, $repeatFreq);
        } elseif (!empty($data['form_repeat'])) {
            $myRecurrtype = 1;
            if ($repeatType > 4) {
                $myRecurrtype = 2;
                $t = strtotime($eventDate);
                $repeatOnDay  = (int) date('w', $t);
                $repeatOnFreq = $repeatFreq;
                $repeatOnNum  = $repeatType == 5 ? intval((date('j', $t) - 1) / 7) + 1 : 5;
                $repeatFreq   = 0;
                $repeatType   = 0;
            }
        }

        $recurrspec = [
            'event_repeat_freq'      => (string) $repeatFreq,
            'event_repeat_freq_type' => (string) $repeatType,
            'event_repeat_on_num'    => (string) $repeatOnNum,
            'event_repeat_on_day'    => (string) $repeatOnDay,
            'event_repeat_on_freq'   => (string) $repeatOnFreq,
            'exdate'                 => $data['form_repeat_exdate'] ?? '',
        ];

        if ($myRecurrtype === 2) {
            if (($data['old_repeats'] ?? 0) == 2) {
                if (!empty($data['rt2_flag2'])) $recurrspec['rt2_pf_flag'] = '1';
            } else {
                $recurrspec['rt2_pf_flag'] = '1';
            }
        }

        return [
            'event_date'   => $eventDate,
            'recurrtype'   => $myRecurrtype,
            'recurrspec'   => $recurrspec,
            'my_recurrtype'=> $myRecurrtype,
        ];
    }

    private function getFirstOccurrence(string $startDate, string $daysFreq): string
    {
        $days  = array_map('intval', explode(',', $daysFreq));
        $ts    = strtotime($startDate);
        $dow   = (int) date('w', $ts); // 0=Sun
        if (in_array($dow + 1, $days)) return $startDate;
        for ($i = 1; $i <= 7; $i++) {
            $next = (int) date('w', strtotime("+$i days", $ts));
            if (in_array($next + 1, $days)) return date('Y-m-d', strtotime("+$i days", $ts));
        }
        return $startDate;
    }

    private function buildAdditionalInfo(array $data, array $primaryFacilities, int $eid): array
    {
        $info = [];
        $facilityId = (int) ($data['facility'] ?? 0);
        $info['unit'] = in_array($facilityId, $primaryFacilities) ? 0 : 1;

        // Preserve existing fields if editing
        if ($eid) {
            $existing = DB::selectOne(
                "SELECT pc_additional_info FROM openemr_postcalendar_events WHERE pc_eid = ?",
                [$eid]
            );
            $prev = @unserialize($existing?->pc_additional_info ?? '') ?: [];
            $info = array_merge($prev, $info);
        }

        // Merge form-submitted additional info
        if (!empty($data['form_pc_additional_info']) && is_array($data['form_pc_additional_info'])) {
            $info = array_merge($info, $data['form_pc_additional_info']);
        }

        return $info;
    }

    /**
     * Core INSERT — mirrors InsertEvent() from calendar/modules/PostCalendar
     */
    public function insertEvent(array $args): int
    {
        $pid       = (int) ($args['form_pid'] ?? 0);
        $gid       = (int) ($args['form_gid'] ?? 0);
        $provider  = is_array($args['form_provider'] ?? null) ? ($args['form_provider'][0] ?? 0) : ($args['form_provider'] ?? 0);
        $catId     = (int) ($args['form_category'] ?? 5);
        $facilityId = (int) ($args['facility'] ?? 0);
        $billingFacilityId = (int) ($args['billing_facility'] ?? $facilityId);
        $eventDate = $args['event_date'] ?? date('Y-m-d');
        $endDate   = $args['form_enddate'] ?? '0000-00-00';
        $duration  = (int) ($args['duration'] ?? 0);
        $recurrtype = (int) ($args['my_recurrtype'] ?? 0);
        $recurrspec = is_array($args['recurrspec'] ?? null) ? serialize($args['recurrspec']) : ($args['recurrspec'] ?? serialize([]));
        $starttime = $args['starttime'] ?? '0:0:00';
        $endtime   = $args['endtime'] ?? '0:0:00';
        $allday    = (int) ($args['form_allday'] ?? 0);
        $apptstatus = $args['form_apptstatus'] ?? '-';
        $prefcat   = (int) ($args['form_prefcat'] ?? 0);
        $location  = $args['locationspec'] ?? serialize([]);
        $hometext  = $args['form_comments'] ?? '';
        $title     = $args['form_title'] ?? '';
        $room      = $args['form_room'] ?? '';
        $purpose   = $args['form_purpose'] ?? '';
        $triage    = $args['form_triage'] ?? '';
        $complaint = $args['form_presenting_complaint'] ?? '';
        $complaintOther = $args['form_complaint_other_field'] ?? '';
        $multipleValue  = (int) ($args['new_multiple_value'] ?? 0);
        $lastUpdatedBy  = $args['last_updated_by'] ?? '';
        $additionalInfo = is_array($args['form_pc_additional_info'] ?? null)
            ? serialize($args['form_pc_additional_info'])
            : ($args['form_pc_additional_info'] ?? serialize([]));
        $depName   = $args['form_department_speci'] ?? '';
        $unitName  = $args['form_unit_list_speci'] ?? '';
        $modOfArrival = $args['pc_mode_of_arrival'] ?? '';
        $modOther     = $args['pc_mode_arrival_other'] ?? '';
        $directRef    = (int) ($args['form_direct_referral'] ?? 0);
        $transferFrom = $args['transferred_from'] ?? '';
        $transferTo   = $args['transferred_to'] ?? '';
        $patDischarged = (int) ($args['pat_discharged'] ?? 0);
        $dischargedDate = $args['discharged_date'] ?? null;
        $dischargedTime = $args['discharged_time'] ?? null;

        $eid = DB::table('openemr_postcalendar_events')->insertGetId([
            'pc_catid'                    => $catId,
            'pc_multiple'                 => $multipleValue,
            'pc_aid'                      => (int) $provider,
            'pc_pid'                      => $pid,
            'pc_gid'                      => $gid,
            'pc_title'                    => $title,
            'pc_time'                     => now(),
            'pc_hometext'                 => $hometext,
            'pc_informant'                => 0, // set by caller if needed
            'pc_eventDate'                => $eventDate,
            'pc_endDate'                  => $endDate ?: '0000-00-00',
            'pc_duration'                 => $duration,
            'pc_recurrtype'               => $recurrtype,
            'pc_recurrspec'               => $recurrspec,
            'pc_startTime'                => $starttime,
            'pc_endTime'                  => $endtime,
            'pc_alldayevent'              => $allday,
            'pc_apptstatus'               => $apptstatus ?: '-',
            'pc_prefcatid'                => $prefcat,
            'pc_location'                 => $location,
            'pc_eventstatus'              => 1,
            'pc_sharing'                  => 1,
            'pc_facility'                 => $facilityId,
            'pc_billing_location'         => $billingFacilityId,
            'pc_room'                     => $room,
            'pc_purpose'                  => $purpose,
            'pc_triage'                   => $triage,
            'pc_presenting_complaint'     => is_array($complaint) ? implode(',', $complaint) : $complaint,
            'pc_presenting_complaint_other' => $complaintOther,
            'pc_additional_info'          => $additionalInfo,
            'spl_dep_name'                => $depName,
            'spl_unit'                    => $unitName,
            'last_updated_by'             => $lastUpdatedBy,
            'pc_mode_of_arrival'          => $modOfArrival,
            'pc_mode_arrival_other'       => $modOther,
            'form_direct_referral'        => $directRef,
            'transferred_from'            => $transferFrom,
            'transferred_to'              => $transferTo,
            'pat_discharged'              => $patDischarged,
            'discharged_date'             => $dischargedDate ?: null,
            'discharged_time'             => $dischargedTime ?: null,
        ]);

        // Update patient_tracker encounter (mirrors post-insert logic)
        if ($pid) {
            DB::statement(
                "UPDATE patient_tracker SET encounter =
                 (SELECT encounter FROM form_encounter WHERE pid = ? ORDER BY date DESC LIMIT 1)
                 WHERE eid = ?",
                [$pid, $eid]
            );
        }

        return (int) $eid;
    }

    /**
     * InsertEventFull — single or multi-provider insert
     */
    private function insertEventFull(array $args, bool $isProv = false): int
    {
        $providers = $args['form_provider'] ?? null;

        if (is_array($providers) && count($providers) > 1) {
            // Multi-provider: get next pc_multiple value
            $maxMul = (int) DB::selectOne("SELECT MAX(pc_multiple) AS m FROM openemr_postcalendar_events")?->m;
            $newMultiple = $maxMul + 1;

            $firstEid = null;
            foreach ($providers as $provider) {
                $singleArgs = array_merge($args, [
                    'form_provider'    => $provider,
                    'new_multiple_value' => $newMultiple,
                    'form_apptstatus'  => $isProv ? ($args['form_apptstatus'] ?? '-') : ($args['form_apptstatus'] ?? '-'),
                ]);
                $eid = $this->insertEvent($singleArgs);
                if ($firstEid === null) $firstEid = $eid;
            }
            return (int) $firstEid;
        } else {
            // Single provider
            $singleArgs = array_merge($args, [
                'new_multiple_value' => '',
                'form_apptstatus'    => $isProv ? ($args['form_apptstatus'] ?? '=') : ($args['form_apptstatus'] ?? '-'),
            ]);
            if ($isProv) $singleArgs['form_prefcat'] = 0;

            $eid = $this->insertEvent($singleArgs);

            // Provider assignment (provider_val) → create associated provider event
            if (!empty($args['provider_val'])) {
                $this->assignProviderToEvent($eid, (int) $args['provider_val'], $args);
            }

            return $eid;
        }
    }

    /**
     * Assign a provider to a unit appointment — inserts a shadow provider event
     * and updates additional_info with assoc_eid
     */
    private function assignProviderToEvent(int $unitEid, int $providerId, array $args): int
    {
        $appt = DB::selectOne(
            "SELECT * FROM openemr_postcalendar_events WHERE pc_eid = ?",
            [$unitEid]
        );
        if (!$appt) return 0;

        $prevInfo = @unserialize($appt->pc_additional_info ?? '') ?: [];
        $newInfo  = array_merge($prevInfo, [
            'unit'       => 0,
            'assoc_eid'  => (int) $unitEid,
            'assoc_aid'  => (int) $appt->pc_aid,
        ]);

        $provArgs = [
            'form_category'           => $appt->pc_catid,
            'form_pid'                => $appt->pc_pid,
            'form_title'              => $appt->pc_title,
            'form_comments'           => $appt->pc_hometext,
            'event_date'              => $appt->pc_eventDate,
            'form_enddate'            => $appt->pc_endDate,
            'duration'                => $appt->pc_duration,
            'recurrspec'              => @unserialize($appt->pc_recurrspec) ?: [],
            'starttime'               => $appt->pc_startTime,
            'endtime'                 => $appt->pc_endTime,
            'form_allday'             => $appt->pc_alldayevent,
            'form_apptstatus'         => $appt->pc_apptstatus,
            'form_prefcat'            => $appt->pc_prefcatid,
            'locationspec'            => $appt->pc_location,
            'form_purpose'            => $appt->pc_purpose,
            'form_pc_additional_info' => $newInfo,
            'last_updated_by'         => $appt->last_updated_by,
            'pc_mode_of_arrival'      => $appt->pc_mode_of_arrival,
            'pc_triage'               => $appt->pc_triage,
            'pc_presenting_complaint' => $appt->pc_presenting_complaint,
            'facility'                => 3,
            'billing_facility'        => 3,
            'form_provider'           => $providerId,
            'new_multiple_value'      => '',
            'my_recurrtype'           => $appt->pc_recurrtype,
        ];

        $provEid = $this->insertEvent($provArgs);

        // Update unit event's additional_info with assoc_eid = provEid
        $unitInfo = array_merge($prevInfo, [
            'assoc_eid'        => $provEid,
            'visibility_status' => true,
        ]);
        DB::table('openemr_postcalendar_events')
            ->where('pc_eid', $unitEid)
            ->update(['pc_additional_info' => serialize($unitInfo)]);

        return $provEid;
    }

    /**
     * Update existing event — handles single/multi-provider and recurring variants
     */
    private function updateEvent(int $eid, array $args, $user, int $myRecurrtype, string $eventDate, string $starttime, string $endtime, int $duration, array $recurrspec, array $primaryFacilities): int
    {
        $row = DB::selectOne(
            "SELECT pc_facility, pc_startTime, pc_endTime, pc_aid, pc_eid,
                    pc_additional_info, pc_multiple, spl_dep_name, spl_unit
             FROM openemr_postcalendar_events WHERE pc_eid = ?",
            [$eid]
        );

        $recurrAffect = $args['recurr_affect'] ?? '';
        $prov         = is_array($args['form_provider'] ?? null)
            ? ($args['form_provider'][0] ?? 0)
            : ($args['form_provider'] ?? 0);

        // Resolve event date for non-recurring (start date unchanged)
        if (($args['form_date'] ?? '') === ($args['selected_date'] ?? '') && $myRecurrtype !== 3) {
            $eventDate = $args['event_start_date'] ?? $eventDate;
        }

        // Build additional_info
        $prevInfo = @unserialize($row?->pc_additional_info ?? '') ?: [];
        $facilityId = (int) ($args['facility'] ?? 0);
        $prevInfo['unit'] = in_array($facilityId, $primaryFacilities) ? 0 : 1;
        if (!empty($args['form_pc_additional_info']) && is_array($args['form_pc_additional_info'])) {
            $prevInfo = array_merge($prevInfo, $args['form_pc_additional_info']);
        }

        if ($recurrAffect === 'current') {
            // Exclude this date from recurring series, insert new single event
            $orig    = DB::selectOne("SELECT pc_recurrspec FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
            $rspec   = @unserialize($orig->pc_recurrspec ?? '') ?: [];
            $excDate = date('Ymd', strtotime($args['selected_date'] ?? $eventDate));
            $rspec['exdate'] = trim(($rspec['exdate'] ?? '') . ',' . $excDate, ',');
            DB::table('openemr_postcalendar_events')->where('pc_eid', $eid)->update(['pc_recurrspec' => serialize($rspec)]);

            $newArgs = array_merge($args, [
                'event_date'    => $eventDate,
                'duration'      => $duration * 60,
                'form_repeat'   => '0',
                'days_every_week' => '0',
                'recurrspec'    => ['event_repeat_freq' => '', 'event_repeat_freq_type' => '', 'event_repeat_on_num' => '1', 'event_repeat_on_day' => '0', 'event_repeat_on_freq' => '0', 'exdate' => ''],
                'form_enddate'  => '0000-00-00',
                'starttime'     => $starttime,
                'endtime'       => $endtime,
                'new_multiple_value' => '',
                'my_recurrtype' => 0,
                'form_pc_additional_info' => $prevInfo,
            ]);
            return $this->insertEvent($newArgs);
        }

        if ($recurrAffect === 'future') {
            $cutDate = date('Y-m-d', strtotime(($args['selected_date'] ?? $eventDate)) - 86400);
            DB::table('openemr_postcalendar_events')->where('pc_eid', $eid)->update(['pc_endDate' => $cutDate]);

            $newArgs = array_merge($args, [
                'event_date'    => $eventDate,
                'duration'      => $duration * 60,
                'recurrspec'    => $recurrspec,
                'starttime'     => $starttime,
                'endtime'       => $endtime,
                'new_multiple_value' => '',
                'my_recurrtype' => $myRecurrtype,
                'form_pc_additional_info' => $prevInfo,
            ]);
            return $this->insertEvent($newArgs);
        }

        // Standard update (all / single non-recurring)
        // Handle associated provider event (assoc_eid sync)
        $isEditEmptyProvider = false;
        if (!empty($prevInfo['assoc_eid']) && !empty($args['provider_val'])) {
            DB::table('openemr_postcalendar_events')
                ->where('pc_eid', $prevInfo['assoc_eid'])
                ->update(['pc_aid' => (int) $args['provider_val']]);
            $isEditEmptyProvider = true;

            // Sync encounter provider
            $enc = DB::selectOne(
                "SELECT encounter FROM form_encounter
                 INNER JOIN openemr_postcalendar_events ON openemr_postcalendar_events.pc_pid = form_encounter.pid
                 AND openemr_postcalendar_events.pc_eid = ?
                 ORDER BY form_encounter.date DESC LIMIT 1",
                [$prevInfo['assoc_eid']]
            );
            if ($enc?->encounter) {
                DB::table('form_encounter')
                    ->where('encounter', $enc->encounter)
                    ->update(['provider_id' => (int) $args['provider_val']]);
            }
        } elseif (empty($prevInfo['assoc_eid']) && !empty($args['provider_val'])) {
            // First-time provider assignment on existing event
            $this->assignProviderToEvent($eid, (int) $args['provider_val'], $args);
            $isEditEmptyProvider = true;
        }

        DB::table('openemr_postcalendar_events')->where('pc_eid', $eid)->update([
            'pc_catid'                    => (int) ($args['form_category'] ?? 0),
            'pc_aid'                      => (int) $prov,
            'pc_pid'                      => (int) ($args['form_pid'] ?? 0),
            'pc_title'                    => $args['form_title'] ?? '',
            'pc_time'                     => now(),
            'pc_hometext'                 => $args['form_comments'] ?? '',
            'pc_room'                     => $args['form_room'] ?? '',
            'pc_purpose'                  => $args['form_purpose'] ?? '',
            'pc_triage'                   => $args['form_triage'] ?? '',
            'pc_presenting_complaint'     => is_array($args['form_presenting_complaint'] ?? null)
                ? implode(',', $args['form_presenting_complaint'])
                : ($args['form_presenting_complaint'] ?? ''),
            'pc_presenting_complaint_other' => $args['form_complaint_other_field'] ?? '',
            'pc_additional_info'          => serialize($prevInfo),
            'pc_eventDate'                => $eventDate,
            'pc_endDate'                  => $args['form_enddate'] ?? '0000-00-00',
            'pc_duration'                 => $duration * 60,
            'pc_recurrtype'               => $myRecurrtype,
            'pc_recurrspec'               => serialize($recurrspec),
            'pc_startTime'                => $starttime,
            'pc_endTime'                  => $endtime,
            'pc_alldayevent'              => (int) ($args['form_allday'] ?? 0),
            'pc_apptstatus'               => $args['form_apptstatus'] ?? '-',
            'spl_dep_name'                => $args['form_department_speci'] ?? '',
            'spl_unit'                    => $args['form_unit_list_speci'] ?? '',
            'last_updated_by'             => $user->username,
            'pc_prefcatid'                => (int) ($args['form_prefcat'] ?? 0),
            'pc_facility'                 => $facilityId,
            'pc_billing_location'         => (int) ($args['billing_facility'] ?? $facilityId),
        ]);

        // Sync tracker apptdate/appttime
        DB::statement(
            "UPDATE patient_tracker SET apptdate = ?, appttime = ? WHERE eid = ?",
            [$eventDate, $starttime, $eid]
        );

        return $eid;
    }

    /**
     * DOBandEncounter — update DOB, manage tracker, auto-create encounter
     */
    private function handlePostSave(int $eid, string $eventDate, string $starttime, array $data, $user, bool $isEditEmptyProvider): void
    {
        $pid = (int) ($data['form_pid'] ?? 0);

        // Update DOB
        $dob = trim($data['form_dob'] ?? '');
        if ($dob && $pid) {
            DB::table('patient_data')->where('pid', $pid)->update(['DOB' => $dob]);
        }

        if (!$pid) return;

        $apptStatus = $data['form_apptstatus'] ?? '-';
        $isCheckin  = $this->isCheckin($apptStatus);
        $today      = date('Y-m-d');

        // Auto-create encounter if checked in today and global enabled
        $encounter = null;
        if ($isCheckin && $eventDate === $today && !$this->isTrackerEncounterExist($eventDate, $starttime, $pid, $eid)) {
            $encounter = $this->todaysEncounterCheck(
                $pid, $eventDate, $data['form_comments'] ?? '',
                (int) ($data['facility'] ?? 0),
                (int) ($data['billing_facility'] ?? 0),
                is_array($data['form_provider'] ?? null) ? ($data['form_provider'][0] ?? 0) : ($data['form_provider'] ?? 0),
                (int) ($data['form_category'] ?? 0)
            );
            if ($encounter) {
                DB::statement("UPDATE patient_tracker SET encounter = ? WHERE eid = ?", [$encounter, $eid]);
            }
        }

        // Manage tracker status
        $this->manageTrackerStatus(
            $eventDate, $starttime, $eid, $pid, $user->username,
            $apptStatus, $data['form_room'] ?? '', $encounter, $isEditEmptyProvider ? 1 : 0
        );
    }

    public function manageTrackerStatus(string $apptdate, string $appttime, int $eid, int $pid, string $user, string $status = '', string $room = '', ?int $encId = null, int $isProviderAppt = 0): ?int
    {
        // Only for non-recurring appointments
        $appt = DB::selectOne(
            "SELECT pc_recurrtype FROM openemr_postcalendar_events WHERE pc_eid = ?",
            [$eid]
        );
        if ($appt && (int) $appt->pc_recurrtype !== 0) return null;

        $datetime = date('Y-m-d H:i:s');

        $tracker = DB::selectOne(
            "SELECT pt.id, pt.lastseq, pt.encounter,
                    pte.room AS lastroom, pte.status AS laststatus
             FROM patient_tracker pt
             LEFT JOIN patient_tracker_element pte
               ON pte.pt_tracker_id = pt.id AND pt.lastseq = pte.seq
             WHERE pt.apptdate = ? AND pt.appttime = ? AND pt.eid = ? AND pt.pid = ?",
            [$apptdate, $appttime, $eid, $pid]
        );

        if (!$tracker) {
            $trackerId = DB::table('patient_tracker')->insertGetId([
                'date'                   => $datetime,
                'apptdate'               => $apptdate,
                'appttime'               => $appttime,
                'eid'                    => $eid,
                'pid'                    => $pid,
                'original_user'          => $user,
                'encounter'              => $encId ?? 0,
                'lastseq'                => 1,
                'is_provider_appointment'=> $isProviderAppt,
            ]);
            if ($status || $room) {
                DB::table('patient_tracker_element')->insert([
                    'pt_tracker_id'           => $trackerId,
                    'start_datetime'          => $datetime,
                    'user'                    => $user,
                    'status'                  => $status,
                    'room'                    => $room,
                    'seq'                     => 1,
                    'is_provider_appointment' => $isProviderAppt,
                ]);
            }
        } else {
            $trackerId = $tracker->id;
            if ($status !== $tracker->laststatus || $room !== $tracker->lastroom) {
                $newSeq = $tracker->lastseq + 1;
                DB::table('patient_tracker')->where('id', $trackerId)->update(['lastseq' => $newSeq]);
                DB::table('patient_tracker_element')->insert([
                    'pt_tracker_id'           => $trackerId,
                    'start_datetime'          => $datetime,
                    'user'                    => $user,
                    'status'                  => $status,
                    'room'                    => $room,
                    'seq'                     => $newSeq,
                    'is_provider_appointment' => $isProviderAppt,
                ]);
            }
            if ($encId) {
                DB::table('patient_tracker')->where('id', $trackerId)->update(['encounter' => $encId]);
            }
        }

        // Sync status on calendar event
        $pc = DB::selectOne("SELECT pc_apptstatus, pc_room FROM openemr_postcalendar_events WHERE pc_eid = ?", [$eid]);
        if ($pc && $status !== $pc->pc_apptstatus) {
            DB::table('openemr_postcalendar_events')->where('pc_eid', $eid)->update(['pc_apptstatus' => $status]);
        }
        if ($pc && $room !== $pc->pc_room) {
            DB::table('openemr_postcalendar_events')->where('pc_eid', $eid)->update(['pc_room' => $room]);
        }

        return $trackerId;
    }

    private function isCheckin(string $status): bool
    {
        $row = DB::selectOne(
            "SELECT toggle_setting_1 FROM list_options
             WHERE list_id = 'apptstat' AND option_id = ? AND activity = 1",
            [$status]
        );
        return !empty($row?->toggle_setting_1);
    }

    private function isTrackerEncounterExist(string $apptdate, string $appttime, int $pid, int $eid): bool
    {
        $enc = DB::selectOne(
            "SELECT encounter FROM patient_tracker
             WHERE apptdate = ? AND appttime = ? AND eid = ? AND pid = ?",
            [$apptdate, $appttime, $eid, $pid]
        );
        if (!$enc || !$enc->encounter) return false;
        $today = DB::selectOne(
            "SELECT id FROM form_encounter WHERE DATE(date) = ? AND pid = ?",
            [$apptdate, $pid]
        );
        return (bool) $today;
    }

    private function todaysEncounterCheck(int $pid, string $date, string $reason, int $facilityId, int $billingFacilityId, int $providerId, int $catId): ?int
    {
        // Check if encounter already exists today
        $existing = DB::selectOne(
            "SELECT encounter FROM form_encounter WHERE pid = ? AND DATE(date) = ? LIMIT 1",
            [$pid, $date]
        );
        if ($existing) return (int) $existing->encounter;

        // Create new encounter
        $enc = DB::table('form_encounter')->insertGetId([
            'date'             => $date . ' ' . date('H:i:s'),
            'reason'           => $reason,
            'facility_id'      => $facilityId,
            'billing_facility' => $billingFacilityId,
            'provider_id'      => $providerId,
            'pc_catid'         => $catId,
            'pid'              => $pid,
            'encounter'        => $this->nextEncounterId(),
        ]);

        DB::table('forms')->insert([
            'date'       => now(),
            'encounter'  => $enc,
            'form_name'  => 'New Patient Encounter',
            'form_id'    => $enc,
            'formdir'    => 'newpatient',
            'pid'        => $pid,
            'authorized' => 1,
        ]);

        return (int) $enc;
    }

    private function nextEncounterId(): int
    {
        return ((int) DB::selectOne("SELECT MAX(encounter) AS m FROM form_encounter")?->m) + 1;
    }

    private function getPrimaryFacilityIds(): array
    {
        $rows = DB::select("SELECT id FROM facility WHERE primary_business_entity = 1");
        return array_column(array_map(fn($r) => (array) $r, $rows), 'id');
    }

    private function getProvidersForFacility(int $facilityId, string $date): array
    {
        $facility = DB::selectOne("SELECT name FROM facility WHERE id = ?", [$facilityId]);
        $facilityName = $facility?->name ?? '';

        $query = "SELECT u.id, u.username, u.facility_id, u.fname, u.mname, u.lname, f.primary_business_entity
                  FROM users u
                  JOIN facility f ON u.facility_id = f.id
                  WHERE u.authorized != 0 AND u.active = 1 AND u.facility = ?";

        $params = [$facilityName];

        // AE facility day-of-week filter (facility id 142)
        if ($facilityId === 142) {
            $dayName = date('l', strtotime($date));
            $query  .= " AND u.info LIKE ?";
            $params[] = "%$dayName%";
        }

        $query .= " ORDER BY u.lname, u.fname";
        return array_map(fn($r) => (array) $r, DB::select($query, $params));
    }
}
