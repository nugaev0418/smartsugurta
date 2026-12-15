<?php

namespace backend\queue;

use backend\component\insurance\InsuranceRecordPersister;
use backend\component\insurance\JobRetryService;
use backend\component\insurance\OsagoApplicationData;
use backend\component\insurance\OsagoDeferralService;
use backend\component\insurance\OsagoSubmissionService;
use backend\component\LogChannel;
use backend\eai\EaiOsago;
use backend\eai\EaiSessionExpiredException;
use backend\models\EuroAsia;
use common\models\Botuser;
use common\models\Police;
use common\models\SeasonalInsurance;
use common\models\Setting;
use common\models\Text;
use Yii;
use yii\base\BaseObject;
use yii\queue\RetryableJobInterface;

/**
 * EAI akkaunt-sessiyasi (email + tasdiqlash kodi) orqali polisa yaratadi — faqat Toshkent (01/10) raqamlari.
 * Navbat: eaiQueue (`php yii eai-queue/listen`), faqat BITTA worker.
 *
 * FALLBACK: EAI'da polisa YARATILMAGAN bo'lsa (sessiya o'lgan yoki urinishlar tugagan) ariza darhol admin
 * tanlagan provayderga (Setting::getOsagoProvider(): Gross/Uzbekinvest) o'tkaziladi — foydalanuvchi kutib
 * qolmaydi va xabar olmaydi. Polisa yaratilgandan keyin hech qachon fallback yo'q (dublikat bo'lardi).
 */
class EaiOsagoJob extends BaseObject implements RetryableJobInterface
{
    public array $policyDataEAI   = [];
    public array $applicationData = [];
    public int   $chatId          = 0;
    public int   $maxAttempts     = 2;
    public int   $retryDelay      = 5;
    public ?int  $deferralId      = null;

    public function __construct(array $data)
    {
        $this->policyDataEAI   = $data['policyDataEAI'];
        $this->applicationData = $data['applicationData'] ?? [];
        $this->chatId          = (int) $data['chat_id'];
        $this->deferralId      = isset($data['deferral_id']) ? (int) $data['deferral_id'] : null;
    }

    public function getTtr(): int
    {
        return 900;
    }

    /** Uzilgan ish qayta bajarilmaydi (dublikat polisa xavfi) — QueueInterruptionNotifier adminga xabar beradi. */
    public function canRetry($attempt, $error): bool
    {
        return $attempt < 2;
    }

    public function execute($queue): void
    {
        if ((new OsagoDeferralService())->isClosed($this->deferralId)) {
            LogChannel::send("ℹ️ EaiOsagoJob: kechiktirilgan ariza #{$this->deferralId} allaqachon yopilgan — o'tkazib yuborildi.");
            return;
        }

        $lastError = null;
        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            $runCompleted = false; // true bo'lgach EAI'da polisa yaratilgan: fallback dublikat bo'lardi
            try {
                $botuser = Botuser::find()->where(['chat_id' => $this->chatId])->one();
                if (!$botuser) {
                    throw new \RuntimeException("Botuser topilmadi (chat_id: {$this->chatId})");
                }
                $season = SeasonalInsurance::find()->where(['seasonId' => $this->policyDataEAI['seasonalInsuranceId']])->one();
                if (!$season) {
                    throw new \RuntimeException("SeasonalInsurance topilmadi (seasonId: {$this->policyDataEAI['seasonalInsuranceId']})");
                }

                $result = EaiOsago::fromParams()->run($this->policyDataEAI);
                $runCompleted = true;

                $this->onCreated($botuser, $season, $result);

                return;
            } catch (EaiSessionExpiredException $e) {
                // Kodni odam kiritadi — qayta urinish foydasiz: darhol fallback.
                $lastError = $e->getMessage();
                $this->notifySessionExpiredOnce($lastError);
                break;
            } catch (\Throwable $e) {
                $lastError = $e->getMessage();
                if ($runCompleted) {
                    // Polisa yaratilgan, keyingi qadamda xato: qayta urinmaymiz.
                    Yii::error('EAI: polisa yaratildi, keyingi qadamda xato: ' . $lastError, 'eai');
                    LogChannel::send("🆘 EAI polisasi yaratildi (chat {$this->chatId}), lekin keyingi qadamda xato: {$lastError}. Qo'lda tekshiring.");

                    return;
                }
                Yii::warning("EAI urinish {$attempt}/{$this->maxAttempts} xato: {$lastError}", 'eai');
                if ($attempt < $this->maxAttempts) {
                    sleep($this->retryDelay);
                }
            }
        }

        $this->fallback((string)$lastError);
    }

    /** Polisa yaratildi: Police yozish, persist, kechiktirilgan arizani yopish, foydalanuvchiga to'lov havolasi. */
    private function onCreated(Botuser $botuser, SeasonalInsurance $season, array $result): void
    {
        $gateway = strtoupper((string)($this->policyDataEAI['billingGateway'] ?? EuroAsia::GATEWAY_CLICK));

        $police                    = new Police();
        $police->policeId          = $result['policy_id'];
        $police->user_id           = $botuser->id;
        $police->startAt           = date('Y-m-d', strtotime($this->policyDataEAI['startAt']));
        $police->paymentLink       = $result['payment_link'];
        $police->paymentId         = $result['payment_id'];
        $police->gateway           = $gateway;
        $police->amount            = 0; // PolicePaymentChecker::checkEai() faollashganda yangilaydi
        $police->driverRestriction = $this->policyDataEAI['driverRestriction'] ? 1 : 0;
        $police->season_id         = $season->id;
        $police->provider_id       = Police::PROVIDER_EAI;
        $police->save(false);

        LogChannel::send("✅ EAI akkaunt orqali polisa yaratildi (chat {$this->chatId}, police #{$police->id}, shartnoma {$result['contract_id']}).");

        try {
            (new InsuranceRecordPersister())->persist($police, $this->applicationData);
        } catch (\Throwable $persistError) {
            Yii::error("InsuranceRecordPersister xato (police #{$police->id}): " . $persistError->getMessage(), 'eai');
            LogChannel::send("⚠️ Polis #{$police->id} uchun vehicle/owner/driver saqlanmadi: " . $persistError->getMessage());
        }

        $fromDeferral = false;
        try {
            $fromDeferral = (new OsagoDeferralService())->markDone($this->deferralId, $police->id);
        } catch (\Throwable $deferralError) {
            Yii::error("OsagoDeferral #{$this->deferralId} yopilmadi: " . $deferralError->getMessage(), 'eai');
        }

        try {
            $text = $this->paymentText($botuser, $police, $gateway, $result['payment_link']);
            if ($fromDeferral) {
                $text = (new OsagoDeferralService())->text('osago_defer_done_prefix', $this->userLang($botuser)) . "\n\n" . $text;
            }
            $button   = Yii::$app->telegram->buildInlineKeyboardButton(ucfirst(strtolower($gateway)) . " bilan to'lash", $result['payment_link']);
            Yii::$app->telegram->sendMessage([
                'chat_id'      => $this->chatId,
                'text'         => $text,
                'parse_mode'   => 'HTML',
                'reply_markup' => Yii::$app->telegram->buildInlineKeyBoard([[$button]]),
            ]);
        } catch (\Throwable $notifyError) {
            Yii::error("EAI: foydalanuvchiga xabar yuborilmadi (police #{$police->id}): " . $notifyError->getMessage(), 'eai');
            LogChannel::send("⚠️ Polis #{$police->id} (chat {$this->chatId}) yaratildi, lekin to'lov havolasi yuborilmadi: " . $notifyError->getMessage());
        }
    }

    /** EAI'da polisa yaratilmadi: admin tanlagan provayderga o'tkazadi; u ham bo'lmasa operatorga taklif. */
    private function fallback(string $reason): void
    {
        LogChannel::send("↪️ EAI muvaffaqiyatsiz (chat {$this->chatId}): {$reason}. Ariza boshqa provayderga o'tkazilmoqda.");

        try {
            $botuser = Botuser::find()->where(['chat_id' => $this->chatId])->one();
            if (!$botuser || !$this->applicationData) {
                throw new \RuntimeException('Botuser yoki ariza ma\'lumoti yo\'q');
            }

            $provider = Setting::getOsagoProvider();
            if ($provider === Police::PROVIDER_UZBEKINVEST && Setting::isUzbekinvestPaused()) {
                $provider = Police::PROVIDER_GROSS;
            }
            $jobId = Yii::createObject(OsagoSubmissionService::class)->queueForProvider(
                OsagoApplicationData::fromArray($this->applicationData),
                $botuser,
                $provider,
                $this->deferralId
            );
            LogChannel::send('↪️ Ariza ' . ($provider === Police::PROVIDER_UZBEKINVEST ? 'Uzbekinvest' : 'Gross') . ' navbatiga o\'tdi (job ' . json_encode($jobId) . ').');
        } catch (\Throwable $e) {
            Yii::error('EAI fallback xato: ' . $e->getMessage(), 'eai');
            $offered = (new JobRetryService())->offerRetry(
                $this->applicationData,
                $this->chatId,
                Police::PROVIDER_EAI,
                $reason . ' / fallback: ' . $e->getMessage(),
                'eaiQueue',
                $this->deferralId
            );
            if (!$offered) {
                Yii::$app->telegram->sendMessage(['chat_id' => $this->chatId, 'text' => JobRetryService::userFailureMessage(), 'parse_mode' => 'HTML']);
            }
        }
    }

    /** Sessiya o'lganda adminga 1 soatda bir marta ogohlantirish (har ariza uchun spam bo'lmasin). */
    private function notifySessionExpiredOnce(string $reason): void
    {
        $key = 'eai_session_expired_notified';
        if (Yii::$app->cache->get($key)) {
            return;
        }
        Yii::$app->cache->set($key, 1, 3600);
        LogChannel::send("🔑 EAI sessiyasi tugagan: {$reason}. Admin panel → EAI akkaunt'da qayta kiring. Arizalar boshqa provayderga yo'naltirilmoqda.");
    }

    private function userLang(Botuser $user): string
    {
        if ($user->data) {
            $data = json_decode($user->data, true);
            return $data['lang'] ?? 'uz';
        }
        return 'uz';
    }

    private function paymentText(Botuser $user, Police $police, string $gateway, string $paymentUrl): string
    {
        $lang        = $this->userLang($user);
        $record      = Text::findOne(['keyword' => 'insurance_ready_payment']);
        $gatewayName = ucfirst(strtolower($gateway));

        if ($record && $record->$lang) {
            return sprintf($record->$lang, $police->id, $gatewayName, $paymentUrl);
        }

        return $lang === 'ru'
            ? sprintf("ID: %s <b>Ваша страховка готова! Перейдите по ссылке ниже, чтобы оплатить через %s.</b> \n<a href='%s'>👉 Оплата</a>", $police->id, $gatewayName, $paymentUrl)
            : sprintf("ID: %s <b>Sug'urtangiz tayyor! Quyidagi havola orqali %s orqali to'lovni amalga oshiring.</b> \n<a href='%s'>👉 To'lov</a>", $police->id, $gatewayName, $paymentUrl);
    }
}
