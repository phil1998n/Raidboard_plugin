<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

require_once __DIR__ . '/Push.php';
require_once __DIR__ . '/Texts.php';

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
        foreach (['push', 'smart', 'updates', 'discovery'] as $name) {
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
            . '<i class="fa fa-mobile f32"></i><div class="section"><h3 class="tile-header-main">Raidboard</h3></div></span>'
            . '<span class="tile-header-right"><span class="tile-header-right-controls"><a href="/Settings/Raidboard" title="'
            . t('settings') . '"><i class="fa fa-fw fa-cog control"></i></a></span></span></span></td></tr>'
            . "<tr><td>$rows</td></tr></tbody>";
    }

    public static function settingsPage(string $csrf): string
    {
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
        $html .= '<div class="title"><span class="left"><i class="fa fa-mobile title"></i>' . t('phones') . '</span></div>';
        $devices = Push::devices();
        if ($devices) {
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
        $html .= '<p>' . t('privacy') . '</p>';

        $html .= '<div class="title"><span class="left"><i class="fa fa-list title"></i>' . t('functions')
            . '</span></div><table class="unraid tablesorter"><tbody>';
        foreach (self::functions($status) as $name => [$state, $reason]) {
            if (isset($settings[$name]) && !$settings[$name]) {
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
                        fn (string $level): string => html_entity_decode(t($level), ENT_QUOTES, 'UTF-8'),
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
        $html .= '</tbody></table>';
        $errors = [];
        foreach (['invalid', 'unknown', 'busy', 'too_many', 'storage', 'damaged', 'boot_missing', 'crypto', 'internal', 'gone', 'retry'] as $key) {
            $errors[$key] = html_entity_decode(t($key), ENT_QUOTES, 'UTF-8');
        }
        $config = json_encode([
            'csrf' => $csrf,
            'confirm' => html_entity_decode(t('confirm_remove'), ENT_QUOTES, 'UTF-8'),
            'failed' => html_entity_decode(t('request_failed', '%s'), ENT_QUOTES, 'UTF-8'),
            'sent' => html_entity_decode(t('sent'), ENT_QUOTES, 'UTF-8'),
            'errors' => $errors,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return $html . '<p id="raidboard-result" role="status"></p></div><script>' . <<<JS
        (function () {
          const config = $config;
          const result = document.getElementById('raidboard-result');
          const fail = (reason) => { result.textContent = config.failed.replace('%s', () => config.errors[reason] || reason); };
          document.querySelectorAll('button.raidboard').forEach((button) => button.addEventListener('click', async () => {
            const action = button.dataset.action;
            if (action === 'remove' && !window.confirm(config.confirm)) return;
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
