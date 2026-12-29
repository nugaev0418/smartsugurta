<?php

namespace backend\tests\unit\component\bot;

use backend\component\bot\WebhookSecret;

class WebhookSecretTest extends \Codeception\Test\Unit
{
    public function testMatchingSecretIsAccepted()
    {
        $this->assertTrue(WebhookSecret::accepts('abc_DEF-123', 'abc_DEF-123'));
    }

    public function testWrongOrMissingHeaderIsRejectedWhenConfigured()
    {
        $this->assertFalse(WebhookSecret::accepts('abc', 'abd'));
        $this->assertFalse(WebhookSecret::accepts('abc', ''));
        $this->assertFalse(WebhookSecret::accepts('abc', null));
    }

    public function testEverythingIsAcceptedUntilConfigured()
    {
        $this->assertTrue(WebhookSecret::accepts('', null));
        $this->assertTrue(WebhookSecret::accepts('', 'anything'));
    }

    public function testFormatFollowsTelegramRules()
    {
        $this->assertTrue(WebhookSecret::isValidFormat('aZ09_-'));
        $this->assertTrue(WebhookSecret::isValidFormat(str_repeat('a', 256)));
        $this->assertFalse(WebhookSecret::isValidFormat(''));
        $this->assertFalse(WebhookSecret::isValidFormat(str_repeat('a', 257)));
        $this->assertFalse(WebhookSecret::isValidFormat('has space'));
        $this->assertFalse(WebhookSecret::isValidFormat("abc\n"));
    }
}
