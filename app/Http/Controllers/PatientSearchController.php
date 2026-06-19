<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PatientSearchController extends Controller
{
    // ─── Allowed DataTables filter keys ──────────────────────────────────────
    private const SAFE_COLUMNS = [
        'name', 'DOB', 'sex', 'ss', 'pubpid', 'pid',
        'phone_cell', 'registered_at', 'refferal_sec',
        'mothersname', 'pat_hospital_ref', 'last_encounter',
        'additional_id_type', 'sjmc_id',
    ];

    // ─── GET /api/patients/search ─────────────────────────────────────────────
    // Mirrors: dynamic_finder_ajax_quick_search.php
    // Accepts DataTables server-side params + custom filter params

    public function search(Request $request)
    {
        $user     = $request->user();
        $userId   = $user->id;
        $username = $user->username;

        // ── Resolve pharmacy prefix (mirrors getCurrentLoggedInUserPrifix) ──
        $pharmacyId = $this->resolvePharmacyId($username);
        $dynamicId  = $pharmacyId . '_id';

        // ── DataTables paging ─────────────────────────────────────────────
        $iDisplayStart  = max(0, (int) $request->query('iDisplayStart', 0));
        $iDisplayLength = (int) $request->query('iDisplayLength', 10);
        $sEcho          = (int) $request->query('sEcho', 1);

        // ── Column list sent by DataTables ─────────────────────────────────
        $rawColumns = $request->query('sColumns', 'name,DOB,sex,ss,phone_cell,pid');
        $aColumns   = array_filter(array_map('trim', explode(',', $rawColumns)));

        // Replace sjmc_id placeholder with actual dynamic column
        $aColumns = array_map(fn($c) => $c === 'sjmc_id' ? $dynamicId : $c, $aColumns);

        // ── Search inputs ─────────────────────────────────────────────────
        $globalSearch = trim((string) $request->query('sSearch', ''));
        $isFromFinder = (bool) $request->query('from_finder', false);

        // Return empty result when no search provided (finder mode)
        if ($isFromFinder && $globalSearch === '') {
            $hasColumnSearch = false;
            for ($i = 0; $i < count($aColumns); $i++) {
                if ((string) $request->query("sSearch_$i", '') !== '') {
                    $hasColumnSearch = true;
                    break;
                }
            }
            if (!$hasColumnSearch) {
                return response()->json([
                    'sEcho'                => $sEcho,
                    'iTotalRecords'        => 0,
                    'iTotalDisplayRecords' => 0,
                    'aaData'               => [],
                ]);
            }
        }

        // ── Save search history ───────────────────────────────────────────
        if ($isFromFinder && $globalSearch !== '') {
            $this->saveSearchHistory($userId, $username, $globalSearch);
        }

        // ── Build WHERE clause ────────────────────────────────────────────
        $conditions = [];
        $bindings   = [];

        // Global search
        if ($globalSearch !== '') {
            $this->applyGlobalSearch($globalSearch, $aColumns, $isFromFinder, $conditions, $bindings);
        }

        // Per-column search
        for ($i = 0; $i < count($aColumns); $i++) {
            $colSearch = trim((string) $request->query("sSearch_$i", ''));
            $searchable = $request->query("bSearchable_$i", 'true');
            if ($colSearch === '' || $searchable !== 'true') continue;

            $this->applyColumnSearch($aColumns[$i], $colSearch, $isFromFinder, $dynamicId, $conditions, $bindings);
        }

        // Always exclude deleted patients
        $conditions[] = '(patient_data.is_deleted = 0 OR patient_data.is_deleted IS NULL)';

        $whereSql = !empty($conditions) ? 'WHERE ' . implode(' AND ', $conditions) : '';

        // ── ORDER BY ──────────────────────────────────────────────────────
        $orderSql = $this->buildOrderBy($request, $aColumns);

        // ── COUNTS ────────────────────────────────────────────────────────
        $iTotal         = DB::selectOne('SELECT COUNT(*) AS cnt FROM patient_data')->cnt;
        $iFilteredTotal = DB::selectOne("SELECT COUNT(*) AS cnt FROM patient_data $whereSql", $bindings)->cnt;

        // ── SELECT columns ────────────────────────────────────────────────
        $selectCols = $this->buildSelectColumns($aColumns, $dynamicId);
        $selSql     = implode(', ', array_map(fn($c) => "`$c`", $selectCols));

        // ── QUERY ─────────────────────────────────────────────────────────
        $limitSql = "LIMIT $iDisplayStart, $iDisplayLength";
        $rows     = DB::select("SELECT $selSql FROM patient_data $whereSql $orderSql $limitSql", $bindings);

        // ── Preload layout field meta & pharmacy names ─────────────────────
        $fieldsInfo        = $this->loadFieldsInfo($aColumns);
        $pharmacyShortNames = $this->loadPharmacyShortNames();

        // ── Format rows ───────────────────────────────────────────────────
        $aaData = [];
        foreach ($rows as $row) {
            $row    = (array) $row;
            $arow   = ['DT_RowId' => 'pid_' . $row['pid'] . '_' . ($row['is_locked'] ?? 0)];
            foreach ($aColumns as $col) {
                $arow[] = $this->formatCell($col, $row, $fieldsInfo, $pharmacyShortNames, $dynamicId);
            }
            $aaData[] = $arow;
        }

        return response()->json([
            'sEcho'                => $sEcho,
            'iTotalRecords'        => (int) $iTotal,
            'iTotalDisplayRecords' => (int) $iFilteredTotal,
            'aaData'               => $aaData,
        ]);
    }

    // ─── GET /api/patients/search/columns ────────────────────────────────────
    // Mirrors: the list_options query in quick_search.php
    // Returns column config so the frontend can build the DataTables header

    public function columns(Request $request)
    {
        $username   = $request->user()->username;
        $pharmacyId = $this->resolvePharmacyId($username);
        $prefix     = DB::selectOne("SELECT short_name FROM pharmacy_list WHERE pharmacy_id = ?", [$pharmacyId]);
        $shortName  = $prefix?->short_name ?? '';
        $prefixLabel = $shortName . ' Number';

        $rows = DB::select(
            "SELECT option_id, title FROM list_options
             WHERE list_id = 'ptlistcols_quick' AND activity = 1
             ORDER BY seq, title"
        );

        $genderOptions = DB::select(
            "SELECT option_id, title FROM list_options WHERE list_id = 'sex' AND activity = 1 ORDER BY seq"
        );

        $columns = [];
        foreach ($rows as $row) {
            if ($row->option_id === 'who_notes') continue;

            $title = $row->title === 'SJMC Number' ? $prefixLabel : $row->title;

            $columns[] = [
                'option_id' => $row->option_id,
                'title'     => $title,
                'visible'   => $row->option_id !== 'sjmc_id',
            ];

            // Inject Gender after DOB
            if ($row->option_id === 'DOB') {
                $columns[] = ['option_id' => 'sex', 'title' => 'Gender', 'visible' => true];
            }
            // Inject Last Encounter after pat_hospital_ref
            if ($row->option_id === 'pat_hospital_ref') {
                $columns[] = ['option_id' => 'last_encounter', 'title' => 'Last Encounter', 'visible' => true];
            }
        }

        // Always append pid as action column
        $columns[] = ['option_id' => 'pid', 'title' => '', 'visible' => true];

        return response()->json([
            'columns'        => $columns,
            'gender_options' => array_map(fn($g) => (array) $g, $genderOptions),
        ]);
    }

    // ─── GET /api/patients/search/history ────────────────────────────────────
    // Mirrors: patient_search_history query in quick_search.php

    public function history(Request $request)
    {
        $userId = $request->user()->id;

        // Check table exists
        $tableExists = DB::selectOne("SHOW TABLES LIKE 'patient_search_history'");
        if (!$tableExists) {
            return response()->json([]);
        }

        $rows = DB::select(
            "SELECT search_history FROM patient_search_history
             WHERE user_id = ? ORDER BY created_at DESC LIMIT 10",
            [$userId]
        );

        // Deduplicate preserving order
        $seen  = [];
        $items = [];
        foreach ($rows as $row) {
            if (!in_array($row->search_history, $seen, true)) {
                $seen[]  = $row->search_history;
                $items[] = $row->search_history;
            }
        }

        return response()->json($items);
    }

    // ─── GET /api/patients/{pid}/tkid ─────────────────────────────────────────
    // Mirrors: tkid_mapping.php

    public function tkid(Request $request, int $pid)
    {
        $encounterId = (int) $request->query('enc_id', 0);

        $isApptChange = 0; // session-based in OpenEMR; default 0 in API context

        $row = DB::selectOne(
            "SELECT t.id
             FROM patient_tracker t
             INNER JOIN openemr_postcalendar_events e ON t.eid = e.pc_eid
             WHERE e.pc_pid = ? AND t.encounter = ?
             ORDER BY t.date DESC
             LIMIT 1",
            [$pid, $encounterId]
        );

        return response()->json([
            'is_appt_change' => $isApptChange,
            'tracker_id'     => $row ? (int) $row->id : 0,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    private function resolvePharmacyId(string $username): string
    {
        $row = DB::selectOne(
            "SELECT pharmacy_location FROM gacl_group_pharmacy_location_access WHERE username = ? LIMIT 1",
            [$username]
        );
        return $row?->pharmacy_location ?? 'sjmc';
    }

    private function saveSearchHistory(int $userId, string $username, string $term): void
    {
        $tableExists = DB::selectOne("SHOW TABLES LIKE 'patient_search_history'");
        if (!$tableExists) return;

        $count = DB::selectOne(
            "SELECT COUNT(*) AS cnt FROM patient_search_history WHERE user_id = ?",
            [$userId]
        );
        if ((int) $count->cnt >= 10) {
            DB::statement(
                "DELETE FROM patient_search_history WHERE user_id = ? ORDER BY created_at ASC LIMIT 1",
                [$userId]
            );
        }

        DB::statement(
            "INSERT INTO patient_search_history (search_history, user_id, username, created_at) VALUES (?, ?, ?, ?)",
            [$term, $userId, $username, now()->format('Y-m-d H:i:s.u')]
        );
    }

    private function likeTerm(string $term): string
    {
        return '%' . $term . '%';
    }

    private function applyGlobalSearch(
        string $search,
        array $aColumns,
        bool $isFromFinder,
        array &$conditions,
        array &$bindings
    ): void {
        $parts    = [];
        $dobSearch = $this->convertDobInput($search);

        foreach ($aColumns as $col) {
            if ($isFromFinder && !in_array($col, ['name', 'pid', 'pubpid'], true)) {
                continue;
            }

            if ($col === 'name') {
                $like = $this->likeTerm($search);
                $parts[] = "(lname LIKE ? OR fname LIKE ? OR mname LIKE ?
                             OR CONCAT(lname,' ',fname) LIKE ? OR CONCAT(fname,' ',lname) LIKE ?)";
                array_push($bindings, $like, $like, $like, "$search%", "$search%");
            } elseif ($col === 'DOB') {
                $parts[]    = "(DOB LIKE ?)";
                $bindings[] = $this->likeTerm($dobSearch);
            } elseif ($col === 'registered_at') {
                continue;
            } else {
                $parts[]    = "(`$col` LIKE ?)";
                $bindings[] = $this->likeTerm($search);
            }
        }

        // Also search patient_ids
        if ($isFromFinder) {
            $parts[]    = "patient_data.pid IN (SELECT id FROM patient_ids WHERE id_num LIKE ?)";
            $bindings[] = $this->likeTerm($search);
        }

        if (!empty($parts)) {
            $conditions[] = '(' . implode(' OR ', $parts) . ')';
        }
    }

    private function applyColumnSearch(
        string $col,
        string $search,
        bool $isFromFinder,
        string $dynamicId,
        array &$conditions,
        array &$bindings
    ): void {
        // last_encounter is computed — skip DB filter
        if ($col === 'last_encounter') return;

        // gender "all" = no filter
        if ($col === 'sex' && $search === 'all') return;

        if ($col === 'name') {
            $like        = $this->likeTerm($search);
            $cond        = "(lname LIKE ? OR fname LIKE ? OR mname LIKE ?";
            $colBindings = [$like, $like, $like];

            if (str_contains($search, ' ')) {
                $cond .= " OR CONCAT(lname,' ',fname) LIKE ? OR CONCAT(fname,' ',lname) LIKE ?";
                $colBindings[] = "$search%";
                $colBindings[] = "$search%";
            }
            // SOUNDEX when % present
            if (str_contains($search, '%')) {
                $clean = str_replace('%', '', $search);
                $cond .= " OR SOUNDEX(lname) = SOUNDEX(?) OR SOUNDEX(fname) = SOUNDEX(?)";
                $colBindings[] = $clean;
                $colBindings[] = $clean;
            }
            $cond         .= ')';
            $conditions[]  = $cond;
            array_push($bindings, ...$colBindings);

        } elseif ($col === 'DOB') {
            $converted    = $this->convertDobInput($search);
            $conditions[] = "(DOB LIKE ?)";
            $bindings[]   = $this->likeTerm($converted);

        } elseif ($col === 'sex') {
            $conditions[] = "`sex` = ?";
            $bindings[]   = $search;

        } elseif ($col === 'registered_at') {
            $conditions[] = "`registered_at` = ?";
            $bindings[]   = $search;

        } elseif ($col === 'additional_id_type') {
            $conditions[] = "patient_data.pid IN (SELECT id FROM patient_ids WHERE id_num LIKE ?)";
            $bindings[]   = $this->likeTerm($search);

        } elseif ($col === 'mothersname') {
            $like         = $this->likeTerm($search);
            $conditions[] = "(molname LIKE ? OR mofname LIKE ? OR momname LIKE ?)";
            array_push($bindings, $like, $like, $like);

        } elseif (in_array($col, ['pid', 'pubpid'], true) && $isFromFinder) {
            $conditions[] = "(`$col` LIKE ? OR patient_data.pid IN (SELECT id FROM patient_ids WHERE id_num LIKE ?))";
            $like         = $this->likeTerm($search);
            array_push($bindings, $like, $like);

        } else {
            $conditions[] = "(`$col` LIKE ?)";
            $bindings[]   = $this->likeTerm($search);
        }
    }

    private function buildOrderBy(Request $request, array $aColumns): string
    {
        $parts = [];
        $numSortCols = (int) $request->query('iSortingCols', 0);

        for ($i = 0; $i < $numSortCols; $i++) {
            $sortCol = (int) $request->query("iSortCol_$i", 0);
            $sortDir = strtoupper($request->query("sSortDir_$i", 'ASC')) === 'DESC' ? 'DESC' : 'ASC';
            $sortable = $request->query("bSortable_$sortCol", 'true');

            if ($sortable !== 'true' || !isset($aColumns[$sortCol])) continue;

            $col = $aColumns[$sortCol];
            if ($col === 'name') {
                $parts[] = "lname $sortDir, fname $sortDir, mname $sortDir";
            } elseif ($col === 'mothersname') {
                $parts[] = "molname $sortDir, mofname $sortDir";
            } elseif ($col === 'refferal_sec') {
                $parts[] = "date $sortDir";
            } elseif ($col === 'pubpid') {
                $parts[] = "pid $sortDir";
            } elseif ($col === 'last_encounter') {
                // computed — skip
            } else {
                $parts[] = "`$col` $sortDir";
            }
        }

        return !empty($parts) ? 'ORDER BY ' . implode(', ', $parts) : '';
    }

    private function buildSelectColumns(array $aColumns, string $dynamicId): array
    {
        $cols = ['pid', 'enablePS', 'phone_code', 'pat_rec_verfied',
                 'pat_rec_archived', 'deceased_date', 'deceased_tiem', 'is_locked'];

        foreach ($aColumns as $col) {
            if ($col === 'pid') continue;
            if ($col === 'name') {
                array_push($cols, 'lname', 'fname', 'mname');
            } elseif ($col === 'mothersname') {
                array_push($cols, 'molname', 'mofname', 'momname');
            } elseif ($col === 'refferal_sec') {
                $cols[] = 'date';
            } elseif (in_array($col, ['last_encounter', 'additional_id_type'], true)) {
                // fetched separately
            } elseif ($col === $dynamicId) {
                $cols[] = $col;
            } else {
                $cols[] = $col;
            }
        }

        return array_values(array_unique($cols));
    }

    private function loadFieldsInfo(array $aColumns): array
    {
        $skip = ['pid', 'name', 'mothersname', 'refferal_sec'];
        $ids  = array_values(array_unique(array_filter($aColumns, fn($c) => !in_array($c, $skip, true))));
        if (empty($ids)) return [];

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::select(
            "SELECT data_type, field_id, list_id FROM layout_options WHERE form_id = 'DEM' AND field_id IN ($placeholders)",
            $ids
        );
        $map = [];
        foreach ($rows as $r) {
            $map[$r->field_id] = (array) $r;
        }
        return $map;
    }

    private function loadPharmacyShortNames(): array
    {
        $rows = DB::select("SELECT pharmacy_id, short_name FROM pharmacy_list");
        $map  = [];
        foreach ($rows as $r) {
            $map[$r->pharmacy_id] = $r->short_name;
        }
        return $map;
    }

    private function formatCell(
        string $col,
        array $row,
        array $fieldsInfo,
        array $pharmacyShortNames,
        string $dynamicId
    ): mixed {
        return match (true) {

            $col === 'name' => $this->formatName($row),

            $col === 'mothersname' => $this->formatMotherName($row),

            $col === 'refferal_sec' => $row['date']
                ? date('d/m/Y', strtotime($row['date']))
                : '',

            $col === 'phone_cell' => ($row['is_locked'] ?? 0) == 1
                ? 'HIDDEN'
                : $this->formatPhone($row['phone_code'] ?? '', $row['phone_cell'] ?? ''),

            $col === 'registered_at' => $pharmacyShortNames[$row['registered_at'] ?? ''] ?? ($row['registered_at'] ?? ''),

            $col === 'ss' => ($row['ss'] ?? '') === ''
                ? "<span style='color:red;'>National ID Not Filled</span>"
                : ($row['ss'] ?? ''),

            $col === 'DOB' => $this->formatDob($row['DOB'] ?? ''),

            $col === 'sex' => $this->getListItemTitle('sex', $row['sex'] ?? ''),

            $col === 'last_encounter' => $this->fetchLastEncounter((int) $row['pid']),

            $col === 'additional_id_type' => $this->fetchAdditionalIds((int) $row['pid']),

            $col === 'pid' => (int) $row['pid'],

            default => isset($fieldsInfo[$col])
                ? ($row[$col] ?? '')
                : ($row[$col] ?? ''),
        };
    }

    private function formatName(array $row): string
    {
        $name = trim(($row['lname'] ?? ''));
        if ($name && ($row['fname'] ?? '')) $name .= ',';
        if ($row['fname'] ?? '') $name .= ' ' . $row['fname'];
        if ($row['mname'] ?? '') $name .= ' ' . $row['mname'];

        $html = "<span>$name</span>";

        if (($row['pat_rec_verfied'] ?? '') === 'Yes')   $html .= "<span title='Verified'>✔️</span>";
        if (($row['pat_rec_archived'] ?? '') === 'Yes')  $html .= "<span title='Archived'>❌</span>";
        if (($row['deceased_date'] ?? '') || ($row['deceased_tiem'] ?? '')) {
            $html .= "<br><span style='color:red;'>Patient Deceased";
            if ($row['deceased_date'] ?? '') {
                $html .= ' On ' . date('d/m/Y', strtotime($row['deceased_date']));
            }
            $html .= '</span></br>';
        }
        if (($row['is_locked'] ?? 0) == 1) $html .= ' 🔒';

        return $html;
    }

    private function formatMotherName(array $row): string
    {
        $name = trim($row['molname'] ?? '');
        if ($name && ($row['mofname'] ?? '')) $name .= ',';
        if ($row['mofname'] ?? '') $name .= ' ' . $row['mofname'];
        if ($row['momname'] ?? '') $name .= ' ' . $row['momname'];
        return $name;
    }

    private function formatPhone(string $code, string $number): string
    {
        $phone = $code ? "($code) " : '';
        if ($number && strlen($number) > 3) {
            $number = substr($number, 0, 3) . '-' . substr($number, 3);
        }
        return $phone . $number;
    }

    private function formatDob(string $dob): string
    {
        if (!$dob || $dob === '0000-00-00') return '';
        $display = date('d/m/Y', strtotime($dob));
        $age     = (new \DateTime($dob))->diff(new \DateTime())->y;
        return "$display ($age yrs)";
    }

    private function fetchLastEncounter(int $pid): string
    {
        $row = DB::selectOne(
            "SELECT date FROM form_encounter WHERE pid = ? ORDER BY date DESC LIMIT 1",
            [$pid]
        );
        return $row ? date('d/m/Y', strtotime($row->date)) : '';
    }

    private function fetchAdditionalIds(int $pid): string
    {
        $row = DB::selectOne("SELECT id_num FROM patient_ids WHERE id = ?", [$pid]);
        if (!$row || !$row->id_num) return '';
        return str_replace(['[', ']', '"'], '', $row->id_num);
    }

    private function getListItemTitle(string $listId, string $optionId): string
    {
        if ($optionId === '') return '';
        $row = DB::selectOne(
            "SELECT title FROM list_options WHERE list_id = ? AND option_id = ? AND activity = 1 LIMIT 1",
            [$listId, $optionId]
        );
        return $row?->title ?? $optionId;
    }

    private function convertDobInput(string $input): string
    {
        // Accepts DD/MM/YYYY or DD-MM-YYYY, converts to YYYY-MM-DD for DB
        $input   = str_replace('-', '/', $input);
        $parts   = explode('/', $input);
        $reversed = array_reverse($parts);
        return implode('-', $reversed);
    }
}
