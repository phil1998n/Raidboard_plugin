#!/bin/bash
# usage: test.sh UNRAID_VERSION PLG [PORT]   runs everything in a fresh replica
v=$1 plg=$2 port=${3:-8088} n=sim-$1 failed=0
here=$(cd "$(dirname "$0")" && pwd); cj=/tmp/cj-$v; url=http://localhost:$port; token=0123456789ABCDEF
inside() { docker exec -i "$n" "$@"; }
sh() { docker exec -i "$n" bash -c "$1"; }
ok() { if eval "$2" >/dev/null 2>&1; then echo "ok      $1"; else echo "FAILED  $1"; failed=1; fi; }
post() { curl -s -b "$cj" -d "csrf_token=$token&raidboard_token=$token" "${@}" "$url/plugins/raidboard/include/action.php"; }
status() { sh 'cat /var/log/raidboard.json'; }
j() { status | jq -e "$1"; }
clear_push() { sh 'rm -f /tmp/push/*.json /var/run/raidboard/queue/*'; }
# phone NAME LABEL [LEVEL] [CLIENT]
phone() { local keys client=$1-client-0123456789; [[ $1 == N ]] && client=client-0123456789-3334; client=${4:-$client}; keys=$(inside php /sim/phone.php new "$1"); post -d "action=register&client=$client&name=$2&level=${3:-normal}&ref=srv1&endpoint=https://fcm.googleapis.com/fcm/send/$1&$keys"; }
notify() { sh "/usr/local/emhttp/webGui/scripts/notify $1"; }
collect() { inside php -q /usr/local/emhttp/plugins/raidboard/scripts/collect; }
dash() { curl -s -b "$cj" "$url/Dashboard"; }
page() { curl -s -b "$cj" "$url/Settings/Raidboard"; }

bash "$here/run.sh" "$v" "$port" || exit 1
inside bash /sim/push-service.sh
sh 'find /usr/local/emhttp /boot /etc -type f | grep -v -e /etc/hosts | sort | xargs -d "\n" sha256sum > /tmp/before'
docker cp -q "$plg" "$n:/tmp/raidboard.plg"

echo "== install"
sh 'cp /tmp/raidboard.plg "/tmp/raidboard (1).plg"'
ok "a renamed file is refused" "inside plugin install '/tmp/raidboard (1).plg' | grep -q 'must be named raidboard.plg'"
ok "and changes nothing" "sh 'sha256sum --quiet -c /tmp/before; ls /usr/local/emhttp/plugins/raidboard /boot/config/plugins/raidboard /var/log/plugins/raidboard*' 2>/dev/null | wc -l | grep -qx 0"
ok "installs through Unraid's plugin manager" "inside plugin install /tmp/raidboard.plg | tee /tmp/install-$v | grep -q 'raidboard.plg installed'"
sleep 3
ok "schedule is active on the first install" "sh 'grep -q raidboard/scripts/collect /etc/cron.d/root'"
ok "status file exists" "j '.schema == 1 and .unraid == \"$v\"'"
ok "only own files were added" "sh 'sha256sum --quiet -c /tmp/before'"
ok "staging is gone" "! sh 'ls /usr/local | grep raidboard-'"
ok "reports blocked while agents are off" "j '.features.push.state == \"blocked\"'"

echo "== access"
ok "no session, no page" "[[ \$(curl -s -o /dev/null -w '%{http_code}' $url/Settings/Raidboard) == 302 ]]"
ok "no session, no change" "[[ \$(curl -s -o /dev/null -w '%{http_code}' -d 'csrf_token=$token&raidboard_token=$token&action=setting&name=push&value=0' $url/plugins/raidboard/include/action.php) == 302 ]]"
ok "no token, no change" "! curl -s -b $cj -d 'action=setting&name=push&value=0' $url/plugins/raidboard/include/action.php | grep -q '\"ok\":true'"
ok "wrong token, no change" "! curl -s -b $cj -d 'csrf_token=x&raidboard_token=x&action=setting' $url/plugins/raidboard/include/action.php | grep -q '\"ok\":true'"
ok "own token check works too" "[[ \$(curl -s -b $cj -d 'csrf_token=$token&action=setting' $url/plugins/raidboard/include/action.php) == *'\"token\"'* ]]"
ok "GET changes nothing" "curl -s -b $cj '$url/plugins/raidboard/include/action.php?action=setting' | grep -q method"
ok "scripts do nothing when opened in the browser" "[[ -z \$(curl -s -b $cj $url/plugins/raidboard/include/Push.php) ]]"
ok "push still on" "j '.features.push.state != \"off\"'"

ok "key only when asked for" "j '.push.key == null' && post -d action=key | jq -e '.key | length == 87' && j '.push.key | length == 87'"

echo "== phones"
sh 'sed "s/^normal=.*/normal=\"5\"/;s/^warning=.*/warning=\"5\"/;s/^alert=.*/alert=\"5\"/" /usr/local/emhttp/plugins/dynamix/default.cfg > /boot/config/plugins/dynamix/dynamix.cfg'
ok "phone A" "phone A 'Pixel <script>alert(1)</script>' | jq -e .ok"
ok "phone B, only alerts" "phone B Tablet alert | jq -e .ok"
ok "same phone twice stays one" "phone A 'Pixel <script>alert(1)</script>' && sh 'cat /boot/config/plugins/raidboard/devices.json' | jq -e 'length == 2'"
ok "foreign address refused" "post -d 'action=register&client=Cclient0123456789&p256dh=\$(inside php /sim/phone.php new C | sed 's/p256dh=//')&endpoint=https://evil.org/a' | grep -q invalid"
ok "arrays as input" "post -d 'action[]=register' | grep -q invalid && post -d 'action=register&client[]=a' | grep -q invalid"
ok "status ok, two phones" "j '.features.push.state == \"ok\" and (.push.devices | length) == 2'"
me=$(printf 'raidboard-device:A-client-0123456789' | sha256sum | cut -c1-16)
ok "app finds itself in the status file" "j 'any(.push.devices[]; .id == \"$me\")'"
ok "no secrets in the status file" "! status | grep -e Pixel -e fcm -e PRIVATE -e srv1 -e ST18000 -e SECRET"

echo "== messages"
clear_push
ok "notify returns quickly" "s=\$(date +%s%N); notify \"-e 'Array' -s 'Notice [TOWER] - Prüfung' -d 'Zeile 1<br>Zeile &amp; 2' -i normal -l /Main\"; (( (\$(date +%s%N) - s) / 1000000 < 1500 ))"
sleep 2; inside php /sim/phone.php read > /tmp/read-$v
ok "arrives readable on phone A only" "[[ \$(wc -l < /tmp/read-$v) == 1 ]] && grep '^A normal' /tmp/read-$v | grep -q 'Zeile 1 Zeile & 2'"
ok "names server and page" "grep -q '\"server\":.*\"link\":\"/Main\".*\"ref\":\"srv1\"' /tmp/read-$v"
clear_push; notify "-e Hot -s 'Disk hot' -d x -i alert"; sleep 2; inside php /sim/phone.php read > /tmp/read-$v
ok "alert reaches both with high urgency" "[[ \$(grep -c ' high ' /tmp/read-$v) == 2 ]]"
clear_push; notify "-e 'x; touch /tmp/pwned' -s '\\\$(touch /tmp/pwned)' -d '\\\`touch /tmp/pwned\\\`' -m \"a'b\" -i alert"; sleep 2
ok "text is never run as a command" "! sh 'ls /tmp/pwned' && [[ \$(inside php /sim/phone.php read | wc -l) == 2 ]]"

echo "== disturbances"
clear_push; sh 'echo 503 > /tmp/push/status'; notify "-e E -s S1 -d D -i warning"; sleep 2
ok "kept when the service is down" "[[ \$(sh 'ls /var/run/raidboard/queue | wc -l') == 1 ]]"
ok "waits before repeating" "collect; [[ \$(sh 'ls /tmp/push/*.json | wc -l') == 1 ]]"
sh 'echo 201 > /tmp/push/status; sed -i "s/\"next\":[0-9]*/\"next\":0/" /var/run/raidboard/queue/*.json'; collect
ok "delivered later, once" "[[ -z \$(sh 'ls /var/run/raidboard/queue') && \$(sh 'ls /tmp/push/*.json | wc -l') == 2 ]]"
clear_push; sh 'echo 0 > /tmp/push/status'
ok "a hanging service does not hold up Unraid" "s=\$(date +%s); notify \"-e E -s S2 -d D -i warning\"; (( \$(date +%s) - s < 2 ))"
sleep 12; sh 'echo 201 > /tmp/push/status'
ok "and is given up after ten seconds" "sh 'cat /var/run/raidboard/results.json' | grep -q '\"retry\",\"status\":0'"
clear_push; sh 'echo 302 > /tmp/push/status'; notify "-e E -s S3 -d D -i warning"; sleep 2
ok "redirects are not followed" "sh 'cat /var/run/raidboard/results.json' | grep -q '\"failed\",\"status\":302'"
clear_push; sh 'echo 201 > /tmp/push/status; touch /tmp/push/flood'; notify "-e E -s S4 -d D -i warning"; sleep 2
ok "huge answers are cut off" "sh 'cat /var/run/raidboard/results.json' | grep -q '\"sent\",\"status\":201'"
sh 'rm /tmp/push/flood'; clear_push
s=$(date +%s); sh 'for i in $(seq 80); do /usr/local/emhttp/webGui/scripts/notify -e "Storm $i" -s S -d D -i warning & (( i % 8 == 0 )) && wait; done; wait'; sleep 6
ok "80 messages at once: all delivered, none twice" "[[ \$(sh 'ls /tmp/push/*.json | wc -l') == 80 && \$(inside php /sim/phone.php read | jq -R -r 'split(\" {\")[1] | \"{\" + . | fromjson.id' | sort | uniq -d | wc -l) == 0 && -z \$(sh 'ls /var/run/raidboard/queue') ]]"
echo "        $(sh 'ls /tmp/push/*.json | wc -l') of 80 delivered in $(( $(date +%s) - s )) s"
clear_push; sh 'echo 410 > /tmp/push/status'; notify "-e E -s S5 -d D -i warning"; sleep 2; collect
ok "signed-off phone is marked" "j '[.push.devices[] | select(.state == \"gone\")] | length == 1'"
clear_push; sh 'echo 201 > /tmp/push/status'; notify "-e E -s S6 -d D -i warning"; sleep 1
ok "and gets nothing more" "[[ -z \$(sh 'ls /tmp/push/*.json 2>/dev/null') ]]"
ok "until it registers again" "phone A Pixel | jq -e .ok && collect && j '[.push.devices[] | select(.state == \"gone\")] | length == 0'"
ok "phone whose id has only digits" "phone N Digits | jq -e '.id | test(\"^[0-9]+$\")'"
clear_push; notify "-e E -s D1 -d D -i alert"; notify "-e E2 -s D2 -d D -i alert"; sleep 2; collect
ok "all phones get both messages, each once" "[[ \$(sh 'ls /tmp/push/*.json | wc -l') == 6 && -z \$(sh 'ls /var/run/raidboard/queue') ]]"
ok "it can be tested and removed" "post -d 'action=test&client=client-0123456789-3334' | jq -e '.outcome == \"sent\"' && page | grep -q Digits && post -d 'action=remove&client=client-0123456789-3334' | jq -e .ok"
clear_push; sh 'echo 503 > /tmp/push/status'; notify "-e E -s P1 -d D -i alert"; sleep 1; post -d 'action=setting&name=push&value=0' >/dev/null
sh 'echo 201 > /tmp/push/status; rm -f /tmp/push/*.json; sed -i "s/\"next\":[0-9]*/\"next\":0/" /var/run/raidboard/queue/*.json'; collect
ok "switched off: waiting messages are dropped" "[[ -z \$(sh 'ls /tmp/push/*.json /var/run/raidboard/queue 2>/dev/null | grep json') ]]"
post -d 'action=setting&name=push&value=1' >/dev/null

clear_push; sh 'echo 4 > /tmp/push/status-A-delay; echo 503 > /tmp/push/status-A; echo 410 > /tmp/push/status-B'
notify "-e E -s N1 -d D -i alert"; sleep 1.5; phone B2 Tablet alert B-client-0123456789 >/dev/null; sleep 5
clear_push; sh 'rm /tmp/push/status-*'; notify "-e E -s N2 -d D -i alert"; sleep 2; collect
ok "phone with a new address stays connected" "inside php /sim/phone.php read | grep -q '^B2 ' && j '[.push.devices[] | select(.state == \"gone\")] | length == 0'"
clear_push; phone A Pixel normal >/dev/null; phone B Tablet normal >/dev/null; sh 'echo 4 > /tmp/push/status-A-delay'
notify "-e E -s N3 -d D -i warning"; sleep 1.5; phone B Tablet alert >/dev/null; sleep 5
ok "a level changed during the delivery counts at once" "[[ \$(inside php /sim/phone.php read | grep -c '^A') == 1 ]] && ! inside php /sim/phone.php read | grep -q '^B'"
clear_push; phone B Tablet normal >/dev/null
notify "-e E -s N4 -d D -i warning"; sleep 1.5; post -d 'action=remove&client=B-client-0123456789' >/dev/null; sleep 5
ok "a phone removed during the delivery gets nothing" "[[ \$(sh 'ls /tmp/push/*.json | wc -l') == 1 ]]"
sh 'rm /tmp/push/status-*'; clear_push
clear_push; phone A Pixel normal >/dev/null; sh 'echo 4 > /tmp/push/status-A-delay; echo 410 > /tmp/push/status-A'
notify "-e E -s N5 -d D -i warning"; sleep 1.5; phone A Pixel normal >/dev/null; sleep 5; collect
ok "a late answer about an earlier registration does not count" "j '[.push.devices[] | select(.state == \"gone\")] | length == 0' && ! sh 'grep -q \"gone.:true\" /boot/config/plugins/raidboard/devices.json'"
sh 'rm /tmp/push/status-*'; clear_push; notify "-e E -s N6 -d D -i warning"; sleep 2
ok "and the phone gets the next message" "inside php /sim/phone.php read | grep -q '^A'"
clear_push
ok "no address in the status file, not even as hash" "! status | grep -q address"
phone B Tablet alert >/dev/null

echo "== boot drive"
sh 'mount --bind /boot/config /boot/config && mount -o remount,bind,ro /boot/config'
clear_push; sh 'echo 410 > /tmp/push/status-A'; for i in 1 2 3; do notify "-e R$i -s S -d D -i alert"; sleep 0.3; done; sleep 2; collect
ok "read-only: the other phone gets everything" "[[ \$(inside php /sim/phone.php read | grep -c '^B') == 3 && \$(inside php /sim/phone.php read | grep -c '^A') == 1 ]]"
ok "read-only: is reported" "j '.features.push.reason == \"boot_readonly\" and ([.push.devices[] | select(.state == \"gone\")] | length == 1)'"
ok "read-only: changes fail visibly" "phone A Pixel | grep -q storage"
sh 'umount /boot/config; rm /tmp/push/status-A'; phone A Pixel >/dev/null
clear_push; sh 'mv /boot/config /boot/away; mkdir /boot/config'
sh 'EVENT=M SUBJECT=S DESCRIPTION=D IMPORTANCE=alert bash /usr/local/emhttp/plugins/raidboard/scripts/agent.sh'; sleep 2; collect
ok "missing: messages still arrive" "[[ \$(sh 'ls /tmp/push/*.json | wc -l') == 2 ]]"
ok "missing: is reported, no new key, nothing written" "j '.features.push.reason == \"boot_missing\" and .push == null' && ! sh 'ls -A /boot/config | grep .'"
ok "missing: changes fail visibly" "phone C x | grep -q boot_missing"
sh 'rmdir /boot/config; mv /boot/away /boot/config'; collect
ok "back again: everything as before" "j '.features.push.state == \"ok\" and (.push.devices | length) == 2'"
clear_push; sh 'mv /boot/config/plugins/raidboard /boot/half'; collect; collect; notify "-e H -s S -d D -i alert"; sleep 2
ok "only the plugin's folder missing: messages still arrive" "[[ \$(sh 'ls /tmp/push/*.json | wc -l') == 2 ]] && j '.features.push.reason == \"boot_missing\"'"
sh 'mv /boot/half /boot/config/plugins/raidboard'
ok "test message" "post -d 'action=test&client=A-client-0123456789' | jq -e '.outcome == \"sent\"'"

echo "== values"
sh 'touch /tmp/nosmartctl; for p in smartctl hdparm sdparm nvme; do printf "#!/bin/bash\necho \$0 >> /tmp/disk-access\n" > /usr/local/bin/$p; chmod +x /usr/local/bin/$p; done'
ok "SMART of three disks" "collect; j '(.smart | length) == 3 and (.smart[] | select(.name == \"cache\").nvme.percentageUsed == \"4\")'"
sh 'sed -i "0,/spundown=\"0\"/s//spundown=\"1\"/" /var/local/emhttp/disks.ini; rm /var/local/emhttp/smart/parity'
ok "last values of a sleeping disk stay" "collect; j '.smart[] | select(.name == \"parity\") | .asleep and (.attributes | length) == 7'"
ok "no disk was touched" "! sh 'ls /tmp/disk-access'"
sh 'for i in "old 2026.01.01 2026.02.01" "same 2026.01.01 2026.01.01" "future 2026.01.01 2026.09.09"; do set -- $i; for d in /boot/config/plugins:$2 /tmp/plugins:$3; do m=""; [[ $1 == future ]] && m="min=\"99.0\""; printf "<?xml version=\"1.0\"?><!DOCTYPE PLUGIN [<!ENTITY v \"%s\">]><PLUGIN name=\"%s\" version=\"&v;\" %s/>" ${d#*:} $1 "$m" > ${d%:*}/$1.plg; done; ln -sf /boot/config/plugins/$1.plg /var/log/plugins/$1.plg; done; echo broken > /tmp/plugins/junk.plg; ln -s /boot/config/plugins/missing.plg /var/log/plugins/missing.plg'
ok "plugin updates like Unraid" "collect; j '[.updates.plugins[] | select(.available)] == [{name: \"old\", installed: \"2026.01.01\", available: \"2026.02.01\"}] and .updates.checked > 0'"
ok "announcement is off at first" "! sh 'ls /etc/avahi/services/raidboard.service'"
ok "can be switched on" "post -d 'action=setting&name=discovery&value=1' | jq -e .ok && sh 'grep -q \"<port>443</port>\" /etc/avahi/services/raidboard.service'"
ok "and off again" "post -d 'action=setting&name=discovery&value=0' | jq -e .ok && ! sh 'ls /etc/avahi/services/raidboard.service'"

echo "== sensors and history"
sh 'mount -t tmpfs raidboard /sys/class; mkdir -p /sys/class/hwmon/hwmon0; cd /sys/class/hwmon/hwmon0; echo it8686 > name; echo 900 > fan1_input; echo 0 > fan2_input'
ok "fans" "collect; j '.fans == [{name: \"it8686 1\", rpm: 900}] and .features.gpu.state == \"unavailable\" and .features.zfs.state == \"unavailable\"'"
sh 'umount /sys/class'
ok "history for the app" "sh 'cat /var/log/raidboard-day.json' | jq -e '.step == 300 and (.series.ram | length) == 288 and .series.ram[-1] > 0 and .series[\"temp:disk1\"][-1] != null'"
ok "history holds no serial numbers" "! sh 'cat /var/log/raidboard-*.json' | grep -e ST18000 -e SECRET"
ok "Unraid's stop event stores it" "sh '/usr/local/sbin/emhttp_event stopping_svcs; test -s /boot/config/plugins/raidboard/history.json.gz'"
points() { sh "cat /var/log/raidboard-day.json" | jq '[.series.ram[] | select(. != null)] | length'; }
sh 'rm -rf /var/run/raidboard/history.json /var/log/raidboard-*.json'
sh 'faketime "+10 minutes" php -q /usr/local/emhttp/plugins/raidboard/scripts/collect'
ok "and it is back after a restart" "(( \$(points) >= 2 ))"
sh 'rm -f /var/run/raidboard/history.json; echo junk > /boot/config/plugins/raidboard/history.json.gz'; collect
ok "a damaged copy only means a new beginning" "j '.features.history.state == \"ok\"' && [[ \$(points) == 1 ]]"
ok "switched off: files are gone" "post -d 'action=setting&name=history&value=0' | jq -e .ok && ! sh 'ls /var/log/raidboard-day.json' && j '.features.history.state == \"off\"'"
post -d 'action=setting&name=history&value=1' >/dev/null

echo "== planned actions"
plan() { post -d "action=plan_save&id=$1&job=$2&target=$3&time=$4&$5"; }
in_min() { sh "date -d '+$1 minutes' +%H:%M"; }
tick() { sh "faketime '+$1 minutes' php -q /usr/local/emhttp/plugins/raidboard/scripts/plans"; }
every=days=1,2,3,4,5,6,7
a=aaaaaaaaaaaaaaa1; b=aaaaaaaaaaaaaaa2; c=aaaaaaaaaaaaaaa3; d=aaaaaaaaaaaaaaa4
clean() { sh 'rm -f /tmp/docker.log /tmp/power.log /var/run/raidboard/schedule.json'; }
# The plugin waits ten minutes after the start of the server. The machine for the tests may be younger than that.
sh 'echo "3600.00 3600.00" > /tmp/uptime; mount --bind /tmp/uptime /proc/uptime'
ok "the time since the start can be set" "sh 'grep -q ^3600 /proc/uptime'"
ok "nothing planned, nothing started" "tick 0; j '.schedule.plans == [] and .schedule.zone == \"Europe/Berlin\"' && ! sh 'ls /tmp/power.log'"
ok "unknown container refused" "plan $a container_restart nothing \$(in_min 5) $every | grep -q no_container"
ok "option instead of a name refused" "plan $a container_restart --help \$(in_min 5) $every | grep -q invalid"
ok "own command refused" "plan $a 'touch /tmp/pwned' '' \$(in_min 5) $every | grep -q invalid"
ok "past day refused" "plan $a shutdown '' 12:00 date=2026-01-01 | grep -q past"
clean; ok "saves plans" "plan $a container_restart web \$(in_min 5) $every | jq -e .ok && plan $b container_restart db \$(in_min 5) $every | jq -e .ok && j '(.schedule.plans | length) == 2 and .schedule.plans[0].next > now'"
clean; tick 3
ok "not too early" "! sh 'grep restart /tmp/docker.log'"
tick 6; tick 7; tick 8
ok "restarts once" "[[ \$(sh 'grep -c \"^restart -- web\" /tmp/docker.log') == 1 ]]"
ok "a stopped container stays stopped" "! sh 'grep \"restart -- db\" /tmp/docker.log' && j '.schedule.plans[] | select(.target == \"db\").last | .outcome == \"skipped\" and .reason == \"not_running\"'"
post -d "action=plan_remove&id=$a" >/dev/null; post -d "action=plan_remove&id=$b" >/dev/null; clean
sh 'echo restarting > /tmp/docker/web'; plan $a container_stop web "$(in_min 5)" "$every" >/dev/null; tick 6
ok "stops a container that keeps crashing" "sh 'grep \"^stop -- web\" /tmp/docker.log'"
post -d "action=plan_remove&id=$a" >/dev/null; sh 'echo running > /tmp/docker/web'; clean
short=$(printf 'web\n' | sha256sum | cut -c1-8)
sh "echo running > /tmp/docker/$short"; plan $a container_stop $short "$(in_min 5)" "$every" >/dev/null; sh "rm /tmp/docker/$short"; tick 6
ok "only the container with exactly this name" "! sh 'ls /tmp/docker.log' && j '.schedule.plans[0].last.reason == \"no_container\"'"
post -d "action=plan_remove&id=$a" >/dev/null
plan $a container_restart web "$(in_min 5)" "$every" >/dev/null; plan $c reboot '' "$(in_min 18)" "$every" >/dev/null
sh 'touch /tmp/slow'; tick 6 & sleep 4
ok "announces before a slow container" "sh 'grep -q $c /var/run/raidboard/schedule.json && ! grep -q done /var/run/raidboard/schedule.json'"
wait $!; sh 'rm /tmp/slow'
post -d "action=plan_remove&id=$a" >/dev/null; post -d "action=plan_remove&id=$c" >/dev/null; clean; clear_push
# The first tick has already entered a slow container when the next minute enters the warning window.
plan $a container_restart web "$(in_min 5)" "$every" >/dev/null; plan $c reboot '' "$(in_min 20)" "$every" >/dev/null
sh 'echo 20 > /tmp/slow'; tick 6 & pending=$!
ok "container already active before the announcement window" "sh 'for i in {1..40}; do grep -qs restart /tmp/docker.log && exit 0; sleep .1; done; exit 1' && ! sh 'grep -q $c /var/run/raidboard/schedule.json'"
tick 8; sleep 2
ok "later minute announces during the running container" "kill -0 $pending && sh 'grep -q $c /var/run/raidboard/schedule.json' && [[ \$(inside php /sim/phone.php read | grep -c '^A.*restarts at') == 1 ]]"
tick 9; tick 21
ok "no duplicate warning or parallel power/container action" "kill -0 $pending && ! sh 'ls /tmp/power.log' && [[ \$(sh 'grep -c restart /tmp/docker.log') == 1 ]] && [[ \$(inside php /sim/phone.php read | grep -c '^A.*restarts at') == 1 ]]"
wait "$pending"; sh 'rm /tmp/slow'; tick 21; tick 22
ok "power action runs once after the container finishes and warning interval passes" "[[ \$(sh 'cat /tmp/power.log') == '/sbin/reboot -n' ]]"
post -d "action=plan_remove&id=$a" >/dev/null; post -d "action=plan_remove&id=$c" >/dev/null; clean; clear_push
ok "shutdown planned" "plan $c shutdown '' \$(in_min 15) $every | jq -e .ok"
tick 0; ok "no message yet" "[[ -z \$(sh 'ls /tmp/push/*.json 2>/dev/null') ]]"
tick 3; tick 4; sleep 2
ok "announced once, on the phone too" "[[ \$(inside php /sim/phone.php read | grep -c '^A.*shuts down at') == 1 ]] && ! sh 'ls /tmp/power.log'"
tick 16; tick 17; tick 18
ok "shuts down once" "[[ \$(sh 'cat /tmp/power.log') == '/sbin/poweroff -n' ]]"
sh 'rm -rf /var/run/raidboard/schedule.json'; tick 17
ok "not again after a restart" "[[ \$(sh 'wc -l < /tmp/power.log') == 1 ]]"
post -d "action=plan_remove&id=$c" >/dev/null; clean
plan $c reboot '' "$(in_min 15)" "$every" >/dev/null; tick 16
ok "not without announcement" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"not_announced\"'"
post -d "action=plan_remove&id=$c" >/dev/null; plan $c reboot '' "$(in_min 15)" "$every" >/dev/null; tick 14; tick 15
ok "not right after the announcement" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"not_announced\"'"
plan $d reboot '' "$(in_min 15)" "date=$(sh 'date -d "+15 minutes" +%F')" >/dev/null; tick 3
ok "cancelled in time" "post -d 'action=plan_skip&id=$d&value=1' | jq -e .ok && tick 16; ! sh 'ls /tmp/power.log'"
post -d "action=plan_remove&id=$c" >/dev/null; post -d "action=plan_remove&id=$d" >/dev/null
plan $c reboot '' "$(in_min 15)" "$every" >/dev/null; tick 3; sh 'sed -i "s/^mdResyncPos=.*/mdResyncPos=\"5000\"/" /var/local/emhttp/var.ini'; tick 16
ok "not during a parity check" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"array_busy\"'"
sh 'sed -i "s/^mdResyncPos=.*/mdResyncPos=\"0\"/" /var/local/emhttp/var.ini'
post -d "action=plan_remove&id=$c" >/dev/null; plan $c reboot '' "$(in_min 15)" "$every" >/dev/null; tick 3
sleep 2; clear_push; sh 'mount --bind /boot/config /boot/config && mount -o remount,bind,ro /boot/config'; tick 16; tick 17; tick 18; sh 'umount /boot/config'; tick 19; sleep 2
ok "not if it cannot be noted on the boot drive" "! sh 'ls /tmp/power.log'"
ok "and only one message about it" "[[ \$(inside php /sim/phone.php read | grep -c '^A') == 1 ]]"
again() { post -d "action=plan_remove&id=$c" >/dev/null; plan $c reboot '' "$(in_min 15)" "$every" >/dev/null; tick 3; }
again; sh 'cd /boot/config/plugins/raidboard; cp settings.json /tmp/settings; echo junk > settings.json; rm -f /var/run/raidboard/copy-settings.json'; tick 17; collect
ok "damaged settings: nothing runs" "! sh 'ls /tmp/power.log' && j '.features.schedule.reason == \"damaged\" and .features.push.state == \"off\"'"
sh 'cp /tmp/settings /boot/config/plugins/raidboard/settings.json'; again; collect
sh 'echo junk > /boot/config/plugins/raidboard/settings.json'; tick 17; collect
ok "not with the copy in memory either" "! sh 'ls /tmp/power.log' && j '.features.schedule.reason == \"damaged\" and .features.push.state == \"ok\"'"
ok "saving a setting repairs the file" "post -d 'action=setting&name=schedule&value=1' | jq -e .ok && j '.features.schedule.state == \"ok\"' && sh 'cat /boot/config/plugins/raidboard/settings.json' | jq -e '.push and .schedule'"
clean; sh 'cp /tmp/settings /boot/config/plugins/raidboard/settings.json'; again
ok "switched off: nothing runs" "post -d 'action=setting&name=schedule&value=0' | jq -e .ok; tick 17; ! sh 'ls /tmp/power.log'"
post -d 'action=setting&name=schedule&value=1' >/dev/null; again
ok "damaged plans run nothing" "sh 'cp /boot/config/plugins/raidboard/schedule.json /tmp/s; sed -i s/reboot/format/ /boot/config/plugins/raidboard/schedule.json'; tick 17; collect; ! sh 'ls /tmp/power.log' && j '.features.schedule.reason == \"damaged\" and .features.push.state == \"ok\"'"
ok "the settings page offers a way out" "page | grep -q plan_reset && post -d action=plan_reset | jq -e .ok && j '.schedule.plans == []' && ! page | grep -q 'data-action=\"plan_reset'"
sh 'cp /tmp/s /boot/config/plugins/raidboard/schedule.json'; collect
ok "which leaves good plans alone" "post -d action=plan_reset | jq -e .ok && j '.schedule.plans | length == 1'"
post -d "action=plan_remove&id=$c" >/dev/null; clean; sleep 2; clear_push
plan "$a" container_stop web "$(in_min 5)" "$every" >/dev/null
plan "$c" reboot '' "$(in_min 15)" "$every" >/dev/null
tick 3
sh 'mount --bind /boot/config /boot/config && mount -o remount,bind,ro /boot/config'
tick 6
sh 'umount /boot/config'
schedule_state() { sh 'cat /var/run/raidboard/schedule.json'; }
snapshot() { sh 'sha256sum /var/run/raidboard/schedule.json /boot/config/plugins/raidboard/schedule.json'; }
ok "an announcement and a failed write are recorded" "schedule_state | jq -e '([.announced,.failed,.last] | map(length)) == [1,1,1]'"
original=$(snapshot)
ok "reset preserves all state for a healthy schedule" "post -d action=plan_reset | jq -e .ok && [[ \$(snapshot) == \"$original\" ]]"
ok "enabling an enabled plan also preserves state" "post -d action=plan_enable -d id=$c -d value=1 | jq -e .ok && [[ \$(snapshot) == \"$original\" ]]"
tick 8; tick 16
ok "no retry after storage failure and the announcement still counts" "! sh 'ls /tmp/docker.log' && [[ \$(sh 'cat /tmp/power.log') == '/sbin/reboot -n' ]]"
sh 'echo damaged > /boot/config/plugins/raidboard/schedule.json'
ok "reset of damaged plans clears only their state" "post -d action=plan_reset | jq -e .ok && schedule_state | jq -e '.announced==[] and .failed==[] and .last==[] and .power.time>0'"
clean
var=/var/local/emhttp/var.ini; sh "cp $var /tmp/var"
array() { clean; again; clean_power; sh "sed -i '$1' $var"; tick 17; collect; sh "cat /tmp/var > $var"; }
clean_power() { sh 'rm -f /tmp/power.log'; }
array '/^mdResyncPos=/d'; ok "not if the position of a check is missing" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"array_unknown\"'"
array 's/^mdResyncPos=.*/mdResyncPos=\"\"/'; ok "or empty" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"array_unknown\"'"
array '/^mdResync=/d'; ok "or it is unknown whether one runs" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"array_unknown\"'"
array 's/^mdResync=.*/mdResync=\"438960096\"/'; ok "not when a check has only just begun" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"array_busy\"'"
array 's/^mdResyncPos=.*/mdResyncPos=\"x\"/;s/^SYS_ARRAY_SLOTS=.*/SYS_ARRAY_SLOTS=\"0\"/'; ok "nor on a server with pools only if it makes no sense" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"array_unknown\"'"
array '/^mdResync/d;s/^SYS_ARRAY_SLOTS=.*/SYS_ARRAY_SLOTS=\"0\"/'; ok "without an array no word about one is needed" "[[ \$(sh 'cat /tmp/power.log') == '/sbin/reboot -n' ]]"
array 's/^nothing//'; ok "otherwise it restarts" "[[ \$(sh 'cat /tmp/power.log') == '/sbin/reboot -n' ]]"
post -d "action=plan_remove&id=$c" >/dev/null; clean; sleep 2; clear_push
script=/usr/local/emhttp/webGui/scripts/notify
sh "cp -p $script /tmp/notify; printf '#!/bin/bash\nsleep 4\nexec /tmp/notify \"\$@\"\n' > $script"
at=$(in_min 16); plan $c reboot '' "$at" "$every" >/dev/null; tick 3 & sleep 2; plan $c shutdown '' "$at" "$every" >/dev/null; wait $!; sh "cat /tmp/notify > $script"; tick 17; collect
ok "changed during the announcement: the old one does not count" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"not_announced\"'"
post -d "action=plan_remove&id=$c" >/dev/null; clean; sh "printf '#!/bin/bash\nsleep 4\nexec /tmp/notify \"\$@\"\n' > $script"
at=$(in_min 16); plan $c reboot '' "$at" "$every" >/dev/null; tick 3 & sleep 2; plan $c shutdown '' "$at" "$every" >/dev/null; wait $!; sh "cat /tmp/notify > $script"; tick 4; tick 17
ok "it is announced anew and then carried out" "[[ \$(sh 'cat /tmp/power.log') == '/sbin/poweroff -n' ]]"
post -d "action=plan_remove&id=$c" >/dev/null; clean; sleep 2; clear_push
plan $c reboot '' "$(in_min 15)" "$every" >/dev/null
sh "cp -p $script /tmp/notify; printf '#!/bin/bash\nexit 1\n' > $script"; tick 3
ok "a message that failed is no announcement" "! sh 'grep -q announced.*$c /var/run/raidboard/schedule.json'"
tick 16; sh "cat /tmp/notify > $script"
ok "and without one nothing restarts" "! sh 'ls /tmp/power.log' && j '.schedule.plans[0].last.reason == \"not_announced\"'"
post -d "action=plan_remove&id=$c" >/dev/null; plan $c reboot '' "$(in_min 16)" "$every" >/dev/null
sh "printf '#!/bin/bash\nexit 0\n' > $script"; tick 3
ok "nor is one that did not arrive in Unraid" "! sh 'grep -q announced.*$c /var/run/raidboard/schedule.json'"
sh "cat /tmp/notify > $script"; tick 4; tick 17
ok "the announcement is tried again" "[[ \$(sh 'cat /tmp/power.log') == '/sbin/reboot -n' ]]"
post -d "action=plan_remove&id=$c" >/dev/null; clean; sleep 2; clear_push
at=$(in_min 15); for i in $a $b $c; do plan $i reboot '' "$at" "$every" >/dev/null; done; tick 3; sleep 4
ok "several announcements at once all arrive" "[[ \$(inside php /sim/phone.php read | grep -c '^A.*restarts at') == 3 ]]"
tick 16; tick 17
ok "only one of them is carried out" "[[ \$(sh 'wc -l < /tmp/power.log') == 1 ]]"
for i in $a $b $c; do post -d "action=plan_remove&id=$i" >/dev/null; done
# two containers, the first one is slow. What is switched off meanwhile must not run any more.
two() { clean; sh 'echo running > /tmp/docker/web; echo exited > /tmp/docker/db'; plan $a container_restart web "$1" "$every" >/dev/null; plan $b container_start db "$1" "$every" >/dev/null; }
first_only() { sh 'grep -q "^restart -- web" /tmp/docker.log && ! grep -q "start -- db" /tmp/docker.log'; }
early() { sh "sed -i 's/\"created\":[0-9]*/\"created\":1/g' /boot/config/plugins/raidboard/schedule.json"; }
sh 'touch /tmp/slow'
two "$(in_min 5)"; tick 6 & sleep 4; post -d 'action=setting&name=schedule&value=0' >/dev/null; wait $!
ok "switched off during a slow container: the next one does not run" first_only
post -d 'action=setting&name=schedule&value=1' >/dev/null
two "$(in_min 5)"; tick 6 & sleep 4; post -d "action=plan_enable&id=$b&value=0" >/dev/null; wait $!
ok "the same for a single plan" first_only
two "$(in_min 3)"; early; tick 4 & sleep 4; post -d "action=plan_enable&id=$b&value=0" >/dev/null; post -d "action=plan_enable&id=$b&value=1" >/dev/null; wait $!
ok "switched off and on again: not the old time" first_only
at=$(in_min 3); two "$at"; early; tick 4 & sleep 4; plan $b container_start db "$at" "$every" >/dev/null; wait $!
ok "saved again with the same time: not the old time" first_only
sh 'rm /tmp/slow'
two "$(in_min 3)"; early; post -d 'action=setting&name=schedule&value=0' >/dev/null; post -d 'action=setting&name=schedule&value=1' >/dev/null; tick 4
ok "all switched off and on again: nothing is made up for" "! sh 'ls /tmp/docker.log' && j '[.schedule.plans[] | select(.enabled and .next > now)] | length == 2'"
two "$(in_min 3)"; early; tick 4
ok "otherwise both run" "sh 'grep -q \"^restart -- web\" /tmp/docker.log && grep -q \"^start -- db\" /tmp/docker.log'"
post -d "action=plan_remove&id=$a" >/dev/null; post -d "action=plan_remove&id=$b" >/dev/null; clean; sh 'echo exited > /tmp/docker/db'
plan "$a" container_restart web "$(in_min 5)" "$every" >/dev/null
sh 'touch /tmp/slow'
tick 6 & pending=$!
ok "previous revision is running" "sh 'for i in {1..40}; do grep -qs restart /tmp/docker.log && exit 0; sleep .1; done; exit 1'"
plan "$a" container_start db "$(in_min 30)" "$every" >/dev/null
wait "$pending"; sh 'rm /tmp/slow'
ok "completion belongs to the old plan only" "j '.schedule.plans[0] | .target == \"db\" and .last == null' && sh 'grep -qx exited /tmp/docker/db'"
post -d "action=plan_remove&id=$a" >/dev/null; clean
at=$(in_min 30)
post -d "action=plan_save&id=$c&job=reboot&target=&time=$at&$every&enabled=0" >/dev/null
ok "a plan can be saved switched off" "j '.schedule.plans[0].enabled == false'"
ok "a changed plan stays switched off" "plan $c shutdown '' \$at $every | jq -e .ok && j '.schedule.plans[0] | .action == \"shutdown\" and .enabled == false and .next == null'"
ok "unless the app says otherwise" "plan $c shutdown '' \$at '$every&enabled=1' | jq -e .ok && j '.schedule.plans[0].enabled'"
next=$(status | jq '.schedule.plans[0].next')
invalid_next() {
  local field
  for field in 'next=' 'next[]=1' 'next=invalid' 'next=1.5' 'next=-1' 'next=9223372036854775808'; do
    post -d "action=plan_skip&id=$c&value=1&$field" | jq -e '.error=="invalid"' || return 1
    j '.schedule.plans[0].skipped == false' || return 1
  done
}
ok "a malformed displayed time never bypasses the time check" invalid_next
ok "only the time that was shown is left out" "post -d 'action=plan_skip&id=$c&value=1&next=$((next - 86400))' | grep -q past && j '.schedule.plans[0].skipped == false'"
ok "and that one is" "post -d 'action=plan_skip&id=$c&value=1&next=$next' | jq -e .ok && j '.schedule.plans[0].skipped'"
ok "clients may still omit next" "post -d 'action=plan_skip&id=$c&value=0' | jq -e .ok && j '.schedule.plans[0].skipped == false'"
post -d "action=plan_remove&id=$c" >/dev/null
clean
plan "$a" container_stop web "$(in_min 5)" "$every" >/dev/null
post -d 'action=setting&name=schedule&value=0' >/dev/null
sh 'sed -i "s/\"schedule\":false/\"schedule\":null/" /boot/config/plugins/raidboard/settings.json'
tick 6; collect
ok "a null switch cannot turn a stopped schedule back on" "! sh 'ls /tmp/docker.log' && j '.features.schedule.reason == \"damaged\" and .schedule == null'"
ok "saving off repairs the switch" "post -d 'action=setting&name=schedule&value=0' | jq -e .ok && sh 'cat /boot/config/plugins/raidboard/settings.json' | jq -e '.schedule==false'"
post -d "action=plan_remove&id=$a" >/dev/null
post -d 'action=setting&name=schedule&value=1' >/dev/null
plan $a container_restart web "$(in_min 5)" "date=$(sh 'date -d "+5 minutes" +%F')" >/dev/null; tick 6
ok "a single plan that has run is switched on by a new day" "j '.schedule.plans[0].enabled == false' && plan $a container_restart web 12:00 date=\$(sh 'date -d \"+2 days\" +%F') | jq -e .ok && j '.schedule.plans[0].enabled'"
post -d "action=plan_remove&id=$a" >/dev/null
two "$(in_min 5)"; next=$(status | jq '.schedule.plans[1].next')
sh "faketime '+6 minutes' php -q /usr/local/emhttp/plugins/raidboard/scripts/collect"
ok "a late action is shown as the next one" "j '.schedule.plans[1].next == $next'"
post -d "action=plan_remove&id=$a" >/dev/null; post -d "action=plan_remove&id=$b" >/dev/null; clean; sh 'echo exited > /tmp/docker/db'
ok "too short for an announcement: refused" "plan $c reboot '' \$(in_min 10) date=\$(sh 'date -d \"+10 minutes\" +%F') | grep -q past"
plan $c reboot '' "$(in_min 15)" "$every" >/dev/null
sh 'cp /boot/config/plugins/dynamix/dynamix.cfg /tmp/cfg; sed -i "s/^warning=.*/warning=\"0\"/" /boot/config/plugins/dynamix/dynamix.cfg'
ok "says so when nobody sees the announcement" "page | grep -q 'nobody sees the announcement'"
sh 'cp /tmp/cfg /boot/config/plugins/dynamix/dynamix.cfg'
ok "and only then" "! page | grep -q 'nobody sees the announcement'"
ok "plans on the settings page" "page | grep -q 'plan_skip'"
post -d "action=plan_remove&id=$c" >/dev/null; clear_push

echo "== pages"
ok "own symbol" "curl -s -b $cj $url/plugins/raidboard/images/raidboard.png | file - | grep -q 'PNG image' && page | grep -q icons/raidboard.png"
ok "tile on the dashboard" "dash | grep -q 'tile-header-main\">Raidboard'"
ok "link to the app" "page | grep -q 'https://github.com/phil1998n/Raidboard\"'"
ok "settings page" "page | grep -q raidboard-result"
phone A 'Pixel <script>alert(1)</script>' >/dev/null
ok "names cannot add code to the page" "page | grep -q 'Pixel &lt;script&gt;' && ! page | grep -q 'Pixel <script>'"
sh 'cp /boot/config/plugins/raidboard/devices.json /tmp/d; echo "{broken" > /boot/config/plugins/raidboard/devices.json'
ok "damaged file: dashboard stays complete" "[[ \$(dash | grep -c 'tile-header-main') -gt 5 ]]"
ok "damaged file: other functions go on" "collect; j '.features.push.reason == \"damaged\" and .features.smart.state == \"ok\"'"
ok "damaged file: is not overwritten" "phone D x | grep -q damaged && sh 'grep -q broken /boot/config/plugins/raidboard/devices.json'"
plan $c reboot '' "$(in_min 30)" "$every" >/dev/null
sh 'cp /boot/config/plugins/raidboard/vapid.json /tmp/vapid; cp /boot/config/plugins/raidboard/schedule.json /tmp/schedule-before-reset'
ok "damaged devices: web page still shows plans and switches, and offers confirmed reset" "page | grep -q 'data-action=\"plan_enable\"' && page | grep -q 'data-action=\"setting\"' && page | grep -q 'data-action=\"push_reset\"' && page | grep -Fq 'window.confirm(config.confirm[action])'"
ok "reset requires explicit confirmation" "post -d action=push_reset | jq -e '.error == \"invalid\"' && sh 'grep -q broken /boot/config/plugins/raidboard/devices.json'"
ok "confirmed device reset preserves key and schedule" "post -d 'action=push_reset&confirm=1' | jq -e .ok && j '.push.devices == [] and (.schedule.plans | length) == 1' && sh 'cmp /tmp/vapid /boot/config/plugins/raidboard/vapid.json && cmp /tmp/schedule-before-reset /boot/config/plugins/raidboard/schedule.json'"
sh 'cp /tmp/d /boot/config/plugins/raidboard/devices.json; echo "{broken" > /boot/config/plugins/raidboard/vapid.json'
ok "damaged VAPID: web page still shows plans and recovery" "page | grep -q 'data-action=\"plan_enable\"' && page | grep -q 'data-action=\"push_reset\"'"
ok "confirmed VAPID reset replaces key and clears phones, not plans" "post -d 'action=push_reset&confirm=1' | jq -e .ok && j '.push.devices == [] and (.push.key | length) == 87 and (.schedule.plans | length) == 1' && sh '! cmp -s /tmp/vapid /boot/config/plugins/raidboard/vapid.json && cmp /tmp/schedule-before-reset /boot/config/plugins/raidboard/schedule.json'"
# Restore the synthetic fixtures for the subsequent plugin update/removal tests.
sh 'cp /tmp/vapid /boot/config/plugins/raidboard/vapid.json; cp /tmp/d /boot/config/plugins/raidboard/devices.json'; post -d "action=plan_remove&id=$c" >/dev/null
sh 'cp /usr/local/emhttp/plugins/raidboard/include/View.php /tmp/View.php; echo "<?php this is no code" > /usr/local/emhttp/plugins/raidboard/include/View.php'
ok "broken code: dashboard stays complete" "[[ \$(dash | grep -c 'tile-header-main') -gt 5 ]]"
sh 'cp /tmp/View.php /usr/local/emhttp/plugins/raidboard/include/View.php; mv /var/local/emhttp /var/local/away; mkdir /var/local/emhttp'; collect
ok "all of Unraid's files missing: still a valid status file" "j '.features.smart.state == \"unavailable\"'"
sh 'rmdir /var/local/emhttp; mv /var/local/away /var/local/emhttp'

echo "== update, start, remove"
ok "looks for updates in this repository" "sh 'plugin pluginURL /boot/config/plugins/raidboard.plg' | grep -qx 'https://raw.githubusercontent.com/phil1998n/Raidboard_plugin/main/raidboard.plg'"
# Unraid fetches the new version from the address. For the test that is a small web server in the replica.
own() { sed "/^<PLUGIN/{s/version=\"[0-9.a-z]*\"/version=\"$1\"/;s#pluginURL=\"[^\"]*\"#pluginURL=\"http://127.0.0.1:9999/raidboard.plg\"#}" "$plg"; }
offer() { docker cp -q "$1" "$n:/tmp/web/raidboard.plg"; inside plugin check raidboard.plg; }
own 2026.01.01 > /tmp/old-$v.plg; own 2027.01.01 > /tmp/new-$v.plg
own 2027.01.02 | sed 's/Raidboard notification agent/Raidboard notification AGENT/' > /tmp/bad-$v.plg
sh 'mkdir -p /tmp/web'; docker exec -d "$n" php -S 127.0.0.1:9999 -t /tmp/web; sleep 1
docker cp -q /tmp/old-$v.plg "$n:/boot/config/plugins/raidboard.plg"
ok "finds an update" "offer /tmp/new-$v.plg | grep -qx 2027.01.01"
# as left behind by 2026.12.24a under another name, next to a plugin of someone else
sh 'cd /boot/config/plugins; cp raidboard.plg raidboard-2026.12.24a.plg; sed "s/^<PLUGIN name=\"raidboard\"/<PLUGIN name=\"other\"/" raidboard.plg > other.plg; for p in other raidboard-2026.12.24a; do ln -sf /boot/config/plugins/$p.plg /var/log/plugins/$p.plg; done'
ok "update" "inside plugin update raidboard.plg | grep -q 'raidboard.plg updated'"
sleep 3
ok "a second entry of its own is gone, other plugins stay" "[[ \$(sh 'cd /var/log/plugins; ls | grep -e raidboard -e other; ls /boot/config/plugins/*.plg | grep -e raidboard -e other' | xargs) == 'other.plg raidboard.plg /boot/config/plugins/other.plg /boot/config/plugins/raidboard.plg' ]]"
sh 'rm -f /boot/config/plugins/other.plg /var/log/plugins/other.plg'
ok "the schedule is still active" "sh 'grep -q raidboard/scripts/collect /etc/cron.d/root'"
ok "phones survive the update" "sh 'cat /boot/config/plugins/raidboard/devices.json' | jq -e 'length == 2'"
offer /tmp/bad-$v.plg > /tmp/check-$v.log
ok "manipulated file is refused and the old version stays" "! inside plugin update raidboard.plg > /tmp/bad-$v.log; grep -q 'a file is damaged' /tmp/bad-$v.log && sh 'test -f /usr/local/emhttp/plugins/raidboard/VERSION && grep -q \"notification agent\" /usr/local/emhttp/plugins/raidboard/scripts/agent.sh'"
docker cp -q "$plg" "$n:/boot/config/plugins/raidboard.plg"
sh 'rm -rf /usr/local/emhttp/plugins/raidboard /var/log/plugins/raidboard.plg /var/run/raidboard /var/log/raidboard* /etc/cron.d/root'
ok "safe mode: agent without plugin does nothing" "notify \"-e E -s S7 -d D -i alert\""
ok "installs again at server start" "inside plugin install /boot/config/plugins/raidboard.plg | grep -q installed"
sleep 4
ok "phones and schedule are back" "j '(.push.devices | length) == 2' && sh 'grep -q raidboard /etc/cron.d/root'"
sh 'rm -f /boot/config/plugins/{old,same,future}.plg /var/log/plugins/{old,same,future,missing}.plg /boot/config/plugins/dynamix/dynamix.cfg; rm -f /usr/local/bin/{smartctl,hdparm,sdparm,nvme}'
plan $a container_restart web "$(in_min 5)" "$every" >/dev/null; sh 'echo 40 > /tmp/slow; rm -f /tmp/docker.log'; tick 6 & sleep 4
ok "a planned action is running" "sh 'grep -q restart /tmp/docker.log && pgrep -f [r]aidboard/scripts/plans'"
ok "removes itself" "inside plugin remove raidboard.plg | grep -q 'raidboard.plg removed'"
ok "and ends what was still running" "! sh 'pgrep -f ^php.*raidboard/scripts'"; wait
ok "and leaves nothing behind" "! sh 'find / -xdev -iname \"*raidboard*\" -not -path \"/proc/*\" -not -path \"/tmp/*\" -not -path \"/boot/config/plugins-removed/*\" | grep .' && ! sh 'grep -s raidboard /etc/cron.d/root'"
ok "Unraid is unchanged" "sh 'sha256sum --quiet -c /tmp/before'"

# Pause a single authenticated save before it has taken the config lock.
remove_during_save() {
  inside plugin install /tmp/raidboard.plg | grep -q 'raidboard.plg installed' || return 1
  sleep 3
  sh 'sed -i "2i touch /tmp/inspecting; for i in {1..100}; do test -f /tmp/release && break; sleep .1; done" /usr/bin/docker'
  plan "$a" container_stop web "$(in_min 30)" "$every" > "/tmp/save-$v" &
  local pending=$!
  sh 'for i in {1..50}; do test -f /tmp/inspecting && exit 0; sleep .1; done; exit 1' || return 1
  inside plugin remove raidboard.plg > "/tmp/remove-$v" &
  local removing=$!
  sh 'for i in {1..50}; do test -f /var/run/raidboard/removing && exit 0; sleep .1; done; exit 1' || return 1
  inside touch /tmp/release
  wait "$pending" && wait "$removing" &&
    grep -q 'raidboard.plg removed' "/tmp/remove-$v" && jq -e '.error=="busy"' "/tmp/save-$v" &&
    sh 'test ! -e /boot/config/plugins/raidboard && test ! -e /var/run/raidboard && test ! -e /var/log/raidboard.json && test ! -e /var/log/raidboard'
}
ok "removal drains an in-flight save before deleting state" remove_during_save
ok "a fresh install has no inherited plans" "inside plugin install /tmp/raidboard.plg | grep -q 'raidboard.plg installed' && sleep 3 && j '.schedule.plans == []' && inside plugin remove raidboard.plg"
echo "== own entries in the PHP log"; sh 'grep -i raidboard /var/log/phplog | grep -v "sim/" | cut -c1-220 | sort | uniq -c | head' 
exit $failed
