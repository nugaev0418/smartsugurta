<?php

// Docker uchun. debug/gii ataylab yoqilmagan: ilova ngrok orqali internetga ochiladi.
return [
    'components' => [
        'request' => [
            'cookieValidationKey' => getenv('COOKIE_VALIDATION_KEY'),
        ],
    ],
];
