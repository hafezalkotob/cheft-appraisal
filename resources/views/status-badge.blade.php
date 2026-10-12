@php
    $statusVariant = match ($status) {
        'draft' => 'secondary',
        'submitted' => 'info',
        'assigned' => 'accent',
        'reviewing' => 'info',
        'needs_information' => 'warning',
        'finalized' => 'primary',
        default => 'secondary',
    };
@endphp

<x-ui.badge :variant="$statusVariant">
    {{ \Cheft\Appraisal\Labels::status($status) }}
</x-ui.badge>