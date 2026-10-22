<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Extractor de datos de documentos
    |--------------------------------------------------------------------------
    |
    | "mock" devuelve datos simulados (mientras no se tengan documentos reales
    | de ProSalud). "claude" usa la API de Anthropic configurada en
    | services.anthropic.
    |
    */

    'extractor' => env('HABILITATION_EXTRACTOR', 'mock'),

    /*
    |--------------------------------------------------------------------------
    | Fuente de vencimientos
    |--------------------------------------------------------------------------
    |
    | "mock" lee el archivo de ejemplo indicado en mock_expirations_path.
    | "prosanet" consulta la API de ProSanet (cursos pendientes de endpoint).
    |
    */

    'expiration_source' => env('HABILITATION_EXPIRATION_SOURCE', 'mock'),

    'mock_expirations_path' => database_path('data/habilitation_expirations_mock.json'),

    'reminder_stages' => [30, 15, 7, 1, 0],

    'digest_recipients' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('HABILITATION_DIGEST_RECIPIENTS', ''))
    ))),

    'storage_disk' => 'prosalud-private',

    'max_file_size_kb' => (int) env('HABILITATION_MAX_FILE_SIZE_KB', 10240),

    'max_files_per_upload' => 5,

    'upload_path' => env('HABILITATION_UPLOAD_PATH', '/servicios/documentos-habilitacion'),

    'name_similarity_threshold' => 70,

];
