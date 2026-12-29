<?php

namespace console\controllers;

use common\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;
use yii\helpers\Console;

/**
 * Admin panel foydalanuvchisi:
 *   php yii admin/create [username=admin] — parol so'raladi (ekranda ko'rinmaydi), barcha bo'limlarga ruxsat
 *   beriladi. Foydalanuvchi mavjud bo'lsa paroli yangilanadi.
 */
class AdminController extends Controller
{
    private const PERMISSION = '/*';
    private const MIN_PASSWORD_LENGTH = 12;

    public function actionCreate(string $username = 'admin'): int
    {
        $password = $this->readPassword();
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $this->stderr('XATO: parol kamida ' . self::MIN_PASSWORD_LENGTH . " belgi bo'lishi kerak.\n");

            return ExitCode::USAGE;
        }

        $user = User::findOne(['username' => $username]) ?? new User(['username' => $username, 'email' => $username . '@localhost']);
        $user->status = User::STATUS_ACTIVE;
        $user->setPassword($password);
        $user->generateAuthKey();
        if (!$user->save()) {
            $this->stderr('XATO: ' . implode(' ', $user->getFirstErrors()) . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $auth = Yii::$app->authManager;
        $permission = $auth->getPermission(self::PERMISSION);
        if ($permission === null) {
            $permission = $auth->createPermission(self::PERMISSION);
            $auth->add($permission);
        }
        if ($auth->getAssignment(self::PERMISSION, $user->id) === null) {
            $auth->assign($permission, $user->id);
        }

        $this->stdout("Tayyor: {$username}\n");

        return ExitCode::OK;
    }

    private function readPassword(): string
    {
        $this->stdout("Yangi parol: ");
        $hide = DIRECTORY_SEPARATOR === '/';
        if ($hide) {
            system('stty -echo');
        }
        $password = (string) Console::stdin();
        if ($hide) {
            system('stty echo');
            $this->stdout("\n");
        }

        return rtrim($password, "\r\n");
    }
}
