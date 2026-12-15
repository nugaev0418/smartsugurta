# EAI (eai.uz, Granite) sessiyali API — kuzatuv natijalari

Holat: **login + lookup + narx + qoralama aniq; polisa yaratish (create) va sessiya cookie nomi hali yo'q** (2026-12-15, eai.har + eai2.har).
Token/cookie/parol/kod/PINFL/pasport/email qiymatlari bu yerga yozilmaydi.

## Umumiy
- Front: Next.js (RSC + server actions). Kabinet: `https://eai.uz/oz/cabinet/income/sell/osago?osago=<n>`; to'lov: `/oz/cabinet/income/sell/payment?id=<uuid>` → Click.
- GraphQL: `POST https://eai.uz/api/granite/graphql`, sarlavhalar `content-type: application/json`, `x-app-name` (qiymatini kodga olishda HAR'dan tekshirish). `https://eai.uz/api/bff/graphql` — o'quv/kabinet so'rovlari (`myLearningCompletion`).
- Auth sarlavhasi (Authorization) so'rovlarda **yo'q** → sessiya HttpOnly cookie orqali (Chrome HAR'da cookie/Set-Cookie yashirilgan, nomi/muddati noma'lum).

## Login (2 bosqich)
1. `POST /api/granite/login-otp` (alohida endpoint, JSON): `mutation sendEmailCode($email: String!) { sendEmailCode(email:$email){ id expiresIn expiresAt codeLength } }` → kod emailga ketadi, `id` = OTP sessiya id. Telefon uchun shunga o'xshash SMS mutation bor (hali ko'rilmagan). Sozlama: `query otpConfig { otpConfig { codeLength smsExpiresIn emailExpiresIn } }` (graphql endpoint).
2. Tasdiqlash — **Next.js server action**: `POST /oz/login`, `content-type: multipart/form-data`, sarlavha `next-action: <actionId>`. Maydonlar: `1_id` (OTP id), `1_phone`, `1_email`, `1_method=email`, `1_channel=sms`, `1_code` (har raqam alohida maydon, `1_code`×codeLength), `0`. Javob `text/x-component` (RSC), sessiya cookie shu javobda o'rnatiladi (HAR'da ko'rinmaydi).
   - ⚠ `next-action` id Next.js deploy'ida o'zgarishi mumkin — klient uni `/oz/login` sahifasi JS'idan (yoki har safar login sahifasini yuklab) olishi kerak. Zaxira: sessiyani brauzerdan olingan cookie sifatida admin panelga qo'lda kiritish.
3. Keyin `query agentSaleSession { currentSession { agentAgencyID requiresAgentOnboarding agentSaleAgencyID agentUnregisteredKaskoAllowed } }` — sessiya tekshiruvi (probe uchun yaroqli).

## Sotuv oqimi (GraphQL)
- `getSeasonalInsurancesV2` → `seasonalInsurancesV2{id name days}`: 1 yil (365), 6 oy (180), 20 kun (20). (`SeasonalInsuranceCatalog` GUID'lari EAI bilan mosligini tekshirish.)
- `getVehicleByTechPassportAndLicensePlateV2(input:{techPassportSeries, techPassportNumber, licensePlateNumber})` → `owner{PersonV2{firstName middleName lastName pinfl birthDate address district{id} region{id}} | OrganizationV2{inn name address}}`, `techPassport{issuedAt series number}`, `useTerritoryRegion{id name}`, `licensePlate model manufactureYear engineNumber bodyNumber color seatCount vehicleType{id name vehicleGroup{id name}}`.
- `getPersonByPinflV2(input:{passport:{seria,number}, pinfl, skipDriverLicense})` va `getPersonByBirthdateV2(input:{passport:{seria,number}, birthdate, skipDriverLicense})` → `firstName lastName middleName firstNameEn lastNameEn passport{seria number} idCard{seria number} driverLicense{seria number} pinfl birthDate region{id} district{id}`.
- `relativesV2` → `[{id externalId name}]` (qarindoshlik ro'yxati).
- `calculateOsagoV2(input)` → `premium{amount currency} sum{amount currency} discounts{name sum{…}} governmentBenefit{category applied requiresDocument reasonCode amount{…}}`. Input: `useTerritoryRegionId`, `driverRestriction`, `seasonalInsuranceId`, `vehicleGroupId`, `vehicle{licenseNumber, techPassportNumber, techPassportSeria}`, `insurant{type:PERSON, phoneNumber, districtId, person{passportSeria, passportNumber, passportBirthdate}}`, `drivers[{passportBirthdate, passportNumber, passportSeria}]`. (Bu `EuroAsia::calculateOsago` ga yaqin — mavjud `OsagoRequestBuilder::buildEaiPayload` bilan solishtirish.)
- `saveSaleDraft(input)` → `Boolean`; faqat qoralama (`draftKey` uuid, `product:"OSAGO"`, `step`: details→owner→applicant→insurancePeriod→relatives→confirmation→payment, `amountMinor` tiyinda). Polisa YARATMAYDI.

## Polisa yaratish va holat (eai3.har)
- `POST https://eai.uz/api/granite/payment` (alohida endpoint, GraphQL formatida, `x-app-name: Website`):
  `mutation createOsagoV2($input: CreateOsagoInputV2!) { createOsagoV2(input:$input){ contractId policyId paymentId paymentLink } }`
  Input: `vehicle{licenseNumber, techPassportNumber, techPassportSeria}`, `owner{isInsurant:false, type:"PERSON", person{passportNumber, passportSeria}}`, `insurant{type:"PERSON", phoneNumber, person{passportNumber, passportSeria, passportBirthdate}, districtId}`, `details{drivers[{passportBirthdate, passportNumber, passportSeria, relativeId}], billingGateway:"CLICK", driverRestriction, seasonalInsuranceId, startAt (ISO, 24 belgi), promocode:"" (bo'sh!), source:"WEBSITE"}`.
  Sayt `promocode`ni BO'SH yuboradi — bizda ham bo'sh bo'ladi (eski `LUQCK` ishlatilmaydi). Javobda `paymentLink` (Click) bor.
- Holat: `query policyByIdV2($id: UUID!) { getPolicyByIdV2(id:$id){ id startAt endAt pdfUrl status productName productCode payments{ id gateway status paymentUrl } premium{amount} } }`. Ko'rilgan `status`: `CREATED`, `NO_MOVEMENT`; to'lovdan keyin (`ACTIVE` — mavjud `PolicePaymentChecker::checkEai` shunga tayanadi) `pdfUrl` to'ladi. Payment `gateway: CLICK`, `status: CREATED`.
- `policyInsurantPhone($id)` — sug'urtalanuvchi telefoni (kerak emas).

## Login-test natijasi (2026-12-15, `php yii eai/send-code` + `eai/verify`) — ISHLADI
- Sessiya cookie'si: bitta, `website_sid` (verify javobida o'rnatiladi). Muddati hali o'lchanmagan.
- Login server action id login sahifasi chunk'ida `(0,n(14535).$)("<40hex>")` shaklida (createServerReference emas); `sendEmailCode`/`login-otp` bor chunk'da. Klient shuni topadi (`EaiClient::discoverActionIds`), saqlangan id birinchi sinaladi.
- Server action so'rovi muvaffaqiyatli bo'lishi uchun `next-router-state-tree` HAR'dagi aynan qiymat bo'lishi SHART (noto'g'ri bo'lsa HTTP 500). Eskirgan kod: HTTP 200, `{"message":"Kodining muddati tugagan"}`.
- OTP amal qilish muddati 60 s, uzunligi 6.

## Hali yo'q
1. Sessiya muddati va 401/o'lik sessiya xatti-harakati (`agentSaleSession` bo'sh qaytadimi yoki xato beradimi).
3. Telefon (SMS) OTP mutation'i; hozircha faqat email oqimi ko'rilgan.
4. Billing gateway'lar: faqat `CLICK` ko'rildi (Payme/Uzum mavjudligi noma'lum).
