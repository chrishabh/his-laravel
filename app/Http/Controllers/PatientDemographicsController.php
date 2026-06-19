<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PatientDemographicsController extends Controller
{
    // ─── GET /api/patients/{pid}/demographics ─────────────────────────────────
    // Mirrors: demographics.php full data load (set_pid)
    // Returns ALL data blocks the page needs in one call

    public function show(int $pid, Request $request)
    {
        $username      = $request->user()->username;
        $userGroups    = $this->getUserGroups($username);
        $pharmacyId    = $this->resolvePharmacyId($username);

        // ── Core patient data ─────────────────────────────────────────────────
        $pd = DB::selectOne("SELECT * FROM patient_data WHERE pid = ?", [$pid]);
        if (!$pd) {
            return response()->json(['message' => 'Patient not found.'], 404);
        }
        $pd = (array) $pd;

        // Dynamic pharmacy ID column (mirrors $result['sjmc_id'])
        $registeredAt = $pd['registered_at'] ?? '';
        $pd['sjmc_id']  = $pd[$registeredAt . '_id'] ?? null;
        $pd['non_sjmc'] = $pd['non_' . $registeredAt] ?? null;

        // ── Employer data ─────────────────────────────────────────────────────
        $employer = (array) (DB::selectOne(
            "SELECT * FROM employer_data WHERE pid = ? ORDER BY id DESC LIMIT 1",
            [$pid]
        ) ?? []);

        // ── E-sign log ────────────────────────────────────────────────────────
        $esignLog = DB::select(
            "SELECT u.fname AS ufname, u.mname AS umname, u.lname AS ulname,
                    esign.datetime, esign.is_lock
             FROM esign_signatures AS esign
             LEFT JOIN users u ON esign.uid = u.id
             WHERE esign.tid = ? AND esign.table = 'patient_data'
             ORDER BY esign.datetime DESC",
            [$pid]
        );
        $esignLog   = array_map(fn($r) => (array) $r, $esignLog);
        $trackerLock = !empty($esignLog) && $esignLog[0]['is_lock'];

        // ── Deceased / risk flags ─────────────────────────────────────────────
        $isDeceased = !empty($pd['deceased_date']) && !empty($pd['deceased_tiem']);
        $isAdmin    = !empty(array_intersect(['Administrators', 'Admin'], $userGroups));
        $viewOnly   = $isDeceased && !$isAdmin;

        // Patient risk from latest appointment
        $appt = (array) (DB::selectOne(
            "SELECT pc_suicidal_risk, pc_prisoner_risk, pc_gunshot_risk,
                    pc_infectious_case, pc_scale
             FROM openemr_postcalendar_events
             WHERE pc_pid = ?
             ORDER BY pc_pid DESC LIMIT 1",
            [$pid]
        ) ?? []);
        $riskInfo = $this->buildRiskInfo($appt);

        // ── Additional IDs ─────────────────────────────────────────────────────
        $additionalIds = DB::select(
            "SELECT id_type, id_num FROM patient_ids WHERE pid = ?", [$pid]
        );

        // ── Contacts & emails ─────────────────────────────────────────────────
        $patContacts  = DB::select("SELECT contact_type, contact_number FROM contact_numbers WHERE pid = ? AND type = 'PATIENT'", [$pid]);
        $patEmails    = DB::select("SELECT email FROM contact_emails WHERE pid = ? AND type = 'PATIENT'", [$pid]);
        $grdContacts  = DB::select("SELECT contact_type, contact_number FROM contact_numbers WHERE pid = ? AND type = 'GUARDIAN'", [$pid]);
        $grdEmails    = DB::select("SELECT email FROM contact_emails WHERE pid = ? AND type = 'GUARDIAN'", [$pid]);
        $wardContacts = DB::select("SELECT contact_type, contact_number FROM contact_numbers WHERE pid = ? AND type = 'WARD_OF_STATE'", [$pid]);

        // ── NOK entries ───────────────────────────────────────────────────────
        $pdRef    = DB::selectOne("SELECT id FROM patient_data WHERE pid = ?", [$pid]);
        $pdRefId  = $pdRef?->id ?? $pid;
        $nokExtra = DB::select("SELECT * FROM patient_data_intrest_party WHERE pid = ?", [$pid]);

        // NOK IDs & contacts keyed by nok_id
        $nokIdsAll  = DB::select("SELECT * FROM nok_ids WHERE pid = ?",     [$pid]);
        $nokCntsAll = DB::select("SELECT * FROM nok_contact WHERE pid = ?", [$pid]);
        $nokIdsMap  = [];
        $nokCntsMap = [];
        foreach ($nokIdsAll  as $r) { $nokIdsMap[(int) $r->nok_id][]  = (array) $r; }
        foreach ($nokCntsAll as $r) { $nokCntsMap[(int) $r->nok_id][] = (array) $r; }

        // First NOK from patient_data fields
        $firstNok = null;
        if (!empty($pd['nok_fname']) || !empty($pd['nok_lname'])) {
            $firstNok = [
                'source'       => 'patient_data',
                'nok_ref_id'   => $pdRefId,
                'title'        => $pd['nok_title']        ?? '',
                'fname'        => $pd['nok_fname']        ?? '',
                'mname'        => $pd['nok_mname']        ?? '',
                'lname'        => $pd['nok_lname']        ?? '',
                'maiden'       => $pd['nok_maiden']       ?? '',
                'relationship' => $pd['nok_relationship'] ?? '',
                'address'      => $pd['nok_aaddress']     ?? '',
                'town'         => $pd['nok_state']        ?? '',
                'same_as'      => $pd['nok_same_as']      ?? '',
                'kin_mobile'   => $pd['kin_mobile']        ?? '',
                'ids'          => $nokIdsMap[$pdRefId]    ?? [],
                'contacts'     => $nokCntsMap[$pdRefId]   ?? [],
            ];
        }

        // ── Care plan / treatment summary ─────────────────────────────────────
        $carePlan = DB::selectOne(
            "SELECT plan, id FROM form_lt_doctor_notes WHERE pid = ? ORDER BY date DESC LIMIT 1",
            [$pid]
        );

        $surgeryData = DB::selectOne(
            "SELECT surgry_text, chemotext FROM surgery_data_progressnotes WHERE pid = ? LIMIT 1",
            [$pid]
        );

        // Nursing care plan
        $nursingPlan = DB::selectOne(
            "SELECT id, ward, general_plan, icu_system_category FROM form_lt_nursing_care_plan_general
             WHERE pid = ? ORDER BY date DESC, id DESC LIMIT 1",
            [$pid]
        );

        // ── Radiology summary ─────────────────────────────────────────────────
        $radiology = DB::select(
            "SELECT scan, area, date, impression, id FROM radiology_summary
             WHERE pid = ? ORDER BY create_date DESC LIMIT 100",
            [$pid]
        );

        // ── Chemo regime cycles ───────────────────────────────────────────────
        $chemoRegimes = DB::select(
            "SELECT t1.id, t2.regime_name, t2.cycle, t2.regime_date, t2.regime_id
             FROM form_lt_cpd_chemotherapy_admission t1
             JOIN form_lt_nopd_chemotherapy_regime t2 ON t2.id = t1.regime_id
             JOIN forms t3 ON t1.id = t3.form_id AND t3.formdir = 'lt_cpd_chemotherapy_admission'
             WHERE t1.pid = ? AND t3.deleted = 0
             ORDER BY t1.id DESC",
            [$pid]
        );

        // ── Encounters list ───────────────────────────────────────────────────
        $encounters = DB::select(
            "SELECT fe.encounter, fe.date, fe.pharma_id,
                    opc.pc_catname
             FROM form_encounter fe
             LEFT JOIN openemr_postcalendar_categories opc ON fe.pc_catid = opc.pc_catid
             WHERE fe.pid = ?
             ORDER BY fe.date DESC, fe.id DESC",
            [$pid]
        );

        // ── Allergies ─────────────────────────────────────────────────────────
        $allergies = DB::select(
            "SELECT title, diagnosis FROM lists
             WHERE type = 'allergy' AND pid = ? AND enddate IS NULL",
            [$pid]
        );

        // ── Registration meta ─────────────────────────────────────────────────
        $regDate = !empty($pd['regdate']) ? date('d/m/Y', strtotime($pd['regdate'])) : '';

        $registeredBy = '';
        if (!empty($pd['last_updated_by'])) {
            $reg = DB::selectOne("SELECT username FROM users WHERE id = ?", [$pd['last_updated_by']]);
            $registeredBy = $reg?->username ?? '';
        } elseif (!empty($pd['cellma_pat_use_created_by'])) {
            $registeredBy = $pd['cellma_pat_use_created_by'];
        }

        $pharmacyShortName = '';
        if ($registeredAt) {
            $ps = DB::selectOne("SELECT short_name FROM pharmacy_list WHERE pharmacy_id = ?", [$registeredAt]);
            $pharmacyShortName = $ps?->short_name ?? '';
        }

        $nationalPatientId = $pd['national_patient_id'] ?? '';

        // ── Role/permission flags ─────────────────────────────────────────────
        $restrictedRoles = ['Inventory Manager', 'Pharmacist', 'Supervisor', 'Assistant', 'Lab Technician'];
        $isPharma        = !empty(array_diff($userGroups, $restrictedRoles));

        $canEditDemographics = !$trackerLock && array_intersect([
            'SeniorMedicalRecords', 'Medical Records Officer', 'Administrators',
            'Front Office', 'Pharmacist', 'Senior Pharmacist', 'Physicians',
        ], $userGroups);

        // ── Lock history ──────────────────────────────────────────────────────
        $lockHistory = DB::selectOne(
            "SELECT COUNT(*) AS cnt FROM profile_lock_logs WHERE pid = ?", [$pid]
        );
        $hasLockHistory = (int) ($lockHistory?->cnt ?? 0) > 0;

        // ── Chemotherapy form count ───────────────────────────────────────────
        $chemoCount = DB::selectOne(
            "SELECT COUNT(*) AS total FROM forms WHERE pid = ? AND form_name = 'Chemotherapy Admission' AND deleted = 0",
            [$pid]
        );

        return response()->json([
            'patient'             => $pd,
            'employer'            => $employer,
            'esign_log'           => $esignLog,
            'tracker_lock'        => $trackerLock,
            'is_deceased'         => $isDeceased,
            'view_only'           => $viewOnly,
            'is_admin'            => $isAdmin,
            'is_pharma'           => $isPharma,
            'can_edit_demographics' => !empty($canEditDemographics),
            'has_lock_history'    => $hasLockHistory,
            'national_patient_id' => $nationalPatientId,
            'registered_at'       => $registeredAt,
            'registered_at_short' => $pharmacyShortName,
            'registered_by'       => $registeredBy,
            'registration_date'   => $regDate,
            'risk'                => $riskInfo,
            'user_groups'         => $userGroups,
            'additional_ids'      => array_map(fn($r) => (array) $r, $additionalIds),
            'contacts'            => [
                'patient'  => ['numbers' => array_map(fn($r) => (array) $r, $patContacts),  'emails' => array_map(fn($r) => (array) $r, $patEmails)],
                'guardian' => ['numbers' => array_map(fn($r) => (array) $r, $grdContacts),  'emails' => array_map(fn($r) => (array) $r, $grdEmails)],
                'ward'     => ['numbers' => array_map(fn($r) => (array) $r, $wardContacts)],
            ],
            'nok'                 => [
                'first'     => $firstNok,
                'extra'     => array_map(function ($nok) use ($nokIdsMap, $nokCntsMap) {
                    $nok = (array) $nok;
                    $nok['ids']      = $nokIdsMap[(int) ($nok['id'] ?? 0)] ?? [];
                    $nok['contacts'] = $nokCntsMap[(int) ($nok['id'] ?? 0)] ?? [];
                    return $nok;
                }, $nokExtra),
            ],
            'care_plan'           => $carePlan ? (array) $carePlan : null,
            'surgery_data'        => $surgeryData ? (array) $surgeryData : null,
            'nursing_plan'        => $nursingPlan ? (array) $nursingPlan : null,
            'radiology'           => array_map(fn($r) => (array) $r, $radiology),
            'chemo_regimes'       => array_map(fn($r) => (array) $r, $chemoRegimes),
            'chemo_form_count'    => (int) ($chemoCount?->total ?? 0),
            'encounters'          => array_map(fn($r) => (array) $r, $encounters),
            'allergies'           => array_map(fn($r) => (array) $r, $allergies),
        ]);
    }

    // ─── PUT /api/patients/{pid}/demographics ─────────────────────────────────
    // Mirrors: demographics_save.php (update patient_data + employer_data + intrest_party)

    public function update(int $pid, Request $request)
    {
        $username  = $request->user()->username;
        $pharmaId  = $this->resolvePharmacyId($username);

        $data = $request->input('patient_data', []);
        $emp  = $request->input('employer_data', []);

        if (empty($data)) {
            return response()->json(['message' => 'No data provided.'], 422);
        }

        // Snapshot old address for previous_address table
        $old = (array) (DB::selectOne(
            "SELECT street, address_line_2, district, county, town, postal_code, country_code FROM patient_data WHERE pid = ?",
            [$pid]
        ) ?? []);

        // ── Track changes ──────────────────────────────────────────────────
        $existing = (array) (DB::selectOne("SELECT * FROM patient_data WHERE pid = ?", [$pid]) ?? []);
        foreach ($data as $field => $newVal) {
            $oldVal = $existing[$field] ?? '';
            if ((string) $oldVal !== (string) $newVal) {
                DB::table('track_demographic')->insert([
                    'pid'          => $pid,
                    'group_value'  => '',
                    'update_field' => $field,
                    'update_value' => $newVal,
                    'old_value'    => $oldVal,
                    'new_value'    => $newVal,
                    'user'         => $username,
                    'location'     => $pharmaId,
                    'action_type'  => 'Updated',
                ]);
            }
        }

        // ── Update patient_data ────────────────────────────────────────────
        $data['profile_completed'] = 1;
        DB::table('patient_data')->where('pid', $pid)->update($data);

        // ── Update employer_data ───────────────────────────────────────────
        if (!empty($emp)) {
            $empExists = DB::selectOne("SELECT id FROM employer_data WHERE pid = ?", [$pid]);
            if ($empExists) {
                DB::table('employer_data')->where('pid', $pid)->update($emp);
            } else {
                $emp['pid'] = $pid;
                DB::table('employer_data')->insert($emp);
            }
        }

        // ── Store previous address if changed ──────────────────────────────
        $addrFields = ['street', 'address_line_2', 'district', 'county', 'town', 'postal_code', 'country_code'];
        $changed    = false;
        foreach ($addrFields as $f) {
            if (($old[$f] ?? '') !== ($data[$f] ?? $old[$f] ?? '')) {
                $changed = true;
                break;
            }
        }
        if ($changed && !empty(array_filter(array_intersect_key($old, array_flip($addrFields))))) {
            DB::table('previous_address')->insert([
                'pid'            => $pid,
                'street'         => $old['street']         ?? '',
                'address_line_2' => $old['address_line_2'] ?? '',
                'district'       => $old['district']       ?? '',
                'county'         => $old['county']         ?? '',
                'town'           => $old['town']           ?? '',
                'postal_code'    => $old['postal_code']    ?? '',
                'country_code'   => $old['country_code']   ?? '',
            ]);
        }

        // ── Replace NOK interested party entries ───────────────────────────
        $nokEntries = $request->input('nok_entries', null);
        if ($nokEntries !== null) {
            DB::table('patient_data_intrest_party')->where('pid', $pid)->delete();
            foreach ((array) $nokEntries as $nok) {
                DB::table('patient_data_intrest_party')->insert([
                    'pid'                       => $pid,
                    'form_ip_pateint_type'       => $nok['form_ip_pateint_type']       ?? '',
                    'text_ip_title'              => $nok['text_ip_title']              ?? '',
                    'form_ip_fname'              => $nok['form_ip_fname']              ?? '',
                    'form_ip_mname'              => $nok['form_ip_mname']              ?? '',
                    'form_ip_surname'            => $nok['form_ip_surname']            ?? '',
                    'form_ip_dob'                => $nok['form_ip_dob']                ?? '',
                    'form_ip_gender'             => $nok['form_ip_gender']             ?? '',
                    'form_ip_phone'              => $nok['form_ip_phone']              ?? '',
                    'form_ip_email'              => $nok['form_ip_email']              ?? '',
                    'form_ip_ethnicity'          => $nok['form_ip_ethnicity']          ?? '',
                    'form_ip_occupation'         => $nok['form_ip_occupation']         ?? '',
                    'form_ip_relationship'       => $nok['form_ip_relationship']       ?? '',
                    'form_ip_nok_lwP'            => $nok['form_ip_nok_lwP']            ?? '',
                    'form_ip_address_line_1'     => $nok['form_ip_address_line_1']     ?? '',
                    'form_ip_address_line_2'     => $nok['form_ip_address_line_2']     ?? '',
                    'form_ip_county'             => $nok['form_ip_county']             ?? '',
                    'form_ip_town'               => $nok['form_ip_town']               ?? '',
                    'form_ip_nok_country'        => $nok['form_ip_nok_country']        ?? '',
                    'form_ip_nok_aware_of_illness'=> $nok['form_ip_nok_aware_of_illness'] ?? '',
                    'form_ip_notes'              => $nok['form_ip_notes']              ?? '',
                    'form_ip_district'           => $nok['form_ip_district']           ?? '',
                    'form_ip_eme_check'          => $nok['form_ip_eme_check']          ?? '',
                    'status'                     => 1,
                    'created_date'               => now()->format('Y-m-d H:i:s'),
                ]);
            }
        }

        return response()->json(['success' => true, 'message' => 'Demographics updated.']);
    }

    // ─── POST /api/patients/{pid}/surgery ─────────────────────────────────────
    // Mirrors: savechemoAndSurgery.php mode=surgery_save_data

    public function saveSurgery(int $pid, Request $request)
    {
        $request->validate(['data' => 'required|string']);
        $text      = $request->input('data');
        $encounter = (int) $request->input('encounter', 0);

        $exists = DB::selectOne("SELECT COUNT(*) AS cnt FROM surgery_data_progressnotes WHERE pid = ?", [$pid]);
        if ((int) $exists->cnt > 0) {
            DB::table('surgery_data_progressnotes')->where('pid', $pid)->update(['surgry_text' => $text]);
        } else {
            DB::table('surgery_data_progressnotes')->insert([
                'pid'             => $pid,
                'surgry_text'     => $text,
                'chemotext'       => DB::raw("''"),
                'surgery_chekbox' => 'surgery',
                'encounter'       => $encounter,
            ]);
        }

        return response()->json(['success' => true]);
    }

    // ─── POST /api/patients/{pid}/chemo ───────────────────────────────────────
    // Mirrors: savechemoAndSurgery.php mode=chemo_save_data

    public function saveChemo(int $pid, Request $request)
    {
        $request->validate(['data' => 'required|string']);
        $text      = $request->input('data');
        $encounter = (int) $request->input('encounter', 0);

        $exists = DB::selectOne("SELECT COUNT(*) AS cnt FROM surgery_data_progressnotes WHERE pid = ?", [$pid]);
        if ((int) $exists->cnt > 0) {
            DB::table('surgery_data_progressnotes')->where('pid', $pid)->update(['chemotext' => $text]);
        } else {
            DB::table('surgery_data_progressnotes')->insert([
                'pid'             => $pid,
                'chemotext'       => $text,
                'surgry_text'     => DB::raw("''"),
                'surgery_chekbox' => 'chemo',
                'encounter'       => $encounter,
            ]);
        }

        return response()->json(['success' => true]);
    }

    // ─── POST /api/patients/{pid}/radiology ───────────────────────────────────
    // Mirrors: saveRadiologySummary.php (insert or update)

    public function saveRadiology(int $pid, Request $request)
    {
        $request->validate([
            'scan'       => 'nullable|string',
            'area'       => 'nullable|string',
            'date'       => 'nullable|string',
            'impression' => 'nullable|string',
        ]);

        $rowId     = (int) $request->input('rowId', 0);
        $encounter = (int) $request->input('encounter', 0);

        if ($rowId === 0) {
            $id = DB::table('radiology_summary')->insertGetId([
                'pid'        => $pid,
                'encounter'  => $encounter,
                'scan'       => $request->input('scan', ''),
                'area'       => $request->input('area', ''),
                'date'       => $request->input('date', ''),
                'impression' => $request->input('impression', ''),
            ]);
        } else {
            DB::table('radiology_summary')->where('id', $rowId)->update([
                'encounter'  => $encounter,
                'scan'       => $request->input('scan', ''),
                'area'       => $request->input('area', ''),
                'date'       => $request->input('date', ''),
                'impression' => $request->input('impression', ''),
            ]);
            $id = $rowId;
        }

        return response()->json(['id' => $id]);
    }

    // ─── DELETE /api/patients/{pid}/radiology/{id} ────────────────────────────
    // Mirrors: deleteRadiologySummary.php

    public function deleteRadiology(int $pid, int $id)
    {
        DB::table('radiology_summary')->where('id', $id)->where('pid', $pid)->delete();
        return response()->json(['success' => true]);
    }

    // ─── POST /api/patients/{pid}/esign ───────────────────────────────────────
    // Mirrors: esignAjax1.php — verify password and sign patient_data

    public function esign(int $pid, Request $request)
    {
        $request->validate(['password' => 'required|string']);

        $userId   = $request->user()->id;
        $username = $request->user()->username;

        // Validate password against users_secure
        $secure = DB::selectOne(
            "SELECT password, salt FROM users_secure WHERE BINARY username = ?",
            [$username]
        );

        if (!$secure) {
            return response()->json(['status' => false, 'message' => 'User not found.'], 401);
        }

        $hash = $this->oemrPasswordHash($request->password, $secure->salt);
        if ($hash !== $secure->password) {
            return response()->json(['status' => false, 'message' => 'Invalid password.'], 401);
        }

        // Insert e-sign row
        DB::table('esign_signatures')->insert([
            'tid'            => $pid,
            'table'          => 'patient_data',
            'uid'            => $userId,
            'datetime'       => now(),
            'is_lock'        => 1,
            'hash'           => 1,
            'amendment'      => $request->input('amendment', ''),
            'signature_hash' => 1,
        ]);

        return response()->json(['status' => true, 'message' => 'Demographics signed successfully.']);
    }

    // ─── GET /api/patients/{pid}/demographics/edit ──────────────────────────────
    // Mirrors: demographics_edit.php — all form data needed to render the edit form

    public function demographicsEditLoad(int $pid, Request $request)
    {
        $pd = DB::selectOne("SELECT * FROM patient_data WHERE pid = ?", [$pid]);
        if (!$pd) {
            return response()->json(['message' => 'Patient not found.'], 404);
        }
        $pd = (array) $pd;

        $employer = (array) (DB::selectOne(
            "SELECT * FROM employer_data WHERE pid = ? ORDER BY id DESC LIMIT 1", [$pid]
        ) ?? []);

        // ── Additional IDs ─────────────────────────────────────────────────────
        $additionalIds = array_map(
            fn($r) => (array) $r,
            DB::select("SELECT * FROM patient_ids WHERE pid = ?", [$pid])
        );

        // ── Contacts & emails ──────────────────────────────────────────────────
        $patContacts  = array_map(fn($r) => (array) $r, DB::select("SELECT * FROM contact_numbers WHERE pid = ? AND type = 'PATIENT'", [$pid]));
        $patEmails    = array_map(fn($r) => (array) $r, DB::select("SELECT * FROM contact_emails WHERE pid = ? AND type = 'PATIENT'", [$pid]));
        $grdContacts  = array_map(fn($r) => (array) $r, DB::select("SELECT * FROM contact_numbers WHERE pid = ? AND type = 'GUARDIAN'", [$pid]));
        $grdEmails    = array_map(fn($r) => (array) $r, DB::select("SELECT * FROM contact_emails WHERE pid = ? AND type = 'GUARDIAN'", [$pid]));
        $wardContacts = array_map(fn($r) => (array) $r, DB::select("SELECT * FROM contact_numbers WHERE pid = ? AND type = 'WARD_OF_STATE'", [$pid]));

        // ── NOK entries ────────────────────────────────────────────────────────
        $pdRef   = DB::selectOne("SELECT id FROM patient_data WHERE pid = ?", [$pid]);
        $pdRefId = $pdRef?->id ?? $pid;

        $nokRows    = array_map(fn($r) => (array) $r, DB::select("SELECT * FROM patient_data_intrest_party WHERE pid = ? ORDER BY id", [$pid]));
        $nokIdsAll  = DB::select("SELECT * FROM nok_ids WHERE pid = ?", [$pid]);
        $nokCntsAll = DB::select("SELECT * FROM nok_contact WHERE pid = ?", [$pid]);
        $nokIdsMap  = [];
        $nokCntsMap = [];
        foreach ($nokIdsAll  as $r) { $nokIdsMap[(int) $r->nok_id][]  = (array) $r; }
        foreach ($nokCntsAll as $r) { $nokCntsMap[(int) $r->nok_id][] = (array) $r; }

        // ── List options (all lists the edit form needs) ───────────────────────
        $listIds = [
            'title', 'sex', 'ethnicity', 'religious_affiliation', 'marital',
            'country', 'language', 'employment_list', 'education_list',
            'sector_list', 'Occupation', 'verification_status',
            'ae_verification_status', 'ae_additional_status',
            'yes_no', 'relationship_lists', 'pd_contact_type',
            'pd_guardian_minor_relationship', 'guardian_adult_relationship',
            'pd_ward_adult_relationship', 'pd_ward_minor_relationship', 'pd_nok_same_as',
            'pd_additional_id_type', 'pd_nok_id_type',
            'pd_country_with_other', 'pd_nationality_with_other',
            'pd_language_common', 'pd_employment_type',
        ];
        $placeholders = implode(',', array_fill(0, count($listIds), '?'));
        $loRows = DB::select(
            "SELECT list_id, option_id, title, is_default FROM list_options
             WHERE list_id IN ($placeholders) AND activity = 1 ORDER BY seq, title",
            $listIds
        );
        $listOptions = [];
        foreach ($loRows as $r) {
            $listOptions[$r->list_id][] = ['option_id' => $r->option_id, 'title' => $r->title, 'is_default' => (bool) $r->is_default];
        }

        // ── Towns ──────────────────────────────────────────────────────────────
        $towns = array_column(
            array_map(fn($r) => (array) $r, DB::select("SELECT DISTINCT town FROM town_county_mapping ORDER BY town")),
            'town'
        );

        // ── Staff positions & institutions ────────────────────────────────────
        $staffPositions = array_map(
            fn($r) => (array) $r,
            DB::select("SELECT id, name FROM gacl_aro_groups WHERE id NOT IN (10,11) ORDER BY name")
        );
        $institutions = array_map(
            fn($r) => (array) $r,
            DB::select("SELECT DISTINCT pharmacy_id, name FROM pharmacy_list WHERE name != '' ORDER BY name")
        );

        return response()->json([
            'patient'         => $pd,
            'employer'        => $employer,
            'additional_ids'  => $additionalIds,
            'contacts'        => [
                'patient'  => ['numbers' => $patContacts,  'emails' => $patEmails],
                'guardian' => ['numbers' => $grdContacts,  'emails' => $grdEmails],
                'ward'     => ['numbers' => $wardContacts],
            ],
            'nok'             => [
                'pd_ref_id' => $pdRefId,
                'rows'      => $nokRows,
                'ids_map'   => $nokIdsMap,
                'cnts_map'  => $nokCntsMap,
            ],
            'list_options'    => $listOptions,
            'towns'           => $towns,
            'staff_positions' => $staffPositions,
            'institutions'    => $institutions,
        ]);
    }

    // ─── PUT /api/patients/{pid}/demographics/edit ────────────────────────────
    // Mirrors: demographics_edit_save.php — full update of all demographics_edit tabs

    public function demographicsEditSave(int $pid, Request $request)
    {
        $pd = DB::selectOne("SELECT id FROM patient_data WHERE pid = ?", [$pid]);
        if (!$pd) {
            return response()->json(['message' => 'Patient not found.'], 404);
        }
        $pdRefId = $pd->id;

        $username = $request->user()->username;
        $userId   = $request->user()->id;

        // ── Helper: parse dd/mm/yyyy → yyyy-mm-dd ──────────────────────────────
        $parseDate = function (?string $v): ?string {
            if (!$v) return null;
            $p = explode('/', $v);
            return count($p) === 3 ? "{$p[2]}-{$p[1]}-{$p[0]}" : null;
        };

        $d = $request->input('patient_data', []);
        $e = $request->input('employer_data', []);

        // ── Main patient_data update ───────────────────────────────────────────
        DB::table('patient_data')->where('pid', $pid)->update([
            // Personal
            'title'                     => $d['title']                     ?? null,
            'fname'                     => $d['fname']                     ?? null,
            'mname'                     => $d['mname']                     ?? null,
            'lname'                     => $d['lname']                     ?? null,
            'mafname'                   => $d['mafname']                   ?? null,
            'patient_alias'             => $d['patient_alias']             ?? null,
            'sex'                       => $d['sex']                       ?? null,
            'DOB'                       => $parseDate($d['DOB'] ?? null),
            'dob_unknown'               => isset($d['dob_unknown']) ? (int) $d['dob_unknown'] : 0,
            'infant_time_of_birth'      => $d['infant_time_of_birth']      ?? null,
            'guardian_ward_flag'        => $d['guardian_ward_flag']        ?? null,
            // Adult fields
            'marital'                   => $d['marital']                   ?? null,
            'dom'                       => $parseDate($d['dom'] ?? null),
            'ethnicity'                 => $d['ethnicity']                 ?? null,
            'ethnicity_other'           => $d['ethnicity_other']           ?? null,
            'religion'                  => $d['religion']                  ?? null,
            'religion_other'            => $d['religion_other']            ?? null,
            'educational_level'         => $d['educational_level']         ?? null,
            'educational_level_other'   => $d['educational_level_other']   ?? null,
            'place_of_birth'            => $d['place_of_birth']            ?? null,
            'place_of_birth_other'      => $d['place_of_birth_other']      ?? null,
            'stats_nationality'         => $d['stats_nationality']         ?? null,
            'stats_nationality_other'   => $d['stats_nationality_other']   ?? null,
            'residency'                 => $d['residency']                 ?? null,
            'language'                  => is_array($d['language'] ?? null) ? implode(',', $d['language']) : ($d['language'] ?? null),
            'interpretter'              => isset($d['interpretter']) ? (int) $d['interpretter'] : 0,
            // Mother
            'link_baby_mother'          => isset($d['link_baby_mother']) ? (int) $d['link_baby_mother'] : 0,
            'linked_pid'                => isset($d['linked_pid']) ? (int) $d['linked_pid'] : 0,
            'mothername'                => $d['mothername']                ?? null,
            'mofname'                   => $d['mofname']                   ?? null,
            'momname'                   => $d['momname']                   ?? null,
            'molname'                   => $d['molname']                   ?? null,
            'momaiden'                  => $d['momaiden']                  ?? null,
            'mother_nid'                => $d['mother_nid']                ?? null,
            'mother_dob'                => $parseDate($d['mother_dob'] ?? null),
            'moaddress'                 => $d['moaddress']                 ?? null,
            'motown'                    => $d['motown']                    ?? null,
            'moreligion'                => $d['moreligion']                ?? null,
            'moreligion_other'          => $d['moreligion_other']          ?? null,
            'momarital'                 => $d['momarital']                 ?? null,
            'modom'                     => $parseDate($d['modom'] ?? null),
            'mother_ethnicity'          => $d['mother_ethnicity']          ?? null,
            'mother_ethnicity_other'    => $d['mother_ethnicity_other']    ?? null,
            'mother_occ_status'         => $d['mother_occ_status']         ?? null,
            'mother_occ_other'          => $d['mother_occ_other']          ?? null,
            'mother_emp_type'           => $d['mother_emp_type']           ?? null,
            'mother_pvt_doc'            => $d['mother_pvt_doc']            ?? null,
            'mother_pvt_doc_name'       => $d['mother_pvt_doc_name']       ?? null,
            'mother_lang'               => is_array($d['mother_lang'] ?? null) ? implode(',', $d['mother_lang']) : ($d['mother_lang'] ?? null),
            // Father
            'link_baby_father'          => isset($d['link_baby_father']) ? (int) $d['link_baby_father'] : 0,
            'linked_father_pid'         => isset($d['linked_father_pid']) ? (int) $d['linked_father_pid'] : 0,
            'father_id_present'         => isset($d['father_id_present']) ? (int) $d['father_id_present'] : 0,
            'fathername'                => $d['fathername']                ?? null,
            'father_fname'              => $d['father_fname']              ?? null,
            'father_mname'              => $d['father_mname']              ?? null,
            'father_lname'              => $d['father_lname']              ?? null,
            'father_id'                 => $d['father_id']                 ?? null,
            'father_dob'                => $parseDate($d['father_dob'] ?? null),
            'father_address'            => $d['father_address']            ?? null,
            'father_same_address'       => isset($d['father_same_address']) ? (int) $d['father_same_address'] : 0,
            'father_town'               => $d['father_town']               ?? null,
            'father_religion'           => $d['father_religion']           ?? null,
            'father_religion_other'     => $d['father_religion_other']     ?? null,
            'father_marital'            => $d['father_marital']            ?? null,
            'father_same_marital'       => isset($d['father_same_marital']) ? (int) $d['father_same_marital'] : 0,
            'father_dom'                => $parseDate($d['father_dom'] ?? null),
            'father_same_dom'           => isset($d['father_same_dom']) ? (int) $d['father_same_dom'] : 0,
            'father_ethnicity'          => $d['father_ethnicity']          ?? null,
            'father_ethnicity_other'    => $d['father_ethnicity_other']    ?? null,
            'father_occ_status'         => $d['father_occ_status']         ?? null,
            'father_occ_other'          => $d['father_occ_other']          ?? null,
            'father_emp_type'           => $d['father_emp_type']           ?? null,
            'father_pvt_doc'            => $d['father_pvt_doc']            ?? null,
            'father_pvt_doc_name'       => $d['father_pvt_doc_name']       ?? null,
            // Address
            'street'                    => $d['street']                    ?? null,
            'town'                      => $d['town']                      ?? null,
            'county'                    => $d['county']                    ?? null,
            'address_line_2'            => $d['address_line_2']            ?? null,
            'secondary_town'            => $d['secondary_town']            ?? null,
            'secondary_county'          => $d['secondary_county']          ?? null,
            'unknown_address'           => ($d['unknown_address'] ?? '0') === '1' ? 1 : 0,
            'no_abode'                  => ($d['no_abode'] ?? '0') === '1' ? 1 : 0,
            'sector_flag'               => ($d['sector_flag'] ?? '0') === '1' ? 1 : 0,
            'sector_num'                => $d['sector_num']                ?? null,
            // Guardian
            'guardiansname'             => $d['guardiansname']             ?? null,
            'guardian_fname'            => $d['guardian_fname']            ?? null,
            'guardian_mname'            => $d['guardian_mname']            ?? null,
            'guardian_lname'            => $d['guardian_lname']            ?? null,
            'guardian_maiden'           => $d['guardian_maiden']           ?? null,
            'guardianrelationship'      => $d['guardianrelationship']      ?? null,
            'guardianrelationship_other'=> $d['guardianrelationship_other'] ?? null,
            'guardian_id_nat'           => $d['guardian_id_nat']           ?? null,
            'guardian_address'          => $d['guardian_address']          ?? null,
            'guardian_town'             => $d['guardian_town']             ?? null,
            // Ward
            'ward_adult_title'          => $d['ward_adult_title']          ?? null,
            'ward_adult_fname'          => $d['ward_adult_fname']          ?? null,
            'ward_adult_mname'          => $d['ward_adult_mname']          ?? null,
            'ward_adult_lname'          => $d['ward_adult_lname']          ?? null,
            'ward_adult_rel'            => $d['ward_adult_rel']            ?? null,
            'ward_adult_rel_other'      => $d['ward_adult_rel_other']      ?? null,
            'ward_adult_address'        => $d['ward_adult_address']        ?? null,
            'ward_adult_town'           => $d['ward_adult_town']           ?? null,
            // Informant
            'other_title'               => $d['other_title']               ?? null,
            'other_fname'               => $d['other_fname']               ?? null,
            'other_mname'               => $d['other_mname']               ?? null,
            'other_lname'               => $d['other_lname']               ?? null,
            'patient_unresponsive'      => isset($d['patient_unresponsive']) ? (int) $d['patient_unresponsive'] : 0,
            'additional_comments'       => $d['additional_comments']       ?? null,
            // Employment
            'occupation'                => $d['occupation']                ?? null,
            'occupation_other'          => $d['occupation_other']          ?? null,
            // Verification
            'verification_status'       => $d['verification_status']       ?? null,
        ]);

        // ── Employer data ──────────────────────────────────────────────────────
        if (!empty($e)) {
            $empExists = DB::selectOne("SELECT id FROM employer_data WHERE pid = ?", [$pid]);
            $empData = [
                'staff'            => isset($e['staff']) ? (int) $e['staff'] : 0,
                'staff_position'   => $e['staff_position']   ?? null,
                'staff_department' => $e['staff_department'] ?? null,
                'staff_ward'       => $e['staff_ward']       ?? null,
                'institution'      => $e['institution']      ?? null,
                'name'             => $e['name']             ?? null,
                'street'           => $e['street']           ?? null,
            ];
            if ($empExists) {
                DB::table('employer_data')->where('pid', $pid)->update($empData);
            } else {
                DB::table('employer_data')->insert(array_merge($empData, ['pid' => $pid]));
            }
        }

        // ── Additional IDs ─────────────────────────────────────────────────────
        DB::table('patient_ids')->where('pid', $pid)->delete();
        foreach ($request->input('additional_ids', []) as $idRow) {
            if (empty($idRow['id_type']) && empty($idRow['id_num'])) continue;
            DB::table('patient_ids')->insert([
                'pid'     => $pid,
                'id_type' => $idRow['id_type'] ?? '',
                'id_num'  => $idRow['id_num']  ?? '',
            ]);
        }

        // ── Patient contacts & emails ──────────────────────────────────────────
        DB::table('contact_numbers')->where('pid', $pid)->where('type', 'PATIENT')->delete();
        DB::table('contact_emails')->where('pid', $pid)->where('type', 'PATIENT')->delete();
        DB::table('patient_data')->where('pid', $pid)->update(['phone_home' => '', 'phone_cell' => '', 'email' => '']);

        $firstHome = $firstMobile = $firstEmail = true;
        foreach ($request->input('contacts.patient.numbers', []) as $cn) {
            $ctype = $cn['contact_type'] ?? '';
            $cnum  = $cn['contact_number'] ?? '';
            if (empty($cnum)) continue;
            if ($ctype === 'Home' && $firstHome) {
                DB::table('patient_data')->where('pid', $pid)->update(['phone_home' => $cnum]);
                $firstHome = false;
            } elseif ($ctype === 'Mobile' && $firstMobile) {
                DB::table('patient_data')->where('pid', $pid)->update(['phone_cell' => $cnum]);
                $firstMobile = false;
            } else {
                DB::table('contact_numbers')->insert(['pid' => $pid, 'type' => 'PATIENT', 'contact_type' => $ctype, 'contact_number' => $cnum]);
            }
        }
        foreach ($request->input('contacts.patient.emails', []) as $ce) {
            $email = $ce['email'] ?? '';
            if (empty($email)) continue;
            if ($firstEmail) {
                DB::table('patient_data')->where('pid', $pid)->update(['email' => $email]);
                $firstEmail = false;
            } else {
                DB::table('contact_emails')->insert(['pid' => $pid, 'type' => 'PATIENT', 'email' => $email]);
            }
        }

        // ── Guardian contacts & emails ─────────────────────────────────────────
        DB::table('contact_numbers')->where('pid', $pid)->where('type', 'GUARDIAN')->delete();
        DB::table('contact_emails')->where('pid', $pid)->where('type', 'GUARDIAN')->delete();
        foreach ($request->input('contacts.guardian.numbers', []) as $cn) {
            if (empty($cn['contact_number'])) continue;
            DB::table('contact_numbers')->insert(['pid' => $pid, 'type' => 'GUARDIAN', 'contact_type' => $cn['contact_type'] ?? '', 'contact_number' => $cn['contact_number']]);
        }
        foreach ($request->input('contacts.guardian.emails', []) as $ce) {
            if (empty($ce['email'])) continue;
            DB::table('contact_emails')->insert(['pid' => $pid, 'type' => 'GUARDIAN', 'email' => $ce['email']]);
        }

        // ── Ward contacts ──────────────────────────────────────────────────────
        DB::table('contact_numbers')->where('pid', $pid)->where('type', 'WARD_OF_STATE')->delete();
        foreach ($request->input('contacts.ward.numbers', []) as $cn) {
            if (empty($cn['contact_number'])) continue;
            DB::table('contact_numbers')->insert(['pid' => $pid, 'type' => 'WARD_OF_STATE', 'contact_type' => $cn['contact_type'] ?? '', 'contact_number' => $cn['contact_number']]);
        }

        // ── NOK: first entry → patient_data; rest → patient_data_intrest_party ─
        DB::table('nok_contact')->where('pid', $pid)->where('table_name', 'patient_data_intrest_party')->delete();
        DB::table('nok_ids')->where('pid', $pid)->where('table_name', 'patient_data_intrest_party')->delete();
        DB::table('patient_data_intrest_party')->where('pid', $pid)->delete();
        DB::table('nok_contact')->where('pid', $pid)->where('table_name', 'patient_data')->where('nok_id', $pdRefId)->delete();
        DB::table('nok_ids')->where('pid', $pid)->where('table_name', 'patient_data')->where('nok_id', $pdRefId)->delete();

        $nokEntries = $request->input('nok', []);
        if (!empty($nokEntries)) {
            $first = $nokEntries[0];
            DB::table('patient_data')->where('pid', $pid)->update([
                'nok_title'        => $first['title']        ?? '',
                'nok_fname'        => $first['fname']        ?? '',
                'nok_mname'        => $first['mname']        ?? '',
                'nok_lname'        => $first['lname']        ?? '',
                'nok_maiden'       => $first['maiden']       ?? '',
                'nok_relationship' => $first['relationship'] ?? '',
                'nok_aaddress'     => $first['address']      ?? '',
                'nok_state'        => $first['town']         ?? '',
                'nok_same_as'      => $first['same_as']      ?? '',
                'kin_mobile'       => '',
            ]);

            // First NOK IDs
            foreach ($first['ids'] ?? [] as $nid) {
                if (empty($nid['id_num'])) continue;
                DB::table('nok_ids')->insert(['nok_id' => $pdRefId, 'pid' => $pid, 'id_type' => $nid['id_type'] ?? '', 'id_num' => $nid['id_num'], 'table_name' => 'patient_data']);
            }

            // First NOK contacts — first Mobile goes to kin_mobile
            $kinMobile = '';
            foreach ($first['contacts'] ?? [] as $nc) {
                if (($nc['contact_type'] ?? '') === 'Mobile' && !empty($nc['contact_number'])) {
                    $kinMobile = $nc['contact_number'];
                    break;
                }
            }
            if ($kinMobile) DB::table('patient_data')->where('pid', $pid)->update(['kin_mobile' => $kinMobile]);
            $mobileUsed = false;
            foreach ($first['contacts'] ?? [] as $nc) {
                $ctype = $nc['contact_type'] ?? '';
                $cnum  = $nc['contact_number'] ?? '';
                if (empty($cnum)) continue;
                if ($ctype === 'Mobile' && !$mobileUsed && $cnum === $kinMobile) { $mobileUsed = true; continue; }
                DB::table('nok_contact')->insert(['nok_id' => $pdRefId, 'pid' => $pid, 'contact_type' => $ctype, 'contact_number' => $cnum, 'table_name' => 'patient_data']);
            }

            // Additional NOK entries
            foreach (array_slice($nokEntries, 1) as $nr) {
                if (empty($nr['fname']) && empty($nr['lname'])) continue;
                $ipPhone = '';
                foreach ($nr['contacts'] ?? [] as $nc) {
                    if (($nc['contact_type'] ?? '') === 'Mobile' && !empty($nc['contact_number'])) {
                        $ipPhone = $nc['contact_number'];
                        break;
                    }
                }
                $nrId = DB::table('patient_data_intrest_party')->insertGetId([
                    'pid'                        => $pid,
                    'form_nok_same_as'           => $nr['same_as']      ?? '',
                    'text_ip_title'              => $nr['title']        ?? '',
                    'form_ip_fname'              => $nr['fname']        ?? '',
                    'form_ip_mname'              => $nr['mname']        ?? '',
                    'form_ip_surname'            => $nr['lname']        ?? '',
                    'form_ip_maiden'             => $nr['maiden']       ?? '',
                    'form_ip_relationship'       => $nr['relationship'] ?? '',
                    'form_ip_address_line_1'     => $nr['address']      ?? '',
                    'form_ip_town'               => $nr['town']         ?? '',
                    'form_ip_dob'                => $nr['dob']          ?? '',
                    'form_ip_gender'             => $nr['gender']       ?? '',
                    'form_ip_ethnicity'          => $nr['ethnicity']    ?? '',
                    'form_ip_phone'              => $ipPhone,
                    'form_ip_email'              => $nr['email']        ?? '',
                    'status'                     => 1,
                    'created_date'               => now()->format('Y-m-d H:i:s'),
                ]);
                foreach ($nr['ids'] ?? [] as $nid) {
                    if (empty($nid['id_num'])) continue;
                    DB::table('nok_ids')->insert(['nok_id' => $nrId, 'pid' => $pid, 'id_type' => $nid['id_type'] ?? '', 'id_num' => $nid['id_num'], 'table_name' => 'patient_data_intrest_party']);
                }
                foreach ($nr['contacts'] ?? [] as $nc) {
                    if (empty($nc['contact_number'])) continue;
                    DB::table('nok_contact')->insert(['nok_id' => $nrId, 'pid' => $pid, 'contact_type' => $nc['contact_type'] ?? '', 'contact_number' => $nc['contact_number'], 'table_name' => 'patient_data_intrest_party']);
                }
            }
        }

        // ── E-Sign (optional) ──────────────────────────────────────────────────
        if ($request->boolean('esign')) {
            $request->validate(['esign_password' => 'required|string']);
            $secure = DB::selectOne("SELECT password, salt FROM users_secure WHERE BINARY username = ?", [$username]);
            if (!$secure || $this->oemrPasswordHash($request->input('esign_password'), $secure->salt) !== $secure->password) {
                return response()->json(['status' => false, 'message' => 'Invalid e-sign password.'], 401);
            }
            DB::table('esign_signatures')->insert([
                'tid'            => $pid,
                'table'          => 'patient_data',
                'uid'            => $userId,
                'datetime'       => now(),
                'is_lock'        => 1,
                'hash'           => 1,
                'amendment'      => $request->input('esign_comment', ''),
                'signature_hash' => 1,
            ]);
        }

        // ── AE Intake status (optional, when return_ctx = ae_intake) ──────────
        $returnCtx  = $request->input('return_ctx', '');
        $aeIntakeId = (int) $request->input('ae_intake_id', 0);
        if ($returnCtx === 'ae_intake') {
            if (!$request->boolean('esign')) {
                return response()->json(['message' => 'E-Signature is required for AE intake save.'], 422);
            }
            if ($aeIntakeId > 0) {
                $this->saveAeIntakeStatuses($aeIntakeId, $pid, $username, $request);
            }
        }

        return response()->json(['success' => true, 'message' => 'Demographics updated.']);
    }

    // ─── POST /api/patients/{pid}/ae-intake/{intakeId}/status ─────────────────
    // Mirrors: ae_intake_status_helper.php — save verification + additional status standalone

    public function aeIntakeStatusSave(int $pid, int $intakeId, Request $request)
    {
        $request->validate([
            'ae_verification_status' => 'nullable|string',
            'ae_additional_status'   => 'nullable|string',
        ]);

        $username = $request->user()->username;
        $userId   = $request->user()->id;

        $intake = DB::selectOne(
            "SELECT id, pid, ae_verification_status, ae_additional_status, ae_additional_status_query
             FROM form_accident_intake_form WHERE id = ?",
            [$intakeId]
        );
        if (!$intake) {
            return response()->json(['message' => 'Intake record not found.'], 404);
        }

        $aeVerification = $request->input('ae_verification_status', '');
        $aeAdditional   = $request->input('ae_additional_status', '');
        $aeQuery        = trim($request->input('ae_additional_status_query', ''));
        $esignComment   = $request->input('esign_comment', '');

        if ($aeAdditional === 'query_specify' && empty($aeQuery)) {
            return response()->json(['message' => 'Please specify the query for Query Demographics.'], 422);
        }
        if ($aeAdditional !== 'query_specify') {
            $aeQuery = '';
        }

        // Verification status
        if ($aeVerification !== '') {
            $oldVer = $intake->ae_verification_status ?? '';
            DB::table('form_accident_intake_form')->where('id', $intakeId)->update([
                'ae_verification_status'            => $aeVerification,
                'ae_verification_status_updated_by' => $username,
                'ae_verification_status_updated_at' => now(),
                'updated_by'                        => $username,
            ]);
            $this->aeStatusAuditLog($intakeId, $pid, 'ae_verification', $oldVer, $aeVerification, $esignComment, $username, $userId);
        }

        // Additional status
        if ($aeAdditional !== '') {
            $oldAdd      = $intake->ae_additional_status ?? '';
            $previousAdd = trim((string) $oldAdd);
            DB::table('form_accident_intake_form')->where('id', $intakeId)->update([
                'ae_additional_status'            => $aeAdditional,
                'ae_additional_status_query'      => $aeQuery,
                'ae_additional_status_updated_by' => $username,
                'ae_additional_status_updated_at' => now(),
                'updated_by'                      => $username,
            ]);
            $note = ($aeAdditional === 'query_specify' && $aeQuery) ? $aeQuery : '';
            if ($esignComment) $note = $note ? "$note | $esignComment" : $esignComment;
            $this->aeStatusAuditLog($intakeId, $pid, 'ae_additional', $oldAdd, $aeAdditional, $note, $username, $userId);

            // MR request for merger/undo-merger
            if (in_array($aeAdditional, ['merger_requested', 'undo_merger_requested'], true)) {
                $relatedPid = (int) $request->input('related_patient_pid', 0);
                if (!in_array($previousAdd, ['merger_requested', 'undo_merger_requested'], true)) {
                    // Insert MR workboard request
                    DB::table('medical_record_requests')->insert([
                        'pid'              => $pid,
                        'intake_form_id'   => $intakeId,
                        'request_type'     => $aeAdditional,
                        'related_pid'      => $relatedPid ?: null,
                        'query_note'       => $aeQuery,
                        'requested_by'     => $username,
                        'requested_at'     => now(),
                        'status'           => 'pending',
                    ]);
                }
            }
        }

        return response()->json(['success' => true]);
    }

    // ─── POST /api/patients/{pid}/lock ────────────────────────────────────────
    // Lock / unlock patient profile (mirrors lock_profile / unlock_profile)

    public function toggleLock(int $pid, Request $request)
    {
        $request->validate(['lock' => 'required|boolean', 'password' => 'required|string']);

        $userId   = $request->user()->id;
        $username = $request->user()->username;

        $secure = DB::selectOne(
            "SELECT password, salt FROM users_secure WHERE BINARY username = ?",
            [$username]
        );

        if (!$secure || $this->oemrPasswordHash($request->password, $secure->salt) !== $secure->password) {
            return response()->json(['status' => false, 'message' => 'Invalid password.'], 401);
        }

        $lockValue = $request->boolean('lock') ? 1 : 0;
        DB::table('patient_data')->where('pid', $pid)->update(['is_locked' => $lockValue]);

        if ($lockValue) {
            DB::table('profile_lock_logs')->insert([
                'pid'       => $pid,
                'username'  => $username,
                'timestamp' => now(),
                'type'      => 'lock',
            ]);
        }

        return response()->json(['success' => true, 'is_locked' => $lockValue]);
    }

    // ─── GET /api/patients/{pid}/summary ──────────────────────────────────────
    // Returns the compact summary data used in the top summary cards of demographics.php
    // (progress notes: diagnosis, histology, staging, treatment, performance_status)

    public function summary(int $pid)
    {
        $progressNotes = DB::selectOne(
            "SELECT diagnosis, histology, staging, staging_dropdown_text,
                    staging_text, treatment, performance_status
             FROM form_lt_progressnotes WHERE pid = ?
             ORDER BY date DESC LIMIT 1",
            [$pid]
        );

        // Treatment intent label
        $intent = null;
        if (!empty($progressNotes->treatment)) {
            $intentRow = DB::selectOne(
                "SELECT title FROM list_options WHERE list_id = 'treatment_list' AND option_id = ?",
                [$progressNotes->treatment]
            );
            $intent = $intentRow?->title;
        }

        return response()->json([
            'progress_notes' => $progressNotes ? (array) $progressNotes : null,
            'treatment_intent_label' => $intent,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function getUserGroups(string $username): array
    {
        $rows = DB::select(
            "SELECT gag.name
             FROM users u
             JOIN gacl_aro ga ON u.username = ga.value
             JOIN gacl_groups_aro_map gaam ON ga.id = gaam.aro_id
             JOIN gacl_aro_groups gag ON gag.id = gaam.group_id
             WHERE u.username = ?",
            [$username]
        );
        return array_column(array_map(fn($r) => (array) $r, $rows), 'name');
    }

    private function resolvePharmacyId(string $username): string
    {
        $row = DB::selectOne(
            "SELECT pharmacy_location FROM gacl_group_pharmacy_location_access WHERE username = ? LIMIT 1",
            [$username]
        );
        return $row?->pharmacy_location ?? '';
    }

    private function buildRiskInfo(array $appt): array
    {
        $level = 0;
        $risk  = '';
        $types = [];

        if (($appt['pc_suicidal_risk'] ?? '')  === 'Yes') { $level = 1; $risk = 'High Risk'; $types[] = 'Suicidal Risk'; }
        if (($appt['pc_prisoner_risk'] ?? '')  === 'Yes') { $level = 1; $risk = 'High Risk'; $types[] = 'Prisoner Risk'; }
        if (($appt['pc_gunshot_risk'] ?? '')   === 'Yes') { $level = 1; $risk = 'High Risk'; $types[] = 'Gunshot Risk'; }
        if (($appt['pc_infectious_case'] ?? '') === 'Yes') { $level = 1; $risk = 'High Risk'; $types[] = 'Infectious Risk'; }

        $scale = (int) ($appt['pc_scale'] ?? 0);
        if ($scale > 0) {
            if ($scale <= 24)      { if (!$level) { $level = 3; $risk = 'Low Risk'; }    $types[] = 'Morse Fall Scale:' . $scale; }
            elseif ($scale <= 44)  { if (!$level) { $level = 2; $risk = 'Medium Risk'; } $types[] = 'Morse Fall Scale:' . $scale; }
            else                   { $level = 1; $risk = 'High Risk'; $types[] = 'Morse Fall Scale:' . $scale; }
        }

        $typeStr = !empty($types) ? '(' . implode(',', array_filter($types)) . ')' : '';
        return ['level' => $level, 'label' => $risk, 'types' => $typeStr];
    }

    private function saveAeIntakeStatuses(int $aeIntakeId, int $pid, string $username, Request $request): void
    {
        $intake = DB::selectOne(
            "SELECT id, ae_verification_status, ae_additional_status FROM form_accident_intake_form WHERE id = ?",
            [$aeIntakeId]
        );
        if (!$intake) return;

        $userId       = $request->user()->id;
        $esignComment = $request->input('esign_comment', '');
        $aeVerification = $request->input('ae_verification_status', '');
        $aeAdditional   = $request->input('ae_additional_status', '');
        $aeQuery        = trim($request->input('ae_additional_status_query', ''));
        if ($aeAdditional !== 'query_specify') $aeQuery = '';

        if ($aeVerification !== '') {
            DB::table('form_accident_intake_form')->where('id', $aeIntakeId)->update([
                'ae_verification_status'            => $aeVerification,
                'ae_verification_status_updated_by' => $username,
                'ae_verification_status_updated_at' => now(),
                'updated_by'                        => $username,
            ]);
            $this->aeStatusAuditLog($aeIntakeId, $pid, 'ae_verification', $intake->ae_verification_status ?? '', $aeVerification, $esignComment, $username, $userId);
        }
        if ($aeAdditional !== '') {
            $previousAdd = trim((string) ($intake->ae_additional_status ?? ''));
            DB::table('form_accident_intake_form')->where('id', $aeIntakeId)->update([
                'ae_additional_status'            => $aeAdditional,
                'ae_additional_status_query'      => $aeQuery,
                'ae_additional_status_updated_by' => $username,
                'ae_additional_status_updated_at' => now(),
                'updated_by'                      => $username,
            ]);
            $note = ($aeAdditional === 'query_specify' && $aeQuery) ? $aeQuery : '';
            if ($esignComment) $note = $note ? "$note | $esignComment" : $esignComment;
            $this->aeStatusAuditLog($aeIntakeId, $pid, 'ae_additional', $previousAdd, $aeAdditional, $note, $username, $userId);
        }
    }

    private function aeStatusAuditLog(int $intakeId, int $pid, string $type, string $old, string $new, string $note, string $username, int $userId): void
    {
        if ($old === $new && empty($note)) return;
        DB::table('patient_status_audit')->insert([
            'pid'                 => $pid,
            'intake_form_id'      => $intakeId,
            'status_type'         => $type,
            'old_value'           => $old,
            'new_value'           => $new,
            'note'                => $note,
            'updated_by'          => $username,
            'updated_by_user_id'  => $userId ?: null,
            'updated_at'          => now(),
        ]);
    }

    private function oemrPasswordHash(string $plaintext, string $salt): string
    {
        if (str_starts_with($salt, '$SHA1$')) {
            return '$SHA1$' . sha1($salt . $plaintext);
        }
        return crypt($plaintext, $salt);
    }
}
