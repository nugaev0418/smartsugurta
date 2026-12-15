<?php

namespace console\controllers;

use backend\eai\EaiOsago;
use common\models\EaiSession;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * EAI akkaunt-sessiyasi (polisa YARATMAYDI). Admin panel o'rniga CLI orqali:
 *   php yii eai/send-code <email>   — emailga tasdiqlash kodini yuboradi
 *   php yii eai/verify <kod>        — kodni tasdiqlaydi, sessiyani saqlaydi
 *   php yii eai/discover            — login server action id topilishini tekshiradi (kod kerak emas)
 *   php yii eai/status              — sessiya holati (agentSaleSession bilan tekshiradi)
 * Token/cookie/kod chiqarilmaydi.
 */
class EaiController extends Controller
{
    public function actionSendCode(string $email): int
    {
        try {
            $info = EaiOsago::fromParams()->client()->requestCode($email);
            $this->stdout("Kod yuborildi (amal qilish: {$info['expiresIn']} s, uzunligi: {$info['codeLength']}).\n");

            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr('XATO: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    public function actionVerify(string $code): int
    {
        try {
            EaiOsago::fromParams()->client()->verifyCode($code);
            $s = EaiSession::current();
            $this->stdout("Sessiya faol (action id: " . substr((string)$s->action_id, 0, 8) . "…, cookie'lar soni: " . count($s->getCookieJar()) . ", nomlari: " . implode(',', array_keys($s->getCookieJar())) . ").\n");

            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr('XATO: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /** Login server action id'ni avtomatik topishni tekshiradi (login qilmaydi, kod kerak emas). */
    public function actionDiscover(): int
    {
        try {
            $r = EaiOsago::fromParams()->client()->findLoginActionIds();
            $this->stdout('deployment: ' . ($r['deployment'] ?? '-') . "\ntopildi: " . count($r['ids']) . " ta\n");
            foreach (array_slice($r['ids'], 0, 5) as $id) {
                $this->stdout('  ' . substr($id, 0, 10) . "…\n");
            }

            return $r['ids'] ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
        } catch (\Throwable $e) {
            $this->stderr('XATO: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    /** Login server action id'ni qo'lda belgilaydi (admin paneldagi "action id" bilan bir xil). */
    public function actionSetActionId(string $id): int
    {
        if (!preg_match('/^[0-9a-f]{40,42}$/', $id)) {
            $this->stderr("Action id 40-42 ta hex belgi bo'lishi kerak\n");

            return ExitCode::DATAERR;
        }
        $s = EaiSession::current();
        $s->action_id = $id;
        $s->touchSave();
        $this->stdout("Saqlandi.\n");

        return ExitCode::OK;
    }

    /**
     * Test polisa (egasi = haydovchi, 20 kun, Click). Avval avto/egasi/narx tekshiriladi; --create=1 bo'lsagina
     * createOsagoV2 chaqiriladi (EAI'da TO'LANMAGAN polisa yaratadi, to'lanmaydi).
     *   php yii eai/test-policy <raqam> <texSeriya> <texRaqam> <pasSeriya> <pasRaqam> <DD.MM.YYYY> <telefon> [--create=1]
     */
    public $create = 0;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), $actionID === 'test-policy' ? ['create'] : []);
    }

    public function actionTestPolicy(string $plate, string $techSeria, string $techNumber, string $pasSeria, string $pasNumber, string $birth, string $phone): int
    {
        try {
            $eai = EaiOsago::fromParams();
            $c = $eai->client();
            $c->assertSession();

            $plate = strtoupper(str_replace(' ', '', $plate));
            $techSeria = strtoupper($techSeria);
            $pasSeria = strtoupper($pasSeria);
            $dt = \DateTime::createFromFormat('d.m.Y', $birth);
            if (!$dt) {
                throw new \InvalidArgumentException('Tug\'ilgan sana DD.MM.YYYY bo\'lishi kerak');
            }
            // Bot (BotController::toIsoDate) kabi: sana + joriy vaqt, ".000Z".
            $birthIso = $dt->format('Y-m-d') . 'T' . date('H:i:s') . '.000Z';

            $v = $c->graphql(
                'query getVehicleByTechPassportAndLicensePlateV2($input: VehicleByTechPassportAndLicensePlateInputV2!) { vehicleByTechPassportAndLicensePlateV2(input: $input) { owner { ... on PersonV2 { firstName lastName pinfl __typename } ... on OrganizationV2 { inn name __typename } __typename } useTerritoryRegion { id name __typename } licensePlate model manufactureYear vehicleType { id name vehicleGroup { id name __typename } __typename } __typename } }',
                ['input' => ['techPassportSeries' => $techSeria, 'techPassportNumber' => $techNumber, 'licensePlateNumber' => $plate]],
                'getVehicleByTechPassportAndLicensePlateV2'
            )['vehicleByTechPassportAndLicensePlateV2'] ?? null;
            if (!$v) {
                throw new \RuntimeException('Avtomobil topilmadi');
            }
            $this->stdout("Avto: {$v['model']} ({$v['manufactureYear']}), hudud: {$v['useTerritoryRegion']['name']}, guruh: {$v['vehicleType']['vehicleGroup']['name']}, egasi: " . ($v['owner']['firstName'] ?? $v['owner']['name'] ?? '?') . "\n");

            $p = $c->graphql(
                'query getPersonByBirthdateV2($input: PersonByBirthdateInputV2!) { personByBirthdateV2(input: $input) { firstName lastName pinfl birthDate region { id __typename } district { id __typename } __typename } }',
                ['input' => ['passport' => ['number' => $pasNumber, 'seria' => $pasSeria], 'birthdate' => $birthIso, 'skipDriverLicense' => true]],
                'getPersonByBirthdateV2'
            )['personByBirthdateV2'] ?? null;
            if (!$p) {
                throw new \RuntimeException('Shaxs topilmadi (pasport/tug\'ilgan sana)');
            }
            $this->stdout("Shaxs: {$p['firstName']} {$p['lastName']}\n");
            if (($v['owner']['pinfl'] ?? null) !== $p['pinfl']) {
                throw new \RuntimeException('Kiritilgan shaxs avtomobil egasi emas (PINFL mos kelmadi) — polisa yaratilmaydi');
            }

            $seasons = $c->graphql('query getSeasonalInsurancesV2 { seasonalInsurancesV2 { id name days __typename } }', [], 'getSeasonalInsurancesV2')['seasonalInsurancesV2'] ?? [];
            $season = null;
            foreach ($seasons as $x) {
                if ((int)$x['days'] === 20) {
                    $season = $x;
                }
            }
            if (!$season) {
                throw new \RuntimeException('20 kunlik mavsum topilmadi');
            }

            $vehicle = ['licenseNumber' => $plate, 'techPassportNumber' => $techNumber, 'techPassportSeria' => $techSeria];
            $driver = ['passportBirthdate' => $birthIso, 'passportNumber' => $pasNumber, 'passportSeria' => $pasSeria];
            $calc = $c->graphql(
                'query calculateOsagoV2($input: CalculateOsagoInputV2!) { calculateOsagoV2(input: $input) { premium { amount currency __typename } sum { amount currency __typename } __typename } }',
                ['input' => [
                    'useTerritoryRegionId' => $v['useTerritoryRegion']['id'], 'driverRestriction' => true,
                    'seasonalInsuranceId' => $season['id'], 'vehicleGroupId' => $v['vehicleType']['vehicleGroup']['id'],
                    'vehicle' => $vehicle,
                    'insurant' => ['type' => 'PERSON', 'phoneNumber' => $phone, 'districtId' => $p['district']['id'], 'person' => ['passportSeria' => $pasSeria, 'passportNumber' => $pasNumber, 'passportBirthdate' => $birthIso]],
                    'drivers' => [$driver],
                ]],
                'calculateOsagoV2'
            )['calculateOsagoV2'] ?? null;
            $this->stdout("Narx (20 kun): {$calc['premium']['amount']} {$calc['premium']['currency']}\n");

            if (!$this->create) {
                $this->stdout("Tekshiruvlar OK. Polisa yaratish uchun --create=1 bilan qayta ishga tushiring.\n");

                return ExitCode::OK;
            }

            $payload = [
                'vehicle' => $vehicle,
                'owner' => ['isInsurant' => false, 'type' => 'PERSON', 'person' => ['passportNumber' => $pasNumber, 'passportSeria' => $pasSeria]],
                'insurant' => ['type' => 'PERSON', 'phoneNumber' => $phone, 'person' => ['passportNumber' => $pasNumber, 'passportSeria' => $pasSeria, 'passportBirthdate' => $birthIso], 'districtId' => $p['district']['id']],
                'drivers' => [$driver + ['relativeId' => '']],
                'billingGateway' => 'CLICK',
                'driverRestriction' => true,
                'seasonalInsuranceId' => $season['id'],
                'startAt' => date('Y-m-d', strtotime('+1 day')) . 'T' . date('H:i:s') . '.000Z',
            ];
            $r = $eai->run($payload);
            $this->stdout("POLISA YARATILDI: policyId={$r['policy_id']}\nTo'lov havolasi (to'lamang): {$r['payment_link']}\n");
            $st = $eai->policyStatus($r['policy_id']);
            $this->stdout("Holat: {$st['status']}, mukofot: " . json_encode($st['premium']) . ', to\'lovlar: ' . json_encode(array_map(fn($x) => [$x['gateway'], $x['status']], $st['payments'])) . "\n");

            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr('XATO: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }

    public function actionStatus(): int
    {
        $s = EaiSession::current();
        $this->stdout("Holat: {$s->status}\n");
        try {
            EaiOsago::fromParams()->probeSession();
            $this->stdout("agentSaleSession: OK\n");

            return ExitCode::OK;
        } catch (\Throwable $e) {
            $this->stderr('Sessiya faol emas: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
    }
}
