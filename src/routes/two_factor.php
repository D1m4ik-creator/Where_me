<?php
declare(strict_types=1);

function setupTwoFactor(): never
{
    $user = requireUser();
    $data = requestData();
    $pdo = database();
    $appKey = configuredAppKey();
    $ipHash = requestIpHash($appKey);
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

function enableTwoFactor(): never
{
    $user = requireUser();
    $data = requestData();
    $pdo = database();
    $appKey = configuredAppKey();
    $ipHash = requestIpHash($appKey);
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

        $codes = replaceRecoveryCodes($pdo, (int) $user['id'], $appKey);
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

function cancelTwoFactorSetup(): never
{
    $user = requireUser();
    $statement = database()->prepare('DELETE FROM user_two_factor WHERE user_id = :id AND enabled_at IS NULL');
    $statement->execute(['id' => $user['id']]);
    jsonResponse(['ok' => true]);
}

function disableTwoFactor(): never
{
    $user = requireUser();
    $data = requestData();
    $pdo = database();
    $appKey = configuredAppKey();
    $ipHash = requestIpHash($appKey);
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

function renewRecoveryCodes(): never
{
    $user = requireUser();
    $data = requestData();
    $pdo = database();
    $appKey = configuredAppKey();
    $ipHash = requestIpHash($appKey);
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
        $codes = replaceRecoveryCodes($pdo, (int) $user['id'], $appKey);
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
