#!/bin/sh
# Starts TasmoBackup. As root it gets the data folder ready and then runs
# itself again as the app user, so nothing that serves pages or talks to
# devices runs as root. Started as any other user it skips that part, which
# is what docker --user and kubernetes runAsNonRoot need.

app=/var/www/html
data=$app/data

log() { echo "TasmoBackup [start] $*" >&2; }

# Home Assistant keeps the data and the options in /data and makes a new
# container on every start. The options are the only place to configure this
# there, so they are written into the config every time.
if [ -e /data/options.json ]; then
    [ -L "$data" ] || rmdir "$data" 2>/dev/null
    [ -e "$data" ] || ln -s /data "$data"
    [ "$(id -u)" != 0 ] || php /etc/tasmobackup/homeassistant.php ||
        log "could not write the config from /data/options.json, keeping the old one"
fi

if [ "$(id -u)" = 0 ]; then
    uid=${PUID:-82} gid=${PGID:-82}
    case "$uid$gid" in *[!0-9]*)
        log "PUID and PGID have to be numbers, using 82:82"
        uid=82 gid=82 ;;
    esac
    if [ "$uid" -eq 0 ]; then
        log "PUID 0 is root, using 82 instead"
        uid=82
    fi
    mkdir -p "$data"
    # Images before 1.03 used uid 33, and a changed PUID needs this too. Not
    # every network share lets the owner change, the check below decides.
    find "$data/" \( ! -user "$uid" -o ! -group "$gid" \) \
        -exec chown -h "$uid:$gid" {} + 2>/dev/null
    # The log is a pipe that belongs to root, apache opens it by name. No
    # redirection here, busybox would apply it to this shell's own fd 2.
    chown "$uid" /proc/$$/fd/1 /proc/$$/fd/2
    # Port 80 needs this one capability on hosts that do not open the low
    # ports to everyone. It is refused when the container may not have it.
    run="setpriv --reuid=$uid --regid=$gid --clear-groups"
    caps="--inh-caps=-all,+net_bind_service --ambient-caps=-all,+net_bind_service"
    $run $caps true 2>/dev/null || caps=
    exec $run $caps "$0" "$@"
    exit 1
fi

if ! mkdir -p "$data/backups" 2>/dev/null || [ ! -w "$data" ]; then
    log "$data is not writable for user $(id -u):$(id -g)." \
        "Give the folder to that user, or set PUID and PGID to its owner."
    exit 1
fi
if ! ( : > /tmp/.tasmobackup ) 2>/dev/null; then
    log "/tmp is not writable. With a read only root add a tmpfs for /tmp."
    exit 1
fi

# Through another name, a full disk must not leave an empty config behind. Every
# start has its own, two containers can share a new folder.
[ -s "$data/config.inc.php" ] || {
    new=$(mktemp -u "$data/config.XXXXXX") &&
        cp /etc/tasmobackup/config.inc.php "$new" &&
        mv "$new" "$data/config.inc.php"
} || { rm -f "$new"; exit 1; }

case "${HTTP_PORT:=80}" in *[!0-9]*)
    # kubernetes sets HTTP_PORT=tcp://... for a service called "http"
    log "HTTP_PORT is not a number, using 80"
    HTTP_PORT=80 ;;
esac
export HTTP_PORT

# Everything below runs in the background with this shell waiting, because a
# signal only gets handled between two foreground commands.
stopping=
stop() {
    stopping=yes
    # The scheduler waits for a backup that is running, docker does not.
    [ -z "$cron" ] || pkill -TERM -P "$cron"
    kill -TERM $upgrade $cron $web 2>/dev/null
}
upgrade= cron= web=
trap stop TERM INT

# Goes on when this fails. The page then says what is wrong, and the first
# request after the database is back does the upgrade.
php "$app/upgrade.php" >/dev/null & upgrade=$!
wait $upgrade || [ -n "$stopping" ] ||
    log "the database is not ready, starting without it"
upgrade=
[ -z "$stopping" ] || exit 0

# Still there after a power cut or a kill, and the number in it can belong
# to another process by now. Apache would not start.
rm -f /tmp/httpd.pid
httpd -D FOREGROUND -f /etc/tasmobackup/httpd.conf & web=$!
supercronic -no-reap -quiet -passthrough-logs /etc/tasmobackup/crontab & cron=$!
# A signal that came between the two has only reached the first.
[ -z "$stopping" ] || stop

# When one of the two ends the container has to end as well, so that docker
# or kubernetes sees it and starts a new one. Not "wait -n", the one in
# busybox only returns for a child that ended with 0.
while [ -z "$stopping" ] && kill -0 $web 2>/dev/null && kill -0 $cron 2>/dev/null
do
    sleep 5 &
    wait $!
done
code=0
if [ -z "$stopping" ]; then
    log "the web server or the scheduler ended, stopping"
    code=1
    stop
fi
wait $web $cron
exit $code
