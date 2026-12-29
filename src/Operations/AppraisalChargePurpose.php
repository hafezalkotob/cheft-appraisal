<?php

namespace Cheft\Appraisal\Operations;

use App\Contracts\PaymentPurpose;
use App\Models\PaymentOrder;

final class AppraisalChargePurpose implements PaymentPurpose
{
    public const PURPOSE = 'appraisal_next_charge';

    public function __construct(private readonly ChargeService $charges) {}

    public function fulfill(PaymentOrder $order): void
    {
        $this->charges->fulfill($order);
    }

    public function resultRoute(): string
    {
        return 'appraisal.operations.payment.result';
    }
}
