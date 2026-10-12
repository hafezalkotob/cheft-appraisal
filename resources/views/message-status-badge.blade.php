@php
    $messageVariant = match ($status) {
        'pending' => 'secondary',
        'sending' => 'info',
        'sent' => 'success',
        'failed' => 'danger',
        'uncertain' => 'warning',
        'cancelled' => 'secondary',
        default => 'secondary',
    };

    $knownMessageStatuses = [
        'pending',
        'sending',
        'sent',
        'failed',
        'uncertain',
        'cancelled',
    ];
@endphp

<x-ui.badge :variant="$messageVariant">
    @if (in_array($status, $knownMessageStatuses, true))
        {{ __('appraisal::ui.sms_status_'.$status) }}
    @else
        {{ $status }}
    @endif
</x-ui.badge>