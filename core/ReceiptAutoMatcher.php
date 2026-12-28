<?php
declare(strict_types=1);

/**
 * Wave 2 — Automated Card-to-Card Receipt Matcher (SMS Forwarder + Pluggable OCR)
 * Strictly enforces unique receipt_hash, exact Toman matching, time window,
 * and atomic wallet credit so duplicate approvals are impossible.
 */

function receipt_normalize_digits(string $text): string
{
    $fa = ['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'];
    $ar = ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'];
    $en = ['0','1','2','3','4','5','6','7','8','9'];
    return str_replace(array_merge($fa, $ar), array_merge($en, $en), $text);
}

/**
 * Build a ready-to-import Automagen SMS Relay (automagen-ab/sms-relay) configuration.
 * Compatible with both "Import Remote from Clipboard" (JsonDataParser.parseSingleRemoteFromUri)
 * and the Android deep link (smsrelay://settings/add_remote?data=...).
 * Auto-generates and persists sms_webhook_secret if missing so fresh installs work out of the box.
 */
function receipt_build_sms_relay_config(?string $domainHost = null): array
{
    $secret = function_exists('config_get') ? trim((string) config_get('setting', 'sms_webhook_secret', '')) : '';
    if ($secret === '' && function_exists('config_set')) {
        $secret = bin2hex(random_bytes(24));
        config_set('setting', 'sms_webhook_secret', $secret);
    }

    $host = trim((string) ($domainHost ?? ($GLOBALS['domainhosts'] ?? ($_SERVER['HTTP_HOST'] ?? ''))));
    $host = preg_replace('#^https?://#i', '', $host);
    $host = rtrim((string) $host, '/');
    $baseUrl = 'https://' . $host . '/api/sms_relay';
    $fullUrl = $baseUrl . '?token=' . rawurlencode($secret);

    $postJsonBody = (string) json_encode([
        'token'     => $secret,
        'message'   => '{sms_body}',
        'sender'    => '{sms_sender}',
        'timestamp' => '{sms_timestamp}',
        'checksum'  => '{sms_checksum}',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $cfg = [
        'name'               => 'MirzaBot Auto-Approve',
        'regexFilter'        => '',
        'method'             => 'POST',
        'url'                => $baseUrl,
        'useFormData'        => true,
        'formDataParameters' => [
            ['key' => 'token', 'value' => $secret],
            ['key' => 'message', 'value' => '{sms_body}'],
            ['key' => 'sender', 'value' => '{sms_sender}'],
            ['key' => 'timestamp', 'value' => '{sms_timestamp}'],
            ['key' => 'checksum', 'value' => '{sms_checksum}'],
        ],
        'postJsonBody'       => $postJsonBody,
        'version'            => 2,
    ];

    $compactJson = (string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $prettyJson = (string) json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $deepLink = 'smsrelay://settings/add_remote?data=' . rawurlencode($compactJson);

    return [
        'secret'      => $secret,
        'base_url'    => $baseUrl,
        'url'         => $fullUrl,
        'json'        => $prettyJson,
        'compact'     => $compactJson,
        'deep_link'   => $deepLink,
        'base64_code' => base64_encode($compactJson),
    ];
}

/**
 * Parse Iranian bank SMS / receipt text into Toman amount, tracking code, and card last4.
 */
function receipt_parse_sms(string $rawText): array
{
    $norm = receipt_normalize_digits(trim($rawText));
    // Iranian bank SMS is always in Rials unless "تومان/تومن" is explicitly mentioned
    $isToman = (bool) preg_match('/(تومان|تومن)/iu', $norm);
    $isRial = !$isToman;

    // Explicit outgoing/debit phrases (including BluBank "از حساب شما پرید")
    $hasDebitWord = (bool) preg_match('/(از حساب شما پرید|کم شد|کسر از|انتقال از|برداشت|بدهکار|خرید از پایانه|خروج وجه)/iu', $norm);
    $hasCreditWord = (bool) preg_match('/(واریز|واريز|انتقال به|بستانکار|دریافت|به حساب شما نشست|واریزی|\+)/iu', $norm);
    $isDebit = $hasDebitWord || !$hasCreditWord;

    $amountRaw = 0;
    if (preg_match('/(?:مبلغ|واریز|واريز|\+|amount)[:\s]*([0-9][0-9,٬\s]{3,16})/iu', $norm, $m)) {
        $amountRaw = (int) preg_replace('/[^0-9]/', '', $m[1]);
    } elseif (preg_match('/([0-9]{1,3}(?:[,٬][0-9]{3})+)/u', $norm, $m)) {
        $amountRaw = (int) preg_replace('/[^0-9]/', '', $m[1]);
    }

    $amountToman = $isRial ? (int) round($amountRaw / 10) : $amountRaw;

    $tracking = null;
    if (preg_match('/(?:پیگیری|پيگيري|رهگیری|مرجع|ref|trace)[:\s#]*([0-9]{5,20})/iu', $norm, $tm)) {
        $tracking = $tm[1];
    }

    $cardLast4 = null;
    if (preg_match('/(?:کارت|كارت|حساب|card)[^\d]{0,12}(?:\d{4}[\-\*xX]{4,8})?(\d{4})/iu', $norm, $cm)) {
        $cardLast4 = $cm[1];
    }

    $hashSeed = $tracking !== null
        ? ('trk:' . $tracking . '|amt:' . $amountToman)
        : ('txt:' . preg_replace('/\s+/', ' ', mb_substr($norm, 0, 180)));

    return [
        'amount_toman'  => max(0, $amountToman),
        'is_rial'       => $isRial,
        'is_debit'      => $isDebit,
        'tracking_code' => $tracking,
        'card_last4'    => $cardLast4,
        'receipt_hash'  => hash('sha256', $hashSeed),
        'raw_excerpt'   => mb_substr(preg_replace('/\s+/', ' ', $norm), 0, 240),
    ];
}

/**
 * Match a parsed receipt against waiting/unpaid card-to-card invoices atomically.
 *
 * @param callable(array $paymentRow): void $onApproved
 */
function receipt_match_waiting_order(PDO $pdo, array $parsed, string $source, ?callable $onApproved = null, int $windowMinutes = 45, bool $skipDirectBalanceCredit = false): array
{
    $amount = (int) ($parsed['amount_toman'] ?? 0);
    $hash = (string) ($parsed['receipt_hash'] ?? '');
    if ($amount <= 0 || $hash === '' || !empty($parsed['is_debit'])) {
        return ['ok' => false, 'status' => 'ignored', 'reason' => 'invalid_or_debit'];
    }

    // Strict dedupe check
    $dup = $pdo->prepare("SELECT id, status, matched_order_id FROM receipt_matches WHERE receipt_hash = ? LIMIT 1");
    $dup->execute([$hash]);
    if ($existing = $dup->fetch(PDO::FETCH_ASSOC)) {
        return ['ok' => false, 'status' => 'duplicate', 'existing' => $existing];
    }

    $cutoff = date('Y/m/d H:i:s', time() - (max(5, $windowMinutes) * 60));

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("
            SELECT id, id_user, id_order, price, Payment_Method
            FROM payment_report
            WHERE payment_Status IN ('waiting', 'Unpaid')
              AND Payment_Method = 'cart to cart'
              AND CAST(price AS UNSIGNED) = ?
              AND time >= ?
            ORDER BY id DESC
            LIMIT 2
            FOR UPDATE
        ");
        $stmt->execute([$amount, $cutoff]);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (count($candidates) !== 1) {
            $status = count($candidates) === 0 ? 'unmatched' : 'ambiguous';
            $pdo->prepare("
                INSERT INTO receipt_matches (receipt_hash, source, amount_toman, tracking_code, card_last4, status, raw_excerpt)
                VALUES (?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $hash, $source, $amount,
                $parsed['tracking_code'] ?? null,
                $parsed['card_last4'] ?? null,
                $status,
                $parsed['raw_excerpt'] ?? null,
            ]);
            $pdo->commit();
            return ['ok' => false, 'status' => $status, 'candidates' => count($candidates)];
        }

        $pay = $candidates[0];
        $updPay = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid' WHERE id = ? AND payment_Status IN ('waiting', 'Unpaid')");
        $updPay->execute([(int) $pay['id']]);
        if ($updPay->rowCount() === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'status' => 'already_paid'];
        }
        if (!$skipDirectBalanceCredit) {
            $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")
                ->execute([$amount, (string) $pay['id_user']]);
        }
        $pdo->prepare("
            INSERT INTO receipt_matches (receipt_hash, source, amount_toman, tracking_code, card_last4, matched_order_id, matched_user_id, status, raw_excerpt)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'matched', ?)
        ")->execute([
            $hash, $source, $amount,
            $parsed['tracking_code'] ?? null,
            $parsed['card_last4'] ?? null,
            (string) $pay['id_order'],
            (string) $pay['id_user'],
            $parsed['raw_excerpt'] ?? null,
        ]);
        $pdo->commit();

        if ($onApproved !== null) {
            $onApproved($pay);
        }

        return ['ok' => true, 'status' => 'matched', 'order_id' => (string) $pay['id_order'], 'user_id' => (string) $pay['id_user'], 'amount_toman' => $amount];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'status' => 'error', 'reason' => $e->getMessage()];
    }
}

/**
 * Download a Telegram photo by file_id and return base64 + mime_type for Vision OCR.
 */
function receipt_ocr_download_tg_photo(string $botToken, string $fileId): ?array
{
    if ($botToken === '' || $fileId === '') {
        return null;
    }
    $ch = curl_init('https://api.telegram.org/bot' . $botToken . '/getFile?file_id=' . rawurlencode($fileId));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]);
    $raw = curl_exec($ch);
    $info = is_string($raw) ? json_decode($raw, true) : null;
    $fp = (string) ($info['result']['file_path'] ?? '');
    if ($fp === '') {
        return null;
    }
    $ch2 = curl_init('https://api.telegram.org/file/bot' . $botToken . '/' . ltrim($fp, '/'));
    curl_setopt_array($ch2, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 5]);
    $bytes = curl_exec($ch2);
    if (!is_string($bytes) || strlen($bytes) < 200 || strlen($bytes) > 6 * 1024 * 1024) {
        return null;
    }
    $ext = strtolower(pathinfo($fp, PATHINFO_EXTENSION));
    $mime = ($ext === 'png') ? 'image/png' : (($ext === 'webp') ? 'image/webp' : 'image/jpeg');
    return ['base64' => base64_encode($bytes), 'mime' => $mime];
}

/**
 * Pluggable Receipt Image OCR adapter (Gemini Vision API or custom OCR endpoint).
 * Gracefully falls back to manual queue when no API key is configured.
 */
function receipt_ocr_extract(string $imageBase64, string $mimeType = 'image/jpeg'): array
{
    $apiKey = trim((string) (function_exists('config_get') ? config_get('setting', 'receipt_ocr_api_key', '') : ''));
    if ($apiKey === '') {
        return ['ok' => false, 'reason' => 'ocr_not_configured'];
    }

    $endpoint = trim((string) (function_exists('config_get') ? config_get('setting', 'receipt_ocr_endpoint', '') : ''));
    if ($endpoint === '') {
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=' . rawurlencode($apiKey);
    }

    $prompt = 'Analyze this Iranian bank transfer receipt screenshot and return STRICT JSON ONLY (no markdown, no explanation): '
        . '{"is_bank_receipt": true|false, "amount_toman": integer, "tracking_code": string|null, "dest_card_last4": string|null, "bank_name": string|null}. '
        . 'Rules: If amount is written in Rials (ریال / Rial), divide by 10 to convert to Tomans. If written in Tomans (تومان / تومن), keep as-is. '
        . 'dest_card_last4 must be the last 4 digits of the DESTINATION card/account if visible, else null.';

    $payload = [
        'contents' => [[
            'role' => 'user',
            'parts' => [
                ['text' => $prompt],
                ['inline_data' => ['mime_type' => $mimeType, 'data' => $imageBase64]],
            ],
        ]],
    ];

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 18,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($raw === false || $code >= 400) {
        return ['ok' => false, 'reason' => 'ocr_http_' . $code];
    }
    $dec = json_decode((string) $raw, true);
    $txt = (string) ($dec['candidates'][0]['content']['parts'][0]['text'] ?? '');
    if (preg_match('/\{[^}]+\}/s', $txt, $jm)) {
        $obj = json_decode($jm[0], true);
        if (is_array($obj)) {
            $isReceipt = !empty($obj['is_bank_receipt']);
            $amt = max(0, (int) ($obj['amount_toman'] ?? 0));
            $trk = isset($obj['tracking_code']) && $obj['tracking_code'] !== '' ? preg_replace('/[^0-9A-Za-z\-]/', '', (string) $obj['tracking_code']) : null;
            $last4 = isset($obj['dest_card_last4']) && $obj['dest_card_last4'] !== '' ? preg_replace('/\D/', '', (string) $obj['dest_card_last4']) : null;
            if ($last4 !== null && strlen($last4) > 4) {
                $last4 = substr($last4, -4);
            }
            return [
                'ok'              => $isReceipt && $amt > 0,
                'is_bank_receipt' => $isReceipt,
                'amount_toman'    => $amt,
                'tracking_code'   => $trk,
                'dest_card_last4' => $last4,
                'bank_name'       => isset($obj['bank_name']) ? trim((string) $obj['bank_name']) : null,
                'receipt_hash'    => hash('sha256', 'ocr:' . ($trk ?? '') . '|' . $amt),
                'raw_excerpt'     => mb_substr($jm[0], 0, 240),
            ];
        }
    }
    return ['ok' => false, 'reason' => 'ocr_unparseable'];
}

/**
 * Ensure lightweight OCR tracking-code history table exists for duplicate-receipt detection.
 */
function receipt_ocr_ensure_history_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS receipt_ocr_history (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                tracking_code VARCHAR(64) NOT NULL,
                receipt_hash VARCHAR(64) NOT NULL DEFAULT '',
                order_id VARCHAR(64) NOT NULL,
                user_id VARCHAR(64) NOT NULL,
                amount_toman INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(24) NOT NULL DEFAULT 'seen',
                created_at INT UNSIGNED NOT NULL DEFAULT 0,
                UNIQUE KEY uniq_ocr_trk_order (tracking_code, order_id),
                KEY idx_ocr_trk (tracking_code),
                KEY idx_ocr_hash (receipt_hash)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    } catch (Throwable $e) {
    }
    $done = true;
}

/**
 * Check whether this OCR tracking code was already submitted for a different order.
 * Returns previous record if duplicate, else null.
 */
function receipt_ocr_find_duplicate(PDO $pdo, string $trackingCode, string $currentOrderId): ?array
{
    $clean = preg_replace('/[^0-9A-Za-z]/', '', trim($trackingCode));
    if (strlen($clean) < 5) {
        return null;
    }
    receipt_ocr_ensure_history_table($pdo);

    try {
        $st = $pdo->prepare("
            SELECT order_id, user_id, amount_toman, status, created_at
            FROM receipt_ocr_history
            WHERE tracking_code = ? AND order_id != ?
            ORDER BY id ASC
            LIMIT 1
        ");
        $st->execute([$clean, $currentOrderId]);
        $prev = $st->fetch(PDO::FETCH_ASSOC);
        if ($prev) {
            return $prev;
        }
    } catch (Throwable $e) {
    }

    try {
        $st2 = $pdo->prepare("
            SELECT matched_order_id AS order_id, matched_user_id AS user_id, amount_toman, status, UNIX_TIMESTAMP(created_at) AS created_at
            FROM receipt_matches
            WHERE tracking_code = ? AND matched_order_id IS NOT NULL AND matched_order_id != '' AND matched_order_id != ?
            ORDER BY id ASC
            LIMIT 1
        ");
        $st2->execute([$clean, $currentOrderId]);
        $prev2 = $st2->fetch(PDO::FETCH_ASSOC);
        if ($prev2) {
            return $prev2;
        }
    } catch (Throwable $e) {
    }

    return null;
}

function receipt_ocr_record_history(PDO $pdo, string $trackingCode, string $receiptHash, string $orderId, string $userId, int $amountToman, string $status = 'seen'): void
{
    $clean = preg_replace('/[^0-9A-Za-z]/', '', trim($trackingCode));
    if (strlen($clean) < 5 || $orderId === '') {
        return;
    }
    receipt_ocr_ensure_history_table($pdo);
    try {
        $pdo->prepare("
            INSERT INTO receipt_ocr_history (tracking_code, receipt_hash, order_id, user_id, amount_toman, status, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE status = VALUES(status), amount_toman = VALUES(amount_toman)
        ")->execute([$clean, $receiptHash, $orderId, $userId, max(0, $amountToman), $status, time()]);
    } catch (Throwable $e) {
    }
}

/**
 * Anti-fraud cross-verification: matches OCR-extracted receipt against real unmatched bank SMS in receipt_matches.
 * Never auto-approves from OCR alone; requires a real incoming bank SMS of the exact OCR amount.
 * Detects duplicate receipts by tracking code, blocks auto-approval, and attaches a clear warning for admins.
 */
function receipt_ocr_cross_verify_sms(PDO $pdo, array $paymentReport, array $ocr, callable $onApproved, int $windowMinutes = 90): array
{
    if (empty($ocr['ok']) || empty($ocr['amount_toman'])) {
        return ['matched' => false, 'status' => 'ocr_failed', 'admin_note' => ''];
    }

    $ocrAmt = (int) $ocr['amount_toman'];
    $expected = (int) ($paymentReport['price'] ?? 0);
    $orderId = (string) ($paymentReport['id_order'] ?? '');
    $uid = (string) ($paymentReport['id_user'] ?? '');
    $trk = preg_replace('/[^0-9A-Za-z]/', '', (string) ($ocr['tracking_code'] ?? ''));
    $rHash = (string) ($ocr['receipt_hash'] ?? '');
    $last4 = (string) ($ocr['dest_card_last4'] ?? '');
    $amtFmt = number_format($ocrAmt);

    // 1. Duplicate tracking code check (anti-reuse / anti-fraud)
    if (strlen($trk) >= 5) {
        $dup = receipt_ocr_find_duplicate($pdo, $trk, $orderId);
        if (is_array($dup)) {
            $prevOrd = htmlspecialchars((string) ($dup['order_id'] ?? '—'), ENT_QUOTES, 'UTF-8');
            $prevUid = htmlspecialchars((string) ($dup['user_id'] ?? '—'), ENT_QUOTES, 'UTF-8');
            $prevAmt = number_format((int) ($dup['amount_toman'] ?? 0));
            $prevTs = (int) ($dup['created_at'] ?? 0);
            $prevDate = $prevTs > 0
                ? (new DateTimeImmutable('@' . $prevTs))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y/m/d H:i')
                : '—';
            $sameUserTxt = ($prevUid === $uid) ? 'همین کاربر' : "کاربر <code>{$prevUid}</code>";
            return [
                'matched'    => false,
                'status'     => 'duplicate_receipt',
                'duplicate'  => $dup,
                'admin_note' => "🚨 <b>هشدار رسید تکراری (تقلب احتمالی)!</b>\n"
                    . "🔎 کد پیگیری <code>{$trk}</code> قبلاً برای سفارش <code>#{$prevOrd}</code> توسط {$sameUserTxt} (مبلغ <b>{$prevAmt} تومان</b> · تاریخ <code>{$prevDate}</code>) ارسال شده است!\n"
                    . "⛔ تایید خودکار مسدود شد — لطفاً با دقت بررسی یا رد کنید.",
            ];
        }
        receipt_ocr_record_history($pdo, $trk, $rHash, $orderId, $uid, $ocrAmt, 'seen');
    }

    // Optional destination card last4 check against our configured bank cards
    if ($last4 !== '' && strlen($last4) === 4) {
        try {
            $ourCards = $pdo->query("SELECT cardnumber FROM card_number")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($ourCards)) {
                $cardOk = false;
                foreach ($ourCards as $cn) {
                    $digits = preg_replace('/\D/', '', (string) $cn);
                    if (strlen($digits) >= 4 && substr($digits, -4) === $last4) {
                        $cardOk = true;
                        break;
                    }
                }
                if (!$cardOk) {
                    return [
                        'matched' => false,
                        'status' => 'card_mismatch',
                        'admin_note' => "🤖 <b>OCR:</b> مبلغ {$amtFmt} ت" . ($trk !== '' ? " | پیگیری: {$trk}" : '') . "\n⚠️ <b>هشدار:</b> ۴ رقم آخر کارت مقصد (<code>{$last4}</code>) با کارت‌های ثبت‌شده مطابقت ندارد!",
                    ];
                }
            }
        } catch (Throwable $e) {
        }
    }

    try {
        $pdo->beginTransaction();
        $stSms = $pdo->prepare("
            SELECT id, amount_toman, tracking_code, raw_excerpt, created_at
            FROM receipt_matches
            WHERE status = 'unmatched'
              AND source IN ('sms_relay', 'sms_hook')
              AND amount_toman = ?
              AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
            ORDER BY id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $stSms->execute([$ocrAmt, max(15, $windowMinutes)]);
        $smsRow = $stSms->fetch(PDO::FETCH_ASSOC);

        if (!$smsRow) {
            $pdo->rollBack();
            return [
                'matched' => false,
                'status' => 'sms_not_found',
                'admin_note' => "🤖 <b>OCR:</b> مبلغ <b>{$amtFmt} تومان</b>" . ($trk !== '' ? " | پیگیری: <code>{$trk}</code>" : '') . " | ⏳ پیامک بانکی هم‌مبلغ هنوز ثبت نشده",
            ];
        }

        // Real bank SMS exists! Check if paid amount covers the invoice (allowing up to 999 Toman micro-offset tolerance)
        $minAcceptable = max(1000, $expected - 999);
        if ($ocrAmt < $minAcceptable) {
            $pdo->rollBack();
            $diffFmt = number_format(max(0, $expected - $ocrAmt));
            return [
                'matched' => false,
                'status' => 'underpaid',
                'admin_note' => "🤖 <b>OCR + پیامک بانکی:</b> ✅ واریز واقعی <b>{$amtFmt} تومان</b> تایید شد، اما مبلغ فاکتور " . number_format($expected) . " تومان است (⚠️ کسری: <b>{$diffFmt} تومان</b>)",
            ];
        }

        // Atomic claim on both payment_report and receipt_matches
        // Keep payment_report.price at $expected (which includes micro-offset) when user overpaid,
        // and credit ONLY the genuine overpayment ($ocrAmt - $expected) to the user's wallet.
        $overpayAboveInvoice = max(0, $ocrAmt - $expected);
        $storedPrice = ($overpayAboveInvoice > 0) ? $expected : $ocrAmt;
        $updPay = $pdo->prepare("UPDATE payment_report SET payment_Status = 'paid', price = ? WHERE id_order = ? AND payment_Status NOT IN ('paid', 'reject')");
        $updPay->execute([(string) $storedPrice, $orderId]);
        if ($updPay->rowCount() === 0) {
            $pdo->rollBack();
            return ['matched' => false, 'status' => 'already_processed', 'admin_note' => ''];
        }

        if ($overpayAboveInvoice > 0 && $uid !== '') {
            $pdo->prepare("UPDATE user SET Balance = Balance + ? WHERE id = ?")->execute([$overpayAboveInvoice, $uid]);
        }

        $pdo->prepare("UPDATE receipt_matches SET status = 'matched', matched_order_id = ?, matched_user_id = ?, tracking_code = COALESCE(NULLIF(tracking_code, ''), ?) WHERE id = ? AND status = 'unmatched'")
            ->execute([$orderId, $uid, $trk !== '' ? $trk : null, (int) $smsRow['id']]);
        $pdo->commit();
        if (strlen($trk) >= 5) {
            receipt_ocr_record_history($pdo, $trk, $rHash, $orderId, $uid, $ocrAmt, 'approved');
        }

        if ($overpayAboveInvoice > 0 && $uid !== '' && function_exists('sendmessage')) {
            $uRowEx = function_exists('select') ? select('user', 'Balance, lang', 'id', $uid, 'select') : null;
            $uLangEx = is_array($uRowEx) ? (string) ($uRowEx['lang'] ?? 'fa') : 'fa';
            $exFmt = number_format($overpayAboveInvoice);
            $newBalFmt = number_format((int) ($uRowEx['Balance'] ?? $overpayAboveInvoice));
            $exMsg = match ($uLangEx) {
                'en' => "💰 <b>Overpayment Credited to Wallet</b>\n\nYou paid <b>{$exFmt} Toman</b> more than the invoice amount. The excess has been added to your wallet.\n💳 New Balance: <b>{$newBalFmt} Toman</b>",
                'ar' => "💰 <b>تم إضافة المبلغ الزائد إلى محفظتك</b>\n\nقمت بدفع <b>{$exFmt} تومان</b> إضافي فوق مبلغ الفاتورة وتمت إضافته لمحفظتك.\n💳 الرصيد الجديد: <b>{$newBalFmt} تومان</b>",
                'ru' => "💰 <b>Переплата зачислена на баланс</b>\n\nСумма переплаты <b>{$exFmt} Toman</b> зачислена в ваш кошелёк.\n💳 Новый баланс: <b>{$newBalFmt} Toman</b>",
                'zh' => "💰 <b>多付金额已退入钱包</b>\n\n您超出账单金额的 <b>{$exFmt} Toman</b> 已自动存入钱包。\n💳 当前余额：<b>{$newBalFmt} Toman</b>",
                default => "💰 <b>واریز مازاد پرداخت به کیف پول</b>\n\nمبلغ <b>{$exFmt} تومان</b> بیشتر از مبلغ فاکتور واریز کردید که به‌صورت خودکار به کیف پول شما اضافه شد.\n💳 موجودی جدید کیف پول: <b>{$newBalFmt} تومان</b>",
            };
            sendmessage($uid, $exMsg, null, 'HTML');
        }

        $paymentReport['price'] = (string) $storedPrice;
        $paymentReport['payment_Status'] = 'paid';
        $onApproved($paymentReport, $smsRow, $ocr);

        return [
            'matched' => true,
            'status' => 'auto_approved',
            'paid_toman' => $ocrAmt,
            'sms_row' => $smsRow,
            'admin_note' => "🤖 <b>تایید خودکار OCR + پیامک بانکی</b> (مبلغ: {$amtFmt} تومان)",
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('OCR cross-verify error: ' . $e->getMessage());
        return ['matched' => false, 'status' => 'error', 'admin_note' => ''];
    }
}
