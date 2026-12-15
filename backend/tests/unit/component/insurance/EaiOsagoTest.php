<?php

namespace backend\tests\unit\component\insurance;

use backend\eai\EaiClient;
use backend\eai\EaiOsago;
use backend\eai\EaiSessionExpiredException;
use common\models\EaiSession;
use PHPUnit\Framework\TestCase;

/** EaiOsago::run() so'rov shakli (promo-kodsiz!) va xato holatlari — tarmoq/DB'siz (soxta klient). */
class EaiOsagoTest extends TestCase
{
    private function payload(): array
    {
        return [
            'vehicle' => ['licenseNumber' => '01A123BC', 'techPassportNumber' => '1234567', 'techPassportSeria' => 'AAA'],
            'owner' => ['isInsurant' => false, 'type' => 'PERSON', 'person' => ['passportNumber' => '1', 'passportSeria' => 'AA']],
            'insurant' => ['type' => 'PERSON', 'phoneNumber' => '998901234567'],
            'drivers' => [['passportBirthdate' => '1990-01-01T00:00:00.000Z', 'passportNumber' => '2', 'passportSeria' => 'AB', 'relativeId' => '']],
            'billingGateway' => 'CLICK',
            'driverRestriction' => true,
            'seasonalInsuranceId' => 'season-1',
            'startAt' => '2026-12-20T00:00:00.000Z',
        ];
    }

    private function fakeClient(array $response, ?\Throwable $assertThrows = null, array &$captured = []): EaiClient
    {
        return new class(new EaiSession(), $response, $assertThrows, $captured) extends EaiClient {
            public function __construct(EaiSession $s, private array $response, private ?\Throwable $assertThrows, private array &$captured)
            {
                parent::__construct($s);
            }

            public function assertSession(): void
            {
                if ($this->assertThrows) {
                    throw $this->assertThrows;
                }
            }

            public function graphql(string $query, array $variables, string $operation, string $path = self::PATH_GRAPHQL, bool $authExpiredThrows = true): array
            {
                $this->captured = ['operation' => $operation, 'path' => $path, 'variables' => $variables];

                return $this->response;
            }
        };
    }

    public function testRunBuildsCreateInputWithEmptyPromocodeAndReturnsPaymentLink(): void
    {
        $captured = [];
        $client = $this->fakeClient(['createOsagoV2' => ['contractId' => 'c1', 'policyId' => 'p1', 'paymentId' => 'pay1', 'paymentLink' => 'https://pay']], null, $captured);

        $res = (new EaiOsago($client))->run($this->payload());

        $this->assertSame(['contract_id' => 'c1', 'policy_id' => 'p1', 'payment_id' => 'pay1', 'payment_link' => 'https://pay'], $res);
        $this->assertSame('createOsagoV2', $captured['operation']);
        $this->assertSame(EaiClient::PATH_PAYMENT, $captured['path']);
        $details = $captured['variables']['input']['details'];
        $this->assertSame('', $details['promocode']);
        $this->assertSame('WEBSITE', $details['source']);
        $this->assertSame('CLICK', $details['billingGateway']);
        $this->assertSame('season-1', $details['seasonalInsuranceId']);
        $this->assertCount(1, $details['drivers']);
    }

    public function testRunThrowsWhenPaymentLinkMissing(): void
    {
        $client = $this->fakeClient(['createOsagoV2' => ['contractId' => 'c1', 'policyId' => 'p1', 'paymentId' => 'x', 'paymentLink' => '']]);
        $this->expectException(\RuntimeException::class);
        (new EaiOsago($client))->run($this->payload());
    }

    public function testRunPropagatesSessionExpired(): void
    {
        $client = $this->fakeClient([], new EaiSessionExpiredException('tugagan'));
        $this->expectException(EaiSessionExpiredException::class);
        (new EaiOsago($client))->run($this->payload());
    }
}
