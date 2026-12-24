<?php
// SPDX-License-Identifier: GPL-3.0-only
// Copyright (C) 2026 Philipp Niebler
// Raidboard plugin for Unraid(R). See LICENSE.
declare(strict_types=1);

namespace Raidboard;

/** Own small translation table, so the plugin needs no language pack. */
function t(string $key, string|int ...$values): string
{
    return htmlspecialchars(plainT($key, ...$values), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** The same without HTML, for messages and scripts. */
function plainT(string $key, string|int ...$values): string
{
    static $table = null;
    $table ??= (function (): array {
        $all = require __DIR__ . '/texts.table.php';
        $language = substr(dynamixSetting('display', 'locale'), 0, 2);
        return array_replace($all['en'], $all[$language] ?? []);
    })();
    $text = $table[$key] ?? $key;
    return $values ? vsprintf($text, $values) : $text;
}
