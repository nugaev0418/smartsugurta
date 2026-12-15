<?php

$params = array_merge(
    require __DIR__ . '/../../common/config/params.php',
    require __DIR__ . '/../../common/config/params-local.php',
    require __DIR__ . '/params.php',
    require __DIR__ . '/params-local.php'
);

return [
    'id' => 'app-console',
    'basePath' => dirname(__DIR__),
    // backend bilan bir xil — aks holda konsol (cron, navbat worker'lari) php.ini
    // standarti (UTC) bilan ishlab, veb yozgan vaqtlardan 5 soat farq qiladi.
    'timeZone' => 'Asia/Tashkent',
    'bootstrap' => [
        'log',
        'paynetQueue',
        'grossQueue',
        'uzbekInvestQueue',
        'eaiQueue',
        'broadcastQueue',
        'erspQueue',
    ],
    'controllerNamespace' => 'console\controllers',
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'controllerMap' => [
        'fixture' => [
            'class' => \yii\console\controllers\FixtureController::class,
            'namespace' => 'common\fixtures',
          ],
    ],
    'components' => [
        'telegram' => [
            'class' => '\common\eleirbag\Telegram',
            'bot_token' => getenv('TELEGRAM_BOT_TOKEN'),
        ],
        'authManager' => [
            'class' => 'yii\rbac\DbManager', // or use
        ],
        'mutex' => \yii\mutex\MysqlMutex::class,
        'paynetQueue' => [
            'class' => \yii\queue\db\Queue::class,
            'channel' => 'paynet',
        ],
        'grossQueue' => [
            'class' => \yii\queue\db\Queue::class,
            'channel' => 'gross',
            // Ish uzilib qolsa (ttr'da o'ldirilsa yoki worker to'xtasa)
            // adminga xabar beradi va qayta bajarilishini to'xtatadi.
            // ttr GrossOsagoJob::getTtr()dan keladi.
            'as interruptionNotifier' => \backend\queue\QueueInterruptionNotifier::class,
        ],
        'uzbekInvestQueue' => [
            'class' => \yii\queue\db\Queue::class,
            'channel' => 'uzbekinvest',
            // grossQueue'dagi kabi: uzilgan ish haqida adminga xabar, qayta bajarilmaydi.
            'as interruptionNotifier' => \backend\queue\QueueInterruptionNotifier::class,
        ],
        'eaiQueue' => [
            'class' => \yii\queue\db\Queue::class,
            'channel' => 'eai',
            // grossQueue'dagi kabi: uzilgan ish haqida adminga xabar, qayta bajarilmaydi.
            'as interruptionNotifier' => \backend\queue\QueueInterruptionNotifier::class,
        ],
        'broadcastQueue' => [
            'class' => \yii\queue\db\Queue::class,
            'channel' => 'broadcast',
        ],
        'erspQueue' => [
            'class' => \yii\queue\db\Queue::class,
            'channel' => 'ersp',
        ],
        'log' => [
            'targets' => [
                [
                    'class' => \yii\log\FileTarget::class,
                    'levels' => ['error', 'warning', 'info'],
                ],
            ],
        ],
    ],
    'params' => $params,
];
