<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Adapter\CreatePaymentAdapter;
use YounitedPaySDK\Model\Address;
use YounitedPaySDK\Model\Basket;
use YounitedPaySDK\Model\BasketItem;
use YounitedPaySDK\Model\InitializeContract;
use YounitedPaySDK\Model\MerchantOrderContext;
use YounitedPaySDK\Model\MerchantUrls;
use YounitedPaySDK\Model\NewAPI\Request\CreatePayment;
use YounitedPaySDK\Model\NewAPI\TechnicalInformation;
use YounitedPaySDK\Model\PersonalInformation;
use YounitedPaySDK\Request\InitializeContractRequest;

/**
 * The legacy InitializeContract request converted by CreatePaymentAdapter must keep the requested amount and
 * maturity (loanRequest), as in 3.4: 3.5 dropped them and sent a null paymentType, refused by the API (400).
 */
class CreatePaymentAdapterTest extends TestCase
{
    /**
     * @return array<mixed>
     */
    private function convertedBody()
    {
        $contract = (new InitializeContract())
            ->setRequestedMaturity(10)
            ->setPersonalInformation(
                (new PersonalInformation())
                    ->setFirstName('Placeholder')
                    ->setLastName('Customer')
                    ->setEmailAddress('customer@example.com')
                    ->setCellPhoneNumber('+33600000000')
                    ->setAddress(
                        (new Address())
                            ->setStreetNumber('1')
                            ->setStreetName('Placeholder street')
                            ->setCity('City')
                            ->setPostalCode('75000')
                            ->setCountryCode('FR')
                    )
            )
            ->setBasket(
                (new Basket())
                    ->setBasketAmount(2500.0)
                    ->setItems([(new BasketItem())->setItemName('Item')->setQuantity(1)->setUnitPrice(2500.0)])
            )
            ->setMerchantUrls(
                (new MerchantUrls())
                    ->setOnApplicationFailedRedirectUrl('https://shop.example/failed')
                    ->setOnApplicationSucceededRedirectUrl('https://shop.example/succeeded')
                    ->setOnGrantedWebhookUrl('https://shop.example/granted')
                    ->setOnCanceledWebhookUrl('https://shop.example/canceled')
                    ->setOnWithdrawnWebhookUrl('https://shop.example/withdrawn')
            )
            ->setMerchantOrderContext((new MerchantOrderContext())->setChannel('ONLINE')->setMerchantReference('42'));

        $request = (new CreatePaymentAdapter())
            ->setShopCode('SHOP-CODE')
            ->setTechnicalInformation(
                (new TechnicalInformation())
                    ->setWebhookNotificationUrl('https://shop.example/notification')
                    ->setApiVersion('2025-01-01')
            )
            ->convertInitializeContract((new InitializeContractRequest())->setModel($contract));

        $this->assertSame('/payments/personal-loan', $request->getRequestTarget());

        return json_decode((string) $request->getBody(), true);
    }

    public function testRequestedAmountAndMaturityAreKept()
    {
        $body = $this->convertedBody();

        $this->assertArrayHasKey('loanRequest', $body);
        $this->assertEquals(2500.0, $body['loanRequest']['requestedAmount']);
        $this->assertSame(10, $body['loanRequest']['requestedMaturityInMonths']);
    }

    public function testFieldsOfThePaymentsEndpointAreNotSentEmpty()
    {
        $body = $this->convertedBody();

        foreach (['paymentType', 'purchaseAmount', 'installmentCount'] as $field) {
            $this->assertArrayNotHasKey($field, $body);
        }
    }

    public function testPaymentsEndpointFieldsAreSentWhenSetWithoutLoanRequest()
    {
        $body = (new CreatePayment())
            ->setPaymentType('PersonalLoan')
            ->setPurchaseAmount('2500.00')
            ->setInstallmentCount(10)
            ->jsonSerialize();

        $this->assertSame('PersonalLoan', $body['paymentType']);
        $this->assertSame('2500.00', $body['purchaseAmount']);
        $this->assertSame(10, $body['installmentCount']);
        $this->assertArrayNotHasKey('loanRequest', $body);
    }

    public function testCellPhoneNumberIsSentAsMobilePhoneNumber()
    {
        $body = $this->convertedBody();

        $this->assertSame('+33600000000', $body['customerInformation']['mobilePhoneNumber']);
    }
}
