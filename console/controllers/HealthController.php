<?php

namespace console\controllers;

use backend\component\health\HealthProbe;
use backend\component\insurance\OsagoDeferralService;
use backend\component\health\SystemHealthService;
use common\models\SystemHealthState;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Tashqi tizimlar (GAI, IIB, Gross, Uzbekinvest) holati monitoringi.
 *
 *   php yii health/check    — faol tekshiruv + passiv (gross_api_log) baholash + holatni yangilash,
 *                             so'ng kechiktirilgan arizalar: eskirganlarni yopish va tizim tiklangan
 *                             bo'lsa avto-navbatga qo'yish (params['osago']['autoDispatchDeferred'])
 *   php yii health/status   — joriy holatni ko'rsatish (hech narsa o'zgartirmaydi)
 *
 * `health/check` har 5 daqiqada `deploy/systemd/health-check.timer` orqali ishga tushiriladi.
 */
class HealthController extends Controller
{
    /** @var bool faol (test so'rovi) tekshiruvni o'tkazib yuborish — faqat passiv baholash */
    public $passiveOnly = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'check' ? ['passiveOnly'] : []);
    }

    public function actionCheck(): int
    {
        $lock = 'health-check';
        if (!Yii::$app->mutex->acquire($lock)) {
            $this->stdout("Oldingi tekshiruv hali ishlayapti, o'tkazib yuborildi\n", Console::FG_YELLOW);
            return ExitCode::OK;
        }

        try {
            $health = new SystemHealthService();

            if (!$this->passiveOnly) {
                (new HealthProbe($health, function (string $line) {
                    $this->stdout('[' . date('Y-m-d H:i:s') . "] test {$line}\n");
                }))->run();
            }

            $this->printStates($health->evaluate());
            $health->cleanup();

            // Kechiktirilgan arizalar — holat yangilangandan keyin. Xatosi monitoringni to'xtatmasin.
            try {
                $deferrals = new OsagoDeferralService();
                foreach (array_merge($deferrals->expireStale(), $deferrals->dispatchReady()) as $line) {
                    $this->stdout('[' . date('Y-m-d H:i:s') . "] ariza {$line}\n");
                }
            } catch (\Throwable $e) {
                Yii::error('health/check (kechiktirilgan arizalar): ' . $e->getMessage(), 'deferral');
                $this->stderr('Kechiktirilgan arizalar XATO: ' . $e->getMessage() . "\n", Console::FG_RED);
            }

            return ExitCode::OK;
        } catch (\Throwable $e) {
            Yii::error('health/check: ' . $e->getMessage(), 'health');
            $this->stderr('XATO: ' . $e->getMessage() . "\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        } finally {
            Yii::$app->mutex->release($lock);
        }
    }

    public function actionStatus(): int
    {
        $this->printStates(SystemHealthState::find()->indexBy('component')->all());

        return ExitCode::OK;
    }

    /** @param SystemHealthState[] $states */
    private function printStates(array $states): void
    {
        $statusNames = SystemHealthState::statusNames();
        foreach (SystemHealthState::componentNames() as $component => $name) {
            $state = $states[$component] ?? null;
            $status = $state ? (int)$state->status : SystemHealthState::STATUS_UNKNOWN;
            $line = sprintf('%-34s %s', $name, $statusNames[$status]);
            if ($state && $state->pending_status !== null) {
                $line .= sprintf(' (kutilmoqda: %s %d/%d)', $statusNames[(int)$state->pending_status], $state->pending_count, \backend\component\health\HealthEvaluator::CONFIRMATIONS);
            }
            if ($state && $state->since) {
                $line .= ", {$state->since} dan beri";
            }
            $this->stdout('[' . date('Y-m-d H:i:s') . "] {$line}\n");
            if ($state && $state->last_error && $status !== SystemHealthState::STATUS_OK) {
                $this->stdout("    xato: {$state->last_error}\n", Console::FG_GREY);
            }
        }
    }
}
