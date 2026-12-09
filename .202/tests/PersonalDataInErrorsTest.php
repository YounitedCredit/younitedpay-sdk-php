<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use YounitedPaySDK\Model\Error;
use YounitedPaySDK\Model\NewAPI\CustomerInformation;
use YounitedPaySDK\Model\PersonalInformation;
use YounitedPaySDK\Response\DefaultResponse;
use YounitedPaySDK\Stream;

/**
 * SD-004: no customer data in exception messages nor in error models
 */
class PersonalDataInErrorsTest extends TestCase
{
    // Synthetic placeholder values only
    const BIRTH_DATE = '31/12/1990';
    const PII_BODY = '{"email":"buyer@example.test","firstName":"Test","lastName":"Buyer"}';

    /**
     * @return array<string, array<mixed>>
     */
    public function birthDateModelProvider()
    {
        return [
            'PersonalInformation (legacy API)' => [new PersonalInformation()],
            'CustomerInformation (new API)' => [new CustomerInformation()],
        ];
    }

    /**
     * @dataProvider birthDateModelProvider
     *
     * @param PersonalInformation|CustomerInformation $model
     */
    public function testInvalidBirthDateIsNotInExceptionMessage($model)
    {
        try {
            $model->setBirthDate(self::BIRTH_DATE);
            $this->fail('An InvalidArgumentException was expected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString(self::BIRTH_DATE, $e->getMessage());
        }
    }

    /**
     * Scalar of the wrong type: InvalidArgumentException, not a TypeError from get_class()
     *
     * @dataProvider birthDateModelProvider
     *
     * @param PersonalInformation|CustomerInformation $model
     */
    public function testNonStringBirthDateThrowsInvalidArgument($model)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('integer is given');

        $model->setBirthDate(19901231);
    }

    /**
     * @dataProvider birthDateModelProvider
     *
     * @param PersonalInformation|CustomerInformation $model
     */
    public function testValidBirthDatesAreStillAccepted($model)
    {
        $model->setBirthDate('1990-12-31');
        $this->assertSame('1990-12-31', $model->getBirthDate());

        $model->setBirthDate(new \DateTime('1980-01-02'));
        $this->assertSame('1980-01-02', $model->getBirthDate());

        $model->setBirthDate(null);
        $this->assertNull($model->getBirthDate());
    }

    public function testErrorModelDoesNotContainRawBody()
    {
        $response = (new DefaultResponse())
            ->withStatus(400, 'Bad Request')
            ->withBody(Stream::create(self::PII_BODY));

        $model = $response->getModel();

        $this->assertInstanceOf(Error::class, $model);
        $this->assertSame(['Bad Request'], $model->getErrors());
        $this->assertStringNotContainsString('buyer@example.test', (string) json_encode($model->jsonSerialize()));
        // Still reachable on explicit request
        $this->assertSame(self::PII_BODY, (string) $response->getBody());
    }

    public function testInvalidJsonBodyIsNotInExceptionMessage()
    {
        $response = (new DefaultResponse())
            ->withStatus(200, 'OK')
            ->withBody(Stream::create('not json buyer@example.test'));

        try {
            $response->getModel();
            $this->fail('An InvalidArgumentException was expected');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('buyer@example.test', $e->getMessage());
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
        }
    }

    public function testSuccessBodyIsStillReturned()
    {
        $response = (new DefaultResponse())
            ->withStatus(200, 'OK')
            ->withBody(Stream::create('[{"code":"SHOP-1","name":"Shop"}]'));

        $this->assertSame([['code' => 'SHOP-1', 'name' => 'Shop']], $response->getModel()->getArrayCopy());
    }
}
