<?php
declare(strict_types=1);

function listAdminUsers(): never
{
    requireAdmin();
    $rows = database()->query(
        'SELECT u.id, u.username, u.role, p.first_name, p.last_name,
                p.photo_path, p.country, p.city, p.street, p.latitude, p.longitude
         FROM users u JOIN profiles p ON p.user_id = u.id ORDER BY u.created_at DESC'
    )->fetchAll();
    jsonResponse(['users' => array_map('publicUser', $rows)]);
}

function createAdminUser(): never
{
    requireAdmin();
    $data = requestData();
    $username = requireUsername($data['username'] ?? null);
    $password = validatePassword($data['password'] ?? null);
    $firstName = validateText($data['first_name'] ?? null, 'имя', 100, true);
    $lastName = validateText($data['last_name'] ?? null, 'фамилия', 100, true);
    $id = insertAccount($username, $password, $firstName, $lastName);
    jsonResponse(['user' => publicUser(userById($id)), 'message' => 'Пользователь создан.'], 201);
}

function adminUserRoute(string $method, int $targetId): never
{
    $admin = requireAdmin();
    if ($method === 'PATCH') {
        editAdminUser($targetId);
    }
    if ($method === 'DELETE') {
        deleteAdminUser($targetId, (int) $admin['id']);
    }
    jsonResponse(['error' => 'Метод не поддерживается.'], 405);
}

function deleteAdminUser(int $targetId, int $adminId): never
{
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
    removePhoto($targetUser['photo_path']);
    if ($targetId === $adminId) {
        $_SESSION = [];
        renewSession();
        jsonResponse(['message' => 'Пользователь удалён.', 'csrf_token' => $_SESSION['csrf_token']]);
    }
    jsonResponse(['message' => 'Пользователь удалён.']);
}

function editAdminUser(int $targetId): never
{
    $data = requestData();
    $username = requireUsername($data['username'] ?? null);
    $fields = profileFields($data);
    $role = $data['role'] ?? null;
    if (array_key_exists('role', $data) && !in_array($role, ['user', 'admin'], true)) {
        jsonResponse(['error' => 'Выберите допустимую роль.'], 422);
    }
    $oldProfile = userById($targetId);
    if (!$oldProfile) {
        jsonResponse(['error' => 'Пользователь не найден.'], 404);
    }
    $fields = addProfileCoordinates($fields, $oldProfile);
    $passwordHash = null;
    if (isset($data['password']) && $data['password'] !== '') {
        $passwordHash = password_hash(validatePassword($data['password']), PASSWORD_DEFAULT);
    }

    $pdo = database();
    $pdo->beginTransaction();
    try {
        $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
        $target = $pdo->prepare('SELECT role FROM users WHERE id = :id');
        $target->execute(['id' => $targetId]);
        $currentRole = $target->fetchColumn();
        if ($currentRole === false) {
            $pdo->rollBack();
            jsonResponse(['error' => 'Пользователь не найден.'], 404);
        }
        $role = $role ?? $currentRole;
        if ($currentRole === 'admin' && $role === 'user'
            && (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() <= 1) {
            $pdo->rollBack();
            jsonResponse(['error' => 'Нельзя снять роль у последнего администратора.'], 409);
        }
        $update = $pdo->prepare(
            'UPDATE users SET username = :username, role = :role,
             password_hash = COALESCE(:password, password_hash), updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $update->execute(['username' => $username, 'role' => $role, 'password' => $passwordHash, 'id' => $targetId]);
        writeProfile($pdo, $targetId, $fields);
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($exception instanceof PDOException && $exception->getCode() === '23505') {
            jsonResponse(['error' => 'Этот логин уже занят. Выберите другой.'], 409);
        }
        throw $exception;
    }
    jsonResponse(['user' => publicUser(userById($targetId)), 'message' => 'Данные пользователя обновлены.']);
}
