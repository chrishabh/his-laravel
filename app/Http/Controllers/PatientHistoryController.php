<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PatientHistoryController extends Controller
{
    // ─── Chronic disease categories (mirrors get_chronic_type.php hard-coded list) ──
    private const CHRONIC_CATEGORIES = [
        1 => 'Cancers',
        2 => 'Cardiovascular Diseases (CVD)',
        3 => 'Chronic respiratory Diseases',
        4 => 'Diabetes mellitus',
        5 => 'Additional Diseases',
    ];

    // ─── Exam fields (mirrors history.inc.php $exams array) ───────────────────────
    private const EXAM_FIELDS = [
        'last_breast_exam',
        'last_cardiac_echo',
        'last_ecg',
        'last_gynocological_exam',
        'last_mammogram',
        'last_physical_exam',
        'last_prostate_exam',
        'last_rectal_exam',
        'last_sigmoidoscopy_colonoscopy',
        'last_retinal',
        'last_fluvax',
        'last_pneuvax',
        'last_ldl',
        'last_hemoglobin',
        'last_psa',
    ];

    // ─── All history_data columns that are directly mapped from layout_options HIS ─
    // These are the scalar columns that get_layout_form_value() processes
    // We store multi-row dynamic fields as ::-delimited strings in specific columns
    private const DIRECT_COLUMNS = [
        // Lifestyle
        'tobacco', 'coffee', 'alcohol', 'sleep_patterns', 'exercise_patterns',
        'seatbelt_use', 'counseling', 'hazardous_activities', 'recreational_drugs',
        'diet',
        // General / Exam
        'exams', 'usertext11', 'usertext12', 'usertext13', 'usertext14', 'usertext15',
        'usertext16', 'usertext17', 'usertext18', 'usertext19', 'usertext20',
        'usertext21', 'usertext22', 'usertext23', 'usertext24', 'usertext25',
        'usertext26', 'usertext27', 'usertext28', 'usertext29', 'usertext30',
        'userdate11', 'userdate12', 'userdate13', 'userdate14', 'userdate15',
        'userarea11', 'userarea12',
        'name_1', 'value_1', 'name_2', 'value_2', 'additional_history',
        'gen_exam', 'gen_data_text',
        // General medical history checkboxes
        'gen_vari_vain', 'gen_hyperten', 'gen_diabetes', 'gen_sickle_cell',
        'gen_fibroids__', 'gen_pid', 'gen_severe_migraine_', 'gen_thrombosis_str',
        'gen_hepatitis', 'gen_gall_bladder', 'gen_breast_disease', 'gen_allergies',
        'gen_infertility', 'gen_asthma', 'gen_epilepsy', 'gen_contact_lenses',
        'gen_contraceptive_co', 'gen_other',
        'past_opr_title', 'Operation_Notes', 'Heart_Disease__', 'past_oprrk_text',
        'Depression',
        // Family history
        'history_mother', 'dc_mother',
        'history_father', 'dc_father',
        'history_siblings', 'dc_siblings',
        'history_offspring', 'dc_offspring',
        'history_spouse', 'dc_spouse',
        'relatives_cancer', 'relatives_tuberculosis', 'relatives_diabetes',
        'relatives_high_blood_pressure', 'relatives_heart_problems', 'relatives_stroke',
        'relatives_epilepsy', 'relatives_mental_illness', 'relatives_suicide',
        'family_his_text', 'relative_text', 'other_text',
        // Blood
        'blood', 'blood_produce', 'blood_hb', 'blood_group', 'blood_abo', 'blood_rh',
        'serology', 'serology_vdrl', 'serology_sct', 'blood_text',
        // Transfusion (static 2 rows, dynamic rows in transfusion_his_*)
        'transfusion_hospital1', 'transfusion_amount1', 'transfusion_date1',
        'transfusion_hospital2', 'transfusion_amount2', 'transfusion_date2',
        'transfusio_hospital3', 'transfusion_amount4', 'transfusion_date3',
        'trans_reason',
        // Previous hospitalizations (static rows + dynamic in hospital_input_hid etc.)
        'pre_hosp',
        'Pre_hospital1', 'pre_date1', 'pre_duration1',
        'Pre_hospital2', 'pre_date2', 'pre_duration2',
        'Pre_hospital3', 'pre_date3', 'pre_duration3',
        // Surgical history (static label rows + dynamic in s_op_name_hidd etc.)
        'operation_label_1', 'operation_label_2', 'operation_label2',
        // Chronic diseases (static row + dynamic in chr_*_hidden)
        'chr_date', 'chr_name', 'chr_comments', 'chr_disease_type',
        'chr_disease_type_hidden',
        // Other tab (dynamic in other_name_hidden / other_value_hidden)
        // Personal & Social History
        'per_livin', 'per_house', 'per_owner', 'per_rent', 'per_flat', 'per_high',
        'per_stairs', 'per_elevator', 'per_beds', 'per_occupants', 'per_conv',
        'per_water', 'per_pipe', 'per_stored', 'per_toi_fac', 'per_wc', 'per_lf_other',
        'per_lat', 'per_light', 'per_elect', 'per_elec_other', 'per_gar', 'per_truck',
        'per_burn', 'per_bury', 'per_child', 'per_nofch', 'per_ages', 'per_age_range',
        'per_depend', 'per_relation', 'label_per_history', 'history_text',
        // Neurological
        'neuro_no_difficulty', 'neuro_weakness', 'neuro_dizziness', 'neuro_numbness',
        'neuro_droway', 'neuro_paralysis', 'neuro_semi_comatose', 'neuro_seizure',
        'neuro_comatose', 'neuro_neck_stiffness', 'neuro_unresponsive', 'neuro_headache',
        'neuro_responsive_to', 'neuro_text',
        // Circulatory
        'circ_no_difficulty', 'circ_oedema', 'circ_vericositites', 'circ_cyanosia',
        'circulatory_numbness', 'circ_syncope', 'circ_calf_pain', 'circ_dizziness',
        'circ_palpitations', 'circ_ivin', 'circ_chest_pains', 'circ_pallor',
        'circ_epistaxis', 'circ_add_data', 'circu_text', 'cir_add_text_data',
        // Respiratory
        'res_no_difficulty', 'res_clabbing', 'res_hemoptysis', 'res_breathing',
        'post_nasal_drip', 'respiratory_describe', 'cough', 'sputum', 'sputum_desc',
        'respiratory_pain', 'Frequent_colds', 'resp_sinusitis', 'resp_add_data',
        'cough_desc', 'res_add_data', 'respiration_text',
        // Urinary
        'urinary_no_difficult', 'Nocturix', 'Incontinent', 'Frequency', 'Dribbling',
        'Harmaturia', 'urinary_Pain', 'Color_of_Urine', 'Cathetar', 'Yes', 'No',
        'Date_of_Insert', 'urinary_add_data', 'urinary_text', 'urinary_add_text_d',
        // Musculoskeletal
        'skeletal_pain', 'Coe', 'Stiffness', 'skeletal_add_data', 'mus_skl_text',
        'mus_add_slal_text', 'skeltal_eformitles',
        // Skin
        'skin_abnormality', 'skin_diaphoresis', 'skin_discoloration', 'skin_rashes',
        'skin_dryness', 'skin_lesion', 'skin_flushed', 'skin_jaundiced',
        'skin_text', 'skin_textarea', 'skin_add_data_text',
        // Communication
        'communications_no_d', 'comm_aphasis', 'comm_can_understand', 'comm_dysphasic',
        'comm_can_express', 'comm_add_data', 'communi_text', 'comm_add_text_d',
        'languages', 'languages_spoken', 'language_ustood', 'languages_read',
        // Hearing
        'hearing_no_difficul', 'hearing_discharge', 'hearing_discharge_r',
        'hearing_discharge_l', 'hearing_pain', 'hearing_pain_r', 'hearing_pain_l',
        'hearing_deaf', 'hearing_deaf_r', 'hearing_deaf_l', 'hearing_tinnitus',
        'hearing_tinnitus_r', 'hearing_tinnitus_l', 'hearing_aid', 'hearing_aid_r',
        'hearing_aid_l', 'hearing_add_data', 'label_hearing_text',
        // Reproductive
        'reproductive_normal', 'repro_menstrual', 'menstrual_yes', 'menstrual_no',
        'repro_pregnant', 'pregnant_yes', 'pregnant_no', 'repro_weeks', 'reporo_lnmp',
        'repro_gravida', 'repro_para', 'repro_contraceptive', 'repro_meno',
        'menopausal_yes', 'menopausal_no', 'menopausal_unsure', 'repro_breast',
        'refro_self', 'breat_yes', 'breast_no', 'lap_test', 'lap_result',
        'repro_add_data', 'repro_consent', 'consent_yes', 'consent_no',
        'reproduc_tecx',
        // Dentures
        'dentures', 'dentures0', 'dentures1', 'dentures2', 'dentures3',
        // Orientation/Communication extras
        'orientation_unit', 'orientation_yes', 'orientation_no', 'orientation_reason',
        'language1', 'language_spoken1', 'language_understood1', 'language_read1',
        'language3', 'language_spoken31', 'language_understood3', 'language_read3',
        'language_spoken3',
        // Clinical history imaging
        'clinical_hist_xray', 'clinical_hist_ultra', 'clinical_hist_cont',
        'clinical_hist_ct', 'clinical_hist_mri',
        // Misc section labels stored as data
        'lyfstyle_text', 'gen_data_text', 'usertext11', 'gen_exam',
        'label_depend', 'diagnosis_cd', 'pro_type_text',
        'her_left_text', 'her_left_text_r', 'her_text_note',
        'res_des_sta', 'cou_des_text', 'spe_res_text',
        'hist_text_rea', 'other_dep_field',
        // Exam dates (last_* fields handled separately via EXAM_FIELDS)
        'last_exam_results',
        // Repr history
        'repr_history_taken_b', 'repr_label_date', 'repr_label_time',
        'repr_label_checkedby',
        // Language rows
        'language_label_R3', 'lang_label_spokenR3', 'lang_label_undersR3',
        'lang_label_readR3',
        // Skeletal labels
        'skeletal_label_nodiff', 'skeletal_label_tremors',
        // Signature
        'signature',
        // Deprecated surgery dates (from history.inc.php $obsoletes)
        'cataract_surgery', 'tonsillectomy', 'appendectomy', 'cholecystestomy',
        'heart_surgery', 'hysterectomy', 'hernia_repair', 'hip_replacement',
        'knee_replacement',
    ];

    // ─── GET /api/patients/{pid}/history ─────────────────────────────────────────
    // Mirrors: history.php — read-only view load
    // Returns full history_data row + parsed dynamic multi-row sections

    public function show(int $pid, Request $request)
    {
        $this->ensureHistoryRow($pid);

        $row = DB::selectOne(
            'SELECT * FROM history_data WHERE pid = ? ORDER BY id DESC LIMIT 1',
            [$pid]
        );

        return response()->json([
            'history'     => $this->parseHistoryRow((array) $row),
            'exams_meta'  => $this->examsMeta(),
        ]);
    }

    // ─── GET /api/patients/{pid}/history/edit ────────────────────────────────────
    // Mirrors: history_full.php — edit form load
    // Returns history data + smoke codes + form options for all dropdowns

    public function edit(int $pid, Request $request)
    {
        $this->ensureHistoryRow($pid);

        $row = DB::selectOne(
            'SELECT * FROM history_data WHERE pid = ? ORDER BY id DESC LIMIT 1',
            [$pid]
        );

        $smokeCodes = $this->getSmokeCodes();

        return response()->json([
            'history'             => $this->parseHistoryRow((array) $row),
            'smoke_codes'         => $smokeCodes,
            'chronic_categories'  => self::CHRONIC_CATEGORIES,
            'exams_meta'          => $this->examsMeta(),
        ]);
    }

    // ─── PUT /api/patients/{pid}/history ─────────────────────────────────────────
    // Mirrors: history_save.php — full save of all HIS form fields
    // Handles all dynamic multi-row sections with :: delimiter encoding

    public function save(int $pid, Request $request)
    {
        $this->ensureHistoryRow($pid);

        $d = $request->input('history', []);

        $newdata = [];

        // ── Direct scalar fields ────────────────────────────────────────────────
        foreach (self::DIRECT_COLUMNS as $col) {
            if (array_key_exists($col, $d)) {
                $newdata[$col] = $d[$col] ?? null;
            }
        }

        // ── Exam date fields ────────────────────────────────────────────────────
        foreach (self::EXAM_FIELDS as $col) {
            if (array_key_exists($col, $d)) {
                $newdata[$col] = $d[$col] ?? null;
            }
        }

        // ── Tobacco radio sync: store single value ──────────────────────────────
        if (array_key_exists('tobacco', $d)) {
            $newdata['tobacco'] = $d['tobacco'] ?? null;
        }

        // ── Language multi-value ────────────────────────────────────────────────
        // form_language[] → stored as comma-joined
        if (isset($d['language_list']) && is_array($d['language_list'])) {
            $newdata['languages'] = implode(',', array_filter($d['language_list']));
        }

        // ── Family History: siblings (dynamic rows) ─────────────────────────────
        // Mirrors: form_history_siblings_extra[] + form_dc_siblings_extra[]
        // + hidden_decode_sibling_value[]  →  sibling_input_hid, sibling_dcode_hid
        if (isset($d['siblings']) && is_array($d['siblings'])) {
            $names  = array_column($d['siblings'], 'name');
            $codes  = array_column($d['siblings'], 'dc_code');
            $decodes = array_column($d['siblings'], 'dc_desc');
            $newdata['sibling_input_hid'] = implode('::', array_filter($names));
            $sibling_dc   = implode('::', array_filter($codes));
            $sibling_hidd = implode(':::', array_filter($decodes));
            $newdata['sibling_dcode_hid'] = $sibling_dc . '!!!' . $sibling_hidd;
        }

        // ── Family History: offspring (dynamic rows) ────────────────────────────
        if (isset($d['offspring']) && is_array($d['offspring'])) {
            $names   = array_column($d['offspring'], 'name');
            $codes   = array_column($d['offspring'], 'dc_code');
            $decodes = array_column($d['offspring'], 'dc_desc');
            $newdata['offspring_input_hid'] = implode('::', array_filter($names));
            $offspring_dc   = implode('::', array_filter($codes));
            $offspring_hidd = implode(':::', array_filter($decodes));
            $newdata['offspring_dcode_hid'] = $offspring_dc . '!!!' . $offspring_hidd;
        }

        // ── Transfusion History (dynamic rows) ──────────────────────────────────
        // form_transfusion_hospital[] / form_transfusion_amount[] / form_transfusion_date[]
        // → transfusion_his_name, transfusion_his_amou, transfusion_his_date
        if (isset($d['transfusions']) && is_array($d['transfusions'])) {
            $hospitals = array_column($d['transfusions'], 'hospital');
            $amounts   = array_column($d['transfusions'], 'amount');
            $dates     = array_column($d['transfusions'], 'date');
            $newdata['transfusion_his_name'] = implode('::', array_filter($hospitals));
            $newdata['transfusion_his_amou'] = implode('::', array_filter($amounts));
            $newdata['transfusion_his_date'] = implode('::', array_filter($dates));
        }

        // ── Other tab (dynamic name/value rows) ─────────────────────────────────
        // form_name_other[] / form_value_other[]
        // → other_name_hidden, other_value_hidden
        if (isset($d['other_items']) && is_array($d['other_items'])) {
            $names  = array_column($d['other_items'], 'name');
            $values = array_column($d['other_items'], 'value');
            $newdata['other_name_hidden']  = implode('::', array_filter($names));
            $newdata['other_value_hidden'] = implode('::', array_filter($values));
        }

        // ── Personal & Social History: department/relation rows ─────────────────
        // form_department_name[] / form_relation_label[]
        // → dept_name_hidden, dept_rel_hidden
        if (isset($d['departments']) && is_array($d['departments'])) {
            $depts = array_column($d['departments'], 'name');
            $rels  = array_column($d['departments'], 'relation');
            $newdata['dept_name_hidden'] = implode('::', array_filter($depts));
            $newdata['dept_rel_hidden']  = implode('::', array_filter($rels));
        }

        // ── Previous Hospitalizations (dynamic rows) ────────────────────────────
        // form_Pre_hospital[] / form_pre_date[] / form_pre_duration[]
        // → hospital_input_hid, date_input_hid, dursty_input_hid
        if (isset($d['hospitalizations']) && is_array($d['hospitalizations'])) {
            $hosps     = array_column($d['hospitalizations'], 'hospital');
            $dates     = array_column($d['hospitalizations'], 'date');
            $durations = array_column($d['hospitalizations'], 'duration');
            $newdata['hospital_input_hid'] = implode('::', array_filter($hosps));
            $newdata['date_input_hid']     = implode('::', array_filter($dates));
            $newdata['dursty_input_hid']   = implode('::', array_filter($durations));
        }

        // ── Surgical History (static fields only — s_op_name_hidd does not exist in DB) ─
        if (isset($d['operation_label_1'])) $newdata['operation_label_1'] = $d['operation_label_1'];
        if (isset($d['operation_label_2'])) $newdata['operation_label_2'] = $d['operation_label_2'];
        if (isset($d['operation_label2']))  $newdata['operation_label2']  = $d['operation_label2'];
        if (isset($d['Operation_Notes']))   $newdata['Operation_Notes']   = $d['Operation_Notes'];

        // ── Chronic Diseases (dynamic rows) ─────────────────────────────────────
        // form_chr_date_hid[] / form_chr_name_hid[] / form_chr_disease_type_hid[] / form_chr_comments_hid[]
        // → chr_date_hidden, chr_name_hidden, chr_disease_type_hidden, chr_comments_hidden
        if (isset($d['chronic_diseases']) && is_array($d['chronic_diseases'])) {
            $dates   = array_column($d['chronic_diseases'], 'date');
            $names   = array_column($d['chronic_diseases'], 'category');
            $types   = array_column($d['chronic_diseases'], 'type');
            $comments = array_column($d['chronic_diseases'], 'comments');
            // Clear the static placeholder hidden fields (mirrors history_save.php behavior)
            $newdata['chr_date_hidden']         = implode('::', array_filter($dates));
            $newdata['chr_name_hidden']         = implode('::', array_filter($names));
            $newdata['chr_disease_type_hidden'] = implode('::', array_filter($types));
            $newdata['chr_comments_hidden']     = implode('::', array_filter($comments));
        }

        // ── Persist ─────────────────────────────────────────────────────────────
        $exists = DB::selectOne('SELECT id FROM history_data WHERE pid = ?', [$pid]);
        if ($exists) {
            DB::table('history_data')->where('pid', $pid)->update(
                array_merge($newdata, ['date' => now()])
            );
        } else {
            DB::table('history_data')->insert(
                array_merge($newdata, ['pid' => $pid, 'date' => now()])
            );
        }

        // ── General section summary (mirrors update_history_runner.php) ──────────
        $summary = $this->buildGeneralSummary($pid);

        return response()->json([
            'success'          => true,
            'general_summary'  => $summary,
        ]);
    }

    // ─── GET /api/patients/{pid}/history/chronic-types ───────────────────────────
    // Mirrors: get_chronic_type.php — AJAX call to get sub-types for a chronic category
    // POST sel_val → JSON of option_id: title

    public function chronicTypes(int $pid, Request $request)
    {
        $request->validate(['category' => 'required|integer|min:1|max:5']);
        $selVal = (int) $request->input('category');

        $options = [];

        if ($selVal === 1) {
            // Cancer list: option_id is the key, ucfirst(option_id) is the display
            $rows = DB::select(
                "SELECT option_id, title FROM list_options
                 WHERE list_id = 'cancer_list' AND activity = 1
                 ORDER BY option_id"
            );
            foreach ($rows as $r) {
                $options[$r->option_id] = ucfirst($r->option_id);
            }
        } else {
            $listId = 'chronic_disease_type_list_' . $selVal;
            $rows = DB::select(
                "SELECT option_id, title FROM list_options
                 WHERE list_id = ? AND activity = 1
                 ORDER BY title",
                [$listId]
            );
            foreach ($rows as $r) {
                $options[$r->option_id] = $r->title;
            }
        }

        return response()->json($options);
    }

    // ─── GET /api/patients/{pid}/history/general-summary ────────────────────────
    // Mirrors: update_history_runner.php — returns condensed general section text
    // (used to update the patient summary widget after save)

    public function generalSummary(int $pid)
    {
        return response()->json([
            'summary' => $this->buildGeneralSummary($pid),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────────

    /**
     * Ensure a history_data row exists for this patient (mirrors newHistoryData())
     */
    private function ensureHistoryRow(int $pid): void
    {
        $exists = DB::selectOne('SELECT id FROM history_data WHERE pid = ? LIMIT 1', [$pid]);
        if (!$exists) {
            DB::table('history_data')->insert(['pid' => $pid, 'date' => now()]);
        }
    }

    /**
     * Parse raw history_data row into structured API response.
     * Explodes all ::-delimited multi-row fields back into arrays.
     */
    private function parseHistoryRow(array $row): array
    {
        // ── Dynamic multi-row sections ─────────────────────────────────────────

        // Siblings: sibling_input_hid (::) + sibling_dcode_hid (dc_code!!!dc_desc)
        $siblingNames   = $this->splitDelimited($row['sibling_input_hid'] ?? '');
        [$sibDc, $sibDesc] = $this->splitDcHidden($row['sibling_dcode_hid'] ?? '');
        $siblings = [];
        foreach ($siblingNames as $i => $name) {
            $siblings[] = [
                'name'    => $name,
                'dc_code' => $sibDc[$i] ?? '',
                'dc_desc' => $sibDesc[$i] ?? '',
            ];
        }

        // Offspring
        $offspringNames = $this->splitDelimited($row['offspring_input_hid'] ?? '');
        [$offDc, $offDesc] = $this->splitDcHidden($row['offspring_dcode_hid'] ?? '');
        $offspring = [];
        foreach ($offspringNames as $i => $name) {
            $offspring[] = [
                'name'    => $name,
                'dc_code' => $offDc[$i] ?? '',
                'dc_desc' => $offDesc[$i] ?? '',
            ];
        }

        // Transfusion history
        $trHospitals = $this->splitDelimited($row['transfusion_his_name'] ?? '');
        $trAmounts   = $this->splitDelimited($row['transfusion_his_amou'] ?? '');
        $trDates     = $this->splitDelimited($row['transfusion_his_date'] ?? '');
        $transfusions = [];
        $maxTr = max(count($trHospitals), count($trAmounts), count($trDates));
        for ($i = 0; $i < $maxTr; $i++) {
            $transfusions[] = [
                'hospital' => $trHospitals[$i] ?? '',
                'amount'   => $trAmounts[$i] ?? '',
                'date'     => $trDates[$i] ?? '',
            ];
        }

        // Other items
        $otherNames  = $this->splitDelimited($row['other_name_hidden'] ?? '');
        $otherValues = $this->splitDelimited($row['other_value_hidden'] ?? '');
        $otherItems = [];
        $maxOth = max(count($otherNames), count($otherValues));
        for ($i = 0; $i < $maxOth; $i++) {
            $otherItems[] = [
                'name'  => $otherNames[$i] ?? '',
                'value' => $otherValues[$i] ?? '',
            ];
        }

        // Personal & Social: department/relation
        $deptNames = $this->splitDelimited($row['dept_name_hidden'] ?? '');
        $deptRels  = $this->splitDelimited($row['dept_rel_hidden'] ?? '');
        $departments = [];
        $maxDept = max(count($deptNames), count($deptRels));
        for ($i = 0; $i < $maxDept; $i++) {
            $departments[] = [
                'name'     => $deptNames[$i] ?? '',
                'relation' => $deptRels[$i] ?? '',
            ];
        }

        // Previous hospitalizations
        $hospNames  = $this->splitDelimited($row['hospital_input_hid'] ?? '');
        $hospDates  = $this->splitDelimited($row['date_input_hid'] ?? '');
        $hospDurs   = $this->splitDelimited($row['dursty_input_hid'] ?? '');
        $hospitalizations = [];
        $maxHosp = max(count($hospNames), count($hospDates), count($hospDurs));
        for ($i = 0; $i < $maxHosp; $i++) {
            $hospitalizations[] = [
                'hospital' => $hospNames[$i] ?? '',
                'date'     => $hospDates[$i] ?? '',
                'duration' => $hospDurs[$i] ?? '',
            ];
        }

        // Surgical history (static fields only)
        $surgicalHistory = [
            'operation_label_1' => $row['operation_label_1'] ?? null,
            'operation_label_2' => $row['operation_label_2'] ?? null,
            'operation_label2'  => $row['operation_label2']  ?? null,
            'Operation_Notes'   => $row['Operation_Notes']   ?? null,
        ];

        // Chronic diseases
        $chrDates    = $this->splitDelimited($row['chr_date_hidden'] ?? '');
        $chrNames    = $this->splitDelimited($row['chr_name_hidden'] ?? '');
        $chrTypes    = $this->splitDelimited($row['chr_disease_type_hidden'] ?? '');
        $chrComments = $this->splitDelimited($row['chr_comments_hidden'] ?? '');
        $chronicDiseases = [];
        $maxChr = max(count($chrDates), count($chrNames), count($chrTypes));
        for ($i = 0; $i < $maxChr; $i++) {
            $catId = (int) ($chrNames[$i] ?? 0);
            $chronicDiseases[] = [
                'date'          => $chrDates[$i] ?? '',
                'category'      => $chrNames[$i] ?? '',
                'category_label'=> self::CHRONIC_CATEGORIES[$catId] ?? '',
                'type'          => $chrTypes[$i] ?? '',
                'comments'      => $chrComments[$i] ?? '',
            ];
        }

        // ── Exam dates ─────────────────────────────────────────────────────────
        $exams = [];
        foreach (self::EXAM_FIELDS as $field) {
            $exams[$field] = $row[$field] ?? null;
        }

        // ── Remove dynamic-only columns from scalar output ─────────────────────
        $dynamicOnlyCols = [
            'sibling_input_hid', 'sibling_dcode_hid',
            'offspring_input_hid', 'offspring_dcode_hid',
            'transfusion_his_name', 'transfusion_his_amou', 'transfusion_his_date',
            'other_name_hidden', 'other_value_hidden',
            'dept_name_hidden', 'dept_rel_hidden',
            'hospital_input_hid', 'date_input_hid', 'dursty_input_hid',
            'chr_date_hidden', 'chr_name_hidden', 'chr_disease_type_hidden', 'chr_comments_hidden',
        ];
        foreach ($dynamicOnlyCols as $col) {
            unset($row[$col]);
        }

        return array_merge($row, [
            'siblings'         => $siblings,
            'offspring'        => $offspring,
            'transfusions'     => $transfusions,
            'other_items'      => $otherItems,
            'departments'      => $departments,
            'hospitalizations' => $hospitalizations,
            'surgical_history' => $surgicalHistory,
            'chronic_diseases' => $chronicDiseases,
            'exams'            => $exams,
        ]);
    }

    /**
     * Split a ::-delimited string into a trimmed array, filtering empties
     */
    private function splitDelimited(string $val): array
    {
        if ($val === '') return [];
        return array_values(array_filter(explode('::', $val), fn($v) => $v !== ''));
    }

    /**
     * Split the dc_code!!!dc_desc format used for ICD code + description storage
     * Returns [codes[], descs[]]
     */
    private function splitDcHidden(string $val): array
    {
        if ($val === '') return [[], []];
        $parts = explode('!!!', $val, 2);
        $codes = $this->splitDelimited($parts[0] ?? '');
        // desc side uses ::: as delimiter
        $rawDesc = $parts[1] ?? '';
        $descs = $rawDesc !== '' ? explode(':::', $rawDesc) : [];
        return [$codes, $descs];
    }

    /**
     * Get smoking SNOMED codes (mirrors getSmokeCodes())
     */
    private function getSmokeCodes(): array
    {
        $rows = DB::select(
            "SELECT option_id, codes FROM list_options
             WHERE list_id = 'smoking_status' AND activity = 1
             ORDER BY seq"
        );
        $result = [];
        foreach ($rows as $r) {
            $result[$r->option_id] = $r->codes ?? '';
        }
        return $result;
    }

    /**
     * Build the general section summary text (mirrors update_history_runner.php)
     * Returns a max-80-char summary of filled general HIS fields
     */
    private function buildGeneralSummary(int $pid): string
    {
        $historyRow = DB::selectOne(
            'SELECT * FROM history_data WHERE pid = ? ORDER BY id DESC LIMIT 1',
            [$pid]
        );
        if (!$historyRow) return '';

        $historyArr = (array) $historyRow;

        // Only group_id = 1 (GENERAL section) fields, excluding 'exams'
        $generalFields = DB::select(
            "SELECT field_id, title FROM layout_options
             WHERE form_id = 'HIS' AND group_id = 1
             ORDER BY seq"
        );

        $parts = [];
        foreach ($generalFields as $f) {
            if ($f->field_id === 'exams') continue;
            $val = $historyArr[$f->field_id] ?? '';
            if (!empty($val) && $val !== '') {
                $parts[] = $f->title;
            }
        }

        $text = implode(', ', $parts);
        if (strlen($text) > 80) {
            $text = substr($text, 0, 80) . '...(Click to view)';
        }
        return $text;
    }

    /**
     * Exam field metadata for the view form
     */
    private function examsMeta(): array
    {
        return [
            'last_breast_exam'              => 'Breast Exam',
            'last_cardiac_echo'             => 'Cardiac Echo',
            'last_ecg'                      => 'ECG',
            'last_gynocological_exam'       => 'Gynecological Exam',
            'last_mammogram'                => 'Mammogram',
            'last_physical_exam'            => 'Physical Exam',
            'last_prostate_exam'            => 'Prostate Exam',
            'last_rectal_exam'              => 'Rectal Exam',
            'last_sigmoidoscopy_colonoscopy' => 'Sigmoid/Colonoscopy',
            'last_retinal'                  => 'Retinal Exam',
            'last_fluvax'                   => 'Flu Vaccination',
            'last_pneuvax'                  => 'Pneumonia Vaccination',
            'last_ldl'                      => 'LDL',
            'last_hemoglobin'               => 'Hemoglobin',
            'last_psa'                      => 'PSA',
        ];
    }
}
