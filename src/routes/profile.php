<?php
declare(strict_types=1);

function servePhoto(string $filename): never
{
    requireUser();
    $photoPath = ROOT_PATH . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . $filename;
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

function getCurrentProfile(): never
{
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

function saveProfile(): never
{
    $user = requireUser();
    $data = requestData();
    $fields = addProfileCoordinates(profileFields($data), $user);
    writeProfile(database(), (int) $user['id'], $fields);
    jsonResponse(['user' => publicUser(currentUser()), 'message' => 'Профиль сохранён.']);
}

function uploadPhoto(): never
{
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
    removePhoto($user['photo_path']);
    jsonResponse(['user' => publicUser(currentUser()), 'message' => 'Фотография обновлена.']);
}

function changePassword(): never
{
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
