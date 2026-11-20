@extends('emails.habilitation.layout')

@section('title', 'Resumen semanal de vencimientos')
@section('subtitle', 'Resumen semanal de documentos de habilitación')

@section('content')
    <p style="margin:0 0 16px;">Hola,</p>
    <p style="margin:0 0 20px;">Este es el resumen semanal de cursos y pólizas de los afiliados. El detalle completo está en el archivo Excel adjunto.</p>
    <table width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f8fafc; border:1px solid #e5e7eb; border-radius:12px; overflow:hidden; margin-bottom:20px;">
        @include('emails.habilitation.partials-row', ['label' => 'Vencidos', 'value' => $summary['expired']])
        @include('emails.habilitation.partials-row', ['label' => 'Vencen en los próximos 30 días', 'value' => $summary['upcoming']])
        @include('emails.habilitation.partials-row', ['label' => 'Afiliados con cursos obligatorios pendientes', 'value' => $summary['pending_requirements'] ?? 0])
        @include('emails.habilitation.partials-row', ['label' => 'Documentos pendientes de revisión', 'value' => $summary['pending_review']])
        @include('emails.habilitation.partials-row', ['label' => 'Aprobados sin exportar a ProSanet', 'value' => $summary['pending_export']])
    </table>
@endsection
