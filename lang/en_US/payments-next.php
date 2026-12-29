<?php

return [
    'title' => 'Appraisal service fees', 'back' => 'Back to case', 'case' => 'Case', 'amount' => 'Service fee', 'rial' => 'rial',
    'tariff_version' => 'Tariff version', 'terms' => 'Accepted visit terms', 'gateway' => 'Payment gateway', 'pay' => 'Pay service fee',
    'fee_explanation' => 'This fee covers the appraisal work. A negative appraisal result does not by itself make the fee refundable.',
    'unavailable' => 'This service is already paid or cannot currently be paid.', 'no_gateway' => 'A payment gateway is not currently available for this fee.',
    'changed' => 'The payment or service state changed. Reload the case before trying again.', 'continue_title' => 'Continue to payment gateway',
    'continue_hint' => 'You are being transferred to the selected gateway. You can also use the button below.', 'continue' => 'Continue payment',
    'result' => 'Payment result', 'order' => 'Payment order', 'paid_at' => 'Confirmed at', 'review_hint' => 'The payment is recorded. The service or financial follow-up is being reviewed.',
    'check' => 'Check payment', 'retry' => 'Try payment again', 'review' => 'Financial follow-up', 'disposition' => 'Review decision', 'reason' => 'Reason',
    'save_review' => 'Record financial review', 'review_explanation' => 'This records the review decision. It does not execute a refund or change the gateway payment.',
    'refund_pending' => 'A refund is required and remains assigned for financial follow-up. No refund has been recorded.',
    'types' => ['appraisal' => 'Artwork appraisal fee', 'visit' => 'On-site visit fee'],
    'charge_states' => ['pending' => 'Awaiting payment', 'payment_pending' => 'Payment in progress', 'paid' => 'Payment confirmed', 'cancelled' => 'Service cancelled'],
    'order_statuses' => ['starting' => 'Payment is starting', 'pending' => 'Awaiting gateway confirmation', 'review' => 'Payment status needs verification',
        'paid' => 'Payment confirmed', 'failed' => 'Payment failed', 'cancelled' => 'Payment cancelled'],
    'dispositions' => ['refund_required' => 'Refund required', 'no_refund' => 'No refund required', 'service_unavailable' => 'Service cannot be applied', 'duplicate_acknowledged' => 'Duplicate payment reviewed'],
    'reasons' => ['pending_gateway' => 'A cancelled service still has a payment awaiting confirmation.', 'service_pending' => 'Payment is confirmed; service progression is blocked.',
        'late_payment' => 'Payment arrived after the original service ceased to be current.', 'duplicate_payment' => 'Another payment already settled this service.',
        'mismatch' => 'The payment does not match the recorded service.', 'unlinked' => 'The payment has no verified source link.', 'unverified' => 'A verified paid gateway attempt is missing.'],
];
