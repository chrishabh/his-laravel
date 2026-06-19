<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PatientDocumentController extends Controller
{
    // Allowed MIME types (mirrors OpenEMR isWhiteFile() / secure_upload list)
    private const ALLOWED_MIMES = [
        'image/jpeg', 'image/png', 'image/gif', 'image/tiff', 'image/bmp', 'image/webp',
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'text/plain', 'text/csv',
        'application/zip', 'application/x-zip-compressed',
        'application/dicom', 'application/dicom+zip',
        'video/mp4', 'video/mpeg',
        'audio/mpeg', 'audio/wav',
    ];

    // ─── GET /api/patients/{pid}/documents ───────────────────────────────────────
    // Mirrors: controller.php?document&list&patient_id=...
    // Returns category tree with documents for the patient

    public function index(int $pid)
    {
        $categories = $this->getCategoryTree();
        $docs = $this->getPatientDocuments($pid);

        // Group documents by category_id
        $docsByCategory = [];
        foreach ($docs as $doc) {
            $docsByCategory[$doc['category_id']][] = $doc;
        }

        return response()->json([
            'categories'      => $categories,
            'documents'       => $docsByCategory,
            'flat_documents'  => $docs,
        ]);
    }

    // ─── POST /api/patients/{pid}/documents ──────────────────────────────────────
    // Mirrors: controller.php?document&upload&patient_id=...&parent_id=...
    // upload_action_process: accepts multiple files, validates, stores, creates DB records

    public function upload(int $pid, Request $request)
    {
        $request->validate([
            'category_id'  => 'required|integer|min:1',
            'files'        => 'required|array|min:1',
            'files.*'      => 'required|file|max:102400', // 100 MB max per file
        ]);

        $categoryId = (int) $request->input('category_id');

        // Validate category exists
        $category = DB::selectOne('SELECT id, name FROM categories WHERE id = ?', [$categoryId]);
        if (!$category) {
            return response()->json(['message' => 'Invalid category.'], 422);
        }

        $userId   = $request->user()->id;
        $results  = [];
        $errors   = [];

        foreach ($request->file('files') as $file) {
            if (!$file->isValid()) {
                $errors[] = ['file' => $file->getClientOriginalName(), 'error' => 'Upload error: ' . $file->getError()];
                continue;
            }

            if ($file->getSize() === 0) {
                $errors[] = ['file' => $file->getClientOriginalName(), 'error' => 'Empty files are not permitted.'];
                continue;
            }

            $mimetype = $file->getMimeType();
            if (!in_array($mimetype, self::ALLOWED_MIMES, true)) {
                $errors[] = ['file' => $file->getClientOriginalName(), 'error' => 'MIME type not permitted: ' . $mimetype];
                continue;
            }

            $originalName = $file->getClientOriginalName();
            $safeName     = $this->sanitizeFilename($originalName);

            if (empty(pathinfo($safeName, PATHINFO_EXTENSION))) {
                $errors[] = ['file' => $originalName, 'error' => "File has no extension."];
                continue;
            }

            // Build storage path: documents/{pid}/{filename}
            $storagePath = "documents/{$pid}";
            $safeName    = $this->uniqueFilename($storagePath, $safeName);
            $fullPath    = $storagePath . '/' . $safeName;

            Storage::disk('local')->put($fullPath, $file->get());
            $hash = sha1($file->get());

            $docId = $this->nextDocumentId();
            DB::table('documents')->insert([
                'id'             => $docId,
                'type'           => 'file_url',
                'size'           => $file->getSize(),
                'date'           => now(),
                'url'            => 'file://' . storage_path('app/' . $fullPath),
                'display_name'   => $safeName,
                'mimetype'       => $mimetype,
                'foreign_id'     => $pid,
                'owner'          => $userId,
                'docdate'        => now()->toDateString(),
                'hash'           => $hash,
                'list_id'        => 0,
                'encounter_id'   => 0,
                'storagemethod'  => 0,
                'path_depth'     => 1,
                'imported'       => 0,
                'encounter_check'=> 0,
            ]);

            DB::table('categories_to_documents')->insertOrIgnore([
                'category_id' => $categoryId,
                'document_id' => $docId,
            ]);

            $this->logActivity('upload', $docId, $pid, $request->user()->id, $request->ip());

            $results[] = [
                'document_id'  => $docId,
                'filename'     => $safeName,
                'mimetype'     => $mimetype,
                'size'         => $file->getSize(),
                'category_id'  => $categoryId,
                'category_name'=> $category->name,
            ];
        }

        $response = ['uploaded' => $results];
        if (!empty($errors)) {
            $response['errors'] = $errors;
        }

        $status = empty($results) ? 422 : (empty($errors) ? 201 : 207);
        return response()->json($response, $status);
    }

    // ─── GET /api/patients/{pid}/documents/{docId} ───────────────────────────────
    // Mirrors: controller.php?document&view&patient_id=...&doc_id=...
    // Returns full document metadata + notes + linked issues + encounters + categories

    public function show(int $pid, int $docId, Request $request)
    {
        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found or has been deleted.'], 404);
        }

        $notes = DB::select(
            'SELECT id, note, owner, date FROM notes WHERE foreign_id = ? ORDER BY date DESC',
            [$docId]
        );

        // Issues list (mirrors view_action $ires)
        $issues = DB::select(
            "SELECT l.id, l.type, l.title, l.begdate
             FROM lists l
             WHERE l.pid = ?
             ORDER BY l.type, l.begdate",
            [$pid]
        );

        // Encounters list (mirrors view_action result_docs)
        $encounters = DB::select(
            "SELECT fe.encounter, fe.date, opc.pc_catname
             FROM form_encounter fe
             LEFT JOIN openemr_postcalendar_categories opc ON fe.pc_catid = opc.pc_catid
             WHERE fe.pid = ?
             ORDER BY fe.date DESC",
            [$pid]
        );

        // Current category
        $categoryRow = DB::selectOne(
            'SELECT c.id, c.name FROM categories c
             JOIN categories_to_documents ctd ON c.id = ctd.category_id
             WHERE ctd.document_id = ?',
            [$docId]
        );

        // Image procedure mapping (mirrors get_mapped_procedure)
        $procedureMap = $this->getMappedProcedure($docId);

        // Image procedure orders for this patient
        $imgOrders = DB::select(
            "SELECT po.procedure_order_id, poc.procedure_code, poc.procedure_name
             FROM procedure_order po
             INNER JOIN procedure_order_code poc ON poc.procedure_order_id = po.procedure_order_id
             WHERE po.patient_id = ? AND poc.procedure_order_title = 'imaging'",
            [$pid]
        );

        return response()->json([
            'document'       => $doc,
            'notes'          => array_map(fn($r) => (array) $r, $notes),
            'issues'         => array_map(fn($r) => (array) $r, $issues),
            'encounters'     => array_map(fn($r) => (array) $r, $encounters),
            'category'       => $categoryRow ? (array) $categoryRow : null,
            'procedure_map'  => $procedureMap,
            'image_orders'   => array_map(fn($r) => (array) $r, $imgOrders),
        ]);
    }

    // ─── GET /api/patients/{pid}/documents/{docId}/download ──────────────────────
    // Mirrors: controller.php?document&retrieve&document_id=...
    // Serves the file as a download or inline response

    public function retrieve(int $pid, int $docId, Request $request)
    {
        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found or has been deleted.'], 404);
        }

        $asFile = filter_var($request->query('as_file', 'true'), FILTER_VALIDATE_BOOLEAN);

        // Resolve local filesystem path from stored url
        $url = $doc['url'] ?? '';
        $url = preg_replace('|^(.*)://|', '', $url);

        if (!file_exists($url)) {
            return response()->json(['message' => 'File not found on filesystem: ' . $url], 404);
        }

        $this->logActivity($asFile ? 'download' : 'view', $docId, $pid, $request->user()->id, $request->ip());

        $disposition = $asFile ? 'attachment' : 'inline';
        $filename    = $doc['display_name'] ?: basename($url);

        return response()->file($url, [
            'Content-Type'        => $doc['mimetype'] ?: 'application/octet-stream',
            'Content-Disposition' => $disposition . '; filename="' . $filename . '"',
            'Content-Description' => 'File Transfer',
            'Expires'             => '0',
            'Cache-Control'       => 'must-revalidate, post-check=0, pre-check=0',
            'Pragma'              => 'public',
        ]);
    }

    // ─── POST /api/patients/{pid}/documents/{docId}/note ─────────────────────────
    // Mirrors: note_action_process — add a note to a document

    public function addNote(int $pid, int $docId, Request $request)
    {
        $request->validate(['note' => 'required|string|max:255']);

        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $noteId = DB::table('notes')->insertGetId([
            'foreign_id' => $docId,
            'note'       => $request->input('note'),
            'owner'      => $request->user()->id,
            'date'       => now(),
        ]);

        return response()->json(['note_id' => $noteId, 'success' => true], 201);
    }

    // ─── PUT /api/patients/{pid}/documents/{docId} ───────────────────────────────
    // Mirrors: update_action_process — update docdate, issue link, rename
    // Business rules: date must be YYYY-MM-DD; issue_id must be numeric; renames file on disk

    public function update(int $pid, int $docId, Request $request)
    {
        $request->validate([
            'docdate'  => 'nullable|date_format:Y-m-d',
            'issue_id' => 'nullable|integer|min:0',
            'docname'  => 'nullable|string|max:255',
        ]);

        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $messages = [];
        $updateData = [];

        // Date update
        $docdate = $request->input('docdate');
        $updateData['docdate'] = $docdate ?: null;

        // Issue link
        $issueId = (int) $request->input('issue_id', 0);
        $updateData['list_id'] = $issueId;

        // Rename document file on disk (mirrors update_action_process rename logic)
        $docname = trim($request->input('docname', ''));
        if ($docname && $docname !== ($doc['display_name'] ?? '')) {
            $safeName = $this->sanitizeFilename($docname);
            $oldUrl   = preg_replace('|^(.*)://|', '', $doc['url'] ?? '');

            if (file_exists($oldUrl)) {
                $dir     = dirname($oldUrl);
                $newUrl  = $this->uniqueFilename($dir, $safeName, true);
                $newPath = $dir . DIRECTORY_SEPARATOR . $newUrl;

                if (rename($oldUrl, $newPath)) {
                    $updateData['url']          = 'file://' . $newPath;
                    $updateData['display_name'] = $newUrl;
                    $messages[] = "Renamed: {$oldUrl} -> {$newPath}";
                } else {
                    return response()->json(['message' => 'File could not be renamed (permissions issue).'], 500);
                }
            }
        }

        DB::table('documents')->where('id', $docId)->update($updateData);

        $this->logActivity('update', $docId, $pid, $request->user()->id, $request->ip());

        return response()->json(['success' => true, 'messages' => $messages]);
    }

    // ─── PUT /api/patients/{pid}/documents/{docId}/move ──────────────────────────
    // Mirrors: move_action_process — change category and/or patient

    public function move(int $pid, int $docId, Request $request)
    {
        $request->validate([
            'new_category_id' => 'nullable|integer|min:1',
            'new_patient_id'  => 'nullable|integer|min:1',
        ]);

        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $messages = [];

        // Move to new category
        $newCategoryId = (int) $request->input('new_category_id', 0);
        if ($newCategoryId > 0) {
            $catExists = DB::selectOne('SELECT id, name FROM categories WHERE id = ?', [$newCategoryId]);
            if (!$catExists) {
                return response()->json(['message' => 'Category not found.'], 422);
            }
            DB::table('categories_to_documents')
                ->where('document_id', $docId)
                ->update(['category_id' => $newCategoryId]);
            $messages[] = "Document moved to category: {$catExists->name}";
        }

        // Move to new patient (change_patient logic from Document.class.php)
        $newPatientId = (int) $request->input('new_patient_id', 0);
        if ($newPatientId > 0) {
            $patExists = DB::selectOne('SELECT pid FROM patient_data WHERE pid = ?', [$newPatientId]);
            if (!$patExists) {
                return response()->json(['message' => "Patient ID {$newPatientId} does not exist."], 422);
            }

            // Move file on disk to new patient folder (mirrors change_patient)
            $oldUrl  = preg_replace('|^(.*)://|', '', $doc['url'] ?? '');
            $newDir  = storage_path("app/documents/{$newPatientId}");
            if (!is_dir($newDir)) {
                mkdir($newDir, 0700, true);
            }
            $fname   = basename($oldUrl);
            $newPath = $newDir . '/' . $fname;
            if (file_exists($newPath)) {
                $newPath = $this->uniqueFilename($newDir, $fname, true);
                $newPath = $newDir . '/' . $newPath;
            }
            if (file_exists($oldUrl)) {
                rename($oldUrl, $newPath);
            }

            DB::table('documents')->where('id', $docId)->update([
                'foreign_id' => $newPatientId,
                'url'        => 'file://' . $newPath,
            ]);
            $messages[] = "Document moved to patient ID: {$newPatientId}";
        }

        $this->logActivity('move', $docId, $pid, $request->user()->id, $request->ip());

        return response()->json(['success' => true, 'messages' => $messages]);
    }

    // ─── POST /api/patients/{pid}/documents/{docId}/tag-encounter ────────────────
    // Mirrors: tag_action_process — tag document to an existing or new encounter

    public function tagEncounter(int $pid, int $docId, Request $request)
    {
        $request->validate([
            'encounter_id'       => 'nullable|integer|min:0',
            'create_encounter'   => 'boolean',
            'visit_category_id'  => 'nullable|integer|min:1',
        ]);

        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $userId      = $request->user()->id;
        $encounterId = (int) $request->input('encounter_id', 0);
        $createNew   = $request->boolean('create_encounter');

        if ($createNew) {
            // Create new encounter (mirrors tag_action_process encounter creation)
            $facilityRow = DB::selectOne(
                'SELECT username, facility, facility_id FROM users WHERE id = ?', [$userId]
            );
            $username   = $facilityRow?->username ?? '';
            $facilityId = (int) ($facilityRow?->facility_id ?? 0);

            // Get primary business entity billing facility
            $billingFacility = DB::selectOne(
                "SELECT id FROM facility WHERE primary_business_entity = 1 LIMIT 1"
            );
            $billingFacilityId = $billingFacility ? (int) $billingFacility->id : $facilityId;

            $visitCategoryId = (int) $request->input('visit_category_id', 0);
            $filename        = $doc['display_name'] ?? basename($doc['url'] ?? 'document');

            $encounterId = DB::table('form_encounter')->insertGetId([
                'date'             => now(),
                'reason'           => $filename,
                'facility'         => $facilityRow?->facility ?? '',
                'sensitivity'      => 'normal',
                'pc_catid'         => $visitCategoryId,
                'facility_id'      => $facilityId,
                'billing_facility' => $billingFacilityId,
                'provider_id'      => $userId,
                'pid'              => $pid,
                'encounter'        => $this->generateEncounterSeq(),
            ]);

            // Add to forms table
            DB::table('forms')->insert([
                'date'        => now(),
                'encounter'   => $encounterId,
                'form_name'   => 'New Patient Encounter',
                'form_id'     => $encounterId,
                'formdir'     => 'newpatient',
                'pid'         => $pid,
                'authorized'  => 1,
                'user'        => $username,
            ]);
        }

        DB::table('documents')->where('id', $docId)->update([
            'encounter_id'    => $encounterId,
            'encounter_check' => $createNew ? 1 : 0,
        ]);

        // Create patient note for image result (mirrors image_result_indication)
        $this->createImageResultNote($docId, $encounterId, 0, $pid, $userId);

        $this->logActivity('update', $docId, $pid, $userId, $request->ip());

        return response()->json(['success' => true, 'encounter_id' => $encounterId]);
    }

    // ─── DELETE /api/patients/{pid}/documents/{docId}/encounter-tag ──────────────
    // Mirrors: clear_encounter_tag_action

    public function clearEncounterTag(int $pid, int $docId, Request $request)
    {
        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }
        DB::table('documents')
            ->where('foreign_id', $pid)
            ->where('id', $docId)
            ->update(['encounter_id' => 0]);

        return response()->json(['success' => true]);
    }

    // ─── POST /api/patients/{pid}/documents/{docId}/tag-procedure ────────────────
    // Mirrors: image_procedure_action — link document to a procedure result

    public function tagProcedure(int $pid, int $docId, Request $request)
    {
        $request->validate([
            'procedure_order_id' => 'required|integer',
            'procedure_code'     => 'required|string',
        ]);

        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $orderId  = (int) $request->input('procedure_order_id');
        $procCode = $request->input('procedure_code');

        $imgOrder = DB::selectOne(
            'SELECT * FROM procedure_order_code WHERE procedure_order_id = ? AND procedure_code = ?',
            [$orderId, $procCode]
        );
        if (!$imgOrder) {
            return response()->json(['message' => 'Procedure order not found.'], 404);
        }

        $imgReport = DB::selectOne(
            'SELECT * FROM procedure_report WHERE procedure_order_id = ? AND procedure_order_seq = ?',
            [$orderId, $imgOrder->procedure_order_seq]
        );

        if (!$imgReport) {
            $reportId = DB::table('procedure_report')->insertGetId([
                'procedure_order_id'  => $orderId,
                'procedure_order_seq' => $imgOrder->procedure_order_seq,
                'date_collected'      => $imgOrder->date_collected ?? null,
                'date_report'         => now(),
                'report_status'       => 'final',
            ]);
        } else {
            $reportId = $imgReport->procedure_report_id;
        }

        // Insert result if not already linked
        $existing = DB::selectOne(
            'SELECT id FROM procedure_result WHERE procedure_report_id = ? AND document_id = ?',
            [$reportId, $docId]
        );
        if (!$existing) {
            DB::table('procedure_result')->insert([
                'procedure_report_id' => $reportId,
                'date'                => now(),
                'document_id'         => $docId,
                'result_status'       => 'final',
            ]);
        }

        // Patient note for image result
        $this->createImageResultNote($docId, 0, $orderId, $pid, $request->user()->id);

        return response()->json(['success' => true, 'procedure_report_id' => $reportId]);
    }

    // ─── DELETE /api/patients/{pid}/documents/{docId}/procedure-tag ──────────────
    // Mirrors: clear_procedure_tag_action

    public function clearProcedureTag(int $pid, int $docId, Request $request)
    {
        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }
        DB::table('procedure_result')->where('document_id', $docId)->delete();
        return response()->json(['success' => true]);
    }

    // ─── POST /api/patients/{pid}/documents/{docId}/validate ─────────────────────
    // Mirrors: validate_action_process — SHA1 hash integrity check

    public function validateHash(int $pid, int $docId, Request $request)
    {
        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $url = preg_replace('|^(.*)://|', '', $doc['url'] ?? '');

        if (!file_exists($url)) {
            return response()->json(['message' => 'File not found on filesystem.'], 404);
        }

        $currentHash = sha1_file($url);
        $storedHash  = $doc['hash'] ?? '';

        if ($storedHash === '') {
            // No hash stored yet — generate and save (mirrors OpenEMR behaviour)
            DB::table('documents')->where('id', $docId)->update(['hash' => $currentHash]);
            return response()->json([
                'current_hash' => $currentHash,
                'stored_hash'  => null,
                'result'       => 'hash_created',
                'message'      => 'Hash did not exist. A new hash was generated.',
            ]);
        }

        $passed = ($currentHash === $storedHash);
        return response()->json([
            'current_hash' => $currentHash,
            'stored_hash'  => $storedHash,
            'result'       => $passed ? 'passed' : 'failed',
            'message'      => $passed
                ? 'Document passed integrity check.'
                : 'Hash does not match. Data integrity has been compromised.',
        ], $passed ? 200 : 409);
    }

    // ─── DELETE /api/patients/{pid}/documents/{docId} ────────────────────────────
    // Mirrors: acl_check('patients','docs_rm') guard + DocumentSoftDeleteService
    // Soft-delete: sets deleted_at, deleted_by; does NOT remove physical file

    public function destroy(int $pid, int $docId, Request $request)
    {
        $doc = $this->findActiveDocument($docId, $pid);
        if (!$doc) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        DB::table('documents')->where('id', $docId)->update([
            'deleted_at' => now(),
            'deleted_by' => $request->user()->id,
        ]);

        $this->logActivity('delete', $docId, $pid, $request->user()->id, $request->ip());

        return response()->json(['success' => true]);
    }

    // ─── GET /api/patients/{pid}/documents/categories ────────────────────────────
    // Returns the full category tree (for upload form dropdowns)

    public function categories()
    {
        return response()->json(['categories' => $this->getCategoryTree()]);
    }

    // ─────────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────────

    /**
     * Find a non-deleted document owned by patient.
     * Mirrors DocumentSoftDeleteService::isActive()
     */
    private function findActiveDocument(int $docId, int $pid): ?array
    {
        $row = DB::selectOne(
            'SELECT d.*, ctd.category_id
             FROM documents d
             LEFT JOIN categories_to_documents ctd ON ctd.document_id = d.id
             WHERE d.id = ? AND d.foreign_id = ? AND (d.deleted_at IS NULL)',
            [$docId, $pid]
        );
        return $row ? (array) $row : null;
    }

    /**
     * Get all active documents for a patient with category info.
     * Mirrors CategoryTree::_get_categories_array()
     */
    private function getPatientDocuments(int $pid): array
    {
        $rows = DB::select(
            "SELECT d.id AS document_id, d.url, d.display_name, d.docdate, d.mimetype,
                    d.size, d.list_id, d.encounter_id, d.hash, d.date,
                    ctd.category_id, c.aco_spec
             FROM documents d
             LEFT JOIN categories_to_documents ctd ON ctd.document_id = d.id
             LEFT JOIN categories c ON c.id = ctd.category_id
             WHERE d.foreign_id = ? AND (d.deleted_at IS NULL)
             ORDER BY d.docdate DESC, d.id DESC",
            [$pid]
        );

        return array_map(function ($r) {
            $arr = (array) $r;
            // Resolve display filename (mirrors _document_tree_filename)
            $arr['filename'] = $this->resolveFilename($arr);
            return $arr;
        }, $rows);
    }

    /**
     * Get category tree as flat array with depth info.
     * Mirrors CategoryTree using nested set (lft/rght).
     */
    private function getCategoryTree(): array
    {
        $rows = DB::select(
            'SELECT id, name, parent, lft, rght, aco_spec
             FROM categories
             ORDER BY lft'
        );

        // Build adjacency map
        $tree   = [];
        $byId   = [];
        foreach ($rows as $r) {
            $byId[$r->id] = (array) $r + ['children' => []];
        }
        foreach ($byId as $id => $node) {
            if ($node['parent'] == 0) {
                $tree[$id] = &$byId[$id];
            } else {
                $byId[$node['parent']]['children'][$id] = &$byId[$id];
            }
        }

        return $this->flattenTree($byId, 0, 0);
    }

    private function flattenTree(array &$byId, int $parentId, int $depth): array
    {
        $result = [];
        foreach ($byId as $id => $node) {
            if ((int) $node['parent'] !== $parentId) continue;
            $item         = $node;
            $item['depth'] = $depth;
            unset($item['children']);
            $result[]  = $item;
            $children  = $this->flattenTree($byId, $id, $depth + 1);
            foreach ($children as $child) {
                $result[] = $child;
            }
        }
        return $result;
    }

    /**
     * Resolve display filename from document row.
     * Mirrors Document::get_url_file() / C_Document::_document_tree_filename()
     */
    private function resolveFilename(array $doc): string
    {
        if (!empty($doc['display_name'])) {
            return $doc['display_name'];
        }
        $url = $doc['url'] ?? '';
        if ($url !== '') {
            return basename(preg_replace('|^(.*)://|', '', $url));
        }
        if (!empty($doc['s3_location'])) {
            return basename($doc['s3_location']);
        }
        return '';
    }

    /**
     * Sanitize a filename to safe characters (mirrors OpenEMR preg_replace logic)
     */
    private function sanitizeFilename(string $name): string
    {
        return preg_replace('/[^a-zA-Z0-9_.]/', '_', basename($name));
    }

    /**
     * Generate unique filename within a directory by appending numeric counter.
     * Mirrors Document::createDocument suffix logic and C_Document::_rename_file().
     */
    private function uniqueFilename(string $dir, string $filename, bool $isFullPath = false): string
    {
        $checkDir  = $isFullPath ? $dir : storage_path("app/{$dir}");
        $dotPos    = strrpos($filename, '.');
        $fn1       = $dotPos !== false ? substr($filename, 0, $dotPos) : $filename;
        $fn2       = $dotPos !== false ? '.' : '';
        $fn3       = $dotPos !== false ? substr($filename, $dotPos + 1) : '';
        $suffix    = 0;

        while (file_exists("{$checkDir}/{$filename}")) {
            if (++$suffix > 10000) break;
            $filename = $fn1 . '_' . $suffix . $fn2 . $fn3;
        }
        return $filename;
    }

    /**
     * Get mapped procedure for a document (mirrors get_mapped_procedure)
     */
    private function getMappedProcedure(int $docId): array
    {
        $row = DB::selectOne(
            "SELECT poc.procedure_order_id, poc.procedure_code
             FROM procedure_result pres
             INNER JOIN procedure_report pr ON pr.procedure_report_id = pres.procedure_report_id
             INNER JOIN procedure_order_code poc ON poc.procedure_order_id = pr.procedure_order_id
                AND poc.procedure_order_seq = pr.procedure_order_seq
             INNER JOIN procedure_order po ON po.procedure_order_id = poc.procedure_order_id
             WHERE pres.document_id = ?",
            [$docId]
        );
        return $row ? (array) $row : [];
    }

    /**
     * Create image result patient note and set GP relation.
     * Mirrors image_result_indication().
     */
    private function createImageResultNote(int $docId, int $encounter, int $imageProcedureId, int $pid, int $userId): void
    {
        // Check if document has notes (narration)
        $docNote = DB::selectOne('SELECT note FROM notes WHERE foreign_id = ?', [$docId]);
        $narration = $docNote ? 'With Narration' : 'Without Narration';

        // Get assigned provider
        if ($encounter !== 0) {
            $ep = DB::selectOne(
                'SELECT u.username AS assigned_to FROM form_encounter
                 INNER JOIN users u ON u.id = provider_id WHERE encounter = ?',
                [$encounter]
            );
        } elseif ($imageProcedureId !== 0) {
            $ep = DB::selectOne(
                'SELECT u.username AS assigned_to FROM procedure_order
                 INNER JOIN users u ON u.id = provider_id WHERE procedure_order_id = ?',
                [$imageProcedureId]
            );
        } else {
            $ep = null;
        }

        $providerUsername = $ep?->assigned_to ?? DB::selectOne(
            'SELECT username FROM users WHERE id = ?', [$userId]
        )?->username ?? '';

        // Insert patient note
        $noteId = DB::table('pnotes')->insertGetId([
            'pid'          => $pid,
            'body'         => "New Image Report received {$narration}",
            'date'         => now(),
            'authorized'   => 0,
            'deleted'      => 0,
            'activity'     => 1,
            'title'        => 'Image Results',
            'assigned_to'  => $providerUsername,
            'message_status' => 'New',
        ]);

        // GP relation (mirrors setGpRelation(1, docId, 6, noteId))
        DB::table('gprelations')->insertOrIgnore([
            'type1'   => 1,
            'id1'     => $docId,
            'type2'   => 6,
            'id2'     => $noteId,
        ]);
    }

    /**
     * Log document activity (mirrors DocumentActivityLogService::log())
     */
    private function logActivity(string $type, int $docId, int $pid, int $userId, string $ip): void
    {
        DB::table('document_activity_logs')->insert([
            'document_id'   => $docId,
            'patient_id'    => $pid,
            'user_id'       => $userId,
            'activity_type' => $type,
            'ip_address'    => $ip,
            'created_at'    => now(),
        ]);
    }

    /**
     * Generate a unique document ID (mirrors OpenEMR sequences table pattern).
     * documents.id has no AUTO_INCREMENT — use MAX(id)+1.
     */
    private function nextDocumentId(): int
    {
        $max = DB::selectOne('SELECT MAX(id) AS m FROM documents')?->m ?? 0;
        return (int) $max + 1;
    }

    /**
     * Generate a unique encounter sequence number.
     * Mirrors adodb GenID("sequences") pattern.
     */
    private function generateEncounterSeq(): int
    {
        $max = DB::selectOne('SELECT MAX(encounter) AS m FROM form_encounter')?->m ?? 0;
        return (int) $max + 1;
    }
}
