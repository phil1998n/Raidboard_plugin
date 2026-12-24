<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

require_once __DIR__ . '/Sensors.php';

/**
 * Measured values of the last day, week and eight weeks, each with a fixed number of points.
 * Kept in memory. A packed copy goes to the boot drive once a day and when the array stops.
 */
final class History
{
    /** Step in seconds and number of points. Every step is a multiple of the one before. */
    public const TIERS = ['day' => [300, 288], 'week' => [1800, 336], 'weeks' => [10800, 448]];
    private const FILE = RUN_DIR . '/history.json';
    private const SAVED = CONFIG_DIR . '/history.json.gz';
    private const MAX_BYTES = 4194304;
    private const MAX_SERIES = 60;
    private const SAVE_INTERVAL = 86400;

    public static function publicFile(string $tier): string
    {
        return "/var/log/raidboard-$tier.json";
    }

    private static function valid(mixed $data): bool
    {
        if (!is_array($data) || !is_array($data['tiers'] ?? null)) {
            return false;
        }
        foreach (self::TIERS as $name => [, $count]) {
            $tier = $data['tiers'][$name] ?? null;
            if (!is_array($tier) || !is_int($tier['end'] ?? null) || !is_array($tier['series'] ?? null)) {
                return false;
            }
            foreach ($tier['series'] as $values) {
                if (!is_array($values) || !array_is_list($values) || count($values) !== $count) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function load(): array
    {
        try {
            $data = readJson(self::FILE, self::MAX_BYTES);
        } catch (Failure) {
            $data = null;
        }
        if (self::valid($data)) {
            return $data;
        }
        $packed = is_file(self::SAVED) ? @file_get_contents(self::SAVED, false, null, 0, 1048576) : false;
        $text = is_string($packed) ? @gzdecode($packed, self::MAX_BYTES) : false;
        $data = is_string($text) ? json_decode($text, true, 32) : null;
        if (self::valid($data)) {
            unset($data['cpu']); // the counters start again with the server
            return $data;
        }
        return ['tiers' => array_map(fn (): array => ['end' => 0, 'series' => []], self::TIERS), 'saved' => time(), 'behind' => 0];
    }

    /** Takes one measurement and writes the files for the app. */
    public static function collect(): void
    {
        $data = self::load();
        $stat = preg_match('/^cpu\s+([\d ]+)/', (string)@file_get_contents('/proc/stat', false, null, 0, 512), $m) === 1
            ? array_map('intval', explode(' ', trim($m[1]))) : [];
        $values = self::measure($data['cpu'] ?? null, $stat);
        $data['cpu'] = $stat;
        $data = self::add($data, $values, time());
        ensureDir(STATUS_TMP_DIR);
        foreach (self::TIERS as $name => [$step, $count]) {
            $tier = $data['tiers'][$name];
            writeJson(self::publicFile($name), [
                'schema' => SCHEMA, 'step' => $step, 'start' => ($tier['end'] - $count + 1) * $step, 'series' => (object)$tier['series'],
            ], 0600, STATUS_TMP_DIR);
        }
        if (time() - (int)($data['saved'] ?? 0) >= self::SAVE_INTERVAL) {
            $data['saved'] = time();
            self::write($data);
        }
        writeJson(self::FILE, $data);
    }

    /** Called when the array stops, so that a normal restart loses nothing. */
    public static function save(): void
    {
        $data = readJson(self::FILE, self::MAX_BYTES);
        if (self::valid($data)) {
            self::write($data);
        }
    }

    private static function write(array $data): void
    {
        try {
            ensureConfigDir();
            writeAtomic(self::SAVED, (string)gzencode(encodeJson($data), 6));
        } catch (Failure $e) {
            logLine('history not saved: ' . $e->getMessage());
        }
    }

    /** @return array<string, int|float> */
    private static function measure(?array $before, array $stat): array
    {
        $values = ['cpu' => self::cpuLoad($before, $stat)];
        $memory = (string)@file_get_contents('/proc/meminfo', false, null, 0, 4096);
        if (preg_match('/^MemTotal:\s+(\d+)/m', $memory, $total) === 1 && preg_match('/^MemAvailable:\s+(\d+)/m', $memory, $free) === 1
            && (int)$total[1] > 0) {
            $values['ram'] = 100 - 100 * (int)$free[1] / (int)$total[1];
        }
        $values['cpuTemp'] = Sensors::cpuTemperature();
        foreach (Sensors::gpus() as $i => $gpu) {
            $values["gpuLoad:$i"] = $gpu['load'];
            $values["gpuTemp:$i"] = $gpu['temperature'];
        }
        $used = $size = [];
        foreach (readIni(EMHTTP_STATE . '/disks.ini') as $disk) {
            $name = is_array($disk) ? (string)($disk['name'] ?? '') : '';
            if (!is_array($disk) || preg_match('/^[A-Za-z0-9_~-][A-Za-z0-9._~-]{0,63}$/D', $name) !== 1) {
                continue;
            }
            if (is_numeric($disk['temp'] ?? null) && ($disk['type'] ?? '') !== 'Flash') {
                $values["temp:$name"] = (int)$disk['temp'];
            }
            $group = match ($disk['type'] ?? '') {
                'Data' => 'array',
                'Cache' => $name,
                default => null,
            };
            if ($group !== null && is_numeric($disk['fsUsed'] ?? null) && is_numeric($disk['fsFree'] ?? null)) {
                $used[$group] = ($used[$group] ?? 0) + (float)$disk['fsUsed'];
                $size[$group] = ($size[$group] ?? 0) + (float)$disk['fsUsed'] + (float)$disk['fsFree'];
            }
        }
        foreach ($size as $group => $bytes) {
            if ($bytes > 0) {
                $values["use:$group"] = 100 * $used[$group] / $bytes;
            }
        }
        return array_filter($values, fn ($value): bool => $value !== null);
    }

    /** Load of the processor in percent since the last run. */
    public static function cpuLoad(?array $before, array $now): ?float
    {
        if ($before === null || count($now) < 5 || count($before) !== count($now)) {
            return null;
        }
        // guest time is already part of user time
        $total = array_sum(array_slice($now, 0, 8)) - array_sum(array_slice($before, 0, 8));
        $idle = $now[3] + $now[4] - $before[3] - $before[4];
        return $total > 0 && $idle >= 0 && $idle <= $total ? 100 - 100 * $idle / $total : null;
    }

    /** Adds one measurement. Works on its input only, so it can be tested with any time. */
    public static function add(array $data, array $values, int $time): array
    {
        $end = $data['tiers']['day']['end'];
        $now = intdiv($time, self::TIERS['day'][0]);
        if ($now < $end) {
            // After a start the clock can be wrong for a moment. Give it an hour before the newer values go.
            $data['behind'] = (int)($data['behind'] ?? 0) + 1;
            if ($data['behind'] < 12) {
                return $data;
            }
        }
        $data['behind'] = 0;
        $finer = null;
        foreach (self::TIERS as $name => [$step, $count]) {
            $tier = &$data['tiers'][$name];
            $index = intdiv($time, $step);
            $tier['series'] = self::shift($tier['series'], $index - $tier['end'], $count);
            $tier['end'] = $index;
            if ($finer === null) {
                foreach ($values as $key => $value) {
                    if (isset($tier['series'][$key]) || count($tier['series']) < self::MAX_SERIES) {
                        $tier['series'][$key] ??= array_fill(0, $count, null);
                        $tier['series'][$key][$count - 1] = self::round($value);
                    }
                }
            } else {
                // The newest point of this level is made from the points of the level before that belong to it.
                [$fineName, $fineStep, $fineCount] = $finer;
                $points = intdiv($time, $fineStep) - intdiv($index * $step, $fineStep) + 1;
                foreach ($data['tiers'][$fineName]['series'] as $key => $all) {
                    $part = array_filter(array_slice($all, -min($points, $fineCount)), fn ($value): bool => $value !== null);
                    if ($part && (isset($tier['series'][$key]) || count($tier['series']) < self::MAX_SERIES)) {
                        $tier['series'][$key] ??= array_fill(0, $count, null);
                        $isPeak = preg_match('/^(cpuTemp$|gpuTemp:|temp:)/', $key) === 1;
                        $tier['series'][$key][$count - 1] = self::round($isPeak ? max($part) : array_sum($part) / count($part));
                    }
                }
            }
            $finer = [$name, $step, $count];
            unset($tier);
        }
        return $data;
    }

    private static function round(int|float $value): int|float
    {
        $rounded = round($value, 1);
        return $rounded === floor($rounded) ? (int)$rounded : $rounded;
    }

    /** Moves every series on by $by points. Series without any value left are dropped. */
    private static function shift(array $series, int $by, int $count): array
    {
        if ($by !== 0) {
            foreach ($series as $key => $values) {
                $kept = $by > 0 ? array_slice($values, min($by, $count)) : array_slice($values, 0, max(0, $count + $by));
                $gap = array_fill(0, $count - count($kept), null);
                $series[$key] = $by > 0 ? [...$kept, ...$gap] : [...$gap, ...$kept];
            }
        }
        return array_filter($series, fn (array $values): bool => (bool)array_filter($values, fn ($value): bool => $value !== null));
    }
}
