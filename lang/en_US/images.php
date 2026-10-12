<?php

return [
    'category' => 'Category of images to upload',
    'unclassified' => 'Unclassified image',

    'required_hint' => 'At least one full artwork image, one back image and one detail image are required.',

    'upload_hint' => 'Select a category, then drag and drop or select images belonging to that category.',

    'missing_categories' => 'Required images are missing for: :categories',

    'required' => 'Required',
    'optional' => 'Optional',
    'additional' => 'Additional images',
    'completion' => 'Required images: :count of :total sections completed',
    'count' => ':count images uploaded',
    'empty' => 'No images uploaded',
    'choose' => 'Choose images',
    'drop' => 'Drop images here or click to choose',
    'retry' => 'Retry failed uploads',
    'missing' => 'Add at least one image to this section.',
    'primary_front_only' => 'The primary image must be a full artwork image.',
    'add_more' => 'Add more images',
    'completed' => 'Completed',
    'set_primary' => 'Set primary',

    'errors' => [
        'php_size' => 'The file exceeds the server upload limit (:limit).',
        'form_size' => 'The file exceeds the form upload limit.',
        'partial' => 'The file was only partially uploaded. Please try again.',
        'required' => 'No file was received. Please select an image.',
        'server_storage' => 'The server could not store the temporary file. Please contact support.',
        'extension' => 'A PHP extension stopped the upload. Please contact support.',
        'upload_failed' => 'The server could not receive the file. Please retry or contact support if the problem continues.',
        'category' => 'The image category is invalid. Please refresh the page.',
        'invalid_file' => 'The uploaded file is invalid.',
        'invalid_image' => 'The file could not be recognized as an image. It may be damaged or use an unsupported format.',
        'format' => 'Only JPG, JPEG, PNG and WebP images are allowed.',
        'module_size' => 'Each image must be no larger than :limit MB.',
        'dimensions' => 'Image width and height must not exceed 20,000 pixels.',
    ],

    'hints' => [
        'front' => 'A complete, well-lit view without cropped edges.',
        'back' => 'The back, including any writing, labels or stamps.',
        'detail' => 'Close-ups of the texture, technique or important details.',
        'signature' => 'A clear view of the signature, stamp or maker’s name.',
        'framed' => 'The complete artwork with its frame.',
        'damage' => 'Close-ups of damage or restored areas.',
    ],

    'categories' => [
        'front' => 'Full artwork',
        'back' => 'Back of artwork',
        'signature' => 'Signature',
        'detail' => 'Details',
        'framed' => 'Framed artwork',
        'damage' => 'Damage',
    ],
];