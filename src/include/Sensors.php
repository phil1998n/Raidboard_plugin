<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

require_once __DIR__ . '/Common.php';

/**
 * Fans, graphics cards and ZFS. Reads what the kernel offers and never wakes a disk
 * or a sleeping graphics card. $sys and $proc are other folders only in the tests.
 */
final class Sensors
{
    private const CACHE = RUN_DIR . '/sensors.json';
    private const CPU_CHIPS = ['coretemp', 'k10temp', 'zenpower', 'cpu_thermal'];
    private const GPU_CHIPS = ['amdgpu', 'radeon', 'nouveau', 'i915', 'xe'];

    private static function line(string $path): ?string
    {
        $text = is_file($path) ? @file_get_contents($path, false, null, 0, 256) : false;
        return is_string($text) && trim($text) !== '' ? trim($text) : null;
    }

    private static function number(string $path): ?int
    {
        $text = self::line($path);
        return $text !== null && preg_match('/^-?\d{1,18}$/D', $text) === 1 ? (int)$text : null;
    }

    /** Values that have to be compared with the last run. Losing them does no harm. */
    private static function cache(?array $change = null): array
    {
        try {
            $cache = readJson(self::CACHE) ?? [];
        } catch (Failure) {
            $cache = [];
        }
        if ($change !== null) {
            $next = array_replace($cache, $change);
            if ($next !== $cache) {
                ensureDir(RUN_DIR);
                writeJson(self::CACHE, $next);
            }
        }
        return $cache;
    }

    /** Hottest value of the processor in degrees. */
    public static function cpuTemperature(string $sys = '/sys'): ?float
    {
        $best = null;
        foreach (glob("$sys/class/hwmon/hwmon*") ?: [] as $dir) {
            if (!in_array(self::line("$dir/name"), self::CPU_CHIPS, true)) {
                continue;
            }
            foreach (glob("$dir/temp*_input") ?: [] as $file) {
                $value = self::number($file);
                if ($value !== null && $value > 0 && $value < 150000) {
                    $best = max($best ?? 0, $value);
                }
            }
        }
        return $best === null ? null : round($best / 1000, 1);
    }

    /** @return array<array{name: string, rpm: int}> Empty connectors always report 0, so a fan counts once it has turned. */
    public static function fans(string $sys = '/sys', ?array &$seen = null): array
    {
        $own = $seen === null;
        $known = $own ? (self::cache()['fans'] ?? []) : $seen;
        $before = $known;
        $list = [];
        foreach (glob("$sys/class/hwmon/hwmon*") ?: [] as $dir) {
            $chip = plainText(self::line("$dir/name") ?? '', 30);
            if ($chip === '' || in_array($chip, self::GPU_CHIPS, true)) {
                continue;
            }
            foreach (glob("$dir/fan*_input") ?: [] as $file) {
                $rpm = self::number($file);
                if ($rpm === null || $rpm < 0 || $rpm > 100000 || count($list) >= 40
                    || preg_match('/fan(\d{1,2})_input$/D', $file, $m) !== 1) {
                    continue;
                }
                $key = "$chip/$m[1]";
                if ($rpm > 0) {
                    $known[$key] = true;
                } elseif (!isset($known[$key])) {
                    continue;
                }
                $list[] = ['name' => plainText(self::line("$dir/fan$m[1]_label") ?? "$chip " . $m[1], 40), 'rpm' => $rpm];
            }
        }
        if (!$own) {
            $seen = $known;
        } elseif ($known !== $before) {
            self::cache(['fans' => $known]);
        }
        return $list;
    }

    /** Graphics cards that Unraid itself uses. One that is passed on to a virtual machine is not visible here. */
    public static function gpus(string $sys = '/sys', string $proc = '/proc'): array
    {
        static $once = [];
        return $once["$sys $proc"] ??= self::readGpus($sys, $proc);
    }

    private static function readGpus(string $sys, string $proc): array
    {
        $list = [];
        $nvidia = array_map('basename', glob("$proc/driver/nvidia/gpus/*") ?: []);
        if ($nvidia) {
            $asleep = array_filter($nvidia, fn (string $slot): bool => self::suspended("$sys/bus/pci/devices/$slot"));
            // The program would wake every card, so it is left out while one of them sleeps.
            $list = $asleep ? array_map(fn (string $slot): array => self::gpu("NVIDIA $slot", ['asleep' => in_array($slot, $asleep, true)]), $nvidia)
                : self::parseNvidia(run(['nvidia-smi', '--query-gpu=name,utilization.gpu,memory.used,memory.total,'
                    . 'temperature.gpu,fan.speed,power.draw', '--format=csv,noheader,nounits'], 10) ?? '');
        }
        $names = $counters = [];
        $cache = self::cache();
        foreach (glob("$sys/class/drm/card*") ?: [] as $card) {
            $device = "$card/device";
            $driver = basename((string)@readlink("$device/driver"));
            if (preg_match('/^card\d+$/D', basename($card)) !== 1 || !in_array($driver, self::GPU_CHIPS, true) || count($list) >= 8) {
                continue;
            }
            $slot = basename((string)realpath($device));
            $asleep = self::suspended($device);
            $name = $cache['gpuNames'][$slot] ?? null;
            if ($name === null && !$asleep) {
                $name = self::pciName($slot);
            }
            if ($name !== null) {
                $names[$slot] = $name;
            }
            $name ??= $driver;
            if ($asleep) {
                $list[] = self::gpu($name, ['asleep' => true]);
                continue;
            }
            $hwmon = (glob("$device/hwmon/hwmon*") ?: [''])[0];
            $temperature = self::number("$hwmon/temp1_input");
            $power = self::number("$hwmon/power1_average") ?? self::number("$hwmon/power1_input");
            $load = self::number("$device/gpu_busy_percent");
            if ($load === null) {
                // Intel counts the time that the graphics unit is switched off. The rest of the time it works.
                $idle = self::number("$card/gt/gt0/rc6_residency_ms") ?? self::number("$card/power/rc6_residency_ms")
                    ?? self::number("$device/tile0/gt0/gtidle/idle_residency_ms");
                $now = (int)(hrtime(true) / 1000000);
                if ($idle !== null) {
                    $before = $cache['gpuIdle'][$slot] ?? null;
                    if (is_array($before) && $now >= $before[1] && $now - $before[1] < 60000) {
                        $counters[$slot] = $before; // too short to say anything new
                    } else {
                        $counters[$slot] = [$idle, $now, self::share($before, $idle, $now)];
                    }
                    $load = $counters[$slot][2];
                }
            }
            $list[] = self::gpu($name, [
                'load' => $load,
                'memoryUsed' => self::number("$device/mem_info_vram_used"),
                'memoryTotal' => self::number("$device/mem_info_vram_total"),
                'temperature' => $temperature === null ? null : intdiv($temperature, 1000),
                'fanRpm' => self::number("$hwmon/fan1_input"),
                'power' => $power === null ? null : round($power / 1000000, 1),
            ]);
        }
        if ($names || $counters) {
            self::cache(['gpuNames' => $names, 'gpuIdle' => $counters]);
        }
        return $list;
    }

    private static function suspended(string $device): bool
    {
        return in_array(self::line("$device/power/runtime_status"), ['suspended', 'suspending'], true);
    }

    /** Busy share in percent since the last run. */
    public static function share(mixed $before, int $idle, int $now): ?int
    {
        if (!is_array($before) || $now <= $before[1] || $idle < $before[0]) {
            return null;
        }
        return (int)round(max(0, min(100, 100 - 100 * ($idle - $before[0]) / ($now - $before[1]))));
    }

    private static function gpu(string $name, array $values): array
    {
        return array_replace([
            'name' => plainText($name, 60), 'asleep' => false, 'load' => null, 'memoryUsed' => null, 'memoryTotal' => null,
            'temperature' => null, 'fanPercent' => null, 'fanRpm' => null, 'power' => null,
        ], $values);
    }

    private static function pciName(string $slot): ?string
    {
        if (preg_match('/^[0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7]$/D', $slot) !== 1) {
            return null;
        }
        return preg_match('/^\S+ "[^"]*" "([^"]*)" "([^"]*)"/', run(['lspci', '-mm', '-s', $slot], 5) ?? '', $m) === 1
            ? preg_replace('/ (Corporation|Inc\.|Technologies)/', '', "$m[1] ") . $m[2] : null;
    }

    public static function parseNvidia(string $csv): array
    {
        $list = [];
        foreach (explode("\n", trim($csv)) as $line) {
            $fields = array_map('trim', explode(',', $line));
            if (count($fields) !== 7 || count($list) >= 8) {
                continue;
            }
            $number = fn (int $i, float $max): ?float => is_numeric($fields[$i]) && (float)$fields[$i] >= 0 && (float)$fields[$i] <= $max
                ? (float)$fields[$i] : null;
            $whole = fn (int $i, float $max, int $factor = 1): ?int => ($value = $number($i, $max)) === null ? null : (int)$value * $factor;
            $list[] = self::gpu($fields[0], [
                'load' => $whole(1, 100),
                'memoryUsed' => $whole(2, 1e7, 1048576),
                'memoryTotal' => $whole(3, 1e7, 1048576),
                'temperature' => $whole(4, 200),
                'fanPercent' => $whole(5, 200),
                'power' => $number(6, 5000),
            ]);
        }
        return $list;
    }

    /** @return array{pools: array, cache: ?array}|null null without ZFS */
    public static function zfs(string $proc = '/proc'): ?array
    {
        $dir = "$proc/spl/kstat/zfs";
        $states = [];
        foreach (glob("$dir/*/state") ?: [] as $file) {
            $name = basename(dirname($file));
            if (preg_match('/^[A-Za-z][A-Za-z0-9_.: -]{0,60}$/D', $name) === 1 && count($states) < 40) {
                $states[$name] = plainText(self::line($file) ?? 'UNKNOWN', 20);
            }
        }
        if (!$states) {
            return null;
        }
        // The programs would hang on a pool that has lost its disks. Its state is known without them.
        $ask = !in_array('SUSPENDED', $states, true);
        $sizes = $ask ? self::parsePoolList(run(['zpool', 'list', '-Hp', '-o', 'name,size,allocated,free,fragmentation'], 10) ?? '') : [];
        $details = $ask ? self::parsePoolStatus(run(['zpool', 'status'], 10) ?? '') : [];
        $none = ['size' => null, 'used' => null, 'free' => null, 'fragmentation' => null];
        $pools = [];
        foreach ($states as $name => $state) {
            $pools[] = ['name' => (string)$name, 'state' => $state] + ($sizes[$name] ?? $none)
                + ($details[$name] ?? ['scan' => null, 'faulty' => null, 'errors' => null]);
        }
        $arc = [];
        foreach (@file("$dir/arcstats", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^(size|c_max|hits|misses)\s+\d+\s+(\d{1,18})$/D', $line, $m) === 1) {
                $arc[$m[1]] = (int)$m[2];
            }
        }
        $asked = ($arc['hits'] ?? 0) + ($arc['misses'] ?? 0);
        return ['pools' => $pools, 'cache' => isset($arc['size']) ? [
            'size' => $arc['size'],
            'max' => $arc['c_max'] ?? null,
            'hitPercent' => $asked > 0 ? round(100 * $arc['hits'] / $asked, 1) : null,
        ] : null];
    }

    public static function parsePoolList(string $text): array
    {
        $pools = [];
        foreach (explode("\n", $text) as $line) {
            $fields = explode("\t", $line);
            if (count($fields) === 5) {
                $number = fn (string $text): ?int => preg_match('/^(\d{1,18})%?$/D', $text, $m) === 1 ? (int)$m[1] : null;
                $pools[$fields[0]] = [
                    'size' => $number($fields[1]), 'used' => $number($fields[2]),
                    'free' => $number($fields[3]), 'fragmentation' => $number($fields[4]),
                ];
            }
        }
        return $pools;
    }

    /** Device names hold serial numbers, so only their number and their errors are passed on. */
    public static function parsePoolStatus(string $text): array
    {
        $pools = [];
        foreach (preg_split('/^\s*pool: /m', $text) ?: [] as $i => $part) {
            if ($i === 0) {
                continue;
            }
            $name = trim((string)strtok($part, "\n"));
            $scan = null;
            if (preg_match('/^\s*scan: (scrub|resilver)(.*?)(?=^\s*(?:config|status|action|see|errors|expand|remove|checkpoint|dedup): ?)/ms', $part, $m) === 1) {
                $scan = [
                    'type' => $m[1],
                    'state' => match (true) {
                        str_contains($m[2], 'in progress') => 'running',
                        str_contains($m[2], 'paused') => 'paused',
                        str_contains($m[2], 'canceled') => 'canceled',
                        default => 'done',
                    },
                    'percent' => preg_match('/([\d.]{1,6})% done/', $m[2], $n) === 1 ? (float)$n[1] : null,
                    'errors' => preg_match('/with (\d{1,15}) errors/', $m[2], $n) === 1 ? (int)$n[1] : null,
                    'time' => preg_match('/\b(?:on|since) (\w{3} \w{3}\s+\d{1,2} [\d:]{8} \d{4})/', $m[2], $n) === 1
                        ? (strtotime($n[1]) ?: null) : null,
                ];
            }
            $faulty = $errors = 0;
            $config = preg_match('/^\s*NAME\s+STATE\s+READ\s+WRITE\s+CKSUM\s*$(.*?)(?=^errors:|\z)/ms', $part, $m) === 1 ? $m[1] : '';
            foreach (explode("\n", $config) as $line) {
                if (preg_match('/^\s+(\S+)\s+(ONLINE|DEGRADED|FAULTED|OFFLINE|UNAVAIL|REMOVED)\s+(\S+)\s+(\S+)\s+(\S+)/', $line, $n) === 1) {
                    $isGroup = $n[1] === $name || preg_match('/^(mirror|raidz\d?|draid|spare|replacing|logs|cache|special|dedup)(-|\d|$)/', $n[1]) === 1;
                    if (!$isGroup) {
                        $faulty += $n[2] === 'ONLINE' ? 0 : 1;
                        $errors += [$n[3], $n[4], $n[5]] === ['0', '0', '0'] ? 0 : 1;
                    }
                }
            }
            $lost = preg_match('/^errors: (?!No known data errors)\S/m', $part) === 1;
            $pools[$name] = ['scan' => $scan, 'faulty' => $faulty, 'errors' => $lost ? 'data' : ($errors > 0 ? 'devices' : 'none')];
        }
        return $pools;
    }
}
