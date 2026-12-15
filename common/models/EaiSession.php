<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * EAI akkaunt-sessiyasi (bitta qator). Admin panel login + tasdiqlash kodi orqali yaratadi,
 * `backend\eai\EaiClient` cookie'larni shu yerdan o'qiydi/yangilaydi.
 *
 * @property int $id
 * @property string|null $login
 * @property string|null $otp_id
 * @property string $status none|code_sent|active|expired
 * @property string|null $cookies JSON {name: value}
 * @property string|null $action_id
 * @property string|null $deployment_id
 * @property string|null $code_sent_at
 * @property string|null $verified_at
 * @property string|null $last_checked_at
 * @property string|null $last_error
 * @property string|null $updated_at
 */
class EaiSession extends ActiveRecord
{
    public const STATUS_NONE = 'none';
    public const STATUS_CODE_SENT = 'code_sent';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_EXPIRED = 'expired';

    public static function tableName(): string
    {
        return 'eai_session';
    }

    /** Bitta qatorni qaytaradi (yo'q bo'lsa yaratadi). Doim bazadan o'qiydi: worker uzoq yashaydi. */
    public static function current(): self
    {
        $row = static::find()->orderBy(['id' => SORT_ASC])->one();
        if ($row === null) {
            $row = new static(['status' => self::STATUS_NONE]);
            $row->save(false);
        }

        return $row;
    }

    /** Ustun/jadval yo'q (migratsiya o'tmagan) yoki baza xatosida false — arizalar eski yo'lda ketaversin. */
    public static function isActive(): bool
    {
        try {
            return static::find()->where(['status' => self::STATUS_ACTIVE])->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array<string,string> */
    public function getCookieJar(): array
    {
        $arr = $this->cookies ? json_decode($this->cookies, true) : [];

        return is_array($arr) ? $arr : [];
    }

    /** @param array<string,string> $jar */
    public function setCookieJar(array $jar): void
    {
        $this->cookies = json_encode($jar, JSON_UNESCAPED_UNICODE);
    }

    public function touchSave(): void
    {
        $this->updated_at = date('Y-m-d H:i:s');
        $this->save(false);
    }

    public function markExpired(string $reason): void
    {
        $this->status = self::STATUS_EXPIRED;
        $this->last_error = mb_substr($reason, 0, 500);
        $this->touchSave();
    }
}
