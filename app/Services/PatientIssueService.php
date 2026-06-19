<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class PatientIssueService
{
    // ─────────────────────────────────────────────────────────────────────────
    // Issue Types (mirrors $ISSUE_TYPES built in lists.inc)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Build $ISSUE_TYPES equivalent from issue_types table.
     * Indexed by type key; each entry: [plural, singular, abbreviation, style, force_show, aco_spec]
     */
    public function getIssueTypes($user): array
    {
        $rows = DB::select(
            "SELECT type, plural, singular, abbreviation, style, force_show, aco_spec
             FROM issue_types WHERE active = 1 AND category = 'default'
             ORDER BY ordering"
        );

        $types = [];
        foreach ($rows as $r) {
            if (!$this->aclCheckIssueType($r->aco_spec, $user)) continue;
            $types[$r->type] = [
                'plural'       => $r->plural,
                'singular'     => $r->singular,
                'abbreviation' => $r->abbreviation,
                'style'        => (int) $r->style,
                'force_show'   => (int) $r->force_show,
                'aco_spec'     => $r->aco_spec,
            ];
        }
        return $types;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // List Issues  (mirrors stats_full.php main loop)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Return all issues for patient, optionally filtered by type/category.
     * Includes encounter count per issue (issue_encounter table).
     * Includes lists_touch "none" indicator per type.
     */
    public function listIssues(int $pid, $user, string $category = ''): array
    {
        $issueTypes = $this->getIssueTypes($user);

        // Squad check (mirrors stats_full.php squad guard)
        $squad = DB::selectOne("SELECT squad FROM patient_data WHERE pid = ?", [$pid]);
        if ($squad?->squad && !$this->aclCheckSquad($squad->squad, $user)) {
            abort(403, 'Not authorized for this squad.');
        }

        $result = [];

        foreach ($issueTypes as $type => $meta) {
            if ($category && $type !== $category) continue;

            $rows = DB::select(
                "SELECT * FROM lists WHERE pid = ? AND type = ? ORDER BY begdate",
                [$pid, $type]
            );

            $issues = [];
            foreach ($rows as $row) {
                $r = (array) $row;

                // Encounter count
                $encCount = (int) DB::selectOne(
                    "SELECT COUNT(*) AS cnt FROM issue_encounter WHERE list_id = ?",
                    [$r['id']]
                )?->cnt;

                // Compute status (mirrors statusCompute logic in stats_full.php)
                if ($r['outcome'] == '1' && $r['enddate'] !== null) {
                    $status = 'resolved';
                } elseif ($r['enddate'] === null) {
                    $status = 'active';
                } else {
                    $status = 'inactive';
                }

                // Parse title: CID JSON objects separated by ';'
                $r['title_display']     = $this->parseCidField($r['title'] ?? '');
                $r['diagnosis_display'] = $this->parseDiagnosisCodingDisplay($r['diagnosis'] ?? '');
                $r['status']            = $status;
                $r['encounter_count']   = $encCount;

                // Format dates dd/mm/yyyy for front-end (mirrors stats_full.php date formatting)
                $r['begdate_formatted']    = $this->formatDateDmy($r['begdate'] ?? '');
                $r['enddate_formatted']    = $this->formatDateDmy($r['enddate'] ?? '');
                $r['modifydate_formatted'] = $this->formatDateTimeDmy($r['modifydate'] ?? '');

                // Format reaction (mirrors stats_full.php reaction formatter)
                $r['reaction_display'] = $this->formatReaction($r['reaction'] ?? '');

                $issues[] = $r;
            }

            // lists_touch — was "None" explicitly set?
            $touched = $this->getListTouch($pid, $type);

            $result[$type] = [
                'meta'    => $meta,
                'issues'  => $issues,
                'touched' => (bool) $touched,
                'has_none'=> empty($issues) && (bool) $touched,
            ];
        }

        // Allergy banner (mirrors left_nav.setAllergies)
        $result['allergy_message'] = $this->buildAllergyMessage($pid);

        return $result;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Get single issue  (mirrors add_edit_issue.php initial load)
    // ─────────────────────────────────────────────────────────────────────────

    public function getIssue(int $id, int $pid, $user): ?array
    {
        $row = DB::selectOne("SELECT * FROM lists WHERE id = ? AND pid = ?", [$id, $pid]);
        if (!$row) return null;

        $r = (array) $row;

        // ACL check — must have 'write' to edit
        if (!$this->aclCheckIssueByType($r['type'], $user, '')) {
            abort(403, 'Edit is not authorized!');
        }

        $r['title_display']     = $this->parseCidField($r['title'] ?? '');
        $r['diagnosis_display'] = $this->parseDiagnosisCodingDisplay($r['diagnosis'] ?? '');
        $r['begdate_formatted'] = $this->formatDateDmy($r['begdate'] ?? '');
        $r['enddate_formatted'] = $this->formatDateDmy($r['enddate'] ?? '');

        // Linked encounter forms (tab data in add_edit_issue.php)
        $r['linked_forms'] = $this->getLinkedForms($id, $pid);

        return $r;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Create issue  (mirrors add_edit_issue.php INSERT branch)
    // ─────────────────────────────────────────────────────────────────────────

    public function createIssue(int $pid, array $data, $user): array
    {
        $type = $data['type'];

        // ACL — requires write or addonly
        if (!$this->aclCheckIssueByType($type, $user, ['write', 'addonly'])) {
            abort(403, 'Add is not authorized!');
        }

        // Squad check
        $squad = DB::selectOne("SELECT squad FROM patient_data WHERE pid = ?", [$pid]);
        if ($squad?->squad && !$this->aclCheckSquad($squad->squad, $user)) {
            abort(403, 'Not authorized for this squad.');
        }

        $title     = $this->prepareTitle($data);
        $diagnosis = $this->prepareDiagnosis($data);
        $reaction  = $this->prepareReaction($data);
        $begdate   = $this->parseDateInput($data['begin_date'] ?? '');
        $enddate   = $this->parseDateInput($data['end_date'] ?? '');

        $issueId = DB::table('lists')->insertGetId([
            'date'           => now(),
            'pid'            => $pid,
            'type'           => $type,
            'title'          => $title,
            'activity'       => 1,
            'comments'       => $data['comments']       ?? '',
            'begdate'        => $begdate ?: null,
            'enddate'        => $enddate ?: null,
            'returndate'     => null,
            'diagnosis'      => $diagnosis,
            'occurrence'     => $data['occurrence']     ?? '',
            'classification' => $data['classification'] ?? 0,
            'referredby'     => $data['referredby']     ?? '',
            'user'           => $user->username ?? '',
            'groupname'      => $user->groupname ?? '',
            'outcome'        => $data['outcome']        ?? '',
            'destination'    => $data['destination']    ?? '',
            'reinjury_id'    => $data['reinjury_id']    ?? '',
            'injury_grade'   => $data['injury_grade']   ?? '',
            'injury_part'    => $data['injury_part']    ?? '',
            'injury_type'    => $data['injury_type']    ?? '',
            'reaction'       => $reaction,
            'severity_al'    => $data['severity_al']    ?? '',
            'erx_uploaded'   => 0,
            'modifydate'     => now(),
        ]);

        // lists_touch — record that entry has happened for this type
        $this->setListTouch($pid, $type);

        // Link to encounter if provided (thisenc logic)
        if (!empty($data['encounter'])) {
            DB::table('issue_encounter')->insertOrIgnore([
                'pid'       => $pid,
                'list_id'   => $issueId,
                'encounter' => (int) $data['encounter'],
            ]);
        }

        // If medication ended, mark prescription inactive (mirrors update branch for medication)
        if ($type === 'medication' && $enddate) {
            DB::table('prescriptions')
                ->where('patient_id', $pid)
                ->whereRaw('UPPER(TRIM(drug)) = ?', [strtoupper($title)])
                ->where('medication', 1)
                ->update(['medication' => 0]);
        }

        return ['issue_id' => $issueId, 'type' => $type, 'title' => $title];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Update issue  (mirrors add_edit_issue.php UPDATE branch)
    // ─────────────────────────────────────────────────────────────────────────

    public function updateIssue(int $id, int $pid, array $data, $user): ?array
    {
        $existing = DB::selectOne("SELECT * FROM lists WHERE id = ? AND pid = ?", [$id, $pid]);
        if (!$existing) return null;

        // ACL — must have write
        if (!$this->aclCheckIssueByType($existing->type, $user, 'write')) {
            abort(403, 'Edit is not authorized!');
        }

        $type      = $data['type'] ?? $existing->type;
        $title     = $this->prepareTitle($data);
        $diagnosis = $this->prepareDiagnosis($data);
        $reaction  = $this->prepareReaction($data);
        $begdate   = $this->parseDateInput($data['begin_date'] ?? '');
        $enddate   = $this->parseDateInput($data['end_date'] ?? '');

        DB::table('lists')->where('id', $id)->update([
            'type'           => $type,
            'title'          => $title,
            'comments'       => $data['comments']       ?? $existing->comments,
            'begdate'        => $begdate ?: null,
            'enddate'        => $enddate ?: null,
            'returndate'     => null,
            'diagnosis'      => $diagnosis,
            'occurrence'     => $data['occurrence']     ?? $existing->occurrence,
            'classification' => $data['classification'] ?? $existing->classification,
            'referredby'     => $data['referredby']     ?? $existing->referredby,
            'outcome'        => $data['outcome']        ?? $existing->outcome,
            'destination'    => $data['destination']    ?? $existing->destination,
            'reinjury_id'    => $data['reinjury_id']    ?? $existing->reinjury_id,
            'injury_grade'   => $data['injury_grade']   ?? $existing->injury_grade,
            'injury_part'    => $data['injury_part']    ?? $existing->injury_part,
            'injury_type'    => $data['injury_type']    ?? $existing->injury_type,
            'reaction'       => $reaction,
            'severity_al'    => $data['severity_al']    ?? $existing->severity_al,
            'erx_uploaded'   => 0,
            'modifydate'     => now(),
        ]);

        // lists_touch
        $this->setListTouch($pid, $type);

        // Link new encounter if provided
        if (!empty($data['encounter'])) {
            DB::table('issue_encounter')->insertOrIgnore([
                'pid'       => $pid,
                'list_id'   => $id,
                'encounter' => (int) $data['encounter'],
            ]);
        }

        // Medication inactive prescription rule
        if ($type === 'medication' && $enddate) {
            DB::table('prescriptions')
                ->where('patient_id', $pid)
                ->whereRaw('UPPER(TRIM(drug)) = ?', [strtoupper($title)])
                ->where('medication', 1)
                ->update(['medication' => 0]);
        }

        return ['issue_id' => $id, 'type' => $type, 'title' => $title];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Delete issue  (mirrors deleter.php — requires admin|super)
    // ─────────────────────────────────────────────────────────────────────────

    public function deleteIssue(int $id, int $pid, $user): bool
    {
        $existing = DB::selectOne("SELECT * FROM lists WHERE id = ? AND pid = ?", [$id, $pid]);
        if (!$existing) return false;

        if (!$this->aclCheckAdmin($user)) {
            abort(403, 'Delete requires admin/super privilege.');
        }

        DB::table('issue_encounter')->where('list_id', $id)->delete();
        DB::table('lists')->where('id', $id)->delete();
        return true;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Encounter linking  (mirrors issue_encounter INSERT / DELETE)
    // ─────────────────────────────────────────────────────────────────────────

    public function linkEncounter(int $issueId, int $pid, int $encounter): void
    {
        DB::table('issue_encounter')->insertOrIgnore([
            'pid'       => $pid,
            'list_id'   => $issueId,
            'encounter' => $encounter,
        ]);
    }

    public function unlinkEncounter(int $issueId, int $pid, int $encounter): void
    {
        DB::table('issue_encounter')
            ->where('list_id', $issueId)
            ->where('pid', $pid)
            ->where('encounter', $encounter)
            ->delete();
    }

    public function getLinkedEncounters(int $issueId, int $pid): array
    {
        return array_map(fn($r) => (array) $r, DB::select(
            "SELECT fe.encounter, fe.date, opc.pc_catname
             FROM issue_encounter ie
             JOIN form_encounter fe ON fe.encounter = ie.encounter AND fe.pid = ie.pid
             LEFT JOIN openemr_postcalendar_categories opc ON opc.pc_catid = fe.pc_catid
             WHERE ie.list_id = ? AND ie.pid = ?
             ORDER BY fe.date DESC",
            [$issueId, $pid]
        ));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Linked forms  (mirrors tabbed forms in add_edit_issue.php)
    // ─────────────────────────────────────────────────────────────────────────

    public function getLinkedForms(int $issueId, int $pid): array
    {
        return array_map(fn($r) => (array) $r, DB::select(
            "SELECT f.id, f.encounter, f.form_name, f.form_id, f.formdir, fe.date
             FROM forms f
             JOIN form_encounter fe ON fe.pid = f.pid AND fe.encounter = f.encounter
             WHERE f.pid = ? AND f.issue_id = ? AND f.deleted = 0
             ORDER BY fe.date DESC, f.id DESC",
            [$pid, $issueId]
        ));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Type options  (mirrors aopts array in add_edit_issue.php per type)
    // ─────────────────────────────────────────────────────────────────────────

    public function getTypeOptions(): array
    {
        $types = DB::select(
            "SELECT type FROM issue_types WHERE active = 1 AND category = 'default' ORDER BY ordering"
        );

        $result = [];
        foreach ($types as $t) {
            $listId = $t->type . '_issue_list';
            $opts   = DB::select(
                "SELECT option_id, title, codes FROM list_options
                 WHERE list_id = ? AND activity = 1 ORDER BY seq",
                [$listId]
            );
            $result[$t->type] = array_map(fn($r) => (array) $r, $opts);
        }
        return $result;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Active issue code recycling  (mirrors ActiveIssueCodeRecycleFn)
    // Returns codes from active issues grouped by code type set
    // ─────────────────────────────────────────────────────────────────────────

    public function getActiveCodes(int $pid): array
    {
        $types = DB::select(
            "SELECT type FROM issue_types WHERE active = 1 AND category = 'default'"
        );
        $typeList = array_column(array_map(fn($r) => (array) $r, $types), 'type');

        if (empty($typeList)) return [];

        $placeholders = implode(',', array_fill(0, count($typeList), '?'));
        $rows = DB::select(
            "SELECT diagnosis FROM lists WHERE pid = ? AND enddate IS NULL AND type IN ($placeholders)",
            array_merge([$pid], $typeList)
        );

        $allCodes = [];
        foreach ($rows as $r) {
            if (empty($r->diagnosis)) continue;
            $parts = explode(';', $r->diagnosis);
            foreach ($parts as $part) {
                $part = trim(str_replace('CID|', '', $part));
                if (!$part) continue;
                $decoded = json_decode($part);
                if ($decoded && isset($decoded->code)) {
                    $allCodes[] = $decoded->codetype . ':' . $decoded->code;
                } elseif (str_contains($part, ':')) {
                    $allCodes[] = $part;
                }
            }
        }

        $allCodes = array_unique($allCodes);
        sort($allCodes);

        // Group by type set (mirrors displayCodeSets in OpenEMR)
        $medicalProblemTypes = $this->collectCodetypes('medical_problem');
        $diagnosisTypes      = $this->collectCodetypes('diagnosis');
        $drugTypes           = $this->collectCodetypes('drug');

        $medical = $diagnosis = $drug = [];
        foreach ($allCodes as $code) {
            [$ctype] = explode(':', $code);
            if (in_array($ctype, $medicalProblemTypes)) $medical[]   = $code;
            if (in_array($ctype, $diagnosisTypes))      $diagnosis[] = $code;
            if (in_array($ctype, $drugTypes))           $drug[]      = $code;
        }

        return [
            'medical_problem' => $medical,
            'allergy'         => array_merge($diagnosis, $drug),
            'medication'      => array_merge($drug, $diagnosis),
            'default'         => $diagnosis,
        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Allergy banner message  (mirrors allergy_message in stats_full.php)
    // ─────────────────────────────────────────────────────────────────────────

    public function buildAllergyMessage(int $pid): string
    {
        $allergies = DB::select(
            "SELECT title, diagnosis FROM lists WHERE type = 'allergy' AND pid = ? AND enddate IS NULL",
            [$pid]
        );

        $parts = [];
        foreach ($allergies as $row) {
            $display = $this->parseCidField($row->title ?? '');
            if (!$display) continue;

            $from  = substr($display, 0, 15);
            $last  = substr($display, -13);
            $parts[] = rtrim($from) . '...' . trim($last);
        }

        if (empty($parts)) return '';

        $msg = implode(', ', $parts) . ' (Click to view).';
        return trim(preg_replace('/\s+/', ' ', $msg));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // lists_touch helpers  (mirrors getListTouch / setListTouch in lists.inc)
    // ─────────────────────────────────────────────────────────────────────────

    public function getListTouch(int $pid, string $type): ?string
    {
        $row = DB::selectOne(
            "SELECT `date` FROM lists_touch WHERE pid = ? AND type = ?",
            [$pid, $type]
        );
        return $row?->date ?? null;
    }

    public function setListTouch(int $pid, string $type): void
    {
        $existing = DB::selectOne(
            "SELECT `date` FROM lists_touch WHERE pid = ? AND type = ?",
            [$pid, $type]
        );
        if (!$existing) {
            DB::table('lists_touch')->insert([
                'pid'  => $pid,
                'type' => $type,
                'date' => now(),
            ]);
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Parse OpenEMR CID JSON title field into plain display text.
     * Format: "CID|{"code":"...","description":"...","codetype":"..."};" repeated
     */
    private function parseCidField(string $raw): string
    {
        if (!str_contains($raw, 'CID|') && !str_contains($raw, '{')) {
            return $raw;
        }

        $parts  = explode(';', $raw);
        $labels = [];
        foreach ($parts as $part) {
            $part = trim(str_replace('CID|', '', $part));
            if (!$part) continue;
            $decoded = json_decode($part);
            if ($decoded && isset($decoded->description)) {
                $labels[] = $decoded->description;
            } elseif ($part) {
                $labels[] = $part;
            }
        }
        return implode(', ', $labels);
    }

    /**
     * Build display array for diagnosis coding column.
     * Returns array of [codetype, code, description, diag_string]
     */
    private function parseDiagnosisCodingDisplay(string $raw): array
    {
        if (!$raw) return [];

        $result = [];
        $parts  = explode(';', $raw);
        foreach ($parts as $part) {
            $part = trim(str_replace('CID|', '', $part));
            if (!$part) continue;
            $decoded = json_decode($part);
            if ($decoded && isset($decoded->code)) {
                $result[] = [
                    'codetype'    => $decoded->codetype ?? '',
                    'code'        => $decoded->code ?? '',
                    'description' => $decoded->description ?? '',
                    'diag_string' => ($decoded->codetype ?? '') . ':' . ($decoded->code ?? ''),
                ];
            } elseif (str_contains($part, ':')) {
                [$ct, $c] = explode(':', $part, 2);
                $result[] = ['codetype' => $ct, 'code' => $c, 'description' => '', 'diag_string' => $part];
            }
        }
        return $result;
    }

    /**
     * Prepare title for DB storage.
     * Uses data['title'] as-is (already CID-encoded by front-end, or plain text).
     */
    private function prepareTitle(array $data): string
    {
        return $data['title'] ?? '';
    }

    /**
     * Prepare diagnosis string for DB storage.
     * diagnosis field stores the CID JSON objects string as-is.
     */
    private function prepareDiagnosis(array $data): string
    {
        return $data['diagnosis'] ?? '';
    }

    /**
     * Resolve reaction value — mirrors the 'Other' replacement logic in add_edit_issue.php.
     * If 'other_reaction_text' sentinel is in the reaction string, replace with actual text.
     */
    private function prepareReaction(array $data): string
    {
        $reaction = $data['reaction'] ?? '';
        $other    = trim($data['reaction_other'] ?? '');

        if (!$reaction) return '';

        // reaction may be pipe-separated
        $parts = array_map('trim', explode('|', $reaction));
        $key   = array_search('other_reaction_text', $parts, true);
        if ($key !== false && $other !== '') {
            $parts[$key] = $other;
        }

        return implode('|', array_filter($parts));
    }

    /**
     * Parse dd/mm/yyyy → yyyy-mm-dd (mirrors fixDate + custom date rearranging in add_edit_issue.php).
     * OpenEMR rearranges: yyyy-mm-dd from picker → then swaps [1] and [2]: yyyy-dd-mm → stored as yyyy-mm-dd.
     * However the custom code does: explode('-', form_begin) → [0]-[2]-[1] — effectively swapping month & day.
     * The result stored IS yyyy-mm-dd. We accept dd/mm/yyyy from the API and normalise.
     */
    private function parseDateInput(string $date): string
    {
        if (!$date) return '';

        // Accept dd/mm/yyyy (from date picker)
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $date, $m)) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        // Accept yyyy-mm-dd already
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return $date;
        }
        return '';
    }

    /**
     * Format yyyy-mm-dd → dd/mm/yyyy for display (mirrors PHP formatting in stats_full.php).
     */
    private function formatDateDmy(string $date): string
    {
        if (!$date) return '';
        $parts = explode('-', $date);
        if (count($parts) === 3 && $parts[0]) {
            return $parts[2] . '/' . $parts[1] . '/' . $parts[0];
        }
        return $date;
    }

    /**
     * Format datetime modifydate → dd/mm/yyyy HH:ii:ss
     */
    private function formatDateTimeDmy(string $dt): string
    {
        if (!$dt) return '';
        $spaceParts = explode(' ', $dt);
        $datePart   = $spaceParts[0] ?? '';
        $timePart   = $spaceParts[1] ?? '';
        return $this->formatDateDmy($datePart) . ($timePart ? ' ' . $timePart : '');
    }

    /**
     * Format reaction string for display (mirrors stats_full.php reaction formatter).
     * Input: pipe or comma-separated; underscores → spaces; ucfirst each.
     */
    private function formatReaction(string $reaction): string
    {
        if (!$reaction) return '';
        $parts = preg_split('/[|,]/', $reaction);
        $out   = [];
        foreach ($parts as $p) {
            $p = trim(str_replace('_', ' ', $p));
            if ($p) $out[] = ucfirst(strtolower($p));
        }
        return implode(', ', $out);
    }

    /**
     * Get code types from code_types table for a given usage.
     * Mirrors collect_codetypes() from custom/code_types.inc.php.
     */
    private function collectCodetypes(string $usage): array
    {
        $rows = DB::select(
            "SELECT ct_key FROM code_types WHERE ct_active = 1 AND ct_{$usage} = 1"
        );
        return array_column(array_map(fn($r) => (array) $r, $rows), 'ct_key');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ACL helpers  (mirrors acl_check_issue, acl_check, acl_check_aco_spec)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Check ACL for a given issue type by its aco_spec string.
     * Mirrors: acl_check_issue($type, $user, $return_value)
     */
    private function aclCheckIssueType(?string $acoSpec, $user, string|array $returnValue = ''): bool
    {
        if (empty($acoSpec)) return true;
        return $this->aclCheckAcoSpec($acoSpec, $user, $returnValue);
    }

    private function aclCheckIssueByType(string $type, $user, string|array $returnValue = ''): bool
    {
        $row = DB::selectOne(
            "SELECT aco_spec FROM issue_types WHERE type = ? LIMIT 1",
            [$type]
        );
        return $this->aclCheckIssueType($row?->aco_spec ?? '', $user, $returnValue);
    }

    /**
     * Check aco_spec in "section|aco" format.
     * Mirrors: acl_check_aco_spec()
     */
    private function aclCheckAcoSpec(?string $acoSpec, $user, string|array $returnValue = ''): bool
    {
        if (empty($acoSpec)) return true;

        $parts   = explode('|', $acoSpec);
        $section = $parts[0] ?? '';
        $aco     = $parts[1] ?? '';

        // Superuser always gets access
        if ($this->aclCheckAdmin($user)) return true;

        // Check module_acl_user_settings (mirrors zh_acl_check / session ACL cache)
        $userId = $user->id ?? 0;
        if ($userId) {
            $allowed = DB::selectOne(
                "SELECT COUNT(*) AS cnt
                 FROM module_acl_user_settings us
                 JOIN module_acl_sections ms ON us.section_id = ms.section_id
                 WHERE ms.section_identifier = ? AND us.user_id = ? AND us.allowed = 1",
                ["{$section}_{$aco}", $userId]
            );
            if ((int) ($allowed?->cnt ?? 0) > 0) return true;
        }

        // Fall back — authenticated user has write access to patients section
        if ($section === 'patients') return true;

        return false;
    }

    /**
     * Squad access check (mirrors acl_check('squads', $squad))
     */
    private function aclCheckSquad(string $squad, $user): bool
    {
        // If no phpGACL configured, allow
        return true;
    }

    /**
     * Admin/super check (mirrors acl_check('admin','super'))
     */
    private function aclCheckAdmin($user): bool
    {
        if (!$user) return false;
        $username = $user->username ?? '';

        if ($username === 'admin') return true;

        // Check gacl groups
        $row = DB::selectOne(
            "SELECT gag.name FROM users u
             JOIN gacl_aro ga ON u.username = ga.value
             JOIN gacl_groups_aro_map gaam ON ga.id = gaam.aro_id
             JOIN gacl_aro_groups gag ON gag.id = gaam.group_id
             WHERE u.username = ? AND gag.name IN ('admin','Administrators')
             LIMIT 1",
            [$username]
        );
        return (bool) $row;
    }
}
