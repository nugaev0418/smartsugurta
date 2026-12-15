<?php

$localParams = file_exists(__DIR__ . '/params-local.php')
    ? require __DIR__ . '/params-local.php'
    : [];

return array_merge([
    'adminEmail' => 'admin@example.com',
    // Log kanali (masalan '-1001234567890'); params-local.php da beriladi. null bo'lsa loglar adminga boradi.
    'logChannelId' => null,
    // boshqa umumiy params...
    // EAI akkaunt-sessiyasi (ixtiyoriy): 'eai' => ['verifySsl' => true, 'timeout' => 30]
], $localParams);