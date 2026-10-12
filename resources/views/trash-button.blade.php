@php
    $trashAccess = app(\Cheft\Appraisal\Services\CaseTrash::class);

    $canDeleteCase = $trashAccess->canDelete(
        request(),
        $case,
        $staff
    );

    $directDeletion = $canDeleteCase
        && $trashAccess->canDeleteDirectly($case);
@endphp

@if ($canDeleteCase)
    <form
        method="POST"
        action="{{ route(
            $staff ? 'panel.appraisal.trash' : 'appraisal.trash',
            $case
        ) }}"
        data-confirm="{{ __(
            $directDeletion
                ? 'appraisal::trash.confirm_direct_delete'
                : 'appraisal::trash.confirm_move'
        ) }}"
    >
        @csrf
        @method('DELETE')

        <button
            type="submit"
            class="ui-row-action ui-row-action-danger"
        >
            {{ __(
                $directDeletion
                    ? 'appraisal::trash.direct_delete'
                    : 'appraisal::trash.move'
            ) }}
        </button>
    </form>
@endif