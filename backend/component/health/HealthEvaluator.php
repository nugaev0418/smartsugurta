<?php

namespace backend\component\health;

use common\models\Police;
use common\models\SystemHealthState as S;

/**
 * Holatni hisoblashning sof (DB'siz) qoidalari — SystemHealthService shularni ishlatadi,
 * unit testlar esa to'g'ridan-to'g'ri tekshiradi.
 */
class HealthEvaluator
{
    /** Passiv hisob uchun oyna (daqiqa). */
    public const WINDOW_MINUTES = 20;
    /** Shundan kam ariza bo'lsa passiv manba "ovoz bermaydi". */
    public const MIN_SAMPLES = 3;
    /** >= OK_RATE% — yaxshi; < DOWN_RATE% — ishlamayapti; oralig'i — uzilish bilan. */
    public const OK_RATE = 80;
    public const DOWN_RATE = 30;
    /** Holat o'zgarishi uchun ketma-ket nechta baholash bir xil chiqishi kerak. */
    public const CONFIRMATIONS = 2;
    /** Faol tekshiruv shundan sekin bo'lsa — "uzilish bilan". */
    public const SLOW_MS = 15000;

    /**
     * gross_api_log yozuvi (provayder + label) qaysi tashqi komponentga tegishli.
     * null — holatga ta'sir qilmaydi (masalan, foydalanuvchi kiritgan ma'lumot xatosi).
     */
    public static function componentForLabel(int $providerId, string $label): ?string
    {
        if ($providerId === Police::PROVIDER_GROSS) {
            if ($label === 'vehicle') {
                return S::COMPONENT_GAI;
            }
            if (in_array($label, ['owner', 'pensioner', 'company'], true)
                || preg_match('/^(passport|driver-summary)-\d+$/', $label)) {
                return S::COMPONENT_IIB;
            }
            if (in_array($label, ['login', 'phone-checker', 'coefficient', 'contract'], true)) {
                return S::COMPONENT_GROSS;
            }

            return null;
        }

        if ($providerId === Police::PROVIDER_UZBEKINVEST) {
            if (in_array($label, ['getVehicleInfo', 'fail_vehicle'], true)) {
                return S::COMPONENT_GAI;
            }
            if (in_array($label, ['getPersonByBirth', 'getOrgByInn', 'pluginSwitchToOrg', 'fail_owner'], true)
                || preg_match('/^(getDriverByBirth_|fail_driver_)/', $label)) {
                return S::COMPONENT_IIB;
            }
            if (in_array($label, ['fail_session', 'calculateOsagoPremium', 'calculatePeriodEndDate', 'submitOsago',
                    'pay_urls', 'fail_premium', 'fail_period', 'fail_submit', 'fail_contract'], true)
                || preg_match('/^(calculateDriverCoef_|fail_coefficient_)/', $label)) {
                return S::COMPONENT_UZBEKINVEST;
            }
        }

        return null;
    }

    /**
     * gross_api_log qatorlarini komponent bo'yicha "ishga tushirish" (run_id) darajasida yig'adi:
     * bitta run ichida bir qadam 10 marta qayta urinilishi mumkin — kamida bittasi muvaffaqiyatli
     * bo'lsa, shu run uchun komponent ishlagan hisoblanadi.
     *
     * @param array<array{provider_id:int|string, run_id:string, label:string, success:int|bool|string, error_message:?string}> $rows
     *        created_at bo'yicha o'sish tartibida
     * @return array<string, array{runs:int, ok:int, error:?string}>
     */
    public static function aggregateRuns(array $rows): array
    {
        $runs = []; // component => run_id => bool
        $errors = [];

        foreach ($rows as $row) {
            $component = self::componentForLabel((int)$row['provider_id'], (string)$row['label']);
            if ($component === null) {
                continue;
            }

            $runId = (string)$row['run_id'];
            $success = (bool)(int)$row['success'];
            $runs[$component][$runId] = ($runs[$component][$runId] ?? false) || $success;

            if (!$success && !empty($row['error_message'])) {
                $errors[$component] = (string)$row['error_message'];
            }
        }

        $result = [];
        foreach ($runs as $component => $byRun) {
            $result[$component] = [
                'runs' => count($byRun),
                'ok' => count(array_filter($byRun)),
                'error' => $errors[$component] ?? null,
            ];
        }

        return $result;
    }

    /** Muvaffaqiyat foizidan holat; namuna yetarli bo'lmasa null. */
    public static function statusFromRate(int $ok, int $total): ?int
    {
        if ($total < self::MIN_SAMPLES) {
            return null;
        }

        $rate = $ok * 100 / $total;
        if ($rate >= self::OK_RATE) {
            return S::STATUS_OK;
        }

        return $rate < self::DOWN_RATE ? S::STATUS_DOWN : S::STATUS_DEGRADED;
    }

    /** Ikki manbadan yomonrog'i; ikkalasi ham yo'q bo'lsa — noma'lum. */
    public static function combine(?int $passive, ?int $active): int
    {
        $known = array_filter([$passive, $active], fn($s) => $s !== null && $s !== S::STATUS_UNKNOWN);

        return $known ? max($known) : S::STATUS_UNKNOWN;
    }

    /**
     * Gisterezis: kuzatilgan holat joriydan farq qilsa, u CONFIRMATIONS marta ketma-ket
     * takrorlangandagina qabul qilinadi. Noma'lum holatdan esa darhol o'tiladi.
     *
     * @param array{status:int, pending_status:?int, pending_count:int} $state
     * @return array{status:int, pending_status:?int, pending_count:int, changed:bool}
     */
    public static function nextState(array $state, int $observed): array
    {
        $current = (int)$state['status'];

        if ($observed === $current) {
            return ['status' => $current, 'pending_status' => null, 'pending_count' => 0, 'changed' => false];
        }

        $count = ($state['pending_status'] !== null && (int)$state['pending_status'] === $observed)
            ? (int)$state['pending_count'] + 1
            : 1;

        if ($current === S::STATUS_UNKNOWN || $count >= self::CONFIRMATIONS) {
            return ['status' => $observed, 'pending_status' => null, 'pending_count' => 0, 'changed' => true];
        }

        return ['status' => $current, 'pending_status' => $observed, 'pending_count' => $count, 'changed' => false];
    }

    /** O'zgarish haqida xabar yuborish kerakmi (birinchi aniqlash "yaxshi" bo'lsa yoki noma'lumga o'tish — shovqin). */
    public static function shouldNotify(int $old, int $new): bool
    {
        if ($new === S::STATUS_UNKNOWN) {
            return false;
        }

        return !($old === S::STATUS_UNKNOWN && $new === S::STATUS_OK);
    }

    /** Faol tekshiruv natijasidan holat. */
    public static function statusFromProbe(bool $success, int $latencyMs): int
    {
        if (!$success) {
            return S::STATUS_DOWN;
        }

        return $latencyMs > self::SLOW_MS ? S::STATUS_DEGRADED : S::STATUS_OK;
    }
}
