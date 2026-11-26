<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Этот скрипт можно запустить только из консоли.\n");
    exit(1);
}

$username = getenv('INITIAL_ADMIN_USERNAME');
$password = getenv('INITIAL_ADMIN_PASSWORD');
if ($username === false || $username === '' || $password === false || $password === '') {
    fwrite(STDERR, "Задайте INITIAL_ADMIN_USERNAME и INITIAL_ADMIN_PASSWORD в .env.\n");
    exit(1);
}

$username = trim($username);
if ($username === '' || strlen($username) > 80 || preg_match('/[\x00-\x20\x7f]/', $username)) {
    fwrite(STDERR, "INITIAL_ADMIN_USERNAME должен содержать от 1 до 80 символов без пробелов.\n");
    exit(1);
}
$passwordLength = preg_match_all('/./us', $password);
if ($passwordLength === false || $passwordLength < 7 || strlen($password) > 4096) {
    fwrite(STDERR, "INITIAL_ADMIN_PASSWORD должен содержать не менее 7 символов.\n");
    exit(1);
}

$pdo = null;
try {
    $pdo = database();
    $pdo->beginTransaction();
    $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
    $adminCount = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    if ($adminCount > 0) {
        $pdo->commit();
        fwrite(STDOUT, "Администратор уже существует; учётные данные из .env не применялись.\n");
        exit(0);
    }

    $insert = $pdo->prepare(
        "INSERT INTO users (username, password_hash, role)
         VALUES (:username, :password_hash, 'admin') RETURNING id"
    );
    $insert->execute([
        'username' => $username,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]);
    $userId = (int) $insert->fetchColumn();
    $pdo->prepare('INSERT INTO profiles (user_id) VALUES (:user_id)')->execute(['user_id' => $userId]);
    $pdo->commit();
    fwrite(STDOUT, "Первый администратор создан из настроек окружения.\n");
} catch (Throwable $exception) {
    if ($pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Не удалось создать администратора: " . $exception->getMessage() . "\n");
    exit(1);
}
