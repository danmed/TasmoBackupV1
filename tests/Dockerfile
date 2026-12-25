# The php that the tests outside of the image run in, make test builds it.
# Alpine like the image, the C library of Debian takes the language from
# somewhere else.
ARG PHP=8.5
FROM php:${PHP}-cli-alpine
RUN apk add --no-cache gettext icu-data-full icu-libs libintl libzip \
 && apk add --no-cache --virtual .build gettext-dev icu-dev libzip-dev \
 && docker-php-ext-install -j"$(nproc)" gettext intl pdo_mysql zip \
 && apk del .build
