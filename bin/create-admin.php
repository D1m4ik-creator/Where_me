<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Этот скрипт можно запустить только из консоли.\n");
    exit(1);
}

$username = trim((string) readline('Логин администратора: '));
if ($username === '' || strlen($username) > 80 || preg_match('/[\x00-\x20\x7f]/', $username)) {
    fwrite(STDERR, "Логин должен содержать от 1 до 80 символов без пробелов.\n");
    exit(1);
}

function readHiddenPassword(): string
{
    if (PHP_OS_FAMILY === 'Windows') {
        $script = '$s=Read-Host "Пароль (не менее 7 символов)" -AsSecureString; '
            . '$b=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($s); '
            . 'try {[Console]::WriteLine([Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes([Runtime.InteropServices.Marshal]::PtrToStringBSTR($b))))} '
            . 'finally {[Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b)}';
        $process = proc_open(['powershell.exe', '-NoProfile', '-Command', $script], [
            0 => ['file', 'php://stdin', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', 'php://stderr', 'w'],
        ], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Не удалось запустить защищённый ввод пароля.');
        }
        $encoded = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $password = base64_decode(trim((string) $encoded), true);
        if ($status !== 0 || $password === false) {
            throw new RuntimeException('Не удалось получить пароль из защищённого ввода.');
        }
        return $password;
    }

    $hasStty = trim((string) shell_exec('command -v stty 2>/dev/null')) !== '';
    if ($hasStty) {
        shell_exec('stty -echo');
        try {
            fwrite(STDOUT, 'Пароль (не менее 7 символов): ');
            $password = fgets(STDIN);
        } finally {
            shell_exec('stty echo');
            fwrite(STDOUT, PHP_EOL);
        }
        return rtrim((string) $password, "\r\n");
    }

    fwrite(STDOUT, "Пароль (не менее 7 символов; ввод будет виден): ");
    return rtrim((string) fgets(STDIN), "\r\n");
}

try {
    $password = readHiddenPassword();
    if (preg_match_all('/./us', $password) < 7 || strlen($password) > 4096) {
        throw new RuntimeException('Пароль должен содержать не менее 7 символов.');
    }
    $pdo = database();
    $pdo->beginTransaction();
    $pdo->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
    if ((int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() > 0) {
        $pdo->rollBack();
        throw new RuntimeException('Администратор уже создан. Новых пользователей добавляйте через панель.');
    }
    $insert = $pdo->prepare("INSERT INTO users (username, password_hash, role) VALUES (:username, :hash, 'admin') RETURNING id");
    $insert->execute(['username' => $username, 'hash' => password_hash($password, PASSWORD_DEFAULT)]);
    $id = (int) $insert->fetchColumn();
    $pdo->prepare('INSERT INTO profiles (user_id) VALUES (:id)')->execute(['id' => $id]);
    $pdo->commit();
    fwrite(STDOUT, "Первый администратор создан. Войдите и заполните профиль.\n");
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Ошибка: " . $exception->getMessage() . "\n");
    exit(1);
}
