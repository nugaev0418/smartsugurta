<?php

namespace backend\tests\unit\component\health;

use backend\component\health\HealthEvaluator as E;
use common\models\Police;
use common\models\SystemHealthState as S;

class HealthEvaluatorTest extends \Codeception\Test\Unit
{
    public function testLabelMapping()
    {
        $this->assertSame(S::COMPONENT_GAI, E::componentForLabel(Police::PROVIDER_GROSS, 'vehicle'));
        $this->assertSame(S::COMPONENT_IIB, E::componentForLabel(Police::PROVIDER_GROSS, 'owner'));
        $this->assertSame(S::COMPONENT_IIB, E::componentForLabel(Police::PROVIDER_GROSS, 'passport-2'));
        $this->assertSame(S::COMPONENT_IIB, E::componentForLabel(Police::PROVIDER_GROSS, 'driver-summary-1'));
        $this->assertSame(S::COMPONENT_GROSS, E::componentForLabel(Police::PROVIDER_GROSS, 'login'));
        $this->assertSame(S::COMPONENT_GROSS, E::componentForLabel(Police::PROVIDER_GROSS, 'contract'));

        $this->assertSame(S::COMPONENT_GAI, E::componentForLabel(Police::PROVIDER_UZBEKINVEST, 'getVehicleInfo'));
        $this->assertSame(S::COMPONENT_IIB, E::componentForLabel(Police::PROVIDER_UZBEKINVEST, 'getDriverByBirth_1'));
        $this->assertSame(S::COMPONENT_IIB, E::componentForLabel(Police::PROVIDER_UZBEKINVEST, 'fail_driver_2'));
        $this->assertSame(S::COMPONENT_UZBEKINVEST, E::componentForLabel(Police::PROVIDER_UZBEKINVEST, 'fail_session'));
        $this->assertSame(S::COMPONENT_UZBEKINVEST, E::componentForLabel(Police::PROVIDER_UZBEKINVEST, 'calculateDriverCoef_1'));

        // Foydalanuvchi kiritgan ma'lumot xatosi va noma'lum labellar holatga ta'sir qilmaydi.
        $this->assertNull(E::componentForLabel(Police::PROVIDER_UZBEKINVEST, 'fail_input'));
        $this->assertNull(E::componentForLabel(Police::PROVIDER_GROSS, 'something-else'));
    }

    public function testAggregateCountsRunsNotAttempts()
    {
        $row = fn($run, $label, $ok, $err = null) => [
            'provider_id' => Police::PROVIDER_GROSS, 'run_id' => $run, 'label' => $label,
            'success' => $ok ? 1 : 0, 'error_message' => $err,
        ];

        $result = E::aggregateRuns([
            // run1: vehicle 2 marta yiqilib, 3-chisida o'tdi — bitta muvaffaqiyatli run
            $row('r1', 'vehicle', false, 'timeout'),
            $row('r1', 'vehicle', false, 'timeout'),
            $row('r1', 'vehicle', true),
            // run2: vehicle umuman o'tmadi
            $row('r2', 'vehicle', false, 'GAI javob bermadi'),
            $row('r2', 'vehicle', false, 'GAI javob bermadi'),
            // noma'lum label — e'tiborsiz
            $row('r2', 'unknown-step', false, 'x'),
        ]);

        $this->assertSame(['runs' => 2, 'ok' => 1, 'error' => 'GAI javob bermadi'], $result[S::COMPONENT_GAI]);
        $this->assertCount(1, $result);
    }

    public function testStatusFromRate()
    {
        $this->assertNull(E::statusFromRate(0, 2)); // namuna kam
        $this->assertSame(S::STATUS_OK, E::statusFromRate(4, 5)); // 80%
        $this->assertSame(S::STATUS_DEGRADED, E::statusFromRate(2, 4)); // 50%
        $this->assertSame(S::STATUS_DOWN, E::statusFromRate(0, 3));
    }

    public function testCombineTakesWorstAndIgnoresUnknown()
    {
        $this->assertSame(S::STATUS_UNKNOWN, E::combine(null, null));
        $this->assertSame(S::STATUS_OK, E::combine(null, S::STATUS_OK));
        $this->assertSame(S::STATUS_DOWN, E::combine(S::STATUS_OK, S::STATUS_DOWN));
        $this->assertSame(S::STATUS_DEGRADED, E::combine(S::STATUS_DEGRADED, S::STATUS_UNKNOWN));
    }

    public function testHysteresisNeedsConfirmations()
    {
        $state = ['status' => S::STATUS_OK, 'pending_status' => null, 'pending_count' => 0];

        $first = E::nextState($state, S::STATUS_DOWN);
        $this->assertFalse($first['changed']);
        $this->assertSame(S::STATUS_OK, $first['status']);
        $this->assertSame(S::STATUS_DOWN, $first['pending_status']);

        $second = E::nextState($first, S::STATUS_DOWN);
        $this->assertTrue($second['changed']);
        $this->assertSame(S::STATUS_DOWN, $second['status']);
        $this->assertNull($second['pending_status']);

        // Bitta tasodifiy natija kutilayotgan o'zgarishni bekor qiladi.
        $flap = E::nextState(E::nextState($state, S::STATUS_DOWN), S::STATUS_OK);
        $this->assertFalse($flap['changed']);
        $this->assertNull($flap['pending_status']);
    }

    public function testUnknownSwitchesImmediately()
    {
        $next = E::nextState(['status' => S::STATUS_UNKNOWN, 'pending_status' => null, 'pending_count' => 0], S::STATUS_OK);
        $this->assertTrue($next['changed']);
        $this->assertSame(S::STATUS_OK, $next['status']);
    }

    public function testNotifyRules()
    {
        $this->assertFalse(E::shouldNotify(S::STATUS_UNKNOWN, S::STATUS_OK));
        $this->assertFalse(E::shouldNotify(S::STATUS_OK, S::STATUS_UNKNOWN));
        $this->assertTrue(E::shouldNotify(S::STATUS_UNKNOWN, S::STATUS_DOWN));
        $this->assertTrue(E::shouldNotify(S::STATUS_DOWN, S::STATUS_OK));
    }

    public function testProbeStatus()
    {
        $this->assertSame(S::STATUS_DOWN, E::statusFromProbe(false, 100));
        $this->assertSame(S::STATUS_OK, E::statusFromProbe(true, 2000));
        $this->assertSame(S::STATUS_DEGRADED, E::statusFromProbe(true, E::SLOW_MS + 1));
    }

    public function testProbeBirthDateMatchesBotFormat()
    {
        // Bot EAI'ga shu formatda yuboradi (BotController::toIsoDate(): sana + joriy vaqt, UTC, ".v\Z").
        $iso = '/^1990-01-31T\d{2}:\d{2}:\d{2}\.000Z$/';
        $this->assertMatchesRegularExpression($iso, \backend\component\health\HealthProbe::toIsoDateTime('1990-01-31'));
        $this->assertMatchesRegularExpression($iso, \backend\component\health\HealthProbe::toIsoDateTime('31.01.1990'));
        $this->assertMatchesRegularExpression($iso, \backend\controllers\BotController::toIsoDate('31.01.1990'));
        $this->assertNull(\backend\component\health\HealthProbe::toIsoDateTime('1990-02-31'));
        $this->assertNull(\backend\component\health\HealthProbe::toIsoDateTime('abc'));
    }
}
