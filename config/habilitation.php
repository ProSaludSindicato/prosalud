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
    | Modo de prueba (temporal)
    |--------------------------------------------------------------------------
    |
    | Para validar la funcionalidad en producción antes de abrirla al público:
    | solo la usan usuarios internos con sesión en el panel, los correos de
    | carga y revisión llegan a ese usuario interno y no se envían
    | recordatorios a los afiliados.
    |
    */

    'test_mode' => filter_var(env('HABILITATION_TEST_MODE', false), FILTER_VALIDATE_BOOLEAN),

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

    /*
     * Horas de vigencia de los datos de ProSanet de un afiliado; al revisar o cargar documentos se consultan de nuevo si son más antiguos.
     */
    /*
     * Cursos equivalentes: [curso con el que se registra => [cursos que también cubre]].
     * Un certificado de cualquiera de ellos se asigna al primero y cumple cualquiera de los requisitos del grupo.
     */
    /*
     * Clientes de ProSanet que corresponden al personal administrativo del sindicato (no a un hospital).
     * No tienen checklist propio: sus cursos y pólizas se siguen en vencimientos, pero en cumplimiento se agrupan aparte.
     */
    'union_staff_clients' => ['ADMON'],

    'course_equivalences' => [
        48 => [47],
    ],

    'affiliate_sync_max_age_hours' => (int) env('HABILITATION_AFFILIATE_SYNC_MAX_AGE_HOURS', 12),

    'mock_expirations_path' => database_path('data/habilitation_expirations_mock.json'),

    /*
    |--------------------------------------------------------------------------
    | Extracción
    |--------------------------------------------------------------------------
    |
    | Si el PDF tiene capa de texto se envía solo el texto de las primeras
    | páginas (más barato y preciso); si no (escaneo) o es imagen, se envía el
    | archivo para lectura visual. Los modelos de fallback_models aceptan el
    | parámetro fallbacks "default" de la API (Haiku no lo admite).
    |
    */

    'extraction_pages' => (int) env('HABILITATION_EXTRACTION_PAGES', 3),

    'min_text_chars' => 200,

    'fallback_models' => ['claude-fable-5-1', 'claude-opus-5-5', 'claude-opus-5', 'claude-sonnet-5-5'],

    /*
    | Salario mínimo mensual vigente, para convertir montos expresados en SMMLV
    | (por ejemplo, certificados FEPASDE). Confirmar el valor de cada año.
    */

    'smmlv' => (int) env('HABILITATION_SMMLV', 1750905),

    'reminder_stages' => [30, 15, 7, 1, 0],

    /*
    | Recordatorio mensual de cursos obligatorios faltantes. Apagado por defecto:
    | activarlo cuando ProSalud valide el checklist, porque alcanza a muchos afiliados.
    */

    'missing_reminders_enabled' => filter_var(env('HABILITATION_MISSING_REMINDERS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'digest_recipients' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('HABILITATION_DIGEST_RECIPIENTS', ''))
    ))),

    'storage_disk' => env('HABILITATION_STORAGE_DISK', 'prosalud-private'),

    'max_file_size_kb' => (int) env('HABILITATION_MAX_FILE_SIZE_KB', 10240),

    'max_files_per_upload' => 5,

    /*
     * Archivos que el afiliado puede preparar en un mismo envío desde la página; se suben de a uno por solicitud.
     */
    'max_files_per_submission' => (int) env('HABILITATION_MAX_FILES_PER_SUBMISSION', 20),

    'upload_path' => env('HABILITATION_UPLOAD_PATH', '/servicios/documentos-habilitacion'),

    'name_similarity_threshold' => 70,

];
