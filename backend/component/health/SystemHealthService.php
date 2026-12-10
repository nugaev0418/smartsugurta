<?php

namespace backend\component\health;

use backend\component\LogChannel;
use backend\controllers\BotController;
use common\models\GrossApiLog;
use common\models\SystemHealthCheck;
use common\models\SystemHealthState;
use Yii;

/**
 * Tashqi komponentlar (GAI, IIB, Gross, Uzbekinvest) holatini baholaydi:
 *  - passiv: so'nggi HealthEvaluator::WINDOW_MINUTES daqiqadagi gross_api_log (haqiqiy arizalar);
 *  - faol: HealthProbe yozgan eng so'nggi test natijasi (ACTIVE_VALID_MINUTES ichida);
 * yakuniy holat — ikkalasidan yomonrog'i, gisterezis bilan. O'zgarishda log kanaliga
 * (va kanal sozlangan bo'lsa adminga ham) xabar yuboriladi.
 *
 * Chaqiruvchi: `php yii health/check` (deploy/systemd/health-check.timer, har 5 daqiqada).
 */
class SystemHealthService
{
    /** Faol tekshiruv natijasi shuncha daqiqa "amalda" hisoblanadi (sug'urta kompaniyasi har 15 daqiqada tekshiriladi). */
    public const ACTIVE_VALID_MINUTES = 20;
    /** system_health_check shundan eski yozuvlari o'chiriladi. */
    public const RETENTION_DAYS = 7;

    public function recordActive(string $component, int $status, int $latencyMs, ?string $error): void
    {
        (new SystemHealthCheck([
            'component' => $component,
            'source' => SystemHealthCheck::SOURCE_ACTIVE,
            'status' => $status,
            'latency_ms' => $latencyMs,
            'error' => $error !== null ? mb_substr($error, 0, 512) : null,
        ]))->save(false);
    }

    /**
     * Barcha komponentlarni baholaydi va holatni yangilaydi.
     * @return SystemHealthState[] komponent => holat
     */
    public function evaluate(): array
    {
        $passive = $this->passiveStats();
        $states = [];

        foreach (array_keys(SystemHealthState::componentNames()) as $component) {
            $stats = $passive[$component] ?? null;
            $passiveStatus = $stats ? HealthEvaluator::statusFromRate($stats['ok'], $stats['runs']) : null;

            if ($stats) {
                (new SystemHealthCheck([
                    'component' => $component,
                    'source' => SystemHealthCheck::SOURCE_PASSIVE,
                    'status' => $passiveStatus ?? SystemHealthState::STATUS_UNKNOWN,
                    'success_rate' => (int)round($stats['ok'] * 100 / $stats['runs']),
                    'samples' => $stats['runs'],
                    'error' => $stats['error'] !== null ? mb_substr($stats['error'], 0, 512) : null,
                ]))->save(false);
            }

            $active = $this->latestActive($component);
            $activeStatus = $active ? (int)$active->status : null;
            $observed = HealthEvaluator::combine($passiveStatus, $activeStatus);

            $error = null;
            if ($activeStatus !== null && $activeStatus !== SystemHealthState::STATUS_OK && $active->error) {
                $error = 'Test: ' . $active->error;
            } elseif ($passiveStatus !== null && $passiveStatus !== SystemHealthState::STATUS_OK && $stats['error']) {
                $error = 'Arizalar: ' . $stats['error'];
            }

            $states[$component] = $this->applyObservation($component, $observed, $error, $stats, $active);
        }

        return $states;
    }

    public function cleanup(): int
    {
        return SystemHealthCheck::deleteAll(['<', 'created_at', date('Y-m-d H:i:s', strtotime('-' . self::RETENTION_DAYS . ' days'))]);
    }

    /** @return array<string, array{runs:int, ok:int, error:?string}> */
    private function passiveStats(): array
    {
        $rows = GrossApiLog::find()
            ->select(['provider_id', 'run_id', 'label', 'success', 'error_message'])
            ->where(['>=', 'created_at', date('Y-m-d H:i:s', strtotime('-' . HealthEvaluator::WINDOW_MINUTES . ' minutes'))])
            ->orderBy(['id' => SORT_ASC])
            ->asArray()
            ->all();

        return HealthEvaluator::aggregateRuns($rows);
    }

    private function latestActive(string $component): ?SystemHealthCheck
    {
        return SystemHealthCheck::find()
            ->where(['component' => $component, 'source' => SystemHealthCheck::SOURCE_ACTIVE])
            ->andWhere(['>=', 'created_at', date('Y-m-d H:i:s', strtotime('-' . self::ACTIVE_VALID_MINUTES . ' minutes'))])
            ->orderBy(['id' => SORT_DESC])
            ->one();
    }

    private function applyObservation(string $component, int $observed, ?string $error, ?array $stats, ?SystemHealthCheck $active): SystemHealthState
    {
        $state = SystemHealthState::findOne($component) ?? new SystemHealthState([
            'component' => $component,
            'status' => SystemHealthState::STATUS_UNKNOWN,
            'pending_count' => 0,
        ]);

        $old = (int)$state->status;
        $next = HealthEvaluator::nextState([
            'status' => $old,
            'pending_status' => $state->pending_status !== null ? (int)$state->pending_status : null,
            'pending_count' => (int)$state->pending_count,
        ], $observed);

        $now = date('Y-m-d H:i:s');
        $state->status = $next['status'];
        $state->pending_status = $next['pending_status'];
        $state->pending_count = $next['pending_count'];
        $state->last_checked_at = $now;
        if ($next['status'] === SystemHealthState::STATUS_OK) {
            $state->last_error = null;
        } elseif ($error !== null) {
            $state->last_error = mb_substr($error, 0, 512);
        }
        if ($next['changed'] || $state->since === null) {
            $state->since = $now;
        }
        $state->save(false);

        if ($next['changed'] && HealthEvaluator::shouldNotify($old, $next['status'])) {
            $this->notify($component, $old, $next['status'], $error, $stats, $active);
        }

        return $state;
    }

    private function notify(string $component, int $old, int $new, ?string $error, ?array $stats, ?SystemHealthCheck $active): void
    {
        $names = SystemHealthState::statusNames();
        $lines = [
            '🩺 <b>' . htmlspecialchars(SystemHealthState::componentNames()[$component] ?? $component) . '</b>: '
            . $names[$old] . ' → <b>' . $names[$new] . '</b>',
        ];
        if ($stats) {
            $lines[] = "Arizalar (so'nggi " . HealthEvaluator::WINDOW_MINUTES . " daq): {$stats['ok']}/{$stats['runs']} muvaffaqiyatli";
        }
        if ($active) {
            $lines[] = 'Test: ' . $names[(int)$active->status] . ', ' . round($active->latency_ms / 1000, 1) . 's';
        }
        if ($error !== null && $new !== SystemHealthState::STATUS_OK) {
            $lines[] = 'Xato: ' . htmlspecialchars(mb_substr($error, 0, 300));
        }
        $text = implode("\n", $lines);

        LogChannel::send($text, 'HTML');

        if (LogChannel::chatId() !== (string)BotController::ADMIN_ID) {
            try {
                Yii::$app->telegram->sendMessage(['chat_id' => BotController::ADMIN_ID, 'text' => $text, 'parse_mode' => 'HTML']);
            } catch (\Throwable $e) {
                Yii::warning('Tizim holati xabari adminga yuborilmadi: ' . $e->getMessage(), 'health');
            }
        }
    }
}
