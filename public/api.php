<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/helpers.php';
require dirname(__DIR__) . '/src/geocoder.php';
require dirname(__DIR__) . '/src/totp.php';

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

        $query = $pdo->prepare(
            'SELECT u.id, u.password_hash,
                    CASE WHEN t.enabled_at IS NOT NULL THEN 1 ELSE 0 END AS two_factor_enabled
             FROM users u LEFT JOIN user_two_factor t ON t.user_id = u.id
             WHERE LOWER(u.username) = LOWER(:username)'
        );
        $query->execute(['username' => $username]);
        $found = $query->fetch();
        if (!$found || !password_verify($password, $found['password_hash'])) {
            $pdo->prepare('INSERT INTO login_attempts (ip_hash) VALUES (:ip)')->execute(['ip' => $ipHash]);
            jsonResponse(['error' => 'Неверный логин или пароль.'], 401);
        }

        unset($_SESSION['user_id'], $_SESSION['two_factor_pending_user_id'], $_SESSION['two_factor_pending_at']);
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        if ((int) $found['two_factor_enabled'] === 1) {
            $_SESSION['two_factor_pending_user_id'] = (int) $found['id'];
            $_SESSION['two_factor_pending_at'] = time();
            jsonResponse(['two_factor_required' => true, 'csrf_token' => $_SESSION['csrf_token']]);
        }

        $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = :ip')->execute(['ip' => $ipHash]);
        $_SESSION['user_id'] = (int) $found['id'];
        jsonResponse([
            'user' => publicUser(currentUser()),
            'two_factor_enabled' => false,
            'csrf_token' => $_SESSION['csrf_token'],
        ]);
    }

    if ($method === 'POST' && $path === '/api/auth/2fa/cancel') {
        unset($_SESSION['two_factor_pending_user_id'], $_SESSION['two_factor_pending_at']);
        session_regenerate_id(true);
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        jsonResponse(['ok' => true, 'csrf_token' => $_SESSION['csrf_token']]);
    }

    if ($method === 'POST' && $path === '/api/auth/2fa/verify') {
        $pendingUserId = (int) ($_SESSION['two_factor_pending_user_id'] ?? 0);
        $pendingAt = (int) ($_SESSION['two_factor_pending_at'] ?? 0);
        if ($pendingUserId < 1 || $pendingAt < 1) {
            jsonResponse(['error' => 'Сначала войдите с логином и паролем.'], 401);
        }
        if (time() - $pendingAt > 300) {
            unset($_SESSION['two_factor_pending_user_id'], $_SESSION['two_factor_pending_at']);
            jsonResponse(['error' => 'Время подтверждения истекло. Войдите ещё раз.'], 401);
        }

        $appKey = configuredAppKey();
        $ipHash = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $appKey);
        $pdo = database();
        enforceTwoFactorAttemptLimit($pdo, $pendingUserId, $ipHash);
        $data = requestData();
        $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';

        $pdo->beginTransaction();
        try {
            $valid = verifyAndConsumeTwoFactorCode($pdo, $pendingUserId, $code, $appKey);
            if ($valid) {
                $pdo->commit();
            } else {
                $pdo->rollBack();
            }
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        if (!$valid) {
            recordTwoFactorFailure($pdo, $pendingUserId, $ipHash);
            jsonResponse(['error' => 'Неверный код. Проверьте приложение или резервный код.'], 401);
        }

        $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $pendingUserId]);
        $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = :ip')->execute(['ip' => $ipHash]);
        session_regenerate_id(true);
        unset($_SESSION['two_factor_pending_user_id'], $_SESSION['two_factor_pending_at']);
        $_SESSION['user_id'] = $pendingUserId;
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        jsonResponse([
            'user' => publicUser(currentUser()),
            'two_factor_enabled' => true,
            'csrf_token' => $_SESSION['csrf_token'],
        ]);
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
        $twoFactor = database()->prepare('SELECT 1 FROM user_two_factor WHERE user_id = :id AND enabled_at IS NOT NULL');
        $twoFactor->execute(['id' => $user['id']]);
        jsonResponse([
            'user' => publicUser($user),
            'map_user_count' => (int) $count,
            'two_factor_enabled' => $twoFactor->fetchColumn() !== false,
        ]);
    }

    if ($method === 'POST' && $path === '/api/profile/2fa/setup') {
        $user = requireUser();
        $data = requestData();
        $pdo = database();
        $appKey = configuredAppKey();
        $ipHash = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $appKey);
        confirmTwoFactorPassword($pdo, (int) $user['id'], $data['password'] ?? null, $ipHash);
        $secret = generateTotpSecret();
        $statement = $pdo->prepare(
            "INSERT INTO user_two_factor (user_id, secret_encrypted, setup_expires_at)
             VALUES (:id, :secret, CURRENT_TIMESTAMP + INTERVAL '10 minutes')
             ON CONFLICT (user_id) DO UPDATE SET
               secret_encrypted = EXCLUDED.secret_encrypted,
               setup_expires_at = EXCLUDED.setup_expires_at,
               enabled_at = NULL,
               last_used_counter = NULL
             WHERE user_two_factor.enabled_at IS NULL
             RETURNING user_id"
        );
        $statement->execute([
            'id' => $user['id'],
            'secret' => encryptTotpSecret($secret, $appKey),
        ]);
        if ($statement->fetchColumn() === false) {
            jsonResponse(['error' => 'Двухфакторная защита уже включена.'], 409);
        }
        jsonResponse([
            'secret' => $secret,
            'otpauth_uri' => totpProvisioningUri('Где мы', $user['username'], $secret),
            'message' => 'Отсканируйте QR-код и подтвердите настройку кодом из приложения.',
        ]);
    }

    if ($method === 'POST' && $path === '/api/profile/2fa/enable') {
        $user = requireUser();
        $data = requestData();
        $pdo = database();
        $appKey = configuredAppKey();
        $ipHash = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $appKey);
        confirmTwoFactorPassword($pdo, (int) $user['id'], $data['password'] ?? null, $ipHash);
        enforceTwoFactorAttemptLimit($pdo, (int) $user['id'], $ipHash);
        $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';
        $pdo->beginTransaction();
        try {
            $pending = $pdo->prepare(
                "SELECT secret_encrypted FROM user_two_factor
                 WHERE user_id = :id AND enabled_at IS NULL
                   AND setup_expires_at > CURRENT_TIMESTAMP FOR UPDATE"
            );
            $pending->execute(['id' => $user['id']]);
            $secretEncrypted = $pending->fetchColumn();
            if ($secretEncrypted === false) {
                $pdo->rollBack();
                jsonResponse(['error' => 'Настройка истекла. Начните подключение заново.'], 409);
            }

            $secret = decryptTotpSecret($secretEncrypted, $appKey);
            $counter = matchingTotpCounter($secret, $code, time());
            if ($counter === null) {
                $pdo->rollBack();
                recordTwoFactorFailure($pdo, (int) $user['id'], $ipHash);
                jsonResponse(['error' => 'Неверный код приложения. Проверьте время на устройстве и попробуйте снова.'], 422);
            }

            $codes = generateRecoveryCodes();
            $pdo->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = :id')->execute(['id' => $user['id']]);
            storeRecoveryCodes($pdo, (int) $user['id'], $codes, $appKey);
            $pdo->prepare(
                'UPDATE user_two_factor SET enabled_at = CURRENT_TIMESTAMP,
                 setup_expires_at = NULL, last_used_counter = :counter WHERE user_id = :id'
            )->execute(['counter' => $counter, 'id' => $user['id']]);
            $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $user['id']]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        jsonResponse([
            'enabled' => true,
            'recovery_codes' => array_map('formatRecoveryCode', $codes),
            'message' => 'Двухфакторная защита включена.',
        ]);
    }

    if ($method === 'POST' && $path === '/api/profile/2fa/cancel-setup') {
        $user = requireUser();
        $statement = database()->prepare('DELETE FROM user_two_factor WHERE user_id = :id AND enabled_at IS NULL');
        $statement->execute(['id' => $user['id']]);
        jsonResponse(['ok' => true]);
    }

    if ($method === 'POST' && $path === '/api/profile/2fa/disable') {
        $user = requireUser();
        $data = requestData();
        $pdo = database();
        $appKey = configuredAppKey();
        $ipHash = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $appKey);
        confirmTwoFactorPassword($pdo, (int) $user['id'], $data['password'] ?? null, $ipHash);
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = :id')->execute(['id' => $user['id']]);
            $deleted = $pdo->prepare('DELETE FROM user_two_factor WHERE user_id = :id AND enabled_at IS NOT NULL');
            $deleted->execute(['id' => $user['id']]);
            if ($deleted->rowCount() === 0) {
                $pdo->rollBack();
                jsonResponse(['error' => 'Двухфакторная защита не включена.'], 409);
            }
            $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $user['id']]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        jsonResponse(['enabled' => false, 'message' => 'Двухфакторная защита отключена.']);
    }

    if ($method === 'POST' && $path === '/api/profile/2fa/recovery-codes') {
        $user = requireUser();
        $data = requestData();
        $pdo = database();
        $appKey = configuredAppKey();
        $ipHash = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $appKey);
        confirmTwoFactorPassword($pdo, (int) $user['id'], $data['password'] ?? null, $ipHash);
        enforceTwoFactorAttemptLimit($pdo, (int) $user['id'], $ipHash);
        $code = is_string($data['code'] ?? null) ? trim($data['code']) : '';
        $pdo->beginTransaction();
        try {
            if (!verifyAndConsumeTwoFactorCode($pdo, (int) $user['id'], $code, $appKey)) {
                $pdo->rollBack();
                recordTwoFactorFailure($pdo, (int) $user['id'], $ipHash);
                jsonResponse(['error' => 'Неверный код приложения или резервный код.'], 422);
            }
            $codes = generateRecoveryCodes();
            $pdo->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = :id')->execute(['id' => $user['id']]);
            storeRecoveryCodes($pdo, (int) $user['id'], $codes, $appKey);
            $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $user['id']]);
            $pdo->commit();
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }
        jsonResponse([
            'recovery_codes' => array_map('formatRecoveryCode', $codes),
            'message' => 'Создан новый набор резервных кодов. Старые коды больше не работают.',
        ]);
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

function configuredAppKey(): string
{
    $appKey = envValue('APP_KEY');
    if (strlen($appKey) < 32 || str_contains($appKey, 'replace-with')) {
        jsonResponse(['error' => 'Сервис не настроен: задайте APP_KEY в .env.'], 503);
    }
    return $appKey;
}

function passwordMatchesForUser(PDO $pdo, int $userId, mixed $password): bool
{
    if (!is_string($password) || strlen($password) > 4096) {
        return false;
    }
    $query = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
    $query->execute(['id' => $userId]);
    $hash = $query->fetchColumn();
    return is_string($hash) && password_verify($password, $hash);
}

function confirmTwoFactorPassword(PDO $pdo, int $userId, mixed $password, string $ipHash): void
{
    $pdo->prepare("DELETE FROM login_attempts WHERE attempted_at < CURRENT_TIMESTAMP - INTERVAL '1 day'")->execute();
    $counter = $pdo->prepare(
        "SELECT COUNT(*) FROM login_attempts
         WHERE ip_hash = :ip AND attempted_at > CURRENT_TIMESTAMP - INTERVAL '15 minutes'"
    );
    $counter->execute(['ip' => $ipHash]);
    if ((int) $counter->fetchColumn() >= 10) {
        jsonResponse(['error' => 'Слишком много неудачных попыток. Попробуйте через 15 минут.'], 429);
    }
    if (!passwordMatchesForUser($pdo, $userId, $password)) {
        $pdo->prepare('INSERT INTO login_attempts (ip_hash) VALUES (:ip)')->execute(['ip' => $ipHash]);
        jsonResponse(['error' => 'Неверный пароль подтверждения.'], 422);
    }
    $pdo->prepare('DELETE FROM login_attempts WHERE ip_hash = :ip')->execute(['ip' => $ipHash]);
}

function enforceTwoFactorAttemptLimit(PDO $pdo, int $userId, string $ipHash): void
{
    $pdo->prepare("DELETE FROM two_factor_attempts WHERE attempted_at < CURRENT_TIMESTAMP - INTERVAL '1 day'")->execute();
    $query = $pdo->prepare(
        "SELECT COUNT(*) FROM two_factor_attempts
         WHERE attempted_at > CURRENT_TIMESTAMP - INTERVAL '15 minutes'
           AND (user_id = :user_id OR ip_hash = :ip_hash)"
    );
    $query->execute(['user_id' => $userId, 'ip_hash' => $ipHash]);
    if ((int) $query->fetchColumn() >= 5) {
        jsonResponse(['error' => 'Слишком много попыток подтверждения. Попробуйте через 15 минут.'], 429);
    }
}

function recordTwoFactorFailure(PDO $pdo, int $userId, string $ipHash): void
{
    $pdo->prepare('INSERT INTO two_factor_attempts (user_id, ip_hash) VALUES (:user_id, :ip_hash)')
        ->execute(['user_id' => $userId, 'ip_hash' => $ipHash]);
}

function storeRecoveryCodes(PDO $pdo, int $userId, array $codes, string $appKey): void
{
    $insert = $pdo->prepare(
        'INSERT INTO two_factor_recovery_codes (user_id, code_hash) VALUES (:user_id, :code_hash)'
    );
    foreach ($codes as $code) {
        $insert->execute([
            'user_id' => $userId,
            'code_hash' => hashRecoveryCode($code, $appKey),
        ]);
    }
}
