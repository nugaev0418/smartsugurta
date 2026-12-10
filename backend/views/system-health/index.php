<?php

use backend\component\health\HealthEvaluator;
use common\models\SystemHealthCheck;
use common\models\SystemHealthState;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var SystemHealthState[] $states */
/** @var string[] $hours */
/** @var array<string, array<string,int>> $timeline */
/** @var SystemHealthCheck[] $recentChecks */
/** @var int $waitingDeferrals */

$this->title = 'Tizim holati';
$this->params['breadcrumbs'][] = $this->title;

$componentNames = SystemHealthState::componentNames();
$statusNames = SystemHealthState::statusNames();
?>
<div class="system-health-index">

    <?php if ($waitingDeferrals > 0): ?>
        <div class="alert alert-warning">
            🕓 Tizim tiklanishini kutayotgan arizalar: <b><?= $waitingDeferrals ?></b> —
            <?= Html::a("ko'rish", ['/osago-deferral/index', 'status' => \common\models\OsagoDeferral::STATUS_ACCEPTED]) ?>
        </div>
    <?php endif; ?>

    <div class="row row-cards mb-3">
        <?php foreach ($componentNames as $component => $name):
            $state = $states[$component] ?? null;
            $status = $state ? (int)$state->status : SystemHealthState::STATUS_UNKNOWN;
            $color = SystemHealthState::statusColor($status);
        ?>
            <div class="col-md-3">
                <div class="card card-sm">
                    <div class="card-status-top bg-<?= $color ?>"></div>
                    <div class="card-body">
                        <div class="text-muted small"><?= Html::encode($name) ?></div>
                        <div class="fs-3 fw-bold text-<?= $color ?>"><?= Html::encode($statusNames[$status]) ?></div>
                        <?php if ($state && $state->since): ?>
                            <div class="text-muted small"><?= Html::encode($state->since) ?> dan beri</div>
                        <?php endif; ?>
                        <?php if ($state && $state->pending_status !== null): ?>
                            <div class="small text-warning">
                                Tasdiqlanmoqda: <?= Html::encode($statusNames[(int)$state->pending_status]) ?>
                                (<?= (int)$state->pending_count ?>/<?= HealthEvaluator::CONFIRMATIONS ?>)
                            </div>
                        <?php endif; ?>
                        <?php if ($state && $state->last_error && $status !== SystemHealthState::STATUS_OK): ?>
                            <div class="small text-danger mt-1"><?= Html::encode($state->last_error) ?></div>
                        <?php endif; ?>
                        <?php if ($state && $state->last_checked_at): ?>
                            <div class="text-muted small mt-1">Oxirgi tekshiruv: <?= Html::encode($state->last_checked_at) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="card mb-3">
        <div class="card-header"><h3 class="card-title">So'nggi 24 soat (soatlik eng yomon holat)</h3></div>
        <div class="card-body">
            <?php foreach ($componentNames as $component => $name): ?>
                <div class="d-flex align-items-center mb-2">
                    <div style="width: 260px" class="small"><?= Html::encode($name) ?></div>
                    <div class="d-flex flex-fill" style="gap: 2px">
                        <?php foreach ($hours as $hour):
                            $s = $timeline[$component][$hour] ?? null;
                            $bg = $s === null ? 'bg-secondary-lt' : 'bg-' . SystemHealthState::statusColor($s);
                        ?>
                            <div class="flex-fill rounded <?= $bg ?>" style="height: 18px"
                                 title="<?= Html::encode($hour . ' — ' . ($s === null ? "ma'lumot yo'q" : $statusNames[$s])) ?>"></div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="text-muted small mt-2">
                Passiv: so'nggi <?= HealthEvaluator::WINDOW_MINUTES ?> daqiqadagi arizalar (gross_api_log), kamida
                <?= HealthEvaluator::MIN_SAMPLES ?> ta; ≥<?= HealthEvaluator::OK_RATE ?>% — yaxshi,
                &lt;<?= HealthEvaluator::DOWN_RATE ?>% — ishlamayapti. Faol: test so'rovlari.
                Holat ketma-ket <?= HealthEvaluator::CONFIRMATIONS ?> baholashda tasdiqlansa o'zgaradi.
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header"><h3 class="card-title">Oxirgi tekshiruvlar</h3></div>
        <div class="table-responsive">
            <table class="table table-sm table-vcenter card-table">
                <thead>
                <tr>
                    <th>Vaqt</th>
                    <th>Komponent</th>
                    <th>Manba</th>
                    <th>Holat</th>
                    <th>Muvaffaqiyat</th>
                    <th>Vaqt (ms)</th>
                    <th>Xato</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($recentChecks as $check): ?>
                    <tr>
                        <td class="text-nowrap"><?= Html::encode($check->created_at) ?></td>
                        <td><?= Html::encode($componentNames[$check->component] ?? $check->component) ?></td>
                        <td><?= $check->source === SystemHealthCheck::SOURCE_ACTIVE ? 'test' : 'arizalar' ?></td>
                        <td><span class="badge bg-<?= SystemHealthState::statusColor((int)$check->status) ?>-lt"><?= Html::encode($statusNames[(int)$check->status] ?? $check->status) ?></span></td>
                        <td><?= $check->success_rate !== null ? (int)$check->success_rate . '% (' . (int)$check->samples . ')' : '' ?></td>
                        <td><?= $check->latency_ms !== null ? (int)$check->latency_ms : '' ?></td>
                        <td class="small text-muted"><?= Html::encode(mb_substr((string)$check->error, 0, 200)) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$recentChecks): ?>
                    <tr><td colspan="7" class="text-muted">Hali tekshiruv yo'q — <code>php yii health/check</code> ishga tushirilganmi?</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
