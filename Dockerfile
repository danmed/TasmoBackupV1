# Alpine supports the php packages of a release for about six months, until
# the next Alpine is out. Raise this twice a year. ARG BUILD_FROM is not used
# on purpose, build scripts for 1.x set it to the old base image.
ARG ALPINE=3.25

FROM alpine:${ALPINE} AS app
RUN apk add --no-cache gettext
COPY . /app
# The pages belong to root, the app has no reason to change them.
RUN cd /app \
 && mv container /tasmobackup \
 && for po in locale/*/LC_MESSAGES/*.po; do \
      msgfmt -o "${po%.po}.mo" "$po" || exit 1; \
    done \
 && chmod -R a+rX,go-w /app /tasmobackup \
 && chmod a+x /tasmobackup/*.sh

FROM alpine:${ALPINE}
ARG PHP=85
# setpriv from util-linux, the one in busybox cannot change the user.
RUN apk upgrade --no-cache \
 && apk add --no-cache \
      apache2 \
      icu-data-full \
      php${PHP} \
      php${PHP}-apache2 \
      php${PHP}-curl \
      php${PHP}-gettext \
      php${PHP}-intl \
      php${PHP}-openssl \
      php${PHP}-pdo_mysql \
      php${PHP}-pdo_sqlite \
      php${PHP}-zip \
      setpriv \
      supercronic \
      tzdata \
 && ln -sf php${PHP} /usr/bin/php \
 && ln -sf mod_php${PHP}.so /usr/lib/apache2/mod_php.so \
 && adduser -u 82 -D -H -S -G www-data www-data

COPY --from=app /tasmobackup /etc/tasmobackup
COPY --from=app /app /var/www/html
# Php says itself which folder it reads settings from. The last lines ask the
# php inside the web server whether it did, the build stops when it did not.
# A named volume takes over the owner of the folder it is mounted on.
RUN ln -s /etc/tasmobackup/php.ini "$(php -r 'echo PHP_CONFIG_FILE_SCAN_DIR;')/zz_tasmobackup.ini" \
 && install -d -o www-data -g www-data -m 775 /var/www/html/data \
 && cd /var/www/html \
 && echo '<?php echo ini_get("opcache.preferred_memory_model");' > check.php \
 && chown www-data /proc/$$/fd/1 /proc/$$/fd/2 \
 && HTTP_PORT=8099 setpriv --reuid=82 --regid=82 --clear-groups httpd -f /etc/tasmobackup/httpd.conf \
 && for try in 1 2 3 4 5 6 7 8 9 10; do \
      sleep 1; model=$(wget -q -O - http://127.0.0.1:8099/check.php) && break; \
    done \
 && kill "$(cat /tmp/httpd.pid)" && sleep 1 && rm -f check.php /tmp/* \
 && { [ "$model" = shm ] || { echo "php in apache has opcache.preferred_memory_model \"$model\", not shm"; exit 1; }; }

WORKDIR /var/www/html
EXPOSE 80
# Home Assistant waits for the first good check before it calls the app
# started, that is what start-interval is for.
HEALTHCHECK --interval=60s --timeout=30s --retries=3 \
    --start-period=90s --start-interval=2s \
    CMD ["/etc/tasmobackup/healthcheck.sh"]
CMD ["/etc/tasmobackup/start.sh"]

ARG BUILD_ARCH
ARG BUILD_DATE
ARG BUILD_REF
ARG BUILD_VERSION
LABEL maintainer="Dan Medhurst (danmed@gmail.com)" \
  Description="Manage Tasmota scheduled backups and restores." \
  ForkedFrom="" \
  io.hass.name="TasmoBackup" \
  io.hass.description="Manage Tasmota scheduled backups and restores." \
  io.hass.arch="${BUILD_ARCH}" \
  io.hass.type="addon" \
  io.hass.version=${BUILD_VERSION} \
  org.label-schema.schema-version="1.0" \
  org.label-schema.build-date="${BUILD_DATE}" \
  org.label-schema.name="TasmoBackup" \
  org.label-schema.description="Manage Tasmota scheduled backups and restores." \
  org.label-schema.url="https://github.com/danmed/TasmoBackupV1" \
  org.label-schema.usage="https://github.com/danmed/TasmoBackupV1/tree/master/README.md" \
  org.label-schema.vcs-url="https://github.com/danmed/TasmoBackupV1" \
  org.label-schema.vcs-ref="${BUILD_REF}" \
  org.label-schema.version="${BUILD_VERSION}" \
  org.opencontainers.image.source="https://github.com/danmed/TasmoBackupV1" \
  org.opencontainers.image.version="${BUILD_VERSION}"
