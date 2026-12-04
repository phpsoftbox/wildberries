<?php

declare(strict_types=1);

namespace PhpSoftBox\Wildberries\Tests;

use PhpSoftBox\Http\Message\Response;
use PhpSoftBox\Wildberries\Api\OrdersFbsApi;
use PhpSoftBox\Wildberries\Dto\OrdersFbs\Api\Marketplace\SupplyShippingPointsResponse;
use PhpSoftBox\Wildberries\Tests\Support\CreatesWildberriesClient;
use PhpSoftBox\Wildberries\WildberriesApiResponse;
use PhpSoftBox\Wildberries\WildberriesException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function json_encode;
use function parse_str;

use const JSON_THROW_ON_ERROR;

#[CoversClass(OrdersFbsApi::class)]
#[CoversMethod(OrdersFbsApi::class, 'supplyShippingPoints')]
#[CoversMethod(WildberriesApiResponse::class, 'makeDto')]
final class WildberriesSupplyShippingPointsTest extends TestCase
{
    use CreatesWildberriesClient;

    /**
     * Проверяет запрос к Marketplace и сохранение всех пунктов из ответа WB.
     *
     * @see OrdersFbsApi::supplyShippingPoints()
     * @see WildberriesApiResponse::all()
     * @see WildberriesApiResponse::makeDto()
     */
    #[Test]
    public function returnsAvailableAndUnavailablePoints(): void
    {
        $point = [
            'id'          => 100,
            'name'        => 'Москва Морской',
            'address'     => 'г Москва, Морской Проспект 54',
            'city'        => 'Москва',
            'officeType'  => 'sc',
            'latitude'    => 55.386871,
            'longitude'   => 37.588898,
            'fulfillment' => true,
            'available'   => true,
        ];
        $payload = [
            'shippingPoints' => [
                $point,
                [...$point, 'id' => 101, 'officeType' => 'pp', 'available' => false],
            ],
        ];
        [$client, $httpClient] = $this->createClient(new Response(200, [], json_encode($payload, JSON_THROW_ON_ERROR)));
        $query                 = [
            'city'       => 'Москва',
            'officeType' => 'sc,pp',
            'shippingDt' => '2026-12-07',
        ];

        $response = $client->ordersFbs()->supplyShippingPoints('WB-GI-100', $query);

        $request = $httpClient->lastRequest();
        self::assertNotNull($request);
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https', $request->getUri()->getScheme());
        self::assertSame('marketplace-api.wildberries.ru', $request->getUri()->getHost());
        self::assertSame('/api/marketplace/v3/fbs/supplies/WB-GI-100/shipping-points', $request->getUri()->getPath());
        self::assertSame('Bearer wb-token', $request->getHeaderLine('Authorization'));
        self::assertSame('', (string) $request->getBody());
        parse_str($request->getUri()->getQuery(), $actualQuery);
        self::assertSame($query, $actualQuery);
        self::assertSame($payload, $response->all());

        $dto = $response->makeDto();
        self::assertInstanceOf(SupplyShippingPointsResponse::class, $dto);
        self::assertCount(2, $dto->shippingPoints);
        self::assertSame(100, $dto->shippingPoints[0]->id);
        self::assertTrue($dto->shippingPoints[0]->available);
        self::assertSame(101, $dto->shippingPoints[1]->id);
        self::assertFalse($dto->shippingPoints[1]->available);
    }

    /**
     * Проверяет кодирование ID одним сегментом, запрос без даты и cargoType и ответ с пустым списком.
     *
     * @see OrdersFbsApi::supplyShippingPoints()
     * @see WildberriesApiResponse::all()
     * @see WildberriesApiResponse::makeDto()
     */
    #[Test]
    public function worksWithoutDateAndWithNoPoints(): void
    {
        [$client, $httpClient] = $this->createClient(new Response(200, [], '{"shippingPoints":[]}'));
        $query                 = ['city' => 'Москва', 'officeType' => 'sw'];

        $response = $client->ordersFbs()->supplyShippingPoints('WB-GI-100 / 42', $query + ['cargoType' => 2]);

        $request = $httpClient->lastRequest();
        self::assertNotNull($request);
        self::assertSame('/api/marketplace/v3/fbs/supplies/WB-GI-100%20%2F%2042/shipping-points', $request->getUri()->getPath());
        parse_str($request->getUri()->getQuery(), $actualQuery);
        self::assertSame($query, $actualQuery);
        self::assertSame(['shippingPoints' => []], $response->all());

        $dto = $response->makeDto();
        self::assertInstanceOf(SupplyShippingPointsResponse::class, $dto);
        self::assertSame([], $dto->shippingPoints);
    }

    /**
     * Проверяет, что ошибки поставки сохраняют HTTP-статус и тело ответа.
     *
     * @see OrdersFbsApi::supplyShippingPoints()
     * @see WildberriesException::statusCode()
     * @see WildberriesException::payload()
     * @param array<string, string> $payload
     */
    #[Test]
    #[DataProvider('errorResponses')]
    public function preservesSupplyError(int $status, array $payload): void
    {
        [$client, $httpClient] = $this->createClient(new Response($status, [], json_encode($payload, JSON_THROW_ON_ERROR)));

        try {
            $client->ordersFbs()->supplyShippingPoints('WB-GI-100', ['city' => 'Москва', 'officeType' => 'sc,pp']);
            self::fail('Ожидалась ошибка Wildberries.');
        } catch (WildberriesException $exception) {
            self::assertSame($status, $exception->statusCode());
            self::assertSame($payload, $exception->payload());
            self::assertCount(1, $httpClient->requests());
        }
    }

    /** @return iterable<string, array{int, array<string, string>}> */
    public static function errorResponses(): iterable
    {
        yield 'поставка не найдена' => [404, ['code' => 'NotFound', 'message' => 'Поставка не найдена']];
        yield 'поставка без сборочных заданий' => [409, ['code' => 'EmptySupply', 'message' => 'В поставке нет сборочных заданий']];
    }
}
