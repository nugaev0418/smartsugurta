<?php

namespace backend\controllers;

use common\models\OsagoDeferral;
use common\models\SystemHealthCheck;
use common\models\SystemHealthState;
use yii\web\Controller;

/**
 * Tashqi tizimlar (GAI, IIB, Gross, Uzbekinvest) holati — faqat ko'rish.
 * Ma'lumotni `php yii health/check` (systemd timer) yozadi.
 */
class SystemHealthController extends Controller
{
    public function actionIndex()
    {
        $states = SystemHealthState::find()->indexBy('component')->all();

        // So'nggi 24 soat: har komponent uchun soatlik eng yomon holat (chiziq uchun).
        $from = date('Y-m-d H:00:00', strtotime('-23 hours'));
        $rows = SystemHealthCheck::find()
            ->select(['component', 'hour' => "DATE_FORMAT(created_at, '%Y-%m-%d %H:00')", 'worst' => 'MAX(status)'])
            ->where(['>=', 'created_at', $from])
            ->andWhere(['>', 'status', SystemHealthState::STATUS_UNKNOWN])
            ->groupBy(['component', 'hour'])
            ->asArray()
            ->all();

        $hours = [];
        for ($i = 23; $i >= 0; $i--) {
            $hours[] = date('Y-m-d H:00', strtotime("-{$i} hours"));
        }
        $timeline = [];
        foreach ($rows as $row) {
            $timeline[$row['component']][$row['hour']] = (int)$row['worst'];
        }

        $recentChecks = SystemHealthCheck::find()
            ->orderBy(['id' => SORT_DESC])
            ->limit(50)
            ->all();

        return $this->render('index', [
            'states' => $states,
            'hours' => $hours,
            'timeline' => $timeline,
            'recentChecks' => $recentChecks,
            'waitingDeferrals' => (int)OsagoDeferral::find()->where(['status' => OsagoDeferral::STATUS_ACCEPTED])->count(),
        ]);
    }
}
