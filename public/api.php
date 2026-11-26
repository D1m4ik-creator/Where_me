<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/helpers.php';
require dirname(__DIR__) . '/src/geocoder.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = preg_replace('#/+#', '/', $path);

try {
    if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        requireCsrf();
    }

    if ($method === 'GET' && preg_match('/\A\/api\/photos\/([a-f0-9]{32}\.(?:jpg|png|webp))\z/', $path, $photoMatch)) {
        requireUser();
        $photoPath = ROOT_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $photoMatch[1];
        if (!is_file($photoPath)) {
            jsonResponse(['error' => 'Фотография не найдена.'], 404);
        }
        $mime = match (pathinfo($photoPath, PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        };
        header('Content-Type: ' . $mime);
        header('Cache-Control: private, max-age=3600');
        readfile($photoPath);
        exit;
    }

    if ($method === 'POST' && $path === '/api/auth/register') {
        $data = requestData();
        $username = requireUsername($data['username'] ?? null);
        $password = validatePassword($data['password'] ?? null);
        if (!is_string($data['password_confirmation'] ?? null) || !hash_equals($password, $data['password_confirmation'])) {
            jsonResponse(['error' => 'Пароль и подтверждение не совпадают.'], 422);
        }

        $pdo = database();
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (:username, :password) RETURNING id');
            $insert->execute(['username' => $username, 'password' => password_hash($password, PASSWORD_DEFAULT)]);
            $id = (int) $insert->fetchColumn();
            $pdo->prepare('INSERT INTO profiles (user_id) VALUES (:id)')->execute(['id' => $id]);
            $pdo->commit();
        } catch (PDOException $exception) {
            $pdo->rollBack();
            if ($exception->getCode() === '23505') {
                jsonResponse(['error' => 'Этот логин уже занят. Выберите другой.'], 409);
            }
            throw $exception;
        }

        jsonResponse(['message' => 'Аккаунт создан. Теперь войдите в систему.'], 201);
    }

    if ($method === 'POST' && $path === '/api/auth/login') {
        $data = requestData();
        $username = is_string($data['username'] ?? null) ? trim($data['username']) : '';
        $password = is_string($data['password'] ?? null) && strlen($data['password']) <= 4096 ? $data['password'] : '';
        $appKey = envValue('APP_KEY');
        if (strlen($appKey) < 32 || str_contains($appKey, 'replace-with')) {
            jsonResponse(['error' => 'Сервис не настроен: задайте APP_KEY в .env.'], 503);
        }
        $ipHash = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $appKey);
        $pdo = database();
        $pdo->prepare("DELETE FROM login_attempts WHERE attempted_at < CURRENT_TIMESTAMP - INTERVAL '1 day'")->execute();
        $counter = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip_hash = :ip AND attempted_at > CURRENT_TIMESTAMP - INTERVAL '15 minutes'");
        $counter->execute(['ip' => $ipHash]);
        if ((int) $counter->fetchColumn() >= 10) {
            jsonResponse(['error' => 'Слишком много неудачных попыток. Попробуйте через 15 минут.'], 429);
        }

        $query = $pdo->prepare('SELECT id, password_hash FROM users WHERE LOWER(username) = LOWER(:username)');
        $query->execute(['username' => $username]);
        $found = $query->fetch();
        if (!$found || !password_verify($password, $found['password_hash'])) {
            $pdo->prepare('INSERT INTO login_attempts (ip_hash) VALUES (:ip)')->execute(['ip' => $ipHash]);
            jsonResponse(['error' => 'Неверный логин или пароль.'], 401);
        }

        $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = :ip')->execute(['ip' => $ipHash]);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $found['id'];
        jsonResponse(['user' => publicUser(currentUser())]);
    }

    if ($method === 'POST' && $path === '/api/auth/logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        jsonResponse(['ok' => true, 'csrf_token' => $_SESSION['csrf_token']]);
    }

    if ($method === 'GET' && $path === '/api/me') {
        $user = requireUser();
        $count = database()->query('SELECT COUNT(*) FROM profiles WHERE latitude IS NOT NULL AND longitude IS NOT NULL')->fetchColumn();
        jsonResponse(['user' => publicUser($user), 'map_user_count' => (int) $count]);
    }

    if ($method === 'PUT' && $path === '/api/profile') {
        $user = requireUser();
        $data = requestData();
        $firstName = validateText($data['first_name'] ?? null, 'имя', 100, true);
        $lastName = validateText($data['last_name'] ?? null, 'фамилия', 100, true);
        $country = validateText($data['country'] ?? null, 'страна', 120);
        $city = validateText($data['city'] ?? null, 'город', 120);
        $street = validateText($data['street'] ?? null, 'улица', 160);
        try {
            [$latitude, $longitude] = coordinatesForAddress($user, $country, $city, $street);
        } catch (DomainException | RuntimeException $exception) {
            jsonResponse(['error' => $exception->getMessage()], 422);
        }
        $statement = database()->prepare(
            'UPDATE profiles SET first_name = :first_name, last_name = :last_name,
             country = :country, city = :city, street = :street,
             latitude = :latitude, longitude = :longitude WHERE user_id = :id'
        );
        $statement->execute([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'country' => $country,
            'city' => $city,
            'street' => $street,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'id' => $user['id'],
        ]);
        jsonResponse(['user' => publicUser(currentUser()), 'message' => 'Профиль сохранён.']);
    }

    if ($method === 'POST' && $path === '/api/profile/photo') {
        $user = requireUser();
        $file = $_FILES['photo'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            jsonResponse(['error' => 'Выберите изображение для загрузки.'], 422);
        }
        if (($file['size'] ?? 0) < 1 || $file['size'] > 3 * 1024 * 1024 || !is_uploaded_file($file['tmp_name'])) {
            jsonResponse(['error' => 'Размер фотографии не должен превышать 3 МБ.'], 422);
        }
        $image = @getimagesize($file['tmp_name']);
        $extension = match ($image['mime'] ?? '') {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };
        if ($extension === null || ($image[0] ?? 0) > 6000 || ($image[1] ?? 0) > 6000) {
            jsonResponse(['error' => 'Поддерживаются JPEG, PNG или WebP до 6000×6000 пикселей.'], 422);
        }

        $filename = bin2hex(random_bytes(16)) . '.' . $extension;
        $destination = ROOT_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $filename;
        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException('Не удалось сохранить фотографию.');
        }
        try {
            $update = database()->prepare('UPDATE profiles SET photo_path = :photo WHERE user_id = :id');
            $update->execute(['photo' => $filename, 'id' => $user['id']]);
        } catch (Throwable $exception) {
            unlink($destination);
            throw $exception;
        }
        $oldPhoto = userPhotoUrl($user['photo_path']);
        if ($oldPhoto !== null) {
            $oldPath = ROOT_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . basename($oldPhoto);
            if (is_file($oldPath)) {
                unlink($oldPath);
            }
        }
        jsonResponse(['user' => publicUser(currentUser()), 'message' => 'Фотография обновлена.']);
    }

    if ($method === 'PUT' && $path === '/api/profile/password') {
        $user = requireUser();
        $data = requestData();
        $currentPassword = is_string($data['current_password'] ?? null) ? $data['current_password'] : '';
        $newPassword = validatePassword($data['new_password'] ?? null);
        $query = database()->prepare('SELECT password_hash FROM users WHERE id = :id');
        $query->execute(['id' => $user['id']]);
        if (!password_verify($currentPassword, (string) $query->fetchColumn())) {
            jsonResponse(['error' => 'Старый пароль указан неверно.'], 422);
        }
        database()->prepare('UPDATE users SET password_hash = :hash, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
            ->execute(['hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $user['id']]);
        jsonResponse(['message' => 'Пароль изменён.']);
    }

    if ($method === 'GET' && $path === '/api/map/users') {
        requireUser();
        $rows = database()->query(
            'SELECT u.id, p.first_name, p.last_name, p.photo_path, p.latitude, p.longitude
             FROM users u JOIN profiles p ON p.user_id = u.id
             WHERE p.latitude IS NOT NULL AND p.longitude IS NOT NULL
             ORDER BY u.id'
        )->fetchAll();
        $users = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'photo_url' => userPhotoUrl($row['photo_path']),
            'latitude' => round((float) $row['latitude'], 2),
            'longitude' => round((float) $row['longitude'], 2),
        ], $rows);
        jsonResponse(['users' => $users]);
    }

    if ($method === 'GET' && $path === '/api/admin/users') {
        requireAdmin();
        $rows = database()->query(
            'SELECT u.id, u.username, u.role, u.created_at, p.first_name, p.last_name,
                    p.photo_path, p.country, p.city, p.street, p.latitude, p.longitude
             FROM users u JOIN profiles p ON p.user_id = u.id ORDER BY u.created_at DESC'
        )->fetchAll();
        jsonResponse(['users' => array_map('publicUser', $rows)]);
    }

    if ($method === 'POST' && $path === '/api/admin/users') {
        requireAdmin();
        $data = requestData();
        $username = requireUsername($data['username'] ?? null);
        $password = validatePassword($data['password'] ?? null);
        $firstName = validateText($data['first_name'] ?? null, 'имя', 100, true);
        $lastName = validateText($data['last_name'] ?? null, 'фамилия', 100, true);
        $pdo = database();
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (:username, :password) RETURNING id');
            $insert->execute(['username' => $username, 'password' => password_hash($password, PASSWORD_DEFAULT)]);
            $id = (int) $insert->fetchColumn();
            $pdo->prepare('INSERT INTO profiles (user_id, first_name, last_name) VALUES (:id, :first, :last)')
                ->execute(['id' => $id, 'first' => $firstName, 'last' => $lastName]);
            $pdo->commit();
        } catch (PDOException $exception) {
            $pdo->rollBack();
            if ($exception->getCode() === '23505') {
                jsonResponse(['error' => 'Этот логин уже занят. Выберите другой.'], 409);
            }
            throw $exception;
        }
        jsonResponse(['user' => publicUser(currentUserById($id)), 'message' => 'Пользователь создан.'], 201);
    }

    if (preg_match('#\A/api/admin/users/(\d+)(?:/(role))?\z#', $path, $matches)) {
        $admin = requireAdmin();
        $targetId = (int) $matches[1];
        $isRoleRoute = ($matches[2] ?? '') === 'role';
        if ($isRoleRoute && $method === 'PATCH') {
            $data = requestData();
            $role = $data['role'] ?? null;
            if (!in_array($role, ['user', 'admin'], true)) {
                jsonResponse(['error' => 'Выберите допустимую роль.'], 422);
            }
            $pdo = database();
            $pdo->beginTransaction();
            $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
            $target = $pdo->prepare('SELECT role FROM users WHERE id = :id');
            $target->execute(['id' => $targetId]);
            $targetRole = $target->fetchColumn();
            if ($targetRole === false) {
                $pdo->rollBack();
                jsonResponse(['error' => 'Пользователь не найден.'], 404);
            }
            if ($targetRole === 'admin' && $role === 'user') {
                $admins = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
                if ($admins <= 1) {
                    $pdo->rollBack();
                    jsonResponse(['error' => 'Нельзя снять роль у последнего администратора.'], 409);
                }
            }
            $pdo->prepare('UPDATE users SET role = :role, updated_at = CURRENT_TIMESTAMP WHERE id = :id')
                ->execute(['role' => $role, 'id' => $targetId]);
            $pdo->commit();
            jsonResponse(['message' => 'Роль изменена.', 'role' => $role]);
        }
        if ($isRoleRoute || !in_array($method, ['PATCH', 'DELETE'], true)) {
            jsonResponse(['error' => 'Метод не поддерживается.'], 405);
        }
        if ($method === 'DELETE') {
            $pdo = database();
            $pdo->beginTransaction();
            $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
            $target = $pdo->prepare('SELECT role, p.photo_path FROM users u JOIN profiles p ON p.user_id = u.id WHERE u.id = :id');
            $target->execute(['id' => $targetId]);
            $targetUser = $target->fetch();
            if (!$targetUser) {
                $pdo->rollBack();
                jsonResponse(['error' => 'Пользователь не найден.'], 404);
            }
            if ($targetUser['role'] === 'admin' && (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() <= 1) {
                $pdo->rollBack();
                jsonResponse(['error' => 'Нельзя удалить последнего администратора.'], 409);
            }
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $targetId]);
            $pdo->commit();
            $oldPhoto = userPhotoUrl($targetUser['photo_path']);
            if ($oldPhoto !== null) {
                $oldPath = ROOT_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . basename($oldPhoto);
                if (is_file($oldPath)) {
                    unlink($oldPath);
                }
            }
            if ($targetId === (int) $admin['id']) {
                $_SESSION = [];
                session_regenerate_id(true);
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
                jsonResponse(['message' => 'Пользователь удалён.', 'csrf_token' => $_SESSION['csrf_token']]);
            }
            jsonResponse(['message' => 'Пользователь удалён.']);
        }

        $data = requestData();
        $username = requireUsername($data['username'] ?? null);
        $firstName = validateText($data['first_name'] ?? null, 'имя', 100, true);
        $lastName = validateText($data['last_name'] ?? null, 'фамилия', 100, true);
        $country = validateText($data['country'] ?? null, 'страна', 120);
        $city = validateText($data['city'] ?? null, 'город', 120);
        $street = validateText($data['street'] ?? null, 'улица', 160);
        $pdo = database();
        $existingProfile = $pdo->prepare(
            'SELECT p.country, p.city, p.street, p.latitude, p.longitude
             FROM profiles p JOIN users u ON u.id = p.user_id WHERE u.id = :id'
        );
        $existingProfile->execute(['id' => $targetId]);
        $oldProfile = $existingProfile->fetch();
        if (!$oldProfile) {
            jsonResponse(['error' => 'Пользователь не найден.'], 404);
        }
        try {
            [$latitude, $longitude] = coordinatesForAddress($oldProfile, $country, $city, $street);
        } catch (DomainException | RuntimeException $exception) {
            jsonResponse(['error' => $exception->getMessage()], 422);
        }
        $passwordHash = null;
        if (isset($data['password']) && $data['password'] !== '') {
            $passwordHash = password_hash(validatePassword($data['password']), PASSWORD_DEFAULT);
        }
        $pdo->beginTransaction();
        try {
            if ($passwordHash === null) {
                $updateUser = $pdo->prepare('UPDATE users SET username = :username, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
                $updateUser->execute(['username' => $username, 'id' => $targetId]);
            } else {
                $updateUser = $pdo->prepare(
                    'UPDATE users SET username = :username, password_hash = :password,
                     updated_at = CURRENT_TIMESTAMP WHERE id = :id'
                );
                $updateUser->execute(['username' => $username, 'password' => $passwordHash, 'id' => $targetId]);
            }
            if ($updateUser->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT 1 FROM users WHERE id = :id');
                $exists->execute(['id' => $targetId]);
                if (!$exists->fetchColumn()) {
                    $pdo->rollBack();
                    jsonResponse(['error' => 'Пользователь не найден.'], 404);
                }
            }
            $updateProfile = $pdo->prepare(
                'UPDATE profiles SET first_name = :first, last_name = :last, country = :country,
                 city = :city, street = :street, latitude = :latitude, longitude = :longitude WHERE user_id = :id'
            );
            $updateProfile->execute([
                'first' => $firstName, 'last' => $lastName, 'country' => $country,
                'city' => $city, 'street' => $street, 'latitude' => $latitude,
                'longitude' => $longitude, 'id' => $targetId,
            ]);
            $pdo->commit();
        } catch (PDOException $exception) {
            $pdo->rollBack();
            if ($exception->getCode() === '23505') {
                jsonResponse(['error' => 'Этот логин уже занят. Выберите другой.'], 409);
            }
            throw $exception;
        }
        jsonResponse(['user' => publicUser(currentUserById($targetId)), 'message' => 'Данные пользователя обновлены.']);
    }

    jsonResponse(['error' => 'Маршрут не найден.'], 404);
} catch (Throwable $exception) {
    error_log((string) $exception);
    jsonResponse(['error' => 'Внутренняя ошибка сервиса. Проверьте конфигурацию и журнал приложения.'], 500);
}

function currentUserById(int $id): array
{
    $query = database()->prepare(
        'SELECT u.id, u.username, u.role, p.first_name, p.last_name, p.photo_path,
                p.country, p.city, p.street, p.latitude, p.longitude
         FROM users u JOIN profiles p ON p.user_id = u.id WHERE u.id = :id'
    );
    $query->execute(['id' => $id]);
    $user = $query->fetch();
    if (!$user) {
        throw new RuntimeException('User disappeared after update.');
    }
    return $user;
}
