<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

require_once __DIR__ . '/Common.php';
require_once __DIR__ . '/WebPush.php';

/** Registered phones and the queue of messages that still have to be delivered. */
final class Push
{
    private const RESULTS_FILE = RUN_DIR . '/results.json';
    private const QUEUE_DIR = RUN_DIR . '/queue';
    public const MAX_DEVICES = 10;
    private const MAX_QUEUE = 200;
    private const MAX_AGE = 86400;
    private const RUN_SECONDS = 90;

    /** The server's own key pair, or null as long as no phone has asked for it. */
    public static function vapid(bool $orCopy = false): ?array
    {
        $key = stored('vapid.json', $orCopy);
        if ($key !== null && !WebPush::validKeyPair($key)) {
            throw new Failure('damaged', 'vapid.json');
        }
        return $key;
    }

    /** Creates the key pair once. Replacing it would cut off every phone, so that never happens silently. */
    public static function ensureKey(): array
    {
        return self::vapid() ?? withLock('config', function (): array {
            if ($key = self::vapid()) {
                return $key;
            }
            $key = WebPush::createKey();
            store('vapid.json', $key);
            return $key;
        });
    }

    /** @return array<array> phones by id. PHP turns ids made of digits into numbers, so cast them before use. */
    public static function devices(bool $orCopy = false): array
    {
        $devices = stored('devices.json', $orCopy) ?? [];
        foreach ($devices as $id => $device) {
            if (preg_match('/^[0-9a-f]{16}$/D', (string)$id) !== 1 || !is_array($device)
                || !is_string($device['name'] ?? null) || !is_string($device['endpoint'] ?? null)
                || !is_string($device['p256dh'] ?? null) || !is_string($device['auth'] ?? null)
                || !is_string($device['level'] ?? null) || !isset(LEVELS[$device['level']])) {
                throw new Failure('damaged', 'devices.json');
            }
        }
        return $devices;
    }

    /** The confirmed way out of corruption. Does nothing to a healthy configuration (or a missing boot drive). */
    public static function resetDamaged(): void
    {
        // Same lock order as delivery. Do not leave queued messages for the old registrations.
        withLock('deliver', function (): void {
            withLock('config', function (): void {
                $keyDamaged = $devicesDamaged = false;
                try {
                    self::vapid();
                } catch (Failure $e) {
                    if ($e->reason !== 'damaged') {
                        throw $e;
                    }
                    $keyDamaged = true;
                }
                try {
                    self::devices();
                } catch (Failure $e) {
                    if ($e->reason !== 'damaged') {
                        throw $e;
                    }
                    $devicesDamaged = true;
                }
                if (!$keyDamaged && !$devicesDamaged) {
                    return;
                }
                ensureConfigDir();
                if (!is_writable(CONFIG_DIR)) {
                    throw new Failure('storage', 'push configuration');
                }
                $key = $keyDamaged ? WebPush::createKey() : null;
                foreach (self::queueFiles() as $file) {
                    if (!@unlink($file) && is_file($file)) {
                        throw new Failure('storage', 'push queue');
                    }
                }
                withLock('results', fn () => writeJson(self::RESULTS_FILE, []));
                store('devices.json', []);
                // A new key invalidates every old subscription. Empty the device list before replacing it.
                if ($key !== null) {
                    store('vapid.json', $key);
                }
                logLine('damaged push configuration reset');
            });
        });
    }

    private static function changeDevices(callable $change): void
    {
        withLock('config', function () use ($change): void {
            $before = self::devices();
            $after = $change($before);
            if ($after !== $before) {
                store('devices.json', $after);
            }
        });
    }

    /** The app knows its own client value and can therefore find itself in the public status file. */
    public static function deviceId(string $client): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $client) !== 1) {
            throw new Failure('invalid', 'client');
        }
        return substr(hash('sha256', "raidboard-device:$client"), 0, 16);
    }

    public static function register(array $input): string
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
        $id = self::deviceId($text('client'));
        $level = $text('level') ?: 'normal';
        $ref = $text('ref');
        if (!isset(LEVELS[$level])) {
            throw new Failure('invalid', 'level');
        }
        if (preg_match('/^[A-Za-z0-9_-]{0,64}$/D', $ref) !== 1) {
            throw new Failure('invalid', 'ref');
        }
        WebPush::publicKey(WebPush::decode($text('p256dh')));
        if (strlen(WebPush::decode($text('auth'))) !== 16) {
            throw new Failure('invalid', 'auth');
        }
        $device = [
            'name' => plainText($text('name'), 40) ?: 'Android',
            'level' => $level,
            'ref' => $ref,
            'endpoint' => WebPush::checkEndpoint($text('endpoint')),
            'p256dh' => $text('p256dh'),
            'auth' => $text('auth'),
            'added' => time(),
            'rev' => bin2hex(random_bytes(8)), // new with every registration, even with the same address
            'gone' => false,
        ];
        self::ensureKey();
        self::changeDevices(function (array $devices) use ($id, $device): array {
            if (!isset($devices[$id]) && count($devices) >= self::MAX_DEVICES) {
                throw new Failure('too_many');
            }
            $devices[$id] = $device;
            return $devices;
        });
        self::saveResults([$id => null]);
        logLine("phone registered ($id)");
        return $id;
    }

    public static function remove(string $id): void
    {
        if (preg_match('/^[0-9a-f]{16}$/D', $id) !== 1) {
            throw new Failure('invalid', 'id');
        }
        self::changeDevices(function (array $devices) use ($id): array {
            if (!isset($devices[$id])) {
                throw new Failure('unknown');
            }
            unset($devices[$id]);
            return $devices;
        });
        self::saveResults([$id => null]);
        logLine("phone removed ($id)");
    }

    /** Last delivery per phone. Kept in memory only, so the flash drive is not worn out. */
    public static function results(): array
    {
        try {
            return readJson(self::RESULTS_FILE) ?? [];
        } catch (Failure) {
            return [];
        }
    }

    /** Only for display. It must never hold up a delivery or a change, so problems are logged and that is all. */
    private static function saveResults(array $changes): void
    {
        try {
            withLock('results', function () use ($changes): void {
                $results = array_filter(array_replace(self::results(), $changes), 'is_array');
                writeJson(self::RESULTS_FILE, $results);
            });
        } catch (\Throwable $e) {
            logLine('result not saved: ' . $e->getMessage());
        }
    }

    /**
     * The push service has signed the phone off. Counts even if the boot drive
     * could not store it, but only for the registration it was said about, not for a newer one.
     */
    public static function isGone(array $device, ?array $result): bool
    {
        return !empty($device['gone']) || (($result['outcome'] ?? '') === 'gone'
            && ($result['address'] ?? '') === self::registration($device));
    }

    private static function registration(array $device): string
    {
        return hash('sha256', $device['endpoint'] . ($device['rev'] ?? ''));
    }

    private static function wants(array $device, string $level, ?array $result): bool
    {
        return !self::isGone($device, $result) && (LEVELS[$level] ?? 0) >= LEVELS[$device['level']];
    }

    /** Unraid's texts can hold simple HTML. The phone gets plain text. */
    private static function message(array $fields): array
    {
        $clean = function (string $key, int $max) use ($fields): string {
            $text = preg_replace('#<br\s*/?>|\\\\n#i', ' ', (string)($fields[$key] ?? ''));
            return plainText(html_entity_decode(strip_tags($text ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $max);
        };
        $level = (string)($fields['importance'] ?? '');
        $link = parse_url((string)($fields['link'] ?? ''), PHP_URL_PATH);
        return [
            'v' => SCHEMA,
            'id' => bin2hex(random_bytes(8)),
            'time' => time(),
            'server' => serverName(),
            'level' => isset(LEVELS[$level]) ? $level : 'normal',
            'event' => $clean('event', 80),
            'subject' => $clean('subject', 160),
            'text' => $clean('description', 300),
            'more' => $clean('content', 300),
            'link' => is_string($link) && preg_match('#^/[A-Za-z0-9_/.-]{1,80}$#D', $link) === 1 ? $link : '',
        ];
    }

    /** Push services take 4096 bytes. Shortens the least important texts until the message fits. */
    public static function fit(array $message): string
    {
        foreach (['more', 'text', 'subject', 'event'] as $key) {
            while (strlen($json = encodeJson($message)) > WebPush::MAX_PLAINTEXT && $message[$key] !== '') {
                $length = mb_strlen($message[$key]);
                $message[$key] = $length > 20 ? plainText($message[$key], intdiv($length, 2)) : '';
            }
        }
        return $json;
    }

    /** Stores the message and starts the delivery. Returns the number of phones it is meant for. */
    public static function enqueue(array $fields): int
    {
        if (!settings()['push']) {
            return 0;
        }
        $message = self::message($fields);
        $results = self::results();
        $targets = [];
        foreach (self::devices(true) as $id => $device) {
            if (self::wants($device, $message['level'], $results[$id] ?? null)) {
                $targets[] = (string)$id;
            }
        }
        if (!$targets) {
            return 0;
        }
        ensureDir(RUN_DIR);
        ensureDir(self::QUEUE_DIR);
        $files = self::queueFiles();
        // Too many messages at once: drop the oldest instead of filling the memory.
        foreach (array_slice($files, 0, max(0, count($files) - self::MAX_QUEUE + 1)) as $file) {
            @unlink($file);
        }
        writeJson(sprintf('%s/%d-%s.json', self::QUEUE_DIR, (int)(microtime(true) * 1000), $message['id']), [
            'message' => $message, 'targets' => $targets, 'attempts' => 0, 'next' => 0,
        ], 0600, RUN_DIR);
        startScript('deliver');
        return count($targets);
    }

    private static function queueFiles(): array
    {
        $files = glob(self::QUEUE_DIR . '/*.json', GLOB_NOSORT) ?: [];
        sort($files, SORT_STRING);
        return $files;
    }

    /** Works through the queue. Only one process at a time does this. */
    public static function deliver(): void
    {
        $deadline = time() + self::RUN_SECONDS;
        do {
            $ran = withLock('deliver', function () use ($deadline): bool {
                foreach (self::queueFiles() as $file) {
                    if (time() >= $deadline) {
                        break;
                    }
                    try {
                        self::deliverFile($file, $deadline);
                    } catch (\Throwable $e) {
                        // One bad message must not block the ones behind it.
                        @unlink($file);
                        logLine('message dropped: ' . $e->getMessage());
                    }
                }
                return true;
            }, false);
            // A message that arrived just before the lock was released is due now, so look again.
        } while ($ran === true && time() < $deadline && self::hasDue());
    }

    private static function hasDue(): bool
    {
        foreach (self::queueFiles() as $file) {
            try {
                if ((int)(readJson($file)['next'] ?? PHP_INT_MAX) <= time()) {
                    return true;
                }
            } catch (Failure) {
                return true;
            }
        }
        return false;
    }

    private static function deliverFile(string $file, int $deadline): void
    {
        try {
            $item = readJson($file);
        } catch (Failure) {
            $item = [];
        }
        if ($item === null) {
            return;
        }
        $message = $item['message'] ?? null;
        $targets = $item['targets'] ?? null;
        if (!is_array($message) || !is_array($targets) || time() - (int)($message['time'] ?? 0) > self::MAX_AGE) {
            @unlink($file);
            return;
        }
        if (!settings()['push']) {
            @unlink($file);
            return;
        }
        if ((int)($item['next'] ?? 0) > time()) {
            return;
        }
        $vapid = self::vapid(true) ?? throw new Failure('damaged', 'no key');
        $again = [];
        foreach ($targets as $id) {
            $id = (string)$id;
            // Each phone can take ten seconds or the message may have waited, so look at the present state every time.
            $device = settings()['push'] ? self::devices(true)[$id] ?? null : null;
            if ($device === null || !self::wants($device, $message['level'] ?? '', self::results()[$id] ?? null)) {
                continue;
            }
            if (time() >= $deadline) {
                $again[] = $id;
                continue;
            }
            if (self::deliverTo($id, $device, $message, $vapid) === 'retry') {
                $again[] = $id;
            }
        }
        if (!$again) {
            @unlink($file);
            return;
        }
        $item['targets'] = $again;
        $item['attempts'] = (int)($item['attempts'] ?? 0) + 1;
        $item['next'] = time() + min(3600, 60 * 2 ** min(6, $item['attempts'] - 1));
        try {
            writeJson($file, $item, 0600, RUN_DIR);
        } catch (Failure $e) {
            // Without the new state the same message would go out again and again.
            @unlink($file);
            throw $e;
        }
    }

    /** @return string sent, gone, retry or failed */
    private static function deliverTo(string $id, array $device, array $message, array $vapid): string
    {
        $status = 0;
        try {
            $message['ref'] = (string)($device['ref'] ?? '');
            $status = WebPush::send($device, self::fit($message), $vapid, $message['level'] !== 'normal');
            $outcome = match (true) {
                $status >= 200 && $status < 300 => 'sent',
                $status === 404 || $status === 410 => 'gone',
                // 401 is mostly a wrong clock right after the start
                $status === 0 || $status === 401 || $status === 429 || $status >= 500 => 'retry',
                default => 'failed',
            };
        } catch (\Throwable $e) {
            $outcome = 'failed';
            logLine("message to $id failed: " . $e->getMessage());
        }
        self::saveResults([$id => [
            'time' => time(), 'outcome' => $outcome, 'status' => $status, 'address' => self::registration($device),
        ]]);
        if ($outcome === 'gone') {
            logLine("phone $id no longer accepts messages");
            try {
                self::changeDevices(function (array $devices) use ($id, $device): array {
                    // Leave it alone if the phone registered again in the meantime.
                    if (isset($devices[$id]) && self::registration($devices[$id]) === self::registration($device)) {
                        $devices[$id]['gone'] = true;
                    }
                    return $devices;
                });
            } catch (\Throwable $e) {
                logLine('that could not be stored: ' . $e->getMessage());
            }
        } elseif ($outcome === 'failed') {
            logLine("push service refused message to $id with status $status");
        }
        return $outcome;
    }

    /** Sends a test to one phone at once and reports what the push service answered. */
    public static function test(string $id): string
    {
        $device = self::devices()[$id] ?? throw new Failure('unknown');
        $message = self::message([
            'event' => 'Raidboard', 'subject' => 'Raidboard', 'description' => 'Test', 'importance' => 'normal',
        ]);
        $message['test'] = true;
        return self::deliverTo($id, $device, $message, self::ensureKey());
    }
}
