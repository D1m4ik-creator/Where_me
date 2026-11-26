<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/totp.php';

function assertSameValue(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

$secret = encodeTotpBase32('12345678901234567890');
assertSameValue('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret, 'Base32 encoding vector failed.');
assertSameValue('12345678901234567890', decodeTotpBase32($secret), 'Base32 decoding vector failed.');

$vectors = [
    [59, '287082'],
    [1111111109, '081804'],
    [1111111111, '050471'],
    [1234567890, '005924'],
    [2000000000, '279037'],
];
if (PHP_INT_SIZE >= 8) {
    $vectors[] = [20000000000, '353130'];
}
foreach ($vectors as [$timestamp, $expected]) {
    assertSameValue($expected, totpCodeAt($secret, $timestamp), 'RFC 6238 six-digit vector failed.');
}
assertSameValue('94287082', totpCodeAt($secret, 59, 8), 'RFC 6238 eight-digit vector failed.');

$timestamp = 1111111111;
$currentCode = totpCodeAt($secret, $timestamp);
assertSameValue(intdiv($timestamp, 30), matchingTotpCounter($secret, $currentCode, $timestamp), 'TOTP matching failed.');
assertSameValue(null, matchingTotpCounter($secret, 'invalid', $timestamp), 'Invalid TOTP code was accepted.');

$appKey = str_repeat('integration-test-key-', 3);
$encrypted = encryptTotpSecret($secret, $appKey);
assertSameValue($secret, decryptTotpSecret($encrypted, $appKey), 'AES-GCM round-trip failed.');
try {
    decryptTotpSecret($encrypted, str_repeat('different-test-key-', 3));
    throw new RuntimeException('AES-GCM accepted a different application key.');
} catch (RuntimeException $exception) {
    if ($exception->getMessage() === 'AES-GCM accepted a different application key.') {
        throw $exception;
    }
}

$codes = generateRecoveryCodes();
assertSameValue(10, count($codes), 'Expected ten recovery codes.');
assertSameValue(10, count(array_unique($codes)), 'Recovery codes must be unique.');
foreach ($codes as $code) {
    assertSameValue(16, strlen($code), 'Recovery code length is invalid.');
    assertSameValue($code, normalizeRecoveryCode(formatRecoveryCode($code)), 'Recovery-code formatting failed.');
    assertSameValue(64, strlen(hashRecoveryCode($code, $appKey)), 'Recovery-code digest length is invalid.');
}

echo "TOTP, encryption and recovery-code tests passed.\n";
