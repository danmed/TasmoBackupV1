#!/bin/sh
# By address and not as localhost, a hosts file can map that name to one
# family only. Both are tried because apache listens on whatever there is.
case "${HTTP_PORT:=80}" in *[!0-9]*) HTTP_PORT=80 ;; esac # as in start.sh
for ip in 127.0.0.1 '[::1]'; do
    wget -q -Y off -T 12 -O /dev/null \
        "http://$ip:$HTTP_PORT/health.php" && exit 0
done
exit 1
