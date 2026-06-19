<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PatientRegistrationController extends Controller
{
    // ─── List IDs required by patient_registration.php ───────────────────────
    private const LIST_IDS = [
        'title', 'sex', 'ethnicity', 'religious_affiliation', 'marital',
        'country', 'language', 'employment_list', 'education_list',
        'sector_list', 'Occupation', 'verification_status',
        'yes_no', 'relationship_lists', 'pd_contact_type',
        'pd_guardian_minor_relationship', 'guardian_adult_relationship',
        'pd_ward_adult_relationship', 'pd_ward_minor_relationship', 'pd_nok_same_as',
        'pd_additional_id_type', 'pd_nok_id_type', 'pd_country_with_other',
        'pd_nationality_with_other', 'pd_language_common', 'pd_employment_type',
    ];

    // ─── GET /api/patients/registration/form-options ─────────────────────────
    // Mirrors: the list_options cache block in patient_registration.php
    // Returns all dropdown data the frontend needs to render the form

    public function formOptions()
    {
        $placeholders = implode(',', array_fill(0, count(self::LIST_IDS), '?'));
        $rows = DB::select(
            "SELECT list_id, option_id, title, is_default
             FROM list_options
             WHERE list_id IN ($placeholders) AND activity = 1
             ORDER BY seq, title",
            self::LIST_IDS
        );

        $lists = [];
        foreach ($rows as $row) {
            $lists[$row->list_id][] = [
                'option_id'  => $row->option_id,
                'title'      => $row->title,
                'is_default' => (bool) $row->is_default,
            ];
        }

        // Towns for dropdowns
        $towns = DB::select("SELECT DISTINCT town FROM town_county_mapping ORDER BY town");
        $townList = array_map(fn($r) => $r->town, $towns);

        // Staff positions
        $positions = DB::select(
            "SELECT id, name FROM gacl_aro_groups WHERE id NOT IN (10,11) ORDER BY name"
        );

        // Institutions
        $institutions = DB::select(
            "SELECT DISTINCT pharmacy_id, name FROM pharmacy_list WHERE name != '' ORDER BY name"
        );

        return response()->json([
            'lists'        => $lists,
            'towns'        => $townList,
            'positions'    => array_map(fn($r) => (array) $r, $positions),
            'institutions' => array_map(fn($r) => (array) $r, $institutions),
        ]);
    }

    // ─── GET /api/patients/registration/town-county ───────────────────────────
    // Mirrors: get_town_county_mapping.php

    public function townCounty(Request $request)
    {
        $town = trim($request->query('town', ''));
        if ($town === '') {
            return response()->json(['success' => false, 'message' => 'Town is required'], 422);
        }

        $row = DB::selectOne(
            "SELECT town, county, code FROM town_county_mapping
             WHERE LOWER(TRIM(town)) = LOWER(TRIM(?)) LIMIT 1",
            [$town]
        );

        if (!$row) {
            return response()->json(['success' => false, 'message' => 'No mapping found'], 404);
        }

        return response()->json([
            'success' => true,
            'data'    => ['town' => $row->town, 'county' => $row->county, 'code' => (int) $row->code],
        ]);
    }

    // ─── POST /api/patients/registration ─────────────────────────────────────
    // Mirrors: patient_registration_save.php (full registration flow)

    public function store(Request $request)
    {
        $request->validate([
            'title'  => 'required|string',
            'fname'  => 'required|string',
            'lname'  => 'required|string',
            'sex'    => 'required|string',
        ]);

        $userId   = $request->user()->id;
        $username = $request->user()->username;
        $pharmaId = $this->resolvePharmacyId($username);

        // ── Allocate new PID ──────────────────────────────────────────────────
        $row    = DB::selectOne("SELECT MAX(pid)+1 AS pid FROM patient_data");
        $newpid = max(1, (int) ($row->pid ?? 1));

        // ── Build patient_data insert ─────────────────────────────────────────
        $dob = $this->parseDate($request->input('dob'));

        $uuid              = (string) Str::uuid();
        $nationalPatientId = $this->generatePatientIdSequence($newpid);

        $patientData = [
            'pid'                       => $newpid,
            'pubpid'                    => $newpid,
            'patient_id_uuid'           => $uuid,
            'national_patient_id'       => $nationalPatientId,
            'title'                     => $request->input('title'),
            'fname'                     => $request->input('fname'),
            'mname'                     => $request->input('mname', ''),
            'lname'                     => $request->input('lname'),
            'mafname'                   => $request->input('mafname', ''),
            'patient_alias'             => $request->input('patient_alias', ''),
            'sex'                       => $request->input('sex'),
            'DOB'                       => $dob,
            'dob_unknown'               => $request->boolean('dob_unknown') ? 1 : 0,
            'marital'                   => $request->input('marital', ''),
            'dom'                       => $this->parseDate($request->input('dom')),
            'ethnicity'                 => $request->input('ethnicity', ''),
            'ethnicity_other'           => $request->input('ethnicity_other', ''),
            'religion'                  => $request->input('religion', ''),
            'religion_other'            => $request->input('religion_other', ''),
            'educational_level'         => $request->input('educational_level', ''),
            'educational_level_other'   => $request->input('educational_level_other', ''),
            'place_of_birth'            => $request->input('place_of_birth', ''),
            'place_of_birth_other'      => $request->input('place_of_birth_other', ''),
            'stats_nationality'         => $request->input('stats_nationality', ''),
            'stats_nationality_other'   => $request->input('stats_nationality_other', ''),
            'residency'                 => $request->input('residency', ''),
            'language'                  => implode(',', (array) $request->input('language', [])),
            'interpretter'              => $request->boolean('interpretter') ? 1 : 0,
            // Address
            'street'                    => $request->input('street', ''),
            'address_line_2'            => $request->input('address_line_2', ''),
            'town'                      => $request->input('town', ''),
            'county'                    => $request->input('county', ''),
            'secondary_town'            => $request->input('secondary_town', ''),
            'secondary_county'          => $request->input('secondary_county', ''),
            'unknown_address'           => $request->input('unknown_address', '0') === '1' ? 1 : 0,
            'no_abode'                  => $request->input('no_abode', '0') === '1' ? 1 : 0,
            'sector_flag'               => $request->input('sector_flag', '0') === '1' ? 1 : 0,
            'sector_num'                => $request->input('sector_num', ''),
            // Guardian / ward flag
            'guardian_ward_flag'        => $request->input('guardian_ward_flag', ''),
            'infant_time_of_birth'      => $request->input('infant_time_of_birth', ''),
            // Mother
            'mothername'                => $request->input('mothername', ''),
            'mofname'                   => $request->input('mofname', ''),
            'momname'                   => $request->input('momname', ''),
            'molname'                   => $request->input('molname', ''),
            'momaiden'                  => $request->input('momaiden', ''),
            'mother_nid'                => $request->input('mother_nid', ''),
            'mother_dob'                => $this->parseDate($request->input('mother_dob')),
            'moaddress'                 => $request->input('moaddress', ''),
            'motown'                    => $request->input('motown', ''),
            'moreligion'                => $request->input('moreligion', ''),
            'moreligion_other'          => $request->input('moreligion_other', ''),
            'momarital'                 => $request->input('momarital', ''),
            'modom'                     => $this->parseDate($request->input('modom')),
            'mother_occ_status'         => $request->input('mother_occ_status', ''),
            'mother_occ_other'          => $request->input('mother_occ_other', ''),
            'mother_emp_type'           => $request->input('mother_emp_type', ''),
            'mother_ethnicity'          => $request->input('mother_ethnicity', ''),
            'mother_ethnicity_other'    => $request->input('mother_ethnicity_other', ''),
            'mother_pvt_doc'            => $request->input('mother_pvt_doc', ''),
            'mother_pvt_doc_name'       => $request->input('mother_pvt_doc_name', ''),
            'linked_pid'                => (int) $request->input('linked_pid', 0),
            // Father
            'linked_father_pid'         => (int) $request->input('linked_father_pid', 0),
            'link_baby_father'          => $request->boolean('link_baby_father') ? 1 : 0,
            'father_id_present'         => $request->boolean('father_id_present') ? 1 : 0,
            'fathername'                => $request->input('fathername', ''),
            'father_fname'              => $request->input('father_fname', ''),
            'father_mname'              => $request->input('father_mname', ''),
            'father_lname'              => $request->input('father_lname', ''),
            'father_id'                 => $request->input('father_id', ''),
            'father_dob'                => $this->parseDate($request->input('father_dob')),
            'father_address'            => $request->input('father_address', ''),
            'father_same_address'       => $request->boolean('father_same_address') ? 1 : 0,
            'father_town'               => $request->input('father_town', ''),
            'father_religion'           => $request->input('father_religion', ''),
            'father_religion_other'     => $request->input('father_religion_other', ''),
            'father_marital'            => $request->input('father_marital', ''),
            'father_same_marital'       => $request->boolean('father_same_marital') ? 1 : 0,
            'father_dom'                => $this->parseDate($request->input('father_dom')),
            'father_same_dom'           => $request->boolean('father_same_dom') ? 1 : 0,
            'father_ethnicity'          => $request->input('father_ethnicity', ''),
            'father_ethnicity_other'    => $request->input('father_ethnicity_other', ''),
            'father_occ_status'         => $request->input('father_occ_status', ''),
            'father_occ_other'          => $request->input('father_occ_other', ''),
            'father_emp_type'           => $request->input('father_emp_type', ''),
            'father_pvt_doc'            => $request->input('father_pvt_doc', ''),
            'father_pvt_doc_name'       => $request->input('father_pvt_doc_name', ''),
            // Guardian
            'guardiansname'             => $request->input('guardiansname', ''),
            'guardian_fname'            => $request->input('guardian_fname', ''),
            'guardian_mname'            => $request->input('guardian_mname', ''),
            'guardian_lname'            => $request->input('guardian_lname', ''),
            'guardian_maiden'           => $request->input('guardian_maiden', ''),
            'guardianrelationship'      => $request->input('guardianrelationship', ''),
            'guardianrelationship_other'=> $request->input('guardianrelationship_other', ''),
            'guardian_id_nat'           => $request->input('guardian_id_nat', ''),
            'guardian_address'          => $request->input('guardian_address', ''),
            'guardian_town'             => $request->input('guardian_town', ''),
            // Ward of State
            'ward_adult_title'          => $request->input('ward_adult_title', ''),
            'ward_adult_fname'          => $request->input('ward_adult_fname', ''),
            'ward_adult_mname'          => $request->input('ward_adult_mname', ''),
            'ward_adult_lname'          => $request->input('ward_adult_lname', ''),
            'ward_adult_rel'            => $request->input('ward_adult_rel', ''),
            'ward_adult_rel_other'      => $request->input('ward_adult_rel_other', ''),
            'ward_adult_address'        => $request->input('ward_adult_address', ''),
            'ward_adult_town'           => $request->input('ward_adult_town', ''),
            // Informant
            'other_title'               => $request->input('other_title', ''),
            'other_fname'               => $request->input('other_fname', ''),
            'other_mname'               => $request->input('other_mname', ''),
            'other_lname'               => $request->input('other_lname', ''),
            'patient_unresponsive'      => $request->boolean('patient_unresponsive') ? 1 : 0,
            'additional_comments'       => $request->input('additional_comments', ''),
            // Verification
            'verification_status'       => $request->input('verification_status', ''),
            // Occupation
            'occupation_other'          => $request->input('occupation_other', ''),
            // Meta
            'date'                      => now()->format('Y-m-d H:i:s'),
            'registered_at'             => $pharmaId,
            // NOT NULL columns with no DB default — must be explicitly set
            'deceased_reason'           => '',
            'pt_diagnosis_main'         => '',
            'enablePS'                  => 0,
            'woodbrook_id'              => '',
            'non_woodbrook'             => '',
        ];

        DB::table('patient_data')->insert($patientData);

        // ── Employer data ─────────────────────────────────────────────────────
        if ($request->boolean('staff')) {
            DB::table('employer_data')->insert([
                'pid'              => $newpid,
                'staff'            => 1,
                'staff_position'   => $request->input('staff_position', ''),
                'staff_department' => $request->input('staff_department', ''),
                'staff_ward'       => $request->input('staff_ward', ''),
                'institution'      => $request->input('staff_institution', ''),
                'name'             => $request->input('em_name', ''),
                'street'           => $request->input('em_street', ''),
            ]);
        }

        // ── E-Sign ────────────────────────────────────────────────────────────
        if ($request->boolean('esign')) {
            DB::table('esign_signatures')->insert([
                'tid'            => $newpid,
                'table'          => 'patient_data',
                'uid'            => $userId,
                'datetime'       => now(),
                'is_lock'        => 1,
                'hash'           => 1,
                'amendment'      => '',
                'signature_hash' => 1,
            ]);
        }

        // ── Track demographic registration ────────────────────────────────────
        $fullName = trim(
            $request->input('fname', '') . ' ' .
            $request->input('mname', '') . ' ' .
            $request->input('lname', '')
        );
        DB::table('track_demographic')->insert([
            'pid'         => $newpid,
            'old_value'   => '',
            'new_value'   => $fullName,
            'user'        => $username,
            'location'    => $pharmaId,
            'action_type' => 'Registered',
        ]);

        // ── Initial history / insurance rows (mirrors newHistoryData / newInsuranceData) ──
        DB::table('history_data')->insert(['pid' => $newpid, 'date' => now()]);
        foreach (['primary', 'secondary', 'tertiary'] as $type) {
            DB::table('insurance_data')->insert(['pid' => $newpid, 'type' => $type, 'date' => now()->format('Y-m-d')]);
        }

        // ── Additional IDs ────────────────────────────────────────────────────
        $idTypes = (array) $request->input('additional_ids', []);
        foreach ($idTypes as $entry) {
            if (empty($entry['id_type']) && empty($entry['id_num'])) continue;
            DB::table('patient_ids')->insert([
                'pid'     => $newpid,
                'id_type' => $entry['id_type'] ?? '',
                'id_num'  => $entry['id_num']  ?? '',
            ]);
        }

        // ── Patient contacts & emails ─────────────────────────────────────────
        $contacts    = (array) $request->input('contacts', []);
        $firstHome   = true;
        $firstMobile = true;
        $firstEmail  = true;

        foreach ($contacts as $c) {
            $ctype  = $c['type']  ?? '';
            $cnum   = $c['num']   ?? '';
            $cemail = $c['email'] ?? '';

            if (!empty($cnum)) {
                if ($ctype === 'Home' && $firstHome) {
                    DB::table('patient_data')->where('pid', $newpid)->update(['phone_home' => $cnum]);
                    $firstHome = false;
                } elseif ($ctype === 'Mobile' && $firstMobile) {
                    DB::table('patient_data')->where('pid', $newpid)->update(['phone_cell' => $cnum]);
                    $firstMobile = false;
                } else {
                    DB::table('contact_numbers')->insert(['pid' => $newpid, 'type' => 'PATIENT', 'contact_type' => $ctype, 'contact_number' => $cnum]);
                }
            }
            if (!empty($cemail)) {
                if ($firstEmail) {
                    DB::table('patient_data')->where('pid', $newpid)->update(['email' => $cemail]);
                    $firstEmail = false;
                } else {
                    DB::table('contact_emails')->insert(['pid' => $newpid, 'type' => 'PATIENT', 'email' => $cemail]);
                }
            }
        }

        // ── Guardian contacts & emails ────────────────────────────────────────
        foreach ((array) $request->input('guardian_contacts', []) as $gc) {
            if (!empty($gc['num'])) {
                DB::table('contact_numbers')->insert(['pid' => $newpid, 'type' => 'GUARDIAN', 'contact_type' => $gc['type'] ?? '', 'contact_number' => $gc['num']]);
            }
            if (!empty($gc['email'])) {
                DB::table('contact_emails')->insert(['pid' => $newpid, 'type' => 'GUARDIAN', 'email' => $gc['email']]);
            }
        }

        // ── Ward contacts ─────────────────────────────────────────────────────
        foreach ((array) $request->input('ward_contacts', []) as $wc) {
            if (empty($wc['type']) && empty($wc['num'])) continue;
            DB::table('contact_numbers')->insert(['pid' => $newpid, 'type' => 'WARD_OF_STATE', 'contact_type' => $wc['type'] ?? '', 'contact_number' => $wc['num'] ?? '']);
        }

        // ── NOK / Interested Party entries ────────────────────────────────────
        $nokEntries = (array) $request->input('nok', []);
        foreach ($nokEntries as $i => $nok) {
            $nokFname = trim($nok['fname'] ?? '');
            $nokLname = trim($nok['lname'] ?? '');
            if (empty($nokFname) && empty($nokLname)) continue;

            if ($i === 0) {
                // First NOK goes into patient_data fields
                DB::table('patient_data')->where('pid', $newpid)->update([
                    'nok_title'        => $nok['title']        ?? '',
                    'nok_fname'        => $nokFname,
                    'nok_mname'        => $nok['mname']        ?? '',
                    'nok_lname'        => $nokLname,
                    'nok_maiden'       => $nok['maiden']       ?? '',
                    'nok_relationship' => $nok['relationship'] ?? '',
                    'nok_aaddress'     => $nok['address']      ?? '',
                    'nok_state'        => $nok['town']         ?? '',
                    'nok_same_as'      => $nok['same_as']      ?? '',
                ]);

                $pdRow  = DB::selectOne("SELECT id FROM patient_data WHERE pid = ?", [$newpid]);
                $pdRef  = $pdRow ? $pdRow->id : $newpid;

                foreach ((array) ($nok['ids'] ?? []) as $nokId) {
                    if (empty($nokId['id_num'])) continue;
                    DB::table('nok_ids')->insert(['nok_id' => $pdRef, 'pid' => $newpid, 'id_type' => $nokId['id_type'] ?? '', 'id_num' => $nokId['id_num'], 'table_name' => 'patient_data']);
                }

                $firstKinMobile = true;
                foreach ((array) ($nok['contacts'] ?? []) as $nc) {
                    if (empty($nc['num'])) continue;
                    if ($nc['type'] === 'Mobile' && $firstKinMobile) {
                        DB::table('patient_data')->where('pid', $newpid)->update(['kin_mobile' => $nc['num']]);
                        $firstKinMobile = false;
                        continue;
                    }
                    DB::table('nok_contact')->insert(['nok_id' => $pdRef, 'pid' => $newpid, 'contact_type' => $nc['type'] ?? '', 'contact_number' => $nc['num'], 'table_name' => 'patient_data']);
                }
                continue;
            }

            // Additional NOK entries → patient_data_intrest_party
            $ipPhone = '';
            foreach ((array) ($nok['contacts'] ?? []) as $nc) {
                if ($nc['type'] === 'Mobile' && !empty($nc['num'])) {
                    $ipPhone = $nc['num'];
                    break;
                }
            }

            $nokId = DB::table('patient_data_intrest_party')->insertGetId([
                'pid'                       => $newpid,
                'form_nok_same_as'          => $nok['same_as']      ?? '',
                'text_ip_title'             => $nok['title']        ?? '',
                'form_ip_fname'             => $nokFname,
                'form_ip_mname'             => $nok['mname']        ?? '',
                'form_ip_surname'           => $nokLname,
                'form_ip_maiden'            => $nok['maiden']       ?? '',
                'form_ip_relationship'      => $nok['relationship'] ?? '',
                'form_ip_address_line_1'    => $nok['address']      ?? '',
                'form_ip_town'              => $nok['town']         ?? '',
                'form_ip_phone'             => $ipPhone,
                'form_ip_email'             => '',
                'status'                    => 1,
                'created_date'              => now(),
            ]);

            foreach ((array) ($nok['ids'] ?? []) as $nokIdEntry) {
                if (empty($nokIdEntry['id_num'])) continue;
                DB::table('nok_ids')->insert(['nok_id' => $nokId, 'pid' => $newpid, 'id_type' => $nokIdEntry['id_type'] ?? '', 'id_num' => $nokIdEntry['id_num'], 'table_name' => 'patient_data_intrest_party']);
            }

            foreach ((array) ($nok['contacts'] ?? []) as $nc) {
                if (empty($nc['num'])) continue;
                DB::table('nok_contact')->insert(['nok_id' => $nokId, 'pid' => $newpid, 'contact_type' => $nc['type'] ?? '', 'contact_number' => $nc['num'], 'table_name' => 'patient_data_intrest_party']);
            }
        }

        return response()->json([
            'success' => true,
            'pid'     => $newpid,
            'message' => 'Patient registered successfully.',
        ], 201);
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    // Convert DD/MM/YYYY → YYYY-MM-DD (mirrors pDate() in save file)
    private function parseDate(?string $value): ?string
    {
        if (!$value) return null;
        $parts = explode('/', trim($value));
        if (count($parts) === 3) {
            return $parts[2] . '-' . $parts[1] . '-' . $parts[0];
        }
        return null;
    }

    // Mirrors generate_patient_id_sequence() — simple sequential fallback
    private function generatePatientIdSequence(int $pid): string
    {
        return str_pad((string) $pid, 8, '0', STR_PAD_LEFT);
    }

    private function resolvePharmacyId(string $username): string
    {
        $row = DB::selectOne(
            "SELECT pharmacy_location FROM gacl_group_pharmacy_location_access WHERE username = ? LIMIT 1",
            [$username]
        );
        return $row?->pharmacy_location ?? '';
    }
}
