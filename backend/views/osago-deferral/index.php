<?php

use common\models\OsagoDeferral;
use common\models\Police;
use yii\grid\GridView;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $dataProvider */
/** @var string|null $status */
/** @var array<int,int> $counts */
/** @var int $currentProvider */

$this->title = 'Kechiktirilgan arizalar';
$this->params['breadcrumbs'][] = $this->title;

$statusNames = OsagoDeferral::statusNames();
$providers = Police::getProviderList();
$statusColors = [
    OsagoDeferral::STATUS_OFFERED => 'secondary',
    OsagoDeferral::STATUS_ACCEPTED => 'yellow',
    OsagoDeferral::STATUS_DECLINED => 'secondary',
    OsagoDeferral::STATUS_EXPIRED => 'secondary',
    OsagoDeferral::STATUS_PROCESSING => 'blue',
    OsagoDeferral::STATUS_DONE => 'green',
    OsagoDeferral::STATUS_FAILED => 'red',
    OsagoDeferral::STATUS_CANCELLED => 'secondary',
];
$accepted = (int)($counts[OsagoDeferral::STATUS_ACCEPTED] ?? 0);
?>
<div class="osago-deferral-index">

    <div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
        <?= Html::a('Hammasi', ['index'], ['class' => 'btn btn-sm ' . ($status === null || $status === '' ? 'btn-primary' : 'btn-outline-primary')]) ?>
        <?php foreach ($statusNames as $code => $name): ?>
            <?= Html::a(
                Html::encode($name) . ' <span class="badge bg-' . $statusColors[$code] . '-lt ms-1">' . (int)($counts[$code] ?? 0) . '</span>',
                ['index', 'status' => $code],
                ['class' => 'btn btn-sm ' . ((string)$status === (string)$code ? 'btn-primary' : 'btn-outline-primary')]
            ) ?>
        <?php endforeach; ?>

        <div class="ms-auto">
            <?= Html::a(
                "<i class=\"ti ti-player-play me-1\"></i>Barcha kutayotganlarni navbatga qo'yish ({$accepted}) → " . Html::encode($providers[$currentProvider] ?? $currentProvider),
                ['dispatch-all'],
                [
                    'class' => 'btn btn-success' . ($accepted ? '' : ' disabled'),
                    'data-method' => 'post',
                    'data-confirm' => "{$accepted} ta ariza joriy provayder navbatiga (oralarida 1 daqiqa) qo'yilsinmi? Tizim holatini oldin tekshiring.",
                ]
            ) ?>
        </div>
    </div>

    <div class="text-muted small mb-2">
        "Kutmoqda" arizalarni <code>php yii health/check</code> (har 5 daqiqada) GAI, IIB va joriy sug'urta kompaniyasi
        "yaxshi" holatga o'tganda avtomatik navbatga qo'yadi — bir vaqtda ko'pi bilan
        <?= \backend\component\insurance\OsagoDeferralService::DISPATCH_BATCH ?> ta, oralarida 1 daqiqa
        (o'chirish: <code>console/config/params-local.php</code> → <code>'osago' => ['autoDispatchDeferred' => false]</code>).
        Javobsiz taklif <?= \backend\component\insurance\OsagoDeferralService::OFFER_TTL_HOURS ?> soatda,
        <?= \backend\component\insurance\OsagoDeferralService::ACCEPTED_TTL_DAYS ?> kun yaratilmagan ariza esa yopiladi.
    </div>

    <?= GridView::widget([
        'dataProvider' => $dataProvider,
        'columns' => [
            'id',
            [
                'attribute' => 'status',
                'format' => 'raw',
                'value' => fn(OsagoDeferral $m) => '<span class="badge bg-' . $statusColors[(int)$m->status] . '-lt">' . Html::encode($statusNames[(int)$m->status] ?? $m->status) . '</span>',
            ],
            'chat_id',
            [
                'label' => 'Avto',
                'value' => fn(OsagoDeferral $m) => $m->getApplicationArray()['plateNumber'] ?? '',
            ],
            [
                'label' => 'Boshlanish',
                'value' => fn(OsagoDeferral $m) => substr((string)($m->getApplicationArray()['startAtIso'] ?? ''), 0, 10),
            ],
            [
                'attribute' => 'failed_provider',
                'value' => fn(OsagoDeferral $m) => $providers[(int)$m->failed_provider] ?? $m->failed_provider,
            ],
            'attempts',
            [
                'attribute' => 'last_error',
                'contentOptions' => ['class' => 'small text-muted', 'style' => 'max-width: 320px; white-space: normal'],
                'value' => fn(OsagoDeferral $m) => mb_substr((string)$m->last_error, 0, 200),
            ],
            [
                'attribute' => 'police_id',
                'format' => 'raw',
                'value' => fn(OsagoDeferral $m) => $m->police_id ? Html::a('#' . $m->police_id, ['/police/view', 'id' => $m->police_id]) : '',
            ],
            'created_at',
            'answered_at',
            'done_at',
            [
                'label' => '',
                'format' => 'raw',
                'value' => function (OsagoDeferral $m) use ($providers) {
                    $buttons = [];
                    if ((int)$m->status === OsagoDeferral::STATUS_ACCEPTED) {
                        foreach ([Police::PROVIDER_GROSS, Police::PROVIDER_UZBEKINVEST] as $p) {
                            $buttons[] = Html::a('▶ ' . Html::encode($providers[$p]), ['dispatch', 'id' => $m->id, 'provider' => $p], [
                                'class' => 'btn btn-sm btn-outline-success',
                                'data-method' => 'post',
                                'data-confirm' => "#{$m->id} ni {$providers[$p]} navbatiga qo'yilsinmi?",
                            ]);
                        }
                    }
                    if (in_array((int)$m->status, [OsagoDeferral::STATUS_OFFERED, OsagoDeferral::STATUS_ACCEPTED, OsagoDeferral::STATUS_EXPIRED], true)) {
                        $buttons[] = Html::a('Bekor', ['cancel', 'id' => $m->id], [
                            'class' => 'btn btn-sm btn-outline-danger',
                            'data-method' => 'post',
                            'data-confirm' => "#{$m->id} bekor qilinsinmi? Rozi bo'lgan foydalanuvchiga xabar yuboriladi.",
                        ]);
                    }

                    return '<div class="d-flex gap-1">' . implode('', $buttons) . '</div>';
                },
            ],
        ],
    ]) ?>
</div>
