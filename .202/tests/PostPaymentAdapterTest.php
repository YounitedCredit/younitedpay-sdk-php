<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Adapter\PostPaymentAdapter;
use YounitedPaySDK\Model\Address;
use YounitedPaySDK\Model\Basket;
use YounitedPaySDK\Model\BasketItem;
use YounitedPaySDK\Model\InitializeContract;
use YounitedPaySDK\Model\MerchantOrderContext;
use YounitedPaySDK\Model\MerchantUrls;
use YounitedPaySDK\Model\NewAPI\TechnicalInformation;
use YounitedPaySDK\Model\PersonalInformation;
use YounitedPaySDK\Request\InitializeContractRequest;

/**
 * The legacy PersonalInformation only has cellPhoneNumber: PostPaymentAdapter must map it to
 * customerInformation.mobilePhoneNumber (up to 3.5 it read a non-existent mobilePhoneNumber and sent null).
 */
class PostPaymentAdapterTest extends TestCase
{
    public function testCellPhoneNumberIsSentAsMobilePhoneNumber()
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

        $request = (new PostPaymentAdapter())
            ->setShopCode('SHOP-CODE')
            ->setTechnicalInformation(
                (new TechnicalInformation())
                    ->setWebhookNotificationUrl('https://shop.example/notification')
                    ->setApiVersion('2025-01-01')
            )
            ->setType('PersonalLoan')
            ->setPurchaseAmount('2500.00')
            ->setInstallmentCount(10)
            ->convertInitializeContract((new InitializeContractRequest())->setModel($contract));

        $body = json_decode((string) $request->getBody(), true);

        $this->assertSame('+33600000000', $body['customerInformation']['mobilePhoneNumber']);
    }
}
