#!/bin/bash
# Runs examples/kubernetes.yaml on real clusters: IPv4 only, IPv6 only and
# both. Needs docker, kubectl and kind (https://kind.sigs.k8s.io).
#
#   tests/image/kubernetes.sh <image> [ipv4|ipv6|dual...]
#
# The clusters are called tbk-*, live in docker and are removed again. The
# kubectl settings of the user are not read or changed. KEEP=1 keeps them.
set -u
cd "$(dirname "$0")/../.." || exit 1
IMAGE=$1; shift
FAMILIES=${*:-ipv4 ipv6 dual}
KIND=${KIND:-kind}
OUT=$(mktemp -d)
export KIND

for need in docker kubectl "$KIND"; do
    command -v "$need" > /dev/null || { echo "$need is missing"; exit 2; }
done

run() {
    local family=$1 name=tbk-$1 log=$OUT/$1.txt fails=0
    export KUBECONFIG=$OUT/$name.kubeconfig
    k() { kubectl -n tb "$@"; }
    ok()   { echo "  ok   $family: $1"; }
    fail() { echo "  FAIL $family: $1"; fails=$((fails + 1)); }
    # check <what> <command...>, the output of a failure goes to the log
    check() { local what=$1; shift; if "$@" >> "$log" 2>&1; then ok "$what"; else fail "$what"; fi; }
    # in the pod of the fake device, so requests cross the pod network
    php() { k exec deploy/device -- php -r "$1"; }
    # A service sends connections to a new pod a moment after the rollout.
    up() { php "for (\$i = 0; \$i < 60 && !@fsockopen('$1', 80, \$e, \$m, 1); \$i++) usleep(250000); echo \"$1 took connections after \$i tries\n\";" >> "$log" 2>&1; }
    has() { local want=$1; shift; "$@" 2>> "$log" | tee -a "$log" | grep -q -- "$want"; }
    post() { php "echo file_get_contents('http://$1/$2', false, stream_context_create(array('http' => array('method' => 'POST', 'ignore_errors' => true, 'timeout' => 90, 'header' => 'Content-Type: application/x-www-form-urlencoded', 'content' => '$3'))));"; }

    # etcd waits for the disk on every write, /tmp of a node is in memory.
    cat > "$OUT/$name.yaml" <<YAML
kind: Cluster
apiVersion: kind.x-k8s.io/v1alpha4
networking:
  ipFamily: $family
kubeadmConfigPatches:
  - |
    kind: ClusterConfiguration
    etcd:
      local:
        dataDir: /tmp/etcd
  # Without this kubelet does not start when docker is on zfs or btrfs.
  - |
    kind: KubeletConfiguration
    localStorageCapacityIsolation: false
YAML
    # One of a run that could not take it away.
    "$KIND" delete cluster --name "$name" >> "$log" 2>&1 || true
    if ! "$KIND" create cluster --name "$name" --config "$OUT/$name.yaml" --wait 120s >> "$log" 2>&1 ||
            ! "$KIND" load docker-image "$IMAGE" --name "$name" >> "$log" 2>&1; then
        fail "the cluster did not start"; tail -5 "$log"
        "$KIND" delete cluster --name "$name" >> "$log" 2>&1
        return 1
    fi
    # With many containers on the machine these end with "too many open
    # files", see fs.inotify.max_user_instances. One family at a time or a
    # higher limit helps, the app has no part in it.
    local part
    for part in 'kube-system ds/kube-proxy' 'kube-system deploy/coredns' \
            'local-path-storage deploy/local-path-provisioner'; do
        kubectl -n ${part% *} rollout status ${part#* } --timeout=90s >> "$log" 2>&1 && continue
        fail "the cluster itself does not work, ${part#* } is not ready"
        kubectl -n kube-system logs ds/kube-proxy --tail=5
        kubectl -n ${part% *} logs ${part#* } --tail=5
        [ -n "${KEEP:-}" ] || "$KIND" delete cluster --name "$name" >> "$log" 2>&1
        return 1
    done
    kubectl create namespace tb >> "$log" 2>&1
    kubectl label namespace tb pod-security.kubernetes.io/enforce=restricted >> "$log" 2>&1
    k create configmap stub --from-file=tests/stub_server.php >> "$log" 2>&1
    k create configmap mosquitto --from-literal=mosquitto.conf='listener 1883
allow_anonymous true' >> "$log" 2>&1
    sed "s|image: danmed/tasmobackupv1:.*|image: $IMAGE\n          imagePullPolicy: Never|" examples/kubernetes.yaml > "$OUT/$name-app.yaml"
    # The same deployment once more on mysql, which starts 20 seconds later.
    k apply -f "$OUT/$name-app.yaml" >> "$log" 2>&1
    helpers | sed "s|IMAGE|$IMAGE|" | k apply -f - >> "$log" 2>&1

    check "the example starts under the restricted pod security standard" \
        k rollout status deploy/tasmobackup --timeout=150s
    check "the fake device is up" k rollout status deploy/device --timeout=60s
    case $family in ipv4) want='^[0-9.]* $';; ipv6) want='^[0-9a-f:]* $';; dual) want='^[0-9.]* [0-9a-f:]* $|^[0-9a-f:]* [0-9.]* $';; esac
    ips=$(k get service tasmobackup -o 'jsonpath={range .spec.clusterIPs[*]}{@} {end}')
    if echo "$ips" | grep -qE "$want"; then ok "the service has $ips"; else fail "the service has $ips"; fi
    up tasmobackup
    for ip in $ips; do
        case $ip in *:*) ip="[$ip]";; esac
        check "the page answers at $ip" has 'TasmoBackup' php "echo file_get_contents('http://$ip/');"
    done
    check "the page answers by name" has 'TasmoBackup' php "echo file_get_contents('http://tasmobackup/');"
    check "a device is added by name" has 'Added Successfully' post tasmobackup index.php 'task=discover&ip=device'
    check "the hourly run backs it up" k exec deploy/tasmobackup -- php /var/www/html/backupall.php --scheduled
    check "the backup is in the list" has '1 backup' post tasmobackup listbackups.php 'id=1'
    k rollout status deploy/broker --timeout=90s >> "$log" 2>&1
    check "the broker is reached by name" has '"ok":true' post tasmobackup settings.php 'testmqtt=1&mqtt_host=broker&mqtt_port=1883'
    check "a wrong broker is told apart" has 'Cannot reach' post tasmobackup settings.php 'testmqtt=1&mqtt_host=broker&mqtt_port=1'
    check "the database is not served" has '403\|404' php "@file_get_contents('http://tasmobackup/data/tasmobackup.sqlite3'); echo \$http_response_header[0];"

    # Kubernetes kills what does not stop, the exit code is 137 then. The time
    # says nothing, it has the cleanup of the pod in it, which can take longer
    # than our container on a busy machine.
    kubectl -n tb get pod -l app=tasmobackup -w -o json > "$OUT/$name-stop.txt" 2>> "$log" &
    watch=$!
    for try in $(seq 60); do [ -s "$OUT/$name-stop.txt" ] && break; sleep 1; done
    k delete pod -l app=tasmobackup --wait >> "$log" 2>&1
    for try in $(seq 60); do
        code=$(grep -o '"exitCode": [0-9]*' "$OUT/$name-stop.txt" | head -1 | tr -dc 0-9)
        [ -z "$code" ] || break; sleep 1
    done
    kill $watch; wait $watch 2> /dev/null
    [ "$code" = 0 ] && ok "it stops before it is killed" || fail "it stopped with the exit code '$code'"
    k rollout status deploy/tasmobackup --timeout=90s >> "$log" 2>&1
    up tasmobackup
    check "the backup is still there in a new pod" has '1 backup' post tasmobackup listbackups.php 'id=1'

    check "it waits for a mysql that starts later" k rollout status deploy/tasmobackup-mysql --timeout=200s
    up tasmobackup-mysql
    check "and stores a device there" has 'Added Successfully' post tasmobackup-mysql index.php 'task=discover&ip=device'
    check "two pods share one mysql" k scale deploy/tasmobackup-mysql --replicas=2
    k rollout status deploy/tasmobackup-mysql --timeout=90s >> "$log" 2>&1
    for pod in $(k get pods -l app=tasmobackup-mysql -o name); do
        k exec "$pod" -- php /var/www/html/backupall.php --scheduled >> "$log" 2>&1 &
    done
    wait
    check "and make one backup between them" has '1 backup' post tasmobackup-mysql listbackups.php 'id=1'
    if k get events --field-selector type=Warning -o custom-columns=O:.involvedObject.name,R:.reason,M:.message --no-headers 2>/dev/null | grep -E '^tasmobackup.*(BackOff|FailedCreate|Unhealthy.*Liveness)' >> "$log"; then
        fail "a pod restarted or was refused"; else ok "nothing was restarted or refused"; fi

    if [ $fails -gt 0 ]; then
        k get pods -o wide; k logs deploy/tasmobackup --tail=15; k logs deploy/broker --tail=5; tail -25 "$log"
    fi
    [ -n "${KEEP:-}" ] || "$KIND" delete cluster --name "$name" >> "$log" 2>&1
    return $fails
}

helpers() {
    cat <<'YAML'
apiVersion: v1
kind: Service
metadata: {name: device}
spec:
  ipFamilyPolicy: PreferDualStack
  selector: {app: device}
  ports: [{port: 80, targetPort: 8080}]
---
apiVersion: apps/v1
kind: Deployment
metadata: {name: device}
spec:
  selector: {matchLabels: {app: device}}
  template:
    metadata: {labels: {app: device}}
    spec:
      securityContext: {runAsNonRoot: true, runAsUser: 82, seccompProfile: {type: RuntimeDefault}}
      containers:
        - name: device
          image: IMAGE
          imagePullPolicy: Never
          command: ["php", "-S", "[::]:8080", "/stub/stub_server.php"]
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: ["ALL"]}}
          volumeMounts: [{name: stub, mountPath: /stub}]
      volumes: [{name: stub, configMap: {name: stub}}]
---
apiVersion: v1
kind: Service
metadata: {name: broker}
spec:
  ipFamilyPolicy: PreferDualStack
  selector: {app: broker}
  ports: [{port: 1883}]
---
apiVersion: apps/v1
kind: Deployment
metadata: {name: broker}
spec:
  selector: {matchLabels: {app: broker}}
  template:
    metadata: {labels: {app: broker}}
    spec:
      securityContext: {runAsNonRoot: true, runAsUser: 1883, seccompProfile: {type: RuntimeDefault}}
      containers:
        - name: broker
          image: eclipse-mosquitto:2
          # Ubuntu 26.04 has an AppArmor profile for /usr/sbin/mosquitto. It
          # also binds the one in a kind cluster, which then cannot read this
          # file. It goes by the path, so a copy is free of it.
          command: ["sh", "-c", "cp /usr/sbin/mosquitto /tmp/broker && exec /tmp/broker -c /mosquitto/config/mosquitto.conf"]
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: ["ALL"]}}
          volumeMounts: [{name: config, mountPath: /mosquitto/config}]
      volumes: [{name: config, configMap: {name: mosquitto}}]
---
apiVersion: v1
kind: Service
metadata: {name: db}
spec:
  ipFamilyPolicy: PreferDualStack
  selector: {app: db}
  ports: [{port: 3306}]
---
apiVersion: apps/v1
kind: Deployment
metadata: {name: db}
spec:
  selector: {matchLabels: {app: db}}
  template:
    metadata: {labels: {app: db}}
    spec:
      securityContext: {runAsNonRoot: true, runAsUser: 999, runAsGroup: 999, fsGroup: 999, seccompProfile: {type: RuntimeDefault}}
      containers:
        - name: db
          image: mariadb:11
          command: ["sh", "-c", "sleep 20; exec docker-entrypoint.sh mariadbd"]
          env:
            - {name: MARIADB_RANDOM_ROOT_PASSWORD, value: "1"}
            - {name: MARIADB_DATABASE, value: tasmobackup}
            - {name: MARIADB_USER, value: tb}
            - {name: MARIADB_PASSWORD, value: "p'w$1&"}
          securityContext: {allowPrivilegeEscalation: false, capabilities: {drop: ["ALL"]}}
---
apiVersion: v1
kind: Service
metadata: {name: tasmobackup-mysql}
spec:
  ipFamilyPolicy: PreferDualStack
  selector: {app: tasmobackup-mysql}
  ports: [{port: 80, targetPort: 8080}]
---
apiVersion: apps/v1
kind: Deployment
metadata: {name: tasmobackup-mysql}
spec:
  selector: {matchLabels: {app: tasmobackup-mysql}}
  template:
    metadata: {labels: {app: tasmobackup-mysql}}
    spec:
      securityContext: {runAsNonRoot: true, runAsUser: 82, runAsGroup: 82, fsGroup: 82, seccompProfile: {type: RuntimeDefault}}
      containers:
        - name: tasmobackup
          image: IMAGE
          imagePullPolicy: Never
          env:
            - {name: DBTYPE, value: mysql}
            - {name: DBNAME, value: tasmobackup}
            - {name: MYSQL_SERVER, value: db}
            - {name: MYSQL_USERNAME, value: tb}
            - {name: MYSQL_PASSWORD, value: "p'w$1&"}
            - {name: HTTP_PORT, value: "8080"}
          securityContext: {allowPrivilegeEscalation: false, readOnlyRootFilesystem: true, capabilities: {drop: ["ALL"]}}
          startupProbe: {httpGet: {path: /health.php, port: 8080}, periodSeconds: 5, failureThreshold: 30, timeoutSeconds: 15}
          volumeMounts: [{name: data, mountPath: /var/www/html/data}, {name: tmp, mountPath: /tmp}]
      volumes: [{name: data, emptyDir: {}}, {name: tmp, emptyDir: {}}]
YAML
}

for f in $FAMILIES; do run "$f" > "$OUT/$f.result" 2>&1 & done
wait
cat "$OUT"/*.result
bad=$(cat "$OUT"/*.result | grep -c '^  FAIL')
echo "$(cat "$OUT"/*.result | grep -c '^  ok') checks passed, $bad failed, logs in $OUT"
[ "$bad" = 0 ]
