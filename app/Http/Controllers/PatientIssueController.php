<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreIssueRequest;
use App\Http\Requests\UpdateIssueRequest;
use App\Services\PatientIssueService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class PatientIssueController extends Controller
{
    public function __construct(private PatientIssueService $service) {}

    // GET /api/patients/{pid}/issues
    // Mirrors: stats_full.php — all issue types for patient, grouped, with encounter counts
    public function index(int $pid, Request $request): JsonResponse
    {
        $category = $request->query('category', '');
        $user     = $request->user();

        return response()->json(
            $this->service->listIssues($pid, $user, $category)
        );
    }

    // GET /api/patients/{pid}/issues/types
    // Mirrors: $ISSUE_TYPES array built from issue_types table + lists.inc
    public function issueTypes(Request $request): JsonResponse
    {
        return response()->json(
            $this->service->getIssueTypes($request->user())
        );
    }

    // GET /api/patients/{pid}/issues/{id}
    // Mirrors: add_edit_issue.php?issue={id} (GET — load form data for edit)
    public function show(int $pid, int $id, Request $request): JsonResponse
    {
        $issue = $this->service->getIssue($id, $pid, $request->user());
        if (!$issue) {
            return response()->json(['message' => 'Issue not found.'], 404);
        }
        return response()->json($issue);
    }

    // POST /api/patients/{pid}/issues
    // Mirrors: add_edit_issue.php (form_save, issue=0) — INSERT new issue into lists
    public function store(int $pid, StoreIssueRequest $request): JsonResponse
    {
        $result = $this->service->createIssue($pid, $request->validated(), $request->user());
        return response()->json($result, 201);
    }

    // PUT /api/patients/{pid}/issues/{id}
    // Mirrors: add_edit_issue.php (form_save, issue!=0) — UPDATE existing lists row
    public function update(int $pid, int $id, UpdateIssueRequest $request): JsonResponse
    {
        $result = $this->service->updateIssue($id, $pid, $request->validated(), $request->user());
        if (!$result) {
            return response()->json(['message' => 'Issue not found or not authorized.'], 404);
        }
        return response()->json($result);
    }

    // DELETE /api/patients/{pid}/issues/{id}
    // Mirrors: deleter.php?issue= — requires admin|super ACL
    public function destroy(int $pid, int $id, Request $request): JsonResponse
    {
        $deleted = $this->service->deleteIssue($id, $pid, $request->user());
        if (!$deleted) {
            return response()->json(['message' => 'Issue not found or not authorized.'], 404);
        }
        return response()->json(['success' => true]);
    }

    // GET /api/patients/{pid}/issues/allergies/summary
    // Mirrors: allergy banner string assembled in stats_full.php & add_edit_issue.php
    public function allergySummary(int $pid): JsonResponse
    {
        return response()->json([
            'allergy_message' => $this->service->buildAllergyMessage($pid),
        ]);
    }

    // GET /api/patients/{pid}/issues/type-options
    // Mirrors: list_options query in add_edit_issue.php (aopts array per type)
    public function typeOptions(Request $request): JsonResponse
    {
        return response()->json(
            $this->service->getTypeOptions()
        );
    }

    // GET /api/patients/{pid}/issues/active-codes
    // Mirrors: ActiveIssueCodeRecycleFn — reusable codes from active issues
    public function activeCodes(int $pid): JsonResponse
    {
        return response()->json(
            $this->service->getActiveCodes($pid)
        );
    }

    // GET /api/patients/{pid}/issues/{id}/forms
    // Mirrors: tabbed forms (forms WHERE issue_id = ? AND deleted = 0)
    public function linkedForms(int $pid, int $id): JsonResponse
    {
        return response()->json(
            $this->service->getLinkedForms($id, $pid)
        );
    }

    // POST /api/patients/{pid}/issues/{id}/encounter
    // Mirrors: INSERT INTO issue_encounter (thisenc linkage)
    public function linkEncounter(int $pid, int $id, Request $request): JsonResponse
    {
        $request->validate(['encounter' => 'required|integer|min:1']);
        $this->service->linkEncounter($id, $pid, (int) $request->input('encounter'));
        return response()->json(['success' => true]);
    }

    // DELETE /api/patients/{pid}/issues/{id}/encounter/{encounter}
    // Mirrors: issue_encounter removal
    public function unlinkEncounter(int $pid, int $id, int $encounter): JsonResponse
    {
        $this->service->unlinkEncounter($id, $pid, $encounter);
        return response()->json(['success' => true]);
    }

    // GET /api/patients/{pid}/issues/{id}/encounters
    // Mirrors: problem_encounter.php — encounters linked to this issue
    public function linkedEncounters(int $pid, int $id): JsonResponse
    {
        return response()->json(
            $this->service->getLinkedEncounters($id, $pid)
        );
    }

    // POST /api/patients/{pid}/issues/none-check
    // Mirrors: lists_touch.php AJAX — marks that a type was explicitly set to "None"
    public function markNone(int $pid, Request $request): JsonResponse
    {
        $request->validate(['type' => 'required|string']);
        $this->service->setListTouch($pid, $request->input('type'));
        return response()->json(['success' => true]);
    }
}
