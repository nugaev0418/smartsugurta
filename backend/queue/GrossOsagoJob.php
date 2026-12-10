<?php

namespace backend\queue;

use backend\component\EuroAsiaService;
use backend\component\insurance\InsuranceRecordPersister;
use backend\component\insurance\JobRetryService;
use backend\component\insurance\OsagoDeferralService;
use backend\component\LogChannel;
use backend\gross\GrossOsago;
use backend\models\EuroAsia;
use common\models\Botuser;
use common\models\GrossApiLog;
use common\models\Police;
use common\models\SeasonalInsurance;
use common\models\Text;
use Yii;
use yii\base\BaseObject;
use yii\queue\RetryableJobInterface;

class GrossOsagoJob extends BaseObject implements RetryableJobInterface
{
    public array  $policyDataGross = [];
    public array  $policyDataEAI   = [];
    public array  $applicationData = [];
    public int    $chatId          = 0;
    public int    $maxAttempts     = 3;
    public int    $retryDelay      = 10;
    public int    $maxRounds       = 2;
    public int    $roundDelay      = 40;
    /** OsagoDeferral id — operator qayta urinishi yoki kechiktirilgan arizaning avto-navbati. */
    public ?int   $deferralId      = null;
    private ?string $lastError     = null;

    public function __construct(array $data)
    {
        $this->policyDataGross = $data['policyDataGross'];
        $this->policyDataEAI   = $data['policyDataEAI'];
        $this->applicationData = $data['applicationData'] ?? [];
        $this->chatId          = (int) $data['chat_id'];
        $this->deferralId      = isset($data['deferral_id']) ? (int) $data['deferral_id'] : null;
    }

    /**
     * yii2-queue'da ttr — shunchaki rezervatsiya muddati emas, ish
     * jarayonini MAJBURAN o'ldirish vaqti ham (cli/Command.php: isolate
     * rejimida `new Process(..., $ttr)` — Symfony Process'ning timeout'i).
     * Standart 300s bu ishning o'z budjetidan kichik: 2 tsikl × 3 urinish,
     * orasida 10/40s kutish, ustiga har bir ichki API qadami 10 martagacha
     * 2-8s kutib qayta so'raydi. Shu sababli ish o'rtasida uzilib,
     * navbatdan jimgina o'chirilardi.
     */
    public function getTtr(): int
    {
        return 3600;
    }

    /**
     * Uzilgan ish QAYTA BAJARILMAYDI — polisa allaqachon yaratilgan
     * bo'lishi mumkin, qayta bajarish dublikat polisa va ikkinchi to'lov
     * havolasiga olib keladi. Bu yerda `true` faqat ishni ikkinchi marta
     * rezerv qilinishiga ruxsat berish uchun: haqiqiy bajarilishni
     * QueueInterruptionNotifier EVENT_BEFORE_EXEC'da to'xtatadi va adminga
     * xabar yuboradi. Agar darhol `false` qaytarilsa, yii2-queue ishni
     * hech qanday event ishga tushirmasdan jimgina o'chiradi.
     */
    public function canRetry($attempt, $error): bool
    {
        return $attempt < 2;
    }

    public function execute($queue): void
    {
        // Ariza allaqachon yaratilgan (masalan, operator qayta urinishi orqali) yoki bekor qilingan.
        if ((new OsagoDeferralService())->isClosed($this->deferralId)) {
            $this->sendMessageAdmin("ℹ️ GrossOsagoJob: kechiktirilgan ariza #{$this->deferralId} allaqachon yopilgan — o'tkazib yuborildi.");
            return;
        }

        for ($round = 1; $round <= $this->maxRounds; $round++) {
            Yii::info("GrossOsagoJob (pid: " . getmypid() . ") - {$round}/{$this->maxRounds}-tsikl boshlandi", 'gross');

            if ($this->tryGross()) {
                return;
            }

            $this->sendMessageAdmin("⚠️ Gross {$this->maxAttempts} marta muvaffaqiyatsiz ({$round}/{$this->maxRounds}-tsikl).");

//            if ($this->tryEuroAsia()) {
//                return;
//            }

            if ($round < $this->maxRounds) {
                $this->sendMessageAdmin("🔁 {$round}/{$this->maxRounds}-tsikl: Gross muvaffaqiyatsiz. {$this->roundDelay}s dan keyin butun tsikl qayta boshlanadi...");
                sleep($this->roundDelay);
            }
        }

        Yii::error("GrossOsagoJob: {$this->maxRounds} to'liq tsikldan so'ng ham muvaffaqiyatsiz (chatId: {$this->chatId})", 'gross');
        $this->sendMessageAdmin("🆘 GrossOsagoJob: {$this->maxRounds} to'liq tsikldan so'ng ham muvaffaqiyatsiz! Qo'lda tekshiruv talab qilinadi.");

        // Admin online bo'lsa unga qayta urinish taklif qilinadi (foydalanuvchi kutadi);
        // aks holda foydalanuvchiga darhol uzilish xabari yuboriladi.
        $offered = (new JobRetryService())->offerRetry(
            $this->applicationData,
            $this->chatId,
            Police::PROVIDER_GROSS,
            (string)$this->lastError,
            'grossQueue',
            $this->deferralId
        );
        if (!$offered) {
            $this->sendMessage($this->chatId, JobRetryService::userFailureMessage());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // GROSS
    // ─────────────────────────────────────────────────────────────────────────

    private function tryGross(): bool
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            try {
                Yii::info("Gross urinish {$attempt}/{$this->maxAttempts}", 'gross');

                $service = GrossOsago::fromParams($this->chatId);

                $result = $service->run($this->policyDataGross);

                Yii::info("Gross muvaffaqiyatli: " . json_encode($result), 'gross');
                $this->sendMessageAdmin(
                    "✅ Gross muvaffaqiyatli (urinish {$attempt}/{$this->maxAttempts}):\n"
                    . json_encode($result, JSON_PRETTY_PRINT)
                );


                $botuser = Botuser::find()->where(['chat_id' => $this->chatId])->one();
                if (!$botuser) {
                    throw new \RuntimeException("Botuser topilmadi (chat_id: {$this->chatId})");
                }

                $season = SeasonalInsurance::find()
                    ->where(['seasonId' => $this->policyDataEAI['seasonalInsuranceId']])
                    ->one();
                if (!$season) {
                    throw new \RuntimeException("SeasonalInsurance topilmadi (seasonId: {$this->policyDataEAI['seasonalInsuranceId']})");
                }

                $police                    = new Police();
                $police->policeId          = $result['uuid'];
                $police->user_id           = $botuser->id;
                $police->startAt           = date('Y-m-d', strtotime($this->policyDataEAI['startAt']));
                $police->paymentLink       = $result['payment_url'];
                $police->paymentId         = 0;
                $police->gateway           = $result['gateway'];
                $police->amount            = $result['premium'];
                $police->driverRestriction = $this->policyDataEAI['driverRestriction'];
                $police->season_id         = $season->id;
                $police->anketa_id         = $result['anketa_id'];
                $police->provider_id       = Police::PROVIDER_GROSS;
                $police->save(false);

                // Polis Gross'da muvaffaqiyatli yaratildi va mahalliy
                // saqlandi — shundan keyingi xatolik (bu yerda yoki
                // pastdagi xabar yuborishda) butun urinishni QAYTADAN
                // boshlamasligi kerak, aks holda pastdagi catch orqali
                // Gross'ga SAME arizani IKKINCHI marta yuborib yuboramiz
                // (haqiqiy ikkinchi polis + takroriy vehicle/owner/driver
                // yozuvlari). Shu sabab bu yerda alohida try/catch.
                try {
                    (new InsuranceRecordPersister())->persist($police, $this->applicationData);
                } catch (\Throwable $persistError) {
                    Yii::error("InsuranceRecordPersister xato (police #{$police->id}): " . $persistError->getMessage(), 'gross');
                    $this->sendMessageAdmin("⚠️ Polis #{$police->id} uchun vehicle/owner/driver saqlanmadi: " . $persistError->getMessage());
                }

                GrossApiLog::updateAll(
                    ['police_id' => $police->id],
                    ['run_id' => basename($result['session_dir'])]
                );

                $fromDeferral = false;
                try {
                    $fromDeferral = (new OsagoDeferralService())->markDone($this->deferralId, $police->id);
                } catch (\Throwable $deferralError) {
                    Yii::error("OsagoDeferral #{$this->deferralId} yopilmadi: " . $deferralError->getMessage(), 'gross');
                }

                $text = $this->getInsuranceReadyPaymentText($botuser, $police, $result);
                if ($fromDeferral) {
                    $text = (new OsagoDeferralService())->text('osago_defer_done_prefix', $this->getUserLang($botuser)) . "\n\n" . $text;
                }

                $this->sendMessageWithPaymentButton($this->chatId, $text, $result['gateway'], $result['payment_url']);


                return true;

            } catch (\Throwable $e) {
                $lastException = $e;

                Yii::warning("Gross urinish {$attempt}/{$this->maxAttempts} xato: " . $e->getMessage(), 'gross');

                if ($attempt < $this->maxAttempts) {
                    $this->sendMessageAdmin(
                        "⚠️ Gross urinish {$attempt}/{$this->maxAttempts} xato:\n"
                        . $e->getMessage()
                        . "\n{$this->retryDelay}s dan keyin qayta uriniladi..."
                    );
                    sleep($this->retryDelay);
                }
            }
        }

        $this->lastError = $lastException->getMessage();
        Yii::error("Gross {$this->maxAttempts} urinishdan so'ng muvaffaqiyatsiz: " . $lastException->getMessage(), 'gross');
        $this->sendMessageAdmin(
            "❌ Gross {$this->maxAttempts} urinishdan so'ng muvaffaqiyatsiz:\n"
            . $lastException->getMessage()
        );

        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // EUROASIA FALLBACK
    // ─────────────────────────────────────────────────────────────────────────

    private function tryEuroAsia(): bool
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            try {
                Yii::info("EuroAsia urinish {$attempt}/{$this->maxAttempts}", 'gross');

                $eai = new EuroAsiaService();
                $dto = $eai->createOsagoDTO($this->policyDataEAI);

                if (!$dto->success) {
                    throw new \RuntimeException("EuroAsia DTO xato: " . ($dto->error ?? "Noma'lum xato"));
                }

                $botuser = Botuser::find()->where(['chat_id' => $this->chatId])->one();
                if (!$botuser) {
                    throw new \RuntimeException("Botuser topilmadi (chat_id: {$this->chatId})");
                }

                $season = SeasonalInsurance::find()
                    ->where(['seasonId' => $this->policyDataEAI['seasonalInsuranceId']])
                    ->one();
                if (!$season) {
                    throw new \RuntimeException("SeasonalInsurance topilmadi (seasonId: {$this->policyDataEAI['seasonalInsuranceId']})");
                }

                $police                    = new Police();
                $police->policeId          = $dto->policyId;
                $police->user_id           = $botuser->id;
                $police->startAt           = date('Y-m-d', strtotime($this->policyDataEAI['startAt']));
                $police->paymentLink       = $dto->paymentLink;
                $police->paymentId         = $dto->paymentId;
                $police->gateway           = $this->policyDataEAI['billingGateway'];
                $police->amount            = 64000;
                $police->driverRestriction = $this->policyDataEAI['driverRestriction'];
                $police->season_id         = $season->id;
                $police->provider_id       = Police::PROVIDER_EAI;
                $police->save(false);

                Yii::info("EuroAsia muvaffaqiyatli: policeId={$dto->policyId}", 'gross');
                $this->sendMessageAdmin(
                    "✅ EuroAsia muvaffaqiyatli (urinish {$attempt}/{$this->maxAttempts}):\n"
                    . "policeId: {$dto->policyId}\n"
                    . "paymentLink: {$dto->paymentLink}"
                );

                $text = sprintf(
                    "ID: %s <b>Sug'urtangiz tayyor! Pastdagi havola orqali o'tib to'lovni amalga oshiring.\n\nВаша страховка готова! Перейдите по ссылке ниже, чтобы произвести оплату.</b> \n<a href='%s'>👉 To'lov / Оплата</a>"
                    ,
                    $police->id,
                    $dto->paymentLink
                );

                $this->sendMessageWithPaymentButton($this->chatId, $text, $this->policyDataEAI['billingGateway'], $dto->paymentLink);

                return true;

            } catch (\Throwable $e) {
                $lastException = $e;

                Yii::warning("EuroAsia urinish {$attempt}/{$this->maxAttempts} xato: " . $e->getMessage(), 'gross');

                if ($attempt < $this->maxAttempts) {
                    $this->sendMessageAdmin(
                        "⚠️ EuroAsia urinish {$attempt}/{$this->maxAttempts} xato:\n"
                        . $e->getMessage()
                        . "\n{$this->retryDelay}s dan keyin qayta uriniladi..."
                    );
                    sleep($this->retryDelay);
                }
            }
        }

        Yii::error("EuroAsia {$this->maxAttempts} urinishdan so'ng muvaffaqiyatsiz: " . $lastException->getMessage(), 'gross');
        $this->sendMessageAdmin(
            "❌ EuroAsia ham {$this->maxAttempts} urinishdan so'ng muvaffaqiyatsiz:\n"
            . $lastException->getMessage()
        );

        return false;
    }

    // ─────────────────────────────────────────────────────────────────────────

    private function getUserLang(Botuser $user): string
    {
        if ($user->data) {
            $data = json_decode($user->data, true);
            return $data['lang'] ?? 'uz';
        }
        return 'uz';
    }

    private function getInsuranceReadyPaymentText(Botuser $user, Police $police, array $result): string
    {
        $lang        = $this->getUserLang($user);
        $record      = Text::findOne(['keyword' => 'insurance_ready_payment']);
        $gatewayName = ucfirst(strtolower($result['gateway']));

        if ($record && $record->$lang) {
            return sprintf($record->$lang, $police->id, $gatewayName, $result['payment_url']);
        }

        return $lang === 'ru'
            ? sprintf(
                "ID: %s <b>Ваша страховка готова! Перейдите по ссылке ниже, чтобы оплатить через %s.</b> \n<a href='%s'>👉 Оплата</a>",
                $police->id, $gatewayName, $result['payment_url']
            )
            : sprintf(
                "ID: %s <b>Sug'urtangiz tayyor! Quyidagi havola orqali %s orqali to'lovni amalga oshiring.</b> \n<a href='%s'>👉 To'lov</a>",
                $police->id, $gatewayName, $result['payment_url']
            );
    }

    private function paymentButtonLabel(string $gateway): string
    {
        return match (strtoupper($gateway)) {
            EuroAsia::GATEWAY_PAYME => "Payme bilan to'lash",
            EuroAsia::GATEWAY_CLICK => "Click bilan to'lash",
            default => ucfirst(strtolower($gateway)) . " bilan to'lash",
        };
    }

    private function sendMessageWithPaymentButton(string $chatId, string $text, string $gateway, string $paymentUrl): void
    {
        $button   = Yii::$app->telegram->buildInlineKeyboardButton($this->paymentButtonLabel($gateway), $paymentUrl);
        $keyboard = Yii::$app->telegram->buildInlineKeyBoard([[$button]]);

        Yii::$app->telegram->sendMessage([
            'chat_id'      => $chatId,
            'text'         => $text,
            'parse_mode'   => 'HTML',
            'reply_markup' => $keyboard,
        ]);
    }

    private function sendMessage(string $chatId, string $text): void
    {
        Yii::$app->telegram->sendMessage([
            'chat_id' => $chatId,
            'text'    => $text,
            'parse_mode' => 'HTML'
        ]);
    }

    /** Job holati logi: log kanaliga (Polis yaratilmadi xabari alohida, JobRetryService orqali adminga boradi). */
    private function sendMessageAdmin(string $text): void
    {
        LogChannel::send($text);
    }
}