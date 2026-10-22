@extends('emails.habilitation.layout')

@section('title', 'Documento recibido')
@section('subtitle', 'Documentos de habilitación')

@section('content')
    <p style="margin:0 0 16px;">Hola <strong>{{ $document->full_name }}</strong>,</p>
    <p style="margin:0 0 20px;">Recibimos tu documento de habilitación. Lo revisaremos y te informaremos el resultado por este medio.</p>
    <table width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f8fafc; border:1px solid #e5e7eb; border-radius:12px; overflow:hidden; margin-bottom:20px;">
        @include('emails.habilitation.partials-row', ['label' => 'Tipo', 'value' => $document->kind->label()])
        @include('emails.habilitation.partials-row', ['label' => 'Archivo', 'value' => $document->file_original_name])
        @include('emails.habilitation.partials-row', ['label' => 'Fecha de cargue', 'value' => $document->created_at->timezone('America/Bogota')->format('d/m/Y h:i a')])
        @include('emails.habilitation.partials-row', ['label' => 'Radicado', 'value' => 'HAB-'.str_pad((string) $document->id, 6, '0', STR_PAD_LEFT)])
    </table>
@endsection
