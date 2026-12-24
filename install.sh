#!/bin/sh

if [ ! -e /var/www/html/data/config.inc.php ]; then
    if [ -e /data/options.json ]; then
        if [ -d /var/www/html/data ]; then
            rm /var/www/html/data
        else
            ln -s /data /var/www/html/data
        fi
        eval "$(/usr/bin/php -r '
            $opt = json_decode(file_get_contents("/data/options.json"), true);
            foreach ((array)$opt as $k => $v)
                if (is_scalar($v) && preg_match("/^[A-Za-z_][A-Za-z0-9_]*$/", $k))
                    echo "export ", $k, "=", escapeshellarg((string)$v), "\n";' |
            grep '^export ')"
    else
        mkdir --mode=775 /var/www/html/data
        chown www-data:www-data /var/www/html/data
    fi
    cp /var/www/html/config.inc.php.example /var/www/html/data/config.inc.php
fi

if [ -e /data/options.json ]; then
    USER=$(stat -c '%U' /data)
    if [ "${USER}" != "www-data" ]; then
        chown -R www-data:www-data /data
    fi
fi    

if [ ! -e /var/www/html/data/backups ]; then
    mkdir --mode=775 /var/www/html/data/backups
    chown www-data:www-data /var/www/html/data/backups
else
    USER=$(stat -c '%U' /var/www/html/data/backups)
    if [ "${USER}" != "www-data" ]; then
        chown -R www-data:www-data /var/www/html/data
    fi
fi

if [ ! -z "$TZ" ]; then
    for ini in /etc/${BUILD_PHP:-php*}/conf.d/custom.ini; do
      if [ -e "$ini" ]; then
        sed -i "s|UTC|${TZ}|" "$ini"
      fi
    done
fi

# The values land in single quoted php strings, by way of sed.
esc() {
    printf '%s' "$1" | sed -e "s/[\\\\']/\\\\&/g" -e 's/[\\&|]/\\&/g'
}
sed -i "s|mysqlserver|$(esc "$MYSQL_SERVER")|g" /var/www/html/data/config.inc.php
sed -i "s|mysqlusername|$(esc "$MYSQL_USERNAME")|g" /var/www/html/data/config.inc.php
sed -i "s|mysqlpassword|$(esc "$MYSQL_PASSWORD")|g" /var/www/html/data/config.inc.php
sed -i "s|sqlite|$DBTYPE|g" /var/www/html/data/config.inc.php
sed -i "s|data/tasmobackup|$DBNAME|g" /var/www/html/data/config.inc.php

#if [ "$DBTYPE" == "mysql" ]; then
#  docker-php-ext-install mysqli pdo_mysql
#fi

if [ ! -x /usr/bin/php ]; then
    echo "install.sh: /usr/bin/php is missing, cannot run upgrade.php," \
         "the database tables will not exist" >&2
elif ! su -l -p www-data -s /usr/bin/php /var/www/html/upgrade.php 1>/dev/null; then
    echo "install.sh: upgrade.php failed, the database tables may be" \
         "missing or out of date" >&2
fi

/usr/sbin/crond -l 9

#su nobody -s /bin/sh -c "$@"
exec "$@"
