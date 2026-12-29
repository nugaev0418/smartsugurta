# Docker'da ishga tushirish

## Tarkib

| Xizmat | Vazifasi | Qachon ishlaydi |
|---|---|---|
| `db` | MySQL 8.0 | doim |
| `migrate` | migratsiyalar, bir marta ishlab tugaydi | har `up`da |
| `web` | Apache + PHP 8.1: webhook, Mini App, admin panel (`127.0.0.1:8080`) | doim |
| `*-queue` (6 ta) | navbat workerlari | `--profile workers` |
| `scheduler` | timerlar: to'lov tekshiruvi, health, eslatmalar | `--profile cron` |

`frontend/` ishga tushirilmaydi (loyihada deyarli ishlatilmaydi).

## Birinchi sozlash

1. `.env.docker.example`dan `.env.docker` nusxa oling va to'ldiring (qiymatlar qo'shtirnoqsiz).
   `TELEGRAM_WEBHOOK_SECRET`, `COOKIE_VALIDATION_KEY` va parollar uchun tasodifiy satr yozing.
2. `backend/config/params-local.php` va `console/config/params-local.php` mavjud bo'lishi shart
   (provayder parollari; imagega kirmaydi, konteynerga faqat o'qish uchun ulanadi).
3. Ishga tushiring:

```powershell
docker compose up -d --build
```

Admin panel: http://127.0.0.1:8080

## ngrok va webhook

```powershell
ngrok http 127.0.0.1:8080
```

Chiqqan `https://...ngrok-free.app` manzilini webhook qilib o'rnating:

```powershell
docker compose exec -u www-data web php yii webhook/set https://MANZIL.ngrok-free.app/bot/start
```

- **Bitta botning bitta webhook'i bo'ladi.** Ishlab turgan botni lokalga ulasangiz, server xabar olmay qoladi.
  Lokal ish uchun @BotFather'da alohida test bot oching.
- Serverga qaytarish: serverda `php yii webhook/set https://DOMEN/bot/start`.
- ngrok qayta ishga tushsa manzil o'zgaradi — `webhook/set`ni takrorlang.
- Bepul ngrok'da brauzer (jumladan Mini App) birinchi ochilishda ogohlantirish sahifasini ko'rsatadi:
  "Visit Site"ni bosing. Telegram webhook'iga bu ta'sir qilmaydi.

## Workerlar va timerlar

```powershell
docker compose --profile workers up -d
```

```powershell
docker compose --profile workers --profile cron up -d
```

Bular **haqiqiy** Gross / Uzbekinvest / EAI / Paynet bilan ishlaydi: botda yuborilgan ariza haqiqiy shartnoma
yaratadi. Uzbekinvest bitta akkauntda bitta sessiyaga ruxsat beradi, shuning uchun server ishlayotgan paytda
lokal `scheduler` yoki `uzbek-invest-queue` serverdagi sessiyani uzib qo'yadi.

Workerlarsiz bot menyulari va qidiruvlar ishlaydi, lekin yuborilgan ariza navbatda kutib qoladi.

## Lokal bazani ko'chirish

Toza bazada bot matnlarining bir qismi yo'q, shuning uchun mavjud bazani ko'chirish kerak.
**`down -v` konteyner bazasini o'chiradi.**

```powershell
mysqldump -h MySQL-8.0 -u FOYDALANUVCHI -p --single-transaction --set-gtid-purged=OFF --no-tablespaces --default-character-set=utf8mb4 --result-file=local.sql smart
```

```powershell
docker compose down -v
```

```powershell
docker compose up -d --wait db
```

```powershell
docker compose cp local.sql db:/tmp/local.sql
```

```powershell
docker compose exec db sh -c 'MYSQL_PWD=$MYSQL_ROOT_PASSWORD mysql -uroot --default-character-set=utf8mb4 $MYSQL_DATABASE < /tmp/local.sql'
```

```powershell
docker compose up -d
```

`local.sql`da shaxsiy ma'lumotlar bor — ishlatib bo'lgach o'chiring.

## Server (HTTPS bilan)

1. Docker'ni o'rnating, kodni ko'chiring, `.env.docker` va `params-local.php` fayllarini yarating.
2. Domen DNS'da serverga qarasin. Loyiha ildizida `.env` yarating (compose o'qiydi):

```
DOMAIN=example.uz
COMPOSE_PROFILES=https,workers,cron
```

3. `docker compose up -d --build`
4. Admin yarating: `docker compose exec -u www-data web php yii admin/create`
5. Webhook: `docker compose exec -u www-data web php yii webhook/set https://example.uz/bot/start`

Yangi (bo'sh) bazada mavsum jadvali va bot matnlarining bir qismi yo'q — `text` va `season` jadvallarini
mavjud bazadan ko'chiring, aks holda ariza yaratilmaydi.

Bir vaqtda ikki joyda (server va lokal) `uzbek-invest-queue` yoki `scheduler` ishlatmang: Uzbekinvest bitta
sessiyaga ruxsat beradi.

## Kundalik buyruqlar

Kod imagega yoziladi: o'zgartirgandan keyin qayta build qiling.

```powershell
docker compose up -d --build
```

```powershell
docker compose logs -f web
```

```powershell
docker compose exec web tail -f backend/runtime/logs/app.log
```

```powershell
docker compose --profile workers --profile cron down
```
