<?php

namespace Cheft\Appraisal;

final class Labels
{
    public static function status(string $status): string
    {
        $allowed = [
            'draft',
            'submitted',
            'assigned',
            'reviewing',
            'needs_information',
            'finalized',
        ];

        return in_array($status, $allowed, true)
            ? __('appraisal::ui.status_'.$status)
            : $status;
    }

    public static function decision(?string $value): string
    {
        return match ($value) {
            'approved' => __('appraisal::ui.decision_approved'),
            'rejected' => __('appraisal::ui.decision_rejected'),
            default => __('appraisal::ui.decision_unset'),
        };
    }

    public static function response(string $value): string
    {
        $allowed = [
            'accept',
            'reconsider',
            'question',
        ];

        return in_array($value, $allowed, true)
            ? __('appraisal::ui.response_'.$value)
            : $value;
    }
}