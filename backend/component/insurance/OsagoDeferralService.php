<?php

namespace backend\component\insurance;

use backend\component\LogChannel;
use common\models\Botuser;
use common\models\OsagoDeferral;
use common\models\Police;
use common\models\Setting;
use common\models\SystemHealthState;
use common\models\Text;
use Yii;

/**
 * Kechiktirilgan polisa arizalari.
 *
 * Oqim: polisa job'i (Gross/Uzbekinvest) barcha urinishdan keyin yiqiladi → JobRetryService::offerRetry()
 * offer()ni chaqiradi → foydalanuvchiga "tizim tiklanganda yaratib, to'lov havolasini yuboraylikmi?"
 * taklifi (callback `defer:<id>:1|0`) → answer() → ACCEPTED bo'lsa ariza kutadi → dispatch() uni
 * qayta navbatga qo'yadi (admin paneldan qo'lda yoki tizim tiklanganda avtomatik).
 *
 * Dublikatdan himoya: deferral id job'ga (`deferral_id`) uzatiladi; job muvaffaqiyatida markDone(),
 * job boshida isClosed() tekshiriladi — shuning uchun operator qayta urinishi va avto-navbat bir xil
 * arizani ikki marta yaratmaydi. Barcha holat o'tishlari atomik (status sharti bilan updateAll).
 */
class OsagoDeferralService
{
    public const CALLBACK_PREFIX = 'defer:';

    /**
     * Foydalanuvchiga kechiktirish taklifini yuboradi. Muvaffaqiyatsiz bo'lsa null (chaqiruvchi
     * odatdagi uzilish xabarini yuboradi).
     */
    public function offer(array $applicationData, int $chatId, int $failedProvider, string $reason): ?OsagoDeferral
    {
        if (empty($applicationData['plateNumber'])) {
            return null; // ariza ma'lumoti yo'q (eski job) — qayta yaratib bo'lmaydi
        }

        $deferral = new OsagoDeferral([
            'chat_id' => $chatId,
            'application_data' => json_encode($applicationData, JSON_UNESCAPED_UNICODE),
            'failed_provider' => $failedProvider,
            'status' => OsagoDeferral::STATUS_OFFERED,
            'last_error' => mb_substr($reason, 0, 512),
        ]);

        try {
            if (!$deferral->save(false)) {
                return null;
            }

            $lang = $this->userLang($chatId);
            $response = Yii::$app->telegram->sendMessage([
                'chat_id' => $chatId,
                'text' => $this->text('osago_defer_offer', $lang),
                'parse_mode' => 'HTML',
                'reply_markup' => Yii::$app->telegram->buildInlineKeyBoard([
                    [Yii::$app->telegram->buildInlineKeyboardButton($this->text('osago_defer_btn_yes', $lang), '', self::CALLBACK_PREFIX . $deferral->id . ':1')],
                    [Yii::$app->telegram->buildInlineKeyboardButton($this->text('osago_defer_btn_no', $lang), '', self::CALLBACK_PREFIX . $deferral->id . ':0')],
                ]),
            ]);

            if (empty($response['ok'])) {
                throw new \RuntimeException('Telegram: ' . json_encode($response, JSON_UNESCAPED_UNICODE));
            }

            $messageId = $response['result']['message_id'] ?? null;
            if ($messageId) {
                OsagoDeferral::updateAll(['offer_message_id' => $messageId], ['id' => $deferral->id]);
                $deferral->offer_message_id = $messageId;
            }

            return $deferral;
        } catch (\Throwable $e) {
            Yii::error("OsagoDeferral: taklif yuborilmadi (chat {$chatId}): " . $e->getMessage(), 'deferral');
            if ($deferral->id) {
                OsagoDeferral::updateAll(['status' => OsagoDeferral::STATUS_CANCELLED], ['id' => $deferral->id]);
            }

            return null;
        }
    }

    /**
     * Foydalanuvchi taklif tugmasini bosdi. Foydalanuvchiga ko'rsatiladigan javob matnini qaytaradi.
     */
    public function answer(int $id, int $chatId, bool $accept): string
    {
        $lang = $this->userLang($chatId);
        $deferral = OsagoDeferral::findOne(['id' => $id, 'chat_id' => $chatId]);
        if (!$deferral) {
            return $this->text('osago_defer_failed', $lang);
        }

        $claimed = OsagoDeferral::updateAll([
            'status' => $accept ? OsagoDeferral::STATUS_ACCEPTED : OsagoDeferral::STATUS_DECLINED,
            'answered_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id, 'status' => [OsagoDeferral::STATUS_OFFERED, OsagoDeferral::STATUS_EXPIRED]]);

        if ($claimed === 0) {
            $current = (int)OsagoDeferral::find()->select('status')->where(['id' => $id])->scalar();

            return match ($current) {
                OsagoDeferral::STATUS_DONE => $this->text('osago_defer_already_done', $lang),
                OsagoDeferral::STATUS_DECLINED => $this->text('osago_defer_declined', $lang),
                OsagoDeferral::STATUS_CANCELLED, OsagoDeferral::STATUS_FAILED => $this->text('osago_defer_failed', $lang),
                default => $this->text('osago_defer_accepted', $lang), // ACCEPTED / PROCESSING
            };
        }

        LogChannel::send(($accept ? '🕓 Kechiktirishga rozi' : '✖️ Kechiktirishni rad etdi')
            . " — ariza #{$id}, chat {$chatId}, " . ($deferral->getApplicationArray()['plateNumber'] ?? ''));

        return $this->text($accept ? 'osago_defer_accepted' : 'osago_defer_declined', $lang);
    }

    /**
     * Rozi bo'lgan arizani qayta navbatga qo'yadi. $provider null bo'lsa — joriy provayder
     * (Uzbekinvest pauzada bo'lsa Gross). Natija matnini (admin uchun) qaytaradi.
     */
    public function dispatch(int $id, ?int $provider = null, int $delaySeconds = 0): string
    {
        $provider ??= $this->currentProvider();

        $claimed = OsagoDeferral::updateAll([
            'status' => OsagoDeferral::STATUS_PROCESSING,
            'processed_at' => date('Y-m-d H:i:s'),
        ], ['id' => $id, 'status' => OsagoDeferral::STATUS_ACCEPTED]);
        if ($claimed === 0) {
            return "#{$id}: navbatga qo'yib bo'lmaydi (holati \"rozi\" emas).";
        }

        $deferral = OsagoDeferral::findOne($id);

        try {
            $botuser = Botuser::find()->where(['chat_id' => $deferral->chat_id])->one();
            if (!$botuser) {
                throw new \RuntimeException("Botuser topilmadi (chat_id: {$deferral->chat_id})");
            }

            $values = self::refreshStartDate($deferral->getApplicationArray(), date('Y-m-d'));
            $jobId = Yii::createObject(OsagoSubmissionService::class)
                ->queueForProvider(OsagoApplicationData::fromArray($values), $botuser, $provider, $id, $delaySeconds);
        } catch (\Throwable $e) {
            Yii::error("OsagoDeferral #{$id} navbatga qo'yilmadi: " . $e->getMessage(), 'deferral');
            OsagoDeferral::updateAll(
                ['status' => OsagoDeferral::STATUS_ACCEPTED, 'last_error' => mb_substr($e->getMessage(), 0, 512)],
                ['id' => $id, 'status' => OsagoDeferral::STATUS_PROCESSING]
            );

            return "⚠️ #{$id}: navbatga qo'yilmadi — " . $e->getMessage();
        }

        return "🔁 #{$id} " . (Police::getProviderList()[$provider] ?? $provider) . ' navbatiga qo\'yildi (job ' . json_encode($jobId) . ').';
    }

    /** Admin bekor qildi (kutayotgan yoki javobsiz arizani). */
    public function cancel(int $id): bool
    {
        $deferral = OsagoDeferral::findOne($id);
        $claimed = OsagoDeferral::updateAll(
            ['status' => OsagoDeferral::STATUS_CANCELLED, 'done_at' => date('Y-m-d H:i:s')],
            ['id' => $id, 'status' => [OsagoDeferral::STATUS_OFFERED, OsagoDeferral::STATUS_ACCEPTED, OsagoDeferral::STATUS_EXPIRED]]
        );
        if ($claimed === 0 || !$deferral) {
            return false;
        }

        $this->removeOfferButtons($deferral);
        if ((int)$deferral->status === OsagoDeferral::STATUS_ACCEPTED) {
            $this->notify((int)$deferral->chat_id, 'osago_defer_cancelled');
        }

        return true;
    }

    /** Job boshida: ariza allaqachon yaratilgan yoki bekor qilingan bo'lsa job hech narsa qilmasligi kerak. */
    public function isClosed(?int $id): bool
    {
        if (!$id) {
            return false;
        }

        $status = OsagoDeferral::find()->select('status')->where(['id' => $id])->scalar();

        return $status !== false && in_array((int)$status, [OsagoDeferral::STATUS_DONE, OsagoDeferral::STATUS_CANCELLED], true);
    }

    /**
     * Job polisni muvaffaqiyatli yaratdi. Avto-navbatdan (PROCESSING) kelgan bo'lsa true — job
     * to'lov havolasidan oldin "tizim tiklandi" xabarini qo'shadi.
     */
    public function markDone(?int $id, ?int $policeId): bool
    {
        if (!$id) {
            return false;
        }

        $deferral = OsagoDeferral::findOne($id);
        if (!$deferral) {
            return false;
        }
        $wasProcessing = (int)$deferral->status === OsagoDeferral::STATUS_PROCESSING;

        $claimed = OsagoDeferral::updateAll(
            ['status' => OsagoDeferral::STATUS_DONE, 'police_id' => $policeId, 'done_at' => date('Y-m-d H:i:s')],
            ['and', ['id' => $id], ['not in', 'status', [OsagoDeferral::STATUS_DONE]]]
        );
        if ($claimed > 0 && (int)$deferral->status === OsagoDeferral::STATUS_OFFERED) {
            // Operator qayta urinishi foydalanuvchi javob berishidan oldin muvaffaqiyatli bo'ldi.
            $this->removeOfferButtons($deferral);
        }

        return $claimed > 0 && $wasProcessing;
    }

    /**
     * Qayta urinish (operator yoki avto-navbat) ham yiqildi. Foydalanuvchiga yangi taklif yuborilmaydi;
     * avto-navbatdagi ariza yana kutishga qaytariladi, MAX_ATTEMPTS dan keyin — FAILED.
     */
    public function onJobFailed(int $id, string $reason): void
    {
        $deferral = OsagoDeferral::findOne($id);
        if (!$deferral) {
            return;
        }

        if ((int)$deferral->status !== OsagoDeferral::STATUS_PROCESSING) {
            OsagoDeferral::updateAll(['last_error' => mb_substr($reason, 0, 512)], ['id' => $id]);
            return;
        }

        $attempts = (int)$deferral->attempts + 1;
        $final = $attempts >= OsagoDeferral::MAX_ATTEMPTS;
        $claimed = OsagoDeferral::updateAll([
            'status' => $final ? OsagoDeferral::STATUS_FAILED : OsagoDeferral::STATUS_ACCEPTED,
            'attempts' => $attempts,
            'last_error' => mb_substr($reason, 0, 512),
            'done_at' => $final ? date('Y-m-d H:i:s') : null,
        ], ['id' => $id, 'status' => OsagoDeferral::STATUS_PROCESSING]);

        if ($claimed > 0 && $final) {
            $this->notify((int)$deferral->chat_id, 'osago_defer_failed');
        }
    }

    /** Bir health/check chaqiruvida navbatga qo'yiladigan eng ko'p ariza (va bir vaqtda navbatdagilar chegarasi). */
    public const DISPATCH_BATCH = 5;
    /** Navbatga qo'yilgan arizalar orasidagi kechikish (provayderni yuklamaslik uchun). */
    public const DISPATCH_SPACING_SECONDS = 60;
    /** Javob berilmagan taklif shundan keyin EXPIRED. */
    public const OFFER_TTL_HOURS = 24;
    /** Rozi bo'lgan ariza shuncha kun ichida yaratilmasa — FAILED (foydalanuvchiga xabar). */
    public const ACCEPTED_TTL_DAYS = 7;
    /** PROCESSING holatida shundan uzoq qolsa (worker o'lgan) — qayta kutishga qaytariladi. */
    public const PROCESSING_STALE_HOURS = 2;

    /**
     * Tizim tiklangan bo'lsa kutayotgan arizalarni avtomatik navbatga qo'yadi (`php yii health/check` chaqiradi).
     * Shartlar: `params['osago']['autoDispatchDeferred']`, polisa bo'limi yoqilgan, GAI + IIB + joriy
     * sug'urta kompaniyasi SystemHealthState::STATUS_OK, navbatda DISPATCH_BATCH dan kam ariza.
     *
     * @return string[] har bir qadam natijasi (log uchun)
     */
    public function dispatchReady(): array
    {
        if (!(Yii::$app->params['osago']['autoDispatchDeferred'] ?? false)) {
            return [];
        }

        $waiting = (int)OsagoDeferral::find()->where(['status' => OsagoDeferral::STATUS_ACCEPTED])->count();
        if ($waiting === 0) {
            return [];
        }

        if (!Setting::getPoliceStatus()) {
            return ["{$waiting} ta ariza kutmoqda — polisa bo'limi texnik ishlarda, navbatga qo'yilmadi."];
        }

        $provider = $this->currentProvider();
        $components = [
            SystemHealthState::COMPONENT_GAI,
            SystemHealthState::COMPONENT_IIB,
            $provider === Police::PROVIDER_UZBEKINVEST ? SystemHealthState::COMPONENT_UZBEKINVEST : SystemHealthState::COMPONENT_GROSS,
        ];
        if (!SystemHealthState::isHealthy($components)) {
            return ["{$waiting} ta ariza kutmoqda — tizim hali tiklanmagan (" . implode(', ', $components) . ')'];
        }

        $inFlight = (int)OsagoDeferral::find()->where(['status' => OsagoDeferral::STATUS_PROCESSING])->count();
        $slots = self::DISPATCH_BATCH - $inFlight;
        if ($slots <= 0) {
            return ["{$waiting} ta ariza kutmoqda — navbatda allaqachon {$inFlight} ta ishlanmoqda."];
        }

        $ids = OsagoDeferral::find()
            ->select('id')
            ->where(['status' => OsagoDeferral::STATUS_ACCEPTED])
            ->orderBy(['id' => SORT_ASC])
            ->limit($slots)
            ->column();

        $results = [];
        foreach (array_values($ids) as $i => $id) {
            $results[] = $this->dispatch((int)$id, $provider, $i * self::DISPATCH_SPACING_SECONDS);
        }

        LogChannel::send("🟢 Tizim tiklangan: " . count($ids) . " ta kechiktirilgan ariza "
            . (Police::getProviderList()[$provider] ?? $provider) . " navbatiga qo'yildi (jami kutayotgan: {$waiting}).\n"
            . implode("\n", $results));

        return $results;
    }

    /**
     * Eskirgan arizalarni yopadi: javobsiz taklif → EXPIRED; juda uzoq kutgan → FAILED (+ xabar);
     * PROCESSING'da qolib ketgan → qayta kutishga (attempts++), MAX_ATTEMPTS bo'lsa FAILED.
     *
     * @return string[]
     */
    public function expireStale(): array
    {
        $results = [];
        $now = time();

        $expired = OsagoDeferral::updateAll(
            ['status' => OsagoDeferral::STATUS_EXPIRED],
            ['and',
                ['status' => OsagoDeferral::STATUS_OFFERED],
                ['<', 'created_at', date('Y-m-d H:i:s', $now - self::OFFER_TTL_HOURS * 3600)],
            ]
        );
        if ($expired) {
            $results[] = "{$expired} ta javobsiz taklif yopildi (EXPIRED).";
        }

        $tooOld = OsagoDeferral::find()
            ->where(['status' => OsagoDeferral::STATUS_ACCEPTED])
            ->andWhere(['<', 'COALESCE(answered_at, created_at)', date('Y-m-d H:i:s', $now - self::ACCEPTED_TTL_DAYS * 86400)])
            ->all();
        foreach ($tooOld as $deferral) {
            $claimed = OsagoDeferral::updateAll(
                ['status' => OsagoDeferral::STATUS_FAILED, 'done_at' => date('Y-m-d H:i:s'), 'last_error' => 'Kutish muddati tugadi (' . self::ACCEPTED_TTL_DAYS . ' kun)'],
                ['id' => $deferral->id, 'status' => OsagoDeferral::STATUS_ACCEPTED]
            );
            if ($claimed) {
                $this->notify((int)$deferral->chat_id, 'osago_defer_failed');
                $results[] = "#{$deferral->id}: " . self::ACCEPTED_TTL_DAYS . " kundan beri kutgan — FAILED, foydalanuvchiga xabar yuborildi.";
            }
        }

        $stale = OsagoDeferral::find()
            ->where(['status' => OsagoDeferral::STATUS_PROCESSING])
            ->andWhere(['<', 'processed_at', date('Y-m-d H:i:s', $now - self::PROCESSING_STALE_HOURS * 3600)])
            ->all();
        foreach ($stale as $deferral) {
            $this->onJobFailed((int)$deferral->id, 'Navbatda ' . self::PROCESSING_STALE_HOURS . ' soatdan ortiq qolib ketdi (worker ishlamagan bo\'lishi mumkin)');
            $results[] = "#{$deferral->id}: navbatda qolib ketgan — qayta kutishga qaytarildi.";
        }

        if ($results) {
            LogChannel::send("🧹 Kechiktirilgan arizalar:\n" . implode("\n", $results));
        }

        return $results;
    }

    /** Polis boshlanish sanasi kutish davomida o'tib ketgan bo'lsa — bugunga suriladi. */
    public static function refreshStartDate(array $values, string $todayIso): array
    {
        if (!empty($values['startAtIso']) && substr((string)$values['startAtIso'], 0, 10) < $todayIso) {
            $values['startAtIso'] = $todayIso;
        }

        return $values;
    }

    public function currentProvider(): int
    {
        $provider = Setting::getOsagoProvider();

        return ($provider === Police::PROVIDER_UZBEKINVEST && Setting::isUzbekinvestPaused())
            ? Police::PROVIDER_GROSS
            : $provider;
    }

    /** Matn Text jadvalidan foydalanuvchi tilida (yozuv bo'lmasa — keyword). */
    public function text(string $keyword, string $lang): string
    {
        $record = Text::findOne(['keyword' => $keyword]);

        return ($record && $record->$lang) ? $record->$lang : (($record && $record->uz) ? $record->uz : $keyword);
    }

    public function userLang(int $chatId): string
    {
        $data = Botuser::find()->select('data')->where(['chat_id' => $chatId])->scalar();
        $lang = $data ? (json_decode($data, true)['lang'] ?? 'uz') : 'uz';

        return in_array($lang, ['uz', 'ru'], true) ? $lang : 'uz';
    }

    private function notify(int $chatId, string $keyword): void
    {
        try {
            Yii::$app->telegram->sendMessage([
                'chat_id' => $chatId,
                'text' => $this->text($keyword, $this->userLang($chatId)),
                'parse_mode' => 'HTML',
            ]);
        } catch (\Throwable $e) {
            Yii::warning("OsagoDeferral: foydalanuvchiga ({$chatId}) xabar yuborilmadi: " . $e->getMessage(), 'deferral');
        }
    }

    private function removeOfferButtons(OsagoDeferral $deferral): void
    {
        if (!$deferral->offer_message_id) {
            return;
        }

        try {
            Yii::$app->telegram->editMessageReplyMarkup([
                'chat_id' => $deferral->chat_id,
                'message_id' => $deferral->offer_message_id,
                'reply_markup' => Yii::$app->telegram->buildInlineKeyBoard([]),
            ]);
        } catch (\Throwable $e) {
            Yii::warning("OsagoDeferral #{$deferral->id}: tugmalar olib tashlanmadi: " . $e->getMessage(), 'deferral');
        }
    }
}
