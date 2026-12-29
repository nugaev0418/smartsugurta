<?php

namespace backend\component\bot;

/**
 * Webhook so'rovi haqiqatan Telegramdan kelganini tekshiradi: setWebhook'da
 * berilgan `secret_token`ni Telegram har bir so'rovda HEADER sarlavhasida
 * qaytaradi.
 *
 * Qiymat `.env`dagi TELEGRAM_WEBHOOK_SECRET'da. O'rnatish tartibi:
 * `php yii webhook/generate-secret` → .env → `php yii webhook/set <url>`.
 */
class WebhookSecret
{
    public const ENV = 'TELEGRAM_WEBHOOK_SECRET';
    public const HEADER = 'X-Telegram-Bot-Api-Secret-Token';

    public static function configured(): string
    {
        return (string) getenv(self::ENV);
    }

    /** Telegram qabul qiladigan format: 1-256 ta A-Z, a-z, 0-9, _ yoki -. */
    public static function isValidFormat(string $secret): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,256}\z/', $secret) === 1;
    }

    /**
     * $expected bo'sh bo'lsa (hali sozlanmagan) so'rov o'tkaziladi — aks holda
     * kod serverga chiqishi bilan bot to'xtab qolardi.
     */
    public static function accepts(string $expected, ?string $received): bool
    {
        if ($expected === '') {
            return true;
        }

        return $received !== null && hash_equals($expected, $received);
    }
}
