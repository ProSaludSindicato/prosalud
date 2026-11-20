@extends('emails.habilitation.layout')

@section('title', 'Cursos de habilitación pendientes')
@section('subtitle', 'Recordatorio de documentos de habilitación')

@section('content')
    <p style="margin:0 0 16px;">Hola <strong>{{ $snapshot->full_name }}</strong>,</p>
    <p style="margin:0 0 20px;">Según el cargo de tu convenio, estos cursos obligatorios aparecen como pendientes en nuestros registros:</p>
    <table width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f8fafc; border:1px solid #e5e7eb; border-radius:12px; overflow:hidden; margin-bottom:20px;">
        @foreach ($items as $item)
            @include('emails.habilitation.partials-row', [
                'label' => \Illuminate\Support\Str::title(mb_strtolower($item['course_name'])),
                'value' => $item['status'] === 'expired' ? 'Vencido'.($item['expires_at'] ? ' el '.\Carbon\Carbon::parse($item['expires_at'])->format('d/m/Y') : '') : 'Sin registrar',
            ])
        @endforeach
    </table>
    <p style="margin:0 0 20px; text-align:center;">
        <a href="{{ $uploadUrl }}" style="display:inline-block; background:#00529B; color:#ffffff; text-decoration:none; padding:12px 24px; border-radius:10px; font-weight:600;">Cargar mis certificados</a>
    </p>
    <p style="margin:0; color:#64748b; font-size:13px;">Si ya cargaste estos documentos recientemente, pueden estar en revisión; puedes ignorar este mensaje.</p>
@endsection
