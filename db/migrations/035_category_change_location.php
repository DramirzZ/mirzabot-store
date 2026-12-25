<?php
declare(strict_types=1);

/**
 * Migration 035 — Per-category change-location permission toggle (allow_change_location)
 */
return static function (PDO $pdo): void {
    $cols = [];
    try {
        foreach ($pdo->query("SHOW COLUMNS FROM category")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string) $c['Field']] = true;
        }
    } catch (Throwable $e) {
        return;
    }

    if (!isset($cols['allow_change_location'])) {
        $pdo->exec("ALTER TABLE category ADD COLUMN allow_change_location TINYINT(1) NOT NULL DEFAULT 0");
    }
};
