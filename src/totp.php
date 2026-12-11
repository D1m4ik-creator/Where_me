<?php
declare(strict_types=1);

function generateTotpSecret(): string
{
    return encodeTotpBase32(random_bytes(20));
}

function encodeTotpBase32(string $value): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bits = 0;
    $encoded = '';

    foreach (unpack('C*', $value) ?: [] as $byte) {
        $buffer = ($buffer << 8) | $byte;
        $bits += 8;
        while ($bits >= 5) {
            $bits -= 5;
            $encoded .= $alphabet[($buffer >> $bits) & 31];
            $buffer &= (1 << $bits) - 1;
        }
    }

    if ($bits > 0) {
        $encoded .= $alphabet[($buffer << (5 - $bits)) & 31];
    }
    return $encoded;
}

function decodeTotpBase32(string $encoded): string
{
    $encoded = strtoupper(str_replace('=', '', $encoded));
    if ($encoded === '' || preg_match('/\A[A-Z2-7]+\z/', $encoded) !== 1) {
        throw new InvalidArgumentException('Invalid TOTP secret.');
    }

    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bits = 0;
    $decoded = '';

    foreach (str_split($encoded) as $character) {
        $buffer = ($buffer << 5) | strpos($alphabet, $character);
        $bits += 5;
        if ($bits >= 8) {
            $bits -= 8;
            $decoded .= chr(($buffer >> $bits) & 255);
            $buffer &= (1 << $bits) - 1;
        }
    }
    return $decoded;
}

function totpCodeAt(string $secret, int $timestamp, int $digits = 6): string
{
    if (!in_array($digits, [6, 8], true)) {
        throw new InvalidArgumentException('TOTP codes must use six or eight digits.');
    }

    $counter = intdiv($timestamp, 30);
    $message = PHP_INT_SIZE >= 8 ? pack('J', $counter) : pack('N2', 0, $counter);
    $digest = hash_hmac('sha1', $message, decodeTotpBase32($secret), true);
    $offset = ord($digest[19]) & 0x0f;
    $value = unpack('N', substr($digest, $offset, 4))[1] & 0x7fffffff;
    $modulus = 10 ** $digits;

    return str_pad((string) ($value % $modulus), $digits, '0', STR_PAD_LEFT);
}

function matchingTotpCounter(string $secret, string $code, int $timestamp, int $digits = 6): ?int
{
    if (!in_array($digits, [6, 8], true) || preg_match('/\A\d{' . $digits . '}\z/', $code) !== 1) {
        return null;
    }

    $currentCounter = intdiv($timestamp, 30);
    foreach ([$currentCounter - 1, $currentCounter, $currentCounter + 1] as $counter) {
        if ($counter >= 0 && hash_equals(totpCodeAt($secret, $counter * 30, $digits), $code)) {
            return $counter;
        }
    }
    return null;
}

function totpProvisioningUri(string $issuer, string $username, string $secret): string
{
    $label = rawurlencode($issuer . ':' . $username);
    $parameters = http_build_query([
        'secret' => $secret,
        'issuer' => $issuer,
        'algorithm' => 'SHA1',
        'digits' => 6,
        'period' => 30,
    ], '', '&', PHP_QUERY_RFC3986);
    return 'otpauth://totp/' . $label . '?' . $parameters;
}

function encryptTotpSecret(string $secret, string $appKey): string
{
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt(
        $secret,
        'aes-256-gcm',
        deriveTwoFactorKey($appKey, 'secret-encryption'),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        'WhereI/TOTP/v1',
        16,
    );
    if ($ciphertext === false) {
        throw new RuntimeException('Could not encrypt TOTP secret.');
    }
    return base64_encode("\x01" . $iv . $tag . $ciphertext);
}

function decryptTotpSecret(string $encrypted, string $appKey): string
{
    $payload = base64_decode($encrypted, true);
    if ($payload === false || strlen($payload) < 30 || $payload[0] !== "\x01") {
        throw new RuntimeException('Invalid encrypted TOTP secret.');
    }

    $secret = openssl_decrypt(
        substr($payload, 29),
        'aes-256-gcm',
        deriveTwoFactorKey($appKey, 'secret-encryption'),
        OPENSSL_RAW_DATA,
        substr($payload, 1, 12),
        substr($payload, 13, 16),
        'WhereI/TOTP/v1',
    );
    if ($secret === false) {
        throw new RuntimeException('Could not decrypt TOTP secret.');
    }
    return $secret;
}

function normalizeRecoveryCode(string $code): ?string
{
    $normalized = strtoupper(str_replace(['-', ' '], '', trim($code)));
    return preg_match('/\A[A-F0-9]{16}\z/', $normalized) === 1 ? $normalized : null;
}

function generateRecoveryCodes(): array
{
    return array_map(static fn (): string => strtoupper(bin2hex(random_bytes(8))), range(1, 10));
}

function formatRecoveryCode(string $code): string
{
    return implode('-', str_split($code, 4));
}

function hashRecoveryCode(string $code, string $appKey): string
{
    $normalized = normalizeRecoveryCode($code);
    if ($normalized === null) {
        throw new InvalidArgumentException('Invalid recovery code.');
    }
    return hash_hmac('sha256', $normalized, deriveTwoFactorKey($appKey, 'recovery-code-hash'));
}

function verifyAndConsumeTwoFactorCode(PDO $pdo, int $userId, string $code, string $appKey): bool
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('Two-factor code verification requires a transaction.');
    }

    $query = $pdo->prepare(
        'SELECT secret_encrypted, last_used_counter FROM user_two_factor
         WHERE user_id = :id AND enabled_at IS NOT NULL FOR UPDATE'
    );
    $query->execute(['id' => $userId]);
    $twoFactor = $query->fetch();
    if (!$twoFactor) {
        return false;
    }

    $secret = decryptTotpSecret($twoFactor['secret_encrypted'], $appKey);
    $counter = matchingTotpCounter($secret, $code, time());
    if ($counter !== null && ($twoFactor['last_used_counter'] === null || $counter > (int) $twoFactor['last_used_counter'])) {
        $pdo->prepare('UPDATE user_two_factor SET last_used_counter = :counter WHERE user_id = :id')
            ->execute(['counter' => $counter, 'id' => $userId]);
        return true;
    }

    $normalized = normalizeRecoveryCode($code);
    if ($normalized === null) {
        return false;
    }
    $codes = $pdo->prepare('SELECT id, code_hash FROM two_factor_recovery_codes WHERE user_id = :id FOR UPDATE');
    $codes->execute(['id' => $userId]);
    $codeHash = hashRecoveryCode($normalized, $appKey);
    foreach ($codes->fetchAll() as $recoveryCode) {
        if (hash_equals($recoveryCode['code_hash'], $codeHash)) {
            $pdo->prepare('DELETE FROM two_factor_recovery_codes WHERE id = :id')->execute(['id' => $recoveryCode['id']]);
            return true;
        }
    }
    return false;
}

function deriveTwoFactorKey(string $appKey, string $purpose): string
{
    if (strlen($appKey) < 32 || str_contains($appKey, 'replace-with')) {
        throw new RuntimeException('APP_KEY must contain at least 32 characters to use two-factor authentication.');
    }
    return hash_hmac('sha256', 'WhereI/2FA/' . $purpose . '/v1', $appKey, true);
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
    enforceLoginAttemptLimit($pdo, $ipHash);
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

function replaceRecoveryCodes(PDO $pdo, int $userId, string $appKey): array
{
    $codes = generateRecoveryCodes();
    $pdo->prepare('DELETE FROM two_factor_recovery_codes WHERE user_id = :id')->execute(['id' => $userId]);
    $insert = $pdo->prepare(
        'INSERT INTO two_factor_recovery_codes (user_id, code_hash) VALUES (:user_id, :code_hash)'
    );
    foreach ($codes as $code) {
        $insert->execute([
            'user_id' => $userId,
            'code_hash' => hashRecoveryCode($code, $appKey),
        ]);
    }
    return $codes;
}
