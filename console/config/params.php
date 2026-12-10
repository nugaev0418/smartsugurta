<?php

return [
    'adminEmail' => 'admin@example.com',
    // Log kanali (masalan '-1001234567890'); params-local.php da beriladi. null bo'lsa loglar adminga boradi.
    'logChannelId' => null,
    'osago' => [
        // Kechiktirilgan arizalarni (osago_deferral, foydalanuvchi "tizim tiklanganda yarating" deb rozi
        // bo'lganlar) GAI, IIB va joriy sug'urta kompaniyasi "yaxshi" holatda bo'lganda `php yii health/check`
        // avtomatik navbatga qo'yadi. false — faqat admin paneldan qo'lda (params-local.php da o'zgartiring).
        'autoDispatchDeferred' => true,
    ],
];
