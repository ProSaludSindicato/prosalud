@extends('emails.habilitation.layout')

@section('title', 'Resultado de la revisión')
@section('subtitle', 'Documentos de habilitación')

@section('content')
    <p style="margin:0 0 16px;">Hola <strong>{{ $document->full_name }}</strong>,</p>
    @if ($approved)
        <p style="margin:0 0 20px;">Tu documento de habilitación fue <strong style="color:#15803d;">aprobado</strong>. Gracias por mantener tus requisitos al día.</p>
    @else
        <p style="margin:0 0 12px;">Tu documento de habilitación fue <strong style="color:#b91c1c;">rechazado</strong> por el siguiente motivo:</p>
        <p style="margin:0 0 20px; padding:12px 16px; background:#fef2f2; border-left:4px solid #b91c1c; border-radius:8px;">{{ $document->rejection_reason }}</p>
        <p style="margin:0 0 20px;">Puedes cargar nuevamente el documento corregido desde el sitio web.</p>
        <p style="margin:0 0 20px; text-align:center;">
            <a href="{{ $uploadUrl }}" style="display:inline-block; background:#00529B; color:#ffffff; text-decoration:none; padding:12px 24px; border-radius:10px; font-weight:600;">Cargar documento</a>
        </p>
    @endif
    <table width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f8fafc; border:1px solid #e5e7eb; border-radius:12px; overflow:hidden;">
        @include('emails.habilitation.partials-row', ['label' => 'Tipo', 'value' => $document->kind->label()])
        @include('emails.habilitation.partials-row', ['label' => 'Archivo', 'value' => $document->file_original_name])
        @include('emails.habilitation.partials-row', ['label' => 'Radicado', 'value' => 'HAB-'.str_pad((string) $document->id, 6, '0', STR_PAD_LEFT)])
    </table>
@endsection
