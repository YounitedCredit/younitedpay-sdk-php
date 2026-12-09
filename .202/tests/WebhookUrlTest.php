<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Client;
use YounitedPaySDK\Webhook\Webhook;

/**
 * SD-009: the signed webhook URL can be given by the integration instead of being rebuilt from $_SERVER
 */
class WebhookUrlTest extends TestCase
{
    // Placeholder values only
    const SECRET = 'test-placeholder-secret-not-a-real-value';
    const PATH = '/module/younitedpay/notification?id_cart=12';
    const SHOP_A = 'https://shop-a.test';
    const SHOP_B = 'https://shop-b.test';

    /** @var array<mixed> */
    private $serverBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
    }

    /**
     * Webhook signed by Younited for $signedUrl (empty payload in CLI), received with the given $_SERVER values
     *
     * @param string $signedUrl
     * @param array<string, string> $server
     */
    private function receive($signedUrl, array $server)
    {
        $datetime = gmdate('Y-m-d\TH:i:s\Z');
        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }
        $_SERVER['HTTP_X_YOUNITED_DATETIME'] = $datetime;
        $_SERVER['HTTP_X_YOUNITED_HMACSHA256_SIGNATURE'] = hash_hmac('sha256', $signedUrl . '||' . $datetime, self::SECRET);
    }

    /**
     * @param string|null $webhookUrl
     *
     * @return int
     */
    private function statusWith($webhookUrl)
    {
        return (new Client())
            ->setCredential('', self::SECRET)
            ->setWebhookUrl($webhookUrl)
            ->retrieveCallbackResponse(false)
            ->getStatusCode();
    }

    public function testBehindTlsProxyLegacyReconstructionRejectsLegitimateWebhook()
    {
        // TLS terminated by a proxy: PHP sees http and an internal host
        $this->receive(self::SHOP_A . self::PATH, ['HTTP_HOST' => 'backend.internal:8080', 'REQUEST_URI' => self::PATH]);

        $this->assertSame(401, $this->statusWith(null));
    }

    public function testBehindTlsProxyConfiguredUrlAcceptsLegitimateWebhook()
    {
        $this->receive(self::SHOP_A . self::PATH, ['HTTP_HOST' => 'backend.internal:8080', 'REQUEST_URI' => self::PATH]);

        $this->assertNotSame(401, $this->statusWith(self::SHOP_A . self::PATH));
    }

    public function testForgedHostReplayToAnotherShopIsAcceptedByLegacyReconstruction()
    {
        // Webhook signed for shop A, sent to shop B (same secret) with a forged Host header
        $this->receive(self::SHOP_A . self::PATH, ['HTTPS' => 'on', 'HTTP_HOST' => 'shop-a.test', 'REQUEST_URI' => self::PATH]);

        // Documents the legacy weakness: the rebuilt URL follows the forged Host
        $this->assertNotSame(401, $this->statusWith(null));
    }

    public function testForgedHostReplayToAnotherShopIsRejectedWithConfiguredUrl()
    {
        $this->receive(self::SHOP_A . self::PATH, ['HTTPS' => 'on', 'HTTP_HOST' => 'shop-a.test', 'REQUEST_URI' => self::PATH]);

        // Shop B verifies against its own URL: the forged Host no longer matters
        $this->assertSame(401, $this->statusWith(self::SHOP_B . self::PATH));
    }

    public function testConfiguredUrlMustMatchTheOrder()
    {
        // Signed for cart 12, verified as cart 13
        $this->receive(self::SHOP_A . self::PATH, ['HTTPS' => 'on', 'HTTP_HOST' => 'shop-a.test', 'REQUEST_URI' => self::PATH]);

        $this->assertSame(401, $this->statusWith(self::SHOP_A . '/module/younitedpay/notification?id_cart=13'));
    }

    public function testLegacyReconstructionUnchangedWithoutConfiguredUrl()
    {
        // Direct TLS, canonical host: behaviour of previous versions
        $this->receive(self::SHOP_A . self::PATH, ['HTTPS' => 'on', 'HTTP_HOST' => 'shop-a.test', 'REQUEST_URI' => self::PATH]);

        $this->assertNotSame(401, $this->statusWith(null));
        $this->assertNotSame(401, $this->statusWith(''));
    }

    public function testWebhookClassAcceptsConfiguredUrl()
    {
        $this->receive(self::SHOP_A . self::PATH, ['HTTP_HOST' => 'backend.internal:8080', 'REQUEST_URI' => self::PATH]);

        $this->assertSame('401 - Hash not accepted.', (new Webhook(self::SECRET))->getErrorResponse());
        // Signature accepted: the empty CLI payload then gives a 400, not a 401
        $this->assertStringStartsWith('400 - ', (string) (new Webhook(self::SECRET, 300, self::SHOP_A . self::PATH))->getErrorResponse());
    }
}
