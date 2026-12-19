<?php
/**
 * Migration 023: Country Internet Disruption Radar Cache
 *
 * Stores cached snapshots from verified public outage/interference telemetry sources
 * (IODA Georgia Tech, OONI, optional Cloudflare Radar v4, optional custom JSON feed)
 * so the admin panel and subscription portal never hammer external APIs.
 */

return static function (PDO $pdo, $schema = null): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS outage_radar_cache (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            country_code CHAR(2) NOT NULL DEFAULT 'IR',
            source_key VARCHAR(48) NOT NULL,
            status ENUM('normal', 'degraded', 'major_outage', 'unknown', 'token_required', 'reference_only') NOT NULL DEFAULT 'unknown',
            score TINYINT UNSIGNED NULL DEFAULT NULL,
            summary_json JSON NOT NULL,
            series_json JSON NOT NULL,
            error_msg VARCHAR(255) NULL DEFAULT NULL,
            fetched_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at DATETIME NOT NULL,
            UNIQUE KEY uq_radar_cc_source (country_code, source_key),
            KEY idx_radar_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
