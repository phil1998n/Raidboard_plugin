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
    private const ANNOUNCE = 780;   // seconds before a restart or shutdown, so there is time to try again
    private const GRACE = 600;      // how late an action may still start
    private const MIN_UPTIME = 600; // the clock can be wrong right after the start
    private const LEAD = 240;       // the earliest time a new plan can mean
    private const LEAD_POWER = 720; // the same for a restart or shutdown, which must be announced
    private const NOTICE = 600;     // the least time between the announcement and a restart or shutdown
    private const KEY = 'Y-m-d H:i';
    private static bool $hasFinished = false;

    /**
     * Planned actions run only with settings that can be read right now. Everything else may go on
     * with the copy in memory, but here an old "on" could restart the server.
     */
    public static function isOn(): bool
    {
        return scheduleSwitch(stored('settings.json'));
    }

    /** What an announcement is valid for: any change to the plan makes it another one. */
    private static function revision(array $job): string
    {
        return hash('sha256', encodeJson([$job['action'], $job['target'], $job['time'], $job['days'], $job['date'], $job['created']]));
    }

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
            && array_key_exists('days', $job) && array_key_exists('date', $job)
            && (($hasDays && $job['date'] === null) || ($hasDate && $job['days'] === null))
            && is_bool($job['enabled'] ?? null) && is_int($job['created'] ?? null)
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
        $text = static function (string $key) use ($input): string {
            if (array_key_exists($key, $input) && !is_string($input[$key])) {
                throw new Failure('invalid', $key);
            }
            return $input[$key] ?? '';
        };
        $id = self::checkId($text('id'));
        $enabled = match ($text('enabled')) {
            '' => null,
            '1' => true,
            '0' => false,
            default => throw new Failure('invalid', 'enabled'),
        };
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
        $oldest = date('Y-m-d', time() - 7 * 86400);
        self::change(function (array $jobs) use ($id, $job, $oldest, $enabled): array {
            // Single plans stay visible for a week after their day.
            $jobs = array_filter($jobs, fn (array $job): bool => $job['date'] === null || $job['date'] >= $oldest);
            if (!isset($jobs[$id]) && count($jobs) >= self::MAX_JOBS) {
                throw new Failure('too_many_plans');
            }
            $old = $jobs[$id] ?? null;
            $job['done'] = self::settled($old['done'] ?? '');
            // A single plan is switched off by running. Every other one that is off was switched off by someone and stays that way.
            $hasRun = $old !== null && $old['date'] !== null && $old['done'] >= "{$old['date']} {$old['time']}";
            $job['enabled'] = $enabled ?? ($old === null || $old['enabled'] || $hasRun);
            $jobs[$id] = $job;
            return $jobs;
        }, $id);
        logLine("plan $id saved: {$job['action']} {$job['target']} {$job['time']} " . ($job['date'] ?? 'on days ' . implode(',', $job['days'])));
    }

    /** The way out when the file cannot be read any more. Does nothing to a good one. */
    public static function reset(): void
    {
        withLock('config', function (): void {
            try {
                self::jobs();
            } catch (Failure $e) {
                if ($e->reason !== 'damaged') {
                    throw $e;
                }
                store(self::FILE, []);
                self::changeState(fn (array $state): array => ['announced' => [], 'failed' => [], 'last' => []] + $state);
                logLine('damaged plans removed');
            }
        });
    }

    public static function remove(string $id): void
    {
        self::checkId($id);
        self::change(function (array $jobs) use ($id): array {
            self::known($jobs, $id);
            unset($jobs[$id]);
            return $jobs;
        }, $id);
        logLine("plan $id removed");
    }

    public static function enable(string $id, bool $enabled): void
    {
        self::checkId($id);
        self::change(function (array $jobs) use ($id, $enabled): array {
            self::known($jobs, $id);
            if ($jobs[$id]['enabled'] !== $enabled) {
                $jobs[$id] = ['enabled' => $enabled, 'created' => time(), 'skip' => '', 'done' => self::settled($jobs[$id]['done'])] + $jobs[$id];
                if ($enabled && self::next($jobs[$id], new \DateTimeImmutable('now', localZone())) === null) {
                    throw new Failure('past');
                }
            }
            return $jobs;
        }, $id);
        logLine("plan $id switched " . ($enabled ? 'on' : 'off'));
    }

    /** After all plans were switched off, what was due meanwhile is over. Must run before they are switched on again. */
    public static function resume(): void
    {
        self::change(fn (array $jobs): array => array_map(fn (array $job): array => ['created' => time()] + $job, $jobs));
        self::changeState(fn (array $state): array => ['announced' => []] + $state);
    }

    /**
     * Leaves out the next time only, or takes that back. $shown is the time that was on the screen:
     * if that is no longer the next one, nothing happens, because another one was meant.
     */
    public static function skip(string $id, bool $skip, ?int $shown = null): void
    {
        self::checkId($id);
        $now = new \DateTimeImmutable('now', localZone());
        $state = self::state();
        self::change(function (array $jobs) use ($id, $skip, $shown, $now, $state): array {
            self::known($jobs, $id);
            $next = self::upcoming($id, $jobs[$id], $now, $state);
            if ($shown !== null && $next?->getTimestamp() !== $shown) {
                throw new Failure('past');
            }
            $jobs[$id]['skip'] = $skip && $next !== null ? $next->format(self::KEY) : '';
            return $jobs;
        });
        logLine("plan $id: " . ($skip ? 'next time is left out' : 'next time is not left out'));
    }

    /** If the clock was once ahead, a time in the future counts as done. Saving a plan anew frees it from that. */
    private static function settled(string $done): string
    {
        return min($done, (new \DateTimeImmutable('now', localZone()))->format(self::KEY));
    }

    private static function known(array $jobs, string $id): void
    {
        if (!isset($jobs[$id])) {
            throw new Failure('unknown_plan');
        }
    }

    private static function change(callable $change, ?string $forgetOnChange = null): void
    {
        withLock('config', function () use ($change, $forgetOnChange): void {
            $before = self::jobs();
            $after = $change($before);
            if ($after !== $before) {
                store(self::FILE, $after);
                // Keep invalidation under the same config lock. A no-op keeps all state.
                if ($forgetOnChange !== null) {
                    self::forget($forgetOnChange);
                }
            }
        });
    }

    /** The first planned time from $from on that comes after everything already dealt with. A time that the clock change leaves out does not count. */
    public static function next(array $job, \DateTimeImmutable $from): ?\DateTimeImmutable
    {
        $zone = $from->getTimezone();
        $dates = $job['date'] !== null ? [$job['date']]
            : array_map(fn (int $i): string => $from->setTime(12, 0)->modify("+$i days")->format('Y-m-d'), range(0, 14));
        foreach ($dates as $date) {
            $at = new \DateTimeImmutable("$date {$job['time']}:00", $zone);
            $key = "$date {$job['time']}";
            if ($at->format(self::KEY) === $key && $at >= $from && $key > $job['done']
                && $at->getTimestamp() >= $job['created'] + (self::isPower($job) ? self::LEAD_POWER : self::LEAD)
                && ($job['days'] === null || in_array((int)$at->format('N'), $job['days'], true))) {
                return $at;
            }
        }
        return null;
    }

    /** Older releases stored just the local time. New failures belong to one revision only. */
    private static function failedAt(array $state, string $id, array $job): ?string
    {
        $failed = $state['failed'][$id] ?? null;
        if (is_string($failed)) {
            return $failed;
        }
        return ($failed['plan'] ?? null) === self::revision($job) ? $failed['key'] : null;
    }

    /** The time that is shown and can be left out. It may be a little in the past, as long as the action will still run. */
    private static function upcoming(string $id, array $job, \DateTimeImmutable $now, array $state): ?\DateTimeImmutable
    {
        if (!$job['enabled']) {
            return null;
        }
        $at = self::next($job, $now->modify('-' . self::GRACE . ' seconds'));
        return $at !== null && $at <= $now && self::failedAt($state, $id, $job) === $at->format(self::KEY) ? self::next($job, $now) : $at;
    }

    /** What the app shows. */
    public static function overview(): array
    {
        $zone = localZone();
        $now = new \DateTimeImmutable('now', $zone);
        $state = self::state();
        $list = [];
        foreach (self::jobs() as $id => $job) {
            $next = self::upcoming((string)$id, $job, $now, $state);
            // A slow action can finish after this ID has been assigned to a different plan.
            $last = $state['last'][$id] ?? null;
            if (isset($last['plan']) && $last['plan'] !== self::revision($job)) {
                $last = null;
            }
            unset($last['plan']);
            $list[] = [
                'id' => (string)$id, 'action' => $job['action'], 'target' => $job['target'], 'time' => $job['time'],
                'days' => $job['days'], 'date' => $job['date'], 'enabled' => $job['enabled'],
                'next' => $next?->getTimestamp(), 'skipped' => $next !== null && $job['skip'] === $next->format(self::KEY),
                'last' => $last,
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
        return array_map(fn (mixed $part): array => (array)$part, array_replace(['announced' => [], 'failed' => [], 'last' => [], 'power' => []], $state));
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
            unset($state['announced'][$id], $state['failed'][$id], $state['last'][$id]);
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
        if (!self::isOn() || ($uptime ?? self::uptime()) < self::MIN_UPTIME) {
            return false;
        }
        $began = hrtime(true);
        $zone = localZone();
        // A container can take minutes, so the time moves on in between.
        $now = fn (): \DateTimeImmutable => (new \DateTimeImmutable('@' . ($time + intdiv(hrtime(true) - $began, 1000000000))))->setTimezone($zone);
        // Announcements have their own lock. A later minute can announce while a preceding
        // tick is still inside a container command, without acquiring the execution lock.
        $announced = withLock('announce', function () use ($now): bool {
            if (!self::isOn() || self::isGoingDown($now())) {
                return false;
            }
            $power = array_filter(self::jobs(), fn (array $job): bool => $job['enabled'] && self::isPower($job));
            foreach ($power as $id => $job) {
                self::attempt((string)$id, $job, $now(), function (string $id, \DateTimeImmutable $at, \DateTimeImmutable $now) use ($job): void {
                    $left = $at->getTimestamp() - $now->getTimestamp();
                    if ($left >= self::NOTICE && $left <= self::ANNOUNCE) {
                        self::announce($id, $job, $at, $now->getTimestamp());
                    }
                });
            }
            return true;
        }, false);
        // Let the tick that is already announcing finish first. In particular, do not
        // claim a due power action while its announcement is still being examined.
        if ($announced !== true) {
            return self::$hasFinished;
        }
        withLock('tick', function () use ($now): bool {
            $jobs = array_filter(self::jobs(), fn (array $job): bool => $job['enabled']);
            $power = array_filter($jobs, self::isPower(...));
            if (self::isGoingDown($now())) {
                return true;
            }
            // Single execution lock as before; containers always run before power actions.
            foreach (array_diff_key($jobs, $power) + $power as $id => $job) {
                $execute = function () use ($id, $job, $now): void {
                    self::attempt((string)$id, $job, $now(), function (string $id, \DateTimeImmutable $at, \DateTimeImmutable $now): void {
                        if ($at <= $now) {
                            self::due($id, $at->format(self::KEY), $now);
                        }
                    });
                };
                if (self::isPower($job)) {
                    // A power action and an announcement must not race each other. If another tick
                    // is announcing, do not consume this due time; the next minute may try again.
                    withLock('announce', $execute, false);
                } else {
                    $execute();
                }
                if (self::isGoingDown($now())) {
                    break;
                }
            }
            return true;
        }, false);
        return self::$hasFinished;
    }

    /** After a restart or shutdown has begun, nothing else starts. The note is in memory, so it is gone after the restart. */
    private static function isGoingDown(\DateTimeImmutable $now): bool
    {
        $since = self::state()['power']['time'] ?? null;
        return is_int($since) && abs($now->getTimestamp() - $since) < self::GRACE;
    }

    /** Passes the next time of a plan on to $step. After a failure this time is over, so there is one message and no late surprise. */
    private static function attempt(string $id, array $job, \DateTimeImmutable $now, callable $step): void
    {
        $at = self::next($job, $now->modify('-' . self::GRACE . ' seconds'));
        if ($at === null || self::failedAt(self::state(), $id, $job) === $at->format(self::KEY)) {
            return;
        }
        try {
            $step($id, $at, $now);
        } catch (\Throwable $e) {
            logLine("plan $id: " . $e->getMessage());
            self::changeState(function (array $state) use ($id, $at, $job): array {
                $state['failed'][$id] = ['key' => $at->format(self::KEY), 'plan' => self::revision($job)];
                return $state;
            });
            self::finish($id, $job, 'failed', $e instanceof Failure ? $e->reason : 'internal');
        }
    }

    private static function announce(string $id, array $job, \DateTimeImmutable $at, int $time): void
    {
        $key = $at->format(self::KEY);
        $announced = self::state()['announced'][$id] ?? null;
        if ($job['skip'] === $key || self::isAnnounced($announced, $job, $key)) {
            return;
        }
        $began = hrtime(true);
        if (!self::notify(plainT("announce_{$job['action']}", $at->format('H:i')), plainT('announce_note'))) {
            logLine("plan $id: could not be announced"); // the next minute tries again, and without success it does not run
            return;
        }
        $time += intdiv(hrtime(true) - $began, 1000000000);
        self::changeState(function (array $state) use ($id, $job, $key, $time): array {
            $state['announced'][$id] = ['key' => $key, 'time' => $time, 'plan' => self::revision($job)];
            return $state;
        });
    }

    private static function isAnnounced(?array $announced, array $job, string $key): bool
    {
        return ($announced['key'] ?? '') === $key && ($announced['plan'] ?? '') === self::revision($job);
    }

    private static function due(string $id, string $key, \DateTimeImmutable $now): void
    {
        // Look again with the lock held: a container before this one may have taken minutes, and meanwhile
        // this plan or all of them may have been changed or switched off, or off and on again.
        $job = null;
        $isSkipped = false;
        self::change(function (array $jobs) use ($id, $key, $now, &$job, &$isSkipped): array {
            $found = $jobs[$id] ?? null;
            if ($found === null || !$found['enabled'] || !self::isOn()
                || self::next($found, $now->modify('-' . self::GRACE . ' seconds'))?->format(self::KEY) !== $key) {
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
            self::power($id, $job, $key, $now->getTimestamp());
        } else {
            self::container($id, $job);
        }
    }

    private static function power(string $id, array $job, string $key, int $time): void
    {
        $announced = self::state()['announced'][$id] ?? null;
        $array = self::arrayProblem();
        $reason = match (true) {
            !self::isAnnounced($announced, $job, $key), $time - ($announced['time'] ?? $time) < self::NOTICE => 'not_announced',
            $array !== null => $array,
            self::moverRuns() => 'mover',
            !self::isStillWanted($id, $job) => 'cancelled',
            default => null,
        };
        if ($reason !== null) {
            self::finish($id, $job, 'skipped', $reason);
            return;
        }
        self::changeState(fn (array $state): array => ['power' => ['time' => $time]] + $state);
        self::finish($id, $job, 'done');
        // The same commands as Unraid's own buttons. They stop the array first.
        run([$job['action'] === 'reboot' ? '/sbin/reboot' : '/sbin/poweroff', '-n'], 60) ?? throw new Failure('refused');
    }

    /** The last look before something happens. Every change to a plan gives it a new time of creation. */
    private static function isStillWanted(string $id, array $job): bool
    {
        $now = self::jobs()[$id] ?? null;
        return self::isOn() && $now !== null && self::revision($now) === self::revision($job);
    }

    /** A parity check, a rebuild or a disk being cleared must not be cut off. */
    private static function arrayProblem(): ?string
    {
        $var = readIni(EMHTTP_STATE . '/var.ini');
        // Servers can have pools only. If Unraid says so itself, there is no array that could be busy.
        $default = ($var['SYS_ARRAY_SLOTS'] ?? '') === '0' ? '0' : '';
        $number = function (string $key) use ($var, $default): ?int {
            $value = (string)($var[$key] ?? '');
            $value = $value === '' ? $default : $value;
            return ctype_digit($value) ? (int)$value : null;
        };
        // mdResync is above zero while something runs, mdResyncPos also while it is paused.
        $running = $number('mdResync');
        $position = $number('mdResyncPos');
        return match (true) {
            // If one of Unraid's own values is missing or makes no sense, better do nothing.
            ($var['fsState'] ?? '') === '', $running === null, $position === null => 'array_unknown',
            $running > 0, $position > 0, !in_array($var['fsState'], ['Started', 'Stopped'], true) => 'array_busy',
            default => null,
        };
    }

    private static function moverRuns(): bool
    {
        $pid = trim((string)@file_get_contents('/var/run/mover.pid', false, null, 0, 16));
        return ctype_digit($pid) && is_dir("/proc/$pid");
    }

    private static function container(string $id, array $job): void
    {
        [$container, $state] = self::containerState($job['target']) ?? ['', ''];
        $verb = substr($job['action'], strlen('container_'));
        $isStopped = in_array($state, ['exited', 'created', 'dead'], true);
        if ($container === '') {
            self::finish($id, $job, 'failed', 'no_container');
        } elseif ($verb === 'restart' && ($isStopped || $state === 'paused')) {
            // Someone has stopped it on purpose, so it stays that way.
            self::finish($id, $job, 'skipped', 'not_running');
        } elseif ($verb === 'stop' && $isStopped || $verb === 'start' && $state === 'running') {
            self::finish($id, $job, 'done');
        } elseif (!self::isStillWanted($id, $job)) {
            self::finish($id, $job, 'skipped', 'cancelled');
        } else {
            $ok = run(['docker', $verb, '--', $container], 150) !== null;
            self::finish($id, $job, $ok ? 'done' : 'failed', $ok ? '' : 'docker');
        }
    }

    /**
     * The full id and the state. Null if there is no such container or Docker does not run.
     *
     * @return array{string, string}|null
     */
    private static function containerState(string $name): ?array
    {
        $answer = trim(run(['docker', 'container', 'inspect', '--format', '{{.Id}} {{.State.Status}} {{.Name}}', '--', $name], 15) ?? '');
        // Docker also takes the beginning of an id for a name, which would be another container.
        return preg_match('~^([0-9a-f]{64}) ([a-z]+) /(.+)$~D', $answer, $m) === 1 && $m[3] === $name ? [$m[1], $m[2]] : null;
    }

    private static function finish(string $id, array $job, string $outcome, string $reason = ''): void
    {
        logLine("plan $id: {$job['action']} {$job['target']} $outcome $reason");
        self::$hasFinished = true;
        try {
            self::changeState(function (array $state) use ($id, $job, $outcome, $reason): array {
                $state['last'][$id] = ['plan' => self::revision($job), 'time' => time(), 'outcome' => $outcome, 'reason' => $reason ?: null];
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
    private static function notify(string $subject, string $text): bool
    {
        // The script also ends without an error if it could not store the message, so look for the new file.
        $files = fn (): array => array_filter(glob((dynamixSetting('notify', 'path') ?: '/tmp/notifications') . '/archive/Raidboard*.notify') ?: [], filesize(...));
        $command = ['/usr/local/emhttp/webGui/scripts/notify', '-e', 'Raidboard', '-s', $subject, '-d', $text,
            '-i', 'warning', '-l', '/Settings/Raidboard'];
        foreach ([0, 1100000] as $pause) {
            usleep($pause); // Unraid drops a second message with the same event in the same second
            $before = $files();
            if (run($command, 30) === null) {
                return false;
            }
            clearstatcache();
            // A container failure can now report at the same time as an announcement.
            // Only our own archived notification counts, never another message with the same event.
            foreach (array_diff($files(), $before) as $file) {
                $notice = readIni($file);
                if (($notice['event'] ?? '') === 'Raidboard' && ($notice['subject'] ?? '') === $subject
                    && ($notice['description'] ?? '') === $text && ($notice['importance'] ?? '') === 'warning') {
                    return true;
                }
            }
        }
        return false;
    }
}
