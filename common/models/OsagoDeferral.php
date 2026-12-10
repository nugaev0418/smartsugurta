<?php

namespace common\models;

/**
 * Kechiktirilgan polisa arizasi (OsagoDeferralService boshqaradi). Holat o'tishlari faqat
 * atomik updateAll(..., ['status' => eski]) orqali — bir ariza ikki marta yaratilmasligi uchun.
 *
 * @property int $id
 * @property int $chat_id
 * @property string $application_data OsagoApplicationData (JSON)
 * @property int $failed_provider Police::PROVIDER_*
 * @property int $status STATUS_*
 * @property int $attempts avto-navbatdagi muvaffaqiyatsiz urinishlar
 * @property string|null $last_error
 * @property int|null $police_id
 * @property int|null $offer_message_id
 * @property string|null $created_at
 * @property string|null $answered_at
 * @property string|null $processed_at
 * @property string|null $done_at
 */
class OsagoDeferral extends \yii\db\ActiveRecord
{
    public const STATUS_OFFERED = 0;    // taklif yuborildi, javob kutilmoqda
    public const STATUS_ACCEPTED = 1;   // rozi — tizim tiklanishini kutmoqda
    public const STATUS_DECLINED = 2;   // rad etdi
    public const STATUS_EXPIRED = 3;    // javob bermadi
    public const STATUS_PROCESSING = 4; // navbatga qo'yildi
    public const STATUS_DONE = 5;       // polis yaratildi
    public const STATUS_FAILED = 6;     // urinishlar tugadi
    public const STATUS_CANCELLED = 7;  // admin bekor qildi

    /** Avto-navbatda shuncha marta yiqilsa — FAILED. */
    public const MAX_ATTEMPTS = 3;

    public static function tableName(): string
    {
        return 'osago_deferral';
    }

    /** @return array<int,string> */
    public static function statusNames(): array
    {
        return [
            self::STATUS_OFFERED => 'Taklif yuborildi',
            self::STATUS_ACCEPTED => 'Kutmoqda (rozi)',
            self::STATUS_DECLINED => 'Rad etdi',
            self::STATUS_EXPIRED => 'Javob bermadi',
            self::STATUS_PROCESSING => 'Navbatda',
            self::STATUS_DONE => 'Yaratildi',
            self::STATUS_FAILED => 'Muvaffaqiyatsiz',
            self::STATUS_CANCELLED => 'Bekor qilindi',
        ];
    }

    public function getApplicationArray(): array
    {
        return json_decode($this->application_data, true) ?: [];
    }
}
