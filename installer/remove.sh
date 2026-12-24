#!/bin/bash
# Removes everything the plugin has created, including keys and connected phones.
rm -f /boot/config/plugins/dynamix/notifications/agents/Raidboard.sh
rm -f /etc/avahi/services/raidboard.service
rm -rf /usr/local/emhttp/plugins/raidboard /usr/local/raidboard-staging /usr/local/raidboard-old
# Whatever is still running would otherwise go on and write its files again. A planned action
# can take minutes, so end it. A container that is just stopping or starting is Docker's job.
running() { pgrep -f '^([^ ]*/)?(timeout [0-9]+ )?[^ ]*php -q /usr/local/emhttp/plugins/raidboard/scripts/'; }
for signal in TERM TERM KILL; do
  pids=$(running) || break
  kill -$signal $pids 2>/dev/null
  for i in {1..20}; do running >/dev/null || break; sleep 0.1; done
done
# The same for a click on the settings page that is just being dealt with.
for lock in config collect plans; do
  [[ -f /var/run/raidboard/$lock.lock ]] && flock -w 15 "/var/run/raidboard/$lock.lock" true
done
rm -rf /boot/config/plugins/raidboard
rm -rf /var/run/raidboard /var/log/raidboard
rm -f /var/log/raidboard.json /var/log/raidboard-{day,week,weeks}.json
echo "Raidboard is removed."
exit 0
