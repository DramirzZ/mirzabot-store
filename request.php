<?php
require_once 'config.php';

class CurlRequest {
    private $url;
    private $headers = [];
    private $timeout = null;
    private $authToken = null;
    private $cookie = null;
    private $verifySsl = true;
    private $proxyUrl = null;
    public function __construct($url, $verifySsl = null) {
        global $request_exec_timeout;
        $this->url = $url;
        $this->timeout = $request_exec_timeout;
        if ($verifySsl !== null) {
            $this->verifySsl = (bool) $verifySsl;
        } else {
            $envSkip = strtolower(trim((string) (getenv('MIRZA_ALLOW_INSECURE_SSL') ?: '0')));
            $this->verifySsl = !in_array($envSkip, ['1', 'true', 'on', 'yes'], true);
        }
    }

    public function setHeaders(array $headers) {
        $this->headers = array_merge($this->headers, $headers);
    }

    public function setBearerToken($token) {
        $this->authToken = $token;
    }
    
    public function setCookie($cookieStr) {
        $this->cookie = $cookieStr;
    }

    public function setProxy(?string $proxyUrl) {
        $this->proxyUrl = $proxyUrl !== null ? trim($proxyUrl) : null;
    }

    private function prepareHeaders() {
        $headers = $this->headers;

        if ($this->authToken) {
            $headers[] = "Authorization: Bearer {$this->authToken}";
        }
        return $headers;
    }

    private function execute($method, $data = null) {
        $this->timeout = !$this->timeout  ?  10000 : $this->timeout;
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, $this->timeout);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $this->verifySsl);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->verifySsl ? 2 : 0);
        $proxyToUse = $this->proxyUrl;
        if (($proxyToUse === null || $proxyToUse === '') && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            static $panelProxyCache = null;
            if ($panelProxyCache === null) {
                $panelProxyCache = [];
                try {
                    foreach ($GLOBALS['pdo']->query("SELECT url_panel, proxy_url FROM marzban_panel WHERE proxy_url IS NOT NULL AND proxy_url <> ''")->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                        $h = strtolower((string) parse_url((string) $pr['url_panel'], PHP_URL_HOST));
                        if ($h !== '') {
                            $panelProxyCache[$h] = trim((string) $pr['proxy_url']);
                        }
                    }
                } catch (Throwable $e) {
                }
            }
            $reqHost = strtolower((string) parse_url((string) $this->url, PHP_URL_HOST));
            if ($reqHost !== '' && isset($panelProxyCache[$reqHost])) {
                $proxyToUse = $panelProxyCache[$reqHost];
            }
        }
        if (!empty($proxyToUse)) {
            if (!function_exists('panel_apply_curl_proxy') && is_file(__DIR__ . '/core/MaintenanceGuard.php')) {
                require_once __DIR__ . '/core/MaintenanceGuard.php';
            }
            if (function_exists('panel_apply_curl_proxy')) {
                panel_apply_curl_proxy($ch, ['proxy_url' => $proxyToUse]);
            }
        }

        $finalHeaders = $this->prepareHeaders();
        if (!empty($finalHeaders)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $finalHeaders);
        }
        if ($this->cookie) {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $this->cookie);   
        }
        if ($data) {
            if (is_array($data)) {
                $data = http_build_query($data);
            }
            curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
        }

        $response = curl_exec($ch);
        if (curl_errno($ch)) {
            $error = curl_error($ch);
            return [
                'status' => null,
                'body' => null,
                'error' => $error,
            ];
        }
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return [
            'status' => $httpCode,
            'body' => $response
        ];
    }

    public function get() {
        return $this->execute("GET");
    }

    public function post($data) {
        return $this->execute("POST", $data);
    }

    public function put($data) {
        return $this->execute("PUT", $data);
    }

    public function delete($data = null) {
        return $this->execute("DELETE", $data);
    }
    public function PATCH($data = null){
        return $this->execute('PATCH',$data);
    }
}