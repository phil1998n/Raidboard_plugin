#!/bin/bash
# Removes everything the plugin has created, including keys and connected phones.
rm -f /boot/config/plugins/dynamix/notifications/agents/Raidboard.sh
rm -f /etc/avahi/services/raidboard.service
rm -rf /usr/local/emhttp/plugins/raidboard /usr/local/raidboard-staging /usr/local/raidboard-old
# A run that has just started would otherwise write its files again.
for lock in collect deliver tick; do
  [[ -f /var/run/raidboard/$lock.lock ]] && flock -w 15 "/var/run/raidboard/$lock.lock" true
done
rm -rf /boot/config/plugins/raidboard
rm -rf /var/run/raidboard /var/log/raidboard
rm -f /var/log/raidboard.json /var/log/raidboard-{day,week,weeks}.json
echo "Raidboard is removed."
exit 0
