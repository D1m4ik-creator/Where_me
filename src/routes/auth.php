<?php
declare(strict_types=1);

function registerAccount(): never
{
    $data = requestData();
    $username = requireUsername($data['username'] ?? null);
    $password = validatePassword($data['password'] ?? null);
    if (!is_string($data['password_confirmation'] ?? null) || !hash_equals($password, $data['password_confirmation'])) {
        jsonResponse(['error' => 'Пароль и подтверждение не совпадают.'], 422);
    }

    insertAccount($username, $password);

    jsonResponse(['message' => 'Аккаунт создан. Теперь войдите в систему.'], 201);
}

function loginAccount(): never
{
    $data = requestData();
    $username = is_string($data['username'] ?? null) ? trim($data['username']) : '';
    $password = is_string($data['password'] ?? null) && strlen($data['password']) <= 4096 ? $data['password'] : '';
    $appKey = configuredAppKey();
    $ipHash = requestIpHash($appKey);
    $pdo = database();
    enforceLoginAttemptLimit($pdo, $ipHash);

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
    renewSession();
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

function cancelLoginTwoFactor(): never
{
    unset($_SESSION['two_factor_pending_user_id'], $_SESSION['two_factor_pending_at']);
    renewSession();
    jsonResponse(['ok' => true, 'csrf_token' => $_SESSION['csrf_token']]);
}

function verifyLoginTwoFactor(): never
{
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
    $ipHash = requestIpHash($appKey);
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
    unset($_SESSION['two_factor_pending_user_id'], $_SESSION['two_factor_pending_at']);
    $_SESSION['user_id'] = $pendingUserId;
    renewSession();
    jsonResponse([
        'user' => publicUser(currentUser()),
        'two_factor_enabled' => true,
        'csrf_token' => $_SESSION['csrf_token'],
    ]);
}

function logoutAccount(): never
{
    $_SESSION = [];
    renewSession();
    jsonResponse(['ok' => true, 'csrf_token' => $_SESSION['csrf_token']]);
}
