<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

require_once __DIR__ . '/Push.php';
require_once __DIR__ . '/History.php';
require_once __DIR__ . '/Schedule.php';

/**
 * Builds the status file. It only reads what Unraid and the kernel already know: no disk
 * is touched and nothing is downloaded.
 *
 * Anyone with an API key that may read logs can read the result. It must never
 * contain keys, endpoints, serial numbers or names of phones.
 */
final class Collector
{
    private const SMART_CACHE = RUN_DIR . '/smart.json';
    private const PLUGIN_CACHE = RUN_DIR . '/plugins.json';
    private const AVAHI_DIR = '/etc/avahi/services';
    private const AVAHI_FILE = self::AVAHI_DIR . '/raidboard.service';
    private const NVME = [
        'Critical Warning' => 'criticalWarning',
        'Available Spare' => 'availableSpare',
        'Available Spare Threshold' => 'availableSpareThreshold',
        'Percentage Used' => 'percentageUsed',
        'Data Units Read' => 'dataUnitsRead',
        'Data Units Written' => 'dataUnitsWritten',
        'Power Cycles' => 'powerCycles',
        'Power On Hours' => 'powerOnHours',
        'Unsafe Shutdowns' => 'unsafeShutdowns',
        'Media and Data Integrity Errors' => 'mediaErrors',
    ];

    /** With $measure = true the history gets a new point. That is only right in the five-minute schedule. */
    public static function run(bool $measure = false): void
    {
        withLock('collect', function () use ($measure): bool {
            $features = $data = [];
            // Each part stands alone: if one breaks after an Unraid update, the others go on.
            foreach (FEATURES as $name) {
                try {
                    [$features[$name], $data[$name]] = $name === 'history' ? self::history($measure) : self::$name();
                    @unlink(RUN_DIR . "/error-$name");
                } catch (\Throwable $e) {
                    $reason = $e instanceof Failure ? $e->reason : 'internal';
                    $features[$name] = ['state' => 'error', 'reason' => $reason];
                    self::logOnce($name, $e->getMessage());
                }
            }
            ensureDir(STATUS_TMP_DIR);
            writeJson(STATUS_FILE, [
                'schema' => SCHEMA,
                'version' => pluginVersion(),
                'unraid' => unraidVersion(),
                'time' => time(),
                'interval' => COLLECT_INTERVAL,
                'features' => $features,
            ] + array_filter($data, fn ($part) => $part !== null), 0600, STATUS_TMP_DIR);
            return true;
        }, false);
    }

    /** The collector runs every five minutes. The same problem belongs in the log only once. */
    private static function logOnce(string $name, string $text): void
    {
        $marker = RUN_DIR . "/error-$name";
        if (@file_get_contents($marker) !== $text) {
            @file_put_contents($marker, $text);
            logLine("$name is not available: $text");
        }
    }

    private static function push(): array
    {
        if (!settings()['push']) {
            return [['state' => 'off'], null];
        }
        $vapid = Push::vapid();
        $results = Push::results();
        $devices = [];
        foreach (Push::devices() as $id => $device) {
            $devices[] = [
                'id' => (string)$id,
                'state' => Push::isGone($device, $results[$id] ?? null) ? 'gone' : 'active',
                'level' => $device['level'],
                'last' => isset($results[$id]) ? [
                    'time' => $results[$id]['time'],
                    'outcome' => $results[$id]['outcome'],
                    'status' => $results[$id]['status'],
                ] : null,
            ];
        }
        // Without this switch in Unraid's own settings no message ever reaches the plugin.
        $levels = agentLevels();
        $state = match (true) {
            !in_array(true, $levels, true) => ['state' => 'blocked', 'reason' => 'agents_off'],
            !is_writable(dirname(CONFIG_DIR)) => ['state' => 'ok', 'reason' => 'boot_readonly'],
            default => ['state' => 'ok'],
        };
        return [$state, ['key' => $vapid['public'] ?? null, 'levels' => $levels, 'devices' => $devices]];
    }

    private static function smart(): array
    {
        $dir = EMHTTP_STATE . '/smart';
        if (!is_dir($dir)) {
            return [['state' => 'unavailable', 'reason' => 'no_smart'], null];
        }
        try {
            $cache = readJson(self::SMART_CACHE, 1048576) ?? [];
        } catch (Failure) {
            $cache = [];
        }
        $disks = [];
        foreach (['disks.ini', 'devs.ini'] as $ini) {
            foreach (readIni(EMHTTP_STATE . "/$ini") as $disk) {
                $name = is_array($disk) ? (string)($disk['name'] ?? '') : '';
                if (preg_match('/^[A-Za-z0-9_~-][A-Za-z0-9._~-]{0,63}$/D', $name) !== 1
                    || ($disk['device'] ?? '') === '' || isset($disks[$name]) || count($disks) >= 100) {
                    continue;
                }
                $file = "$dir/$name";
                $id = (string)($disk['id'] ?? '');
                $asleep = ($disk['spundown'] ?? '0') === '1';
                $values = is_file($file) && !is_link($file)
                    ? self::parseSmart((string)@file_get_contents($file, false, null, 0, 65536)) : null;
                if ($values !== null) {
                    $values['time'] = (int)filemtime($file);
                } elseif (($cache[$name]['disk'] ?? null) === hash('sha256', $id)) {
                    // Nothing readable right now, most likely because the disk sleeps.
                    $values = $cache[$name]['values'];
                }
                if ($values === null) {
                    continue;
                }
                $disks[$name] = ['disk' => hash('sha256', $id), 'values' => $values, 'asleep' => $asleep];
            }
        }
        writeJson(self::SMART_CACHE, $disks);
        if (!$disks) {
            return [['state' => 'unavailable', 'reason' => 'no_smart'], null];
        }
        $list = [];
        foreach ($disks as $name => $disk) {
            $list[] = ['name' => (string)$name, 'asleep' => $disk['asleep']] + $disk['values'];
        }
        return [['state' => 'ok'], $list];
    }

    /** Understands the output of smartctl for ATA, SAS and NVMe. Returns null if it holds no values. */
    public static function parseSmart(string $text): ?array
    {
        $health = null;
        $attributes = $nvme = [];
        foreach (explode("\n", $text) as $line) {
            $line = rtrim($line);
            if (preg_match('/^SMART .*: ([A-Z][A-Za-z! ]*)$/', $line, $m)) {
                $health ??= match (true) {
                    in_array($m[1], ['PASSED', 'OK'], true) => 'ok',
                    str_starts_with($m[1], 'FAIL'), $m[1] === 'NOK' => 'failed',
                    default => null,
                };
            } elseif (count($attributes) < 60 && preg_match(
                '/^\s*(\d{1,3})\s+([A-Za-z0-9_\/-]{1,40})\s+0x[0-9a-f]{4}\s+(\d{1,3})\s+(\d{1,3}|---)\s+(\d{1,3}|---)\s+\S+\s+\S+\s+(\S+)\s+(\d{1,20})/',
                $line,
                $m
            )) {
                $attributes[] = [
                    'id' => (int)$m[1],
                    'name' => $m[2],
                    'value' => (int)$m[3],
                    'worst' => is_numeric($m[4]) ? (int)$m[4] : null,
                    'threshold' => is_numeric($m[5]) ? (int)$m[5] : null,
                    'failed' => match ($m[6]) {
                        '-' => null,
                        'FAILING_NOW' => 'now',
                        default => 'past',
                    },
                    'raw' => $m[7], // text, because it can be larger than what JSON readers keep exactly
                ];
            } elseif (preg_match('/^([A-Z][A-Za-z ]{3,40}):\s+(0x[0-9a-f]{2}|[\d,.]{1,30})%?(\s|$)/', $line, $m)
                && isset(self::NVME[$m[1]])) {
                $nvme[self::NVME[$m[1]]] = str_replace([',', '.'], '', $m[2]);
            }
        }
        if ($health === null && !$attributes && !$nvme) {
            return null;
        }
        return ['health' => $health, 'attributes' => $attributes, 'nvme' => $nvme ?: null];
    }

    /** Compares the installed plugins with the files that Unraid's own update check has downloaded. */
    private static function updates(): array
    {
        try {
            $cache = readJson(self::PLUGIN_CACHE, 1048576) ?? [];
        } catch (Failure) {
            $cache = [];
        }
        $unraid = unraidVersion();
        $seen = $list = [];
        $checked = null;
        foreach (glob('/var/log/plugins/*.plg') ?: [] as $link) {
            $name = basename($link, '.plg');
            if (str_starts_with($name, 'unRAIDServer') || count($list) >= 200) {
                continue;
            }
            $installed = self::plugin($link, $cache, $seen);
            if ($installed === null) {
                continue;
            }
            $file = "/tmp/plugins/$name.plg";
            $latest = is_file($file) && !is_link($file) ? self::plugin($file, $cache, $seen) : null;
            if ($latest !== null) {
                $checked = max($checked ?? 0, (int)filemtime($file));
            }
            // Same rules as Unraid: compare as text and respect the supported versions.
            $newer = $latest !== null && strcmp($latest['version'], $installed['version']) > 0
                && ($latest['min'] === '' || version_compare($unraid, $latest['min'], '>='))
                && ($latest['max'] === '' || version_compare($unraid, $latest['max'], '<='));
            $list[] = [
                'name' => plainText($name, 80),
                'installed' => $installed['version'],
                'available' => $newer ? $latest['version'] : null,
            ];
        }
        writeJson(self::PLUGIN_CACHE, $seen);
        $state = $checked === null ? ['state' => 'waiting', 'reason' => 'never_checked'] : ['state' => 'ok'];
        return [$state, ['checked' => $checked, 'plugins' => $list]];
    }

    /** @return array{version: string, min: string, max: string}|null */
    private static function plugin(string $path, array $cache, array &$seen): ?array
    {
        $stat = @stat($path);
        if ($stat === false || $stat['size'] > 8388608) {
            return null;
        }
        $mark = "{$stat['ino']}-{$stat['size']}-{$stat['mtime']}";
        if (($cache[$path]['mark'] ?? null) === $mark) {
            $seen[$path] = $cache[$path];
            return $seen[$path]['plugin'];
        }
        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($path, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $plugin = null;
        if ($xml !== false && (string)$xml['version'] !== '') {
            $plugin = [
                'version' => plainText((string)$xml['version'], 40),
                'min' => plainText((string)$xml['min'], 20),
                'max' => plainText((string)($xml['max'] ?? $xml['Unraid'] ?? ''), 20),
            ];
        }
        $seen[$path] = ['mark' => $mark, 'plugin' => $plugin];
        return $plugin;
    }

    private static function fans(): array
    {
        $fans = Sensors::fans();
        return $fans ? [['state' => 'ok'], $fans] : [['state' => 'unavailable', 'reason' => 'no_fans'], null];
    }

    private static function gpu(): array
    {
        $gpus = Sensors::gpus();
        return $gpus ? [['state' => 'ok'], $gpus] : [['state' => 'unavailable', 'reason' => 'no_gpu'], null];
    }

    private static function zfs(): array
    {
        $zfs = Sensors::zfs();
        return $zfs !== null ? [['state' => 'ok'], $zfs] : [['state' => 'unavailable', 'reason' => 'no_zfs'], null];
    }

    /** The values themselves are in files of their own, because they are larger and rarely needed. */
    private static function history(bool $measure): array
    {
        if (!settings()['history']) {
            foreach (array_keys(History::TIERS) as $tier) {
                @unlink(History::publicFile($tier));
            }
            return [['state' => 'off'], null];
        }
        if ($measure) {
            History::collect();
        }
        $files = array_filter(array_keys(History::TIERS), fn (string $tier): bool => is_file(History::publicFile($tier)));
        return [$files ? ['state' => 'ok'] : ['state' => 'waiting'], null];
    }

    private static function schedule(): array
    {
        return settings()['schedule'] ? [['state' => 'ok'], Schedule::overview()] : [['state' => 'off'], null];
    }

    /** Announces the address of the web interface through the mDNS service that Unraid already runs. */
    private static function discovery(): array
    {
        if (!settings()['discovery']) {
            if (is_file(self::AVAHI_FILE)) {
                @unlink(self::AVAHI_FILE);
            }
            return [['state' => 'off'], null];
        }
        if (!is_dir(self::AVAHI_DIR)) {
            return [['state' => 'unavailable', 'reason' => 'no_mdns'], null];
        }
        $nginx = readIni(EMHTTP_STATE . '/nginx.ini')[''] ?? readIni(EMHTTP_STATE . '/nginx.ini');
        $https = ($nginx['NGINX_USESSL'] ?? 'no') !== 'no';
        $port = (int)($nginx[$https ? 'NGINX_PORTSSL' : 'NGINX_PORT'] ?? 0);
        if ($port < 1 || $port > 65535) {
            return [['state' => 'error', 'reason' => 'no_port'], null];
        }
        $xml = "<?xml version=\"1.0\" standalone='no'?>\n"
            . "<!DOCTYPE service-group SYSTEM \"avahi-service.dtd\">\n"
            . "<service-group>\n  <name replace-wildcards=\"yes\">%h</name>\n  <service>\n"
            . "    <type>_raidboard._tcp</type>\n    <port>$port</port>\n"
            . '    <txt-record>v=' . SCHEMA . "</txt-record>\n    <txt-record>https=" . ($https ? 1 : 0)
            . "</txt-record>\n  </service>\n</service-group>\n";
        // avahi watches the folder, so write only when something changed.
        if (@file_get_contents(self::AVAHI_FILE) !== $xml) {
            writeAtomic(self::AVAHI_FILE, $xml, 0644);
        }
        return [['state' => 'ok'], null];
    }
}
