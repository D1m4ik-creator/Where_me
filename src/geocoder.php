<?php
declare(strict_types=1);

function geocoderUserAgent(): string
{
    $userAgent = trim(envValue('GEOCODER_USER_AGENT', 'WhereI/1.0'));
    if ($userAgent === '') {
        throw new RuntimeException('GEOCODER_USER_AGENT пуст. Задайте в .env идентификатор приложения, например WhereI/1.0.');
    }
    if (str_contains(strtolower($userAgent), 'example.com') || str_contains(strtolower($userAgent), 'your-email')) {
        error_log('GEOCODER_USER_AGENT contains a placeholder contact; using WhereI/1.0 without a contact address.');
        $userAgent = 'WhereI/1.0';
    }
    return $userAgent;
}

function geocodeAddress(string $country, string $city, ?string $street): array
{
    $userAgent = geocoderUserAgent();

    $address = array_filter([$street, $city, $country], static fn ($part) => $part !== null && $part !== '');
    $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
        'q' => implode(', ', $address),
        'format' => 'jsonv2',
        'limit' => 1,
    ]);
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 8,
            'ignore_errors' => true,
            'header' => "User-Agent: {$userAgent}\r\nAccept: application/json\r\n",
        ],
    ]);
    set_error_handler(static function (int $severity, string $message): never {
        throw new RuntimeException('Не удалось связаться с сервисом геокодирования.');
    });
    try {
        $response = file_get_contents($url, false, $context);
    } finally {
        restore_error_handler();
    }

    if (!isset($http_response_header[0]) || !preg_match('/\s2\d\d\s/', $http_response_header[0])) {
        throw new RuntimeException('Сервис геокодирования временно недоступен. Повторите попытку позже.');
    }
    $results = json_decode($response === false ? '' : $response, true);
    if (!is_array($results) || !isset($results[0]['lat'], $results[0]['lon'])) {
        throw new DomainException('Не удалось найти это местоположение. Проверьте страну и город.');
    }

    $latitude = filter_var($results[0]['lat'], FILTER_VALIDATE_FLOAT);
    $longitude = filter_var($results[0]['lon'], FILTER_VALIDATE_FLOAT);
    if ($latitude === false || $longitude === false || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        throw new RuntimeException('Сервис геокодирования вернул некорректные координаты.');
    }
    return [(float) $latitude, (float) $longitude];
}

function coordinatesForAddress(?array $current, ?string $country, ?string $city, ?string $street): array
{
    if ($country === null || $city === null) {
        return [null, null];
    }

    if ($current !== null
        && $current['country'] === $country
        && $current['city'] === $city
        && $current['street'] === $street
        && $current['latitude'] !== null
        && $current['longitude'] !== null) {
        return [(float) $current['latitude'], (float) $current['longitude']];
    }

    return geocodeAddress($country, $city, $street);
}
