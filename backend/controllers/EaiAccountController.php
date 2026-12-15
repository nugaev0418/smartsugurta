<?php

namespace backend\controllers;

use backend\eai\EaiClient;
use backend\eai\EaiOsago;
use common\models\EaiSession;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;

/**
 * EAI akkaunt-sessiyasi: admin login (email) kiritadi → EAI emailga kod yuboradi → admin kodni kiritadi →
 * sessiya cookie'lari `eai_session`da saqlanadi va navbat worker'i (EaiOsagoJob) shundan foydalanadi.
 * Token/cookie/kod hech qayerda ko'rsatilmaydi va logga yozilmaydi.
 */
class EaiAccountController extends Controller
{
    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['send-code' => ['post'], 'verify' => ['post'], 'check' => ['post'], 'logout' => ['post'], 'action-id' => ['post']],
            ],
        ];
    }

    public function actionIndex()
    {
        return $this->render('index', ['session' => EaiSession::current()]);
    }

    public function actionSendCode()
    {
        $email = (string)Yii::$app->request->post('login', '');
        try {
            $info = $this->client()->requestCode($email);
            Yii::$app->session->setFlash('success', "Kod yuborildi (amal qilish: {$info['expiresIn']} s). Emailni tekshiring va kodni kiriting.");
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', 'Kod yuborilmadi: ' . $e->getMessage());
        }

        return $this->redirect(['index']);
    }

    public function actionVerify()
    {
        $code = (string)Yii::$app->request->post('code', '');
        try {
            $this->client()->verifyCode($code);
            Yii::$app->session->setFlash('success', 'EAI sessiyasi faollashtirildi.');
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', 'Tasdiqlanmadi: ' . $e->getMessage());
        }

        return $this->redirect(['index']);
    }

    /** Sessiyani tekshiradi (agentSaleSession). */
    public function actionCheck()
    {
        try {
            EaiOsago::fromParams()->probeSession();
            Yii::$app->session->setFlash('success', 'Sessiya faol.');
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', 'Sessiya faol emas: ' . $e->getMessage());
        }

        return $this->redirect(['index']);
    }

    public function actionLogout()
    {
        $s = EaiSession::current();
        $s->status = EaiSession::STATUS_NONE;
        $s->otp_id = null;
        $s->setCookieJar([]);
        $s->last_error = null;
        $s->touchSave();
        Yii::$app->session->setFlash('success', 'Sessiya tozalandi.');

        return $this->redirect(['index']);
    }

    /** Login server action id'ni qo'lda belgilash (avtomatik topish ishlamasa). */
    public function actionActionId()
    {
        $id = trim((string)Yii::$app->request->post('action_id', ''));
        if ($id !== '' && !preg_match('/^[0-9a-f]{40,42}$/', $id)) {
            Yii::$app->session->setFlash('danger', "Action id 40-42 ta hex belgi bo'lishi kerak.");

            return $this->redirect(['index']);
        }
        $s = EaiSession::current();
        $s->action_id = $id === '' ? null : $id;
        $s->touchSave();
        Yii::$app->session->setFlash('success', $id === '' ? "Action id o'chirildi (avtomatik topiladi)." : 'Action id saqlandi.');

        return $this->redirect(['index']);
    }

    private function client(): EaiClient
    {
        return EaiOsago::fromParams()->client();
    }
}
