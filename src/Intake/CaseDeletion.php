<?php

namespace Cheft\Appraisal\Intake;

use Cheft\Appraisal\Models\Next\CaseFile;
use Cheft\Appraisal\Models\Next\CustodySession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CaseDeletion
{
    public function __construct(private readonly CaseAccess $access) {}

    public function delete(int $caseId, int $actorId, int $expectedCaseVersion, string $operationKey): void
    {
        Operations::key($operationKey);

        DB::transaction(function () use ($caseId, $actorId, $expectedCaseVersion, $operationKey): void {
            $case = CaseFile::query()->lockForUpdate()->findOrFail($caseId);
            // Deleting an own request is an administrative action, not self-appraisal.
            if (! $this->access->canDelete($actorId, $case)) {
                throw new AuthorizationException('Deleting this appraisal request is outside your permissions or scope.');
            }
            Operations::expect($case->lock_version, $expectedCaseVersion, 'case');
            $fingerprint = Operations::fingerprint(['operation' => 'case.delete', 'case_id' => $caseId, 'actor_id' => $actorId]);
            Operations::replay($case, $operationKey, $fingerprint);

            // A hidden case must not strand a real payment, custody or signed-result process.
            if ($case->charges()->where(fn ($charges) => $charges->whereNotNull('settled_order_id')->orWhereHas('orders'))->exists()
                || CustodySession::where('origin_case_id', $caseId)->whereNull('closed_at')->exists()
                || $case->current_certificate_id !== null
                || $case->reportVersions()->where('state', 'signed')->exists()) {
                throw ValidationException::withMessages(['delete' => __('appraisal::intake.delete_protected')]);
            }

            Operations::bump($case);
            Operations::record($case, null, null, $actorId, 'case.deleted', $operationKey, $fingerprint, ['case_id' => $caseId]);
            $case->delete();
        });
    }
}
