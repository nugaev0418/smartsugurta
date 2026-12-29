<?php

use yii\db\Migration;
use yii\db\Query;

/**
 * Kod ishlatadigan, lekin bazada bo'lmagan bot matnlari. Matn yo'q bo'lsa bot bo'sh xabar yuborishga urinib,
 * oqim qotib qoladi (cheklangan sug'urta, haydovchi qarindoshligi, arizani tasdiqlash).
 * Faqat yo'q kalitlar qo'shiladi — admin panelda tahrirlangan matnlarga tegilmaydi.
 */
class m261229_010000_add_missing_bot_texts extends Migration
{
    private const TEXTS = [
        'Your application has been accepted and we will insure you within 3 minutes!' => [
            "✅ Arizangiz qabul qilindi! 3 daqiqa ichida sug'urtangizni rasmiylashtiramiz.",
            '✅ Ваша заявка принята! Оформим страховку в течение 3 минут.',
        ],
        'owner required message' => [
            "ℹ️ Cheklangan sug'urtada avtomobilni faqat ro'yxatga kiritilgan haydovchilar boshqarishi mumkin.",
            'ℹ️ При ограниченной страховке управлять автомобилем могут только водители из списка.',
        ],
        'If the car owner also needs to drive, he should be added as a driver! Should the car owner be added too?' => [
            "Avtomobil egasi ham mashina boshqarsa, uni haydovchi sifatida qo'shish kerak! Egasini ham qo'shaymi?",
            'Если владелец тоже будет управлять автомобилем, его нужно добавить как водителя! Добавить владельца?',
        ],
        'Yes' => ['✅ Ha', '✅ Да'],
        'No' => ["❌ Yo'q", '❌ Нет'],
        "This driver's driver's license was not found." => [
            'Bu haydovchining haydovchilik guvohnomasi topilmadi.',
            'Водительское удостоверение этого водителя не найдено.',
        ],
        "Indicate the driver's relationship." => [
            'Haydovchining qarindoshlik darajasini tanlang.',
            'Укажите степень родства водителя.',
        ],
        'Not related' => ['Qarindosh emas', 'Не родственник'],
        'Father' => ['Otasi', 'Отец'],
        'Mother' => ['Onasi', 'Мать'],
        'Husband' => ['Eri', 'Муж'],
        'Wife' => ['Xotini', 'Жена'],
        'Son' => ["O'g'li", 'Сын'],
        'Girl' => ['Qizi', 'Дочь'],
        'Big brother' => ['Akasi', 'Старший брат'],
        'Little brother' => ['Ukasi', 'Младший брат'],
        'Big sister' => ['Opasi', 'Старшая сестра'],
        'Little sister' => ['Singlisi', 'Младшая сестра'],
        'phone ask again' => [
            "Telefon raqami noto'g'ri. Qayta kiriting (namuna: <code>901234567</code>) yoki <b>📲 Raqamni yuborish</b> tugmasini bosing.",
            'Неверный номер телефона. Введите ещё раз (пример: <code>901234567</code>) или нажмите <b>📲 Отправить номер</b>.',
        ],
    ];

    public function safeUp()
    {
        foreach (self::TEXTS as $keyword => [$uz, $ru]) {
            $exists = (new Query())->from('{{%text}}')->where(['keyword' => $keyword])->exists($this->db);
            if (!$exists) {
                $this->insert('{{%text}}', ['keyword' => $keyword, 'uz' => $uz, 'ru' => $ru]);
            }
        }
    }

    public function safeDown()
    {
        // Matnlar admin panelda tahrirlangan bo'lishi mumkin — o'chirilmaydi.
        return true;
    }
}
