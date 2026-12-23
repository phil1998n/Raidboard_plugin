<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Tests that need no Unraid. Run: php tests/unit.php
declare(strict_types=1);

namespace Raidboard;

require __DIR__ . '/../src/include/Collector.php';

$failed = 0;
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

$tables = require __DIR__ . '/../src/include/texts.table.php';
foreach (['de', 'es'] as $language) {
    check("texts $language", array_keys($tables[$language]) === array_keys($tables['en'])
        && array_map(fn ($s) => substr_count($s, '%s'), $tables[$language]) === array_map(fn ($s) => substr_count($s, '%s'), $tables['en']));
}
exit($failed ? 1 : 0);
