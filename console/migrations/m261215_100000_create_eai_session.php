<?php

use yii\db\Migration;

/**
 * EAI (eai.uz, Granite) akkaunt-sessiyasi bilan polisa yaratish:
 *  - eai_session: bitta qatorli jadval — login (email), OTP id, sessiya cookie'lari. Sessiyani admin
 *    panel (backend) kod orqali yaratadi, navbat worker'i (console) o'qiydi — shuning uchun fayl emas, DB.
 *  - setting.eai_tashkent_enabled: Toshkent (01/10) raqamlarini EAI orqali sug'urtalashni yoqish kaliti.
 */
class m261215_100000_create_eai_session extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%eai_session}}', [
            'id' => $this->primaryKey(),
            'login' => $this->string(190)->null(),
            'otp_id' => $this->string(64)->null(),
            'status' => $this->string(16)->notNull()->defaultValue('none'), // none | code_sent | active | expired
            'cookies' => $this->text()->null(),                              // JSON: {name: value}
            'action_id' => $this->string(64)->null(),                        // Next.js login server action id
            'deployment_id' => $this->string(64)->null(),
            'code_sent_at' => $this->dateTime()->null(),
            'verified_at' => $this->dateTime()->null(),
            'last_checked_at' => $this->dateTime()->null(),
            'last_error' => $this->string(500)->null(),
            'updated_at' => $this->dateTime()->null(),
        ]);

        $this->addColumn('{{%setting}}', 'eai_tashkent_enabled', $this->tinyInteger()->notNull()->defaultValue(0));
    }

    public function safeDown()
    {
        $this->dropColumn('{{%setting}}', 'eai_tashkent_enabled');
        $this->dropTable('{{%eai_session}}');
    }
}
