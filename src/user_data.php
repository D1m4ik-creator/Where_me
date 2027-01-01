<?php
declare(strict_types=1);

function insertAccount(string $username, string $password, string $firstName = '', string $lastName = ''): int
{
    $pdo = database();
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (:username, :password) RETURNING id');
        $insert->execute(['username' => $username, 'password' => password_hash($password, PASSWORD_DEFAULT)]);
        $id = (int) $insert->fetchColumn();
        $pdo->prepare('INSERT INTO profiles (user_id, first_name, last_name) VALUES (:id, :first, :last)')
            ->execute(['id' => $id, 'first' => $firstName, 'last' => $lastName]);
        $pdo->commit();
        return $id;
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && $exception->getCode() === '23505') {
            jsonResponse(['error' => 'Этот логин уже занят. Выберите другой.'], 409);
        }
        throw $exception;
    }
}

function profileFields(array $data): array
{
    return [
        'first_name' => validateText($data['first_name'] ?? null, 'имя', 100, true),
        'last_name' => validateText($data['last_name'] ?? null, 'фамилия', 100, true),
        'country' => validateText($data['country'] ?? null, 'страна', 120),
        'city' => validateText($data['city'] ?? null, 'город', 120),
        'street' => validateText($data['street'] ?? null, 'улица', 160),
    ];
}

function addProfileCoordinates(array $fields, array $current): array
{
    try {
        [$fields['latitude'], $fields['longitude']] = coordinatesForAddress(
            $current, $fields['country'], $fields['city'], $fields['street']
        );
    } catch (DomainException | RuntimeException $exception) {
        jsonResponse(['error' => $exception->getMessage()], 422);
    }
    return $fields;
}

function writeProfile(PDO $pdo, int $userId, array $fields): void
{
    $statement = $pdo->prepare(
        'UPDATE profiles SET first_name = :first_name, last_name = :last_name,
         country = :country, city = :city, street = :street,
         latitude = :latitude, longitude = :longitude WHERE user_id = :id'
    );
    $statement->execute($fields + ['id' => $userId]);
}

function removePhoto(?string $filename): void
{
    if (userPhotoUrl($filename) === null) {
        return;
    }
    $path = ROOT_PATH . '/storage/uploads/' . $filename;
    if (is_file($path)) {
        unlink($path);
    }
}
