<?php

namespace backend\component\insurance;

use backend\component\LogChannel;
use backend\queue\EaiOsagoJob;
use backend\queue\GrossOsagoJob;
use backend\queue\UzbekInvestOsagoJob;
use common\models\Botuser;
use common\models\Police;
use common\models\EaiSession;
use common\models\Setting;
use Yii;

/**
 * Arizani provayderning navbatiga qo'yadi: Toshkent (01/10) raqamlari — yoqilgan va EAI sessiyasi faol bo'lsa —
 * EAI akkaunt navbatiga (eaiQueue; muvaffaqiyatsiz bo'lsa job o'zi admin tanlagan provayderga o'tkazadi),
 * qolgani Setting::getOsagoProvider() (Gross | Uzbekinvest). Shared by BotController's ConfirmStageHandler
 * and WebAppController::actionSubmit() so the branch is written once.
 *
 * Eski sinxron "promo-kodli to'g'ridan-to'g'ri EAI" yo'li olib tashlangan.
 */
class OsagoSubmissionService
{
    public function __construct(
        private OsagoRequestBuilder $builder
    ) {
    }

    /**
     * Arizani berilgan provayderning navbatiga qo'yadi (EAI, Gross yoki Uzbekinvest) va job id qaytaradi.
     * submit() (tanlangan provayder) va JobRetryService (admin qayta urinishda provayderni o'zi
     * tanlaydi) ikkalasi ham shu yerdan foydalanadi.
     *
     * $deferralId — ariza OsagoDeferral'ga bog'langan bo'lsa (operator qayta urinishi yoki
     * kechiktirilgan arizaning avto-navbati), job uni olib yuradi: dublikatdan himoya uchun.
     */
    public function queueForProvider(OsagoApplicationData $data, Botuser $botuser, int $provider, ?int $deferralId = null, int $delaySeconds = 0): mixed
    {
        $eaiPayload = $this->builder->buildEaiPayload($data);

        if ($provider === Police::PROVIDER_EAI) {
            $queue = Yii::$app->eaiQueue;
            $job = new EaiOsagoJob([
                'policyDataEAI' => $eaiPayload,
                'chat_id' => $botuser->chat_id,
                'applicationData' => (array)$data,
                'deferral_id' => $deferralId,
            ]);
        } elseif ($provider === Police::PROVIDER_UZBEKINVEST) {
            $queue = Yii::$app->uzbekInvestQueue;
            $job = new UzbekInvestOsagoJob([
                'policyData' => $this->builder->buildUzbekinvestPayload($data),
                'policyDataEAI' => $eaiPayload,
                'chat_id' => $botuser->chat_id,
                'applicationData' => (array)$data,
                'deferral_id' => $deferralId,
            ]);
        } else {
            $queue = Yii::$app->grossQueue;
            $job = new GrossOsagoJob([
                'policyDataGross' => $this->builder->buildGrossPayload($data),
                'policyDataEAI' => $eaiPayload,
                'chat_id' => $botuser->chat_id,
                'applicationData' => (array)$data,
                'deferral_id' => $deferralId,
            ]);
        }

        return $delaySeconds > 0 ? $queue->delay($delaySeconds)->push($job) : $queue->push($job);
    }

    public function submit(OsagoApplicationData $data, Botuser $botuser): OsagoSubmissionResult
    {
        if ($this->shouldUseEai($data)) {
            return OsagoSubmissionResult::eai($this->queueForProvider($data, $botuser, Police::PROVIDER_EAI));
        }

        // Provayder admin paneldan tanlanadi (Setting::getOsagoProvider(), standart Gross).
        $provider = Setting::getOsagoProvider();
        if ($provider === Police::PROVIDER_UZBEKINVEST && Setting::isUzbekinvestPaused()) {
            // Pauzada bot Uzbekinvest'ga kirmaydi: ariza yo'qolmasligi uchun Gross'ga yo'naltiriladi.
            $provider = Police::PROVIDER_GROSS;
            LogChannel::send("⏸ Uzbekinvest pauzada: ariza Gross'ga yo'naltirildi (chat {$botuser->chat_id}, {$data->plateNumber}).");
        }
        $jobId = $this->queueForProvider($data, $botuser, $provider);

        return $provider === Police::PROVIDER_UZBEKINVEST
            ? OsagoSubmissionResult::uzbekinvest($jobId)
            : OsagoSubmissionResult::gross($jobId);
    }

    /** Toshkent (01/10) raqami + admin yoqqan + EAI sessiyasi faol. Sessiya o'lik bo'lsa eski yo'l (arizalar to'xtamasin). */
    public function shouldUseEai(OsagoApplicationData $data): bool
    {
        return $this->builder->isTashkentPlate($data->plateNumber)
            && Setting::isEaiTashkentEnabled()
            && EaiSession::isActive();
    }
}
