# Где мы

Веб-сервис для профилей команды и карты примерного местоположения участников. Стек: PHP, PostgreSQL, Docker Compose, MapLibre GL JS и OpenFreeMap.

## Запуск

Нужны Docker Desktop и Docker Compose. Создайте `.env` из шаблона, если его ещё нет:

```powershell
Copy-Item .env.docker.example .env
```

В `.env` задайте `INITIAL_ADMIN_USERNAME`, `INITIAL_ADMIN_PASSWORD` (минимум 7 символов) и `POSTGRES_PASSWORD`. Сгенерируйте уникальный `APP_KEY`:

```powershell
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Вставьте результат в `APP_KEY` и запустите сервис:

```powershell
docker compose up --build -d
```

Откройте <http://localhost:8000> и войдите с учётными данными администратора из `.env`. Если администратор уже создан, значения `INITIAL_ADMIN_*` его пароль не меняют. Не публикуйте `.env` и не используйте примерные пароли в рабочей среде.

```powershell
docker compose down
```

Остановка сохраняет данные. **Не используйте `docker compose down -v`, если не хотите удалить базу и загруженные фотографии.** После первого запуска пароль PostgreSQL хранится в volume: изменение `POSTGRES_PASSWORD` в `.env` само по себе не меняет пароль в базе.

## Профиль и карта

Заполните имя, фамилию, страну и город в профиле. Адрес геокодируется через Nominatim; укажите осмысленный `GEOCODER_USER_AGENT` и соблюдайте [политику использования Nominatim](https://operations.osmfoundation.org/policies/nominatim/). Карта использует OpenFreeMap и данные OpenStreetMap; сохраняйте видимую атрибуцию. На карте показываются только приблизительные координаты и публичная карточка участника.

## Двухфакторная защита

В «Моём профиле» можно подключить TOTP-приложение, отключить 2FA и обновить 10 одноразовых резервных кодов. Секрет приложения шифруется `APP_KEY`, а в базе хранятся только хэши резервных кодов. Сохраните резервную копию `APP_KEY`: без этого ключа включённую 2FA нельзя будет восстановить.

Проверки 2FA: `docker compose exec app php /app/tests/totp.php` и `docker compose exec app php /app/tests/two_factor_flow.php` (приложение должно быть запущено).

## Структура

- [`public/`](public/) — интерфейс, API и статические файлы.
- [`src/`](src/) — настройки, работа с БД и геокодирование.
- [`database/schema.sql`](database/schema.sql) — схема PostgreSQL.
- [`docker-compose.yml`](docker-compose.yml) — приложение и база данных.
- [`package.json`](package.json) — зависимость для локальной генерации QR-кода.
- [Техническое задание](Техническое_задание_Веб_сервис_география_пользователей.md) — функции, API и требования безопасности.
