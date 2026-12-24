#!/bin/sh
# By address and not as localhost, a hosts file can map that name to one
# family only. Both are tried because apache listens on whatever there is.
for ip in 127.0.0.1 '[::1]'; do
    wget -q -Y off -T 12 -O /dev/null \
        "http://$ip:${HTTP_PORT:-80}/health.php" && exit 0
done
exit 1
