<?php

use yii\db\Migration;

/**
 * Kechiktirilgan polisa arizalari: job butunlay yiqilganda foydalanuvchiga "tizim tiklanganda
 * yaratib, to'lov havolasini yuboraylikmi?" taklifi yuboriladi; rozi bo'lsa ariza shu yerda kutadi.
 * job_retry.deferral_id — operator qayta urinishi shu arizaga bog'lanadi (dublikat polisa bo'lmasligi uchun).
 */
class m261210_110000_create_osago_deferral extends Migration
{
    private const TEXTS = [
        'osago_defer_offer' => [
            "⚠️ Hozirda sug'urta tizimida (GAI / sug'urta kompaniyasi) uzilishlar bo'lmoqda, shu sababli sug'urtangizni hozir yaratib bo'lmadi.\n\nAgar shoshilinch bo'lmasa, tizim yaxshi ishlay boshlaganida sug'urtangizni avtomatik yaratib, to'lov havolasini sizga yuboramiz. Rozimisiz?",
            "⚠️ Сейчас в страховой системе (ГАИ / страховая компания) наблюдаются сбои, поэтому создать страховку сейчас не удалось.\n\nЕсли это не срочно, мы автоматически создадим страховку, как только система заработает нормально, и отправим вам ссылку на оплату. Согласны?",
        ],
        'osago_defer_btn_yes' => ["✅ Ha, tizim tiklanganda yarating", "✅ Да, создайте, когда система заработает"],
        'osago_defer_btn_no' => ["❌ Kerak emas", "❌ Не нужно"],
        'osago_defer_accepted' => [
            "✅ Qabul qilindi. Tizim yaxshi ishlay boshlashi bilan sug'urtangizni yaratib, to'lov havolasini shu yerga yuboramiz.",
            "✅ Принято. Как только система заработает нормально, мы создадим страховку и отправим ссылку на оплату сюда.",
        ],
        'osago_defer_declined' => [
            "Tushunarli. Keyinroq qayta urinib ko'rishingiz mumkin. Noqulaylik uchun uzr so'raymiz!",
            "Понятно. Вы можете попробовать позже. Приносим извинения за неудобства!",
        ],
        'osago_defer_done_prefix' => [
            "✅ Tizim tiklandi — siz kutgan sug'urta tayyor!",
            "✅ Система восстановлена — ваша страховка готова!",
        ],
        'osago_defer_already_done' => [
            "Sug'urtangiz allaqachon yaratilgan — yuqoridagi to'lov havolasidan foydalaning.",
            "Ваша страховка уже создана — воспользуйтесь ссылкой на оплату выше.",
        ],
        'osago_defer_failed' => [
            "Afsuski, sug'urtangizni yaratib bo'lmadi. Iltimos, arizani qaytadan yuboring yoki operator bilan bog'laning. Noqulaylik uchun uzr so'raymiz!",
            "К сожалению, создать страховку не удалось. Пожалуйста, отправьте заявку заново или свяжитесь с оператором. Приносим извинения!",
        ],
        'osago_defer_cancelled' => [
            "Kechiktirilgan sug'urta arizangiz bekor qilindi. Savollar bo'lsa operator bilan bog'laning.",
            "Ваша отложенная заявка на страховку отменена. По вопросам обратитесь к оператору.",
        ],
    ];

    public function safeUp()
    {
        $this->createTable('{{%osago_deferral}}', [
            'id' => $this->primaryKey(),
            'chat_id' => $this->bigInteger()->notNull(),
            'application_data' => $this->text()->notNull(),
            'failed_provider' => $this->tinyInteger()->notNull(),
            // 0 taklif, 1 rozi, 2 rad etdi, 3 javobsiz, 4 navbatda, 5 tayyor, 6 muvaffaqiyatsiz, 7 bekor qilindi
            'status' => $this->tinyInteger()->notNull()->defaultValue(0),
            'attempts' => $this->tinyInteger()->notNull()->defaultValue(0),
            'last_error' => $this->string(512)->null(),
            'police_id' => $this->integer()->null(),
            'offer_message_id' => $this->bigInteger()->null(),
            'created_at' => $this->timestamp()->defaultExpression('CURRENT_TIMESTAMP'),
            'answered_at' => $this->timestamp()->null(),
            'processed_at' => $this->timestamp()->null(),
            'done_at' => $this->timestamp()->null(),
        ]);
        $this->createIndex('{{%idx-osago_deferral-status}}', '{{%osago_deferral}}', 'status');
        $this->createIndex('{{%idx-osago_deferral-chat_id}}', '{{%osago_deferral}}', 'chat_id');

        $this->addColumn('{{%job_retry}}', 'deferral_id', $this->integer()->null()->after('retried_provider'));

        foreach (self::TEXTS as $keyword => [$uz, $ru]) {
            $this->insert('{{%text}}', ['keyword' => $keyword, 'uz' => $uz, 'ru' => $ru]);
        }
    }

    public function safeDown()
    {
        $this->delete('{{%text}}', ['keyword' => array_keys(self::TEXTS)]);
        $this->dropColumn('{{%job_retry}}', 'deferral_id');
        $this->dropTable('{{%osago_deferral}}');
    }
}
