<?php

namespace console\controllers;

use backend\component\bot\WebhookSecret;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Telegram webhook'ini boshqarish:
 *   php yii webhook/generate-secret — TELEGRAM_WEBHOOK_SECRET uchun tasodifiy qiymat
 *   php yii webhook/set <url>       — webhook'ni .env'dagi secret_token bilan o'rnatadi
 *   php yii webhook/info            — joriy webhook holati
 */
class WebhookController extends Controller
{
    public function actionGenerateSecret(): int
    {
        $this->stdout(WebhookSecret::ENV . '=' . Yii::$app->security->generateRandomString(48) . "\n");

        return ExitCode::OK;
    }

    /** @param string $url to'liq manzil, masalan https://example.uz/bot/start */
    public function actionSet(string $url): int
    {
        $secret = WebhookSecret::configured();
        if (!WebhookSecret::isValidFormat($secret)) {
            $this->stderr('XATO: .env ichida ' . WebhookSecret::ENV . " yo'q yoki formati noto'g'ri (A-Z a-z 0-9 _ -, 256 tagacha).\n");

            return ExitCode::CONFIG;
        }
        if (!str_starts_with($url, 'https://')) {
            $this->stderr("XATO: URL https:// bilan boshlanishi kerak.\n");

            return ExitCode::USAGE;
        }

        $reply = Yii::$app->telegram->setWebhook($url, '', $secret);
        if (empty($reply['ok'])) {
            $this->stderr('XATO: ' . ($reply['description'] ?? 'Telegramdan javob kelmadi') . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("Webhook o'rnatildi: {$url}\n");

        return ExitCode::OK;
    }

    public function actionInfo(): int
    {
        $reply = Yii::$app->telegram->endpoint('getWebhookInfo', [], false);
        if (empty($reply['ok'])) {
            $this->stderr('XATO: ' . ($reply['description'] ?? 'Telegramdan javob kelmadi') . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout(json_encode($reply['result'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        return ExitCode::OK;
    }
}
