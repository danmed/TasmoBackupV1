# The php that the tests outside of the image run in, make test builds it.
# Alpine like the image. msgfmt and xgettext are in the gettext package.
ARG PHP=8.5
FROM php:${PHP}-cli-alpine
RUN apk add --no-cache gettext icu-data-full icu-libs libzip \
 && apk add --no-cache --virtual .build icu-dev libzip-dev \
 && docker-php-ext-install -j"$(nproc)" intl pdo_mysql zip \
 && apk del .build
