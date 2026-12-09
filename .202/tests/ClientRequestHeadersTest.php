<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Cache\Registry;
use YounitedPaySDK\Client;
use YounitedPaySDK\Exception\RequestException;
use YounitedPaySDK\Request\AbstractRequest;
use YounitedPaySDK\Request\NewAPI\ShopsRequest;

/**
 * Client double exposing the request actually sent
 */
class PrepareRequestClient extends Client
{
    public function exposePrepareRequest(AbstractRequest $request, $token, $additionnalHeaders = [])
    {
        return $this->prepareRequest($request, $token, $additionnalHeaders);
    }
}

/**
 * SD-003: sendRequest() must not write the Bearer token into the caller's request
 */
class ClientRequestHeadersTest extends TestCase
{
    // Placeholder values only
    const TOKEN = 'PLACEHOLDER-TOKEN-NOT-A-REAL-VALUE';
    const OTHER_TOKEN = 'OTHER-PLACEHOLDER-TOKEN';

    protected function setUp(): void
    {
        Registry::getInstance()->clear();
    }

    /**
     * Request to an unreachable local endpoint: fails right after the headers are built
     *
     * @return AbstractRequest
     */
    private function unreachableRequest()
    {
        $request = new ShopsRequest();

        return $request->withUri(
            $request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort(1)
        );
    }

    /**
     * @return Client
     */
    private function clientWithToken()
    {
        $client = (new Client())->setCredential('client-A', 'secret-A');
        $client->setTokenCache(self::TOKEN, time() + 3600);

        return $client;
    }

    /**
     * @param Client $client
     * @param AbstractRequest $request
     *
     * @return RequestException
     */
    private function sendAndCatch(Client $client, AbstractRequest $request)
    {
        try {
            $client->sendRequest($request, ['cms_version' => 'test']);
        } catch (RequestException $e) {
            return $e;
        }
        $this->fail('A connection error was expected');
    }

    public function testCallerRequestHasNoAuthorizationAfterSend()
    {
        $request = $this->unreachableRequest();

        $this->sendAndCatch($this->clientWithToken(), $request);

        $this->assertFalse($request->hasHeader('Authorization'));
        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($request));
    }

    public function testExceptionDoesNotCarryToken()
    {
        $exception = $this->sendAndCatch($this->clientWithToken(), $this->unreachableRequest());

        $this->assertFalse($exception->getRequest()->hasHeader('Authorization'));
        $this->assertStringNotContainsString(self::TOKEN, print_r($exception->getRequest(), true));
    }

    public function testReusedRequestIsNeverModified()
    {
        $client = $this->clientWithToken();
        $request = $this->unreachableRequest();
        $headersBefore = $request->getHeaders();

        $this->sendAndCatch($client, $request);
        $this->sendAndCatch($client, $request);

        $this->assertSame($headersBefore, $request->getHeaders());
    }

    public function testReusedRequestSendsSingleHeaders()
    {
        $client = new PrepareRequestClient();
        $request = new ShopsRequest();

        $first = $client->exposePrepareRequest($request, self::TOKEN, ['cms_version' => 'test']);
        $second = $client->exposePrepareRequest($request, self::OTHER_TOKEN, ['cms_version' => 'test']);

        $this->assertSame(['Bearer ' . self::TOKEN], $first->getHeader('Authorization'));
        $this->assertSame(['Bearer ' . self::OTHER_TOKEN], $second->getHeader('Authorization'));
        foreach (['Content-Type', 'Accept', 'x-api-version', 'cms_version'] as $header) {
            $this->assertCount(1, $second->getHeader($header), $header);
        }
    }

    public function testAdditionalHeaderCannotOverrideAuthorization()
    {
        $client = new PrepareRequestClient();

        $sent = $client->exposePrepareRequest(new ShopsRequest(), self::TOKEN, ['Authorization' => 'Bearer injected']);

        $this->assertSame(['Bearer ' . self::TOKEN], $sent->getHeader('Authorization'));
    }

    public function testSentRequestDoesNotLeakTokenWhenSerializedOrDumped()
    {
        $client = new PrepareRequestClient();

        $sent = $client->exposePrepareRequest(new ShopsRequest(), self::TOKEN);

        $this->assertStringNotContainsString(self::TOKEN, (string) json_encode($sent));
        $this->assertStringNotContainsString(self::TOKEN, print_r($sent, true));
        ob_start();
        var_dump($sent);
        $this->assertStringNotContainsString(self::TOKEN, (string) ob_get_clean());
    }
}
