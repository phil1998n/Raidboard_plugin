#!/bin/bash
# Raidboard notification agent, managed by the Raidboard plugin.
# Unraid waits for this script. It therefore only stores the message and ends at once.
script=/usr/local/emhttp/plugins/raidboard/scripts/enqueue
[[ -f $script ]] && timeout 5 /usr/bin/php -q "$script" </dev/null >/dev/null 2>&1
exit 0
