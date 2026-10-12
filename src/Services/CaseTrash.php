<?php

namespace Cheft\Appraisal\Services;

use App\Models\User;
use Cheft\Appraisal\Models\AppraisalCase;
use Illuminate\Http\Request;

class CaseTrash
{
    public function canAccess(
        ?User $user,
        AppraisalCase $case,
    ): bool {
        return $user
            && ! $user->trashed()
            && ! $user->isRestricted()
            && $user->can('panel.access')
            && $user->can('appraisal.view')
            && (
                $user->can('appraisal.manage')
                || (int) $case->expert_id === (int) $user->id
            );
    }

    public function canViewTrash(?User $user): bool
    {
        return $user
            && ! $user->trashed()
            && ! $user->isRestricted()
            && $user->can('panel.access')
            && $user->can('appraisal.view')
            && (
                $user->can('appraisal.delete')
                || $user->can('appraisal.restore')
                || $user->can('appraisal.force-delete')
            );
    }

    public function canDelete(Request $request, AppraisalCase $case, bool $staff,): bool {
        if ($case->trashed() || $case->asset()->exists()) {
            return false;
        }

        if ($staff) {
            return $this->canAccess($request->user(), $case)
                && $request->user()->can('appraisal.delete');
        }

        $applicant = $request->attributes->get('applicant');

        return $applicant
            && (int) $case->applicant_id === (int) $applicant->id
            && $this->canDeleteDirectly($case);
    }

    public function canRestore(
        ?User $user,
        AppraisalCase $case,
    ): bool {
        return $case->trashed()
            && $this->canAccess($user, $case)
            && $user->can('appraisal.restore');
    }

    public function canForceDelete(
        ?\App\Models\User $user,
        \Cheft\Appraisal\Models\AppraisalCase $case
    ): bool {
        return $case->trashed()
            && $this->canAccess($user, $case)
            && $user->can('appraisal.force-delete')
            && ! $case->asset()->exists();
    }

    public function canDeleteDirectly(AppraisalCase $case): bool
    {
        return in_array($case->status, ['draft', 'submitted'], true)
            && $case->expert_id === null
            && $case->first_assigned_at === null
            && ! $case->events()
                ->where('action', 'assigned')
                ->exists()
            && ! $case->asset()->exists();
    }
}