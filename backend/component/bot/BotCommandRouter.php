<?php

namespace backend\component\bot;

use backend\component\bot\stage\AdminStageHandler;
use backend\component\insurance\JobRetryService;
use backend\component\insurance\OsagoDeferralService;
use backend\component\bot\stage\LangStageHandler;
use backend\component\bot\stage\MainMenuStageHandler;
use backend\component\bot\stage\MyVehiclesStageHandler;
use backend\component\bot\stage\PhoneStageHandler;
use backend\component\bot\stage\WalletStageHandler;
use common\models\Setting;
use common\models\Text;

/**
 * BotController::actionStart()'s old outer switch($this->text): global
 * commands that work regardless of the user's current FSM page (Cancel/
 * Main menu/Wallet/Support/Referral/Prices/Language/admin buttons), plus
 * the OSAGO/Wallet maintenance gates. route() returns true when the text
 * matched one of these commands — the caller must then skip the page-based
 * dispatch entirely, exactly like the original switch's implicit
 * fallthrough-to-default boundary.
 */
class BotCommandRouter
{
    public function __construct(
        private LangStageHandler $langStage,
        private MainMenuStageHandler $mainMenu,
        private PhoneStageHandler $phoneStage,
        private WalletStageHandler $walletStage,
        private AdminStageHandler $adminStage,
        private MyVehiclesStageHandler $myVehiclesStage,
        private JobRetryService $jobRetry,
        private OsagoDeferralService $deferrals
    ) {
    }

    public function route(BotContext $ctx): bool
    {
        if (!is_string($ctx->text) || $ctx->text === '') {
            return false;
        }

        // Admin tugmasi: muvaffaqiyatsiz polisa job'ini qayta urinishga yuborish ("jobretry:<id>:<provayder|0>")
        if (str_starts_with($ctx->text, JobRetryService::CALLBACK_PREFIX)) {
            $this->handleJobRetry($ctx);
            return true;
        }

        // Foydalanuvchi tugmasi: kechiktirish taklifiga javob ("defer:<id>:1|0")
        if (str_starts_with($ctx->text, OsagoDeferralService::CALLBACK_PREFIX)) {
            $this->handleDeferralAnswer($ctx);
            return true;
        }

        switch ($ctx->text) {
            case '/start':
                if ($ctx->lang) {
                    $this->mainMenu->show($ctx);
                } else {
                    $this->langStage->show($ctx);
                }
                return true;
            case $ctx->getMText('Cancel'):
                $this->mainMenu->show($ctx);
                return true;
            case $ctx->getMText('Main menu'):
                $this->mainMenu->show($ctx);
                return true;
            case $ctx->getMText('Language selection'):
                $this->changeLang($ctx);
                return true;
            case $ctx->getMText("BEGIN OSAGO BUTTON"):
                if (!Setting::getPoliceStatus()) {
                    $lang   = $ctx->lang ?: 'uz';
                    $record = Text::findOne(['keyword' => 'police_maintenance']);
                    $msg    = ($record && $record->$lang)
                        ? $record->$lang
                        : "Hozirda sug'urta yaratish qismida texnik ishlar qilinmoqda, iltimos keyinroq urinib ko'ring.";
                    $ctx->sendMessage($msg);
                    return true;
                }
                $this->clearDatas($ctx);
                $this->phoneStage->show($ctx);
                return true;
            case $ctx->getMText("Wallet"):
                if ($this->walletStage->isPaymentMaintenance($ctx)) {
                    return true;
                }
                $this->walletStage->showWallet($ctx);
                return true;
            case $ctx->getMText("Support"):
                $this->mainMenu->showSupport($ctx);
                return true;
            case $ctx->getMText("Referral system"):
                $this->mainMenu->showReferral($ctx);
                return true;
            case $ctx->getMText("Prices"):
                $this->mainMenu->showPrices($ctx);
                return true;
            case "⚙️ Admin panel":
                if ($ctx->isAdmin()) $this->adminStage->showAdmin($ctx);
                return true;
            case "📢 Xabar yuborish":
                if ($ctx->isAdmin()) $this->adminStage->showBroadcastWait($ctx);
                return true;
            case $ctx->getMText('My vehicles menu button'):
                if (Setting::getMyVehiclesStatus()) $this->myVehiclesStage->show($ctx);
                return true;
            default:
                return false;
        }
    }

    private function handleJobRetry(BotContext $ctx): void
    {
        if (!$ctx->isAdmin() || !preg_match('/^jobretry:(\d+):(\d+)$/', $ctx->text, $m)) {
            return;
        }

        $result = $this->jobRetry->decide((int)$m[1], (int)$m[2]);

        try {
            $ctx->telegram->answerCallbackQuery(['callback_query_id' => $ctx->telegram->Callback_ID(), 'text' => mb_substr($result, 0, 150)]);
            // Tugmalarni olib tashlaymiz: ikkinchi marta bosilmasin
            $ctx->telegram->editMessageReplyMarkup([
                'chat_id' => $ctx->chat_id,
                'message_id' => $ctx->telegram->MessageID(),
                'reply_markup' => $ctx->telegram->buildInlineKeyBoard([]),
            ]);
        } catch (\Throwable $e) {
            \Yii::warning('jobretry callback javobi: ' . $e->getMessage(), 'uzbekinvest');
        }

        $ctx->sendMessage($result);
    }

    private function handleDeferralAnswer(BotContext $ctx): void
    {
        if (!preg_match('/^defer:(\d+):([01])$/', $ctx->text, $m)) {
            return;
        }

        $result = $this->deferrals->answer((int)$m[1], (int)$ctx->chat_id, $m[2] === '1');

        try {
            $ctx->telegram->answerCallbackQuery(['callback_query_id' => $ctx->telegram->Callback_ID()]);
            // Tugmalarni olib tashlaymiz: ikkinchi marta bosilmasin
            $ctx->telegram->editMessageReplyMarkup([
                'chat_id' => $ctx->chat_id,
                'message_id' => $ctx->telegram->MessageID(),
                'reply_markup' => $ctx->telegram->buildInlineKeyBoard([]),
            ]);
        } catch (\Throwable $e) {
            \Yii::warning('defer callback javobi: ' . $e->getMessage(), 'deferral');
        }

        $ctx->sendMessage($result);
    }

    private function changeLang(BotContext $ctx): void
    {
        switch ($ctx->lang){
            case 'uz': $ctx->lang = 'ru'; break;
            case 'ru': $ctx->lang = 'uz'; break;
        }
        $this->mainMenu->show($ctx);
    }

    private function clearDatas(BotContext $ctx): void
    {
        $ctx->drivers = '';
        $ctx->pendingDriver = '';
        $ctx->phone = '';
        $ctx->ownerData = '';
        $ctx->lisenceNumber = '';
        $ctx->texPassSeria = '';
        $ctx->texPassNumber = '';
        $ctx->vehicleData = '';
        $ctx->driverRestriction = '';
        $ctx->policeSeason = '';
        $ctx->startAt = '';
        $ctx->paymentType = '';
    }
}
