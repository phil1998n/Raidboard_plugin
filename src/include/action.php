<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

// The only entry point for changes. nginx lets it through only with a signed-in
// Unraid session, and Unraid checks its CSRF token for every POST before this runs.

namespace Raidboard;

ini_set('display_errors', '0');
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$answer = function (int $code, array $data): never {
    http_response_code($code);
    exit(json_encode($data));
};

try {
    require_once __DIR__ . '/Collector.php';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        $answer(405, ['ok' => false, 'error' => 'method']);
    }
    // Second check of the same token, in case a future Unraid moves its own check elsewhere.
    $expected = (string)(readIni(EMHTTP_STATE . '/var.ini')['csrf_token'] ?? '');
    $given = $_POST['raidboard_token'] ?? '';
    if (strlen($expected) < 8 || !is_string($given) || !hash_equals($expected, $given)) {
        $answer(403, ['ok' => false, 'error' => 'token']);
    }
    $field = fn (string $name): string => is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
    holdInstallation();
    $result = ['ok' => true];
    switch ($field('action')) {
        case 'key':
            $result['key'] = Push::ensureKey()['public'];
            break;
        case 'register':
            $result['id'] = Push::register($_POST);
            break;
        case 'remove':
            $field('client') !== '' ? Push::remove(Push::deviceId($field('client'))) : Push::remove($field('id'));
            break;
        case 'push_reset':
            if ($field('confirm') !== '1') {
                throw new Failure('invalid', 'confirm');
            }
            Push::resetDamaged();
            break;
        case 'test':
            $id = $field('client') !== '' ? Push::deviceId($field('client')) : $field('id');
            $result['outcome'] = Push::test($id);
            $result['status'] = (int)(Push::results()[$id]['status'] ?? 0);
            break;
        case 'plan_save':
            Schedule::save($_POST);
            break;
        case 'plan_reset':
            Schedule::reset();
            break;
        case 'plan_remove':
            Schedule::remove($field('id'));
            break;
        case 'plan_enable':
        case 'plan_skip':
            $isOn = match ($field('value')) {
                '1' => true,
                '0' => false,
                default => throw new Failure('invalid', 'value'),
            };
            if ($field('action') === 'plan_enable') {
                Schedule::enable($field('id'), $isOn);
                break;
            }
            $shown = null;
            if (array_key_exists('next', $_POST)) {
                $next = $field('next');
                if (!ctype_digit($next) || ($shown = filter_var($next, FILTER_VALIDATE_INT)) === false) {
                    throw new Failure('invalid', 'next');
                }
            }
            Schedule::skip($field('id'), $isOn, $shown);
            break;
        case 'setting':
            if (!in_array($field('value'), ['0', '1'], true)) {
                throw new Failure('invalid', 'value');
            }
            if ($field('name') === 'schedule' && $field('value') === '1' && !settings()['schedule']) {
                Schedule::resume();
            }
            saveSetting($field('name'), $field('value') === '1');
            break;
        default:
            throw new Failure('invalid', 'action');
    }
    // Let the app see the change at once. The change itself is already saved.
    try {
        Collector::run();
    } catch (\Throwable $e) {
        logLine('status not updated: ' . $e->getMessage());
    }
    $answer(200, $result);
} catch (Failure $e) {
    $answer(in_array($e->reason, ['invalid', 'unknown', 'too_many', 'past', 'no_container', 'unknown_plan', 'too_many_plans'], true) ? 400 : 503, ['ok' => false, 'error' => $e->reason]);
} catch (\Throwable $e) {
    error_log('raidboard: ' . $e->getMessage());
    $answer(500, ['ok' => false, 'error' => 'internal']);
}
