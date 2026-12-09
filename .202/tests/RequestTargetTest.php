<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Model\NewAPI\Request\UpdateMerchantReference;
use YounitedPaySDK\Request\AbstractRequest;
use YounitedPaySDK\Request\NewAPI\GetPaymentStatusRequest;
use YounitedPaySDK\Request\NewAPI\UpdateMerchantReferenceRequest;

/**
 * SD-007: setModel() must not consume the {id} template of the original request
 */
class RequestTargetTest extends TestCase
{
    // Placeholder identifiers only
    const ID_1 = 'PAY-1';
    const ID_2 = 'PAY-2';

    /**
     * [request class, model class, model setter, expected path with %s for the id]
     *
     * @return array<string, array<string>>
     */
    public function templatedRequestProvider()
    {
        $newApi = 'YounitedPaySDK\\Request\\NewAPI\\';
        $newModel = 'YounitedPaySDK\\Model\\NewAPI\\Request\\';
        $legacy = 'YounitedPaySDK\\Request\\';
        $legacyModel = 'YounitedPaySDK\\Model\\';

        return [
            'GetPaymentStatus' => [$newApi . 'GetPaymentStatusRequest', $newModel . 'GetPaymentStatus', 'setId', '/payments/%s/status'],
            'GetPayment' => [$newApi . 'GetPaymentRequest', $newModel . 'GetPayment', 'setId', '/payments/%s'],
            'ExecutePayment' => [$newApi . 'ExecutePaymentRequest', $newModel . 'ExecutePayment', 'setId', '/payments/%s/execute'],
            'CancelPayment' => [$newApi . 'CancelPaymentRequest', $newModel . 'CancelPayment', 'setId', '/payments/%s/cancel'],
            'GetPaymentLink' => [$newApi . 'GetPaymentLinkRequest', $newModel . 'GetPaymentLink', 'setId', '/payments/%s/link'],
            'GetPaymentId' => [$newApi . 'GetPaymentIdRequest', 'YounitedPaySDK\\Model\\NewAPI\\GetPaymentId', 'setContractReference', '/specific-use-cases/legacy-contracts/%s/payment-id'],
            'UpdateMerchantReference' => [$newApi . 'UpdateMerchantReferenceRequest', $newModel . 'UpdateMerchantReference', 'setPaymentId', '/specific-use-cases/payments/%s/merchant-reference'],
            'LoadContract' => [$legacy . 'LoadContractRequest', $legacyModel . 'LoadContract', 'setContractReference', '/Contract/%s'],
            'ActivateContract' => [$legacy . 'ActivateContractRequest', $legacyModel . 'ActivateContract', 'setContractReference', '/Contract/%s/activate'],
            'ConfirmContract' => [$legacy . 'ConfirmContractRequest', $legacyModel . 'ConfirmContract', 'setContractReference', '/Contract/%s/confirm'],
            'CancelContract' => [$legacy . 'CancelContractRequest', $legacyModel . 'CancelContract', 'setContractReference', '/Contract/%s'],
            'WithdrawContract' => [$legacy . 'WithdrawContractRequest', $legacyModel . 'WithdrawContract', 'setContractReference', '/Contract/%s/withdraw'],
        ];
    }

    /**
     * @param string $modelClass
     * @param string $setter
     * @param string $id
     *
     * @return \YounitedPaySDK\Model\AbstractModel
     */
    private function model($modelClass, $setter, $id)
    {
        $model = new $modelClass();
        $model->$setter($id);

        return $model;
    }

    /**
     * @param AbstractRequest $request
     * @param string $expectedPath
     * @param string $id
     */
    private function assertTargets(AbstractRequest $request, $expectedPath, $id)
    {
        $this->assertStringEndsWith(sprintf($expectedPath, $id), $request->getUri()->getPath());
        $this->assertSame(sprintf($expectedPath, $id), $request->getRequestTarget());
    }

    /**
     * @dataProvider templatedRequestProvider
     */
    public function testReusedRequestTargetsEachId($requestClass, $modelClass, $setter, $expectedPath)
    {
        $request = new $requestClass();

        $first = $request->setModel($this->model($modelClass, $setter, self::ID_1));
        $second = $request->setModel($this->model($modelClass, $setter, self::ID_2));

        $this->assertTargets($first, $expectedPath, self::ID_1);
        $this->assertTargets($second, $expectedPath, self::ID_2);
    }

    /**
     * setModel() called again on an already resolved request
     *
     * @dataProvider templatedRequestProvider
     */
    public function testResolvedRequestCanBeResolvedAgain($requestClass, $modelClass, $setter, $expectedPath)
    {
        $first = (new $requestClass())->setModel($this->model($modelClass, $setter, self::ID_1));

        $second = $first->setModel($this->model($modelClass, $setter, self::ID_2));

        $this->assertTargets($second, $expectedPath, self::ID_2);
    }

    /**
     * @dataProvider templatedRequestProvider
     */
    public function testEmptyIdThrows($requestClass, $modelClass, $setter, $expectedPath)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be empty');

        (new $requestClass())->setModel($this->model($modelClass, $setter, ''));
    }

    public function testIdIsRawUrlEncoded()
    {
        $model = (new \YounitedPaySDK\Model\NewAPI\Request\GetPaymentStatus())->setId('a b/c');

        $request = (new GetPaymentStatusRequest())->setModel($model);

        $this->assertSame('/payments/a%20b%2Fc/status', $request->getRequestTarget());
    }

    public function testSandboxKeepsResolvedTarget()
    {
        $model = (new \YounitedPaySDK\Model\NewAPI\Request\GetPaymentStatus())->setId(self::ID_1);
        $sandbox = (new GetPaymentStatusRequest())->enableSandbox();

        $before = $sandbox->setModel($model);
        $after = (new GetPaymentStatusRequest())->setModel($model)->enableSandbox();
        $reused = $sandbox->setModel((new \YounitedPaySDK\Model\NewAPI\Request\GetPaymentStatus())->setId(self::ID_2));

        $this->assertSame('sandbox-api.younited.com', $before->getUri()->getHost());
        $this->assertSame('/pay/payments/PAY-1/status', $before->getUri()->getPath());
        $this->assertSame('/pay/payments/PAY-1/status', $after->getUri()->getPath());
        $this->assertSame('/pay/payments/PAY-2/status', $reused->getUri()->getPath());
    }

    public function testUpdateMerchantReferenceDoesNotModifyCallerModel()
    {
        $model = (new UpdateMerchantReference())
            ->setPaymentId(self::ID_1)
            ->setMerchantReference('ORDER-1');
        $ignored = new \ReflectionProperty($model, 'ignoredProperties');
        if (PHP_VERSION_ID < 80100) {
            $ignored->setAccessible(true);
        }

        $request = (new UpdateMerchantReferenceRequest())->setModel($model);

        // Caller's model untouched (before the fix: ['paymentId'])
        $this->assertSame([], $ignored->getValue($model));
        // Request body unchanged by the fix. Note: setIgnoredProperties('paymentId') has never excluded the
        // field (AbstractModel compares getter names with property names): paymentId is still sent
        $body = json_decode((string) $request->getBody(), true);
        $this->assertSame(['paymentId' => self::ID_1, 'merchantReference' => 'ORDER-1'], $body);
    }
}
