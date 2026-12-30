<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Run in a fresh disposable PHP Linux container only, with RAIDBOARD_TEST_SANDBOX=1.
declare(strict_types=1);

namespace Raidboard;

require __DIR__ . '/../src/include/View.php';

// The plugin uses absolute Unraid paths. Never alter an existing system.
if (getenv('RAIDBOARD_TEST_SANDBOX') !== '1' || !is_file('/.dockerenv') || file_exists('/etc/unraid-version')
    || file_exists(CONFIG_DIR) || file_exists(EMHTTP_STATE) || file_exists(RUN_DIR)) {
    fwrite(STDERR, "A fresh, disposable test container is required.\n");
    exit(2);
}
$failed = 0;
function checkRecovery(string $name, bool $ok): void
{
    global $failed;
    echo $ok ? 'ok      ' : 'FAILED  ', $name, "\n";
    $failed += $ok ? 0 : 1;
}
ensureDir(CONFIG_DIR);
ensureDir(EMHTTP_STATE);
ensureDir(RUN_DIR);
file_put_contents(RUN_DIR . '/installed', 'fixture');
file_put_contents(EMHTTP_STATE . '/var.ini', "timeZone=\"UTC\"\ncsrf_token=\"0123456789ABCDEF\"\n");
$settings = SWITCHES;
store('settings.json', $settings);
$id = 'aaaaaaaaaaaaaaa1';
$plan = ['action' => 'reboot', 'target' => '', 'time' => '12:00', 'days' => range(1, 7), 'date' => null,
    'enabled' => true, 'created' => 1, 'done' => '', 'skip' => ''];
store('schedule.json', [$id => $plan]);
$goodKey = WebPush::createKey();
$device = ['name' => 'Test phone', 'level' => 'normal', 'ref' => 'fixture',
    'endpoint' => 'https://fcm.googleapis.com/fcm/send/fixture', 'p256dh' => $goodKey['public'],
    'auth' => WebPush::encode(str_repeat('x', 16)), 'added' => time(), 'rev' => 'fixture', 'gone' => false];
$healthy = fn () => [readJson(CONFIG_DIR . '/settings.json'), readJson(CONFIG_DIR . '/schedule.json')];
$expected = [$settings, [$id => $plan]];
$render = function (): string {
    try {
        return View::settingsPage('0123456789ABCDEF');
    } catch (\Throwable $e) {
        return '';
    }
};
$hasControls = fn (string $html): bool => str_contains($html, 'data-action="plan_enable"')
    && str_contains($html, 'data-action="plan_skip"') && str_contains($html, 'data-action="setting"');
$hasReset = fn (string $html): bool => str_contains($html, 'data-action="push_reset"')
    && str_contains($html, '"push_reset":') && str_contains($html, 'window.confirm(config.confirm[action])');
$post = function (array $form, string $method = 'POST'): array {
    $code = '$_SERVER["REQUEST_METHOD"]=' . var_export($method, true) . ';$_POST=' . var_export($form, true)
        . ';require ' . var_export(__DIR__ . '/../src/include/action.php', true) . ';';
    $process = proc_open([PHP_BINARY, '-r', $code], [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes);
    $result = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    return json_decode($result, true) ?? [];
};
$reset = ['action' => 'push_reset', 'confirm' => '1', 'raidboard_token' => '0123456789ABCDEF'];
store('vapid.json', $goodKey);
store('devices.json', [$id => $device]);
checkRecovery('healthy page shows controls and no recovery action', $hasControls($render()) && !$hasReset($render()));
checkRecovery('reset does not change healthy registrations', ($post($reset)['ok'] ?? false)
    && Push::devices() === [$id => $device] && Push::vapid() === $goodKey);

foreach ([['devices.json', '{broken'], ['vapid.json', '{broken'],
    ['devices.json', encodeJson([$id => ['level' => []] + $device])],
    ['vapid.json', encodeJson(['private' => 'bad', 'public' => $goodKey['public']])],
    ['vapid.json', encodeJson(['private' => $goodKey['private'], 'public' => WebPush::createKey()['public']])],
] as [$name, $broken]) {
    store('vapid.json', $goodKey);
    store('devices.json', [$id => $device]);
    file_put_contents(CONFIG_DIR . "/$name", $broken);
    $html = $render();
    checkRecovery("$name damaged: plans and switches stay visible", $hasControls($html));
    checkRecovery("$name damaged: confirmed reset is offered", $hasReset($html));
    checkRecovery("$name damaged: display never overwrites the file", file_get_contents(CONFIG_DIR . "/$name") === $broken);
    checkRecovery("$name damaged: missing confirmation cannot reset", ($post(array_diff_key($reset, ['confirm' => true]))['error'] ?? '') === 'invalid'
        && file_get_contents(CONFIG_DIR . "/$name") === $broken);
    checkRecovery("$name damaged: bad token cannot reset", ($post(['raidboard_token' => 'bad'] + $reset)['error'] ?? '') === 'token'
        && file_get_contents(CONFIG_DIR . "/$name") === $broken);
    checkRecovery("$name damaged: GET cannot reset", ($post($reset, 'GET')['error'] ?? '') === 'method'
        && file_get_contents(CONFIG_DIR . "/$name") === $broken);
    ensureDir(RUN_DIR . '/queue');
    writeJson(RUN_DIR . '/queue/fixture.json', ['targets' => [$id]]);
    writeJson(RUN_DIR . '/results.json', [$id => ['outcome' => 'sent', 'time' => time(), 'status' => 200]]);
    $answer = $post($reset);
    checkRecovery("$name damaged: obsolete push results and queued messages are cleared", Push::results() === []
        && !is_file(RUN_DIR . '/queue/fixture.json'));
    checkRecovery("$name damaged: confirmed POST repairs only push configuration", ($answer['ok'] ?? false) && $healthy() === $expected);
    $repaired = false;
    try {
        $key = Push::vapid();
        $repaired = Push::devices() === [] && $key !== null && ($name === 'devices.json' ? $key === $goodKey : $key !== $goodKey)
            && !$hasReset($render()) && $hasControls($render());
    } catch (\Throwable) {
    }
    checkRecovery("$name damaged: push ready for phones to reconnect", $repaired);
}
store('vapid.json', $goodKey);
store('devices.json', [$id => $device]);
// An I/O problem must not offer a destructive recovery action.
rename(CONFIG_DIR . '/devices.json', CONFIG_DIR . '/devices.saved');
mkdir(CONFIG_DIR . '/devices.json');
$html = $render();
checkRecovery('unreadable configuration: no reset and plans still visible', $hasControls($html) && !$hasReset($html));
checkRecovery('unreadable configuration: reset refused and healthy key retained', ($post($reset)['error'] ?? '') === 'storage'
    && is_dir(CONFIG_DIR . '/devices.json') && Push::vapid() === $goodKey && $healthy() === $expected);
exit($failed ? 1 : 0);
