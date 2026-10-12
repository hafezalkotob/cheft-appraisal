<?php

return [
    'disk' => 'appraisal',
    'max_images' => 12,
    'max_image_kb' => 20480,
    'min_images' => 1,
    'otp_minutes' => 3,
    'otp_attempts' => 5,
    'permissions' => [
        'appraisal.view',
        'appraisal.manage',
        'appraisal.review',
        'appraisal.assets',
        'appraisal.settings',
        'appraisal.delete',
        'appraisal.restore',
        'appraisal.force-delete',
    ],
    'messages' => [
        'submitted' => ['tracking'],
        'information' => ['tracking'],
        'result' => ['tracking'],
        'signature' => ['code'],
    ],
];
