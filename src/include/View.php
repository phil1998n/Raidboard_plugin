<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

require_once __DIR__ . '/Push.php';
require_once __DIR__ . '/Texts.php';
require_once __DIR__ . '/Schedule.php';

/** HTML for the settings page and the dashboard tile. Shows only, changes nothing. */
final class View
{
    private const COLORS = ['ok' => 'green-text', 'error' => 'red-text', 'blocked' => 'orange-text'];

    private static function status(): ?array
    {
        try {
            return readJson(STATUS_FILE, 1048576);
        } catch (Failure) {
            return null;
        }
    }

    /** @return array<string, array{0: string, 1: string}> state and note by function */
    private static function functions(?array $status): array
    {
        $rows = [];
        foreach (FEATURES as $name) {
            $feature = $status['features'][$name] ?? [];
            $rows[$name] = [(string)($feature['state'] ?? 'waiting'), (string)($feature['reason'] ?? '')];
        }
        return $rows;
    }

    private static function warning(?array $status): string
    {
        if ($status === null) {
            return t('no_status');
        }
        $minutes = intdiv(time() - (int)($status['time'] ?? 0), 60);
        return $minutes > 15 ? t('stale', $minutes) : '';
    }

    private static function lastResult(array $device, ?array $result): string
    {
        if (Push::isGone($device, $result)) {
            return t('gone');
        }
        if ($result === null) {
            return t('never');
        }
        $outcome = (string)($result['outcome'] ?? 'failed');
        return htmlspecialchars(date('Y-m-d H:i', (int)$result['time'])) . ', '
            . ($outcome === 'failed' ? t('failed', (int)$result['status']) : t($outcome));
    }

    private static function state(string $state): string
    {
        return '<span class="' . (self::COLORS[$state] ?? '') . '">' . t($state) . '</span>';
    }

    public static function tile(): string
    {
        holdInstallation();
        $status = self::status();
        $results = Push::results();
        $phones = 0;
        foreach (Push::devices() as $id => $device) {
            $phones += Push::isGone($device, $results[$id] ?? null) ? 0 : 1;
        }
        $rows = '<span class="w36">' . t('phones') . "</span><span>$phones</span><br>";
        foreach (self::functions($status) as $name => [$state]) {
            if ($state !== 'off' && $state !== 'unavailable') {
                $rows .= '<span class="w36">' . t($name) . '</span>' . self::state($state) . '<br>';
            }
        }
        if ($warning = self::warning($status)) {
            $rows .= "<span class=\"orange-text\">$warning</span>";
        }
        return '<tbody title="Raidboard"><tr><td><span class="tile-header"><span class="tile-header-left">'
            . '<img src="/plugins/raidboard/images/raidboard.png" alt="" style="width:32px;height:32px"><div class="section"><h3 class="tile-header-main">Raidboard</h3></div></span>'
            . '<span class="tile-header-right"><span class="tile-header-right-controls"><a href="/Settings/Raidboard" title="'
            . t('settings') . '"><i class="fa fa-fw fa-cog control"></i></a></span></span></span></td></tr>'
            . "<tr><td>$rows</td></tr></tbody>";
    }

    /** Plans are made in the app. Here they can be looked at, left out once, switched off and removed. */
    private static function plans(callable $button): string
    {
        $html = '<div class="title"><span class="left"><i class="fa fa-clock-o title"></i>' . t('schedule') . '</span></div>';
        try {
            $zone = localZone();
            $plans = Schedule::overview()['plans'];
        } catch (Failure $e) {
            return $html . '<p class="red-text">' . t($e->reason) . '</p>' . ($e->reason === 'damaged' ? '<p>' . $button('plan_reset', 'plan_reset', []) . '</p>' : '');
        }
        if (!$plans) {
            return $html . '<p>' . t('no_plans') . '</p>';
        }
        if (((int)dynamixSetting('notify', 'warning') & 7) === 0) {
            $html .= '<p class="orange-text">' . t('warnings_off') . ' <a href="/Settings/Notifications">' . t('open_notifications') . '</a></p>';
        }
        $html .= '<table class="unraid tablesorter"><thead><tr><td>' . t('action') . '</td><td>' . t('when') . '</td><td>' . t('next')
            . '</td><td>' . t('last_run') . '</td><td></td></tr></thead><tbody>';
        foreach ($plans as $plan) {
            $days = array_map(fn (int $day): string => t("day_$day"), $plan['days'] ?? []);
            $when = ($plan['date'] !== null ? t('once', $plan['date']) : (count($days) === 7 ? t('daily') : implode(', ', $days))) . ', ' . $plan['time'];
            $next = $plan['next'] === null ? '-' : (new \DateTimeImmutable('@' . $plan['next']))->setTimezone($zone)->format('Y-m-d H:i');
            $last = $plan['last'] === null ? '-' : (new \DateTimeImmutable('@' . $plan['last']['time']))->setTimezone($zone)->format('Y-m-d H:i')
                . ', ' . t("plan_{$plan['last']['outcome']}") . ($plan['last']['reason'] !== null ? ' (' . t($plan['last']['reason']) . ')' : '');
            $html .= '<tr><td>' . t($plan['action']) . ' ' . htmlspecialchars($plan['target'], ENT_QUOTES) . "</td><td>$when</td><td>"
                . ($plan['enabled'] ? $next . ($plan['skipped'] ? ' <span class="orange-text">' . t('left_out') . '</span>' : '') : t('off'))
                . "</td><td>$last</td><td>"
                . ($plan['next'] !== null ? $button($plan['skipped'] ? 'unskip' : 'skip', 'plan_skip', ['id' => $plan['id'], 'value' => $plan['skipped'] ? '0' : '1', 'next' => (string)$plan['next']]) : '')
                . ($plan['enabled'] || $plan['date'] === null
                    ? $button($plan['enabled'] ? 'switch_off' : 'switch_on', 'plan_enable', ['id' => $plan['id'], 'value' => $plan['enabled'] ? '0' : '1']) : '')
                . $button('remove', 'plan_remove', ['id' => $plan['id']]) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    public static function settingsPage(string $csrf): string
    {
        holdInstallation();
        $status = self::status();
        $settings = settings();
        $results = Push::results();
        $e = fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $button = fn (string $label, string $action, array $data): string =>
            '<button type="button" class="raidboard" data-action="' . $e($action) . '" data-fields="'
            . $e(encodeJson($data)) . '">' . t($label) . '</button>';

        $html = '<style>#raidboard td, #raidboard p { text-align: left; }</style><div id="raidboard">';
        if ($warning = self::warning($status)) {
            $html .= "<p class=\"orange-text\">$warning</p>";
        }
        $html .= '<div class="title"><span class="left"><i class="fa fa-mobile title"></i>' . t('push_phones') . '</span></div>';
        // Push configuration is independent of plans and settings. Never hide them when it is damaged.
        $devices = [];
        $pushProblem = null;
        try {
            Push::vapid();
            $devices = Push::devices();
        } catch (\Throwable $failure) {
            $pushProblem = $failure instanceof Failure ? $failure->reason : 'internal';
        }
        if ($pushProblem !== null) {
            $html .= '<p class="red-text">' . t($pushProblem) . '</p>';
            if ($pushProblem === 'damaged') {
                $html .= '<p>' . $button('push_reset', 'push_reset', ['confirm' => '1']) . '</p>';
            }
        } elseif ($devices) {
            $html .= '<table class="unraid tablesorter"><thead><tr><td>' . t('phone') . '</td><td>' . t('from')
                . '</td><td>' . t('last') . '</td><td></td></tr></thead><tbody>';
            foreach ($devices as $id => $device) {
                $html .= '<tr><td>' . $e((string)$device['name']) . '</td><td>' . t($device['level']) . '</td><td>'
                    . self::lastResult($device, $results[$id] ?? null) . '</td><td>'
                    . (!Push::isGone($device, $results[$id] ?? null) ? $button('test', 'test', ['id' => (string)$id]) : '')
                    . $button('remove', 'remove', ['id' => (string)$id]) . '</td></tr>';
            }
            $html .= '</tbody></table>';
        } else {
            $html .= '<p>' . t('no_phones') . '</p>';
        }
        $html .= '<p>' . t('iphone') . '</p><p>' . t('privacy') . '</p>';

        $html .= self::plans($button);

        $html .= '<div class="title"><span class="left"><i class="fa fa-list title"></i>' . t('functions')
            . '</span></div><table class="unraid tablesorter"><tbody>';
        foreach (self::functions($status) as $name => [$state, $reason]) {
            if (isset($settings[$name]) && !$settings[$name] && $state !== 'error') {
                [$state, $reason] = ['off', ''];
            }
            $note = $reason !== '' ? t($reason) : '';
            if ($name === 'discovery') {
                $note = trim("$note " . t('discovery_note'));
            }
            if ($name === 'push' && $state !== 'off') {
                $missing = array_keys(array_filter(agentLevels(), fn (bool $on): bool => !$on));
                if ($missing && count($missing) < count(LEVELS)) {
                    $note .= ' ' . t('agents_some', implode(', ', array_map(
                        fn (string $level): string => plainT($level),
                        $missing
                    )));
                }
                if ($missing) {
                    $note .= ' <a href="/Settings/Notifications">' . t('open_notifications') . '</a>';
                }
            }
            $html .= '<tr><td>' . t($name) . '</td><td>' . self::state($state) . "</td><td>$note</td><td>"
                . (isset($settings[$name]) ? $button(
                    $settings[$name] ? 'switch_off' : 'switch_on',
                    'setting',
                    ['name' => $name, 'value' => $settings[$name] ? '0' : '1']
                ) : '') . '</td></tr>';
        }
        $html .= '</tbody></table><p><a href="https://github.com/phil1998n/Raidboard" target="_blank" rel="noopener noreferrer">' . t('app_link') . '</a></p>';
        $errors = [];
        foreach (['invalid', 'unknown', 'busy', 'too_many', 'storage', 'damaged', 'boot_missing', 'crypto', 'internal', 'gone', 'retry',
            'unknown_plan', 'past', 'no_zone'] as $key) {
            $errors[$key] = plainT($key);
        }
        $config = json_encode([
            'csrf' => $csrf,
            'confirm' => ['remove' => plainT('confirm_remove'), 'plan_remove' => plainT('confirm_plan_remove'),
                'plan_reset' => plainT('confirm_plan_reset'), 'push_reset' => plainT('confirm_push_reset')],
            'failed' => plainT('request_failed', '%s'),
            'sent' => plainT('sent'),
            'errors' => $errors,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $html . '<p id="raidboard-result" role="status"></p></div><script>' . <<<JS
        (function () {
          const config = $config;
          const result = document.getElementById('raidboard-result');
          const fail = (reason) => { result.textContent = config.failed.replace('%s', () => config.errors[reason] || reason); };
          document.querySelectorAll('button.raidboard').forEach((button) => button.addEventListener('click', async () => {
            const action = button.dataset.action;
            if (config.confirm[action] && !window.confirm(config.confirm[action])) return;
            button.disabled = true;
            const body = new URLSearchParams(JSON.parse(button.dataset.fields));
            body.set('action', action);
            body.set('csrf_token', config.csrf);
            body.set('raidboard_token', config.csrf);
            try {
              const answer = await (await fetch('/plugins/raidboard/include/action.php', { method: 'POST', body })).json();
              if (!answer.ok) fail(answer.error);
              else if (action !== 'test') window.location.reload();
              else if (answer.outcome === 'sent') result.textContent = config.sent;
              else fail(answer.outcome === 'failed' ? 'HTTP ' + answer.status : answer.outcome);
            } catch (error) {
              fail('HTTP');
            }
            button.disabled = false;
          }));
        })();
        JS . '</script>';
    }
}
