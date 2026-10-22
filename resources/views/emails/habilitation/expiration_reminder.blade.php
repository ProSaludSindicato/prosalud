@extends('emails.habilitation.layout')

@section('title', 'Recordatorio de vencimiento')
@section('subtitle', 'Recordatorio de documentos de habilitación')

@section('content')
    <p style="margin:0 0 16px;">Hola <strong>{{ $expiration->full_name }}</strong>,</p>
    <p style="margin:0 0 20px;">
        @if ($daysLeft > 0)
            Tu {{ mb_strtolower($expiration->kind->label()) }} <strong>{{ $expiration->item_name }}</strong> vence en <strong>{{ $daysLeft }} {{ $daysLeft === 1 ? 'día' : 'días' }}</strong> ({{ $expiration->expires_at->format('d/m/Y') }}).
        @else
            Tu {{ mb_strtolower($expiration->kind->label()) }} <strong>{{ $expiration->item_name }}</strong> vence <strong>hoy</strong> ({{ $expiration->expires_at->format('d/m/Y') }}).
        @endif
        Para mantener al día tus requisitos de habilitación, carga el documento renovado desde el sitio web.
    </p>
    <p style="margin:0 0 20px; text-align:center;">
        <a href="{{ $uploadUrl }}" style="display:inline-block; background:#00529B; color:#ffffff; text-decoration:none; padding:12px 24px; border-radius:10px; font-weight:600;">Actualizar mis documentos</a>
    </p>
    <p style="margin:0; color:#64748b; font-size:13px;">Si ya renovaste y cargaste el documento, puedes ignorar este mensaje.</p>
@endsection
