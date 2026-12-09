<?php

namespace Tests\Unit;

use App\Support\StoreListCoordinates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StoreListCoordinatesTest extends TestCase
{
    #[DataProvider('coordinateHeaders')]
    public function test_it_normalizes_store_list_coordinates(?string $latitude, ?string $longitude, ?array $expected): void
    {
        self::assertSame($expected, StoreListCoordinates::fromHeaders($latitude, $longitude));
    }

    public static function coordinateHeaders(): iterable
    {
        $nearPortal = ['latitude' => 41.54, 'longitude' => 44.46];

        yield 'plain web coordinates' => ['41.54', '44.46', $nearPortal];
        yield 'installed Flutter coordinates' => [json_encode('41.54'), json_encode('44.46'), $nearPortal];
        yield 'mixed legacy clients' => ['  "41.54"  ', '44.46', $nearPortal];
        yield 'single zero is a real coordinate' => ['0', '"44.46"', ['latitude' => 0.0, 'longitude' => 44.46]];
        yield 'negative coordinates' => ['"-41.54"', '-44.46', ['latitude' => -41.54, 'longitude' => -44.46]];
        yield 'unset sentinel' => ['"0"', '0.0', null];
        yield 'both missing' => [null, null, null];
        yield 'one missing' => ['41.54', null, null];
        yield 'empty Flutter headers' => ['""', '', null];
        yield 'malformed JSON string' => ['"41.54', '44.46', null];
        yield 'invalid latitude' => ['"90.01"', '44.46', null];
        yield 'invalid longitude' => ['41.54', '180.01', null];
        yield 'nonfinite value' => ['"1e999"', '44.46', null];
    }
}
