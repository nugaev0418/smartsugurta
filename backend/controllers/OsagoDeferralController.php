<?php

namespace backend\controllers;

use backend\component\insurance\OsagoDeferralService;
use common\models\OsagoDeferral;
use common\models\Police;
use Yii;
use yii\data\ActiveDataProvider;
use yii\filters\VerbFilter;
use yii\web\Controller;

/**
 * Kechiktirilgan polisa arizalari (foydalanuvchi "tizim tiklanganda yarating" deb rozi bo'lganlar):
 * ko'rish, qo'lda navbatga qo'yish, bekor qilish.
 */
class OsagoDeferralController extends Controller
{
    public function behaviors()
    {
        return [
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'dispatch' => ['POST'],
                    'dispatch-all' => ['POST'],
                    'cancel' => ['POST'],
                ],
            ],
        ];
    }

    public function actionIndex($status = null)
    {
        $query = OsagoDeferral::find()->orderBy(['id' => SORT_DESC]);
        if ($status !== null && $status !== '') {
            $query->andWhere(['status' => (int)$status]);
        }

        $counts = OsagoDeferral::find()
            ->select(['cnt' => 'COUNT(*)', 'status'])
            ->groupBy('status')
            ->indexBy('status')
            ->column();

        return $this->render('index', [
            'dataProvider' => new ActiveDataProvider(['query' => $query, 'pagination' => ['pageSize' => 50]]),
            'status' => $status,
            'counts' => $counts,
            'currentProvider' => (new OsagoDeferralService())->currentProvider(),
        ]);
    }

    public function actionDispatch($id, $provider = null)
    {
        $provider = $provider !== null && $provider !== '' ? (int)$provider : null;
        if ($provider !== null && !in_array($provider, [Police::PROVIDER_GROSS, Police::PROVIDER_UZBEKINVEST], true)) {
            $provider = null;
        }

        Yii::$app->session->setFlash('info', \yii\helpers\Html::encode((new OsagoDeferralService())->dispatch((int)$id, $provider)));

        return $this->redirect(Yii::$app->request->referrer ?: ['index']);
    }

    /** Barcha "rozi" arizalarni joriy provayder navbatiga, oralarida 1 daqiqa bilan qo'yadi. */
    public function actionDispatchAll()
    {
        $service = new OsagoDeferralService();
        $ids = OsagoDeferral::find()
            ->select('id')
            ->where(['status' => OsagoDeferral::STATUS_ACCEPTED])
            ->orderBy(['id' => SORT_ASC])
            ->column();

        $results = [];
        foreach (array_values($ids) as $i => $id) {
            $results[] = $service->dispatch((int)$id, null, $i * 60);
        }

        Yii::$app->session->setFlash('info', $results ? implode('<br>', array_map('yii\helpers\Html::encode', $results)) : "Kutayotgan ariza yo'q.");

        return $this->redirect(['index']);
    }

    public function actionCancel($id)
    {
        $ok = (new OsagoDeferralService())->cancel((int)$id);
        Yii::$app->session->setFlash($ok ? 'success' : 'warning', $ok ? "#{$id} bekor qilindi." : "#{$id} ni bekor qilib bo'lmaydi (holati mos emas).");

        return $this->redirect(Yii::$app->request->referrer ?: ['index']);
    }
}
