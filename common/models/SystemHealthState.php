<?php

namespace common\models;

/**
 * Tashqi komponentning joriy holati (gisterezisdan o'tgan — bitta tasodifiy xato bilan o'zgarmaydi).
 *
 * @property string $component
 * @property int $status
 * @property int|null $pending_status
 * @property int $pending_count
 * @property string|null $since
 * @property string|null $last_error
 * @property string|null $last_checked_at
 */
class SystemHealthState extends \yii\db\ActiveRecord
{
    public const COMPONENT_GAI = 'gai';
    public const COMPONENT_IIB = 'iib';
    public const COMPONENT_GROSS = 'gross';
    public const COMPONENT_UZBEKINVEST = 'uzbekinvest';
    public const COMPONENT_EAI_ACCOUNT = 'eai_account';

    public const STATUS_UNKNOWN = 0;
    public const STATUS_OK = 1;
    public const STATUS_DEGRADED = 2;
    public const STATUS_DOWN = 3;

    public static function tableName(): string
    {
        return 'system_health_state';
    }

    /** @return array<string,string> komponent => nomi */
    public static function componentNames(): array
    {
        return [
            self::COMPONENT_GAI => 'GAI (avtomobil ma\'lumotlari)',
            self::COMPONENT_IIB => 'IIB (shaxs/pasport ma\'lumotlari)',
            self::COMPONENT_GROSS => 'Gross Insurance',
            self::COMPONENT_UZBEKINVEST => 'Uzbekinvest',
            self::COMPONENT_EAI_ACCOUNT => 'EAI akkaunt sessiyasi',
        ];
    }

    /** @return array<int,string> */
    public static function statusNames(): array
    {
        return [
            self::STATUS_UNKNOWN => '❔ noma\'lum',
            self::STATUS_OK => '✅ yaxshi ishlayapti',
            self::STATUS_DEGRADED => '⚠️ uzilish bilan ishlayapti',
            self::STATUS_DOWN => '⛔ ishlamayapti',
        ];
    }

    /** Admin paneldagi Tabler rang klassi. */
    public static function statusColor(int $status): string
    {
        return match ($status) {
            self::STATUS_OK => 'green',
            self::STATUS_DEGRADED => 'yellow',
            self::STATUS_DOWN => 'red',
            default => 'secondary',
        };
    }

    /** Berilgan komponentlarning barchasi STATUS_OK holatidami (yozuv yo'q bo'lsa — yo'q). */
    public static function isHealthy(array $components): bool
    {
        if ($components === []) {
            return true;
        }

        $statuses = static::find()
            ->select(['status', 'component'])
            ->where(['component' => $components])
            ->indexBy('component')
            ->column();

        foreach ($components as $component) {
            if ((int)($statuses[$component] ?? self::STATUS_UNKNOWN) !== self::STATUS_OK) {
                return false;
            }
        }

        return true;
    }
}
