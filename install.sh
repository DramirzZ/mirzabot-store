#!/usr/bin/env bash
# ==============================================================================
#  MirzaBot Store — Automated Installer & Interactive CLI Manager (`mirzastore`)
#  Repository: https://github.com/DramirzZ/mirzabot-store
#  Usage:
#    One-line install:
#      bash <(curl -fsSL https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh)
#    Manage anytime:
#      mirzastore [menu|install|update|status|doctor|restart|backup|restore|logs|token|password|cron|harden|uninstall]
# ==============================================================================

set -o pipefail

# --- Constants ---
REPO_URL="https://github.com/DramirzZ/mirzabot-store.git"
RAW_INSTALL_URL="https://raw.githubusercontent.com/DramirzZ/mirzabot-store/main/install.sh"
APP_DIR="/var/www/mirzabot-store"
BIN_PATH="/usr/local/bin/mirzastore"
BIN_ALIAS="/usr/local/bin/mirzabot-store"
BACKUP_DIR="/root/mirzastore-backups"
CF_CONF="/etc/apache2/cloudflare-require.conf"
CRON_FILE="/etc/cron.d/mirzabot-store"

# --- Colors ---
C_RED='\033[1;31m'
C_GRN='\033[1;32m'
C_YLW='\033[1;33m'
C_BLU='\033[1;34m'
C_CYN='\033[1;36m'
C_WHT='\033[1;37m'
C_DIM='\033[0;37m'
C_RST='\033[0m'

log_ok()   { echo -e " ${C_GRN}[✔]${C_RST} $*"; }
log_info() { echo -e " ${C_CYN}[i]${C_RST} $*"; }
log_warn() { echo -e " ${C_YLW}[!]${C_RST} $*"; }
log_err()  { echo -e " ${C_RED}[✘]${C_RST} $*"; }

require_root() {
    if [[ "${EUID:-$(id -u)}" -ne 0 ]]; then
        log_err "Please run as root (use: sudo mirzastore)."
        exit 1
    fi
}

pause_enter() {
    echo ""
    read -rp " Press Enter to return to menu..." _
}

# Install/refresh /usr/local/bin/mirzastore so `mirzastore` works globally
install_cli_binary() {
    local src="${BASH_SOURCE[0]:-}"
    if [[ -n "$src" && -f "$src" && "$(readlink -f "$src" 2>/dev/null)" != "$(readlink -f "$BIN_PATH" 2>/dev/null)" ]]; then
        cp -f "$src" "$BIN_PATH"
        sed -i 's/\r$//' "$BIN_PATH"
        chmod +x "$BIN_PATH"
        ln -sf "$BIN_PATH" "$BIN_ALIAS"
    elif [[ ! -x "$BIN_PATH" && -f "$APP_DIR/install.sh" ]]; then
        cp -f "$APP_DIR/install.sh" "$BIN_PATH"
        sed -i 's/\r$//' "$BIN_PATH"
        chmod +x "$BIN_PATH"
        ln -sf "$BIN_PATH" "$BIN_ALIAS"
    fi
}

# Read a PHP string variable from config.php safely
cfg_get() {
    local var="$1"
    [[ -f "$APP_DIR/config.php" ]] || return 0
    php -r '
        $c = @file_get_contents($argv[1]);
        $pat = "/\\$" . preg_quote($argv[2], "/") . "\\s*=\\s*[\x27\"]([^\x27\"]*)[\x27\"]/";
        if ($c && preg_match($pat, $c, $m)) {
            echo $m[1];
        }
    ' "$APP_DIR/config.php" "$var" 2>/dev/null
}

write_cf_allowlist() {
    cat > "$CF_CONF" <<'EOF'
<RequireAny>
    Require ip 127.0.0.1 ::1
    # Cloudflare IPv4
    Require ip 173.245.48.0/20
    Require ip 103.21.244.0/22
    Require ip 103.22.200.0/22
    Require ip 103.31.4.0/22
    Require ip 141.101.64.0/18
    Require ip 108.162.192.0/18
    Require ip 190.93.240.0/20
    Require ip 188.114.96.0/20
    Require ip 197.234.240.0/22
    Require ip 198.41.128.0/17
    Require ip 162.158.0.0/15
    Require ip 104.16.0.0/13
    Require ip 104.24.0.0/14
    Require ip 172.64.0.0/13
    Require ip 131.0.72.0/22
    # Cloudflare IPv6
    Require ip 2400:cb00::/32
    Require ip 2606:4700::/32
    Require ip 2803:f800::/32
    Require ip 2405:b500::/32
    Require ip 2405:8100::/32
    Require ip 2a06:98c0::/29
    Require ip 2c0f:f248::/32
</RequireAny>
EOF
}

tune_php_stack() {
    local php_mm
    php_mm=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || echo "")
    [[ -z "$php_mm" ]] && return 0
    mkdir -p "/etc/php/${php_mm}/mods-available"
    cat > "/etc/php/${php_mm}/mods-available/mirzabot-perf.ini" <<'EOF'
pcre.jit=0
opcache.enable=1
opcache.memory_consumption=128
opcache.interned_strings_buffer=16
opcache.max_accelerated_files=10000
opcache.revalidate_freq=2
apc.enabled=1
apc.shm_size=64M
EOF
    [[ -d "/etc/php/${php_mm}/apache2/conf.d" ]] && ln -sf "/etc/php/${php_mm}/mods-available/mirzabot-perf.ini" "/etc/php/${php_mm}/apache2/conf.d/99-mirzabot-perf.ini"
    [[ -d "/etc/php/${php_mm}/cli/conf.d" ]]     && ln -sf "/etc/php/${php_mm}/mods-available/mirzabot-perf.ini" "/etc/php/${php_mm}/cli/conf.d/99-mirzabot-perf.ini"
}

run_all_migrations() {
    cd "$APP_DIR" || return 1
    php table.php >/dev/null 2>&1 || true
    php -r '
        require "config.php";
        if (is_file("shop/schema.php")) {
            require_once "shop/schema.php";
            if (function_exists("shopEnsureSchema")) shopEnsureSchema($pdo);
        }
        foreach (glob("db/migrations/*.php") as $f) {
            $fn = require $f;
            if (is_callable($fn)) {
                $rf = new ReflectionFunction($fn);
                if ($rf->getNumberOfRequiredParameters() <= 1) {
                    $fn($pdo);
                }
            }
        }
    '
}

set_telegram_webhook() {
    cd "$APP_DIR" || return 1
    php -r '
        require "config.php";
        require_once "function.php";
        $ws = (string) (config_all("setting", true)["webhook_secret"] ?? "");
        if ($ws === "" || strlen($ws) < 32) {
            $ws = bin2hex(random_bytes(24));
            config_set("setting", "webhook_secret", $ws);
        }
        $ch = curl_init("https://api.telegram.org/bot{$APIKEY}/setWebhook");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POSTFIELDS => http_build_query([
                "url" => "https://{$domainhosts}/index.php",
                "secret_token" => $ws,
            ]),
        ]);
        $res = curl_exec($ch);
        $dec = json_decode((string)$res, true);
        if (!empty($dec["ok"])) {
            echo "OK\n";
        } else {
            echo "FAIL: " . ($dec["description"] ?? $res) . "\n";
            exit(1);
        }
    '
}

# ==============================================================================
#  1. STEP-BY-STEP INTERACTIVE INSTALLER
# ==============================================================================
cmd_install() {
    clear
    echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    echo -e "  ${C_WHT}🚀 MirzaBot Store — Step-by-Step Server Installer${C_RST}"
    echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    echo ""

    # Detect port 80/443 usage (e.g., xray / VPN node)
    local port80_busy=0 port443_busy=0
    ss -tln 2>/dev/null | grep -qE ':80\s'  && port80_busy=1
    ss -tln 2>/dev/null | grep -qE ':443\s' && port443_busy=1
    if [[ "$port80_busy" -eq 1 || "$port443_busy" -eq 1 ]]; then
        log_warn "Port 80 or 443 is already in use (e.g. Xray/Nginx). Cloudflare Origin Port mode (9443) is recommended!"
    fi

    # Step 1: Domain(s)
    local BOT_DOMAIN STATUS_DOMAIN SSL_MODE LISTEN_PORT CF_ONLY
    while true; do
        read -rp " [1/6] Bot & Panel Domain (e.g. storebot.example.com): " BOT_DOMAIN
        BOT_DOMAIN=$(echo "$BOT_DOMAIN" | tr '[:upper:]' '[:lower:]' | sed -E 's|^https?://||; s|/.*||; s|[[:space:]]||g')
        [[ "$BOT_DOMAIN" =~ ^[a-z0-9.-]+\.[a-z]{2,}$ ]] && break
        log_err "Invalid domain format. Try again."
    done

    read -rp " [2/6] Isolated Status Page Domain (optional, Enter to skip): " STATUS_DOMAIN
    STATUS_DOMAIN=$(echo "$STATUS_DOMAIN" | tr '[:upper:]' '[:lower:]' | sed -E 's|^https?://||; s|/.*||; s|[[:space:]]||g')

    # Step 2: Port & SSL mode
    echo ""
    echo -e " ${C_WHT}Select SSL & Port Mode:${C_RST}"
    echo -e "   ${C_YLW}[1]${C_RST} Cloudflare Proxied + Origin Port 9443 ${C_GRN}(Recommended if Xray/VPN is on 80/443)${C_RST}"
    echo -e "   ${C_YLW}[2]${C_RST} Direct Let's Encrypt SSL on Port 443 ${C_DIM}(Requires free ports 80 & 443)${C_RST}"
    local def_mode="1"
    [[ "$port80_busy" -eq 0 && "$port443_busy" -eq 0 ]] && def_mode="1"
    read -rp " [3/6] Choose mode [1/2] (default ${def_mode}): " SSL_MODE
    SSL_MODE="${SSL_MODE:-$def_mode}"
    if [[ "$SSL_MODE" == "2" ]]; then
        LISTEN_PORT="443"
        CF_ONLY="0"
    else
        read -rp "       Apache SSL Origin Port (default 9443): " LISTEN_PORT
        LISTEN_PORT="${LISTEN_PORT:-9443}"
        read -rp "       Restrict port ${LISTEN_PORT} to Cloudflare IPs only? [Y/n]: " CF_ONLY
        [[ "${CF_ONLY,,}" == "n" ]] && CF_ONLY="0" || CF_ONLY="1"
    fi

    # Step 3: Telegram Bot Token (live getMe validation)
    local BOT_TOKEN BOT_USERNAME=""
    while true; do
        read -rp " [4/6] Telegram Bot Token (from @BotFather): " BOT_TOKEN
        BOT_TOKEN=$(echo "$BOT_TOKEN" | tr -d '[:space:]')
        if [[ ! "$BOT_TOKEN" =~ ^[0-9]+:[A-Za-z0-9_-]{20,}$ ]]; then
            log_err "Invalid bot token format."
            continue
        fi
        log_info "Verifying token with Telegram API..."
        local me_json
        me_json=$(curl -fsSL --max-time 10 "https://api.telegram.org/bot${BOT_TOKEN}/getMe" 2>/dev/null || echo "")
        if echo "$me_json" | grep -q '"ok":true'; then
            BOT_USERNAME=$(echo "$me_json" | sed -n 's/.*"username":"\([^"]*\)".*/\1/p')
            log_ok "Connected to @${BOT_USERNAME}"
            break
        else
            log_warn "Could not verify token online (network/token issue). Use anyway? [y/N]: "
            read -r yn
            if [[ "${yn,,}" == "y" ]]; then
                read -rp "       Enter bot username (without @): " BOT_USERNAME
                break
            fi
        fi
    done

    # Step 4: Admin Telegram ID
    local ADMIN_TG_ID
    while true; do
        read -rp " [5/6] Admin Telegram Numeric ID (e.g. 7062392497): " ADMIN_TG_ID
        ADMIN_TG_ID=$(echo "$ADMIN_TG_ID" | tr -d '[:space:]')
        [[ "$ADMIN_TG_ID" =~ ^[0-9]{5,15}$ ]] && break
        log_err "Must be a numeric Telegram ID."
    done

    # Step 5: Panel credentials & DB
    local PANEL_USER PANEL_PASS DB_NAME DB_USER DB_PASS
    read -rp " [6/6] Web Panel Username (default admin): " PANEL_USER
    PANEL_USER="${PANEL_USER:-admin}"
    read -rp "       Web Panel Password (Enter to auto-generate strong password): " PANEL_PASS
    if [[ -z "$PANEL_PASS" ]]; then
        PANEL_PASS="Ms#$(openssl rand -hex 6)!9K"
    fi
    DB_NAME="mirzabot_store"
    DB_USER="mirzabot"
    DB_PASS=$(openssl rand -hex 16)
    PANEL_ENC_KEY="mirza-panel-v1|$(openssl rand -hex 24)"

    echo ""
    echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    echo -e "  Domain:       ${C_WHT}${BOT_DOMAIN}${C_RST} (Port ${LISTEN_PORT})"
    [[ -n "$STATUS_DOMAIN" ]] && echo -e "  Status Page:  ${C_WHT}${STATUS_DOMAIN}${C_RST} (Isolated)"
    echo -e "  Telegram Bot: ${C_WHT}@${BOT_USERNAME}${C_RST} (Admin ID: ${ADMIN_TG_ID})"
    echo -e "  Panel Login:  ${C_WHT}${PANEL_USER}${C_RST}"
    echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    read -rp " Proceed with installation? [Y/n]: " confirm
    [[ "${confirm,,}" == "n" ]] && { log_warn "Installation cancelled."; return 1; }

    # --- Execute Installation ---
    export DEBIAN_FRONTEND=noninteractive
    log_info "Installing Apache2, MariaDB, PHP, APCu, Composer & tools..."
    apt-get update -qq
    apt-get install -y -qq apache2 mariadb-server php libapache2-mod-php php-mysql php-curl \
        php-mbstring php-xml php-zip php-gd php-intl php-bcmath php-apcu composer git curl unzip openssl >/dev/null 2>&1 || true
    dpkg --configure -a >/dev/null 2>&1 || true
    log_ok "Packages installed (PHP $(php -r 'echo PHP_VERSION;' 2>/dev/null))."

    tune_php_stack
    systemctl enable --now mariadb >/dev/null 2>&1

    log_info "Configuring MariaDB database (${DB_NAME})..."
    mariadb <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
ALTER USER '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL
    log_ok "Database ready."

    log_info "Cloning MirzaBot Store repository..."
    mkdir -p /var/www
    if [[ -d "$APP_DIR/.git" ]]; then
        git config --global --add safe.directory "$APP_DIR"
        cd "$APP_DIR" && git fetch origin main -q && git reset --hard origin/main -q
    else
        rm -rf "$APP_DIR"
        git clone --depth 1 -q "$REPO_URL" "$APP_DIR"
        git config --global --add safe.directory "$APP_DIR"
    fi

    log_info "Installing Composer dependencies..."
    cd "$APP_DIR"
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction -q
    log_ok "Composer dependencies ready."

    log_info "Writing hardened config.php..."
    cat > "$APP_DIR/config.php" <<EOF
<?php
\$request_exec_timeout = null;
\$dbhost = 'localhost';
\$dbname = '${DB_NAME}';
\$usernamedb = '${DB_USER}';
\$passworddb = '${DB_PASS}';
\$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
\$dsn = "mysql:host=\$dbhost;dbname=\$dbname;charset=utf8mb4";
try {
    \$pdo = new PDO(\$dsn, \$usernamedb, \$passworddb, \$options);
    \$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
} catch (\PDOException \$e) {
    error_log("Database connection failed: " . \$e->getMessage());
    die("error: database connection failed");
}
\$APIKEY = '${BOT_TOKEN}';
\$adminnumber = '${ADMIN_TG_ID}';
\$domainhosts = '${BOT_DOMAIN}';
\$usernamebot = '${BOT_USERNAME}';
\$panel_enc_key = '${PANEL_ENC_KEY}';
EOF

    log_info "Initializing database tables & running all migrations..."
    run_all_migrations
    php -r '
        require "config.php";
        $algo = defined("PASSWORD_ARGON2ID") ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hash = password_hash($argv[3], $algo);
        $s = $pdo->prepare("SELECT COUNT(*) FROM admin WHERE id_admin = ?");
        $s->execute([$argv[1]]);
        if ((int)$s->fetchColumn() === 0) {
            $pdo->prepare("INSERT INTO admin (id_admin, username, password, rule) VALUES (?, ?, ?, ?)")
                ->execute([$argv[1], $argv[2], $hash, "administrator"]);
        } else {
            $pdo->prepare("UPDATE admin SET username = ?, password = ?, rule = ? WHERE id_admin = ?")
                ->execute([$argv[2], $hash, "administrator", $argv[1]]);
        }
        $pdo->exec("INSERT INTO config (scope, name, value) VALUES (\x27setting\x27, \x27statuscategorygenral\x27, \x27oncategorys\x27) ON DUPLICATE KEY UPDATE value = \x27oncategorys\x27");
        if ($argv[4] !== "") {
            $pdo->prepare("INSERT INTO config (scope, name, value) VALUES (\x27setting\x27, \x27public_status_url\x27, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
                ->execute(["https://" . $argv[4]]);
        }
    ' "$ADMIN_TG_ID" "$PANEL_USER" "$PANEL_PASS" "$STATUS_DOMAIN"
    log_ok "Schema, migrations & admin account initialized."

    log_info "Configuring SSL & Apache VirtualHosts (Port ${LISTEN_PORT})..."
    mkdir -p /etc/ssl/private /etc/ssl/certs
    local san="DNS:${BOT_DOMAIN}"
    [[ -n "$STATUS_DOMAIN" ]] && san="${san},DNS:${STATUS_DOMAIN}"
    openssl req -x509 -nodes -days 3650 -newkey rsa:2048 \
        -keyout /etc/ssl/private/mirzastore-origin.key \
        -out /etc/ssl/certs/mirzastore-origin.crt \
        -subj "/CN=${BOT_DOMAIN}" \
        -addext "subjectAltName=${san}" >/dev/null 2>&1
    chmod 600 /etc/ssl/private/mirzastore-origin.key

    local req_directive="Require all granted"
    if [[ "$CF_ONLY" == "1" ]]; then
        write_cf_allowlist
        req_directive="Include ${CF_CONF}"
    fi

    if [[ "$LISTEN_PORT" == "443" ]]; then
        cat > /etc/apache2/ports.conf <<'EOF'
Listen 80
Listen 443
EOF
    else
        cat > /etc/apache2/ports.conf <<EOF
Listen ${LISTEN_PORT}
EOF
    fi

    cat > /etc/apache2/sites-available/mirzastore.conf <<EOF
<VirtualHost *:${LISTEN_PORT}>
    ServerName ${BOT_DOMAIN}
    DocumentRoot ${APP_DIR}

    SSLEngine on
    SSLCertificateFile /etc/ssl/certs/mirzastore-origin.crt
    SSLCertificateKeyFile /etc/ssl/private/mirzastore-origin.key

    <Directory ${APP_DIR}>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        ${req_directive}
    </Directory>

    <DirectoryMatch "/\.git">
        Require all denied
    </DirectoryMatch>

    ErrorLog \${APACHE_LOG_DIR}/mirzastore-error.log
    CustomLog \${APACHE_LOG_DIR}/mirzastore-access.log combined
</VirtualHost>
EOF

    a2dissite 000-default default-ssl >/dev/null 2>&1 || true
    a2enmod ssl rewrite headers >/dev/null 2>&1
    a2ensite mirzastore >/dev/null 2>&1

    if [[ -n "$STATUS_DOMAIN" ]]; then
        cat > /etc/apache2/sites-available/mirzastore-status.conf <<EOF
<VirtualHost *:${LISTEN_PORT}>
    ServerName ${STATUS_DOMAIN}
    DocumentRoot ${APP_DIR}

    SSLEngine on
    SSLCertificateFile /etc/ssl/certs/mirzastore-origin.crt
    SSLCertificateKeyFile /etc/ssl/private/mirzastore-origin.key

    <Directory ${APP_DIR}>
        Options -Indexes
        AllowOverride None
        ${req_directive}
    </Directory>

    RewriteEngine On
    RewriteRule ^/?$ /status.php [L,QSA]
    RewriteCond %{REQUEST_URI} !^/status\.php$
    RewriteCond %{REQUEST_URI} !^/panel/assets/fonts/.*\.woff2$
    RewriteRule ^ - [R=404,L]

    ErrorLog \${APACHE_LOG_DIR}/mirzastore-status-error.log
    CustomLog \${APACHE_LOG_DIR}/mirzastore-status-access.log combined
</VirtualHost>
EOF
        a2ensite mirzastore-status >/dev/null 2>&1
    fi

    if [[ "$SSL_MODE" == "2" ]]; then
        log_info "Requesting Let's Encrypt certificate via certbot..."
        apt-get install -y -qq certbot python3-certbot-apache >/dev/null 2>&1 || true
        certbot --apache -d "$BOT_DOMAIN" --non-interactive --agree-tos --register-unsafely-without-email --redirect || log_warn "Certbot failed; self-signed cert remains active."
    fi

    rm -rf "$APP_DIR/install"
    chown -R www-data:www-data "$APP_DIR"
    chmod 640 "$APP_DIR/config.php"
    apache2ctl configtest >/dev/null 2>&1 && systemctl enable --now apache2 >/dev/null 2>&1 && systemctl restart apache2
    log_ok "Apache running cleanly on port ${LISTEN_PORT}."

    log_info "Setting up cron dispatcher..."
    cat > "$CRON_FILE" <<EOF
* * * * * www-data /usr/bin/php ${APP_DIR}/cronbot/run.php >/dev/null 2>&1
EOF
    chmod 644 "$CRON_FILE"

    log_info "Registering Telegram Webhook with X-Telegram-Bot-Api-Secret-Token..."
    local wh_out
    wh_out=$(set_telegram_webhook)
    if [[ "$wh_out" == "OK" ]]; then
        log_ok "Telegram Webhook registered securely."
    else
        log_warn "Webhook registration warning: ${wh_out} (check Cloudflare DNS/Origin Rule for port ${LISTEN_PORT}, then run: mirzastore token)."
    fi

    install_cli_binary
    echo ""
    echo -e "${C_GRN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    echo -e "  ${C_WHT}✅ MirzaBot Store Installed Successfully!${C_RST}"
    echo -e "${C_GRN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    echo -e "  🌐 Web Panel:   ${C_CYN}https://${BOT_DOMAIN}/panel/${C_RST}"
    echo -e "  👤 Username:    ${C_WHT}${PANEL_USER}${C_RST}"
    echo -e "  🔑 Password:    ${C_YLW}${PANEL_PASS}${C_RST}"
    [[ -n "$STATUS_DOMAIN" ]] && echo -e "  📡 Status Page: ${C_CYN}https://${STATUS_DOMAIN}/${C_RST}"
    echo -e "  🤖 Bot:         ${C_WHT}@${BOT_USERNAME}${C_RST}"
    echo -e "  🛠  CLI Manager: Run ${C_GRN}mirzastore${C_RST} anytime to open this control panel!"
    echo -e "${C_GRN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
}

# ==============================================================================
#  2. UPDATE FROM GITHUB (ZERO-DOWNTIME + MIGRATIONS)
# ==============================================================================
cmd_update() {
    [[ -d "$APP_DIR/.git" ]] || { log_err "Bot not installed at $APP_DIR."; return 1; }
    log_info "Updating MirzaBot Store from GitHub..."
    cd "$APP_DIR" || return 1
    git config --global --add safe.directory "$APP_DIR"
    cp -a config.php /tmp/.mirzastore_cfg_keep.php
    git fetch origin main -q
    git reset --hard origin/main -q
    mv -f /tmp/.mirzastore_cfg_keep.php config.php
    rm -rf install
    COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction -q
    run_all_migrations
    chown -R www-data:www-data "$APP_DIR"
    chmod 640 "$APP_DIR/config.php"
    install_cli_binary
    systemctl reload apache2 >/dev/null 2>&1 || systemctl restart apache2
    log_ok "Updated to commit $(git log -1 --oneline)"
}

# ==============================================================================
#  3. HEALTH CHECK & DOCTOR
# ==============================================================================
cmd_doctor() {
    echo -e "${C_CYN}━━━ MirzaBot Store Health Check (Doctor) ━━━${C_RST}"
    systemctl is-active --quiet apache2 && log_ok "Apache2: active" || log_err "Apache2: inactive"
    systemctl is-active --quiet mariadb && log_ok "MariaDB: active" || log_err "MariaDB: inactive"
    log_info "PHP: $(php -r 'echo PHP_VERSION;' 2>/dev/null) | APCu: $(php -r 'echo extension_loaded("apcu") ? "ON" : "OFF";' 2>/dev/null) | OPcache: $(php -r 'echo ini_get("opcache.enable") ? "ON" : "OFF";' 2>/dev/null)"

    if [[ -d "$APP_DIR" ]]; then
        cd "$APP_DIR" || return 1
        local errs=0 total=0 f
        while IFS= read -r f; do
            total=$((total + 1))
            php -l "$f" >/dev/null 2>&1 || { log_err "Lint fail: $f"; errs=$((errs + 1)); }
        done < <(find . -maxdepth 4 -name "*.php" -not -path "./vendor/*")
        [[ "$errs" -eq 0 ]] && log_ok "PHP Lint: ${total}/${total} files clean" || log_err "PHP Lint: ${errs} errors"

        local dom tok
        dom=$(cfg_get domainhosts)
        tok=$(cfg_get APIKEY)
        if [[ -n "$dom" ]]; then
            local pcode fcode
            pcode=$(curl -sS -o /dev/null -w "%{http_code}" --max-time 8 "https://${dom}/panel/login.php" 2>/dev/null || echo "000")
            fcode=$(curl -sS -o /dev/null -w "%{http_code}" --max-time 8 "https://${dom}/config.php" 2>/dev/null || echo "000")
            [[ "$pcode" == "200" ]] && log_ok "Panel HTTPS (${dom}): HTTP 200" || log_warn "Panel HTTPS (${dom}): HTTP ${pcode}"
            [[ "$fcode" == "403" ]] && log_ok "Security (.htaccess /config.php): HTTP 403" || log_err "Security (/config.php): HTTP ${fcode} (expected 403)"
        fi
        if [[ -n "$tok" ]]; then
            local wh
            wh=$(curl -fsSL --max-time 8 "https://api.telegram.org/bot${tok}/getWebhookInfo" 2>/dev/null || echo "")
            if echo "$wh" | grep -q '"ok":true'; then
                local pend err_msg
                pend=$(echo "$wh" | sed -n 's/.*"pending_update_count":\([0-9]*\).*/\1/p')
                err_msg=$(echo "$wh" | sed -n 's/.*"last_error_message":"\([^"]*\)".*/\1/p')
                if [[ -z "$err_msg" ]]; then
                    log_ok "Telegram Webhook: OK (pending: ${pend:-0})"
                else
                    log_warn "Telegram Webhook error: ${err_msg} (pending: ${pend:-0})"
                fi
            fi
        fi
        log_info "Probing active VPN panels via status_watchdog..."
        su -s /bin/bash www-data -c "php ${APP_DIR}/cronbot/status_watchdog.php" 2>/dev/null || true
        echo ""
    fi
}

# ==============================================================================
#  4. RESTART SERVICES
# ==============================================================================
cmd_restart() {
    systemctl restart mariadb apache2
    log_ok "MariaDB and Apache2 restarted."
}

# ==============================================================================
#  5. RESET WEB ADMIN PASSWORD
# ==============================================================================
cmd_password() {
    [[ -f "$APP_DIR/config.php" ]] || { log_err "config.php not found."; return 1; }
    read -rp " Admin Username (default admin): " uname
    uname="${uname:-admin}"
    read -rp " New Password (Enter to auto-generate strong Argon2id password): " npass
    [[ -z "$npass" ]] && npass="Ms#$(openssl rand -hex 6)!9K"
    cd "$APP_DIR" || return 1
    php -r '
        require "config.php";
        $algo = defined("PASSWORD_ARGON2ID") ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        $hash = password_hash($argv[2], $algo);
        $st = $pdo->prepare("UPDATE admin SET password = ? WHERE username = ?");
        $st->execute([$hash, $argv[1]]);
        echo $st->rowCount() > 0 ? "UPDATED\n" : "NOT_FOUND\n";
    ' "$uname" "$npass"
    log_ok "New credentials -> User: ${uname} | Password: ${npass}"
}

# ==============================================================================
#  6. CHANGE BOT TOKEN & RE-SET WEBHOOK (SAFE SWITCHOVER)
# ==============================================================================
cmd_token() {
    [[ -f "$APP_DIR/config.php" ]] || { log_err "config.php not found."; return 1; }
    read -rp " New Telegram Bot Token (from @BotFather): " new_tok
    new_tok=$(echo "$new_tok" | tr -d '[:space:]')
    [[ "$new_tok" =~ ^[0-9]+:[A-Za-z0-9_-]{20,}$ ]] || { log_err "Invalid token format."; return 1; }

    local me_json new_user
    me_json=$(curl -fsSL --max-time 10 "https://api.telegram.org/bot${new_tok}/getMe" 2>/dev/null || echo "")
    if ! echo "$me_json" | grep -q '"ok":true'; then
        log_err "Token rejected by Telegram API."
        return 1
    fi
    new_user=$(echo "$me_json" | sed -n 's/.*"username":"\([^"]*\)".*/\1/p')

    cd "$APP_DIR" || return 1
    php -r '
        require "config.php";
        $cfg = file_get_contents("config.php");
        // Ensure $panel_enc_key is pinned BEFORE changing $APIKEY so encrypted panel passwords stay intact
        if (!str_contains($cfg, "\$panel_enc_key")) {
            $pinned = "mirza-panel-v1|" . (string)$passworddb . "|" . (string)$APIKEY;
            $cfg = rtrim($cfg) . "\n\$panel_enc_key = " . var_export($pinned, true) . ";\n";
        }
        $cfg = preg_replace("/\\\$APIKEY\s*=\s*[\x27\"][^\x27\"]*[\x27\"]/", "\$APIKEY = \x27" . addslashes($argv[1]) . "\x27", $cfg);
        $cfg = preg_replace("/\\\$usernamebot\s*=\s*[\x27\"][^\x27\"]*[\x27\"]/", "\$usernamebot = \x27" . addslashes($argv[2]) . "\x27", $cfg);
        file_put_contents("config.php", $cfg);
    ' "$new_tok" "$new_user"
    chown www-data:www-data "$APP_DIR/config.php"
    chmod 640 "$APP_DIR/config.php"

    local wh_out
    wh_out=$(set_telegram_webhook)
    if [[ "$wh_out" == "OK" ]]; then
        log_ok "Switched cleanly to @${new_user} and registered webhook with secret_token!"
    else
        log_err "Webhook error: ${wh_out}"
    fi
}

# ==============================================================================
#  7. INSTANT BACKUP
# ==============================================================================
cmd_backup() {
    [[ -f "$APP_DIR/config.php" ]] || { log_err "config.php not found."; return 1; }
    mkdir -p "$BACKUP_DIR"
    chmod 700 "$BACKUP_DIR"
    local ts dbname dbuser dbpass out_sql
    ts=$(date +%Y%m%d_%H%M%S)
    dbname=$(cfg_get dbname)
    dbuser=$(cfg_get usernamedb)
    dbpass=$(cfg_get passworddb)
    out_sql="${BACKUP_DIR}/mirzastore_${ts}.sql.gz"
    local cnf
    cnf=$(mktemp)
    chmod 600 "$cnf"
    printf '[client]\nuser=%s\npassword=%s\n' "$dbuser" "$dbpass" > "$cnf"
    mysqldump --defaults-extra-file="$cnf" --single-transaction --quick "$dbname" | gzip > "$out_sql"
    rm -f "$cnf"
    cp -a "$APP_DIR/config.php" "${BACKUP_DIR}/config_${ts}.php"
    chmod 600 "$out_sql" "${BACKUP_DIR}/config_${ts}.php"
    log_ok "Backup saved: ${out_sql} ($(du -h "$out_sql" | awk '{print $1}'))"
}

# ==============================================================================
#  8. RESTORE BACKUP (SQL / GZ / DD-BOT ZIP)
# ==============================================================================
cmd_restore() {
    [[ -f "$APP_DIR/config.php" ]] || { log_err "config.php not found."; return 1; }
    read -rp " Full path to backup file (.sql / .sql.gz / .zip): " bpath
    [[ -f "$bpath" ]] || { log_err "File not found: $bpath"; return 1; }
    local zpass=""
    if [[ "$bpath" == *.zip ]]; then
        read -rp " ZIP password (leave empty if none): " zpass
    fi
    cd "$APP_DIR" || return 1
    php -r '
        require "config.php";
        require_once "shop/backup_importer.php";
        $res = backupImportFile($pdo, $argv[1], basename($argv[1]), "merge", true, $argv[2]);
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    ' "$bpath" "$zpass"
}

# ==============================================================================
#  9. RUN CRON & VIEW STATUS
# ==============================================================================
cmd_cron() {
    log_info "Running cron dispatcher as www-data..."
    su -s /bin/bash www-data -c "php ${APP_DIR}/cronbot/run.php" && log_ok "Cron dispatcher finished."
    if [[ -f "$APP_DIR/storage/cron_status.json" ]]; then
        php -r '
            $d = json_decode(file_get_contents($argv[1]), true) ?: [];
            echo " Dispatcher last run: " . date("Y-m-d H:i:s", (int)($d["dispatcher"] ?? 0)) . "\n";
            foreach (($d["jobs"] ?? []) as $k => $v) {
                $err = !empty($v["error"]) ? " ERR: " . $v["error"] : " OK";
                $ms = isset($v["duration_ms"]) ? " ({$v["duration_ms"]}ms)" : "";
                printf("  - %-20s %s%s%s\n", $k, date("H:i:s", (int)($v["time"] ?? 0)), $ms, $err);
            }
        ' "$APP_DIR/storage/cron_status.json"
    fi
}

# ==============================================================================
# 10. VIEW LOGS
# ==============================================================================
cmd_logs() {
    echo -e " ${C_YLW}[1]${C_RST} Apache Error Log   ${C_YLW}[2]${C_RST} Bot PHP error_log   ${C_YLW}[3]${C_RST} Apache Access Log"
    read -rp " Choose log [1-3] (default 1): " lch
    case "${lch:-1}" in
        1) tail -n 40 /var/log/apache2/storebot-error.log /var/log/apache2/mirzastore-error.log 2>/dev/null ;;
        2) tail -n 40 "$APP_DIR/error_log" "$APP_DIR/cronbot/error_log" 2>/dev/null ;;
        3) tail -n 30 /var/log/apache2/storebot-access.log /var/log/apache2/mirzastore-access.log 2>/dev/null ;;
    esac
}

# ==============================================================================
# 11. SECURITY HARDENING
# ==============================================================================
cmd_harden() {
    log_info "Applying PHP performance/security tuning & refreshing Cloudflare allowlist..."
    tune_php_stack
    write_cf_allowlist
    if [[ -f "$APP_DIR/config.php" ]]; then
        chown www-data:www-data "$APP_DIR/config.php"
        chmod 640 "$APP_DIR/config.php"
        set_telegram_webhook >/dev/null 2>&1 && log_ok "Webhook secret_token verified."
    fi
    systemctl restart apache2
    log_ok "Hardening applied."
}

# ==============================================================================
# 12. UNINSTALL
# ==============================================================================
cmd_uninstall() {
    log_warn "This will remove ${APP_DIR}, Apache vhosts, cron job, and CLI tool."
    read -rp " Type 'DELETE' to confirm complete uninstall: " c
    [[ "$c" == "DELETE" ]] || { log_info "Cancelled."; return 0; }
    rm -f "$CRON_FILE" "$BIN_PATH" "$BIN_ALIAS"
    a2dissite mirzastore mirzastore-status storebot-hechet status-hechet >/dev/null 2>&1 || true
    rm -f /etc/apache2/sites-available/mirzastore*.conf
    rm -rf "$APP_DIR"
    systemctl reload apache2 >/dev/null 2>&1 || true
    log_ok "MirzaBot Store uninstalled (MariaDB database kept intact for safety)."
}

# ==============================================================================
#  INTERACTIVE HEADER & MENU (x-ui Style)
# ==============================================================================
show_status_header() {
    local ap_st db_st php_v dom commit ram_u ram_t
    systemctl is-active --quiet apache2 && ap_st="${C_GRN}● active${C_RST}" || ap_st="${C_RED}● stopped${C_RST}"
    systemctl is-active --quiet mariadb && db_st="${C_GRN}● active${C_RST}" || db_st="${C_RED}● stopped${C_RST}"
    php_v=$(php -r 'echo PHP_VERSION;' 2>/dev/null || echo "N/A")
    dom=$(cfg_get domainhosts)
    [[ -z "$dom" ]] && dom="Not installed"
    commit=$(git -C "$APP_DIR" rev-parse --short HEAD 2>/dev/null || echo "—")
    read -r ram_t ram_u < <(free -m | awk '/^Mem:/{print $2, $3}')

    echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    echo -e "  ${C_WHT}MIRZABOT STORE${C_RST}  ${C_DIM}·  Server Control Panel (mirzastore)${C_RST}"
    echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
    echo -e "  Apache: ${ap_st}    MariaDB: ${db_st}    PHP: ${C_WHT}${php_v}${C_RST}"
    echo -e "  Domain: ${C_CYN}${dom}${C_RST}    Commit: ${C_YLW}${commit}${C_RST}    RAM: ${ram_u}/${ram_t} MB"
    echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
}

cmd_menu() {
    install_cli_binary
    while true; do
        clear
        show_status_header
        echo -e "  ${C_YLW}[1]${C_RST}  🚀 Install / Re-configure Bot (Step-by-Step)"
        echo -e "  ${C_YLW}[2]${C_RST}  ⬆️  Update Bot from GitHub (Zero-Downtime + Migrations)"
        echo -e "  ${C_YLW}[3]${C_RST}  🏥 Health Check & Doctor (Lint, Panels, Webhook, Security)"
        echo -e "  ${C_YLW}[4]${C_RST}  🔄 Restart Services (Apache + MariaDB)"
        echo -e "  ${C_YLW}[5]${C_RST}  🔑 Reset Web Admin Password (Argon2id)"
        echo -e "  ${C_YLW}[6]${C_RST}  🤖 Change Bot Token & Re-set Webhook (Safe Switchover)"
        echo -e "  ${C_YLW}[7]${C_RST}  💾 Create Instant Full Backup (DB + config.php)"
        echo -e "  ${C_YLW}[8]${C_RST}  📥 Restore Backup (.sql / .sql.gz / DD-Bot .zip)"
        echo -e "  ${C_YLW}[9]${C_RST}  ⏱  Run Cron Dispatcher Now & View Status"
        echo -e "  ${C_YLW}[10]${C_RST} 📜 View Live Logs (Apache / PHP Error)"
        echo -e "  ${C_YLW}[11]${C_RST} 🛡  Apply Security Hardening & APCu Tuning"
        echo -e "  ${C_YLW}[12]${C_RST} 🗑  Uninstall Bot"
        echo -e "  ${C_DIM}[0]  Exit${C_RST}"
        echo -e "${C_CYN}━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━${C_RST}"
        read -rp " Select an option [0-12]: " choice
        echo ""
        case "$choice" in
            1)  cmd_install;   pause_enter ;;
            2)  cmd_update;    pause_enter ;;
            3)  cmd_doctor;    pause_enter ;;
            4)  cmd_restart;   pause_enter ;;
            5)  cmd_password;  pause_enter ;;
            6)  cmd_token;     pause_enter ;;
            7)  cmd_backup;    pause_enter ;;
            8)  cmd_restore;   pause_enter ;;
            9)  cmd_cron;      pause_enter ;;
            10) cmd_logs;      pause_enter ;;
            11) cmd_harden;    pause_enter ;;
            12) cmd_uninstall; pause_enter ;;
            0)  exit 0 ;;
            *)  log_err "Invalid option."; sleep 1 ;;
        esac
    done
}

# --- Entrypoint ---
require_root
case "${1:-}" in
    ""|menu)
        # If freshly downloaded via `bash <(curl ...)` and not yet installed, launch installer directly
        if [[ ! -f "$APP_DIR/config.php" && "${1:-}" == "" ]]; then
            install_cli_binary
            cmd_install
        else
            cmd_menu
        fi
        ;;
    install)   install_cli_binary; cmd_install ;;
    update)    cmd_update ;;
    status)    show_status_header ;;
    doctor)    cmd_doctor ;;
    restart)   cmd_restart ;;
    password)  cmd_password ;;
    token)     cmd_token ;;
    backup)    cmd_backup ;;
    restore)   cmd_restore ;;
    cron)      cmd_cron ;;
    logs)      cmd_logs ;;
    harden)    cmd_harden ;;
    uninstall) cmd_uninstall ;;
    *)
        echo "Usage: mirzastore [menu|install|update|status|doctor|restart|password|token|backup|restore|cron|logs|harden|uninstall]"
        exit 1
        ;;
esac
