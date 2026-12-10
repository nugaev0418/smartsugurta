<?php

use yii\db\Migration;

/**
 * Tashqi tizimlar holati monitoringi (GAI, IIB, Gross, Uzbekinvest):
 *  - system_health_check — har bir tekshiruv natijasi (passiv: gross_api_log'dan; faol: test so'rovi);
 *  - system_health_state — har komponentning joriy (gisterezisdan o'tgan) holati.
 * Holat kodlari: 0 = noma'lum, 1 = yaxshi, 2 = uzilish bilan, 3 = ishlamayapti.
 */
class m261210_100000_create_system_health_tables extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%system_health_check}}', [
            'id' => $this->primaryKey(),
            'component' => $this->string(32)->notNull(),
            'source' => $this->string(16)->notNull(), // passive | active
            'status' => $this->tinyInteger()->notNull(),
            'success_rate' => $this->smallInteger()->null(), // foiz, faqat passiv
            'samples' => $this->integer()->null(),
            'latency_ms' => $this->integer()->null(), // faqat faol
            'error' => $this->string(512)->null(),
            'created_at' => $this->timestamp()->defaultExpression('CURRENT_TIMESTAMP'),
        ]);
        $this->createIndex('{{%idx-system_health_check-component-created}}', '{{%system_health_check}}', ['component', 'source', 'created_at']);
        $this->createIndex('{{%idx-system_health_check-created}}', '{{%system_health_check}}', 'created_at');

        $this->createTable('{{%system_health_state}}', [
            'component' => $this->string(32)->notNull(),
            'status' => $this->tinyInteger()->notNull()->defaultValue(0),
            'pending_status' => $this->tinyInteger()->null(),
            'pending_count' => $this->tinyInteger()->notNull()->defaultValue(0),
            'since' => $this->timestamp()->null(),
            'last_error' => $this->string(512)->null(),
            'last_checked_at' => $this->timestamp()->null(),
        ]);
        $this->addPrimaryKey('{{%pk-system_health_state}}', '{{%system_health_state}}', 'component');
    }

    public function safeDown()
    {
        $this->dropTable('{{%system_health_state}}');
        $this->dropTable('{{%system_health_check}}');
    }
}
