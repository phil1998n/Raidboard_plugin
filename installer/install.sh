#!/bin/bash
# Checks the complete new version first and only then replaces the old one.
staging=/usr/local/raidboard-staging
live=/usr/local/emhttp/plugins/raidboard
old=/usr/local/raidboard-old
config=/boot/config/plugins/raidboard
run=/var/run/raidboard
agents=/boot/config/plugins/dynamix/notifications/agents

fail() {
  echo "Raidboard: $1. Nothing was changed."
  rm -rf "$staging"
  exit 1
}

# Unraid tells plugins apart only by the name of the file, and it looks for the schedule
# under that name. The plugin manager calls this script /tmp/inline<n>-<name of the file>.sh.
name=${0##*/}
if [[ $name =~ ^inline[0-9]*-(.*)\.sh$ && ${BASH_REMATCH[1]} != raidboard ]]; then
  fail "the file must be named raidboard.plg, please rename it and install it again"
fi

cd "$staging" || fail "files are missing"
sha256sum --quiet --strict -c - <<'SUMS' || fail "a file is damaged"
@SUMS@
SUMS
/usr/bin/php -d auto_prepend_file= -r 'exit(PHP_VERSION_ID >= 80200 && extension_loaded("openssl") && extension_loaded("curl") && extension_loaded("mbstring") && extension_loaded("simplexml") ? 0 : 1);' </dev/null \
  || fail "this version of PHP is not supported"
for file in include/*.php scripts/{collect,deliver,enqueue,plans,save}; do
  /usr/bin/php -d auto_prepend_file= -l "$file" </dev/null >/dev/null 2>&1 || fail "$file does not work with this version of PHP"
done
mkdir -p "$config" "$agents" || fail "the boot drive cannot be written"
# Keep the same inode across upgrades. Only installation may create this lock.
[[ ! -L $run && ! -L $run/installed && ! -e $run/removing ]] &&
  mkdir -m 700 -p "$run" && touch "$run/installed" || fail "cannot prepare the runtime directory"

chown -R root:root "$staging"
find "$staging" -type d -exec chmod 755 {} +
chmod 755 "$staging"/scripts/{collect,deliver,enqueue,plans,save,agent.sh} "$staging/event/stopping_svcs"

rm -rf "$old"
[[ -d $live ]] && { mv "$live" "$old" || fail "the old version cannot be replaced"; }
if ! mv "$staging" "$live"; then
  [[ -d $old ]] && mv "$old" "$live"
  fail "the new version cannot be put in place"
fi
rm -rf "$old"

# Up to 2026.12.24a a renamed file became a second entry for the same plugin.
# Removing that entry by hand would delete the files and settings of this one.
for file in /boot/config/plugins/*.plg; do
  name=${file##*/}
  [[ $name == raidboard.plg ]] && continue
  if grep -m1 '^<PLUGIN ' "$file" 2>/dev/null | grep -qF '<PLUGIN name="raidboard" author="Philipp Niebler"'; then
    rm -f "/var/log/plugins/$name" "/tmp/plugins/$name" "$file"
    echo "Raidboard: the second entry $name is gone."
  fi
done

# Write to the boot drive only when something changed.
put() { cmp -s "$1" "$2" || cp "$1" "$2"; }
put "$live/raidboard.cron" "$config/raidboard.cron" || echo "Raidboard: the schedule could not be stored."
put "$live/scripts/agent.sh" "$agents/Raidboard.sh" || echo "Raidboard: the notification agent could not be stored."

# Unraid reads the schedule only from plugins it lists as installed, and it lists
# this one after this script has ended. So wait for that in the background.
setsid bash -c '
  for i in {1..60}; do
    sleep 2
    if [[ -e /var/log/plugins/raidboard.plg ]]; then
      /usr/local/sbin/update_cron
      break
    fi
  done
  timeout 120 /usr/bin/php -q /usr/local/emhttp/plugins/raidboard/scripts/collect
' </dev/null >/dev/null 2>&1 &

echo "Raidboard @VERSION@ is installed. Settings: Settings > Raidboard"
exit 0
