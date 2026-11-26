<?php
declare(strict_types=1);

function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function requestData(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        jsonResponse(['error' => 'Некорректный формат данных.'], 400);
    }
    return $data;
}

function requireCsrf(): void
{
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($provided) || !hash_equals((string) ($_SESSION['csrf_token'] ?? ''), $provided)) {
        jsonResponse([
            'error' => 'Сессия обновлена. Повторите действие.',
            'csrf_token' => $_SESSION['csrf_token'],
        ], 419);
    }
}

function currentUser(): ?array
{
    if (!isset($_SESSION['user_id'])) {
        return null;
    }

    $query = database()->prepare(
        'SELECT u.id, u.username, u.role, p.first_name, p.last_name, p.photo_path,
                p.country, p.city, p.street, p.latitude, p.longitude
         FROM users u JOIN profiles p ON p.user_id = u.id WHERE u.id = :id'
    );
    $query->execute(['id' => $_SESSION['user_id']]);
    $user = $query->fetch();
    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }
    return $user;
}

function requireUser(): array
{
    $user = currentUser();
    if ($user === null) {
        jsonResponse(['error' => 'Для продолжения войдите в систему.'], 401);
    }
    return $user;
}

function requireAdmin(): array
{
    $user = requireUser();
    if ($user['role'] !== 'admin') {
        jsonResponse(['error' => 'Недостаточно прав для этого действия.'], 403);
    }
    return $user;
}

function passwordLength(string $password): int
{
    $count = preg_match_all('/./us', $password, $matches);
    return $count === false ? 0 : $count;
}

function validatePassword(mixed $password): string
{
    if (!is_string($password) || strlen($password) > 4096 || passwordLength($password) < 7) {
        jsonResponse(['error' => 'Пароль должен содержать не менее 7 символов.'], 422);
    }
    return $password;
}

function validateText(mixed $value, string $label, int $maxLength, bool $required = false): ?string
{
    if ($value === null && !$required) {
        return null;
    }
    if (!is_string($value)) {
        jsonResponse(['error' => 'Проверьте поле «' . $label . '».'], 422);
    }
    $value = trim($value);
    $length = passwordLength($value);
    if (($required && $length === 0) || $length > $maxLength) {
        jsonResponse(['error' => $required
            ? 'Заполните поле «' . $label . '» (не более ' . $maxLength . ' символов).'
            : 'Поле «' . $label . '» слишком длинное.'], 422);
    }
    return $value === '' ? null : $value;
}

function userPhotoUrl(?string $filename): ?string
{
    if ($filename === null || !preg_match('/\A[a-f0-9]{32}\.(?:jpg|png|webp)\z/', $filename)) {
        return null;
    }
    return '/api/photos/' . $filename;
}

function publicUser(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'username' => $row['username'],
        'role' => $row['role'],
        'first_name' => $row['first_name'],
        'last_name' => $row['last_name'],
        'photo_url' => userPhotoUrl($row['photo_path']),
        'country' => $row['country'],
        'city' => $row['city'],
        'street' => $row['street'],
        'latitude' => $row['latitude'] === null ? null : (float) $row['latitude'],
        'longitude' => $row['longitude'] === null ? null : (float) $row['longitude'],
    ];
}

function requireUsername(mixed $username): string
{
    if (!is_string($username)) {
        jsonResponse(['error' => 'Введите логин.'], 422);
    }
    $username = trim($username);
    if ($username === '' || strlen($username) > 80 || preg_match('/[\x00-\x20\x7f]/', $username)) {
        jsonResponse(['error' => 'Логин должен содержать от 1 до 80 символов без пробелов.'], 422);
    }
    return $username;
}
