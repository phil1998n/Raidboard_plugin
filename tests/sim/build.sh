#!/bin/bash
# usage: build.sh WEBGUI_CHECKOUT UNRAID_VERSION API_CHECKOUT   (state files come from api/dev/states)
set -e
here=$(cd "$(dirname "$0")" && pwd)
context=$(mktemp -d)
trap 'rm -rf "$context"' EXIT
mkdir "$context/webgui" "$context/sim"
cp -r "$1/emhttp" "$1/sbin" "$context/webgui/"
cp -r --update=none "$3"/plugin/source/dynamix.unraid.net/usr/local/emhttp/plugins/* "$context/webgui/emhttp/plugins/"
cp "$here"/*.{sh,php} "$here/Dockerfile" "$context/sim/"
cp -r "$here/../data" "$context/sim/"
mkdir "$context/sim/state"; cp "$3"/api/dev/states/*.ini "$context/sim/state/"
sed -i "s/^RUN bash/ENV UNRAID_VERSION=$2\nRUN bash/" "$context/sim/Dockerfile"
docker build -q -t "raidboard-sim:$2" -f "$context/sim/Dockerfile" "$context"
