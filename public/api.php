<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';
require ROOT_PATH . '/src/helpers.php';
require ROOT_PATH . '/src/geocoder.php';
require ROOT_PATH . '/src/totp.php';

require ROOT_PATH . '/src/user_data.php';
require ROOT_PATH . '/src/routes/auth.php';
require ROOT_PATH . '/src/routes/profile.php';
require ROOT_PATH . '/src/routes/two_factor.php';
require ROOT_PATH . '/src/routes/map.php';
require ROOT_PATH . '/src/routes/admin.php';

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
        servePhoto($photoMatch[1]);
    }

    if (preg_match('#\A/api/admin/users/(\d+)(?:/(role))?\z#', $path, $matches)) {
        adminUserRoute($method, (int) $matches[1], ($matches[2] ?? '') === 'role');
    }

    match ($method . ' ' . $path) {
        'POST /api/auth/register' => registerAccount(),
        'POST /api/auth/login' => loginAccount(),
        'POST /api/auth/2fa/cancel' => cancelLoginTwoFactor(),
        'POST /api/auth/2fa/verify' => verifyLoginTwoFactor(),
        'POST /api/auth/logout' => logoutAccount(),
        'GET /api/me' => getCurrentProfile(),
        'POST /api/profile/2fa/setup' => setupTwoFactor(),
        'POST /api/profile/2fa/enable' => enableTwoFactor(),
        'POST /api/profile/2fa/cancel-setup' => cancelTwoFactorSetup(),
        'POST /api/profile/2fa/disable' => disableTwoFactor(),
        'POST /api/profile/2fa/recovery-codes' => renewRecoveryCodes(),
        'PUT /api/profile' => saveProfile(),
        'POST /api/profile/photo' => uploadPhoto(),
        'PUT /api/profile/password' => changePassword(),
        'GET /api/map/users' => mapUsers(),
        'GET /api/admin/users' => listAdminUsers(),
        'POST /api/admin/users' => createAdminUser(),
        default => jsonResponse(['error' => 'Маршрут не найден.'], 404),
    };
} catch (Throwable $exception) {
    error_log((string) $exception);
    jsonResponse(['error' => 'Внутренняя ошибка сервиса. Проверьте конфигурацию и журнал приложения.'], 500);
}
