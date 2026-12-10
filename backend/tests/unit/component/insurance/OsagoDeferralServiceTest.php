<?php

namespace backend\tests\unit\component\insurance;

use backend\component\insurance\OsagoDeferralService;

/**
 * Faqat DB'siz qismlar. Holat o'tishlari (answer/dispatch/markDone) atomik SQL'ga tayanadi —
 * ular lokal/staging DB'da qo'lda tekshiriladi.
 */
class OsagoDeferralServiceTest extends \Codeception\Test\Unit
{
    public function testPastStartDateMovesToToday()
    {
        $values = OsagoDeferralService::refreshStartDate(['startAtIso' => '2026-12-01', 'plateNumber' => '01A123BC'], '2026-12-10');

        $this->assertSame('2026-12-10', $values['startAtIso']);
        $this->assertSame('01A123BC', $values['plateNumber']);
    }

    public function testTodayAndFutureStartDateUnchanged()
    {
        $this->assertSame('2026-12-10', OsagoDeferralService::refreshStartDate(['startAtIso' => '2026-12-10'], '2026-12-10')['startAtIso']);
        $this->assertSame('2026-12-20T00:00:00', OsagoDeferralService::refreshStartDate(['startAtIso' => '2026-12-20T00:00:00'], '2026-12-10')['startAtIso']);
    }

    public function testMissingStartDateIgnored()
    {
        $this->assertSame([], OsagoDeferralService::refreshStartDate([], '2026-12-10'));
    }
}
