FROM php:8.2-fpm-alpine

RUN apk add --no-cache icu-dev oniguruma-dev libcurl curl-dev $PHPIZE_DEPS \
    && docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring intl opcache bcmath curl \
    && apk del $PHPIZE_DEPS

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && { \
        echo "opcache.enable=1"; \
        echo "opcache.enable_cli=1"; \
        echo "opcache.validate_timestamps=1"; \
        echo "opcache.revalidate_freq=0"; \
        echo "memory_limit=256M"; \
    } > "$PHP_INI_DIR/conf.d/zz-nightwatch.ini"

COPY docker/php/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf
COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint

RUN chmod +x /usr/local/bin/entrypoint

WORKDIR /var/www/html

ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]
