<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Salida a producción
    |--------------------------------------------------------------------------
    |
    | Inicio del período cuando no se pasa --from. Evita que registros con
    | fechas históricas (por ejemplo eventos antiguos cargados a la galería
    | de bienestar) estiren la serie y distorsionen el crecimiento.
    | Primer mes con uso real en producción: noviembre de 2025.
    |
    */

    'launch_date' => '2025-11-01',

    /*
    |--------------------------------------------------------------------------
    | Inversión en la plataforma (COP)
    |--------------------------------------------------------------------------
    |
    | Se usa para calcular el retorno de la inversión del reporte de impacto
    | anual (php artisan metrics:annual-impact). Se puede reemplazar al correr
    | el comando con --investment=.
    |
    */

    'investment' => [
        ['label' => 'Desarrollo inicial', 'amount_cop' => 36_000_000],
        ['label' => 'Funcionalidades adicionales', 'amount_cop' => 10_000_000],
    ],

    /*
    |--------------------------------------------------------------------------
    | Escenario de tiempo ahorrado (opcional)
    |--------------------------------------------------------------------------
    |
    | Apagado por defecto: el reporte se basa solo en datos medidos. Solo se
    | enciende (--estimate-savings) si ProSalud tiene tiempos reales del
    | proceso manual; entonces se usan time_savings y hourly_cost_cop.
    |
    */

    'estimate_time_savings' => false,

    'hourly_cost_cop' => null,

    /*
    |--------------------------------------------------------------------------
    | Base total de afiliados
    |--------------------------------------------------------------------------
    |
    | Para calcular qué porcentaje de los afiliados usó la plataforma. Los
    | afiliados viven en ProSaNet, no en esta base de datos. Valor aproximado
    | a diciembre de 2026; se puede reemplazar con --affiliate-base=.
    |
    */

    'affiliate_base' => 1_500,

    /*
    |--------------------------------------------------------------------------
    | Horario laboral
    |--------------------------------------------------------------------------
    |
    | Lo que ocurre fuera de este horario (o en fin de semana) cuenta como
    | trámite hecho "fuera del horario de oficina".
    |
    */

    'business_hours' => [
        'start_hour' => 8,
        'end_hour' => 18,
    ],

    'hours_per_workday' => 8,

    'hours_per_fte_month' => 160,

    /*
    |--------------------------------------------------------------------------
    | Supuestos de tiempo ahorrado por proceso
    |--------------------------------------------------------------------------
    |
    | Solo se usan con --estimate-savings. Los conteos (metric) siempre se
    | reportan, porque son el número de trámites digitales medidos.
    |
    | metric: ruta (con puntos) al conteo dentro del reporte.
    | monthly_metric: ruta a la serie mensual equivalente, si existe.
    | manual_minutes / digital_minutes: minutos que toma el proceso sin y con
    | la plataforma. Son estimaciones que deben validarse con ProSalud.
    |
    */

    'time_savings' => [
        [
            'key' => 'certificados_automaticos',
            'label' => 'Certificado de convenio generado automáticamente',
            'metric' => 'certificates.total',
            'monthly_metric' => 'certificates.by_month',
            'manual_minutes' => 20,
            'digital_minutes' => 0,
            'assumption' => 'Un funcionario busca la información, redacta, firma y envía el certificado.',
        ],
        [
            'key' => 'solicitudes_en_linea',
            'label' => 'Solicitud radicada y respondida en línea',
            'metric' => 'requests.total',
            'monthly_metric' => 'requests.by_month',
            'manual_minutes' => 15,
            'digital_minutes' => 5,
            'assumption' => 'Radicar en papel o correo, digitar, archivar y responder por otro canal.',
        ],
        [
            'key' => 'convenios_firmados',
            'label' => 'Convenio firmado digitalmente por el afiliado',
            'metric' => 'convenios.totals.signed_by_affiliate',
            'monthly_metric' => 'convenios.funnel_by_month.signed_by_affiliate',
            'manual_minutes' => 30,
            'digital_minutes' => 2,
            'assumption' => 'Imprimir, entregar o enviar, recoger la firma, escanear y archivar cada convenio.',
        ],
        [
            'key' => 'firma_presidente',
            'label' => 'Firma del presidente aplicada en lote',
            'metric' => 'convenios.totals.president_signed',
            'monthly_metric' => 'convenios.funnel_by_month.president_signed',
            'manual_minutes' => 2,
            'digital_minutes' => 0.1,
            'assumption' => 'Firmar a mano cada convenio frente a aprobar un lote.',
        ],
        [
            'key' => 'entregas_sst',
            'label' => 'Entrega o devolución de dotación/EPP con firma digital',
            'metric' => 'sst.total_movements',
            'monthly_metric' => 'sst.by_month',
            'manual_minutes' => 10,
            'digital_minutes' => 4,
            'assumption' => 'Planilla en papel, firma, digitación posterior y archivo.',
        ],
        [
            'key' => 'entregas_bienestar',
            'label' => 'Entrega de bienestar registrada en la plataforma',
            'metric' => 'wellness_deliveries.total',
            'monthly_metric' => 'wellness_deliveries.by_month',
            'manual_minutes' => 8,
            'digital_minutes' => 3,
            'assumption' => 'Verificar el listado, registrar la entrega en papel y consolidarla en Excel.',
        ],
        [
            'key' => 'encuestas_sociodemograficas',
            'label' => 'Encuesta sociodemográfica diligenciada en línea',
            'metric' => 'surveys.socio_demographic.total',
            'monthly_metric' => 'surveys.socio_demographic.by_month',
            'manual_minutes' => 15,
            'digital_minutes' => 0,
            'assumption' => 'Digitar una encuesta en papel.',
        ],
        [
            'key' => 'encuestas_vacunacion',
            'label' => 'Encuesta de vacunación diligenciada en línea',
            'metric' => 'surveys.vaccination.total',
            'monthly_metric' => 'surveys.vaccination.by_month',
            'manual_minutes' => 10,
            'digital_minutes' => 0,
            'assumption' => 'Digitar una encuesta en papel.',
        ],
        [
            'key' => 'votos_electronicos',
            'label' => 'Voto electrónico de delegados',
            'metric' => 'elections.total_votes',
            'monthly_metric' => 'elections.by_month',
            'manual_minutes' => 3,
            'digital_minutes' => 0,
            'assumption' => 'Tarjetón, urna y escrutinio manual por voto.',
        ],
        [
            'key' => 'asistencia_asamblea',
            'label' => 'Registro de asistencia y votos en asamblea',
            'metric' => 'assemblies.totals.attendances',
            'monthly_metric' => 'assemblies.attendances_by_month',
            'manual_minutes' => 3,
            'digital_minutes' => 0.5,
            'assumption' => 'Planilla de asistencia y conteo manual de votos.',
        ],
        [
            'key' => 'preguntas_chatbot',
            'label' => 'Pregunta resuelta por el chatbot',
            'metric' => 'chatbot.total_questions',
            'monthly_metric' => 'chatbot.by_month',
            'manual_minutes' => 5,
            'digital_minutes' => 0,
            'assumption' => 'Atención telefónica o por chat de un funcionario.',
        ],
    ],

];
