<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Client;
use YounitedPaySDK\Webhook\Webhook;

/**
 * SD-002: webhook HMAC verification must fail closed with an empty, false or null secret
 */
class WebhookSecretTest extends TestCase
{
    // Placeholder values only
    const HOST = 'merchant.test';
    const URI = '/module/younitedpay/notification';
    /** @var string fresh signed datetime, see SD-006 freshness window */
    private $datetime;
    const SECRET = 'test-placeholder-secret-not-a-real-value';

    /** @var array<mixed> */
    private $serverBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->datetime = gmdate('Y-m-d\TH:i:s\Z');
        $_SERVER['HTTP_HOST'] = self::HOST;
        $_SERVER['REQUEST_URI'] = self::URI;
        unset($_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
    }

    /**
     * Signature over url|payload|datetime, payload is empty in CLI (php://input)
     *
     * @param string $key
     *
     * @return string
     */
    private function sign($key)
    {
        return hash_hmac('sha256', 'http://' . self::HOST . self::URI . '||' . $this->datetime, $key);
    }

    /**
     * @param string $signature
     * @param bool $isLegacy
     *
     * @return void
     */
    private function setSignatureHeaders($signature, $isLegacy = false)
    {
        if ($isLegacy) {
            $_SERVER['HTTP_X_YC_SIGNATURE_256'] = $signature;
            $_SERVER['HTTP_X_YC_DATETIME'] = $this->datetime;
        } else {
            $_SERVER['HTTP_X_YOUNITED_HMACSHA256_SIGNATURE'] = $signature;
            $_SERVER['HTTP_X_YOUNITED_DATETIME'] = $this->datetime;
        }
    }

    /**
     * @return array<string, array<mixed>>
     */
    public function emptySecretProvider()
    {
        return [
            'empty string' => [''],
            'false (unset configuration)' => [false],
            'null' => [null],
        ];
    }

    /**
     * @dataProvider emptySecretProvider
     *
     * @param mixed $secret
     */
    public function testEmptySecretRejectsSignatureComputedWithEmptyKey($secret)
    {
        // Attacker signs with an empty key: no secret needed
        $this->setSignatureHeaders($this->sign(''));

        $response = (new Client())->setCredential('', $secret)->retrieveCallbackResponse(false);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Webhook secret not configured', $response->getReasonPhrase());
    }

    /**
     * @dataProvider emptySecretProvider
     *
     * @param mixed $secret
     */
    public function testEmptySecretRejectsLegacyWebhook($secret)
    {
        $this->setSignatureHeaders($this->sign(''), true);

        $response = (new Client())->setCredential('', $secret)->retrieveCallbackResponse(true);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Webhook secret not configured', $response->getReasonPhrase());
    }

    /**
     * @dataProvider emptySecretProvider
     *
     * @param mixed $secret
     */
    public function testWebhookWithEmptySecretProducesNoEvent($secret)
    {
        $this->setSignatureHeaders($this->sign(''));

        $webhook = new Webhook($secret);

        $this->assertSame('401 - Webhook secret not configured', $webhook->getErrorResponse());
        $this->assertNull($webhook->getEventNotification());
    }

    public function testValidSecretAndValidSignatureIsAccepted()
    {
        $this->setSignatureHeaders($this->sign(self::SECRET));

        $response = (new Client())->setCredential('', self::SECRET)->retrieveCallbackResponse(false);

        $this->assertNotSame(401, $response->getStatusCode());
    }

    public function testUppercaseSignatureIsAccepted()
    {
        $this->setSignatureHeaders(strtoupper($this->sign(self::SECRET)));

        $response = (new Client())->setCredential('', self::SECRET)->retrieveCallbackResponse(false);

        $this->assertNotSame(401, $response->getStatusCode());
    }

    public function testValidSecretAndForgedSignatureIsRejected()
    {
        $this->setSignatureHeaders($this->sign(''));

        $response = (new Client())->setCredential('', self::SECRET)->retrieveCallbackResponse(false);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Hash not accepted.', $response->getReasonPhrase());
    }

    public function testWebhookWithValidSecretAndForgedSignatureIsRejected()
    {
        $this->setSignatureHeaders($this->sign(''));

        $webhook = new Webhook(self::SECRET);

        $this->assertSame('401 - Hash not accepted.', $webhook->getErrorResponse());
        $this->assertNull($webhook->getEventNotification());
    }
}
