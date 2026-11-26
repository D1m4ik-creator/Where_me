<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

$schemaPath = dirname(__DIR__) . '/database/schema.sql';
$schema = file_get_contents($schemaPath);
if ($schema === false) {
    fwrite(STDERR, "Не удалось прочитать database/schema.sql.\n");
    exit(1);
}

try {
    database()->exec($schema);
    fwrite(STDOUT, "Схема базы данных успешно применена.\n");
} catch (Throwable $exception) {
    fwrite(STDERR, "Ошибка миграции: " . $exception->getMessage() . "\n");
    exit(1);
}
