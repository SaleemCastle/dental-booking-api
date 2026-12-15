<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Models\PatientIntakeSubmission;
use App\Models\Role;
use App\Services\AuditLogService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

final class PatientIntakeSubmissionController extends Controller
{
    public function index(Request $request, Patient $patient, AuditLogService $audit)
    {
        $actor = $request->user();
        abort_unless(($actor->hasRole(Role::ADMIN) || $actor->hasRole(Role::DENTIST)) && $actor->hasPermission('patient_intake.view'), 403);
        $data = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']]);
        $submissions = PatientIntakeSubmission::query()->where('patient_id', $patient->id)->orderByDesc('submitted_at')->paginate($data['per_page'] ?? 20);
        $submissions->setCollection($submissions->getCollection()->map(fn (PatientIntakeSubmission $submission) => $this->summary($submission)));
        $audit->record('listed', 'patient_intake_submissions', $patient->id, $actor->id);

        return ApiResponse::success(['submissions' => $submissions->items()], 'Patient intake history retrieved.', meta: ['pagination' => [
            'currentPage' => $submissions->currentPage(), 'perPage' => $submissions->perPage(), 'total' => $submissions->total(),
            'lastPage' => $submissions->lastPage(), 'from' => $submissions->firstItem(), 'to' => $submissions->lastItem(), 'hasMorePages' => $submissions->hasMorePages(),
        ]], request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, Patient $patient, string $submissionRef, AuditLogService $audit)
    {
        $actor = $request->user();
        abort_unless(($actor->hasRole(Role::ADMIN) || $actor->hasRole(Role::DENTIST)) && $actor->hasPermission('patient_intake.view'), 403);
        $submission = PatientIntakeSubmission::query()->where('patient_id', $patient->id)->where('public_id', $submissionRef)->firstOrFail();
        $audit->record('viewed', 'patient_intake_submissions', $submission->id, $actor->id);

        return ApiResponse::success(['submission' => $this->summary($submission)], 'Patient intake submission retrieved.', request: $request)
            ->header('Cache-Control', 'private, no-store');
    }

    private function summary(PatientIntakeSubmission $submission): array
    {
        return [
            'submission_ref' => $submission->public_id, 'form_version' => $submission->form_version,
            'consent_version' => $submission->consent_version, 'consented_at' => $submission->consented_at?->toISOString(),
            'submitted_at' => $submission->submitted_at?->toISOString(), 'responses' => $submission->answers,
        ];
    }
}
