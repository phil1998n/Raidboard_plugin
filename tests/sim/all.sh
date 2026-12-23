#!/bin/bash
# Tests raidboard.plg against several published versions of Unraid's web interface at once.
# usage: all.sh PLG [VERSION...]   needs docker, git, curl and jq
here=$(cd "$(dirname "$0")" && pwd); plg=$1; shift
versions=("$@"); [[ $# -gt 0 ]] || versions=(7.2.0 7.3.6 7.4.1)
work=${SIM_SOURCES:-$(mktemp -d)}; port=8100; failed=0
[[ -d $work/api ]] || git clone -q --depth 1 -b v4.37.12 https://github.com/unraid/api "$work/api" 2>/dev/null || exit 1
for v in "${versions[@]}"; do
  [[ -d $work/webgui-$v ]] || git clone -q --depth 1 -b "$v" https://github.com/unraid/webgui "$work/webgui-$v" 2>/dev/null || exit 1
done
docker pull -q ubuntu:24.04 >/dev/null
for v in "${versions[@]}"; do
  port=$((port + 1))
  { bash "$here/build.sh" "$work/webgui-$v" "$v" "$work/api" && bash "$here/test.sh" "$v" "$plg" "$port"; } > "$work/result-$v" 2>&1 &
  pids[port]=$!
done
port=8100
for v in "${versions[@]}"; do
  port=$((port + 1))
  wait "${pids[port]}" || failed=1
  echo "=== Unraid $v: $(grep -c ^ok "$work/result-$v") ok, $(grep -c ^FAILED "$work/result-$v") failed"
  grep ^FAILED "$work/result-$v" || { grep -q ^ok "$work/result-$v" || tail -20 "$work/result-$v"; }
  docker rm -f "sim-$v" >/dev/null 2>&1
done
exit $failed
