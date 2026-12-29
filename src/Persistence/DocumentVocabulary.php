<?php

namespace Cheft\Appraisal\Persistence;

/** Storage vocabulary, separate from configurable workflow step codes. */
final class DocumentVocabulary
{
    public const COLUMNS = [
        'appraisal_report_versions' => [
            'state' => ['draft', 'signed'],
            'conclusion' => [null, 'positive', 'negative', 'inconclusive'],
            'authenticity_result' => [null, 'authentic', 'not_authentic', 'undetermined'],
        ],
        'appraisal_commission_minutes' => [
            'state' => ['draft', 'signed'],
            'conclusion' => [null, 'positive', 'negative', 'inconclusive'],
            'authenticity_result' => [null, 'authentic', 'not_authentic', 'undetermined'],
        ],
        'appraisal_contract_versions' => [
            'state' => ['draft', 'offered', 'signed', 'completed', 'superseded', 'cancelled'],
        ],
        'appraisal_certificates' => [
            'status' => ['issued', 'superseded', 'revoked'],
        ],
    ];
}
