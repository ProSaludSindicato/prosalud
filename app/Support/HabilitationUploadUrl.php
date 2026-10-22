<?php

namespace App\Support;

class HabilitationUploadUrl
{
    /**
     * URL pública del formulario donde el afiliado carga sus documentos de habilitación.
     */
    public static function make(): string
    {
        return rtrim((string) config('services.frontend.url'), '/').config('habilitation.upload_path');
    }
}
