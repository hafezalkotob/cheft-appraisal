<?php

use Illuminate\Support\Arr;

return Arr::undot([
    'changed' => 'The operation state or prerequisites changed; reload the case.', 'custody_recorded' => 'Custody operation recorded.',
    'phases.visit' => 'Visit coordination and inspection', 'phases.custody' => 'Artwork delivery and custody', 'phases.report' => 'Appraisal report',
    'decision_types.request_visit' => 'Visit requested', 'decision_types.choose_ravi' => 'Delivery to Ravi selected', 'decision_types.choose_ravi_held' => 'Existing Ravi custody selected',
    'decision_types.choose_onsite' => 'On-site visit selected', 'decision_types.offer_quote' => 'Visit quote offered',
    'decision_types.accept_quote' => 'Visit quote accepted', 'decision_types.accept_included' => 'Included visit accepted',
    'decision_types.revise_quote' => 'New quote requested', 'decision_types.schedule_visit' => 'Visit scheduled', 'decision_types.perform_visit' => 'Actual inspection recorded',
    'decision_types.withdrawal_accepted' => 'Withdrawal accepted', 'decision_types.withdrawal_declined' => 'Withdrawal declined',
    'recorded' => 'Operation recorded.', 'withdrawal' => 'Withdrawal review', 'withdrawal_pending' => 'Withdrawal is under review. Main service actions are on hold.',
    'decision' => 'Decision', 'decline_withdrawal' => 'Decline and retain original work', 'accept_withdrawal' => 'Accept and end the service',
    'reason' => 'Reason', 'financial_plan' => 'Financial disposition', 'custody_plan' => 'Custody disposition',
    'disposition_help' => 'Acceptance requires a financial disposition and custody follow-up. Refunds and physical returns require separate actions.',
    'record_decision' => 'Record decision', 'request_withdrawal' => 'Request withdrawal', 'withdrawal_help' => 'A supervisor reviews this request and outstanding obligations. The original work and history are retained.',
    'steps.visit.method_selection' => 'Choose a visit method', 'steps.custody.awaiting_receipt' => 'Awaiting artwork delivery to Ravi',
    'steps.visit.customer_quote' => 'Checking visit feasibility and preparing a quote', 'steps.visit.customer_fee_due' => 'Review and pay the visit fee',
    'steps.visit.scheduling' => 'Schedule the visit', 'steps.visit.physical_review' => 'Physical artwork examination', 'steps.report.draft' => 'Awaiting the appraisal report',
    'steps.withdrawal.review' => 'Review withdrawal', 'steps.custody.return_coordination' => 'Coordinate artwork return',
    'steps.custody.discrepancy_review' => 'Review custody discrepancy', 'steps.financial.reconciliation' => 'Review financial reconciliation',
    'permissions.appraisal.cases.withdrawal.review' => 'Review withdrawal requests',
    'permissions.appraisal.visits.coordinate' => 'Coordinate visits and quote fees', 'permissions.appraisal.visits.quote.adjust' => 'Adjust visit fees with reasons',
    'permissions.appraisal.custody.receive' => 'Record actual artwork receipt', 'permissions.appraisal.custody.authorize_release' => 'Authorize or revoke artwork release',
    'permissions.appraisal.custody.release' => 'Record actual artwork return', 'permissions.appraisal.custody.discrepancy.manage' => 'Review custody discrepancies',
    'permissions.appraisal.financial.reconcile' => 'Review financial reconciliation work',
]);
