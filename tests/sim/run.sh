#!/bin/bash
# usage: run.sh UNRAID_VERSION [PORT]   starts a fresh replica named sim-VERSION and signs in
docker rm -f "sim-$1" >/dev/null 2>&1
docker run -d --cap-add SYS_ADMIN --security-opt apparmor=unconfined --name "sim-$1" -p "${2:-8088}:80" "raidboard-sim:$1" >/dev/null
for i in {1..30}; do curl -sf -c "/tmp/cj-$1" "http://localhost:${2:-8088}/sim-login" >/dev/null && exit 0; sleep 0.3; done
exit 1
