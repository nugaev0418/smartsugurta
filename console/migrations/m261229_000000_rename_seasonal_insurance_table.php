<?php

use yii\db\Migration;

/**
 * Eski bazalarda mavsum jadvali `seasonalInsurance` nomida qolgan, model esa `season`ni o'qiydi.
 * `season` allaqachon bor bo'lsa hech narsa qilinmaydi.
 */
class m261229_000000_rename_seasonal_insurance_table extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%season}}', true) !== null) {
            return true;
        }

        // Windows'da olingan dump jadval nomini kichik harfga o'tkazadi.
        foreach (['{{%seasonalInsurance}}', '{{%seasonalinsurance}}'] as $old) {
            if ($this->db->getTableSchema($old, true) !== null) {
                $this->renameTable($old, '{{%season}}');
                break;
            }
        }

        return true;
    }

    public function safeDown()
    {
        // Qaytarilmaydi: model faqat `season` bilan ishlaydi.
        return true;
    }
}
