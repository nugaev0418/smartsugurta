# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Muloqot tili

Foydalanuvchiga barcha javoblar **faqat o'zbek tilida** yoziladi (kod, commit xabarlari va fayl
ichidagi izohlar kabi texnik narsalar o'z holicha qoladi — bu qoida faqat foydalanuvchiga ko'rinadigan
matnga tegishli).

## Loyiha haqida

Bu — **Yii2 Advanced Project Template** asosidagi PHP ilova bo'lib, Telegram bot orqali avtomobil OSAGO
sug'urta polisi sotadigan tizim (`smartsugurtabot`). Polisalar ikkita tashqi provayder orqali
rasmiylashtiriladi — **EuroAsia (EAI)** GraphQL API va **Gross Insurance** (login/captcha/cookie asosida
"screen-scraping" qiluvchi klient), shuningdek **Uzbekinvest** va **Kafolat** orqali (batafsil quyida),
to'lovlar esa **Paynet** (`flagship.paynet.uz`) orqali amalga oshiriladi.
Loyihada uchta standart Yii2 tier bor: `common`, `backend` (admin panel + bot webhook + Mini App API),
`frontend` (deyarli ishlatilmaydi, faqat `SiteController`), `console` (queue worker/migratsiya).

## Ishlab chiqish buyruqlari

Barcha buyruqlar loyiha ildizidan (`composer.json` joylashgan joydan) ishga tushiriladi.

```bash
composer install                     # bog'liqliklarni o'rnatish

php init --env=Development            # environments/dev dan config fayllarini nusxalash (birinchi sozlashda)

php yii migrate                       # console/migrations dagi migratsiyalarni qo'llash
php yii migrate/create <name>         # yangi migratsiya yaratish

# Navbat buyrug'ining nomi komponent id'sidan Inflector::camel2id() orqali olinadi
# (`grossQueue` -> `gross-queue`) — camelCase shaklida ishlamaydi.
php yii paynet-queue/listen            # Paynet to'lov navbatini ishga tushirish
php yii gross-queue/listen             # Gross Insurance polisa navbatini ishga tushirish
php yii broadcast-queue/listen         # bot orqali ommaviy xabar yuborish navbati
php yii ersp-queue/listen              # "Mening avtolarim" ERSP sug'urta tekshiruvi navbati

php yii reminder/expiry-check          # sug'urta muddati tugashi haqida eslatma (systemd timer chaqiradi)
php yii reminder/check-uninsured       # sug'urtasiz avtolarni ERSP tekshiruviga yuborish (osago-check.timer)
php yii police-check/eai               # to'lov kutilayotgan polislarni tekshirish — eai | gross | uzbekinvest
                                      # (police-check@<provayder>.timer har daqiqada; veb URL/curl EMAS)
php yii health/check                   # GAI/IIB/Gross/Uzbekinvest holatini tekshirish (health-check.timer, 5 daq)
php yii health/check --passiveOnly=1   # test so'rovlarisiz, faqat gross_api_log bo'yicha
php yii health/status                  # joriy holatni ko'rsatish
```

### Docker

`docker compose up -d --build` — `db` + `migrate` + `web` (`127.0.0.1:8080`); workerlar va timerlar alohida
profillarda (`--profile workers`, `--profile cron`), chunki haqiqiy sug'urta/to'lov tizimlari bilan ishlaydi.
Sozlamalar `.env.docker`da. Fayllar `docker/` va `docker-compose.yml`da, qo'llanma: `docs/DOCKER.md`.
Yangi systemd timer qo'shsangiz `docker/scheduler.sh`ga, yangi navbat qo'shsangiz `docker-compose.yml`ga ham qo'shing.

### Testlar (Codeception + PHPUnit)

```bash
codecept build                        # test yordamchi klasslarni generatsiya qilish
codecept run                          # BARCHA app'lar (common, frontend, backend) testlarini ishga tushirish
codecept run unit                     # faqat unit testlar
codecept run unit UserTest            # bitta test klassi
codecept run unit UserTest:testName   # bitta test metodi
```

Test yuritish uchun alohida bootstrap fayli bor: `yii_test` (`YII_ENV=test`, `common/config/test*.php` va
`console/config/test*.php` fayllarini qo'shib yuklaydi). Har bir tier (`common`, `frontend`, `backend`) o'z
`codeception.yml`iga ega; ildizdagi `codeception.yml` ularning barchasini birlashtiradi.

### Muhit o'zgaruvchilari

`.env` faylida (`.env.example`dan nusxa) `TELEGRAM_BOT_TOKEN` bo'lishi kerak — `common/eleirbag/Telegram`
komponenti (`telegram` ilova komponenti sifatida ro'yxatdan o'tgan) shu orqali ishlaydi. DB ulanishi
`common/config/main-local.php` da (MySQL 8.0, DB nomi `smart`).

`TELEGRAM_WEBHOOK_SECRET` — `bot/start` so'rovi Telegramdan kelganini tekshirish uchun
(`backend/component/bot/WebhookSecret.php`): mos `X-Telegram-Bot-Api-Secret-Token` bo'lmasa 403.
**Bo'sh bo'lsa tekshiruv o'chiq** (log'ga soatiga bir marta ogohlantirish yoziladi). O'rnatish:
`php yii webhook/info` (joriy URL) → `php yii webhook/generate-secret` → `.env`ga qo'shish →
`php yii webhook/set <url>`. Webhook'ni faqat shu buyruq bilan o'rnating: `secret_token`siz `setWebhook`
chaqirilsa Telegram sarlavhani yubormaydi va bot barcha so'rovlarni rad etadi.

## Arxitektura

### Telegram bot — yagona webhook, registry-asosidagi FSM (holat mashinasi)

`backend/controllers/BotController.php` (~220 qator) — endi faqat **dispatcher**: webhook so'rovini
qabul qiladi, umumiy infratuzilmani (`BotMessenger`, `BotTextService`, `BotUserState`, `WebhookGuard`,
`BotUserOnboarding`) ishga tushiradi, `BotContext`ni quradi va uni `BotCommandRouter`/`BotStageRegistry`ga
uzatadi. Bot logikasining o'zi `backend/component/bot/` papkasida, mas'uliyatlarga bo'lingan holda yashaydi:

- **`BotContext`** (`backend/component/bot/BotContext.php`) — bitta webhook so'rovi davomida stage-handler
  klasslarga uzatiladigan obyekt: `chat_id`/`text`/`data`/`telegram` haqiqiy propertylar, qolgan hamma narsa
  (`page`, `phone`, `lisenceNumber`, `drivers`, `lang` va h.k.) `__get`/`__set` magic metodlari orqali
  **bitta JSON blob**ga o'qiladi/yoziladi — `Botuser.data` ustunida, `chat_id` bo'yicha
  (`backend/component/bot/BotUserState.php`). Yangi maydon qo'shish uchun alohida DB ustuni kerak emas —
  shunchaki `$ctx->newField` deb yozsa bo'ladi (format eski koddan o'zgarmagan, faqat joyi ko'chgan).
- **Sahifa konstantalari** `backend/models/Pages.php` da (`Pages::PHONE`, `Pages::CONFIRM_PAGE` va h.k.)
  aniqlangan.
- **Dispatch**: `actionStart()` avval `BotCommandRouter::route($ctx)`ni chaqiradi — bu joriy sahifadan
  qat'i nazar ishlaydigan global buyruqlarni (Main menu, Wallet, Support, admin tugmalari va h.k.)
  tekshiradi. Agar hech biri mos kelmasa, `BotStageRegistry::get($ctx->page)->handle($ctx)` orqali joriy
  sahifaga mos stage-handler klassga yo'naltiriladi.
- **Naqsh — stage-handler klasslar** (`backend/component/bot/stage/`): har bir `Pages::X` (yoki bir nechta
  yaqin bog'liq sahifa, masalan `VehicleLookupStageHandler` uchtasini — `LISENCE_NUMBER`/`TEXPASS_SERIA`/
  `TEXPASS_NUMBER`— bitta klassda boshqaradi) `BotStageInterface`ni amalga oshiradi: `show(BotContext $ctx,
  array $params = [])` (klaviaturani ko'rsatadi, `$ctx->page`ni saqlaydi) va `handle(BotContext $ctx)`
  (foydalanuvchi javobini tekshiradi, keyingi bosqichga o'tkazadi). Bosqichlar orasidagi o'tish **to'g'ridan-
  to'g'ri konstruktor orqali in'ektsiya qilingan bog'liqliklar** orqali amalga oshiriladi (masalan
  `PhoneStageHandler` konstruktorida `VehicleLookupStageHandler`ni oladi) — `Pages::`ga asoslangan yashirin
  registry-qidiruv emas, shuning uchun "kim kimni chaqiradi" kod o'qishda darhol ko'rinadi.
  **Yangi bosqich qo'shish**: (1) `Pages::` konstantasi qo'shish, (2) yangi `*StageHandler` klass yozish
  (yoki mavjudiga metod qo'shish), (3) `BotController::buildStageRegistry()`ga bitta `register()` qatori
  qo'shish — `actionStart()`ning o'ziga tegilmaydi.
- **Umumiy klasslar**: `BotMessenger` (barcha Telegram-yuborish operatsiyalari), `BotTextService`
  (`Text` modelidan ko'p tilli matn — `$ctx->getMText($keyword)`/`getKeywordText($text)`, tugma matnini
  kod ichida hardcode qilmang), `WebhookGuard` (update-takrorlanish keshi + chat-bo'yicha mutex-qulf),
  `BotUserOnboarding` (yangi foydalanuvchi yaratish + tarix yozish).
- **Bir vaqtda bitta so'rov**: har bir `chat_id` uchun `Yii::$app->mutex` orqali lock olinadi
  (`WebhookGuard::tryLock`) — parallel xabarlar navbatga tushadi, ikkinchisi "so'rovingiz ishlanmoqda" deb
  javob qaytaradi. Telegramning qayta yuborgan (`update_id` takrorlangan) webhooklari cache orqali
  filtrlanadi.
- **Texnik ishlar rejimi**: `Setting::getBotStatus()`/`getPoliceStatus()`/`getPaymentStatus()` orqali bot,
  polisa yaratish va to'lov qismlarini alohida-alohida o'chirib qo'yish mumkin (admin paneldan).
  `Setting::getMyVehiclesStatus()` esa "🚗 Mening avtolarim" bo'limini (bot va Web App'da) hamma
  foydalanuvchi uchun yoqish/o'chirish uchun — standart holat o'chirilgan (0), admin panel →
  "Bot sozlamalari"dan yoqiladi; o'chiq bo'lsa bo'lim hech kimga (admin ham) ko'rinmaydi.

### Telegram Mini App (WebApp) — botdan mustaqil, xizmatlarni qayta ishlatuvchi JSON API

`backend/controllers/WebAppController.php` — Telegram Mini App uchun JSON API (`backend/web/webapp/` da
frontend joylashgan). Bot bilan umumiy biznes qoidalari `backend/component/insurance/` papkasidagi
servislarga chiqarilgan va ikkalasi ham shulardan foydalanadi: `SeasonalInsuranceCatalog` (3 mavsum —
GUID/kun/`period_type`, yagona manba), `VehicleLookupService`/`OwnerLookupService`/`DriverLookupService`
(`EuroAsiaService` ustidan normalizatsiya qatlami), `OsagoRequestBuilder` (`OsagoApplicationData` DTO'dan
EAI va Gross so'rov massivlarini quradi) va `OsagoSubmissionService` (EAI'ga to'g'ridan-to'g'ri yuborish
yoki Gross navbatiga qo'yish qarori + `Police` yozuvini saqlash). WebApp o'zining alohida oqimiga ega
(bosqichma-bosqich `actionInit` → `actionVehicle` → `actionOwner` → `actionDriver` → `actionCalculate` →
`actionSubmit` endpointlar, `Pages::` FSM'siz — har so'rovda kerakli ma'lumot to'liq yuboriladi).

**Muhim**: `OsagoSubmissionService::submit($data, $botuser)` (bot `ConfirmStageHandler` va `WebAppController::actionSubmit()`
ikkalasi chaqiradi) arizani navbatga qo'yadi: Toshkent (`01`/`10`) raqami + `Setting::isEaiTashkentEnabled()` +
`EaiSession::isActive()` bo'lsa **EAI akkaunt navbati**ga (`eaiQueue`, quyida), aks holda `Setting::getOsagoProvider()`
(Gross | Uzbekinvest). Eski sinxron "promo-kodli to'g'ridan-to'g'ri EAI" yo'li (`$allowDirectEaiForTashkent`,
`params['osago']['enableDirectEaiForTashkent']`, `"promocode"=>"LUQCK"`) olib tashlangan — qaytarmang.
Mode'lar: `gross`/`uzbekinvest`/`eai` — uchalasi ham navbatga qo'yilgan holat (natija keyinroq, worker tugagach).

Root darajadagi `web-app/` papka — bu Mini App'ning Claude Design orqali chizilgan maketi
(`Avtosugurta MiniApp.dc.html` + `support.js`), ishlab turgan kod emas.

### Sug'urta provayderlari (lookup: EAI | Kafolat; polisa: Gross | Uzbekinvest)

- **EuroAsia (EAI)** — `backend/component/EuroAsiaService.php` + `backend/models/EuroAsia.php` +
  `backend/component/*Extractor.php`/`*DTO.php` juftliklari (GraphQL javoblarini DTO'ga aylantiradi:
  `CalculateOsagoDTO`, `CreateOsagoDTO`, `PersonByPinflDTO`, `PolicyByIdDTO` va h.k.). Har bir DTO'ning
  o'ziga mos `*Extractor` klassi bor — GraphQL javobini shu DTO'ga map qiladi.
- **Gross Insurance** — `backend/gross/GrossOsago.php` + `GrossOsagoClient.php` — login, captcha va
  cookie-sessiya asosida ishlaydigan, brauzer sifatida saytga so'rov yuboruvchi klient. Sessiya cookie'si
  `@runtime/gross/gross_cookie.txt` da (`GrossOsago::fromParams()`; to'lov tekshiruvi —
  `gross_cookie_check.txt`), captcha esa har login uchun `sys_get_temp_dir()`dagi vaqtinchalik faylga yoziladi
  va darhol o'chiriladi — manba papkasiga (`backend/gross/`) hech narsa yozilmaydi, chunki serverda u
  www-data uchun yozib bo'lmaydi.
  **Endpointlar (2026-12 holatiga, sayt so'rovlarini kuzatib tasdiqlangan):**
  - ERSP lookup (vehicle, pinfl-v2, is-pensioner, passport-birth-date-v2, driver-summary-v2,
    driver-coefficient, inn) — `POST https://api.gross.uz/api/provider/get-data`, tana
    `{"url": "https://ersp-proxy.gross.uz/api/provider/<yo'l>", "payload": {...}}`, sarlavhalar
    `Authorization: Bearer …` + `X-Osago-User`/`X-Osago-Sign-Ts`/`X-Osago-Sign`
    (`GrossOsagoClient::providerRequest()`). Eski `osago.gross.uz/api/ersp-integration-v3/endpoints/provider.php`
    endi 403 qaytaradi — qaytarmang.
  - Token va imzo sarlavhalari sessiya bilan olingan `/osago/index.php?ln=2` HTML'idan ajratiladi
    (`window.provider_host`, `window.api_token`, `window.api_sign_headers`, `submit_url`, `submit_headers`) —
    `GrossOsagoClient::getApiConfig()`, 120 s keshlanadi, 401/403 bo'lsa yangilanadi. Imzo vaqtga bog'liq.
  - Akkauntga bog'liq `user_id` va `sender_pinfl` ham shu sahifadan o'qiladi (`parseAccount()`), shuning uchun
    login o'zgarsa kodga tegilmaydi; `params['gross']['userId'|'senderPinfl']` faqat zaxira.
  - Shartnoma — `POST https://api.gross.uz/api/osgo/contract/create` (imzo sarlavhalari bilan, `Authorization`siz).
  - Telefon: `phoneNumberChecker`ga `"+998 97 910 05 53"`, shartnomadagi `applicant.phone`ga `" 97 910 05 53"`
    (`GrossOsagoClient::formatPhoneLikeSite()`).
  - To'lov: `epolis_oplata.php` ga forma POST (Click `payment_method=5`, Payme `4` + `payme_type=cabinet`),
    havola `extractPaymentLink()` bilan olinadi. To'lov holati — `GET /epolis/check_oplata.php?anketa_id=…`,
    javob `SUCCESS` bo'lsa to'langan (sayt o'zi ham shu so'rovni muntazam yuboradi).
  - Saytdagi `GET api.gross.uz/api/black/list/check` va `premium/calculate` faqat ekran uchun — kodda yo'q.

  Bu integratsiya sinxron emas —
  `backend/queue/GrossOsagoJob.php` orqali `grossQueue`ga navbatga qo'yiladi (qayta urinishlar,
  `maxAttempts`/`retryDelay`/`maxRounds` bilan — oxirgi commitlar shu qayta-urinish logikasi ustida
  ishlangan).
- **Kafolat (kafolat.uz)** — faqat **lookup + narx hisoblash** uchun EAI'ning muqobili (polisa
  yaratmaydi): `backend/component/KafolatService.php` + `backend/kafolat/KafolatClient.php`, sozlamasi
  `params['kafolat']` (`baseUrl`, `verifySsl`). Natijani EAI bilan **bir xil DTO'larda** qaytaradi, shuning
  uchun bot/WebApp o'zgarishsiz ishlaydi; lekin Kafolat kamroq maydon beradi (`pinfl`, `districtId`,
  `useTerritoryRegionId`, `vehicleGroupId`, alohida ism/familiya yo'q — DTO'da `null`). Xato kodi
  `636` (`KafolatService::ERR_NO_LICENSE`) = shaxs bor, haydovchilik guvohnomasi yo'q. Qaysi lookup
  provayderi ishlatilishi admin paneldan tanlanadi: `Setting::getLookupProvider()` →
  `Setting::LOOKUP_EAI` (standart, ustun/DB bo'lmasa ham) yoki `LOOKUP_KAFOLAT`; tanlovni
  `VehicleLookupService`/`OwnerLookupService`/`DriverLookupService`/`PremiumCalculationService` o'zlari
  qiladi (testlar uchun konstruktorda `$provider` bilan majburlash mumkin).

**Ikki xil provayder tanlovi bor, ularni aralashtirmang**: lookup/narx (`getLookupProvider()`: EAI |
Kafolat) va polisa yaratish (`getOsagoProvider()`: Gross | Uzbekinvest).

### Queue'lar (yii2-queue, DB drayver)

Alohida DB-navbat kanallari bor, har biri `console/config/main.php` va `backend/config/main.php` da
komponent sifatida e'lon qilingan va `bootstrap`da ishga tushiriladi:

- `paynetQueue` → `backend/queue/PaynetQueue.php` — Paynet orqali to'lovni amalga oshiradi.
- `grossQueue` → `backend/queue/GrossOsagoJob.php` — Gross Insurance orqali polisa yaratadi.
- `uzbekInvestQueue` → `backend/queue/UzbekInvestOsagoJob.php` — Uzbekinvest (APEX sales-platform,
  captcha'siz login/cookie, `backend/uzbekinvest/UzbekInvestClient.php` + `UzbekInvestOsago.php`) orqali
  polisa yaratadi. Provayder admin paneldan tanlanadi (`Setting::getOsagoProvider()`, standart Gross),
  `OsagoSubmissionService::submit()` shunga qarab `grossQueue` yoki `uzbekInvestQueue`ga yuboradi.
  `Police.anketa_id` = Uzbekinvest shartnoma raqami; to'lov `php yii police-check/uzbekinvest` orqali portfeldan
  tekshiriladi. Login/parol `params-local.php` → `'uzbekinvest'`. Buyruq: `php yii uzbek-invest-queue/listen`,
  faqat BITTA worker (`deploy/systemd/uzbek-invest-queue.service`). Uzbekinvest bir akkauntda FAQAT BITTA
  faol sessiyaga ruxsat beradi, shuning uchun worker, cron va login-test bitta umumiy sessiyadan foydalanadi
  (`UzbekInvestOsago::sharedStorageDir()`), brauzerdan ishlash uchun esa admin panel → Bot sozlamalari →
  "Uzbekinvest pauza" (pauzada bot kirmaydi, yangi arizalar Gross'ga yo'naladi, vaqt tugagach o'zi tugaydi).
- `eaiQueue` → `backend/queue/EaiOsagoJob.php` — **EAI akkaunt-sessiyasi** (eai.uz, Granite) orqali polisa yaratadi,
  faqat Toshkent raqamlari. Klient `backend/eai/EaiClient.php` + fasad `EaiOsago.php` (API tavsifi:
  `docs/EAI_SESSION_API.md`: login = `sendEmailCode` + Next.js server action `POST /oz/login`, polisa =
  `createOsagoV2` @ `/api/granite/payment` promo-kodsiz, holat = `policyByIdV2`). Sessiya cookie'lari DB'da
  (`eai_session`, bitta qator, `common/models/EaiSession.php`) — admin panel → "EAI akkaunt" (`EaiAccountController`)
  da email + emailga kelgan kod kiritiladi; kodni odam kiritgani uchun sessiya o'lsa avtomatik qayta login YO'Q.
  Yoqish kaliti: `setting.eai_tashkent_enabled` (Bot sozlamalari). **Fallback**: EAI'da polisa yaratilmagan bo'lsa
  (sessiya tugagan yoki urinishlar tugagan) job arizani darhol `Setting::getOsagoProvider()` provayderiga
  (pauzada Gross) o'tkazadi; polisa yaratilgandan keyin hech qachon (dublikat). Buyruq `php yii eai-queue/listen`,
  faqat BITTA worker (`deploy/systemd/eai-queue.service`). To'lov tekshiruvi — mavjud `police-check/eai`.
  Health komponenti `eai_account` (`probeSession()`, faqat funksiya yoqilgan bo'lsa). `next-action` id sayt
  deploy'ida o'zgaradi — klient uni login sahifasi chunk'laridan topadi, bo'lmasa admin panelda qo'lda kiritiladi.
- `broadcastQueue` → `backend/queue/BroadcastSendJob.php` / `BroadcastDeleteJob.php` — botdan ommaviy
  xabar yuborish/o'chirish.
- `erspQueue` → `backend/queue/ErspLookupJob.php` — "Mening avtolarim" bo'limidagi "✅ Tekshirish"
  bosilganda ersp.e-osgo.uz'dan (captcha+AI, `backend/ersp/ErspVehicleClient.php`) avtomobilning
  amaldagi sug'urta polisalarini olib, `SavedVehicle` (`common/models/SavedVehicle.php`) jadvaliga
  keshlaydi. Bitta avtomobil uchun ketma-ket tekshiruvlar orasida kamida
  `SavedVehicle::CHECK_COOLDOWN_SECONDS` (10 daqiqa) o'tishi shart — bu ersp.e-osgo.uz'ga ortiqcha
  so'rov yubormaslik uchun; cheklov `SavedVehicle::canCheckNow()`/`secondsUntilNextCheck()` orqali
  bot (`MyVehiclesStageHandler::triggerCheck()`) va Web App (`WebAppController::actionMyVehicleCheck()`)
  ikkalasida ham serverda tekshiriladi (faqat "✅ Tekshirish" tugmasini yashirish yetarli emas).

`erspQueue` tekshiruvi `SavedVehicle::enqueueCheck($chatId, $delay)` orqali yuboriladi (cooldown ichida
hurmat qilinadi). U avtomobil qo'shilganda (bot va Web App), "✅ Tekshirish" bosilganda va kunlik
`php yii reminder/check-uninsured` (`deploy/systemd/osago-check.timer`, 05:00, jim — `chatId=null`)
buyrug'ida ishlatiladi: amaldagi polisasi yo'q avtomobillar har kuni qayta tekshiriladi.
`reminder/expiry-check` (09:00) esa 7/3/1 kunlik eslatmadan tashqari, amaldagi polisasi yo'q (oxirgi
~36 soatda muvaffaqiyatli tekshirilgan) avtomobillarga `osago_no_policy_reminder` matnini har 7 kunda
bir marta yuboradi (dedup: `osago_expiry_reminder` jadvalida `milestone_days = 0`).

**Polisa job'i butunlay muvaffaqiyatsiz bo'lganda** (`GrossOsagoJob`/`UzbekInvestOsagoJob` barcha
urinishlardan keyin) — `backend/component/insurance/JobRetryService::offerRetry()` ikki narsani
**parallel** qiladi:
1. **Foydalanuvchiga kechiktirish taklifi** (`OsagoDeferralService::offer()`, jadval `osago_deferral`,
   model `common/models/OsagoDeferral.php`): "tizim tiklanganda yaratib, to'lov havolasini
   yuboraylikmi?" — tugmalar `defer:<id>:1|0` (`BotCommandRouter` → `answer()`). Rozi bo'lsa
   `STATUS_ACCEPTED` — admin panel → "Kechiktirilgan arizalar" (`OsagoDeferralController`) dan
   `dispatch()` orqali navbatga qo'yiladi (o'tib ketgan boshlanish sanasi bugunga suriladi).
   Matnlar `Text` jadvalida (`osago_defer_*`).
2. **Operatorga qayta urinish tugmalari** (admin online bo'lsa, `Setting::getAdminOnline()`; callback
   `jobretry:`); `TIMEOUT_SECONDS` (600 s) ichida javob bo'lmasa `JobRetryTimeoutJob`. Taklif yuborilgan
   bo'lsa bekor qilish/taymaut foydalanuvchiga uzilish xabarini YUBORMAYDI (taklif o'z kuchida).

**Dublikatdan himoya**: deferral id `queueForProvider(..., $deferralId)` orqali job'ga
(`GrossOsagoJob`/`UzbekInvestOsagoJob::$deferralId`, `job_retry.deferral_id`) uzatiladi; job boshida
`isClosed()` (DONE/CANCELLED bo'lsa hech narsa qilmaydi), polis saqlangach `markDone()`. Qayta urinish
yiqilsa yangi taklif yuborilmaydi — `onJobFailed()` (avto-navbatdagi ariza `MAX_ATTEMPTS`=3 dan keyin
FAILED). Barcha holat o'tishlari (JobRetry ham, OsagoDeferral ham) atomik `updateAll(..., ['status' => eski])`.
Taklif yuborib bo'lmasa — avvalgi xatti-harakat ("kuting" yoki `userFailureMessage()`).

**Avto-navbat**: `php yii health/check` oxirida `OsagoDeferralService::expireStale()` (javobsiz taklif
24 soatda EXPIRED; 7 kun kutgan ACCEPTED → FAILED + xabar; 2 soatdan ortiq PROCESSING → qayta kutishga)
va `dispatchReady()` — GAI + IIB + joriy sug'urta kompaniyasi `SystemHealthState::STATUS_OK` bo'lsa
(va polisa bo'limi yoqilgan bo'lsa) ACCEPTED arizalarni `DISPATCH_BATCH` (5) tadan, oralarida 60 s bilan
navbatga qo'yadi; navbatda 5 ta bo'lsa yangisi qo'yilmaydi. Flag: `console/config/params.php` →
`'osago' => ['autoDispatchDeferred' => true]` (konsol `backend/config/params.php`ni o'qimaydi!).
Holat "noma'lum" bo'lsa (arizalar ham, faol test ham yo'q) avto-navbat ishlamaydi — shuning uchun
`health.probe` test ma'lumotlarini sozlash kerak.

**To'lov tekshiruvi** (`php yii police-check/<provayder>`) mantig'i
`backend/component/insurance/PolicePaymentChecker.php`da: status=0 polislarni tekshiradi, to'langanini
faollashtiradi (PDF → foydalanuvchiga va buyurtmalar kanaliga, foydalanuvchi/referal bonusi). Har bir
polis alohida try/catch'da; takroriy faollashtirishdan `Police::claimActivation()` himoya qiladi. Bu
ilgari `PoliceController` veb action'larida bo'lib, cron `curl` bilan chaqirilardi — qaytarmang.

Navbat workerlari alohida process sifatida ishga tushiriladi (`php yii <kanal>/listen`), veb-so'rov ichida
emas — shuning uchun to'lov/polisa natijasi bot foydalanuvchisiga **keyinroq**, worker ishini tugatgach
yuboriladi (odatda `Yii::$app->telegram->sendMessage()` to'g'ridan-to'g'ri yoki `BotMessenger` orqali).
Productionda `erspQueue` uchun tayyor systemd xizmat fayli bor: `deploy/systemd/ersp-queue.service`
(o'rnatish/boshqarish buyruqlari fayl ichidagi izohlarda) — kodni serverga deploy qilgandan keyin
`systemctl restart ersp-queue` bilan workerni qayta ishga tushirish kerak.

### Tizim holati monitoringi (GAI, IIB, sug'urta kompaniyalari)

`backend/component/health/`: komponentlar — `gai` (avtomobil), `iib` (shaxs/pasport), `gross`,
`uzbekinvest` (`common/models/SystemHealthState::COMPONENT_*`); holatlar — noma'lum / yaxshi / uzilish
bilan / ishlamayapti (`STATUS_*`). `php yii health/check` (`deploy/systemd/health-check.timer`, 5 daq):
- **Passiv**: so'nggi 20 daqiqadagi `gross_api_log` yozuvlari — `HealthEvaluator::componentForLabel()`
  label → komponent xaritasi (yangi API qadami qo'shsangiz shu yerga ham qo'shing); urinishlar emas,
  **run** (`run_id`) darajasida hisoblanadi, kamida 3 ta run bo'lsa ovoz beradi (≥80% yaxshi, <30% ishlamayapti).
  Gross login urinishlari ham (`label = 'login'`, `GrossOsago::logLogin()`) yoziladi.
- **Faol** (`HealthProbe`): test avtomobil/shaxs bo'yicha lookup (joriy lookup provayderi orqali, keshsiz)
  va Gross/Uzbekinvest sessiya tekshiruvi (`probeSession()`, har 15 daq; Uzbekinvest pauzada o'tkaziladi).
  Polis yaratilmaydi. Test ma'lumotlari `console/config/params-local.php` → `'health' => ['probe' => [...]]`
  (berilmasa faqat passiv).
- Yakuniy holat — ikkalasidan yomonrog'i; ketma-ket 2 baholashda tasdiqlansa o'zgaradi (gisterezis,
  `HealthEvaluator::nextState()`). O'zgarishda log kanaliga (+ kanal alohida bo'lsa adminga) xabar.
  Natijalar `system_health_check` (7 kun saqlanadi) va `system_health_state` jadvallarida; admin panel →
  "Tizim holati" (`SystemHealthController`). `SystemHealthState::isHealthy([...])` — boshqa kod uchun
  (rejadagi kechiktirilgan arizalar avto-navbati shunga tayanadi).

### Paynet to'lov integratsiyasi

`common/models/Paynet.php` — har bir Paynet terminali (login) uchun alohida yozuv, o'zining
`api_token`i bilan (admin panelda generatsiya/rotatsiya qilinadi, `PaynetController::actionToken` orqali —
tokenni yangilash eskisini bekor qiladi). `backend/models/PaynetAPI2.php` — Paynet'ning tashqi API'siga
haqiqiy so'rov yuboruvchi klient. Ichki (backend-uchun-backend) to'lov endpointlari haqida batafsil
ma'lumot `docs/PAYNET_PAY_API.md` da — **diqqat: bu hujjat `Pay5sd4fs5df41Controller` nomli controllerni
tasvirlaydi, lekin joriy kodda bunday fayl yo'q** (faqat admin-CRUD `PaynetController` mavjud) — hujjatni
qo'llashdan oldin controller haqiqatan mavjudligini tekshiring.

### Ma'lumotlar modeli (asosiy jadvallar, `common/models/`)

`User`/`LoginForm` — admin panel foydalanuvchilari (RBAC, `authManager` → `yii\rbac\DbManager`).
`Botuser` — Telegram foydalanuvchisi + `data` JSON holat blobi. `Police` — yaratilgan sug'urta polisasi.
`Payment` — to'lov buyurtmasi (Paynet navbati shu yerga yozadi/o'qiydi). `Owner`/`Driver`/`Vehicle`/
`Relative` — polisa uchun kiritilgan shaxs/avtomobil ma'lumotlari. `SeasonalInsurance` — mavsumiy
sug'urta variantlari (1 yil/6 oy/20 kun — qattiq kodlangan GUID/kun/`period_type` qiymatlari
`backend/component/insurance/SeasonalInsuranceCatalog.php`da, bot va WebApp ikkalasi uchun ham yagona
manba). `Setting` —
kalit-qiymat global sozlamalar (bot/police/payment on-off). `Text` — ko'p tilli bot matnlari. `History` —
foydalanuvchi xabarlari logi. `Broadcast`/`BroadcastLog` — ommaviy xabar yuborish. `Deeplink` — bot uchun
deeplink/referral kuzatuvi.

### Marketing atributsiyasi va referal

`/start <payload>` buyrug'i `DeeplinkService` (admin yaratgan `Deeplink` kodlari) va `ReferralService`
(`ref_...` taklif havolalari, `backend/component/`) orqali ishlanadi; ikkalasi ham
`MarketingAttributionService`ga yozadi — `marketing_attribution` (har user uchun bitta qator,
`MarketingAttribution`) va `marketing_touch` (`MarketingTouch`, har bir tegish) jadvallarining **yagona
yozish nuqtasi**. Attribution `upsert()` (`INSERT ... ON DUPLICATE KEY UPDATE`) bilan yoziladi:
`first_source`/`first_campaign`/`first_seen_at` faqat qator birinchi yaratilganda yoziladi va hech qachon
qayta yozilmaydi (race-safe, unique `user_id`). Hisobotlar — `MarketingReportService` (funnel, konversiya
first/last touch bo'yicha, so'rovnoma (`SurveyStageHandler`) javoblari kesimi, CSV eksport), admin panelda
`MarketingDashboardController`; komissiya stavkalari — `MarketingCommissionRate`.

### Telegram API wrapper

`common/eleirbag/Telegram.php` (~64KB) — Telegram Bot API'ning to'liq qo'lda yozilgan wrapper klassi
(`sendMessage`, `getData`, klaviatura yordamchilari va h.k.), `telegram` ilova komponenti sifatida
`common`, `backend` va `console` konfiguratsiyalarida ro'yxatdan o'tgan (`bot_token` — `.env`dagi
`TELEGRAM_BOT_TOKEN`). `TelegramErrorLogger.php` — shu klass uchun xatoliklarni loglash yordamchisi.

## Muhim eslatmalar

- `backend/gross/` papkasidagi eski `gross_cookie.txt`, `captcha.jpg`, `loginpage.txt`,
  `backend/gross/responses/` — Gross integratsiyasining eski debug/runtime artefaktlari (kod endi ularga
  yozmaydi), qo'lda tahrirlanmaydi.
- Ildizdagi `uzbek/`, `police.php`, `police_result.html` — `.gitignore`dagi qo'lda sinov/eksperiment
  skriptlari (Uzbekinvest va ERSP prototiplari), ishlab turgan kodning qismi emas; ularga tayanmang.
- Botga yangi bosqich qo'shganda naqshga rioya qiling: `Pages::` konstantasi → `backend/component/bot/stage/`da
  `BotStageInterface`ni amalga oshiruvchi klass (yoki mavjudiga metod) → `BotController::buildStageRegistry()`ga
  bitta `register()` qatori. Bosqichlar orasidagi o'tish kerak bo'lsa, tegishli stage-handler klassni
  konstruktor orqali in'ektsiya qiling (registry orqali emas — faqat `actionStart()`ning yakuniy dispatchi
  registrydan foydalanadi).
- Bot (`ConfirmStageHandler::handle()`) va Mini App (`WebAppController::actionSubmit()`) ariza yuborish
  bosqichida endi bitta umumiy `OsagoSubmissionService::submit()`ni chaqiradi — EAI/Gross branch qarori,
  `Police` yozish va Gross navbatiga qo'yish mantig'i endi bitta joyda. Har ikkalasi ham o'z ma'lumotlarini
  `OsagoApplicationData`ga moslab (Bot: `OsagoApplicationData::fromBotState($ctx)`, WebApp: to'g'ridan-
  to'g'ri property tayinlash) shu servisga uzatadi. Validatsiya/xato-xabarlar va input-parsing esa hali ham
  har birida o'ziga xos (presentation-ga xos, ataylab birlashtirilmagan).
