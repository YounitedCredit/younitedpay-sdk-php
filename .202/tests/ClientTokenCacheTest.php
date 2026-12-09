<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use YounitedPaySDK\Cache\Registry;
use YounitedPaySDK\Client;

/**
 * Client double: no network call, the token endpoint is simulated
 */
class TokenEndpointStubClient extends Client
{
    /** @var array<string> tenants requested to the token endpoint */
    public $tokenCalls = [];

    /** @var string */
    private $label;

    /**
     * @param string $label
     */
    public function __construct($label)
    {
        parent::__construct();
        $this->label = $label;
    }

    protected function requestToken($tenantId)
    {
        $this->tokenCalls[] = $tenantId;

        return [
            'access_token' => 'TOKEN-' . $this->label . '-' . $tenantId . '-' . count($this->tokenCalls),
            'expires_in' => 3600,
        ];
    }
}

/**
 * Client double: the token endpoint always fails
 */
class TokenEndpointFailureClient extends Client
{
    protected function requestToken($tenantId)
    {
        return false;
    }
}

/**
 * SD-001: the OAuth token cache must be isolated per client id and tenant
 */
class ClientTokenCacheTest extends TestCase
{
    // Placeholder tenant ids: the cache key only needs two distinct values
    const PRODUCTION_TENANT = 'fake-tenant-production';
    const SANDBOX_TENANT = 'fake-tenant-sandbox';

    protected function setUp(): void
    {
        Registry::getInstance()->clear();
    }

    /**
     * @param Client $client
     * @param string $tenantId
     *
     * @return string|false
     */
    private function getToken(Client $client, $tenantId)
    {
        $method = new ReflectionMethod(Client::class, 'getToken');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return $method->invoke($client, $tenantId);
    }

    public function testTwoClientsDoNotShareToken()
    {
        $clientA = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');
        $clientB = (new TokenEndpointStubClient('B'))->setCredential('client-B', 'secret-B');

        $tokenA = $this->getToken($clientA, self::PRODUCTION_TENANT);
        $tokenB = $this->getToken($clientB, self::PRODUCTION_TENANT);

        $this->assertNotSame($tokenA, $tokenB);
        $this->assertCount(1, $clientB->tokenCalls);
    }

    public function testSandboxAndProductionDoNotShareToken()
    {
        $client = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');

        $sandboxToken = $this->getToken($client, self::SANDBOX_TENANT);
        $productionToken = $this->getToken($client, self::PRODUCTION_TENANT);

        $this->assertNotSame($sandboxToken, $productionToken);
        $this->assertSame([self::SANDBOX_TENANT, self::PRODUCTION_TENANT], $client->tokenCalls);
    }

    public function testSameCredentialsReuseCachedTokenAcrossInstances()
    {
        $first = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');
        $second = (new TokenEndpointStubClient('A2'))->setCredential('client-A', 'secret-A');

        $token = $this->getToken($first, self::PRODUCTION_TENANT);

        $this->assertSame($token, $this->getToken($second, self::PRODUCTION_TENANT));
        $this->assertCount(0, $second->tokenCalls);
    }

    public function testExpiredTokenIsRequestedAgain()
    {
        $client = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');
        $client->setTokenCache('EXPIRED-TOKEN', time() - 10, self::PRODUCTION_TENANT);

        $token = $this->getToken($client, self::PRODUCTION_TENANT);

        $this->assertNotSame('EXPIRED-TOKEN', $token);
        $this->assertCount(1, $client->tokenCalls);
    }

    public function testLegacyInjectedTokenIsBoundToItsInstance()
    {
        $clientA = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');
        $clientA->setTokenCache('INJECTED-TOKEN-A', time() + 3600);

        $clientB = (new TokenEndpointStubClient('B'))->setCredential('client-B', 'secret-B');

        $this->assertSame('INJECTED-TOKEN-A', $this->getToken($clientA, self::PRODUCTION_TENANT));
        $this->assertCount(0, $clientA->tokenCalls);
        $this->assertNotSame('INJECTED-TOKEN-A', $this->getToken($clientB, self::PRODUCTION_TENANT));
    }

    public function testChangingCredentialsDropsInjectedToken()
    {
        $client = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');
        $client->setTokenCache('INJECTED-TOKEN-A', time() + 3600);

        $client->setCredential('client-B', 'secret-B');

        $this->assertNotSame('INJECTED-TOKEN-A', $this->getToken($client, self::PRODUCTION_TENANT));
    }

    /**
     * PrestaShop module: the persisted token is injected before setCredential()
     */
    public function testTokenInjectedBeforeFirstCredentialsIsKept()
    {
        $client = new TokenEndpointStubClient('A');
        $client->setTokenCache('INJECTED-TOKEN-A', time() + 3600);
        $client->setCredential('client-A', 'secret-A');

        $this->assertSame('INJECTED-TOKEN-A', $this->getToken($client, self::SANDBOX_TENANT));
        $this->assertCount(0, $client->tokenCalls);
    }

    public function testInvalidatedTokenIsRequestedAgain()
    {
        $client = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');
        $client->setTokenCache('INJECTED-TOKEN-A', time() + 3600);
        $firstToken = $this->getToken($client, self::PRODUCTION_TENANT);

        $invalidate = new ReflectionMethod(Client::class, 'invalidateToken');
        if (PHP_VERSION_ID < 80100) {
            $invalidate->setAccessible(true);
        }
        $invalidate->invoke($client, self::PRODUCTION_TENANT);

        $this->assertNotSame($firstToken, $this->getToken($client, self::PRODUCTION_TENANT));
        $this->assertCount(1, $client->tokenCalls);
    }

    /**
     * Backward compatibility: integrations (WooCommerce, PrestaShop modules) read the
     * 'token' slot after sendRequest() to persist the token of their own client.
     */
    public function testLegacySlotExposesTokenUsedByLastRequest()
    {
        $client = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');
        $client->setTokenCache('INJECTED-TOKEN-A', time() + 3600);

        $request = new \YounitedPaySDK\Request\NewAPI\ShopsRequest();
        // Unreachable local endpoint: the request fails after the token is resolved
        $request = $request->withUri(
            $request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort(1)
        );

        try {
            $client->sendRequest($request);
            $this->fail('A connection error was expected');
        } catch (\YounitedPaySDK\Exception\RequestException $e) {
        }

        $legacyItem = Registry::getInstance()->getItem('token');
        $this->assertSame('INJECTED-TOKEN-A', $legacyItem->get());
        $this->assertNotNull($legacyItem->getExpiredDate());
    }

    public function testLegacySlotIsEmptiedWhenNoTokenIsAvailable()
    {
        // Token of a previous merchant left in the legacy slot
        Registry::getInstance()->getItem('token')->set('TOKEN-OF-PREVIOUS-CLIENT');

        $client = new TokenEndpointFailureClient();
        $client->setCredential('client-B', 'secret-B');
        $response = $client->sendRequest(new \YounitedPaySDK\Request\NewAPI\ShopsRequest());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertNull(Registry::getInstance()->getItem('token')->get());
    }

    public function testLegacyGlobalSlotIsNotUsed()
    {
        Registry::getInstance()->getItem('token')->set('LEGACY-GLOBAL-TOKEN');
        $client = (new TokenEndpointStubClient('A'))->setCredential('client-A', 'secret-A');

        $this->assertNotSame('LEGACY-GLOBAL-TOKEN', $this->getToken($client, self::PRODUCTION_TENANT));
    }
}
