#!/bin/bash
# The interface in Chrome against a container, three fake devices and a
# broker with a login. Needs docker, node 22 or newer and Chrome, CHROME
# names another browser of its kind.
#
#   tests/ui/run.sh <image> [folder for pictures]
#
# Everything it starts is called tbui-<number>-* and is removed again.
set -eu
image=$1 pictures=${2:-}
[ -z "$pictures" ] || { mkdir -p "$pictures"; pictures=$(cd "$pictures" && pwd); }
cd "$(dirname "$0")/.."
run=tbui-$$ work=$(mktemp -d)
a=$(($$ % 200 + 20))
trap 'docker rm -f $(docker ps -aq --filter name=^$run-) > /dev/null 2>&1; docker network rm $run-net > /dev/null 2>&1; true' EXIT

docker network create --subnet "10.232.$a.0/24" $run-net > /dev/null
printf 'listener 1883\nallow_anonymous false\npassword_file /mosquitto/config/pw\n' > "$work/mosquitto.conf"
docker run --rm --user 0 -v "$work:/m" --entrypoint sh eclipse-mosquitto:2 -c \
    'mosquitto_passwd -b -c /m/pw tb right 2> /dev/null; chmod 644 /m/pw'
chmod 755 "$work"
start() { docker run -d --rm --network $run-net --memory 512m --cpus 2 "$@" > /dev/null; }
start --name $run-mq -v "$work:/mosquitto/config:ro" eclipse-mosquitto:2
n=50
for device in '5.0 true 05' '6.3 false 06' '15 false 15'; do
    set -- $device
    printf '{"fw":"%s","nomarker":%s,"mac":"02:00:00:00:00:%s","hostname":"d%s"}' "$1" "$2" "$3" "$3" > "$work/$n.json"
    start --name $run-$n --ip "10.232.$a.$n" -v "$PWD:/t:ro" -v "$work:/c:ro" \
        -e "TB_STUB_CONF=/c/$n.json" --entrypoint php "$image" -S 0.0.0.0:80 /t/stub_server.php
    n=$((n + 1))
done
start --name $run-app -p 127.0.0.1::80 -v "$PWD/ui/seed.php:/seed.php:ro" "$image"
at=$(docker port $run-app 80/tcp | head -1)
for i in $(seq 1 60); do
    curl -fsS -m 2 -o /dev/null "http://$at/health.php" 2> /dev/null && break
    sleep 0.5
done
docker exec -u www-data $run-app php /seed.php
languages=$(cd ../locale && ls -d */ | tr -d / | tr '\n' ' ')
node ui/ui.mjs "http://$at/" "10.232.$a.50-52" $run-mq "${languages% }" "$pictures"
