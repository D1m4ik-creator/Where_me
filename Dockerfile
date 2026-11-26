FROM php:8.3-cli-alpine

RUN apk add --no-cache libpq \
    && apk add --no-cache --virtual .build-deps $PHPIZE_DEPS postgresql-dev \
    && docker-php-ext-install pdo_pgsql \
    && apk del .build-deps

WORKDIR /app
COPY --chown=www-data:www-data . .
RUN php -r '$path = "/app/docker/entrypoint.sh"; $contents = file_get_contents($path); if ($contents === false || file_put_contents($path, str_replace("\r\n", "\n", $contents)) === false) { exit(1); }' \
    && mkdir -p /app/storage/uploads \
    && chown -R www-data:www-data /app/storage \
    && chmod +x /app/docker/entrypoint.sh

USER www-data
EXPOSE 8000
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["php", "-S", "0.0.0.0:8000", "-t", "public", "public/router.php"]
