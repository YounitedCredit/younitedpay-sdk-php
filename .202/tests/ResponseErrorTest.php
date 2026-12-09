<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Cache\Registry;
use YounitedPaySDK\Client;
use YounitedPaySDK\Model\ArrayCollection;
use YounitedPaySDK\Model\Error;
use YounitedPaySDK\Model\NewAPI\Error as NewAPIError;
use YounitedPaySDK\Request\NewAPI\ShopsRequest;
use YounitedPaySDK\Response\AbstractResponse;
use YounitedPaySDK\Response\ErrorResponse;
use YounitedPaySDK\Stream;

/**
 * Client double: the token endpoint answers with an AAD error
 */
class AadErrorTokenClient extends Client
{
    /** @var array<mixed>|false */
    public $tokenResponse = false;

    protected function requestToken($tenantId)
    {
        return $this->tokenResponse;
    }
}

/**
 * SD-008: errors must never look like an empty success
 */
class ResponseErrorTest extends TestCase
{
    /**
     * Every response class of the SDK (except ErrorResponse, always an error)
     *
     * @return array<string, array<string>>
     */
    public function responseClassProvider()
    {
        $classes = [];
        foreach (array_merge(glob(__DIR__ . '/../../src/Response/*Response.php'), glob(__DIR__ . '/../../src/Response/NewAPI/*Response.php')) as $file) {
            $name = basename($file, '.php');
            if (in_array($name, ['AbstractResponse', 'ErrorResponse'], true)) {
                continue;
            }
            $namespace = strpos($file, '/NewAPI/') !== false ? 'YounitedPaySDK\\Response\\NewAPI\\' : 'YounitedPaySDK\\Response\\';
            // Error class returned before the fix: kept (the PrestaShop module checks instanceof NewAPI\Error)
            $errorClass = $namespace === 'YounitedPaySDK\\Response\\NewAPI\\' && $name !== 'GetMerchantResponse'
                ? NewAPIError::class
                : Error::class;
            $classes[$name] = [$namespace . $name, $errorClass];
        }

        return $classes;
    }

    /**
     * @param string $class
     * @param int $status
     * @param string $body
     *
     * @return AbstractResponse
     */
    private function response($class, $status, $body = '')
    {
        /** @var AbstractResponse $response */
        $response = new $class();

        return $response->withStatus($status)->withBody(Stream::create($body));
    }

    /**
     * @dataProvider responseClassProvider
     *
     * @param string $class
     * @param string $errorClass
     */
    public function testErrorWithEmptyBodyIsAnError($class, $errorClass)
    {
        foreach ([401, 404, 500, 503] as $status) {
            $model = $this->response($class, $status)->getModel();

            $this->assertSame($errorClass, get_class($model), $class . ' ' . $status);
            $this->assertNotEmpty($model->getTitle());
            if ($model instanceof Error) {
                $this->assertSame($status, (int) $model->getStatus());
            }
        }
    }

    /**
     * @dataProvider responseClassProvider
     *
     * @param string $class
     * @param string $errorClass
     */
    public function testErrorWithInvalidJsonBodyIsAnErrorNotAnException($class, $errorClass)
    {
        $model = $this->response($class, 502, '<html>Bad gateway</html>')->getModel();

        $this->assertSame($errorClass, get_class($model));
        $this->assertNotEmpty($model->getTitle());
    }

    /**
     * Module error handling (PrestaShop YounitedClient: $errorModel->getErrors()) no longer crashes
     *
     * @dataProvider responseClassProvider
     *
     * @param string $class
     */
    public function testGetErrorsIsCallableOnAnyError($class)
    {
        $errorModel = $this->response($class, 500)->getModel();

        $this->assertTrue(method_exists($errorModel, 'getErrors'));
        $errorModel->getErrors();
    }

    public function testNoContentSuccessIsStillEmptyCollection()
    {
        foreach (['YounitedPaySDK\\Response\\DefaultResponse', 'YounitedPaySDK\\Response\\NewAPI\\ExecutePaymentResponse'] as $class) {
            $model = $this->response($class, 204)->getModel();

            $this->assertInstanceOf(ArrayCollection::class, $model, $class);
            $this->assertCount(0, $model);
        }
    }

    public function testValidationErrorDetailsAreKept()
    {
        // API problem details: still hydrated (used to display field errors to the customer)
        $body = '{"title":"One or more validation errors occurred.","status":400,'
            . '"errors":{"CustomerInformation.BirthDate":["invalid"]}}';

        $model = $this->response('YounitedPaySDK\\Response\\NewAPI\\CreatePaymentResponse', 400, $body)->getModel();

        $this->assertInstanceOf(NewAPIError::class, $model);
        $this->assertSame('One or more validation errors occurred.', $model->getTitle());
        $this->assertSame(['CustomerInformation.BirthDate' => ['invalid']], $model->getErrors());
    }

    public function testBestPriceErrorIsCheckedBeforeOffers()
    {
        $model = $this->response('YounitedPaySDK\\Response\\BestPriceResponse', 500, '{"offers":[]}')->getModel();
        $this->assertInstanceOf(Error::class, $model);

        $empty = $this->response('YounitedPaySDK\\Response\\BestPriceResponse', 200, '{"offers":[]}')->getModel();
        $this->assertInstanceOf(ArrayCollection::class, $empty);
    }

    public function testAvailableMaturitiesErrorIsCheckedBeforeList()
    {
        $model = $this->response('YounitedPaySDK\\Response\\AvailableMaturitiesResponse', 404, '{"maturitiesList":[]}')->getModel();

        $this->assertInstanceOf(Error::class, $model);
    }

    public function testTokenFailureCauseIsSurfacedWithoutSecrets()
    {
        Registry::getInstance()->clear();
        $client = new AadErrorTokenClient();
        $client->setCredential('placeholder-client-id', 'placeholder-secret-value');
        $client->tokenResponse = [
            'error' => 'invalid_client',
            'error_description' => "AADSTS7000215: Invalid client secret provided. Ensure the secret being sent "
                . "is the client secret value, not the client secret ID, for a secret added to app "
                . "'00000000-aaaa-bbbb-cccc-000000000000'. Trace ID: x",
        ];

        $response = $client->sendRequest(new ShopsRequest());

        $this->assertInstanceOf(ErrorResponse::class, $response);
        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(
            'Unable to get an OAuth token: token request rejected (invalid_client AADSTS7000215)',
            $response->getReasonPhrase()
        );
        $model = $response->getModel();
        $this->assertSame($response->getReasonPhrase(), $model->getTitle());
        $this->assertSame(401, (int) $model->getStatus());
        foreach (['00000000-aaaa-bbbb-cccc-000000000000', 'placeholder-secret-value', 'placeholder-client-id'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getReasonPhrase());
        }
    }

    public function testTokenEndpointWithoutUsableResponse()
    {
        Registry::getInstance()->clear();
        $client = new AadErrorTokenClient();
        $client->setCredential('placeholder-client-id', 'placeholder-secret-value');

        $response = $client->sendRequest(new ShopsRequest());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Unable to get an OAuth token: invalid token endpoint response', $response->getReasonPhrase());
    }
}
