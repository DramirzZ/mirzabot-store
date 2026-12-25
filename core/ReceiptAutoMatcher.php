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
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.0-flash:generateContent?key=' . rawurlencode($apiKey);
    }

    $payload = [
        'contents' => [[
            'parts' => [
                ['text' => 'Extract Iranian bank transfer receipt fields as strict JSON: {"amount_toman": int, "tracking_code": string|null, "card_last4": string|null}. Convert Rials to Tomans by dividing by 10. Return ONLY JSON.'],
                ['inline_data' => ['mime_type' => $mimeType, 'data' => $imageBase64]],
            ],
        ]],
    ];

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_TIMEOUT        => 15,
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
        if (is_array($obj) && !empty($obj['amount_toman'])) {
            $amt = (int) $obj['amount_toman'];
            $trk = isset($obj['tracking_code']) ? (string) $obj['tracking_code'] : null;
            return [
                'ok'            => true,
                'amount_toman'  => $amt,
                'tracking_code' => $trk,
                'card_last4'    => isset($obj['card_last4']) ? (string) $obj['card_last4'] : null,
                'receipt_hash'  => hash('sha256', 'ocr:' . ($trk ?? '') . '|' . $amt),
                'raw_excerpt'   => mb_substr($jm[0], 0, 240),
            ];
        }
    }
    return ['ok' => false, 'reason' => 'ocr_unparseable'];
}
