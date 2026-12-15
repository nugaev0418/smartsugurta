<?php

namespace backend\eai;

use common\models\EaiSession;
use Yii;

/**
 * EAI akkaunt-sessiyasi orqali OSAGO polisa yaratish fasadi (UzbekInvestOsago naqshida).
 * Payload — OsagoRequestBuilder::buildEaiPayload() natijasi. Promo-kod ISHLATILMAYDI (sayt ham bo'sh yuboradi).
 */
class EaiOsago
{
    public function __construct(private EaiClient $client)
    {
    }

    public static function fromParams(): self
    {
        $cfg = Yii::$app->params['eai'] ?? [];

        return new self(new EaiClient(EaiSession::current(), (bool)($cfg['verifySsl'] ?? true), (int)($cfg['timeout'] ?? 30)));
    }

    public function client(): EaiClient
    {
        return $this->client;
    }

    /** Sessiya tirikmi (health probe). Tirik bo'lmasa EaiSessionExpiredException. */
    public function probeSession(): void
    {
        $this->client->assertSession();
    }

    /**
     * Polisa yaratadi.
     *
     * @param array<string,mixed> $eaiPayload buildEaiPayload() natijasi
     * @return array{contract_id:string,policy_id:string,payment_id:string,payment_link:string}
     * @throws EaiSessionExpiredException sessiya o'lgan — qayta urinish foydasiz
     */
    public function run(array $eaiPayload): array
    {
        $this->client->assertSession();

        $input = [
            'vehicle' => $eaiPayload['vehicle'],
            'owner' => $eaiPayload['owner'],
            'insurant' => $eaiPayload['insurant'],
            'details' => [
                'drivers' => $eaiPayload['drivers'],
                'billingGateway' => $eaiPayload['billingGateway'],
                'driverRestriction' => $eaiPayload['driverRestriction'],
                'seasonalInsuranceId' => $eaiPayload['seasonalInsuranceId'],
                'startAt' => $eaiPayload['startAt'],
                'promocode' => '',
                'source' => 'WEBSITE',
            ],
        ];

        $data = $this->client->graphql(
            'mutation createOsagoV2($input: CreateOsagoInputV2!) { createOsagoV2(input: $input) { contractId policyId paymentId paymentLink __typename } }',
            ['input' => $input],
            'createOsagoV2',
            EaiClient::PATH_PAYMENT
        );

        $r = $data['createOsagoV2'] ?? null;
        if (empty($r['policyId']) || empty($r['paymentLink'])) {
            throw new \RuntimeException('EAI createOsagoV2: policyId/paymentLink qaytmadi');
        }

        return [
            'contract_id' => (string)($r['contractId'] ?? ''),
            'policy_id' => (string)$r['policyId'],
            'payment_id' => (string)($r['paymentId'] ?? ''),
            'payment_link' => (string)$r['paymentLink'],
        ];
    }

    /**
     * Polisa holati (PDF, to'lov).
     *
     * @return array{status:string,pdf_url:?string,premium:?float,payments:array}
     */
    public function policyStatus(string $policyId): array
    {
        $data = $this->client->graphql(
            'query policyByIdV2($id: UUID!) { getPolicyByIdV2(id: $id) { id startAt endAt pdfUrl status productName productCode payments { id gateway status paymentUrl __typename } premium { amount __typename } __typename } }',
            ['id' => $policyId],
            'policyByIdV2'
        );
        $p = $data['getPolicyByIdV2'] ?? [];

        return [
            'status' => (string)($p['status'] ?? ''),
            'pdf_url' => $p['pdfUrl'] ?? null,
            'premium' => isset($p['premium']['amount']) ? (float)$p['premium']['amount'] : null,
            'payments' => $p['payments'] ?? [],
        ];
    }
}
