<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

require_once __DIR__ . '/Common.php';
require_once __DIR__ . '/Texts.php';

/**
 * Planned actions. There is a fixed list of them and no way to run a command of one's own.
 *
 * An action runs at most once for each planned time. That is written to the boot drive before
 * it starts, so a restart can never lead to the next one. What was missed is not made up for.
 */
final class Schedule
{
    public const ACTIONS = ['container_start', 'container_stop', 'container_restart', 'shutdown', 'reboot'];
    private const FILE = 'schedule.json';
    private const STATE = RUN_DIR . '/schedule.json';
    private const MAX_JOBS = 20;
    private const ANNOUNCE = 600;   // seconds before a restart or shutdown
    private const GRACE = 600;      // how late an action may still start
    private const MIN_UPTIME = 600; // the clock can be wrong right after the start
    private const LEAD = 120;       // the earliest time a new plan can mean
    private const KEY = 'Y-m-d H:i';
    private static bool $hasFinished = false;

    /** @return array<array> plans by id */
    public static function jobs(): array
    {
        $jobs = [];
        foreach (stored(self::FILE) ?? [] as $id => $job) {
            if (!is_array($job) || !self::valid($job)) {
                throw new Failure('damaged', self::FILE);
            }
            $jobs[(string)$id] = $job;
        }
        return $jobs;
    }

    private static function valid(array $job): bool
    {
        $hasDays = is_array($job['days'] ?? null) && $job['days'] && !array_diff($job['days'], range(1, 7));
        $hasDate = is_string($job['date'] ?? null) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $job['date'], $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
        $target = $job['target'] ?? null;
        return in_array($job['action'] ?? null, self::ACTIONS, true)
            && (self::isPower($job) ? $target === '' : is_string($target) && self::isContainerName($target))
            && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', (string)($job['time'] ?? '')) === 1
            && $hasDays !== $hasDate && is_bool($job['enabled'] ?? null) && is_int($job['created'] ?? null)
            && is_string($job['done'] ?? null) && is_string($job['skip'] ?? null);
    }

    private static function isPower(array $job): bool
    {
        return in_array($job['action'], ['shutdown', 'reboot'], true);
    }

    private static function isContainerName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name) === 1;
    }

    private static function checkId(string $id): string
    {
        if (preg_match('/^[0-9a-f]{16}$/D', $id) !== 1) {
            throw new Failure('invalid', 'id');
        }
        return $id;
    }

    /** Adds a plan or replaces the one with the same id, so a repeated request does no harm. */
    public static function save(array $input): void
    {
        $text = fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
        $id = self::checkId($text('id'));
        $job = [
            'action' => $text('job'), 'target' => $text('target'), 'time' => $text('time'),
            'days' => null, 'date' => null, 'enabled' => true, 'created' => time(), 'done' => '', 'skip' => '',
        ];
        if ($text('days') !== '') {
            if (preg_match('/^[1-7](,[1-7]){0,6}$/D', $text('days')) !== 1) {
                throw new Failure('invalid', 'days');
            }
            $job['days'] = array_values(array_unique(array_map('intval', explode(',', $text('days')))));
            sort($job['days']);
        }
        if ($text('date') !== '') {
            $job['date'] = $text('date');
        }
        if (!self::valid($job)) {
            throw new Failure('invalid', 'plan');
        }
        $next = self::next($job, new \DateTimeImmutable('now', localZone()));
        if ($next === null || $next->getTimestamp() > time() + 366 * 86400) {
            throw new Failure('past');
        }
        if (!self::isPower($job) && self::containerState($job['target']) === null) {
            throw new Failure('no_container');
        }
        $old = date('Y-m-d', time() - 7 * 86400);
        self::change(function (array $jobs) use ($id, $job, $old): array {
            // Single plans stay visible for a week after their day.
            $jobs = array_filter($jobs, fn (array $job): bool => $job['date'] === null || $job['date'] >= $old);
            if (!isset($jobs[$id]) && count($jobs) >= self::MAX_JOBS) {
                throw new Failure('too_many_plans');
            }
            $job['done'] = $jobs[$id]['done'] ?? '';
            $jobs[$id] = $job;
            return $jobs;
        });
        self::forget($id);
        logLine("plan $id saved: {$job['action']} {$job['target']} {$job['time']} " . ($job['date'] ?? 'on days ' . implode(',', $job['days'])));
    }

    public static function remove(string $id): void
    {
        self::checkId($id);
        self::change(function (array $jobs) use ($id): array {
            self::known($jobs, $id);
            unset($jobs[$id]);
            return $jobs;
        });
        self::forget($id);
        logLine("plan $id removed");
    }

    public static function enable(string $id, bool $enabled): void
    {
        self::checkId($id);
        self::change(function (array $jobs) use ($id, $enabled): array {
            self::known($jobs, $id);
            if ($jobs[$id]['enabled'] !== $enabled) {
                $jobs[$id] = ['enabled' => $enabled, 'created' => time(), 'skip' => ''] + $jobs[$id];
                if ($enabled && self::next($jobs[$id], new \DateTimeImmutable('now', localZone())) === null) {
                    throw new Failure('past');
                }
            }
            return $jobs;
        });
        self::forget($id);
        logLine("plan $id switched " . ($enabled ? 'on' : 'off'));
    }

    /** Leaves out the next time only, or takes that back. */
    public static function skip(string $id, bool $skip): void
    {
        self::checkId($id);
        $now = new \DateTimeImmutable('now', localZone());
        self::change(function (array $jobs) use ($id, $skip, $now): array {
            self::known($jobs, $id);
            $next = $jobs[$id]['enabled'] ? self::next($jobs[$id], $now->modify('-' . self::GRACE . ' seconds')) : null;
            $jobs[$id]['skip'] = $skip && $next !== null ? $next->format(self::KEY) : '';
            return $jobs;
        });
        logLine("plan $id: " . ($skip ? 'next time is left out' : 'next time is not left out'));
    }

    private static function known(array $jobs, string $id): void
    {
        if (!isset($jobs[$id])) {
            throw new Failure('unknown_plan');
        }
    }

    private static function change(callable $change): void
    {
        withLock('config', function () use ($change): void {
            $before = self::jobs();
            $after = $change($before);
            if ($after !== $before) {
                store(self::FILE, $after);
            }
        });
    }

    /** The first planned time from $from on that has not been dealt with. A time that the clock change leaves out does not count. */
    public static function next(array $job, \DateTimeImmutable $from): ?\DateTimeImmutable
    {
        $zone = $from->getTimezone();
        $dates = $job['date'] !== null ? [$job['date']]
            : array_map(fn (int $i): string => $from->setTime(12, 0)->modify("+$i days")->format('Y-m-d'), range(0, 14));
        foreach ($dates as $date) {
            $at = new \DateTimeImmutable("$date {$job['time']}:00", $zone);
            $key = "$date {$job['time']}";
            if ($at->format(self::KEY) === $key && $at >= $from && $job['done'] !== $key
                && $at->getTimestamp() >= $job['created'] + self::LEAD
                && ($job['days'] === null || in_array((int)$at->format('N'), $job['days'], true))) {
                return $at;
            }
        }
        return null;
    }

    /** What the app shows. */
    public static function overview(): array
    {
        $zone = localZone();
        $now = new \DateTimeImmutable('now', $zone);
        $state = self::state();
        $list = [];
        foreach (self::jobs() as $id => $job) {
            $next = $job['enabled'] ? self::next($job, $now) : null;
            $list[] = [
                'id' => (string)$id, 'action' => $job['action'], 'target' => $job['target'], 'time' => $job['time'],
                'days' => $job['days'], 'date' => $job['date'], 'enabled' => $job['enabled'],
                'next' => $next?->getTimestamp(), 'skipped' => $next !== null && $job['skip'] === $next->format(self::KEY),
                'last' => $state['last'][$id] ?? null,
            ];
        }
        return ['zone' => $zone->getName(), 'plans' => $list];
    }

    private static function state(): array
    {
        try {
            $state = readJson(self::STATE) ?? [];
        } catch (Failure) {
            $state = [];
        }
        return ['announced' => (array)($state['announced'] ?? []), 'last' => (array)($state['last'] ?? [])];
    }

    private static function changeState(callable $change): void
    {
        withLock('plans', function () use ($change): void {
            $before = self::state();
            $after = $change($before);
            if ($after !== $before) {
                writeJson(self::STATE, $after);
            }
        });
    }

    private static function forget(string $id): void
    {
        self::changeState(function (array $state) use ($id): array {
            unset($state['announced'][$id], $state['last'][$id]);
            return $state;
        });
    }

    private static function uptime(): int
    {
        return (int)(float)@file_get_contents('/proc/uptime', false, null, 0, 32);
    }

    /** Runs every minute while there is a plan. Returns whether there is something new to show. */
    public static function tick(?int $time = null, ?int $uptime = null): bool
    {
        self::$hasFinished = false;
        $time ??= time();
        if (!settings()['schedule'] || ($uptime ?? self::uptime()) < self::MIN_UPTIME) {
            return false;
        }
        withLock('tick', function () use ($time): bool {
            $now = (new \DateTimeImmutable("@$time"))->setTimezone(localZone());
            $jobs = array_filter(self::jobs(), fn (array $job): bool => $job['enabled']);
            // Containers first: after a shutdown nothing else would run.
            uasort($jobs, fn (array $a, array $b): int => self::isPower($a) <=> self::isPower($b));
            foreach ($jobs as $id => $job) {
                $id = (string)$id;
                $at = self::next($job, $now->modify('-' . self::GRACE . ' seconds'));
                if ($at === null) {
                    continue;
                }
                try {
                    if ($at <= $now) {
                        self::due($id, $at->format(self::KEY));
                    } elseif (self::isPower($job) && $at->getTimestamp() - $time <= self::ANNOUNCE) {
                        self::announce($id, $job, $at);
                    }
                } catch (\Throwable $e) {
                    self::finish($id, $job, 'failed', $e instanceof Failure ? $e->reason : 'internal');
                    logLine("plan $id: " . $e->getMessage());
                }
            }
            return true;
        }, false);
        return self::$hasFinished;
    }

    private static function announce(string $id, array $job, \DateTimeImmutable $at): void
    {
        $key = $at->format(self::KEY);
        if ($job['skip'] === $key || (self::state()['announced'][$id] ?? '') === $key) {
            return;
        }
        self::notify(plainT("announce_{$job['action']}", $at->format('H:i')), plainT('announce_note'));
        self::changeState(function (array $state) use ($id, $key): array {
            $state['announced'][$id] = $key;
            return $state;
        });
    }

    private static function due(string $id, string $key): void
    {
        // Look again with the lock held: it may have been changed or cancelled this very second.
        $job = null;
        $isSkipped = false;
        self::change(function (array $jobs) use ($id, $key, &$job, &$isSkipped): array {
            $found = $jobs[$id] ?? null;
            if ($found === null || !$found['enabled'] || $found['done'] === $key || !str_ends_with($key, " {$found['time']}")
                || ($found['date'] !== null && !str_starts_with($key, $found['date']))
                || ($found['days'] !== null && !in_array((int)date_create($key)->format('N'), $found['days'], true))) {
                return $jobs;
            }
            $job = $found;
            $isSkipped = $found['skip'] === $key;
            $jobs[$id] = ['done' => $key, 'skip' => '', 'enabled' => $found['date'] === null] + $found;
            return $jobs;
        });
        if ($job === null) {
            return;
        }
        if ($isSkipped) {
            self::finish($id, $job, 'skipped', 'cancelled');
        } elseif (self::isPower($job)) {
            self::power($id, $job, $key);
        } else {
            self::container($id, $job);
        }
    }

    private static function power(string $id, array $job, string $key): void
    {
        $reason = match (true) {
            (self::state()['announced'][$id] ?? '') !== $key => 'not_announced',
            self::arrayIsBusy() => 'array_busy',
            self::moverRuns() => 'mover',
            default => null,
        };
        if ($reason !== null) {
            self::finish($id, $job, 'skipped', $reason);
            return;
        }
        self::finish($id, $job, 'done');
        // The same commands as Unraid's own buttons. They stop the array first.
        run([$job['action'] === 'reboot' ? '/sbin/reboot' : '/sbin/poweroff', '-n'], 60) ?? throw new Failure('refused');
    }

    /** A parity check, a rebuild or a disk being cleared must not be cut off. */
    private static function arrayIsBusy(): bool
    {
        $var = readIni(EMHTTP_STATE . '/var.ini');
        // If Unraid's own values are missing, better do nothing.
        return !isset($var['fsState']) || (float)($var['mdResyncPos'] ?? 0) > 0
            || !in_array($var['fsState'], ['Started', 'Stopped'], true);
    }

    private static function moverRuns(): bool
    {
        $pid = trim((string)@file_get_contents('/var/run/mover.pid', false, null, 0, 16));
        return ctype_digit($pid) && is_dir("/proc/$pid");
    }

    private static function container(string $id, array $job): void
    {
        $state = self::containerState($job['target']);
        $verb = substr($job['action'], strlen('container_'));
        if ($state === null) {
            self::finish($id, $job, 'failed', 'no_container');
        } elseif ($verb === 'restart' && $state !== 'running') {
            // Someone has stopped it on purpose, so it stays that way.
            self::finish($id, $job, 'skipped', 'not_running');
        } elseif (($verb === 'start') === ($state === 'running') && $verb !== 'restart') {
            self::finish($id, $job, 'done');
        } else {
            $ok = run(['docker', $verb, '--', $job['target']], 150) !== null;
            self::finish($id, $job, $ok ? 'done' : 'failed', $ok ? '' : 'docker');
        }
    }

    /** Null if there is no such container or Docker does not run. */
    private static function containerState(string $name): ?string
    {
        $state = trim(run(['docker', 'container', 'inspect', '--format', '{{.State.Status}}', '--', $name], 15) ?? '');
        return $state === '' ? null : $state;
    }

    private static function finish(string $id, array $job, string $outcome, string $reason = ''): void
    {
        logLine("plan $id: {$job['action']} {$job['target']} $outcome $reason");
        self::$hasFinished = true;
        try {
            self::changeState(function (array $state) use ($id, $outcome, $reason): array {
                $state['last'][$id] = ['time' => time(), 'outcome' => $outcome, 'reason' => $reason ?: null];
                return $state;
            });
        } catch (Failure $e) {
            logLine('result not saved: ' . $e->getMessage());
        }
        if ($outcome !== 'done' && $reason !== 'cancelled') {
            self::notify(plainT('plan_not_done', trim(plainT($job['action']) . " {$job['target']}")), plainT($reason));
        }
    }

    /** Through Unraid itself, so that the message also shows up there and in every other agent. */
    private static function notify(string $subject, string $text): void
    {
        run(['/usr/local/emhttp/webGui/scripts/notify', '-e', 'Raidboard', '-s', $subject, '-d', $text,
            '-i', 'warning', '-l', '/Settings/Raidboard'], 30);
    }
}
