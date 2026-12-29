<?php

namespace Cheft\Appraisal\Review;

use Cheft\Appraisal\Intake\Operations;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Common typed outcome facts; technical and commission documents share these rules. */
final class DocumentContent
{
    public const FIELDS = ['conclusion', 'authenticity_result', 'valuation_rial', 'public_note', 'internal_note'];

    public static function validate(array $input, bool $complete): array
    {
        if (array_diff(array_keys($input), self::FIELDS)) {
            throw ValidationException::withMessages(['input' => 'Unknown result fields are not accepted.']);
        }
        if (($input['authenticity_result'] ?? null) === 'inauthentic') {
            $input['authenticity_result'] = 'not_authentic';
        }
        $data = Validator::make($input, [
            'conclusion' => [$complete ? 'required' : 'nullable', Rule::in(['positive', 'negative'])],
            'authenticity_result' => [$complete ? 'required' : 'nullable', Rule::in(['authentic', 'not_authentic', 'undetermined'])],
            'valuation_rial' => ['nullable', 'integer', 'between:0,1000000000000'],
            'public_note' => ['nullable', 'string', 'max:10000'],
            'internal_note' => ['nullable', 'string', 'max:20000'],
        ])->validate();
        $data = array_replace(array_fill_keys(self::FIELDS, null), $data);
        foreach (['conclusion', 'authenticity_result', 'public_note', 'internal_note'] as $field) {
            $data[$field] = is_string($data[$field]) ? trim($data[$field]) : null;
            if ($data[$field] === '') {
                $data[$field] = null;
            }
        }
        $data['valuation_rial'] = $data['valuation_rial'] === null || $data['valuation_rial'] === '' ? null : (int) $data['valuation_rial'];
        if ($complete && $data['conclusion'] === 'positive'
            && ($data['authenticity_result'] !== 'authentic' || ! $data['valuation_rial'])) {
            throw ValidationException::withMessages(['conclusion' => 'A positive result requires confirmed authenticity and a positive valuation.']);
        }
        if ($complete && $data['conclusion'] === 'negative' && $data['public_note'] === null) {
            throw ValidationException::withMessages(['public_note' => 'A negative result requires a reason visible to the applicant.']);
        }

        return $data;
    }

    public static function digest(array $content): string
    {
        return Operations::fingerprint($content);
    }
}
