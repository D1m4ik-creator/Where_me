<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/totp.php';

$pdo = database();
$username = '2fa-test-' . bin2hex(random_bytes(5));
$password = bin2hex(random_bytes(12));
$userId = 0;
$cookieFile = tempnam(sys_get_temp_dir(), 'where-i-2fa-');
$curl = curl_init();
$csrfToken = '';

function expectStatus(int $expected, array $response, string $step): array
{
    if ($response[0] !== $expected) {
        throw new RuntimeException($step . ' returned HTTP ' . $response[0] . '.');
    }
    return $response[1];
}

function apiRequest(string $method, string $path, ?array $data = null): array
{
    global $curl, $csrfToken;
    $headers = ['Accept: application/json', 'X-CSRF-Token: ' . $csrfToken];
    if ($data !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    curl_setopt_array($curl, [
        CURLOPT_URL => 'http://127.0.0.1:8000' . $path,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR),
    ]);
    $body = curl_exec($curl);
    if (!is_string($body)) {
        throw new RuntimeException('The local API request failed: ' . curl_error($curl));
    }
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('The local API returned invalid JSON.');
    }
    if (is_string($decoded['csrf_token'] ?? null)) {
        $csrfToken = $decoded['csrf_token'];
    }
    return [$status, $decoded];
}

try {
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEFILE => $cookieFile,
        CURLOPT_COOKIEJAR => $cookieFile,
        CURLOPT_TIMEOUT => 15,
    ]);
    $insertUser = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (:username, :password) RETURNING id');
    $insertUser->execute(['username' => $username, 'password' => password_hash($password, PASSWORD_DEFAULT)]);
    $userId = (int) $insertUser->fetchColumn();
    $pdo->prepare('INSERT INTO profiles (user_id) VALUES (:id)')->execute(['id' => $userId]);

    curl_setopt_array($curl, [
        CURLOPT_URL => 'http://127.0.0.1:8000/',
        CURLOPT_CUSTOMREQUEST => 'GET',
        CURLOPT_HTTPHEADER => ['Accept: text/html'],
        CURLOPT_POSTFIELDS => null,
    ]);
    $html = curl_exec($curl);
    if (!is_string($html) || preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $match) !== 1) {
        throw new RuntimeException('Could not obtain the CSRF token.');
    }
    $csrfToken = $match[1];

    $login = expectStatus(200, apiRequest('POST', '/api/auth/login', [
        'username' => $username,
        'password' => $password,
    ]), 'Initial login');
    if (($login['two_factor_required'] ?? false) !== false) {
        throw new RuntimeException('2FA was unexpectedly required before setup.');
    }

    expectStatus(422, apiRequest('POST', '/api/profile/2fa/setup', ['password' => 'wrong-password']), 'Wrong setup password');
    $setup = expectStatus(200, apiRequest('POST', '/api/profile/2fa/setup', ['password' => $password]), 'TOTP setup');
    expectStatus(422, apiRequest('POST', '/api/profile/2fa/enable', [
        'password' => $password,
        'code' => 'not-a-code',
    ]), 'Invalid setup code');

    $recoveryCodes = expectStatus(200, apiRequest('POST', '/api/profile/2fa/enable', [
        'password' => $password,
        'code' => totpCodeAt($setup['secret'], time()),
    ]), 'TOTP activation');
    if (count($recoveryCodes['recovery_codes'] ?? []) !== 10) {
        throw new RuntimeException('Activation did not issue ten recovery codes.');
    }

    $secretQuery = $pdo->prepare('SELECT secret_encrypted FROM user_two_factor WHERE user_id = :id AND enabled_at IS NOT NULL');
    $secretQuery->execute(['id' => $userId]);
    $encryptedSecret = $secretQuery->fetchColumn();
    if (!is_string($encryptedSecret) || $encryptedSecret === $setup['secret']
        || decryptTotpSecret($encryptedSecret, envValue('APP_KEY')) !== $setup['secret']) {
        throw new RuntimeException('The TOTP secret was not stored encrypted.');
    }
    $codeCount = $pdo->prepare('SELECT COUNT(*) FROM two_factor_recovery_codes WHERE user_id = :id');
    $codeCount->execute(['id' => $userId]);
    if ((int) $codeCount->fetchColumn() !== 10) {
        throw new RuntimeException('Recovery-code hashes were not stored.');
    }

    apiRequest('POST', '/api/auth/logout', []);
    $challenge = expectStatus(200, apiRequest('POST', '/api/auth/login', [
        'username' => $username,
        'password' => $password,
    ]), 'Login with 2FA');
    if (($challenge['two_factor_required'] ?? false) !== true || isset($challenge['user'])) {
        throw new RuntimeException('Login issued a full session before 2FA.');
    }
    expectStatus(401, apiRequest('GET', '/api/me'), 'Unauthenticated pending challenge');
    expectStatus(401, apiRequest('POST', '/api/auth/2fa/verify', ['code' => 'invalid']), 'Invalid login code');
    $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $userId]);
    expectStatus(200, apiRequest('POST', '/api/auth/2fa/verify', [
        'code' => $recoveryCodes['recovery_codes'][0],
    ]), 'Recovery-code login');

    apiRequest('POST', '/api/auth/logout', []);
    expectStatus(200, apiRequest('POST', '/api/auth/login', [
        'username' => $username,
        'password' => $password,
    ]), 'Second 2FA login');
    expectStatus(401, apiRequest('POST', '/api/auth/2fa/verify', [
        'code' => $recoveryCodes['recovery_codes'][0],
    ]), 'Reused recovery code');
    expectStatus(200, apiRequest('POST', '/api/auth/2fa/verify', [
        'code' => $recoveryCodes['recovery_codes'][1],
    ]), 'Second recovery-code login');

    apiRequest('POST', '/api/auth/logout', []);
    expectStatus(200, apiRequest('POST', '/api/auth/login', [
        'username' => $username,
        'password' => $password,
    ]), 'Rate-limit test login');
    $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $userId]);
    for ($attempt = 0; $attempt < 5; $attempt++) {
        expectStatus(401, apiRequest('POST', '/api/auth/2fa/verify', ['code' => 'invalid']), 'Failed code attempt');
    }
    expectStatus(429, apiRequest('POST', '/api/auth/2fa/verify', ['code' => 'invalid']), '2FA rate limit');
    $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $userId]);
    expectStatus(200, apiRequest('POST', '/api/auth/2fa/verify', [
        'code' => $recoveryCodes['recovery_codes'][2],
    ]), 'Login after rate-limit assertion');

    $newCodes = expectStatus(200, apiRequest('POST', '/api/profile/2fa/recovery-codes', [
        'password' => $password,
        'code' => $recoveryCodes['recovery_codes'][3],
    ]), 'Recovery-code regeneration');
    if (count($newCodes['recovery_codes'] ?? []) !== 10) {
        throw new RuntimeException('Regeneration did not issue ten recovery codes.');
    }
    $newCodeCount = $pdo->prepare('SELECT COUNT(*) FROM two_factor_recovery_codes WHERE user_id = :id');
    $newCodeCount->execute(['id' => $userId]);
    if ((int) $newCodeCount->fetchColumn() !== 10) {
        throw new RuntimeException('The regenerated recovery-code set was not saved.');
    }

    apiRequest('POST', '/api/auth/logout', []);
    expectStatus(200, apiRequest('POST', '/api/auth/login', [
        'username' => $username,
        'password' => $password,
    ]), 'Login after recovery-code regeneration');
    expectStatus(401, apiRequest('POST', '/api/auth/2fa/verify', [
        'code' => $recoveryCodes['recovery_codes'][4],
    ]), 'Revoked recovery code');
    $pdo->prepare('DELETE FROM two_factor_attempts WHERE user_id = :id')->execute(['id' => $userId]);
    expectStatus(200, apiRequest('POST', '/api/auth/2fa/verify', [
        'code' => $newCodes['recovery_codes'][0],
    ]), 'Login with regenerated recovery code');

    expectStatus(422, apiRequest('POST', '/api/profile/2fa/disable', ['password' => 'wrong-password']), 'Wrong disable password');
    expectStatus(200, apiRequest('POST', '/api/profile/2fa/disable', ['password' => $password]), '2FA disable');
    $twoFactorQuery = $pdo->prepare('SELECT COUNT(*) FROM user_two_factor WHERE user_id = :id');
    $twoFactorQuery->execute(['id' => $userId]);
    if ((int) $twoFactorQuery->fetchColumn() !== 0) {
        throw new RuntimeException('The TOTP secret remained after disabling 2FA.');
    }
    $newCodeCount->execute(['id' => $userId]);
    if ((int) $newCodeCount->fetchColumn() !== 0) {
        throw new RuntimeException('Recovery codes remained after disabling 2FA.');
    }

    apiRequest('POST', '/api/auth/logout', []);
    $plainLogin = expectStatus(200, apiRequest('POST', '/api/auth/login', [
        'username' => $username,
        'password' => $password,
    ]), 'Login after disabling 2FA');
    if (($plainLogin['two_factor_enabled'] ?? true) !== false || !isset($plainLogin['user'])) {
        throw new RuntimeException('Password-only login was not restored after disabling 2FA.');
    }

    echo "2FA API flow tests passed.\n";
} finally {
    if ($userId > 0) {
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $userId]);
    }
    if ($curl !== false) {
        curl_close($curl);
    }
    if (is_file($cookieFile)) {
        unlink($cookieFile);
    }
}
