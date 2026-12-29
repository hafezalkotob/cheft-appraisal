<?php

return [
    'services' => 'Choose a service after appraisal', 'services_hint' => 'Official appraisal and auction cooperation may be requested separately. Official appraisal currently records a follow-up request; its execution workflow will be added later.',
    'request_official' => 'Request official appraisal', 'request_auction' => 'Request auction cooperation',
    'types' => ['official' => 'Official appraisal', 'auction' => 'Auction cooperation'],
    'states' => ['requested' => 'Requested; awaiting follow-up', 'contracting' => 'Preparing contract', 'contract_completed' => 'Final contract completed', 'cancelled' => 'Cancelled', 'draft' => 'Draft', 'offered' => 'Awaiting applicant review and signature', 'signed' => 'Applicant signed; awaiting Ravi signature', 'completed' => 'Both parties signed', 'superseded' => 'Historical version; replaced by a newer version'],
    'steps' => ['contract' => ['draft' => 'Awaiting contract preparation', 'customer_review' => 'Awaiting applicant review and signature', 'ravi_signature' => 'Awaiting Ravi representative signature'], 'official' => ['requested' => 'Official appraisal requested; awaiting follow-up']],
    'phases' => ['contract' => 'Contract', 'official' => 'Official appraisal'],
    'version' => 'Contract — version :number', 'draft' => 'Prepare contract draft', 'draft_hint' => 'Enter the complete contract text approved by the organization. Each edit requires renewed documentary capacity verification.',
    'body' => 'Complete contract text', 'save_draft' => 'Save draft', 'offer' => 'Offer this version to the applicant',
    'fields' => ['reserve_price_rial' => 'Agreed reserve price (IRR)', 'commission_percent' => 'Agreed commission (%)', 'settlement_days' => 'Settlement period (days)', 'duration_days' => 'Contract duration (days)', 'special_terms' => 'Special terms'],
    'certificate' => 'Contract certificate', 'applicant' => 'Applicant signatory', 'ravi_signer' => 'Ravi signatory', 'select_signer' => 'Choose an authorized representative',
    'verify_capacity' => 'Record ownership or representation verification', 'principal_name' => 'Owner / principal name', 'evidence_reference' => 'Ownership or representation document reference', 'verification_note' => 'Document review note', 'capacity_verified' => 'The signatory capacity has been reviewed for this version.',
    'signed_applicant' => 'Applicant signature recorded:', 'signed_ravi' => 'Ravi signature recorded:', 'sign_hint' => 'By confirming the code, you sign this exact complete contract version and its displayed terms.',
    'revise' => 'Create revised version', 'revise_hint' => 'A new version requires both parties to review and sign again. Earlier versions and signatures remain in history.', 'revision_reason' => 'Reason for revision',
    'negotiation' => 'Discuss this version', 'negotiation_hint' => 'Replying to or resolving a ticket neither changes nor signs the contract.',
    'negotiation_subject' => 'Contract discussion — version :version', 'negotiation_opened' => 'This discussion belongs to a specific contract version. Record suggestions and requested changes here. Read the authoritative text on the case page.',
    'saved' => 'Your action was recorded.', 'code_sent' => 'Verification code delivery was requested.', 'changed' => 'The case or contract version changed. Reload and review it again.',
    'next_service_hint' => 'Appraisal is complete and a certificate has been issued. Finish this service or request your preferred next service below.',
    'code_hint' => 'The code is sent to your verified account mobile and attests only this contract version.',
    'permissions' => ['appraisal' => ['contracts' => ['prepare' => 'Prepare and revise contracts', 'offer' => 'Offer contracts to applicants', 'capacity' => ['verify' => 'Verify contract signatory capacity'], 'sign' => 'Sign contracts for Ravi'], 'services' => ['official' => ['followup' => 'Follow up official appraisal requests']]]],
];
