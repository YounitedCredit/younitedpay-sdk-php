<?php

/**
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Open Software License (OSL 3.0)
 * PHP version 5.6+
 *
 * @category  YounitedpaySDK
 *
 * @author    202-ecommerce <tech@202-ecommerce.com>
 * @copyright 2022 (c) 202-ecommerce
 * @license   https://opensource.org/licenses/OSL-3.0 Open Software License (OSL 3.0)
 *
 * @see      https://api.sandbox-younited-pay.com/
 */

namespace YounitedPaySDK;

use InvalidArgumentException;
use RuntimeException;
use UnexpectedValueException;
use YounitedpayAddon\Logger\ApiLogger;
use YounitedPaySDK\Cache\Registry;
use YounitedPaySDK\Cache\RegistryItem;
use YounitedPaySDK\Exception\RequestException;
use YounitedPaySDK\Request\AbstractRequest;
use YounitedPaySDK\Response\AbstractResponse;
use YounitedPaySDK\Response\CallbackResponse;
use YounitedPaySDK\Response\DefaultResponse;
use YounitedPaySDK\Response\ErrorResponse;
use YounitedPaySDK\Response\ResponseBuilder;

/**
 * API client
 */
class Client
{
    /**
     * @var string
     */
    private $clientId;

    /**
     * May be false or null when the integration configuration is not set
     *
     * @var string|false|null
     */
    private $clientSecret;

    /**
     * Token injected with setTokenCache() without tenant id.
     * Bound to this Client instance only, never shared with other instances.
     *
     * @var RegistryItem|null
     */
    private $instanceToken;

    /**
     * Webhook freshness window in seconds (0 = disabled), see setWebhookMaxAge()
     *
     * @var int
     */
    private $webhookMaxAge = 300;

    /**
     * Cause of the last token failure (no secrets), see describeTokenError()
     *
     * @var string
     */
    private $tokenError = '';

    /**
     * Public webhook URL used in the signature check, see setWebhookUrl()
     *
     * @var string|null
     */
    private $webhookUrl;

    /**
     * @var Stream
     */
    private $stream;

    /**
     * cURL handler
     *
     * @var mixed
     */
    protected $ch;

    /**
     * cURL options array
     *
     * @var array<mixed>
     */
    protected $options;

    /**
     * Maximum request body size
     *
     * @var int
     */
    protected static $MAX_BODY_SIZE;

    /**
     * Create new cURL http client object
     */
    public function __construct()
    {
        self::$MAX_BODY_SIZE = 1024 * 1024;
    }

    /**
     * Set credentials
     *
     * @param string $clientId api client key
     * @param string|false|null $clientSecret api client secret (false / null when not configured)
     *
     * @return self
     */
    public function setCredential($clientId, $clientSecret)
    {
        if ($this->clientId !== null && $this->clientId !== $clientId) {
            // An injected token belongs to the previous credentials.
            // A token injected before the first setCredential() is kept (PrestaShop module flow).
            $this->instanceToken = null;
        }
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;

        return $this;
    }

    /**
     * Get Oauth token
     *
     * @param string $tenantId tenantId
     *
     * @return false|string
     */
    private function getToken($tenantId)
    {
        $item = $this->getTokenItem($tenantId);

        return $item === false ? false : $item->get();
    }

    /**
     * Get the valid cached token of this client for a tenant, or request a new one
     *
     * @param string $tenantId tenantId
     *
     * @return false|RegistryItem
     */
    private function getTokenItem($tenantId)
    {
        if (
            $this->instanceToken !== null
            && $this->instanceToken->isHit()
            && $this->instanceToken->isExpired() === false
        ) {
            return $this->instanceToken;
        }

        $cache = Registry::getInstance();
        $cacheKey = $this->getTokenCacheKey($tenantId);
        if ($cache->hasItem($cacheKey)) {
            /** @var RegistryItem */
            $tokenCache = $cache->getItem($cacheKey);
            if ($tokenCache->isHit() && $tokenCache->isExpired() === false) {
                return $tokenCache;
            }
        }

        $this->tokenError = '';
        $output = $this->requestToken($tenantId);
        if ($output === false || empty($output['access_token']) === true) {
            $this->tokenError = $this->describeTokenError($output);

            return false;
        }

        $this->setTokenCache(
            $output['access_token'],
            (int) $output['expires_in'] + (new \DateTime())->getTimestamp(),
            $tenantId
        );

        return $cache->getItem($cacheKey);
    }

    /**
     * Backward compatibility (SDK <= 3.5): integrations read Registry::getItem('token')
     * after sendRequest() to persist the token. This slot is now write-only for the SDK:
     * it always holds the token used by the last request of this process, or nothing
     * if that request had no valid token. The SDK never reads it.
     *
     * @deprecated will be removed in next major version
     *
     * @param RegistryItem|false $item
     *
     * @return void
     */
    private function exposeLegacyToken($item)
    {
        $cache = Registry::getInstance();
        if ($item === false) {
            $cache->deleteItem('token');

            return;
        }

        $cache->getItem('token')
            ->set($item->get())
            ->expiresAt($item->getExpiredDate());
    }

    /**
     * Call the OAuth token endpoint
     *
     * @param string $tenantId tenantId
     *
     * @return array<mixed>|false decoded token endpoint response
     */
    protected function requestToken($tenantId)
    {
        $data['grant_type'] = 'client_credentials';
        $data['client_id'] = $this->clientId;
        $data['client_secret'] = $this->clientSecret;
        $data['scope'] = 'api://younited-pay/.default';

        $headers[] = 'Content-Type: application/x-www-form-urlencoded';

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'https://login.microsoftonline.com/' . $tenantId . '/oauth2/v2.0/token');
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);

        $result = curl_exec($ch);
        if (curl_errno($ch) !== 0) {
            // Cause kept for the ErrorResponse (no credential in a curl error message)
            $this->tokenError = 'token endpoint unreachable (' . curl_error($ch) . ')';
            curl_close($ch);

            return false;
        }
        curl_close($ch);
        $output = json_decode((string) $result, true);

        return is_array($output) ? $output : false;
    }

    /**
     * Cause of a token failure, without secrets: only the AAD error code and its AADSTS number
     * are kept (error_description may contain the application id)
     *
     * @param array<mixed>|false $output decoded token endpoint response
     *
     * @return string
     */
    private function describeTokenError($output)
    {
        if ($output === false) {
            return $this->tokenError !== '' ? $this->tokenError : 'invalid token endpoint response';
        }

        $cause = isset($output['error']) && is_string($output['error'])
            ? preg_replace('/[^a-z_]/', '', strtolower($output['error']))
            : 'no access_token';
        if (
            isset($output['error_description']) && is_string($output['error_description'])
            && preg_match('/AADSTS\d+/', $output['error_description'], $matches) === 1
        ) {
            $cause .= ' ' . $matches[0];
        }

        return 'token request rejected (' . $cause . ')';
    }

    /**
     * Cache key of the token, bound to the tenant (sandbox / production) and the client id
     *
     * @param string $tenantId
     *
     * @return string
     */
    private function getTokenCacheKey($tenantId)
    {
        return 'token_' . hash('sha256', (string) $tenantId . '|' . (string) $this->clientId);
    }

    /**
     * Store a token in cache.
     *
     * With $tenantId, the token is stored in the process cache, keyed by tenant and client id,
     * and reused by any Client with the same credentials and environment.
     * Without $tenantId (legacy calls), the token is bound to this Client instance only.
     *
     * @param string $token
     * @param int $expiration timestamp
     * @param string|null $tenantId tenant id (see AbstractRequest::getTenantId())
     *
     * @return void
     */
    public function setTokenCache($token, $expiration, $tenantId = null)
    {
        $expiration = (new \DateTime())->setTimestamp((int) $expiration);

        if ($tenantId === null) {
            $this->instanceToken = new RegistryItem('token');
            $item = $this->instanceToken;
        } else {
            $item = Registry::getInstance()->getItem($this->getTokenCacheKey($tenantId));
        }

        $item
            ->set($token)
            ->expiresAt($expiration);
    }

    /**
     * Remove the cached token of this client for a tenant
     *
     * @param string $tenantId
     *
     * @return void
     */
    private function invalidateToken($tenantId)
    {
        $this->instanceToken = null;
        Registry::getInstance()->deleteItem($this->getTokenCacheKey($tenantId));
    }

    /**
     * Copy of the request with the headers to send.
     * withHeader() clones and replaces: the caller's request is untouched
     * and sending the same request twice never duplicates a header.
     *
     * @param AbstractRequest $request
     * @param string $token
     * @param mixed $additionnalHeaders
     *
     * @return AbstractRequest
     *
     * @throws InvalidArgumentException Invalid header names and/or values
     */
    protected function prepareRequest(AbstractRequest $request, $token, $additionnalHeaders = [])
    {
        $headers = array_merge(is_array($additionnalHeaders) ? $additionnalHeaders : [], [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $token,
            'x-api-version' => $request->getApiVersion() ? $request->getApiVersion() : '2024-01-01',
        ]);

        $sentRequest = $request;
        foreach ($headers as $name => $value) {
            $sentRequest = $sentRequest->withHeader((string) $name, $value);
        }

        return $sentRequest;
    }

    /**
     * Send a Request
     *
     * @param AbstractRequest $request
     * @param mixed $additionnalHeaders
     *
     * @return Response\AbstractResponse
     *
     * @throws RequestException Invalid request
     * @throws InvalidArgumentException Invalid header names and/or values
     * @throws RuntimeException Failure to create stream
     */
    public function sendRequest(AbstractRequest $request, $additionnalHeaders = [])
    {
        $tenantId = $request->getTenantId();
        $tokenItem = $this->getTokenItem($tenantId);
        $this->exposeLegacyToken($tokenItem);
        if ($tokenItem === false) {
            // The cause is kept (reason phrase and Error model title), e.g. an expired client secret
            return new ErrorResponse(401, [], null, '1.1', 'Unable to get an OAuth token: ' . $this->tokenError);
        }

        // The caller's request is never modified: the token only lives on this internal copy
        $sentRequest = $this->prepareRequest($request, (string) $tokenItem->get(), $additionnalHeaders);

        $response = $this->createResponse($sentRequest);
        $options = $this->createOptions($sentRequest, $response);
        unset($sentRequest);
        $this->ch = curl_init();

        // Setup the cURL request
        curl_setopt_array($this->ch, $options);

        // Execute the request
        $result = curl_exec($this->ch);
        $infos = curl_getinfo($this->ch);
        // Check for any request errors
        switch (curl_errno($this->ch)) {
            case CURLE_OK:
                break;
            case CURLE_COULDNT_RESOLVE_PROXY:
            case CURLE_COULDNT_RESOLVE_HOST:
            case CURLE_COULDNT_CONNECT:
            case CURLE_OPERATION_TIMEOUTED:
            case CURLE_SSL_CONNECT_ERROR:
                throw new RequestException('curl error ' . curl_error($this->ch), $request);
            default:
                throw new RequestException('curl error: network error', $request);
        }
        curl_close($this->ch);

        $apiResponse = $response->getResponse();
        if ($apiResponse->getStatusCode() === 401) {
            // Token rejected by the API: do not serve it again
            $this->invalidateToken($tenantId);
            $this->exposeLegacyToken(false);
        }

        return $apiResponse;
    }

    /**
     * Create a new http response
     *
     * @param AbstractRequest $request
     *
     * @return ResponseBuilder
     *
     * @throws RuntimeException Failure to create stream
     */
    protected function createResponse($request)
    {
        try {
            $this->stream = new Stream();
            $content = fopen('php://temp', 'w+b');
            if ($content === false) {
                $body = $this->stream->create();
            } else {
                $body = $this->stream->create($content);
            }
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Unable to create stream "php://temp"');
        }
        $responseObject = $request->getResponseObject();
        $message = DefaultResponse::getInstance($responseObject)
            ->withBody($body);

        return new ResponseBuilder(
            $message
        );
    }

    /**
     * Create array of headers to pass to CURLOPT_HTTPHEADER
     *
     * @param AbstractRequest $request Request object
     * @param array<mixed> $options cURL options
     *
     * @return array<mixed> Array of http header lines
     */
    protected function createHeaders(AbstractRequest $request, array $options)
    {
        $headers = [];
        $request_headers = $request->getHeaders();

        foreach ($request_headers as $name => $values) {
            $header = strtoupper($name);

            // cURL does not support 'Expect-Continue', skip all 'EXPECT' headers
            if ($header === 'EXPECT') {
                continue;
            }

            if ($header === 'CONTENT-LENGTH') {
                if (array_key_exists(CURLOPT_POSTFIELDS, $options)) {
                    $values = [strlen($options[CURLOPT_POSTFIELDS])];
                } elseif (!array_key_exists(CURLOPT_READFUNCTION, $options)) {
                    // Force content length to '0' if body is empty
                    $values = [0];
                }
            }

            foreach ($values as $value) {
                $headers[] = $name . ': ' . $value;
            }
        }

        // Although cURL does not support 'Expect-Continue', it adds the 'Expect'
        // header by default, so we need to force 'Expect' to empty.
        $headers[] = 'Expect:';

        return $headers;
    }

    /**
     * Create cURL request options
     *
     * @param AbstractRequest $request
     * @param ResponseBuilder $response
     *
     * @return array<mixed> cURL options
     *
     * @throws RequestException Invalid request
     * @throws InvalidArgumentException Invalid header names and/or values
     * @throws RuntimeException Unable to read request body
     */
    protected function createOptions(AbstractRequest $request, ResponseBuilder $response)
    {
        $options = $this->options;

        // These options default to false and cannot be changed on set up.
        // The options should be provided with the request instead.
        $options[CURLOPT_FOLLOWLOCATION] = false;
        $options[CURLOPT_TIMEOUT_MS] = 10000;
        $options[CURLOPT_CONNECTTIMEOUT_MS] = 4000;
        $options[CURLOPT_HEADER] = false;
        $options[CURLOPT_RETURNTRANSFER] = false;
        $options[CURLOPT_SSLVERSION] = CURL_SSLVERSION_TLSv1_2;

        $options[CURLOPT_HTTP_VERSION] = $this->getProtocolVersion($request->getProtocolVersion());
        $options[CURLOPT_URL] = (string) $request->getUri();

        $options = $this->addRequestBodyOptions($request, $options);

        $options[CURLOPT_HTTPHEADER] = $this->createHeaders($request, $options);

        if ($request->getUri()->getUserInfo()) {
            $options[CURLOPT_USERPWD] = $request->getUri()->getUserInfo();
        }

        $options[CURLOPT_HEADERFUNCTION] = function ($ch, $data) use ($response) {
            $clean_data = trim($data);

            if ($clean_data !== '') {
                if (strpos(strtoupper($clean_data), 'HTTP/') === 0) {
                    $response->setStatus($clean_data)->getResponse();
                } else {
                    $response->addHeader($clean_data);
                }
            }

            return strlen($data);
        };

        $options[CURLOPT_WRITEFUNCTION] = function ($ch, $data) use ($response) {
            if (empty($response->getResponse()->getBody()) === false) {
                return $response->getResponse()->getBody()->write($data);
            }

            return 0;
        };

        return $options;
    }

    /**
     * Add cURL options related to the request body
     *
     * @param AbstractRequest $request Request object
     * @param array<mixed> $options cURL options
     *
     * @return mixed
     */
    protected function addRequestBodyOptions(AbstractRequest $request, array $options)
    {
        /*
         * HTTP methods that cannot have payload:
         * - GET   => cURL will automatically change method to PUT or POST if we
         *            set CURLOPT_UPLOAD or CURLOPT_POSTFIELDS.
         * - HEAD  => cURL treats HEAD as GET request with a same restrictions.
         * - TRACE => According to RFC7231: a client MUST NOT send a message body
         *            in a TRACE request.
         */
        $http_methods = [
            'GET',
            'HEAD',
            'TRACE',
        ];
        if (!in_array($request->getMethod(), $http_methods, true) && null !== $request->getBody()) {
            $body = $request->getBody();
            $body_size = $body->getSize();
            if ($body_size !== 0) {
                if ($body->isSeekable()) {
                    $body->rewind();
                }
                if ($body_size === null || $body_size > self::$MAX_BODY_SIZE) {
                    $options[CURLOPT_UPLOAD] = true;

                    if ($body_size !== null) {
                        $options[CURLOPT_INFILESIZE] = $body_size;
                    }

                    $options[CURLOPT_READFUNCTION] = function ($ch, $fd, $len) use ($body) {
                        return $body->read($len);
                    };
                } else {
                    $options[CURLOPT_POSTFIELDS] = (string) $body;
                }
            }
        }

        if ($request->getMethod() === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        } elseif ($request->getMethod() !== 'GET') {
            $options[CURLOPT_CUSTOMREQUEST] = $request->getMethod();
        }

        return $options;
    }

    /**
     * Get cURL constant for request http protocol version
     *
     * @param string $requestProtocolVersion Request http protocol version
     *
     * @return int cURL constant for request http protocol version
     *
     * @throws UnexpectedValueException Unsupported cURL http protocol version
     */
    protected function getProtocolVersion($requestProtocolVersion)
    {
        switch ($requestProtocolVersion) {
            case '1.0':
                return CURL_HTTP_VERSION_1_0;
            case '1.1':
                return CURL_HTTP_VERSION_1_1;
            case '2.0':
                if (defined('CURL_HTTP_VERSION_2_0')) {
                    return CURL_HTTP_VERSION_2_0;
                }

                throw new UnexpectedValueException('libcurl 7.33 required for HTTP 2.0');
        }

        return CURL_HTTP_VERSION_NONE;
    }

    /**
     * Exact public URL of this webhook, as sent to Younited when the payment was created
     * (scheme, host, path and query, e.g. https://shop.example/module/younitedpay/notification?id_cart=12).
     * Used in the signature check instead of a URL rebuilt from $_SERVER, which is wrong behind
     * a TLS-terminating proxy and depends on the client-controlled Host header.
     * null: legacy reconstruction from $_SERVER (deprecated).
     *
     * @param string|null $url
     *
     * @return self
     */
    public function setWebhookUrl($url)
    {
        $this->webhookUrl = ($url === null || $url === '') ? null : (string) $url;

        return $this;
    }

    /**
     * Maximum age, in seconds, of an accepted webhook (both directions, to tolerate clock skew).
     * 0 disables the check (not recommended: signed webhooks can then be replayed forever).
     *
     * @param int $seconds
     *
     * @return self
     */
    public function setWebhookMaxAge($seconds)
    {
        $this->webhookMaxAge = max(0, (int) $seconds);

        return $this;
    }

    /**
     * Webhook datetime header (signed) within the accepted window.
     * A datetime without timezone is read as UTC.
     *
     * @param string $datetime
     *
     * @return bool
     */
    private function isWebhookDatetimeFresh($datetime)
    {
        if ($this->webhookMaxAge === 0) {
            return true;
        }

        try {
            $date = new \DateTime($datetime, new \DateTimeZone('UTC'));
        } catch (\Exception $e) {
            return false;
        }

        return abs(time() - $date->getTimestamp()) <= $this->webhookMaxAge;
    }

    /**
     * Retrieve a callback request from API
     *
     * @param bool $isLegacy - Change behaviour depending old / new API
     *
     * @return AbstractResponse
     *
     * @throws RuntimeException Failure to create stream
     */
    public function retrieveCallbackResponse($isLegacy = true)
    {
        try {
            $this->stream = new Stream();
            $content = fopen('php://temp', 'w+b');
            if ($content === false) {
                $body = $this->stream->create();
            } else {
                $body = $this->stream->create($content);
            }
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException('Unable to create stream "php://temp"');
        }

        $message = DefaultResponse::getInstance(CallbackResponse::class)->withBody($body);

        $response = (new ResponseBuilder($message))->getResponse();

        // Fail closed: an HMAC computed with an empty key can be forged by anyone.
        // false / null (unset configuration) must not be coerced to ''.
        if (is_string($this->clientSecret) === false || $this->clientSecret === '') {
            return $response->withStatus(401, 'Webhook secret not configured');
        }

        $headers = $this->getApacheNginxHeaders();

        $headerSignatureRequest = '';
        $headerDatetimeRequest = '';
        if ($isLegacy === true) {
            if (isset($headers['X-YC-SIGNATURE-256']) === false || isset($headers['X-YC-DATETIME']) === false) {
                return $response->withStatus(401, 'No Signature or Datetime header');
            }

            $headerSignatureRequest = $headers['X-YC-SIGNATURE-256'];
            $headerDatetimeRequest = $headers['X-YC-DATETIME'];
        } else {
            if (
                isset($headers['X-YOUNITED-HMACSHA256-SIGNATURE']) === false
                || isset($headers['X-YOUNITED-DATETIME']) === false
            ) {
                return $response->withStatus(401, 'No Signature or Datetime header');
            }

            $headerSignatureRequest = $headers['X-YOUNITED-HMACSHA256-SIGNATURE'];
            $headerDatetimeRequest = $headers['X-YOUNITED-DATETIME'];
        }

        if (empty($headerSignatureRequest) === true || empty($headerDatetimeRequest) === true) {
            return $response->withStatus(401, 'Signature or Datetime header empty');
        }

        // Signed URL: the one given by the integration (setWebhookUrl()), else rebuilt from the request
        // (legacy: wrong behind a TLS-terminating proxy, and HTTP_HOST is client-controlled)
        $currentWebhookUrl = $this->webhookUrl !== null
            ? $this->webhookUrl
            : (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                . "://$_SERVER[HTTP_HOST]$_SERVER[REQUEST_URI]";
        $payload = file_get_contents('php://input');

        $hashData = implode('|', [
            $currentWebhookUrl,
            $payload,
            $headerDatetimeRequest,
        ]);

        $expectedSignature = hash_hmac('sha256', $hashData, $this->clientSecret);

        if (hash_equals($expectedSignature, strtolower((string) $headerSignatureRequest)) === false) {
            return $response->withStatus(401, 'Hash not accepted.');
        }

        // Checked after the signature: this message always means an authentic but too old (or replayed) webhook
        if ($this->isWebhookDatetimeFresh((string) $headerDatetimeRequest) === false) {
            return $response->withStatus(401, 'Stale webhook timestamp');
        }

        if (null !== $response->getBody()) {
            $response->getBody()->write($payload !== false ? $payload : '');
        }

        return $response;
    }

    /**
     * Function to get apache / ngynx headers
     *
     * @return string[] $headers
     */
    private function getApacheNginxHeaders()
    {
        $headers = [];

        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) == 'HTTP_') {
                $name = substr($name, 5);
                $name = str_replace('_', ' ', $name);
                $name = ucwords($name);
                $name = str_replace(' ', '-', $name);
                $name = strtoupper($name);
                $headers[$name] = $value;
            } elseif (strpos($name, 'X-YC-') !== false) {
                $name = strtoupper($name);
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}
