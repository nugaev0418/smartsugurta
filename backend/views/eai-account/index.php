<?php

use common\models\EaiSession;
use common\models\Setting;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\EaiSession $session */

$this->title = 'EAI akkaunt';
$this->params['breadcrumbs'][] = $this->title;

$badge = [
    EaiSession::STATUS_NONE => ['secondary', 'Kirilmagan'],
    EaiSession::STATUS_CODE_SENT => ['info', 'Kod yuborildi — kodni kiriting'],
    EaiSession::STATUS_ACTIVE => ['success', 'Faol'],
    EaiSession::STATUS_EXPIRED => ['danger', 'Muddati tugagan — qayta kiring'],
][$session->status] ?? ['secondary', $session->status];
?>
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><i class="ti ti-key me-2"></i>EAI akkaunt sessiyasi</h3>
            </div>
            <div class="card-body">
                <p class="text-secondary">
                    Toshkent (01/10) raqamli avtomobillar EAI akkaunt orqali sug'urtalanadi. Email kiriting, EAI yuborgan
                    tasdiqlash kodini kiriting — sessiya saqlanadi va navbat worker'i undan foydalanadi. EAI muvaffaqiyatsiz
                    bo'lsa ariza avtomatik Gross/Uzbekinvest'ga o'tadi. Yoqish: <?= Html::a('Bot sozlamalari', ['/setting/index']) ?>.
                </p>

                <div class="mb-3">
                    Holat: <span class="badge bg-<?= $badge[0] ?>-lt text-<?= $badge[0] ?>"><?= Html::encode($badge[1]) ?></span>
                    <?php if ($session->login): ?>
                        <span class="text-secondary ms-2"><?= Html::encode($session->login) ?></span>
                    <?php endif; ?>
                    <div class="small text-secondary mt-1">
                        Funksiya: <?= Setting::isEaiTashkentEnabled() ? '<span class="text-success">yoqilgan</span>' : '<span class="text-danger">o\'chirilgan</span>' ?>
                        <?php if ($session->verified_at): ?> · kirilgan: <?= Html::encode($session->verified_at) ?><?php endif; ?>
                        <?php if ($session->last_checked_at): ?> · oxirgi tekshiruv: <?= Html::encode($session->last_checked_at) ?><?php endif; ?>
                    </div>
                    <?php if ($session->last_error): ?>
                        <div class="small text-danger mt-1"><?= Html::encode($session->last_error) ?></div>
                    <?php endif; ?>
                </div>

                <h4 class="text-secondary">1. Kod yuborish</h4>
                <?= Html::beginForm(['send-code'], 'post', ['class' => 'row g-2 mb-4']) ?>
                    <div class="col"><?= Html::textInput('login', $session->login, ['class' => 'form-control', 'placeholder' => 'email', 'type' => 'email', 'required' => true]) ?></div>
                    <div class="col-auto"><?= Html::submitButton('Kod yuborish', ['class' => 'btn btn-primary']) ?></div>
                <?= Html::endForm() ?>

                <h4 class="text-secondary">2. Kodni tasdiqlash</h4>
                <?= Html::beginForm(['verify'], 'post', ['class' => 'row g-2 mb-4']) ?>
                    <div class="col"><?= Html::textInput('code', '', ['class' => 'form-control', 'placeholder' => 'Tasdiqlash kodi', 'autocomplete' => 'off', 'inputmode' => 'numeric', 'required' => true]) ?></div>
                    <div class="col-auto"><?= Html::submitButton('Tasdiqlash', ['class' => 'btn btn-success', 'disabled' => $session->status !== EaiSession::STATUS_CODE_SENT]) ?></div>
                <?= Html::endForm() ?>

                <div class="d-flex gap-2 mb-4">
                    <?= Html::beginForm(['check'], 'post') ?><?= Html::submitButton('Sessiyani tekshirish', ['class' => 'btn btn-outline-primary']) ?><?= Html::endForm() ?>
                    <?= Html::beginForm(['logout'], 'post') ?><?= Html::submitButton('Sessiyani tozalash', ['class' => 'btn btn-outline-danger', 'data-confirm' => 'Sessiya tozalansinmi?']) ?><?= Html::endForm() ?>
                </div>

                <details>
                    <summary class="text-secondary">Qo'shimcha: login server action id</summary>
                    <?= Html::beginForm(['action-id'], 'post', ['class' => 'row g-2 mt-2']) ?>
                        <div class="col"><?= Html::textInput('action_id', $session->action_id, ['class' => 'form-control', 'placeholder' => 'avtomatik topiladi (40 hex)']) ?></div>
                        <div class="col-auto"><?= Html::submitButton('Saqlash', ['class' => 'btn btn-outline-secondary']) ?></div>
                    <?= Html::endForm() ?>
                    <div class="form-text">Faqat avtomatik aniqlash ishlamasa (EAI sayti yangilangan bo'lsa) kerak.</div>
                </details>
            </div>
        </div>
    </div>
</div>
