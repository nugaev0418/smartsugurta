<?php

namespace common\models;

/**
 * Bitta holat tekshiruvi natijasi (SystemHealthService yozadi).
 *
 * @property int $id
 * @property string $component SystemHealthState::COMPONENT_*
 * @property string $source SOURCE_PASSIVE | SOURCE_ACTIVE
 * @property int $status SystemHealthState::STATUS_*
 * @property int|null $success_rate
 * @property int|null $samples
 * @property int|null $latency_ms
 * @property string|null $error
 * @property string|null $created_at
 */
class SystemHealthCheck extends \yii\db\ActiveRecord
{
    public const SOURCE_PASSIVE = 'passive';
    public const SOURCE_ACTIVE = 'active';

    public static function tableName(): string
    {
        return 'system_health_check';
    }
}
