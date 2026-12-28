<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

const SCHEMA = 1;                                              // format of the status file
const PLUGIN_DIR = '/usr/local/emhttp/plugins/raidboard';
const CONFIG_DIR = '/boot/config/plugins/raidboard';           // flash drive: write rarely
const RUN_DIR = '/var/run/raidboard';                          // memory: queue, locks, last results
const STATUS_FILE = '/var/log/raidboard.json';                 // read by the app through the Unraid API
const STATUS_TMP_DIR = '/var/log/raidboard';
const EMHTTP_STATE = '/var/local/emhttp';
const DYNAMIX_CFG = '/boot/config/plugins/dynamix/dynamix.cfg';
const DYNAMIX_DEFAULTS = '/usr/local/emhttp/plugins/dynamix/default.cfg';
const LEVELS = ['normal' => 0, 'warning' => 1, 'alert' => 2];
const COLLECT_INTERVAL = 300;
const FEATURES = ['push', 'smart', 'updates', 'discovery', 'fans', 'gpu', 'zfs', 'history', 'schedule'];
const SWITCHES = ['push' => true, 'discovery' => false, 'history' => true, 'schedule' => true]; // and what holds at first

/** An expected failure with a stable code that the app and the pages can translate. */
final class Failure extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : "$reason: $detail");
    }
}

/**
 * Hold a shared lock for the entire request, including the final status refresh.
 * The installer owns the file. Removal renames it, drains readers and unlinks it.
 * A delayed opener must not join another installation, even after a reinstall.
 */
function holdInstallation(): void
{
    static $lock = null;
    if ($lock !== null) {
        return;
    }
    $path = RUN_DIR . '/installed';
    $handle = @fopen($path, 're'); // close on exec: a subprocess must not prolong this request
    if (!$handle || !flock($handle, LOCK_SH | LOCK_NB)) {
        throw new Failure('busy');
    }
    clearstatcache(true, $path);
    $current = @stat($path);
    $opened = fstat($handle);
    if (!$current || !$opened || $current['ino'] !== $opened['ino'] || $current['dev'] !== $opened['dev']) {
        throw new Failure('busy');
    }
    $lock = $handle;
}

function logLine(string $message): void
{
    $clean = preg_replace('/[^\x20-\x7e]/', '?', substr($message, 0, 300));
    exec('logger -t raidboard -- ' . escapeshellarg($clean) . ' 2>/dev/null');
}

function pluginVersion(): string
{
    $version = @file_get_contents(PLUGIN_DIR . '/VERSION', false, null, 0, 32);
    return is_string($version) ? trim($version) : '';
}

function ensureDir(string $dir): void
{
    if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
        throw new Failure('storage', $dir);
    }
}

/**
 * Replaces a file in one step, so that readers see the old or the new content
 * and a power cut never leaves half a file behind.
 */
function writeAtomic(string $path, string $data, int $mode = 0600, ?string $tmpDir = null): void
{
    $tmp = ($tmpDir ?? dirname($path)) . '/.tmp-' . bin2hex(random_bytes(6));
    $handle = @fopen($tmp, 'xb');
    if ($handle === false) {
        throw new Failure('storage', $path);
    }
    @chmod($tmp, $mode); // no effect on the FAT flash drive, which only root can read anyway
    $ok = @fwrite($handle, $data) === strlen($data) && @fflush($handle) && @fsync($handle);
    $ok = @fclose($handle) && $ok;
    if (!$ok || !@rename($tmp, $path)) {
        @unlink($tmp);
        throw new Failure('storage', $path);
    }
}

function encodeJson(array $data): string
{
    return json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
    );
}

function writeJson(string $path, array $data, int $mode = 0600, ?string $tmpDir = null): void
{
    writeAtomic($path, encodeJson($data) . "\n", $mode, $tmpDir);
}

/** Returns null when the file does not exist and fails when it exists but cannot be used. */
function readJson(string $path, int $maxBytes = 262144): ?array
{
    clearstatcache(true, $path);
    if (!file_exists($path)) {
        return null;
    }
    $raw = is_file($path) ? @file_get_contents($path, false, null, 0, $maxBytes + 1) : false;
    if ($raw === false || strlen($raw) > $maxBytes) {
        throw new Failure('storage', $path);
    }
    $data = json_decode($raw, true, 32);
    if (!is_array($data)) {
        throw new Failure('damaged', $path);
    }
    return $data;
}

/** The boot drive can drop out while the server keeps running. Then its folders are gone. */
function bootDriveThere(): bool
{
    clearstatcache(true);
    return is_dir(dirname(CONFIG_DIR));
}

function ensureConfigDir(): void
{
    if (!bootDriveThere()) {
        throw new Failure('boot_missing');
    }
    ensureDir(CONFIG_DIR);
}

/**
 * Reads one of the plugin's own files from the boot drive and keeps a copy in memory.
 * With $orCopy = true the copy steps in when the drive or the file cannot be read.
 */
function stored(string $name, bool $orCopy = false): ?array
{
    $copy = RUN_DIR . "/copy-$name";
    try {
        $data = readJson(CONFIG_DIR . "/$name");
        // The plugin never deletes these files. If one is gone but was there before, the drive has a problem.
        if ($data === null && (!bootDriveThere() || is_file($copy))) {
            throw new Failure('boot_missing');
        }
    } catch (Failure $e) {
        if ($orCopy && ($data = readJson($copy)) !== null) {
            return $data;
        }
        throw $e;
    }
    if ($data !== null) {
        keepCopy($name, $data);
    }
    return $data;
}

function keepCopy(string $name, array $data): void
{
    $copy = RUN_DIR . "/copy-$name";
    try {
        if (@file_get_contents($copy) !== encodeJson($data) . "\n") {
            ensureDir(RUN_DIR);
            writeJson($copy, $data);
        }
    } catch (\Throwable) {
        @unlink($copy); // no copy is better than an old one
    }
}

function store(string $name, array $data): void
{
    ensureConfigDir();
    writeJson(CONFIG_DIR . "/$name", $data);
    keepCopy($name, $data);
}

/** Runs $work while holding a lock. With $wait = false it returns null if the lock is taken. */
function withLock(string $name, callable $work, bool $wait = true): mixed
{
    ensureDir(RUN_DIR);
    $handle = @fopen(RUN_DIR . "/$name.lock", 'cb');
    if ($handle === false) {
        throw new Failure('storage', "$name.lock");
    }
    try {
        // Never wait without a limit: a page or a notification must not hang.
        for ($i = 0; !flock($handle, LOCK_EX | LOCK_NB); $i++) {
            if (!$wait) {
                return null;
            }
            if ($i >= 50) {
                throw new Failure('busy', $name);
            }
            usleep(100000);
        }
        if ($name === 'config') {
            clearstatcache(true, RUN_DIR . '/removing');
            if (is_file(RUN_DIR . '/removing')) {
                throw new Failure('busy');
            }
        }
        return $work();
    } finally {
        fclose($handle);
    }
}

function readIni(string $path): array
{
    if (!is_file($path)) {
        return [];
    }
    $data = @parse_ini_file($path, true, INI_SCANNER_RAW);
    return is_array($data) ? $data : [];
}

/** One line of plain text without control characters, cut to $max characters. */
function plainText(string $text, int $max): string
{
    $text = mb_scrub($text, 'UTF-8');
    $text = trim(preg_replace('/[\p{C}\s]+/u', ' ', $text) ?? '');
    return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
}

function unraidVersion(): string
{
    return plainText((string)(readIni('/etc/unraid-version')['version'] ?? ''), 32);
}

function serverName(): string
{
    return plainText((string)(readIni(EMHTTP_STATE . '/var.ini')['NAME'] ?? 'Tower'), 40);
}

function dynamixSetting(string $section, string $key): string
{
    static $merged = null;
    $merged ??= array_replace_recursive(readIni(DYNAMIX_DEFAULTS), readIni(DYNAMIX_CFG));
    $value = $merged[$section][$key] ?? '';
    return is_string($value) ? $value : '';
}

/** Which levels Unraid hands over to notification agents at all. */
function agentLevels(): array
{
    return array_map(
        fn (string $level): bool => ((int)dynamixSetting('notify', $level) & 4) === 4,
        array_combine(array_keys(LEVELS), array_keys(LEVELS))
    );
}

/** Only a fresh installation (no settings file) gets the default schedule. */
function scheduleSwitch(?array $data): bool
{
    if ($data === null) {
        return SWITCHES['schedule'];
    }
    if (!is_bool($data['schedule'] ?? null)) {
        throw new Failure('damaged', 'settings.json');
    }
    return $data['schedule'];
}

/** The RAM copy can keep other features working, but must never re-enable scheduling. */
function settings(): array
{
    $schedule = false;
    try {
        $stored = stored('settings.json');
        $schedule = scheduleSwitch($stored);
    } catch (Failure) {
        try {
            $stored = readJson(RUN_DIR . '/copy-settings.json');
        } catch (Failure) {
            $stored = null;
        }
        if ($stored === null) {
            return array_fill_keys(array_keys(SWITCHES), false);
        }
    }
    return ['schedule' => $schedule] + array_combine(array_keys(SWITCHES), array_map(
        fn (string $name, bool $default): bool => ($stored[$name] ?? $default) === true,
        array_keys(SWITCHES),
        SWITCHES
    ));
}

function saveSetting(string $name, bool $value): void
{
    withLock('config', function () use ($name, $value): void {
        $settings = settings();
        if (!array_key_exists($name, $settings)) {
            throw new Failure('invalid', 'setting');
        }
        try {
            $isGood = is_bool(stored('settings.json')['schedule'] ?? null);
        } catch (Failure $e) {
            $isGood = $e->reason !== 'damaged'; // saving repairs the file
        }
        if ($settings[$name] !== $value || !$isGood) {
            $settings[$name] = $value;
            store('settings.json', $settings);
        }
    });
}

/**
 * Runs a program without a shell in between and returns its output, or null if it fails or takes too long.
 * It never waits longer than that, not even for a program that the kernel does not let go of.
 *
 * @param non-empty-list<string> $command
 */
function run(array $command, int $seconds, int $maxBytes = 262144): ?string
{
    $marker = RUN_DIR . '/stuck-' . preg_replace('/[^a-z0-9-]/', '', basename($command[0]));
    if (is_file($marker)) {
        // The last call may still hang, for example at a graphics card that has failed. Another one would hang as well.
        [$pid, $start] = explode(' ', (string)@file_get_contents($marker, false, null, 0, 64)) + ['', ''];
        if ($start !== '' && processStart((int)$pid) === $start) {
            return null;
        }
        @unlink($marker);
    }
    $process = @proc_open(
        ['timeout', '-k', '2', (string)$seconds, ...$command],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
        $pipes,
        '/',
        ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C.UTF-8']
    );
    if ($process === false) {
        return null;
    }
    stream_set_blocking($pipes[1], false);
    $output = '';
    $end = hrtime(true) + ($seconds + 3) * 1000000000;
    do {
        // Ask first and read afterwards, so that nothing written just before the end is lost.
        $status = proc_get_status($process);
        $read = [$pipes[1]];
        $none = null;
        if ($status['running'] && (feof($pipes[1]) || @stream_select($read, $none, $none, 0, 50000) === false)) {
            usleep(20000);
        }
        while (($part = @fread($pipes[1], 65536)) !== false && $part !== '') {
            $output = substr($output . $part, 0, $maxBytes);
        }
    } while ($status['running'] && hrtime(true) < $end);
    fclose($pipes[1]);
    if ($status['running']) {
        $start = processStart($status['pid']);
        if ($start !== null && is_dir(RUN_DIR)) {
            @file_put_contents($marker, "{$status['pid']} $start");
        }
        logLine(basename($command[0]) . ' does not end');
        return null;
    }
    return $status['exitcode'] === 0 ? $output : null;
}

/** When a process began, in the kernel's own unit. Tells it apart from a later one with the same number. */
function processStart(int $pid): ?string
{
    $stat = $pid > 0 ? @file_get_contents("/proc/$pid/stat", false, null, 0, 1024) : false;
    $fields = is_string($stat) ? explode(' ', substr($stat, (int)strrpos($stat, ')') + 2)) : [];
    return isset($fields[19]) && $fields[0] !== 'Z' ? $fields[19] : null;
}

/** The server's own time zone. PHP does not know it by itself. */
function localZone(): \DateTimeZone
{
    try {
        $zone = new \DateTimeZone((string)(readIni(EMHTTP_STATE . '/var.ini')['timeZone'] ?? ''));
    } catch (\Exception) {
        throw new Failure('no_zone');
    }
    // If the system thinks otherwise, a time would mean something else than expected.
    if ((new \DateTimeImmutable('now', $zone))->format('O') !== trim(run(['date', '+%z'], 5) ?? '')) {
        throw new Failure('no_zone');
    }
    return $zone;
}

/** Starts one of the plugin's own scripts without waiting for it. */
function startScript(string $name): void
{
    if (preg_match('/^[a-z]+$/D', $name) !== 1) {
        throw new Failure('invalid', 'script');
    }
    exec('setsid timeout 120 /usr/bin/php -q ' . escapeshellarg(PLUGIN_DIR . "/scripts/$name")
        . ' </dev/null >/dev/null 2>&1 &');
}
