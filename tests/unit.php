<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Tests that need no Unraid. Run: php tests/unit.php
declare(strict_types=1);

namespace Raidboard;

require __DIR__ . '/../src/include/Collector.php';

$failed = 0;
@unlink(RUN_DIR . '/sensors.json'); // from an earlier run
function check(string $name, bool $ok): void
{
    global $failed;
    echo $ok ? 'ok      ' : 'FAILED  ', $name, "\n";
    $failed += $ok ? 0 : 1;
}
function refuses(callable $work, string $reason = 'invalid'): bool
{
    try {
        $work();
    } catch (Failure $e) {
        return $e->reason === $reason;
    }
    return false;
}

// The example of RFC 8291, section 5 and appendix A
$d = WebPush::decode(...);
$senderPrivate = $d('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw');
$senderPublic = $d('BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8');
$der = hex2bin('30770201010420') . $senderPrivate . hex2bin('a00a06082a8648ce3d030107a144034200') . $senderPublic;
$sender = openssl_pkey_get_private(
    "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n"
);
$receiver = $d('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4');
$auth = $d('BTBZMqHH6r4Tts7J_aSIgg');
check('RFC 8291 example', WebPush::encode(WebPush::encrypt(
    'When I grow up, I want to be a watermelon', $receiver, $auth, $d('DGv6ra1nlYgDCS1FRnbzlw'), $sender, false
)) === 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN');
check('same block size for short texts', strlen(WebPush::encrypt('a', $receiver, $auth)) === strlen(WebPush::encrypt(str_repeat('a', 250), $receiver, $auth)));
check('largest message fits into 4096 bytes', strlen(WebPush::encrypt(str_repeat('a', WebPush::MAX_PLAINTEXT), $receiver, $auth)) <= 4096);
check('too long message', refuses(fn () => WebPush::encrypt(str_repeat('a', 3001), $receiver, $auth)));
$offCurve = $receiver;
$offCurve[64] = chr(ord($offCurve[64]) ^ 1);
check('point outside the curve', refuses(fn () => WebPush::publicKey($offCurve)));

$signaturesOk = true;
$vapid = WebPush::createKey();
for ($i = 0; $i < 600; $i++) { // often enough to meet numbers with leading zeros
    preg_match('/t=(.+)\.(.+), k=(.+)$/', WebPush::authorization('https://fcm.googleapis.com/x', $vapid), $m);
    $raw = $d($m[2]);
    $int = function (string $n): string {
        $n = ltrim($n, "\0");
        $n = ord($n[0]) > 127 ? "\0$n" : $n;
        return "\x02" . chr(strlen($n)) . $n;
    };
    $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
    $signaturesOk = $signaturesOk && strlen($raw) === 64
        && openssl_verify($m[1], "\x30" . chr(strlen($seq)) . $seq, WebPush::publicKey($d($m[3])), OPENSSL_ALGO_SHA256) === 1;
}
check('600 signatures', $signaturesOk);

foreach ([
    'http://fcm.googleapis.com/fcm/send/a', 'https://fcm.googleapis.com.evil.org/a', 'https://evil.org/fcm.googleapis.com',
    'https://a@fcm.googleapis.com/a', 'https://fcm.googleapis.com:8443/a', 'https://127.0.0.1/a', 'https://fcm.googleapis.com',
    "https://fcm.googleapis.com/a\r\nX: 1", "https://fcm.googleapis.com/a\n", 'https://fcm.googleapis.com/a#b',
    'https://FCM.googleapis.com/a', 'file:///etc/passwd', 'https://fcm.googleapis.com/' . str_repeat('a', 1100), '',
] as $bad) {
    check('endpoint refused: ' . substr(json_encode($bad), 0, 60), refuses(fn () => WebPush::checkEndpoint($bad)));
}
check('endpoint accepted', WebPush::checkEndpoint('https://fcm.googleapis.com/fcm/send/abc:DEF-1_2') !== '');
check('plain text', plainText("a\0b\r\n\tc\u{202e}d\xff", 40) !== '' && !preg_match('/[\x00-\x1f\x{202e}]/u', plainText("a\0b\r\nc\u{202e}d\xff", 40)));
check('text is cut', mb_strlen(plainText(str_repeat('ü', 99), 40)) === 40);

$huge = ['event' => str_repeat('"', 80), 'subject' => str_repeat('😀', 160), 'text' => str_repeat('😀', 300), 'more' => str_repeat('"', 300)];
check('huge message is shortened', strlen(Push::fit($huge)) <= WebPush::MAX_PLAINTEXT && json_decode(Push::fit($huge), true)['event'] === $huge['event']);

$ata = Collector::parseSmart(file_get_contents(__DIR__ . '/data/ata.txt'));
check('ATA', $ata['health'] === 'ok' && count($ata['attributes']) === 7 && $ata['attributes'][1]['raw'] === '3'
    && $ata['attributes'][3]['failed'] === 'past' && $ata['attributes'][4]['raw'] === '34' && $ata['attributes'][6]['failed'] === 'now');
$nvme = Collector::parseSmart(file_get_contents(__DIR__ . '/data/nvme.txt'));
check('NVMe', $nvme['health'] === 'ok' && $nvme['nvme']['percentageUsed'] === '4' && $nvme['nvme']['powerOnHours'] === '12345'
    && $nvme['nvme']['mediaErrors'] === '0' && $nvme['nvme']['criticalWarning'] === '0x00');
check('no serial number', !str_contains(json_encode([$ata, $nvme]), 'SECRET'));
check('SAS', Collector::parseSmart("SMART Health Status: OK\n")['health'] === 'ok');
check('failed disk', Collector::parseSmart("SMART overall-health self-assessment test result: FAILED!\n")['health'] === 'failed');
check('sleeping disk', Collector::parseSmart("smartctl 7.5\n\nDevice is in STANDBY mode, exit(2)\n") === null);
check('garbage', Collector::parseSmart(random_bytes(5000)) === null);

// Fans, graphics cards, processor: a small copy of what the kernel shows
$sys = sys_get_temp_dir() . '/raidboard-' . bin2hex(random_bytes(4));
$put = function (string $path, string $text) use ($sys): void {
    @mkdir(dirname("$sys/$path"), 0700, true);
    file_put_contents("$sys/$path", "$text\n");
};
$put('class/hwmon/hwmon0/name', 'coretemp');
$put('class/hwmon/hwmon0/temp1_input', '56400');
$put('class/hwmon/hwmon0/temp2_input', '61000');
$put('class/hwmon/hwmon1/name', 'it8686');
$put('class/hwmon/hwmon1/temp1_input', '99000');
$put('class/hwmon/hwmon1/fan1_input', '1234');
$put('class/hwmon/hwmon1/fan2_input', '0');
$put('class/hwmon/hwmon1/fan3_input', '800');
$put('class/hwmon/hwmon1/fan3_label', "Rear <b>\x07");
$put('class/hwmon/hwmon1/fan4_input', 'garbage');
check('processor temperature', Sensors::cpuTemperature($sys) === 61.0);
$seen = [];
check('fans, without empty connectors', Sensors::fans($sys, $seen) === [['name' => 'it8686 1', 'rpm' => 1234], ['name' => 'Rear <b>', 'rpm' => 800]]);
$put('class/hwmon/hwmon1/fan1_input', '0');
check('a fan that stops stays visible', Sensors::fans($sys, $seen)[0] === ['name' => 'it8686 1', 'rpm' => 0]);
check('nothing there', Sensors::cpuTemperature('/nowhere') === null && Sensors::zfs('/nowhere') === null && Sensors::gpus('/nowhere', '/nowhere') === []);
$gpus = Sensors::parseNvidia("NVIDIA GeForce RTX 3060, 17, 512, 12288, 45, 30, 25.31\nQuadro, [N/A], [Not Supported], 2048, 40, [N/A], [N/A]\nbroken\n");
check('NVIDIA', count($gpus) === 2 && $gpus[0]['load'] === 17 && $gpus[0]['memoryTotal'] === 12288 * 1048576 && $gpus[0]['power'] === 25.31
    && $gpus[1]['load'] === null && $gpus[1]['memoryUsed'] === null && $gpus[1]['temperature'] === 40);
check('busy share', Sensors::share([1000, 0, null], 1000 + 225000, 300000) === 25 && Sensors::share(null, 1, 1) === null && Sensors::share([5000, 0, null], 10, 300000) === null);
foreach (['card0' => 'amdgpu', 'card1' => 'i915', 'card2' => 'amdgpu', 'card3' => 'vfio-pci'] as $card => $driver) {
    $put("devices/$card/power/runtime_status", $card === 'card2' ? 'suspended' : 'active');
    $put("class/drm/$card/x", '');
    symlink("$sys/devices/$card", "$sys/class/drm/$card/device");
    symlink("/drivers/$driver", "$sys/devices/$card/driver");
}
mkdir("$sys/class/drm/card0-HDMI-A-1");
$put('devices/card0/gpu_busy_percent', '42');
$put('devices/card0/mem_info_vram_used', '1073741824');
$put('devices/card0/hwmon/hwmon5/temp1_input', '48000');
$put('devices/card0/hwmon/hwmon5/power1_average', '30500000');
$put('devices/card0/hwmon/hwmon5/fan1_input', '1100');
$put('devices/card2/gpu_busy_percent', '99');
$put('class/drm/card1/gt/gt0/rc6_residency_ms', '1000');
$gpus = Sensors::gpus($sys, $sys);
check('AMD', $gpus[0]['load'] === 42 && $gpus[0]['temperature'] === 48 && $gpus[0]['power'] === 30.5 && $gpus[0]['fanRpm'] === 1100 && !$gpus[0]['asleep']);
check('Intel, first run without a load', $gpus[1]['name'] === 'i915' && $gpus[1]['load'] === null);
check('a sleeping card is left alone, one of a virtual machine is not shown', count($gpus) === 3 && $gpus[2]['asleep'] && $gpus[2]['load'] === null);
$put('spl/kstat/zfs/tank/state', 'ONLINE');
$put('spl/kstat/zfs/arcstats', "13 1 0x01 123\nname type data\nhits 4 900\nmisses 4 100\nc_max 4 8589934592\nsize 4 4294967296");
$zfs = Sensors::zfs($sys);
check('ZFS without its programs', $zfs['pools'][0]['state'] === 'ONLINE' && $zfs['pools'][0]['size'] === null && $zfs['cache'] === ['size' => 4294967296, 'max' => 8589934592, 'hitPercent' => 90.0]);
check('ZFS sizes', Sensors::parsePoolList("tank\t1000\t400\t600\t7%\nnew\t1000\t0\t1000\t-\n") === [
    'tank' => ['size' => 1000, 'used' => 400, 'free' => 600, 'fragmentation' => 7], 'new' => ['size' => 1000, 'used' => 0, 'free' => 1000, 'fragmentation' => null],
]);
$pools = Sensors::parsePoolStatus(file_get_contents(__DIR__ . '/data/zpool.txt'));
check('ZFS healthy pool', $pools['cache']['scan']['state'] === 'done' && $pools['cache']['scan']['errors'] === 0 && $pools['cache']['scan']['time'] > 1700000000
    && $pools['cache']['faulty'] === 0 && $pools['cache']['errors'] === 'none');
check('ZFS damaged pool', $pools['tank']['scan'] === ['type' => 'resilver', 'state' => 'running', 'percent' => 26.51, 'errors' => null, 'time' => strtotime('2026-12-20 10:00:00')]
    && $pools['tank']['faulty'] === 1 && $pools['tank']['errors'] === 'data');
check('ZFS pool without a scrub', $pools['fresh']['scan'] === null && $pools['fresh']['errors'] === 'devices');
check('ZFS no serial number', !str_contains(json_encode($pools), 'SERIAL'));
exec('rm -r ' . escapeshellarg($sys));

// History
$empty = ['tiers' => array_map(fn (): array => ['end' => 0, 'series' => []], History::TIERS), 'saved' => 0, 'behind' => 0];
$data = $empty;
$t0 = intdiv(1798000000, 10800) * 10800;
for ($i = 0; $i < 36; $i++) { // three hours, processor rising from 0 to 35
    $data = History::add($data, ['cpu' => $i, 'temp:disk1' => $i === 7 ? 50 : 30], $t0 + $i * 300);
}
$last = fn (array $data, string $tier, string $key, int $back = 1) => $data['tiers'][$tier]['series'][$key][History::TIERS[$tier][1] - $back];
check('history day', $last($data, 'day', 'cpu') === 35 && $last($data, 'day', 'cpu', 36) === 0 && $last($data, 'day', 'cpu', 37) === null);
check('history week holds averages', $last($data, 'week', 'cpu') === 32.5 && $last($data, 'week', 'cpu', 6) === 2.5);
check('history of eight weeks', $last($data, 'weeks', 'cpu') === 17.5 && $last($data, 'weeks', 'temp:disk1') === 50);
$gap = History::add($data, ['cpu' => 1], $t0 + 36 * 300 + 7200);
check('history shows gaps', $last($gap, 'day', 'cpu') === 1 && $last($gap, 'day', 'cpu', 2) === null && $last($gap, 'day', 'cpu', 26) === 35);
$back = $data;
for ($i = 0; $i < 11; $i++) {
    $back = History::add($back, ['cpu' => 99], 1000000 + $i * 300);
}
check('history: a wrong clock for a moment does no harm', $back['tiers'] === $data['tiers']);
check('history: afterwards it goes on', $last(History::add($back, ['cpu' => 5], $t0 + 36 * 300), 'day', 'cpu', 2) === 35);
$future = History::add($data, ['cpu' => 7], $t0 + 400 * 86400);
for ($i = 0; $i < 12; $i++) {
    $future = History::add($future, ['cpu' => 8], $t0 + 40 * 300);
}
check('history: a clock that was ahead does not stop it', $last($future, 'day', 'cpu') === 8);
$many = History::add($empty, array_fill_keys(array_map(fn (int $i): string => "temp:d$i", range(1, 200)), 1), $t0);
check('history has a limit', count($many['tiers']['day']['series']) === 60 && count($many['tiers']['weeks']['series']) === 60);
check('processor load', History::cpuLoad([10, 0, 10, 80, 0, 0, 0, 0, 0, 0], [35, 0, 35, 130, 0, 0, 0, 0, 0, 0]) === 50.0 && History::cpuLoad(null, [1, 2, 3, 4, 5]) === null);

// Programs
$timed = function (array $command, int $seconds, ?string $expected, float $most): bool {
    $start = microtime(true);
    return run($command, $seconds) === $expected && microtime(true) - $start < $most;
};
check('run: output', $timed(['printf', 'a b'], 5, 'a b', 2) && $timed(['false'], 5, null, 2) && $timed(['no-such-program'], 5, null, 2));
check('run: long output is cut', strlen((string)run(['head', '-c', '3000000', '/dev/zero'], 10)) === 262144);
check('run: time limit', $timed(['sleep', '30'], 1, null, 3) && $timed(['sh', '-c', 'trap "" TERM; sleep 30; sleep 30'], 1, null, 5));
check('run: does not wait for others that keep the output open', $timed(['sh', '-c', 'sleep 30 & echo x'], 2, "x\n", 2));
ensureDir(RUN_DIR);
file_put_contents(RUN_DIR . '/stuck-true', getmypid() . ' ' . processStart(getmypid()));
check('run: no second one while the last still hangs', run(['true'], 5) === null);
file_put_contents(RUN_DIR . '/stuck-true', getmypid() . ' 1');
check('run: again once it has gone', run(['true'], 5) === '' && !is_file(RUN_DIR . '/stuck-true'));

// A missing file is normal only on first use. A missing or malformed switch is not.
check('schedule defaults on first use', scheduleSwitch(null));
check('schedule boolean', scheduleSwitch(['schedule' => true]) && !scheduleSwitch(['schedule' => false]));
foreach ([[], ['schedule' => null], ['schedule' => 'true'], ['schedule' => 1], ['schedule' => []]] as $bad) {
    check('damaged schedule switch ' . json_encode($bad), refuses(fn () => scheduleSwitch($bad), 'damaged'));
}

// Planned times
$berlin = new \DateTimeZone('Europe/Berlin');
$plan = fn (string $time, ?array $days, ?string $date = null, string $done = '', int $created = 0): array =>
    ['time' => $time, 'days' => $days, 'date' => $date, 'done' => $done, 'created' => $created, 'action' => 'reboot', 'target' => '', 'enabled' => true, 'skip' => ''];
$at = fn (string $text): \DateTimeImmutable => new \DateTimeImmutable($text, $berlin);
$next = fn (array $job, string $from): ?string => Schedule::next($job, $at($from))?->format('Y-m-d H:i');
check('plan: later today', $next($plan('23:00', [3]), '2026-12-23 22:00') === '2026-12-23 23:00');
check('plan: next week', $next($plan('23:00', [3]), '2026-12-23 23:01') === '2026-12-30 23:00');
check('plan: never twice', $next($plan('23:00', [3, 4], null, '2026-12-23 23:00'), '2026-12-23 22:55') === '2026-12-24 23:00');
check('plan: never one before the last one', $next($plan('23:00', range(1, 7), null, '2026-12-24 23:00'), '2026-12-23 22:00') === '2026-12-25 23:00');
check('plan: once', $next($plan('08:00', null, '2027-01-02'), '2026-12-23 00:00') === '2027-01-02 08:00' && $next($plan('08:00', null, '2026-12-22'), '2026-12-23 00:00') === null);
check('plan: hour that does not exist is left out', $next($plan('02:30', range(1, 7)), '2026-03-29 00:00') === '2026-03-30 02:30');
check('plan: hour that exists twice counts once', $next($plan('02:30', range(1, 7), null, '2026-10-25 02:30'), '2026-10-25 02:45') === '2026-10-26 02:30');
check('plan: not for the minute it is made in', $next($plan('12:00', range(1, 7), null, '', $at('2026-12-23 11:59')->getTimestamp()), '2026-12-23 11:59') === '2026-12-24 12:00');
$broken = [
    ['enabled' => ['0']], ['date' => []], ['date' => 'broken'], ['id' => 'x'], ['job' => 'rm'], ['time' => '24:00'], ['time' => "23:00\n"], ['days' => '8'], ['days' => '1,'], ['days' => ''], ['date' => '2026-02-30', 'days' => ''],
    ['date' => '2027-01-01'], ['job' => 'reboot', 'target' => 'x'], ['target' => '--rm'], ['target' => 'a b'], ['target' => ''], ['target' => ['a']], ['target' => str_repeat('a', 200)],
];
foreach ($broken as $change) {
    check('plan refused: ' . substr(json_encode($change), 0, 50), refuses(fn () => Schedule::save($change + ['id' => '0123456789abcdef', 'job' => 'container_restart', 'target' => 'web', 'time' => '23:00', 'days' => '1'])));
}

$tables = require __DIR__ . '/../src/include/texts.table.php';
foreach (['de', 'es'] as $language) {
    check("texts $language", array_keys($tables[$language]) === array_keys($tables['en'])
        && array_map(fn ($s) => substr_count($s, '%s'), $tables[$language]) === array_map(fn ($s) => substr_count($s, '%s'), $tables['en']));
}
exit($failed ? 1 : 0);
