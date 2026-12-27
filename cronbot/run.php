<?php

declare(strict_types=1);

$cronbotDir = __DIR__;
chdir($cronbotDir);
ini_set('error_log', 'error_log');
ini_set('default_socket_timeout', '15');
date_default_timezone_set('Asia/Tehran');
// Cap per-request cURL execution in cron context so a slow upstream panel never stalls subsequent jobs
if (empty($GLOBALS['request_exec_timeout'])) {
    $GLOBALS['request_exec_timeout'] = 10000;
}

require_once $cronbotDir . '/jobs.php';

$lockFh = fopen($cronbotDir . '/.run.lock', 'c+');
if ($lockFh === false) {
    exit(1);
}
if (!flock($lockFh, LOCK_EX | LOCK_NB)) {
    fclose($lockFh);
    exit(0);
}

$slotFh = mirza_cron_try_host_slot(3, 2);
$scorestatus = null;
$cronToggleMap = null;
$toggleableNewCrons = ['shop_alerts', 'outage_radar', 'auto_renew', 'growth_nudge', 'status_watchdog', 'calendar_reset', 'device_guard', 'sla_guard'];
$cronStatusFile = dirname($cronbotDir) . '/storage/cron_status.json';
$cronStatus = json_decode((string) @file_get_contents($cronStatusFile), true) ?: [];
$cronStatus['dispatcher'] = time();
$dispatchNow = new DateTimeImmutable('now');
$cronStatus['php_cli'] = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
$cronStatus['pdo_mysql'] = extension_loaded('pdo_mysql');

try {
    // P0.2: Auto-reopen maintenance mode when maintenance_until timestamp has passed
    if ($cronStatus['pdo_mysql'] && is_file(dirname($cronbotDir) . '/core/MaintenanceGuard.php')) {
        require_once dirname($cronbotDir) . '/config.php';
        require_once dirname($cronbotDir) . '/function.php';
        require_once dirname($cronbotDir) . '/core/MaintenanceGuard.php';
        if (isset($pdo) && $pdo instanceof PDO) {
            bot_maintenance_auto_reopen($pdo);
            // Feature 4: Auto-unfreeze travel-mode subscriptions whose frozen_until has passed
            if (is_file(dirname($cronbotDir) . '/core/RetentionService.php') && is_file(dirname($cronbotDir) . '/panels.php')) {
                try {
                    require_once dirname($cronbotDir) . '/core/RetentionService.php';
                    require_once dirname($cronbotDir) . '/panels.php';
                    if (isset($ManagePanel) && is_object($ManagePanel)) {
                        retention_process_scheduled_unfreezes(
                            $pdo,
                            static function (array $inv, int $newExpireTs) use ($ManagePanel): array {
                                $payload = ['status' => 'active'];
                                if ($newExpireTs > 0) {
                                    $payload['expire'] = $newExpireTs;
                                }
                                $out = $ManagePanel->Modifyuser((string) $inv['Service_location'], (string) $inv['username'], $payload);
                                return !empty($out['status']) || (is_array($out) && ($out['status'] ?? '') !== 'Unsuccessful')
                                    ? ['ok' => true]
                                    : ['ok' => false, 'error' => 'panel_resume_error'];
                            },
                            static function (string $uid, string $msg): void {
                                if (function_exists('sendmessage')) {
                                    sendmessage($uid, $msg, null, 'HTML');
                                }
                            }
                        );
                    }
                } catch (Throwable $e) {
                    error_log('cron auto_unfreeze error: ' . $e->getMessage());
                }
            }
        }
    }
    foreach ($cronStatus['pdo_mysql'] ? mirza_cron_jobs() : [] as $job) {
        $script = $cronbotDir . '/' . $job['job'] . '.php';
        if (!is_file($script)) {
            continue;
        }

        if (!mirza_cron_is_due($job['schedule'], $dispatchNow)) {
            continue;
        }

        if (date('YmdHi', (int) ($cronStatus['jobs'][$job['job']]['time'] ?? 0)) === $dispatchNow->format('YmdHi')) {
            continue;
        }

        if ($job['job'] === 'lottery' || in_array($job['job'], $toggleableNewCrons, true)) {
            if ($cronToggleMap === null) {
                require_once dirname($cronbotDir) . '/config.php';
                require_once dirname($cronbotDir) . '/function.php';
                $setting = config_all('setting');
                $scorestatus = intval($setting['scorestatus'] ?? 0);
                $decodedCron = json_decode((string) ($setting['cron_status'] ?? '{}'), true);
                $cronToggleMap = is_array($decodedCron) ? $decodedCron : [];
            }
            if ($job['job'] === 'lottery' && $scorestatus !== 1) {
                continue;
            }
            if (in_array($job['job'], $toggleableNewCrons, true)) {
                if (array_key_exists($job['job'], $cronToggleMap) && empty($cronToggleMap[$job['job']])) {
                    continue;
                }
                if ($job['job'] === 'outage_radar' && function_exists('bot_feature_enabled') && !bot_feature_enabled('feature_outage_radar', true)) {
                    continue;
                }
            }
        }

        $jobError = null;
        $jobStart = time();
        $jobStartMs = microtime(true);
        try {
            include $script;
        } catch (Throwable $e) {
            $jobError = $e->getMessage();
            error_log('mirza cron: ' . $job['job'] . ': ' . $jobError);
        }
        $cronStatus['jobs'][$job['job']] = [
            'time' => $jobStart,
            'duration_ms' => (int) round((microtime(true) - $jobStartMs) * 1000),
            'error' => $jobError,
        ];
    }
} finally {
    @mkdir(dirname($cronStatusFile), 0775, true);
    @file_put_contents($cronStatusFile, json_encode($cronStatus));
    mirza_cron_release_host_slot($slotFh);
    flock($lockFh, LOCK_UN);
    fclose($lockFh);
}

/** @return resource|null */
function mirza_cron_try_host_slot(int $maxSlots, int $waitSeconds)
{
    $dir = '/tmp/mirza-cron-slots';
    if ((!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) || !is_writable($dir)) {
        return null;
    }

    $deadline = microtime(true) + $waitSeconds;
    do {
        for ($i = 0; $i < $maxSlots; $i++) {
            $path = $dir . '/slot-' . $i . '.lock';
            $fh = @fopen($path, 'c+');
            if ($fh === false) {
                continue;
            }
            if (flock($fh, LOCK_EX | LOCK_NB)) {
                return $fh;
            }
            fclose($fh);
        }
        usleep(200000);
    } while (microtime(true) < $deadline);

    return null;
}

/** @param resource|null $slotFh */
function mirza_cron_release_host_slot($slotFh): void
{
    if ($slotFh === null || !is_resource($slotFh)) {
        return;
    }
    flock($slotFh, LOCK_UN);
    fclose($slotFh);
}

function mirza_cron_is_due(string $expression, ?DateTimeInterface $now = null): bool
{
    $now = $now ?? new DateTimeImmutable('now');
    $parts = preg_split('/\s+/', trim($expression));
    if ($parts === false || count($parts) !== 5) {
        return false;
    }

    [$minute, $hour, $day, $month, $weekday] = $parts;
    $values = [
        (int) $now->format('i'),
        (int) $now->format('G'),
        (int) $now->format('j'),
        (int) $now->format('n'),
        (int) $now->format('w'),
    ];
    $fields = [$minute, $hour, $day, $month, $weekday];
    $mins = [0, 0, 1, 1, 0];

    for ($i = 0; $i < 5; $i++) {
        if (!mirza_cron_field_matches($fields[$i], $values[$i], $mins[$i])) {
            return false;
        }
    }

    return true;
}

function mirza_cron_field_matches(string $field, int $value, int $min): bool
{
    foreach (explode(',', $field) as $piece) {
        $piece = trim($piece);
        if ($piece === '') {
            continue;
        }

        $step = 1;
        if (strpos($piece, '/') !== false) {
            [$piece, $stepRaw] = explode('/', $piece, 2);
            $step = max(1, (int) $stepRaw);
        }

        if ($piece === '*' || $piece === '') {
            if ($step === 1 || ($value - $min) % $step === 0) {
                return true;
            }
            continue;
        }

        if (strpos($piece, '-') !== false) {
            [$start, $end] = array_map('intval', explode('-', $piece, 2));
            if ($value >= $start && $value <= $end && ($step === 1 || ($value - $start) % $step === 0)) {
                return true;
            }
            continue;
        }

        $exact = (int) $piece;
        if ($value === $exact && ($step === 1 || ($value - $min) % $step === 0)) {
            return true;
        }
    }

    return false;
}
