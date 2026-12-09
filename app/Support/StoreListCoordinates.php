<?php

namespace App\Support;

final class StoreListCoordinates
{
    /** @return array{latitude: float, longitude: float}|null */
    public static function fromHeaders(?string $latitude, ?string $longitude): ?array
    {
        $latitude = self::parse($latitude, 90);
        $longitude = self::parse($longitude, 180);

        // Installed Flutter versions may use (0, 0) for an unset address.
        if ($latitude === null || $longitude === null || ($latitude === 0.0 && $longitude === 0.0)) {
            return null;
        }

        return ['latitude' => $latitude, 'longitude' => $longitude];
    }

    private static function parse(?string $header, int $limit): ?float
    {
        $value = trim($header ?? '');

        // Existing Flutter clients JSON-encode coordinate strings; web sends plain numbers.
        if (str_starts_with($value, '"')) {
            $value = json_decode($value);
        }

        if (! is_numeric($value)) {
            return null;
        }

        $coordinate = (float) $value;

        return is_finite($coordinate) && abs($coordinate) <= $limit ? $coordinate : null;
    }
}
