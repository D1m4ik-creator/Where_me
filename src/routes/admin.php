<?php
declare(strict_types=1);

function listAdminUsers(): never
{
    requireAdmin();
    $rows = database()->query(
        'SELECT u.id, u.username, u.role, u.created_at, p.first_name, p.last_name,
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

function adminUserRoute(string $method, int $targetId, bool $isRoleRoute): never
{
    $admin = requireAdmin();
    if ($isRoleRoute && $method === 'PATCH') {
        changeAdminRole($targetId);
    }
    if ($isRoleRoute || !in_array($method, ['PATCH', 'DELETE'], true)) {
        jsonResponse(['error' => 'Метод не поддерживается.'], 405);
    }
    if ($method === 'DELETE') {
        deleteAdminUser($targetId, (int) $admin['id']);
    }
    editAdminUser($targetId);
}

function changeAdminRole(int $targetId): never
{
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
    $fields = addProfileCoordinates($fields, $oldProfile);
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
        writeProfile($pdo, $targetId, $fields);
        $pdo->commit();
    } catch (PDOException $exception) {
        $pdo->rollBack();
        if ($exception->getCode() === '23505') {
            jsonResponse(['error' => 'Этот логин уже занят. Выберите другой.'], 409);
        }
        throw $exception;
    }
    jsonResponse(['user' => publicUser(userById($targetId)), 'message' => 'Данные пользователя обновлены.']);
}
