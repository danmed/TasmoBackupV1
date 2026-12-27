#!/bin/bash
#
# Tests of the container image, every case in containers of its own and side
# by side. Takes about 80 seconds.
#
#   tests/image/run.sh <image> [case...]
#
# Needs docker 28 or newer for the IPv6 only network. Everything it makes is
# called tbimg-* and removed again. KEEP=1 leaves it for a look, JOBS sets
# how many cases run at once.
#
# The upgrade cases start the published images of older releases, let them
# back up a device, and start the new image on their data.

cd "$(dirname "$0")/.." || exit 1
[ $# -gt 0 ] || { sed -n '3,13s/^# \{0,1\}//p' "$0"; exit 2; }
IMAGE=$1; shift
export IMAGE TESTS=$PWD JOBS=${JOBS:-12}
export RUN=tbimg-$$ DB=mariadb:11 BROKER=eclipse-mosquitto:2
export OLD=danmed/tasmobackupv1
export OUT; OUT=$(mktemp -d)
export LIMIT="--memory 256m --cpus 0.5"

# --- helpers ---------------------------------------------------------

ok()   { echo "ok   $CASE: $*" >> "$OUT/$CASE"; }
fail() { echo "FAIL $CASE: $*" >> "$OUT/$CASE"; }
check() { local what=$1; shift; if "$@" >/dev/null 2>&1; then ok "$what"; else fail "$what"; fi; }

# until <seconds> <command...>
until_ok() {
    local end=$((SECONDS + 3 * $1)); shift # GitHub can be slow
    while ! "$@" >/dev/null 2>&1; do
        [ $SECONDS -lt $end ] || return 1
        sleep 0.5
    done
}

# start <name> <docker run options and image...>
start() { local n=$1; shift; docker run -d --name "$RUN-$n" $LIMIT "$@" >/dev/null; }
app()   { local n=$1; shift; start "$n" -v "$OUT/crontab:/etc/tasmobackup/crontab:ro" "$@" "$IMAGE"; }
port()  { docker port "$RUN-$1" "${2:-80}" | head -1; }
healthy() { [ "$(docker inspect -f '{{.State.Health.Status}}' "$RUN-$1")" = healthy ]; }
running() { [ "$(docker inspect -f '{{.State.Running}}' "$RUN-$1")" = true ]; }
logs()  { docker logs "$RUN-$1" 2>&1; }
logged() { logs "$1" | grep -qE "$2"; }
page()  { curl -sf -m 20 "http://$(port "$1" "$2")/index.php" | grep -q TasmoBackup; }

# php <name> <code>, with the app loaded, as the user the app runs as
php() {
    local u; u=$(docker exec "$RUN-$1" stat -c %u /proc/1)
    docker exec -u "$u" -w /var/www/html "$RUN-$1" php -r \
        "require 'lib/functions.inc.php'; $2"
}
# A backup is in the database, its file is there and it is the device's dump.
has_backup() {
    php "$1" '$n = 0; foreach (dbDevices() as $d) foreach (dbBackupList($d["id"]) as $b)
        if (is_file($b["filename"]) && filesize($b["filename"]) > 0) $n++; exit($n > 0 ? 0 : 1);'
}
add_device() {
    php "$1" "exit(dbDeviceAdd('Test', '$2', '1', '', '') ? 0 : 1);"
}
# Every backup in the database can be fetched the way the page does it.
downloads() {
    local at=$1 name=$2 id bid size got
    php "$name" 'foreach (dbDevices() as $d) foreach (dbBackupList($d["id"]) as $b)
        echo $d["id"]," ",$b["id"]," ",(int)@filesize($b["filename"]),"\n";' > "$OUT/$CASE.list"
    [ -s "$OUT/$CASE.list" ] || return 1
    while read -r id bid size; do
        got=$(curl -s -m 20 -d "task=download&id=$id&backupid=$bid" "http://$at/index.php" | wc -c)
        [ "$size" -gt 0 ] && [ "$got" = "$size" ] || return 1
    done < "$OUT/$CASE.list"
}
finish() {
    # An unexpected line in the log is a finding even when all else worked.
    local n
    for n in "$@"; do
        logs "$n" | grep -E 'PHP (Warning|Notice|Deprecated|Fatal|Parse)' |
            sort -u | while read -r l; do fail "$n logged: $l"; done
    done
    if grep -q '^FAIL' "$OUT/$CASE"; then
        for n in "$@"; do echo "---- log of $n"; logs "$n" | tail -15; done >> "$OUT/$CASE"
    fi
    [ -n "$KEEP" ] || docker rm -fv $(docker ps -aq --filter "name=^$RUN-$CASE(-|\$)") >/dev/null 2>&1
}

# --- networks --------------------------------------------------------

# net <network> <address family of the device> <pod options> -- <app options>
#
# The device, mysql and the broker are reached by names that have an address
# in every family the network has. MQTT discovery finds the device, the
# scheduler backs it up, and all of it is stored in mysql.
net() {
    local net=$1 fam=$2; shift 2
    local pod=() dead= dead_ip dns= dev ip mysql=mysql broker=broker-$CASE
    while [ "$1" != -- ]; do
        case $1 in
            dead4|dead6) dead=${1#dead} ;;
            dns-*) dns=${1#dns-} ;;
            *) pod+=("$1") ;;
        esac; shift
    done; shift

    dev=$(address device "$net" "$fam")
    start "$CASE-broker" --cpus 0.1 --network "$RUN-$net" --network-alias "broker-$CASE" "$BROKER" \
        sh -c 'printf "listener 1883\nallow_anonymous true\n" > /tmp/m.conf; exec mosquitto -c /tmp/m.conf'
    until_ok 10 docker exec "$RUN-$CASE-broker" sh -c "
        mosquitto_pub -r -t stat/kitchen/STATUS5 -m '{\"StatusNET\":{\"IPAddress\":\"$dev\",\"Mac\":\"AA:BB:CC:DD:EE:FF\"}}'" ||
        fail "the broker did not start"

    if [ -n "$dns" ]; then
        # The only one who knows these names, and only their A records.
        mysql=mysql.example.org broker=broker.example.org
        start "$CASE-dns" --cpus 0.1 --network "$RUN-$net" -v "$TESTS/image/dns.php:/dns.php:ro" --user 0 --entrypoint php \
            "$IMAGE" /dns.php "$dns" "$mysql=$(address mysql "$net" 4)" "$broker=$(address "$CASE-broker" "$net" 4)"
        pod+=(--dns "$(address "$CASE-dns" "$net" 4)")
    fi

    # The network is set up before the app starts in it, like a pod.
    start "$CASE" --cpus 0.1 --network "$RUN-$net" "${pod[@]}" --entrypoint sleep "$IMAGE" 300
    if [ -n "$dead" ]; then
        # A next hop that is not there: packets leave and nothing comes
        # back, no error either. The ip command of busybox cannot do this.
        docker run --rm --name "$RUN-$CASE-route" --network "container:$RUN-$CASE" --cap-add NET_ADMIN \
            --user 0 --entrypoint sh "$IMAGE" -ec "
            apk add -q --no-cache iproute2-minimal
            net=\$(ip -$dead route show dev eth0 proto kernel | awk '!/^fe80/ {print \$1; exit}')
            gw=$([ "$dead" = 4 ] && echo 169.254.9.9 || echo fe80::9999)
            ip -$dead neigh replace \$gw lladdr 02:00:00:00:99:99 dev eth0 nud permanent
            ip -$dead route flush dev eth0 proto kernel to root \$net
            ip -$dead route flush default
            ip -$dead route add \$net via \$gw dev eth0 onlink
            ip -$dead route add default via \$gw dev eth0 onlink
            " > "$OUT/$CASE.route" 2>&1 || fail "route setup: $(cat "$OUT/$CASE.route")"
        dead_ip=$(address mysql "$net" "$dead")
        check "IPv$dead goes nowhere, without an error" docker exec "$RUN-$CASE" php -r "
            \$t = microtime(true); \$s = @stream_socket_client('tcp://'.(strpos('$dead_ip', ':') ? '[$dead_ip]' : '$dead_ip').':3306', \$no, \$e, 4);
            exit(\$s === false && microtime(true) - \$t > 3.9 ? 0 : 1);"
    fi
    app "$CASE-app" --network "container:$RUN-$CASE" -e DBTYPE=mysql -e MYSQL_SERVER="$mysql" \
        -e MYSQL_USERNAME=root -e MYSQL_PASSWORD="$PW" -e DBNAME="net_$CASE" "$@"

    check "healthy" until_ok 40 healthy "$CASE-app"
    check "settings are stored in mysql" php "$CASE-app" "
        foreach (array('mqtt_host' => '$broker', 'mqtt_port' => '1883', 'mqtt_user' => '',
            'mqtt_password' => '', 'mqtt_topic' => 'tasmotas', 'mqtt_public_ip' => 'Y',
            'autoadd_scan' => 'Y') as \$k => \$v) dbSettingsUpdate(\$k, \$v);"
    for f in 4 6; do
        ip=$(address "$CASE" "$net" $f)
        if [ -z "$ip" ] || [ "$dead" = $f ]; then continue; fi
        case " ${pod[*]} " in *disable_ipv6*) [ $f = 4 ] || continue ;; esac
        [ $f = 6 ] && [ -n "$NO6" ] && continue
        [ $f = 4 ] || ip="[$ip]"
        check "the web page over IPv$f" docker exec "$RUN-device" php -r "
            exit(strpos((string)file_get_contents('http://$ip/index.php'), 'TasmoBackup') ? 0 : 1);"
    done
    check "the scheduler finds the device over mqtt and backs it up" until_ok 60 has_backup "$CASE-app"

    if [ "$net" = dual ] || [ "$net" = ula ]; then
        check "a device given by name" php "$CASE-app" "
            dbSettingsUpdate('autoadd_scan', 'N'); \$d = dbDevices(); dbDeviceUpdate(\$d[0]['id'], null, 'device');
            exit(backupSingle(\$d[0]['id'], 'Test', 'device', 'admin', '', 0) ? 1 : 0);"
    fi
    finish "$CASE-app"
}
address() { # <container> <network> <4|6>
    docker inspect -f "{{with index .NetworkSettings.Networks \"$RUN-$2\"}}{{if eq \"$3\" \"4\"}}{{.IPAddress}}{{else}}{{.GlobalIPv6Address}}{{end}}{{end}}" "$RUN-$1" | grep -v invalid
}

net_ipv4()     { net v4 4 --; }
net_ipv6()     { net v6 6 --; }
net_both()     { net dual 4 --; }
net_dead6()    { net dual 4 dead6 --; }
net_dead4()    { net ula 6 dead4 --; }
net_sysctl()   { net v4 4 --sysctl net.ipv6.conf.all.disable_ipv6=1 --sysctl net.ipv6.conf.default.disable_ipv6=1 \
                     --sysctl net.ipv6.conf.lo.disable_ipv6=1 --; }
net_nokernel6() { NO6=1 net v4 4 -- --security-opt "seccomp=$OUT/no-inet6.json"; }
net_dns_servfail() { net v4 4 dns-servfail --; }
net_dns_silent()   { net v4 4 dns-silent --; }
net_hosts4()   { net dual 4 -- -v "$OUT/hosts4:/etc/hosts:ro"; }
net_hosts6()   { net dual 4 -- -v "$OUT/hosts6:/etc/hosts:ro"; }

# --- upgrades --------------------------------------------------------

# upgrade <tag> <sqlite|mysql|ha>
upgrade() {
    local tag=$1 kind=$2 old=$CASE-old new=$CASE-new vol=$RUN-$CASE at env=()
    case $kind in
        mysql) env=(-e DBTYPE=mysql -e MYSQL_SERVER="$(address mysql v4 4)" -e MYSQL_USERNAME=root
                    -e MYSQL_PASSWORD="$PW" -e DBNAME="up_$CASE" -v "$vol:/var/www/html/data") ;;
        ha)    env=(-v "$vol:/data")
               docker run --rm -v "$vol:/data" --entrypoint sh "$IMAGE" -c \
                   'printf "{\n  \"DBTYPE\": \"sqlite\",\n  \"DBNAME\": \"data/tasmobackupdb\"\n}\n" > /data/options.json; chmod 600 /data/options.json' ;;
        *)     env=(-e DBTYPE=sqlite -e DBNAME=data/tasmobackup -v "$vol:/var/www/html/data") ;;
    esac
    docker run -d --name "$RUN-$old" --memory 512m --cpus 0.6 --network "$RUN-v4" "${env[@]}" "$OLD:$tag" >/dev/null

    # 1.06 has no /usr/bin/php for its start script, and there upgrade.php
    # makes the tables and then dies on a column it has just made.
    until_ok 20 docker exec "$RUN-$old" test -e /var/www/html/data/backups
    docker exec -u 82 -w /var/www/html "$RUN-$old" sh -c '[ ! -e upgrade.php ] ||
        $(ls /usr/bin/php /usr/bin/php[78]* 2>/dev/null | head -1) upgrade.php' >/dev/null 2>&1
    until_ok 30 docker exec -w /var/www/html "$RUN-$old" sh -c \
        'wget -q -O - http://127.0.0.1/ | grep -q TasmoBackup || wget -q -O - http://127.0.0.1:8080/ | grep -q TasmoBackup' ||
        fail "$tag did not start"
    docker exec -u 82 -w /var/www/html "$RUN-$old" sh -c '$(ls /usr/bin/php /usr/bin/php[78]* 2>/dev/null | head -1) -r "$1"' sh '
        error_reporting(0); require "lib/functions.inc.php";
        addTasmotaDevice("device", "admin", ""); dbSettingsUpdate("amount", "33");
        $d = dbDevices(); backupSingle($d[0]["id"], $d[0]["name"], $d[0]["ip"], "admin", "");
        echo count($d), " ", count(dbBackupList($d[0]["id"])), "\n";' > "$OUT/$CASE.old" 2>&1
    [ "$(tail -1 "$OUT/$CASE.old")" = "1 1" ] || fail "$tag made no backup: $(tail -3 "$OUT/$CASE.old")"
    docker rm -f "$RUN-$old" >/dev/null

    app "$new" --network "$RUN-v4" -p 127.0.0.1::80 "${env[@]}"
    check "$tag $kind: healthy" until_ok 30 healthy "$new"
    at=$(port "$new")
    check "the device, the backup and the settings are there" php "$new" '
        $d = dbDevices(); exit(count($d) === 1 && $d[0]["name"] === "Kitchen Light" &&
        $d[0]["hostname"] !== null && count(dbBackupList($d[0]["id"])) === 1 &&
        $GLOBALS["settings"]["amount"] === "33" &&
        $GLOBALS["settings"]["schema_version"] == TB_SCHEMA_VERSION ? 0 : 1);'
    check "the old backup downloads" downloads "$at" "$new"
    # Before 2.00.00 the database had no number.
    local schema=0
    [ "$tag" != 2.00.00 ] || schema=6
    [ "$kind" = mysql ] || check "a copy of the old database was kept" docker exec "$RUN-$new" sh -c \
        "ls /var/www/html/data/ | grep -q -- '-schema$schema-.*sqlite3\$'"
    check "a new backup works" php "$new" '$d = dbDevices();
        exit(backupSingle($d[0]["id"], $d[0]["name"], $d[0]["ip"], "admin", "") ? 1 : 0);'
    docker restart -t 5 "$RUN-$new" >/dev/null
    check "healthy after a restart" until_ok 30 healthy "$new"
    check "the restart upgraded nothing again" [ "$(logs "$new" | grep -c 'schema upgraded')" = 1 ]
    finish "$new"
    [ -n "$KEEP" ] || docker volume rm "$vol" >/dev/null
}
up_103()       { upgrade 1.03.01 sqlite; }
up_104()       { upgrade 1.04.24 sqlite; }
up_106()       { upgrade 1.06 sqlite; }
up_107()       { upgrade 1.07 sqlite; }
up_108()       { upgrade 1.08 sqlite; }
up_103_mysql() { upgrade 1.03.01 mysql; }
up_106_mysql() { upgrade 1.06 mysql; }
up_108_mysql() { upgrade 1.08 mysql; }
up_106_ha()    { upgrade 1.06 ha; }
up_108_ha()    { upgrade 1.08 ha; }
up_200()       { upgrade 2.00.00 sqlite; }
up_200_mysql() { upgrade 2.00.00 mysql; }
up_200_ha()    { upgrade 2.00.00 ha; }

# --- start modes -----------------------------------------------------

# mode <port in the container> <docker run options...>
mode() {
    local p=$1; shift
    app "$CASE" --network "$RUN-v4" -p "127.0.0.1::$p" "$@"
    check "healthy" until_ok 60 healthy "$CASE"
    check "the web page" page "$CASE" "$p"
    check "nothing runs as root" sh -c "! docker top $RUN-$CASE -o uid | grep -qx ' *0'"
    check "a device is added" add_device "$CASE" device
    check "the scheduler backs it up" until_ok 30 has_backup "$CASE"
    check "the backup downloads" downloads "$(port "$CASE" "$p")" "$CASE"
}
start_defaults() { mode 80 -v "$RUN-$CASE:/var/www/html/data"; finish "$CASE"; }
start_highports() { mode 80 --sysctl net.ipv4.ip_unprivileged_port_start=1024; finish "$CASE"; }
start_nonroot()  { mode 80 --user 82:82 -v "$RUN-$CASE:/var/www/html/data"; finish "$CASE"; }
start_anyuid()   {
    # Docker sets the owner of a volume that is still empty.
    docker run --rm -v "$RUN-$CASE:/d" --entrypoint sh "$IMAGE" -c 'mkdir /d/backups; chown -R 1234:2345 /d'
    mode 80 --user 1234:2345 -v "$RUN-$CASE:/var/www/html/data"; finish "$CASE"
}
start_kubernetes() {
    mode 8080 --user 82:82 --read-only --tmpfs /tmp --cap-drop ALL --security-opt no-new-privileges \
        -e HTTP_PORT=8080 -v "$RUN-$CASE:/var/www/html/data"
    finish "$CASE"
}
start_readonly() { mode 80 --read-only --tmpfs /tmp -v "$RUN-$CASE:/var/www/html/data"; finish "$CASE"; }
start_puid() {
    # A folder that a container with uid 33 and one with uid 82 wrote to.
    docker run --rm -v "$RUN-$CASE:/d" --entrypoint sh "$IMAGE" -c \
        'mkdir -p /d/backups/old; touch /d/backups/old/a.dmp; chown -R 33:33 /d; chown 82:82 /d/backups'
    mode 80 -e PUID=99 -e PGID=100 -v "$RUN-$CASE:/var/www/html/data"
    check "every file belongs to 99:100" docker exec "$RUN-$CASE" sh -c \
        '[ -z "$(find /var/www/html/data/ ! -user 99 -o ! -group 100)" ]'
    finish "$CASE"
}
start_ha() {
    docker run --rm -v "$RUN-$CASE:/data" --entrypoint sh "$IMAGE" -c \
        'echo "{\"DBTYPE\":\"sqlite\",\"DBNAME\":\"data/tasmobackupdb\"}" > /data/options.json; chmod 600 /data/options.json'
    mode 80 --init -v "$RUN-$CASE:/data" -e TZ=Europe/Berlin
    check "the time zone" sh -c "docker exec $RUN-$CASE php -r 'echo date(\"T\");' | grep -q CE"
    # Home Assistant makes a new container on every start.
    docker rm -f "$RUN-$CASE" >/dev/null
    app "$CASE" --init --network "$RUN-v4" -p 127.0.0.1::80 -v "$RUN-$CASE:/data"
    check "healthy in a new container" until_ok 30 healthy "$CASE"
    check "the backup is still there" downloads "$(port "$CASE")" "$CASE"
    # Ingress asks the container by its address, from another one.
    check "ingress by address" docker exec "$RUN-device" php -r "
        exit(strpos((string)file_get_contents('http://$(address "$CASE" v4 4)/'), 'TasmoBackup') ? 0 : 1);"
    # Only that one gets in, and an option of the app is the way back.
    php "$CASE" "dbSettingsUpdate('access_ip', '$(address device v4 4)'); dbSettingsUpdate('access_ip_use', 'Y');"
    check "its address still gets in" docker exec "$RUN-device" php -r "
        exit(strpos((string)file_get_contents('http://$(address "$CASE" v4 4)/'), 'TasmoBackup</b>') ? 0 : 1);"
    check "everybody else does not" sh -c "curl -s http://$(port "$CASE")/ | grep -q '^The access rules'"
    check "docker still calls it healthy" docker exec "$RUN-$CASE" /etc/tasmobackup/healthcheck.sh
    docker rm -f "$RUN-$CASE" >/dev/null
    docker run --rm -v "$RUN-$CASE:/data" --entrypoint sh "$IMAGE" -c \
        'echo "{\"DBTYPE\":\"sqlite\",\"DBNAME\":\"data/tasmobackupdb\",\"ACCESS_OFF\":true}" > /data/options.json'
    app "$CASE" --init --network "$RUN-v4" -p 127.0.0.1::80 -v "$RUN-$CASE:/data"
    until_ok 30 healthy "$CASE"
    check "the option lets everybody in again" sh -c "curl -s http://$(port "$CASE")/ | grep -q 'TasmoBackup</b>'"
    finish "$CASE"
}
start_env() {
    # Characters that a shell, sed, php or a dsn could trip over.
    local pw='p$a"s'\''s\w|o&r;d #1' s=$CASE-db
    start "$s" --network "$RUN-v4" --network-alias "$s" -e MARIADB_ROOT_PASSWORD="$pw" "$DB" --innodb-buffer-pool-size=16M
    mode 80 -e DBTYPE=MySQL -e MYSQL_SERVER="$s;port=3306" -e MYSQL_USERNAME=root -e MYSQL_PASSWORD="$pw" -e DBNAME=mysql
    check "mysql keeps the access rules" sh -c "curl -s -d 'access_ip_use=Y&access_ip=0.0.0.0/0' http://$(port "$CASE")/settings.php |
        grep -q 'Settings saved' && curl -s http://$(port "$CASE")/settings.php | grep -q 'name=\"access_ip\"[^>]*0.0.0.0/0'"
    check "a topic is told apart by its case" php "$CASE" '
        dbDeviceAdd("a", "192.0.2.8", "1", "", ""); $id = dbDevices()[0]["id"];
        dbDeviceTopic($id, "Lamp"); dbDeviceTopic($id, "lamp"); exit(dbDeviceId($id)["topic"] === "lamp" ? 0 : 1);'
    finish "$CASE"
}
start_late_mysql() {
    local s=$CASE-db
    app "$CASE" --network "$RUN-v4" -p 127.0.0.1::80 -e DBTYPE=mysql -e MYSQL_SERVER="$s" -e MYSQL_USERNAME=root \
        -e MYSQL_PASSWORD="$PW" -e DBNAME=late
    sleep 20
    start "$s" --network "$RUN-v4" --network-alias "$s" -e MARIADB_ROOT_PASSWORD="$PW" -e MARIADB_DATABASE=late \
        "$DB" --innodb-buffer-pool-size=16M
    # On a busy machine mysql alone can take minutes. While it sets itself up it
    # listens on no port.
    until_ok 100 docker exec "$RUN-$s" mariadb-admin -h 127.0.0.1 -uroot "-p$PW" ping || fail "mysql did not start"
    check "healthy once mysql is there" until_ok 40 healthy "$CASE"
    check "the log says what it waits for" logged "$CASE" 'waiting up to 60 seconds for mysql'
    check "the web page" page "$CASE"
    finish "$CASE"
}
start_lost_mysql() {
    # Mysql that is not there at all within the wait, and goes away later.
    local s=$CASE-db
    start "$CASE" --network "$RUN-v4" -p 127.0.0.1::80 -e DBTYPE=mysql -e MYSQL_SERVER="$s" -e MYSQL_USERNAME=root \
        -e MYSQL_PASSWORD="$PW" -e DBNAME=lost --entrypoint sh "$IMAGE" -c \
        'sed "s/db_wait = 60/db_wait = 3/" /var/www/html/upgrade.php > /tmp/u && cat /tmp/u > /var/www/html/upgrade.php
         exec /etc/tasmobackup/start.sh'
    check "it starts without the database" until_ok 30 logged "$CASE" 'starting without it'
    check "the page says 503" until_ok 10 sh -c \
        "curl -s -o /dev/null -w '%{http_code}' http://$(port "$CASE")/ | grep -q 503"
    check "not healthy" sh -c "! docker exec $RUN-$CASE /etc/tasmobackup/healthcheck.sh"
    start "$s" --network "$RUN-v4" --network-alias "$s" -e MARIADB_ROOT_PASSWORD="$PW" -e MARIADB_DATABASE=lost \
        "$DB" --innodb-buffer-pool-size=16M
    check "the page works once mysql is there" until_ok 40 page "$CASE"
    check "healthy" docker exec "$RUN-$CASE" /etc/tasmobackup/healthcheck.sh
    finish "$CASE"
}
start_two() {
    local n
    for n in a b; do
        app "$CASE-$n" --network "$RUN-v4" -e DBTYPE=mysql -e MYSQL_SERVER=mysql -e MYSQL_USERNAME=root \
            -e MYSQL_PASSWORD="$PW" -e DBNAME="two" -v "$RUN-$CASE:/var/www/html/data" &
    done; wait
    for n in a b; do check "container $n is healthy" until_ok 30 healthy "$CASE-$n"; done
    check "one of them did the upgrade" [ "$(logs "$CASE-a" | grep -c 'schema upgraded')$(logs "$CASE-b" | grep -c 'schema upgraded')" != 11 ]
    check "a device is added" add_device "$CASE-a" device
    check "it is backed up" until_ok 30 has_backup "$CASE-b"
    sleep 12
    check "once, not by both" php "$CASE-a" '$d = dbDevices(); exit(count(dbBackupList($d[0]["id"])) === 1 ? 0 : 1);'
    finish "$CASE-a" "$CASE-b"
}
start_mysql9() {
    # MySQL 9 has no other login than caching_sha2_password (#97). As the
    # Home Assistant app, where the password comes out of a json file. The
    # start script of the mysql image fails on quotes and a \ by itself.
    local s=$CASE-db pw='p$as|o&r;d #1' at
    start "$s" --network "$RUN-v4" --network-alias "$s" --cpus 2 --memory 700m -e MYSQL_ROOT_PASSWORD="$pw" \
        -e MYSQL_DATABASE=nine mysql:9 --performance-schema=OFF --innodb-buffer-pool-size=32M \
        --sql-mode=ANSI_QUOTES,STRICT_ALL_TABLES
    docker run --rm -v "$RUN-$CASE:/data" -e S="$s" -e PW="$pw" --entrypoint php "$IMAGE" -r \
        'file_put_contents("/data/options.json", json_encode(array("DBTYPE" => "mysql", "DBNAME" => "nine",
            "MYSQL_SERVER" => getenv("S"), "MYSQL_USERNAME" => "root", "MYSQL_PASSWORD" => getenv("PW")), JSON_PRETTY_PRINT));'
    app "$CASE" --init --network "$RUN-v4" -p 127.0.0.1::80 -v "$RUN-$CASE:/data"
    check "healthy" until_ok 60 healthy "$CASE"
    check "it logs in the way only mysql 8 and 9 do" php "$CASE" '
        $q = $db_handle->prepare("select plugin from mysql.user where user = ? and host = ?");
        $q->execute(array("root", "%"));
        exit($q->fetchColumn() === "caching_sha2_password" ? 0 : 1);'
    at=$(port "$CASE")
    # Saving the settings ended in an error once the database was mysql (#100).
    check "the settings are saved" sh -c "curl -sf -m 20 -d mqtt_host=broker.example.org http://$at/settings.php | grep -q 'Settings saved' &&
        curl -sf -m 20 http://$at/settings.php | grep -q 'value=\"broker.example.org\"'"
    check "a device is added" add_device "$CASE" device
    check "the scheduler backs it up" until_ok 30 has_backup "$CASE"
    check "the backup downloads" downloads "$at" "$CASE"
    check "ANSI quotes and names that are too long" php "$CASE" '
        $id = dbDevices()[0]["id"];
        dbDeviceAdd(str_repeat("\u{e9}", 200), "192.0.2.9", str_repeat("1", 200), "", "", 0, str_repeat("h", 200));
        exit(dbBackupTrim($id, 30, 0) && count(dbBackupList($id)) === 1 ? 0 : 1);'
    finish "$CASE"
}
stops() { # <name>: ends before docker kills it, that is the exit code 137
    local t; t=$(date +%s%N)
    docker stop -t 20 "$RUN-$1" >/dev/null
    t=$(( ($(date +%s%N) - t) / 1000000 ))
    if [ "$(docker inspect -f '{{.State.ExitCode}}' "$RUN-$1")" = 0 ]; then
        ok "SIGTERM $2 (${t} ms)"
    else
        fail "SIGTERM $2: ${t} ms, exit $(docker inspect -f '{{.State.ExitCode}}' "$RUN-$1")"
    fi
}
start_sigterm() {
    app "$CASE-idle" --network "$RUN-v4" -p 127.0.0.1::80
    app "$CASE-wait" --network "$RUN-v4" -e DBTYPE=mysql -e MYSQL_SERVER=192.0.2.1
    app "$CASE-busy" --network "$RUN-v4" -p 127.0.0.1::80
    until_ok 20 healthy "$CASE-idle"; until_ok 20 healthy "$CASE-busy"
    # Takes a request and never answers.
    docker exec -d "$RUN-$CASE-busy" php -r '$s = stream_socket_server("tcp://127.0.0.1:9999"); sleep(120);'
    php "$CASE-busy" 'for ($i = 1; $i < 9; $i++) dbDeviceAdd("d$i", "127.0.0.1:9999", "1", "", "");'
    until_ok 15 docker exec "$RUN-$CASE-busy" pgrep -f -- --scheduled || fail "no scheduled run to interrupt"
    curl -s -m 9 -d task=singlebackup -d id=1 "http://$(port "$CASE-busy")/index.php" >/dev/null &
    sleep 1
    stops "$CASE-idle" "when idle"
    stops "$CASE-wait" "while it waits for mysql"
    stops "$CASE-busy" "during a scheduled and a manual backup"
    finish "$CASE-idle" "$CASE-wait" "$CASE-busy"
}
start_crash() {
    # Whichever of the two ends, the container has to end.
    local p
    for p in httpd supercronic; do
        app "$CASE-$p" --network "$RUN-v4"
        until_ok 20 healthy "$CASE-$p"
        docker exec "$RUN-$CASE-$p" sh -c "kill -9 \$(pgrep -o $p)"
        check "the container ends when $p does" until_ok 5 sh -c \
            "[ \$(docker inspect -f '{{.State.Running}}' $RUN-$CASE-$p) = false ]"
        # The pid file of the killed one is still there. Its number belongs
        # to a process that is running by the time apache looks.
        check "it starts again" docker start "$RUN-$CASE-$p"
        check "healthy after that" until_ok 20 healthy "$CASE-$p"
    done
    finish "$CASE-httpd" "$CASE-supercronic"
}
start_oddvalues() {
    # Neither of the two is a port or a user, and the config is what a full
    # disk leaves behind.
    docker run --rm -v "$RUN-$CASE:/d" --entrypoint sh "$IMAGE" -c ': > /d/config.inc.php; chown -R 82:82 /d'
    mode 80 -e PUID=00 -e HTTP_PORT=tcp://192.0.2.1:80 -v "$RUN-$CASE:/var/www/html/data"
    check "the empty config was replaced" docker exec "$RUN-$CASE" test -s data/config.inc.php
    check "the log says what it did not use" logged "$CASE" 'PUID 0 is root'
    finish "$CASE"
}
start_badfolder() {
    start "$CASE" --user 1234:1234 -v "$RUN-$CASE:/var/www/html/data" "$IMAGE"
    check "ends" until_ok 10 sh -c "[ \$(docker inspect -f '{{.State.ExitCode}}' $RUN-$CASE) = 1 ]"
    check "the log names the folder and the user" logged "$CASE" 'data is not writable for user 1234:1234'
    finish "$CASE"
}

# --- finding devices -------------------------------------------------

# scan <name> <form fields>: the scan page, as "title|address name|..."
scan() {
    curl -s -m 100 -d "$2" "http://$(port "$1")/scan.php" | tr -d '\n' | sed 's/<tr data-group/\n&/g' | sed -n \
        -e 's/.*<div class="head done"><h1>\([^<]*\)<.*/\1/p' \
        -e 's/^<tr data-group.* value="\([^"]*\)".*<b class="one">\([^<]*\)<.*/\1 \2/p' | paste -sd'|'
}
page_scan() {
    local dev one t got
    app "$CASE" --network "$RUN-dual" -p 127.0.0.1::80
    until_ok 30 healthy "$CASE" || fail "healthy"
    for one in device "$(address device dual 6)"; do
        got=$(scan "$CASE" "task=scan&range=$one")
        [ "$got" = "1 new device found|$one Kitchen Light" ] && ok "a device is found by $one (#106)" || fail "$one: $got"
    done
    dev=$(address device dual 4)
    got=$(scan "$CASE" "task=scan&range=$dev")
    [ "$got" = "1 new device found|$dev Kitchen Light" ] && ok "one address finds one device (#65, #98, #106)" ||
        fail "one address: $got"
    # Each address with nothing behind it takes about three seconds, one
    # after the other that is three minutes (#16). The device is the last
    # one, so that a scan that stops early is not just a fast one.
    start "$CASE-last" --network "$RUN-dual" --ip "${dev%.*}.249" -e TB_STUB_CONF=/device.json \
        -v "$TESTS/stub_server.php:/stub_server.php:ro" -v "$OUT/device.json:/device.json:ro" \
        --user 0 --entrypoint php "$IMAGE" -S 0.0.0.0:80 /stub_server.php
    t=$SECONDS
    got=$(scan "$CASE" "task=scan&range=${dev%.*}.190-249")
    t=$((SECONDS - t))
    [ "$got" = "1 new device found|${dev%.*}.249 Kitchen Light" ] && [ $t -lt 60 ] &&
        ok "a device behind 59 empty addresses, in $t s" || fail "59 empty addresses: $got after $t s"
    # Those minutes looked like a page that hangs (#96). Curl gives up here,
    # what it has got by then is on the screen of the user.
    check "the page says that it is searching while it does (#96)" sh -c \
        "curl -sN --compressed -m 2 -d 'task=scan&range=${dev%.*}.190-249' http://$(port "$CASE")/scan.php | grep -q 'Searching'"
    check "the device is added" sh -c \
        "curl -s -m 30 -d 'task=discoverall&ip[]=$dev' http://$(port "$CASE")/index.php | grep -q 'Added Successfully'"
    got=$(scan "$CASE" "task=scan&range=$dev")
    [ "$got" = "No new devices found|$dev Kitchen Light" ] && ok "a second scan works too (#98)" || fail "second scan: $got"
    finish "$CASE"
}
page_mqtt_backup() {
    # A Tasmota that only answers on a real broker, found, added, backed up and
    # restored there, with HTTP off. Its address answers nobody.
    local b=$CASE-broker d=$CASE-lamp at got lamp=$OUT/lamp want=$OUT/lamp.want
    mkdir -p "$lamp"; chmod 777 "$lamp"
    echo '{"password":"s3cret","ip":"192.0.2.77","name":"Desk","topic":"desk","format":"%topic%/%prefix%"}' > "$lamp/conf.json"
    awk 'BEGIN { for (i = 0; i < 700; i++) printf "config" }' > "$want"
    start "$b" --cpus 0.3 --network "$RUN-v4" "$BROKER" sh -c '
        mosquitto_passwd -b -c /tmp/pw tb s3cret 2>/dev/null; chown mosquitto /tmp/pw
        printf "listener 1883\nallow_anonymous true\npassword_file /tmp/pw\n" > /tmp/m.conf
        exec mosquitto -c /tmp/m.conf'
    start "$d" --network "$RUN-v4" -v "$TESTS/stub_mqtt.php:/x/tests/stub_mqtt.php:ro" -v "$TESTS/../lib:/x/lib:ro" \
        -v "$lamp:/lamp" --user 0 --entrypoint php "$IMAGE" /x/tests/stub_mqtt.php /lamp "$RUN-$b" 1883
    app "$CASE" --network "$RUN-v4" -p 127.0.0.1::80
    until_ok 30 healthy "$CASE" || fail "healthy"
    at=http://$(port "$CASE")
    curl -s -m 20 -o /dev/null -d mqtt_enabled=Y -d "mqtt_host=$RUN-$b" -d mqtt_port=1883 -d mqtt_user=tb -d mqtt_password=s3cret \
        -d mqtt_topic=tasmotas -d mqtt_public_ip=Y -d method_http=N -d method_mqtt=Y "$at/settings.php"
    until_ok 20 sh -c "docker exec $RUN-$b mosquitto_pub -t desk/cmnd/STATUS -m 5 && sleep 0.5 && test -s $lamp/asked.txt" ||
        fail "the broker or the device did not start"
    got=$(scan "$CASE" "task=mqtt&mqtt_topic=tasmotas")
    [ "$got" = "1 new device found|192.0.2.77 Desk" ] && ok "the device is found" || fail "found: $got"
    curl -s -m 40 -d 'task=discoverall&ip[]=192.0.2.77' --data-urlencode 'types={"192.0.2.77":[null,true,"desk"]}' \
        "$at/index.php" > "$OUT/lamp.html"
    check "and added over mqtt" grep -q 'Added Successfully' "$OUT/lamp.html"
    curl -s -m 60 -d task=singlebackup -d id=1 "$at/index.php" > "$OUT/lamp.html"
    check "backed up over it" grep -q 'Desk: backed up' "$OUT/lamp.html"
    curl -s -m 20 -d task=download -d backupid=1 "$at/index.php" > "$OUT/lamp.dmp"
    check "with all of its settings" cmp "$OUT/lamp.dmp" "$want"
    curl -s -m 60 -d task=restorebackup -d id=1 -d backupid=1 "$at/listbackups.php" > "$OUT/lamp.html"
    check "and restored over it" grep -q 'Restore sent' "$OUT/lamp.html"
    check "with the same settings" cmp "$lamp/restored.dmp" "$want"
    # A device drops a transfer when the next one starts.
    for got in 1 2; do
        curl -s -m 60 -d task=singlebackup -d id=1 "$at/index.php" > "$OUT/lamp.$got" &
        sleep 0.7
    done
    wait
    check "two backups at once wait for each other" [ "$(grep -l 'Desk: backed up' "$OUT/lamp.1" "$OUT/lamp.2" | wc -l)" = 2 ]
    finish "$CASE"
}
page_mqtt_topics() {
    # A device with a topic layout of its own, behind a broker with a login,
    # and somebody else who is scanning (#15, #56, #59). It answers what is
    # sent to its group, the way the firmware does, and nothing else.
    local b=$CASE-broker dev got
    dev=$(address device v4 4)
    start "$b" --cpus 0.3 --network "$RUN-v4" --network-alias "$b" "$BROKER" sh -c '
        mosquitto_passwd -b -c /tmp/pw tb "s3cret #1" 2>/dev/null; chown mosquitto /tmp/pw
        printf "listener 1883\nallow_anonymous false\npassword_file /tmp/pw\n" > /tmp/m.conf
        exec mosquitto -c /tmp/m.conf'
    until_ok 10 docker exec "$RUN-$b" mosquitto_pub -u tb -P 's3cret #1' -t x -m x || fail "the broker did not start"
    docker exec -d "$RUN-$b" sh -c "
        mosquitto_sub -u tb -P 's3cret #1' -v -t 'iot/tasmotas/x/cmnd/#' -t 'iot/lamp/x/cmnd/#' | while read -r t p; do
            echo \"\$t \$p\" >> /tmp/asked
            [ \"\${t##*/}\" = STATUS ] || continue
            mosquitto_pub -u tb -P 's3cret #1' -t iot/lamp/x/stat/STATUS \
                -m '{\"Status\":{\"DeviceName\":\"Desk\",\"Topic\":\"lamp\"}}'
            mosquitto_pub -u tb -P 's3cret #1' -t iot/lamp/x/stat/STATUS5 \
                -m '{\"StatusNET\":{\"IPAddress\":\"$dev\",\"Mac\":\"02:00:00:00:00:01\"}}'
        done"
    app "$CASE" --network "$RUN-v4" -p 127.0.0.1::80
    until_ok 30 healthy "$CASE" || fail "healthy"
    curl -s -m 20 -o /dev/null -d mqtt_enabled=Y -d "mqtt_host=$RUN-$b" -d mqtt_port=1883 -d mqtt_user=tb \
        --data-urlencode 'mqtt_password=s3cret #1' -d mqtt_topic=tasmotas \
        --data-urlencode 'mqtt_topic_format=iot/%topic%/x/%prefix%/' "http://$(port "$CASE")/settings.php"
    scan "$CASE" "task=mqtt&mqtt_topic=tasmotas" > "$OUT/$CASE.one" &
    got=$(scan "$CASE" "task=mqtt&mqtt_topic=tasmotas"); wait
    [ "$got" = "1 new device found|$dev Desk" ] && ok "the device is found" || fail "found: $got"
    [ "$(cat "$OUT/$CASE.one")" = "$got" ] && ok "by both of two scans at once" || fail "the other scan: $(cat "$OUT/$CASE.one")"
    got=$(docker exec "$RUN-$b" sort /tmp/asked | uniq -c | awk '{print $1, $2, $3}' | paste -sd,)
    [ "$got" = "2 iot/tasmotas/x/cmnd/STATUS 0,2 iot/tasmotas/x/cmnd/STATUS 5" ] &&
        ok "each scan asks once for each status" || fail "asked: $got"
    finish "$CASE"
}

# --- what is in the log ----------------------------------------------

log_quiet() {
    # The start printed errors that were none (#21), php could not load a
    # module (#110), and cron wrote a line every hour (#71).
    local n got
    docker run --rm -v "$RUN-$CASE-ha:/data" --entrypoint sh "$IMAGE" -c \
        'echo "{\"DBTYPE\":\"sqlite\",\"DBNAME\":\"data/tasmobackupdb\"}" > /data/options.json'
    app "$CASE-ha" --init --network "$RUN-v4" -v "$RUN-$CASE-ha:/data"
    app "$CASE-plain" --network "$RUN-v4"
    app "$CASE-nonroot" --network "$RUN-v4" --user 82:82 --read-only --tmpfs /tmp -v "$RUN-$CASE-n:/var/www/html/data"
    for n in ha plain nonroot; do until_ok 30 healthy "$CASE-$n" || fail "$n: healthy"; done
    sleep 12 # the schedule in here runs every five seconds
    for n in ha plain nonroot; do
        got=$(logs "$CASE-$n" | grep -vE 'TasmoBackup \[db\] schema upgraded from version 0 to |AH00163: Apache.* configured|AH00094: Command line')
        [ -z "$got" ] && ok "$n: the database was made, apache runs, and nothing else is logged" ||
            fail "$n logged: $(echo "$got" | head -3)"
        check "$n: the schedule did run" docker exec "$RUN-$CASE-$n" pgrep supercronic
    done
    finish "$CASE-ha" "$CASE-plain" "$CASE-nonroot"
}

# --- what must not be served -----------------------------------------

data_hidden() {
    local at u code bad=0
    app "$CASE" --network "$RUN-v4" -p 127.0.0.1::80
    until_ok 30 healthy "$CASE" || fail "healthy"
    docker exec -u 82 "$RUN-$CASE" sh -c 'cd data; mkdir -p backups/Kitchen; echo secret > backups/Kitchen/a.dmp
        echo "<?php echo 1;" > x.php; echo "{}" > options.json; echo secret > a.png; ln -s /etc/passwd p.css'
    at=http://$(port "$CASE")
    for u in data data/ data/config.inc.php data/tasmobackup.sqlite3 data/options.json data/x.php data/a.png data/p.css \
        data/backups/ data/backups/Kitchen/ data/backups/Kitchen/a.dmp Data/config.inc.php DATA/tasmobackup.sqlite3 \
        /data/config.inc.php //data//tasmobackup.sqlite3 ./data/config.inc.php x/../data/config.inc.php \
        resources/../data/a.png images/../data/tasmobackup.sqlite3 resources/..%2fdata/a.png resources/%2e%2e/data/a.png \
        resources/.%2e/data/options.json %64ata/config.inc.php d%61ta/tasmobackup.sqlite3 data%2fconfig.inc.php \
        data%2Foptions.json data%5coptions.json 'data\options.json' data/tasmobackup.sqlite3/ data/tasmobackup.sqlite3/x.css \
        data/tasmobackup.sqlite3%00.css data/tasmobackup.sqlite3%0a data/config.inc.php/index.php data/./x.php \
        index.php/../data/options.json 'data/;/options.json' data/options.json%20 data/options.json. \
        lib/db.inc.php lib/ HA_addon/config.yaml locale/tasmobackup.pot tasmobackup.sqlite3 .htaccess LICENSE; do
        code=$(curl -s -m 10 --path-as-is -o /dev/null -w '%{http_code}' "$at/$u")
        case $code in 400|403|404) ;; *) bad=1; fail "/$u answers $code" ;; esac
    done
    [ $bad = 1 ] || ok "no spelling of a path below /data/ is served"
    for u in "" index.php settings.php resources/app.css resources/app.js resources/theme.js favicon.ico \
        images/icons.svg favicon/192.png; do
        [ -z "$u" ] || [ -e "../$u" ] || continue
        code=$(curl -s -m 10 -o /dev/null -w '%{http_code}' "$at/$u")
        [ "$code" = 200 ] || fail "/$u answers $code, it should be served"
    done
    check "a request for an absolute url of another host" sh -c \
        "printf 'GET http://x.example/data/config.inc.php HTTP/1.1\r\nHost: x.example\r\nConnection: close\r\n\r\n' |
         nc -w 5 $(port "$CASE" | tr ':' ' ') | head -1 | grep -qE ' (403|404) '"
    finish "$CASE"
}

data_htaccess() {
    # On an apache of one's own the .htaccess has to do what the config of
    # the container does here.
    local at u code
    chmod a+r "$OUT/raw.conf"
    start "$CASE" --network "$RUN-v4" -p 127.0.0.1::8080 -v "$TESTS/../.htaccess:/htaccess:ro" -v "$OUT/raw.conf:/raw.conf:ro" \
        --user 0 --entrypoint sh "$IMAGE" -c 'cd /var/www/html && cp /htaccess .htaccess && mkdir -p tests/ui data/backups/Kitchen &&
            for f in data/config.inc.php data/tasmobackup.sqlite3 data/tasmobackup-schema0-20260101-000000.sqlite3 data/options.json \
                data/mysql-address.json data/backups/Kitchen/a.dmp tests/run.php tests/ui/seed.php; do echo secret > $f; done
            exec httpd -D FOREGROUND -f /raw.conf'
    at=http://$(port "$CASE" 8080)
    check "apache takes the file" until_ok 20 sh -c "curl -s -o /dev/null -w '%{http_code}' $at/resources/app.css | grep -q 200"
    for u in data/config.inc.php data/tasmobackup.sqlite3 data/tasmobackup-schema0-20260101-000000.sqlite3 data/options.json \
        data/mysql-address.json data/backups/Kitchen/a.dmp data/backups/ data/ DATA/config.inc.php data//tasmobackup.sqlite3 \
        %64ata/tasmobackup.sqlite3 tests/run.php tests/ui/seed.php; do
        code=$(curl -s -m 10 --path-as-is -o /dev/null -w '%{http_code}' "$at/$u")
        case $code in 403|404) ;; *) fail "/$u answers $code" ;; esac
    done
    grep -q '^FAIL' "$OUT/$CASE" || ok "nothing below /data/ or /tests/ is served"
    finish "$CASE"
}

data_encoding() {
    local at u got want
    app "$CASE" --network "$RUN-v4" -p 127.0.0.1::80
    until_ok 30 healthy "$CASE" || fail "healthy"
    at=http://$(port "$CASE")
    for u in index.php settings.php health.php $(cd .. && ls resources/*.css resources/*.js images/*.svg favicon/32.png 2>/dev/null); do
        for want in "br, gzip" "br" "br;q=1.0, *;q=0.1"; do
            got=$(curl -s -m 10 -D - -o /dev/null -H "Accept-Encoding: $want" "$at/$u" |
                tr -d '\r' | awk 'tolower($1) == "content-encoding:" {print $2}')
            case $got in ''|gzip) ;; *) fail "/$u came as $got for \"$want\"" ;; esac
            [ "$want $u" != "br, gzip index.php" ] || [ "$got" = gzip ] || fail "/$u is not compressed at all"
        done
    done
    grep -q '^FAIL' "$OUT/$CASE" || ok "nothing is ever sent as br, and pages go out as gzip"
    # 1.03.06, every page used to fetch all of it again
    for u in resources/app.css resources/app.js images/icons.svg favicon.ico; do
        curl -s -m 10 -D - -o /dev/null "$at/$u" | grep -qi '^cache-control: max-age=[1-9]' || fail "/$u may not be cached"
    done
    finish "$CASE"
}

# --- what is in the image --------------------------------------------

image_content() {
    local found
    found=$(docker run --rm $LIMIT --network none --entrypoint sh "$IMAGE" -c \
        'find / -xdev \( -name "*.sqlite*" -o -name "config.inc.php" -o -name options.json -o -name "*.dmp" \) \
            ! -path /etc/tasmobackup/config.inc.php; find /var/www/html/data -mindepth 1')
    if [ -z "$found" ]; then ok "no database, config or backup in it"; else fail "it contains $found"; fi
    check "only what serves the app is in the web root" docker run --rm $LIMIT --network none --entrypoint sh "$IMAGE" -c \
        '! ls -A /var/www/html | grep -E "^(\.|tests|hooks|examples|docs|container|docker|Dockerfile|Makefile|.*~$)"'
    # Libcurl brings its library along, that one is fine.
    check "no brotli in php or the web server" docker run --rm $LIMIT --network none --entrypoint sh "$IMAGE" -c \
        '! php -m | grep -qi brotli && ! find / -xdev \( -name "*.br" -o -iname "*mod_brotli*" -o -name "brotli.so" \) | grep . &&
         ! grep -rqi brotli /etc/tasmobackup'
    check "every catalogue is compiled" docker run --rm $LIMIT --network none --entrypoint sh "$IMAGE" -c \
        'cd /var/www/html/locale; for p in */LC_MESSAGES/*.po; do [ -s "${p%.po}.mo" ] || exit 1; done'
}

# Opcache asks for huge pages by default. A pod without a share of the ones
# its node has reserved dies when it uses them (#90).
image_hugepages() {
    local n
    : > "$OUT/shipped.ini"
    printf 'opcache.preferred_memory_model = mmap\nopcache.memory_consumption = 128\n' > "$OUT/control.ini"
    for n in shipped control; do
        chmod a+r "$OUT/$n.ini"
        start "$CASE-$n" --network "$RUN-v4" --cap-add SYS_PTRACE -v "$OUT/$n.ini:/zzz.ini:ro" --entrypoint sh "$IMAGE" -c '
            apk add -q --no-cache strace && ln -s /zzz.ini "$(php -r "echo PHP_CONFIG_FILE_SCAN_DIR;")/zzz.ini" &&
            exec strace -f -qq -e trace=mmap,shmget -o /tmp/trace /etc/tasmobackup/start.sh' &
    done; wait
    for n in shipped control; do
        until_ok 40 docker exec "$RUN-$CASE-$n" /etc/tasmobackup/healthcheck.sh || fail "$n: did not start under strace"
        docker exec "$RUN-$CASE-$n" cat /tmp/trace > "$OUT/$CASE.$n"
    done
    check "the real start puts opcache in a shm segment" grep -q 'shmget(' "$OUT/$CASE.shipped"
    check "and never asks for huge pages" sh -c "! grep -q HUGETLB '$OUT/$CASE.shipped'"
    check "this test sees the call that php makes by default" grep -q MAP_HUGETLB "$OUT/$CASE.control"
    finish "$CASE-shipped" "$CASE-control"
}

# --- run -------------------------------------------------------------

run_case() {
    CASE=$1; : > "$OUT/$CASE"; local t=$SECONDS
    $CASE 2>> "$OUT/$CASE.err"
    grep -qE '^(ok|FAIL)' "$OUT/$CASE" || fail "ended before its first check"
    grep -q '^FAIL' "$OUT/$CASE" && r=FAIL || r=ok
    printf '%-4s %-18s %2ds  %s checks\n' $r "$CASE" $((SECONDS - t)) "$(grep -cE '^(ok|FAIL)' "$OUT/$CASE")"
}

cleanup() {
    [ -z "$KEEP" ] || { echo "kept as $RUN-*, results in $OUT"; return; }
    docker rm -fv $(docker ps -aq --filter "name=^$RUN-") >/dev/null 2>&1
    docker volume rm $(docker volume ls -q --filter "name=^$RUN-") >/dev/null 2>&1
    docker network rm $(docker network ls -q --filter "name=^$RUN-") >/dev/null 2>&1
    rm -rf "$OUT"
}
trap cleanup EXIT

# The ones that wait for something first, so that they do not end last.
all=$(declare -F | awk '$3 ~ /^(net|up|start|page|log|data|image)_/ {print ($3 !~ /mysql9?$|dead|env|two/ || $3 ~ /^up/), $3}' | sort | cut -d' ' -f2)
if [ $# -gt 0 ]; then all=$(echo "$all" | grep -E "$(echo "$*" | tr ' ' '|')"); fi
[ -n "$all" ] || { echo "no such case"; exit 2; }

# The real crontab at a pace a test can wait for.
docker run --rm --entrypoint cat "$IMAGE" /etc/tasmobackup/crontab |
    sed 's/^8 \* \* \* \*/*\/5 * * * * * */' > "$OUT/crontab"
grep -q '^\*/5 ' "$OUT/crontab" || { echo "the crontab is not the hourly one"; exit 1; }
echo '127.0.0.1 localhost' > "$OUT/hosts4"
echo '::1 localhost' > "$OUT/hosts6"
# socket(AF_INET6) fails the way it does on a kernel booted without IPv6.
echo '{"defaultAction":"SCMP_ACT_ALLOW","syscalls":[{"names":["socket"],"action":"SCMP_ACT_ERRNO","errnoRet":97,
    "args":[{"index":0,"value":10,"op":"SCMP_CMP_EQ"}]}]}' > "$OUT/no-inet6.json"
cat > "$OUT/raw.conf" <<'EOF'
Listen 8080
ServerName raw
PidFile /tmp/raw.pid
ErrorLog /dev/stderr
User www-data
Group www-data
LoadModule unixd_module /usr/lib/apache2/mod_unixd.so
LoadModule mpm_prefork_module /usr/lib/apache2/mod_mpm_prefork.so
LoadModule authz_core_module /usr/lib/apache2/mod_authz_core.so
LoadModule alias_module /usr/lib/apache2/mod_alias.so
LoadModule dir_module /usr/lib/apache2/mod_dir.so
LoadModule autoindex_module /usr/lib/apache2/mod_autoindex.so
DocumentRoot /var/www/html
<Directory /var/www/html>
    AllowOverride All
    Options Indexes
</Directory>
EOF
chmod -R a+rX "$OUT"

export PW=test-$RANDOM
n=$(( $$ % 200 ))
docker network create --subnet "10.231.$n.0/24" "$RUN-v4" >/dev/null &&
docker network create --ipv4=false --ipv6 --subnet "2001:db8:$n:6::/64" "$RUN-v6" >/dev/null &&
docker network create --subnet "10.232.$n.0/24" --ipv6 --subnet "2001:db8:$n:10::/64" "$RUN-dual" >/dev/null &&
# With private IPv6 addresses the IPv4 one is tried first, not the IPv6 one.
docker network create --subnet "10.233.$n.0/24" --ipv6 --subnet "fd00:db8:$n:10::/64" "$RUN-ula" >/dev/null || exit 1

# One mysql server and one fake device for all of them, on every network.
start mysql --network "$RUN-v4" --network-alias mysql -e MARIADB_ROOT_PASSWORD="$PW" --cpus 2 --memory 512m "$DB" \
    --innodb-buffer-pool-size=32M --innodb-flush-log-at-trx-commit=0
echo '{}' > "$OUT/device.json"; chmod a+r "$OUT/device.json"
start device --network "$RUN-v4" --network-alias device --cpus 2 -e TB_STUB_CONF=/device.json -e PHP_CLI_SERVER_WORKERS=8 \
    -v "$TESTS/stub_server.php:/stub_server.php:ro" -v "$OUT/device.json:/device.json:ro" \
    --user 0 --entrypoint php "$IMAGE" -S '[::]:80' /stub_server.php
for net in v6 dual ula; do for c in mysql device; do
    docker network connect --alias $c "$RUN-$net" "$RUN-$c" || exit 1
done; done
sql() { docker exec -e MYSQL_PWD="$PW" "$RUN-mysql" mariadb -h 127.0.0.1 -uroot -e "$1"; }
until_ok 40 sql 'select 1' || { echo "mysql did not start"; exit 1; }
sql "$(for c in $all; do case $c in net_*) echo "create database net_$c;" ;; up_*) echo "create database up_$c;" ;; esac; done) create database two;"

export -f $(declare -F | awk '{print $3}')
export NO6= KEEP=${KEEP:-}
echo $all | tr ' ' '\n' | xargs -P "$JOBS" -I{} bash -c 'run_case {}'

echo
grep -hE '^FAIL' "$OUT"/*_* | sort
for c in $all; do grep -q '^FAIL' "$OUT/$c" && { echo; echo "== $c"; sed -n '/^---- /,$p' "$OUT/$c"; tail -5 "$OUT/$c.err"; }; done
echo "$(cat "$OUT"/*_* 2>/dev/null | grep -c '^ok ') checks passed, $(cat "$OUT"/*_* | grep -c '^FAIL') failed, $SECONDS s"
! grep -qhE '^FAIL' "$OUT"/*_*
