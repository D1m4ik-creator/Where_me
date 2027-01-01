<?php
declare(strict_types=1);

function mapUsers(): never
{
    requireUser();
    $rows = database()->query(
        'SELECT u.id, p.first_name, p.last_name, p.city, p.country, p.photo_path, p.latitude, p.longitude
         FROM users u JOIN profiles p ON p.user_id = u.id
         WHERE p.latitude IS NOT NULL AND p.longitude IS NOT NULL
         ORDER BY u.id'
    )->fetchAll();
    $users = array_map(static fn (array $row): array => [
        'id' => (int) $row['id'],
        'first_name' => $row['first_name'],
        'last_name' => $row['last_name'],
        'city' => $row['city'],
        'country' => $row['country'],
        'photo_url' => userPhotoUrl($row['photo_path']),
        'latitude' => round((float) $row['latitude'], 2),
        'longitude' => round((float) $row['longitude'], 2),
    ], $rows);
    jsonResponse(['users' => $users]);
}
