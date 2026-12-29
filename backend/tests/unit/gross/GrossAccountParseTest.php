<?php

namespace backend\tests\unit\gross;

use backend\gross\GrossOsagoClient;
use Codeception\Test\Unit;

class GrossAccountParseTest extends Unit
{
    public function testReadsAccountValuesFromOsagoPage()
    {
        $html = "<script>\n  data = {\n    user_id: `12345`,\n    sender_pinfl: `12345678901234`,\n  };\n"
            . "  x-bind:disabled=\"user_id == 8450\"\n</script>";

        verify(GrossOsagoClient::parseAccount($html))->equals(['user_id' => '12345', 'sender_pinfl' => '12345678901234']);
    }

    public function testReturnsNullWhenPageHasNoValues()
    {
        verify(GrossOsagoClient::parseAccount('<form><input name="UserName"></form>'))
            ->equals(['user_id' => null, 'sender_pinfl' => null]);
    }
}
