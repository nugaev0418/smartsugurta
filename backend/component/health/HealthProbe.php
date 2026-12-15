<?php

namespace backend\component\health;

use backend\component\EuroAsiaService;
use backend\component\KafolatService;
use backend\eai\EaiOsago;
use backend\gross\GrossOsago;
use backend\uzbekinvest\UzbekInvestOsago;
use common\models\Setting;
use common\models\SystemHealthState as S;
use Yii;

/**
 * Faol (sintetik) tekshiruvlar — haqiqiy ariza bo'lmasa ham holatni bilish uchun. POLIS YARATILMAYDI:
 *  - GAI: test avtomobil bo'yicha lookup (joriy lookup provayderi — EAI yoki Kafolat — orqali, keshsiz);
 *  - IIB: test shaxs (pasport + tug'ilgan sana) bo'yicha lookup;
 *  - EAI akkaunt: sessiya tekshiruvi (agentSaleSession), faqat Toshkent EAI yoqilgan bo'lsa;
 *  - Gross / Uzbekinvest: sessiya tekshiruvi (sessiya tirik bo'lsa login qilinmaydi), har
 *    `insurerIntervalMinutes` daqiqada bir marta; Uzbekinvest pauzada bo'lsa o'tkazib yuboriladi.
 *
 * Sozlama (console/config/params-local.php):
 *   'health' => [
 *       'probe' => [
 *           'techSeria' => 'AAG', 'techNumber' => '1234567', 'plate' => '01A123BC',
 *           'passportSeria' => 'AA', 'passportNumber' => '1234567', 'birthDate' => '1990-01-31', // yoki 31.01.1990
 *       ],
 *       'insurerIntervalMinutes' => 15, // ixtiyoriy
 *   ],
 * Test ma'lumoti berilmagan qism (masalan, faqat avtomobil) o'tkazib yuboriladi.
 */
class HealthProbe
{
    private const DEFAULT_INSURER_INTERVAL = 15;

    /** @var callable(string):void */
    private $log;

    public function __construct(private SystemHealthService $health, ?callable $log = null)
    {
        $this->log = $log ?? static function (string $line): void {};
    }

    public function run(): void
    {
        $cfg = Yii::$app->params['health'] ?? [];
        $probe = $cfg['probe'] ?? [];
        $insurerInterval = (int)($cfg['insurerIntervalMinutes'] ?? self::DEFAULT_INSURER_INTERVAL) * 60;

        if (!empty($probe['techSeria']) && !empty($probe['techNumber']) && !empty($probe['plate'])) {
            $this->measure(S::COMPONENT_GAI, function () use ($probe) {
                $dto = $this->lookupService()->getVehicleOwnerDTO(
                    strtoupper($probe['techSeria']),
                    (string)$probe['techNumber'],
                    str_replace(' ', '', strtoupper($probe['plate']))
                );
                if (!$dto->success) {
                    throw new \RuntimeException("Test avtomobil topilmadi ({$this->lookupName()} orqali)");
                }
            });
        }

        if (!empty($probe['passportSeria']) && !empty($probe['passportNumber']) && !empty($probe['birthDate'])) {
            $this->measure(S::COMPONENT_IIB, function () use ($probe) {
                $birthDate = self::toIsoDateTime((string)$probe['birthDate']);
                if ($birthDate === null) {
                    throw new \RuntimeException("health.probe.birthDate noto'g'ri: '{$probe['birthDate']}' (YYYY-MM-DD yoki DD.MM.YYYY kerak)");
                }
                $dto = $this->lookupService()->getPersonByBirthdateDTO(
                    strtoupper($probe['passportSeria']),
                    (string)$probe['passportNumber'],
                    $birthDate
                );
                if (!$dto->success) {
                    throw new \RuntimeException("Test shaxs topilmadi ({$this->lookupName()} orqali)");
                }
            });
        }

        if (!empty(Yii::$app->params['gross']) && $this->isDue(S::COMPONENT_GROSS, $insurerInterval)) {
            $this->measure(S::COMPONENT_GROSS, fn() => GrossOsago::fromParams()->probeSession());
        }

        if (!empty(Yii::$app->params['uzbekinvest']['login'])
            && !Setting::isUzbekinvestPaused()
            && $this->isDue(S::COMPONENT_UZBEKINVEST, $insurerInterval)) {
            $this->measure(S::COMPONENT_UZBEKINVEST, fn() => UzbekInvestOsago::fromParams('check')->probeSession());
        }

        // EAI akkaunt sessiyasi faqat Toshkent uchun yoqilgan bo'lsa tekshiriladi (sessiya o'lsa — DOWN, admin xabar oladi).
        if (Setting::isEaiTashkentEnabled() && $this->isDue(S::COMPONENT_EAI_ACCOUNT, $insurerInterval)) {
            $this->measure(S::COMPONENT_EAI_ACCOUNT, fn() => EaiOsago::fromParams()->probeSession());
        }
    }

    private function measure(string $component, callable $check): void
    {
        $start = microtime(true);
        $error = null;
        try {
            $check();
            $success = true;
        } catch (\Throwable $e) {
            $success = false;
            $error = $e->getMessage();
        }
        $latency = (int)round((microtime(true) - $start) * 1000);

        $status = HealthEvaluator::statusFromProbe($success, $latency);
        $this->health->recordActive($component, $status, $latency, $error);
        ($this->log)(sprintf('%s: %s (%d ms)%s', $component, S::statusNames()[$status], $latency, $error ? " — {$error}" : ''));
    }

    /** Sug'urta kompaniyasi tekshiruvi vaqti keldimi (har chaqiruvda login qilmaslik uchun). */
    private function isDue(string $component, int $intervalSeconds): bool
    {
        $key = "health_probe_last_{$component}";
        $last = (int)Yii::$app->cache->get($key);
        if ($last > 0 && time() - $last < $intervalSeconds - 30) {
            return false;
        }
        Yii::$app->cache->set($key, time(), $intervalSeconds * 2);

        return true;
    }

    /**
     * Sozlamadagi sanani lookup servislari kutgan formatga o'tkazadi — bot (BotController::toIsoDate())
     * bilan aynan bir xil: "1990-01-31T<joriy vaqt>.000Z" (createFromFormat '!'siz — vaqt qismi joriy
     * soatdan olinadi, ishlab turgan kod EAI'ga shunday yuboradi). Oddiy "1990-01-31" ni EAI qabul
     * qilmaydi (shaxs "topilmadi" bo'lib qaytadi).
     */
    public static function toIsoDateTime(string $date): ?string
    {
        $date = trim($date);
        foreach (['Y-m-d', 'd.m.Y'] as $format) {
            $dt = \DateTime::createFromFormat($format, $date, new \DateTimeZone('UTC'));
            if ($dt && $dt->format($format) === $date) {
                return $dt->format('Y-m-d\TH:i:s.v\Z');
            }
        }

        return null;
    }

    private function isKafolat(): bool
    {
        return Setting::getLookupProvider() === Setting::LOOKUP_KAFOLAT;
    }

    private function lookupName(): string
    {
        return $this->isKafolat() ? 'Kafolat' : 'EAI';
    }

    private function lookupService(): EuroAsiaService|KafolatService
    {
        // Lookup servislari (VehicleLookupService va h.k.) muvaffaqiyatli javobni 24 soat keshlaydi —
        // test har safar haqiqiy so'rov bo'lishi uchun to'g'ridan-to'g'ri provayder servisi chaqiriladi.
        return $this->isKafolat() ? new KafolatService() : new EuroAsiaService();
    }
}
