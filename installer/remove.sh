#!/bin/bash
# Removes everything the plugin has created, including keys and connected phones.
# Close admission before draining requests. Keep the inode until cleanup is complete.
run=/var/run/raidboard
[[ ! -L $run && ! -L $run/installed && ! -L $run/removing ]] || exit 1
if [[ -f $run/installed ]]; then
  mv "$run/installed" "$run/removing" || exit 1
fi
# Whatever is still running would otherwise go on and write its files again. A planned action
# can take minutes, so end it. A container that is just stopping or starting is Docker's job.
running() { pgrep -f '^([^ ]*/)?(timeout [0-9]+ )?[^ ]*php -q /usr/local/emhttp/plugins/raidboard/scripts/'; }
for signal in TERM TERM KILL; do
  pids=$(running) || break
  kill -$signal $pids 2>/dev/null
  for i in {1..20}; do running >/dev/null || break; sleep 0.1; done
done
# PHP-FPM requests may still be inspecting a container, before any config lock.
if [[ -f $run/removing ]]; then
  if ! exec 9<"$run/removing" || ! flock -w 30 9; then
    mv "$run/removing" "$run/installed"
    echo "Raidboard: still busy, please try removing it again."
    exit 1
  fi
fi
set -e
rm -f /boot/config/plugins/dynamix/notifications/agents/Raidboard.sh
rm -f /etc/avahi/services/raidboard.service
rm -rf /usr/local/emhttp/plugins/raidboard /usr/local/raidboard-staging /usr/local/raidboard-old
rm -rf /boot/config/plugins/raidboard /var/log/raidboard
rm -f /var/log/raidboard.json /var/log/raidboard-{day,week,weeks}.json
rm -rf "$run"
echo "Raidboard is removed."
exit 0
