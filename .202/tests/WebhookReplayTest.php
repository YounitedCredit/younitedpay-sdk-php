<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Client;
use YounitedPaySDK\Webhook\Webhook;

/**
 * SD-006: a signed webhook is only accepted within a freshness window (replay protection)
 */
class WebhookReplayTest extends TestCase
{
    // Placeholder values only
    const HOST = 'merchant.test';
    const URI = '/module/younitedpay/notification';
    const SECRET = 'test-placeholder-secret-not-a-real-value';

    /** @var array<mixed> */
    private $serverBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $_SERVER['HTTP_HOST'] = self::HOST;
        $_SERVER['REQUEST_URI'] = self::URI;
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
    }

    /**
     * Correctly signed webhook (empty payload in CLI) with the given datetime header
     *
     * @param string $datetime
     * @param bool $isLegacy
     *
     * @return void
     */
    private function signedWebhook($datetime, $isLegacy = false)
    {
        $signature = hash_hmac('sha256', 'http://' . self::HOST . self::URI . '||' . $datetime, self::SECRET);
        if ($isLegacy) {
            $_SERVER['HTTP_X_YC_SIGNATURE_256'] = $signature;
            $_SERVER['HTTP_X_YC_DATETIME'] = $datetime;
        } else {
            $_SERVER['HTTP_X_YOUNITED_HMACSHA256_SIGNATURE'] = $signature;
            $_SERVER['HTTP_X_YOUNITED_DATETIME'] = $datetime;
        }
    }

    /**
     * @param int $offset seconds from now
     *
     * @return string
     */
    private function isoUtc($offset)
    {
        return gmdate('Y-m-d\TH:i:s\Z', time() + $offset);
    }

    /**
     * @param int $maxAge
     * @param bool $isLegacy
     *
     * @return \YounitedPaySDK\Response\AbstractResponse
     */
    private function verify($maxAge = null, $isLegacy = false)
    {
        $client = (new Client())->setCredential('', self::SECRET);
        if ($maxAge !== null) {
            $client->setWebhookMaxAge($maxAge);
        }

        return $client->retrieveCallbackResponse($isLegacy);
    }

    public function testFreshWebhookIsAccepted()
    {
        $this->signedWebhook($this->isoUtc(0));

        $this->assertNotSame(401, $this->verify()->getStatusCode());
    }

    public function testWebhookWithinWindowIsAccepted()
    {
        $this->signedWebhook($this->isoUtc(-240));

        $this->assertNotSame(401, $this->verify()->getStatusCode());
    }

    public function testReplayedOldWebhookIsRejected()
    {
        // Validly signed webhook captured 10 days ago
        $this->signedWebhook($this->isoUtc(-10 * 86400));

        $response = $this->verify();

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Stale webhook timestamp', $response->getReasonPhrase());
    }

    public function testWebhookTooFarInTheFutureIsRejected()
    {
        $this->signedWebhook($this->isoUtc(600));

        $this->assertSame('Stale webhook timestamp', $this->verify()->getReasonPhrase());
    }

    public function testLegacyReplayedWebhookIsRejected()
    {
        $this->signedWebhook($this->isoUtc(-3600), true);

        $response = $this->verify(null, true);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Stale webhook timestamp', $response->getReasonPhrase());
    }

    public function testUnparsableDatetimeIsRejected()
    {
        $this->signedWebhook('not-a-date');

        $this->assertSame('Stale webhook timestamp', $this->verify()->getReasonPhrase());
    }

    /**
     * @return array<string, array<string>>
     */
    public function datetimeFormatProvider()
    {
        return [
            'ISO 8601 UTC with Z' => ['Y-m-d\TH:i:s\Z'],
            'ISO 8601 with offset' => ['Y-m-d\TH:i:sP'],
            'ISO 8601 with milliseconds' => ['Y-m-d\TH:i:s.v\Z'],
            'RFC 7231 (HTTP date)' => ['D, d M Y H:i:s \G\M\T'],
            'without timezone (read as UTC)' => ['Y-m-d H:i:s'],
        ];
    }

    /**
     * @dataProvider datetimeFormatProvider
     *
     * @param string $format
     */
    public function testCommonDatetimeFormatsAreAccepted($format)
    {
        $this->signedWebhook(gmdate($format));

        $this->assertNotSame(401, $this->verify()->getStatusCode());
    }

    public function testWindowIsConfigurable()
    {
        $this->signedWebhook($this->isoUtc(-1800));

        $this->assertSame(401, $this->verify()->getStatusCode());
        $this->assertNotSame(401, $this->verify(3600)->getStatusCode());
    }

    public function testZeroDisablesTheCheck()
    {
        $this->signedWebhook($this->isoUtc(-10 * 86400));

        $this->assertNotSame(401, $this->verify(0)->getStatusCode());
    }

    public function testFreshnessIsCheckedAfterSignature()
    {
        // Old datetime and forged signature: reported as a bad signature, not as stale
        $this->signedWebhook($this->isoUtc(-10 * 86400));
        $_SERVER['HTTP_X_YOUNITED_HMACSHA256_SIGNATURE'] = str_repeat('0', 64);

        $this->assertSame('Hash not accepted.', $this->verify()->getReasonPhrase());
    }

    public function testWebhookClassRejectsReplayAndAcceptsMaxAge()
    {
        $this->signedWebhook($this->isoUtc(-10 * 86400));

        $this->assertSame('401 - Stale webhook timestamp', (new Webhook(self::SECRET))->getErrorResponse());
        // Accepted signature with the check disabled: the empty CLI payload gives a 400, not a 401
        $this->assertStringStartsWith('400 - ', (string) (new Webhook(self::SECRET, 0))->getErrorResponse());
    }
}
