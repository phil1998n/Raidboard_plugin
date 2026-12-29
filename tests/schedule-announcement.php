<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Run in a fresh disposable PHP Linux container only, with RAIDBOARD_TEST_SANDBOX=1 and no network.
declare(strict_types=1);

namespace Raidboard;

require __DIR__ . '/../src/include/Schedule.php';

// The plugin uses absolute Unraid paths. All OS commands below are synthetic in this isolated container.
if (getenv('RAIDBOARD_TEST_SANDBOX') !== '1' || !is_file('/.dockerenv') || file_exists('/etc/unraid-version') || file_exists(CONFIG_DIR)
    || file_exists(EMHTTP_STATE) || file_exists(RUN_DIR) || file_exists('/usr/local/bin/docker')
    || file_exists('/usr/local/emhttp/webGui/scripts/notify')) {
    fwrite(STDERR, "A fresh, disposable test container is required.\n");
    exit(2);
}
$failed = 0;
function checkAnnouncement(string $name, bool $ok): void
{
    global $failed;
    echo $ok ? 'ok      ' : 'FAILED  ', $name, "\n";
    $failed += $ok ? 0 : 1;
}
function mockCommand(string $path, string $text): void
{
    if (!is_dir(dirname($path))) {
        ensureDir(dirname($path));
    }
    // Do not follow a distribution symlink when replacing a command inside the disposable container.
    if (is_link($path)) {
        unlink($path);
    }
    file_put_contents($path, "#!/bin/sh\n" . $text . "\n");
    chmod($path, 0755);
}
$dir = '/tmp/rb-announcement-fixture';
ensureDir($dir . '/notifications/archive');
ensureDir(CONFIG_DIR);
ensureDir(EMHTTP_STATE);
ensureDir(RUN_DIR);
file_put_contents(RUN_DIR . '/installed', 'fixture');
file_put_contents(EMHTTP_STATE . '/var.ini', "timeZone=\"UTC\"\nfsState=\"Started\"\nSYS_ARRAY_SLOTS=\"0\"\n");
ensureDir(dirname(DYNAMIX_CFG));
file_put_contents(DYNAMIX_CFG, "[notify]\npath=\"$dir/notifications\"\nwarning=\"1\"\n");
store('settings.json', SWITCHES);
mockCommand('/usr/local/bin/docker', <<<'SH'
if [ "$1" = container ]; then
    printf '%064d running /web\n' 0
else
    echo "$1" >> /tmp/rb-announcement-fixture/docker.log
    for i in $(seq 1 200); do
        if [ -f /tmp/rb-announcement-fixture/release ]; then exit 0; fi
        sleep .1
    done
    exit 1
fi
SH);
foreach (['/sbin/reboot', '/sbin/poweroff'] as $path) {
    mockCommand($path, 'echo "$0 $*" >> /tmp/rb-announcement-fixture/power.log');
}
mockCommand('/usr/local/emhttp/webGui/scripts/notify', <<<'SH'
while [ $# -gt 1 ]; do
    case "$1" in
        -e) event=$2 ;;
        -s) subject=$2 ;;
        -d) description=$2 ;;
        -i) importance=$2 ;;
    esac
    shift 2
done
# A successful exit can still mean that the real announcement was never stored.
if [ -f /tmp/rb-announcement-fixture/wrong ]; then subject='Not carried out: a different plan'; fi
printf 'event="%s"\nsubject="%s"\ndescription="%s"\nimportance="%s"\n' "$event" "$subject" "$description" "$importance" \
    > "/tmp/rb-announcement-fixture/notifications/archive/Raidboard-$(date +%s%N)-$$.notify"
SH);
$job = fn (string $action, int $at, string $target): array => [
    'action' => $action, 'target' => $target, 'time' => gmdate('H:i', $at), 'date' => gmdate('Y-m-d', $at), 'days' => null,
    'enabled' => true, 'created' => 1, 'done' => '', 'skip' => '',
];
$now = intdiv(time(), 60) * 60;
$container = 'aaaaaaaaaaaaaaa1';
$power = 'aaaaaaaaaaaaaaa2';
$powerAt = $now + 14 * 60;
store('schedule.json', [$container => $job('container_restart', $now, 'web'), $power => $job('reboot', $powerAt, '')]);
$code = 'require ' . var_export(__DIR__ . '/../src/include/Schedule.php', true) . ';\\Raidboard\\Schedule::tick(' . $now . ', 3600);';
$running = proc_open([PHP_BINARY, '-r', $code], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
$waitFor = function (string $path): bool {
    for ($i = 0; $i < 100; $i++) {
        clearstatcache(true, $path);
        if (is_file($path)) {
            return true;
        }
        usleep(50000);
    }
    return false;
};
$state = fn (): array => readJson(RUN_DIR . '/schedule.json') ?? [];
$notices = fn (): int => count(glob("$dir/notifications/archive/*.notify") ?: []);
$started = $waitFor("$dir/docker.log");
checkAnnouncement('container action really started and is still running', $started && proc_get_status($running)['running']);
checkAnnouncement('no announcement outside the notice window', $notices() === 0);
Schedule::tick($now + 120, 3600); // 12 minutes before reboot: the earlier tick is still inside docker restart
checkAnnouncement('another tick announces while the previous container remains running', proc_get_status($running)['running']
    && $notices() === 1 && isset($state()['announced'][$power]));
Schedule::tick($now + 180, 3600);
checkAnnouncement('the notice is not sent a second time', $notices() === 1);
Schedule::tick($powerAt, 3600);
checkAnnouncement('no parallel container or power action and no premature completion', file("$dir/docker.log") === ["restart\n"]
    && !is_file("$dir/power.log") && Schedule::jobs()[$power]['done'] === '');
file_put_contents("$dir/release", 'done');
proc_close($running);
Schedule::tick($powerAt + 60, 3600);
checkAnnouncement('power action can run only after the container finished and the full notice interval elapsed',
    is_file("$dir/power.log") && file("$dir/power.log") === ["/sbin/reboot -n\n"]);
Schedule::tick($powerAt + 120, 3600);
checkAnnouncement('the same power action cannot run a second time', is_file("$dir/power.log") && count(file("$dir/power.log")) === 1);

// An unrelated archived notification must never satisfy the safety requirement for a power action.
writeJson(RUN_DIR . '/schedule.json', []);
if (is_file("$dir/power.log")) {
    unlink("$dir/power.log");
}
file_put_contents("$dir/wrong", 'simulate unrelated notification');
$powerAt += 60 * 60;
store('schedule.json', [$power => $job('shutdown', $powerAt, '')]);
Schedule::tick($powerAt - 12 * 60, 3600);
checkAnnouncement('a different archive message is not accepted as a shutdown announcement', !isset($state()['announced'][$power]));
Schedule::tick($powerAt, 3600);
checkAnnouncement('a shutdown without its own valid announcement is not carried out', !is_file("$dir/power.log")
    && ($state()['last'][$power]['reason'] ?? '') === 'not_announced');
exit($failed ? 1 : 0);
