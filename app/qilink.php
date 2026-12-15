<?php
declare(strict_types=1);

/*
 * QiLink — diretório e sinalização para apps peer-to-peer.
 *
 * O qiweb só sabe QUEM existe e QUEM pode falar com quem: contas (email), dispositivos/apps aprovados
 * e as chaves públicas de cada um. Ajuda dois dispositivos a encontrarem-se (sinalização WebRTC);
 * depois os dados vão diretamente entre eles, cifrados, sem passar por aqui.
 *
 * Autenticação:
 *  - Conta (PWA de gestão): código de 6 algarismos enviado por email → token "u_…".
 *  - Dispositivo: par de chaves ECDSA P-256 gerado no próprio dispositivo (a privada nunca sai de lá).
 *    O dispositivo pede emparelhamento, o utilizador aprova-o na PWA com um código, e o dispositivo
 *    recebe um token "d_…". Quando o token expira, renova-o assinando um desafio com a sua chave.
 */

const QILINK_PATH = '/qilink';
const QILINK_ONLINE = 30;          // segundos sem contacto até ficar offline
const QILINK_CODE_TTL = 900;       // código de login: 15 minutos
const QILINK_PAIR_TTL = 600;       // código de emparelhamento: 10 minutos
const QILINK_USER_TTL = 90 * 86400;
const QILINK_DEVICE_TTL = 30 * 86400;
const QILINK_SIGNAL_TTL = 120;     // mensagens de sinalização não entregues são apagadas
const QILINK_SIGNAL_MAX = 65536;   // bytes por mensagem
const QILINK_RELAY_TTL = 1800;     // mensagens do relay HTTP não entregues são apagadas ao fim de 30 min
const QILINK_RELAY_MAX = 262144;   // bytes por mensagem do relay (já cifrada)
const QILINK_RELAY_QUEUE = 400;    // mensagens pendentes por dispositivo
const QILINK_RELAY_BYTES = 12582912; // bytes pendentes por dispositivo (12 MB)
const QILINK_PAIR_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

function qilink_enabled(): bool
{
    return setting('qilink_enabled', '1') === '1';
}

/** Versão do esquema QiLink (PRAGMA user_version): sobe-a sempre que a migração abaixo mudar. */
const QILINK_SCHEMA = 4;

function qilink_migrate(PDO $pdo): void
{
    // Esta função corre em todos os pedidos do site (db() -> migrate()), incluindo cada poll de cada dispositivo:
    // quando o esquema já está em dia, não faz nada (antes eram ~25 comandos SQL por pedido).
    if ((int) $pdo->query('PRAGMA user_version')->fetchColumn() >= QILINK_SCHEMA) {
        return;
    }
    $pdo->exec(<<<SQL
    CREATE TABLE IF NOT EXISTS qilink_users (
        id INTEGER PRIMARY KEY,
        email TEXT NOT NULL UNIQUE,
        blocked INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        last_login TEXT
    );
    CREATE TABLE IF NOT EXISTS qilink_codes (
        id INTEGER PRIMARY KEY,
        email TEXT NOT NULL,
        code_hash TEXT NOT NULL,
        ip TEXT NOT NULL,
        attempts INTEGER NOT NULL DEFAULT 0,
        created_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS qilink_sessions (
        token_hash TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES qilink_users(id) ON DELETE CASCADE,
        created_at TEXT NOT NULL,
        expires_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS qilink_apps (
        id TEXT PRIMARY KEY,
        name TEXT NOT NULL,
        origins TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL
    );
    CREATE TABLE IF NOT EXISTS qilink_devices (
        id TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES qilink_users(id) ON DELETE CASCADE,
        app_id TEXT NOT NULL,
        name TEXT NOT NULL,
        public_key TEXT NOT NULL,
        created_at TEXT NOT NULL,
        last_seen INTEGER NOT NULL DEFAULT 0,
        revoked_at TEXT
    );
    CREATE TABLE IF NOT EXISTS qilink_pairings (
        id TEXT PRIMARY KEY,
        app_id TEXT NOT NULL,
        name TEXT NOT NULL,
        public_key TEXT NOT NULL,
        code TEXT NOT NULL UNIQUE,
        secret_hash TEXT NOT NULL,
        ip TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        expires_at INTEGER NOT NULL,
        device_id TEXT,
        token TEXT
    );
    CREATE TABLE IF NOT EXISTS qilink_tokens (
        token_hash TEXT PRIMARY KEY,
        device_id TEXT NOT NULL REFERENCES qilink_devices(id) ON DELETE CASCADE,
        expires_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS qilink_challenges (
        device_id TEXT NOT NULL,
        nonce TEXT NOT NULL,
        expires_at INTEGER NOT NULL
    );
    CREATE TABLE IF NOT EXISTS qilink_signals (
        id INTEGER PRIMARY KEY,
        to_device TEXT NOT NULL,
        from_device TEXT NOT NULL,
        payload TEXT NOT NULL,
        created_at INTEGER NOT NULL
    );
    CREATE INDEX IF NOT EXISTS qilink_signals_to ON qilink_signals(to_device, id);
    CREATE TABLE IF NOT EXISTS qilink_relay (
        id INTEGER PRIMARY KEY,
        to_device TEXT NOT NULL,
        from_device TEXT NOT NULL,
        payload TEXT NOT NULL,
        size INTEGER NOT NULL,
        created_at INTEGER NOT NULL
    );
    CREATE INDEX IF NOT EXISTS qilink_relay_to ON qilink_relay(to_device, id);
    CREATE INDEX IF NOT EXISTS qilink_relay_at ON qilink_relay(created_at);
    CREATE INDEX IF NOT EXISTS qilink_signals_at ON qilink_signals(created_at);
    CREATE INDEX IF NOT EXISTS qilink_devices_user ON qilink_devices(user_id, app_id);
    SQL);
    // Colunas acrescentadas depois: preferências de relay (TURN) de cada utilizador.
    $cols = array_column($pdo->query('PRAGMA table_info(qilink_users)')->fetchAll(), 'name');
    foreach (['relay' => "TEXT NOT NULL DEFAULT 'auto'", 'turn_urls' => "TEXT NOT NULL DEFAULT ''", 'turn_user' => "TEXT NOT NULL DEFAULT ''", 'turn_pass' => "TEXT NOT NULL DEFAULT ''"] as $col => $def) {
        if (!in_array($col, $cols, true)) {
            $pdo->exec("ALTER TABLE qilink_users ADD COLUMN $col $def");
        }
    }
    // Origem (site) de onde cada emparelhamento/dispositivo veio: cada app só liga dispositivos da mesma origem.
    foreach (['qilink_pairings', 'qilink_devices'] as $tbl) {
        $c = array_column($pdo->query("PRAGMA table_info($tbl)")->fetchAll(), 'name');
        if (!in_array('origin', $c, true)) {
            $pdo->exec("ALTER TABLE $tbl ADD COLUMN origin TEXT NOT NULL DEFAULT ''");
            if ($tbl === 'qilink_devices') {
                // Dispositivos anteriores: assume a primeira origem registada da app, ou este site.
                foreach ($pdo->query('SELECT id, origins FROM qilink_apps')->fetchAll() as $a) {
                    $first = preg_split('/[\s,]+/', (string) $a['origins'])[0] ?? '';
                    $pdo->prepare('UPDATE qilink_devices SET origin = ? WHERE app_id = ?')
                        ->execute([$first !== '' ? strtolower(rtrim($first, '/')) : strtolower(rtrim(base_url(), '/')), $a['id']]);
                }
            }
        }
    }
    // A app de demonstração existe sempre (mesma origem que o site).
    // (só escreve se faltar: cada pedido passa por aqui e escritas desnecessárias bloqueiam o SQLite)
    if (!$pdo->query("SELECT 1 FROM qilink_apps WHERE id = 'qilink-demo'")->fetchColumn()) {
        $pdo->prepare('INSERT OR IGNORE INTO qilink_apps (id, name, origins, created_at) VALUES (?, ?, ?, ?)')
            ->execute(['qilink-demo', 'QiLink demo', '', now()]);
    }
    $pdo->exec('PRAGMA user_version = ' . QILINK_SCHEMA);
}

/* ---------- Utilitários ---------- */

function qilink_json(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function qilink_error(string $msg, int $code = 400): never
{
    qilink_json(['error' => $msg], $code);
}

function qilink_input(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 200000) ?: '';
    $data = json_decode($raw, true);
    return is_array($data) ? $data : $_POST;
}

function qilink_str(array $in, string $key, int $max = 200): string
{
    $v = $in[$key] ?? '';
    return is_string($v) ? trim(mb_substr($v, 0, $max)) : '';
}

function qilink_token(string $prefix): string
{
    return $prefix . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function qilink_hash(string $token): string
{
    return hash('sha256', $token);
}

function qilink_b64url_decode(string $s): string|false
{
    return base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
}

/** Chave pública JWK (EC P-256) → PEM, ou null se não for válida. */
function qilink_jwk_pem(array $jwk): ?string
{
    if (($jwk['kty'] ?? '') !== 'EC' || ($jwk['crv'] ?? '') !== 'P-256' || !is_string($jwk['x'] ?? null) || !is_string($jwk['y'] ?? null)) {
        return null;
    }
    $x = qilink_b64url_decode($jwk['x']);
    $y = qilink_b64url_decode($jwk['y']);
    if ($x === false || $y === false || strlen($x) !== 32 || strlen($y) !== 32) {
        return null;
    }
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $x . $y;
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    return openssl_pkey_get_public($pem) ? $pem : null;
}

/** Verifica uma assinatura ECDSA P-256/SHA-256 no formato do WebCrypto (r‖s, 64 bytes). */
function qilink_verify(string $data, string $sigB64, string $jwkJson): bool
{
    $pem = qilink_jwk_pem(json_decode($jwkJson, true) ?: []);
    $raw = qilink_b64url_decode($sigB64);
    if (!$pem || $raw === false || strlen($raw) !== 64) {
        return false;
    }
    $int = function (string $b): string {
        $b = ltrim($b, "\x00");
        if ($b === '' || ord($b[0]) & 0x80) {
            $b = "\x00" . $b;
        }
        return "\x02" . chr(strlen($b)) . $b;
    };
    $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
    return openssl_verify($data, "\x30" . chr(strlen($seq)) . $seq, $pem, OPENSSL_ALGO_SHA256) === 1;
}

function qilink_bearer(): string
{
    $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/^Bearer\s+(\S+)$/i', $h, $m) ? $m[1] : '';
}

/** Conta autenticada pelo token "u_…" (PWA de gestão). */
function qilink_user(): array
{
    $t = qilink_bearer();
    if (!str_starts_with($t, 'u_')) {
        qilink_error('Sign in first.', 401);
    }
    $st = db()->prepare('SELECT u.* FROM qilink_sessions s JOIN qilink_users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires_at > ?');
    $st->execute([qilink_hash($t), time()]);
    $u = $st->fetch();
    if (!$u) {
        qilink_error('Session expired. Sign in again.', 401);
    }
    if ($u['blocked']) {
        qilink_error('This account is blocked.', 403);
    }
    return $u;
}

/** Dispositivo autenticado pelo token "d_…". Atualiza a presença. */
function qilink_device(): array
{
    $t = qilink_bearer();
    if (!str_starts_with($t, 'd_')) {
        qilink_error('Device not authorised.', 401);
    }
    $st = db()->prepare('SELECT d.*, u.blocked, u.relay, u.turn_urls, u.turn_user, u.turn_pass FROM qilink_tokens t JOIN qilink_devices d ON d.id = t.device_id
        JOIN qilink_users u ON u.id = d.user_id WHERE t.token_hash = ? AND t.expires_at > ?');
    $st->execute([qilink_hash($t), time()]);
    $d = $st->fetch();
    if (!$d) {
        qilink_error('Token expired.', 401);
    }
    if ($d['revoked_at'] || $d['blocked']) {
        qilink_error('This device was revoked.', 403);
    }
    // Presença: só escreve de 10 em 10 s (menos escritas concorrentes no SQLite) e nunca falha o pedido por isso.
    if (time() - (int) $d['last_seen'] >= 10) {
        try {
            qilink_write(fn() => db()->prepare('UPDATE qilink_devices SET last_seen = ? WHERE id = ?')->execute([time(), $d['id']]));
        } catch (PDOException $e) {
            error_log('QiLink presence: ' . $e->getMessage());
        }
    }
    return $d;
}

/** Escrita com novas tentativas quando o SQLite está ocupado por outro pedido (vários dispositivos a sondar ao mesmo tempo). */
function qilink_write(callable $fn): mixed
{
    for ($i = 0; ; $i++) {
        try {
            return $fn();
        } catch (PDOException $e) {
            if ($i >= 8 || !str_contains($e->getMessage(), 'locked') && !str_contains($e->getMessage(), 'busy')) {
                throw $e;
            }
            usleep(random_int(20000, 120000));
        }
    }
}

function qilink_issue_device_token(string $deviceId): string
{
    $token = qilink_token('d_');
    db()->prepare('INSERT INTO qilink_tokens (token_hash, device_id, expires_at) VALUES (?, ?, ?)')
        ->execute([qilink_hash($token), $deviceId, time() + QILINK_DEVICE_TTL]);
    return $token;
}

function qilink_app(string $id): ?array
{
    $st = db()->prepare('SELECT * FROM qilink_apps WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * CORS aberto: a API não usa cookies (só tokens e chaves por dispositivo) e cada emparelhamento é aprovado
 * pelo utilizador, por isso a origem não é uma barreira de segurança. Serve para identificar a app (ver qilink_origin).
 */
function qilink_cors(): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin === '') {
        return;
    }
    header('Access-Control-Allow-Origin: ' . ($origin === 'null' ? '*' : $origin));
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 600');
}

/** Origem do pedido (https://site.exemplo), ou '' se não houver/for inválida. */
function qilink_origin(): string
{
    $o = strtolower(rtrim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''), '/'));
    return preg_match('#^https?://[a-z0-9.-]+(:\d+)?$#', $o) ? $o : '';
}

function qilink_peer_view(array $d, ?array $apps = null): array
{
    return [
        'id' => $d['id'], 'name' => $d['name'], 'app' => $d['app_id'], 'origin' => $d['origin'] ?? '',
        'app_name' => $apps[$d['app_id']] ?? $d['app_id'],
        'online' => time() - (int) $d['last_seen'] <= QILINK_ONLINE,
        'last_seen' => (int) $d['last_seen'] ?: null,
        'public_key' => json_decode($d['public_key'], true),
    ];
}

/** Dispositivos com quem um dispositivo pode falar: os do mesmo utilizador, na mesma app e na mesma origem. */
function qilink_peers(array $dev): array
{
    $st = db()->prepare('SELECT * FROM qilink_devices WHERE user_id = ? AND app_id = ? AND origin = ? AND id <> ? AND revoked_at IS NULL ORDER BY name');
    $st->execute([$dev['user_id'], $dev['app_id'], $dev['origin'], $dev['id']]);
    return $st->fetchAll();
}

function qilink_ice_servers(): array
{
    $out = [];
    foreach (preg_split('/\s+/', setting('qilink_stun', 'stun:stun.l.google.com:19302')) ?: [] as $u) {
        if (preg_match('#^stuns?:[^\s]+$#', $u)) {
            $out[] = ['urls' => $u];
        }
    }
    return $out;
}

/** Endereço TURN/STUN válido (ex.: turn:relay.exemplo.pt:3478?transport=udp). */
function qilink_valid_ice_url(string $u, bool $turn): bool
{
    $scheme = $turn ? 'turns?' : 'stuns?';
    return (bool) preg_match('#^' . $scheme . ':[A-Za-z0-9.\-]+(:\d{1,5})?(\?transport=(udp|tcp))?$#', $u)
        || (bool) preg_match('#^' . $scheme . ':\[[0-9a-fA-F:]+\](:\d{1,5})?(\?transport=(udp|tcp))?$#', $u);
}

function qilink_url_list(string $text, bool $turn): array
{
    $out = [];
    foreach (preg_split('/[\s,]+/', $text) ?: [] as $u) {
        if ($u !== '' && qilink_valid_ice_url($u, $turn)) {
            $out[] = $u;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Servidores para um dispositivo: STUN sempre; TURN (relay) só se o utilizador o permitir.
 * O relay só é usado quando não há caminho direto, e os dados continuam cifrados de ponta a ponta (DTLS):
 * o servidor TURN só reencaminha pacotes que não consegue ler.
 * Prioridade: o TURN próprio do utilizador (definido na PWA) e, se não houver, o TURN do site (backoffice).
 */
function qilink_ice_for(array $dev): array
{
    $servers = qilink_ice_servers();
    $relay = ($dev['relay'] ?? 'auto') === 'never' ? 'never' : 'auto';
    $source = 'none';
    if ($relay !== 'never') {
        $own = qilink_url_list((string) ($dev['turn_urls'] ?? ''), true);
        if ($own) {
            $servers[] = ['urls' => $own, 'username' => (string) $dev['turn_user'], 'credential' => (string) $dev['turn_pass']];
            $source = 'own';
        } elseif ($site = qilink_url_list(setting('qilink_turn_urls'), true)) {
            if (setting('qilink_turn_mode', 'secret') === 'secret' && setting('qilink_turn_secret') !== '') {
                // coturn com "use-auth-secret": credenciais temporárias (REST API), válidas por algumas horas.
                $user = (time() + (int) setting('qilink_turn_ttl', '21600')) . ':' . $dev['id'];
                $servers[] = ['urls' => $site, 'username' => $user,
                    'credential' => base64_encode(hash_hmac('sha1', $user, setting('qilink_turn_secret'), true))];
                $source = 'site';
            } elseif (setting('qilink_turn_user') !== '') {
                $servers[] = ['urls' => $site, 'username' => setting('qilink_turn_user'), 'credential' => setting('qilink_turn_pass')];
                $source = 'site';
            }
        }
    }
    return ['ice_servers' => $servers, 'relay' => $relay, 'relay_source' => $source,
        'ttl' => min(3600, (int) setting('qilink_turn_ttl', '21600'))];
}

function qilink_send_code(string $email, string $code): bool
{
    $body = "Your QiLink sign-in code is:\n\n    $code\n\nIt expires in 15 minutes. If you did not ask for it, ignore this email.\n\n"
        . abs_url(QILINK_PATH) . "\n";
    return site_mail($email, "QiLink code: $code", $body);
}

function qilink_cleanup(): void
{
    if (random_int(1, 50) !== 1) {
        return;
    }
    $t = time();
    $db = db();
    $db->prepare('DELETE FROM qilink_signals WHERE created_at < ?')->execute([$t - QILINK_SIGNAL_TTL]);
    $db->prepare('DELETE FROM qilink_relay WHERE created_at < ?')->execute([$t - QILINK_RELAY_TTL]);
    try {
        $db->exec('PRAGMA wal_checkpoint(PASSIVE)'); // com muitos pedidos o ficheiro -wal pode crescer e atrasar o site todo
    } catch (PDOException $e) {
    }
    $db->prepare('DELETE FROM qilink_codes WHERE expires_at < ?')->execute([$t - 3600]);
    $db->prepare('DELETE FROM qilink_pairings WHERE expires_at < ?')->execute([$t - 3600]);
    $db->prepare('DELETE FROM qilink_challenges WHERE expires_at < ?')->execute([$t]);
    $db->prepare('DELETE FROM qilink_tokens WHERE expires_at < ?')->execute([$t]);
    $db->prepare('DELETE FROM qilink_sessions WHERE expires_at < ?')->execute([$t]);
}

/* ---------- Rotas ---------- */

function qilink_route(string $path): bool
{
    if ($path !== QILINK_PATH && !str_starts_with($path, QILINK_PATH . '/')) {
        return false;
    }
    if (!qilink_enabled()) {
        not_found();
        return true;
    }
    $sub = substr($path, strlen(QILINK_PATH)) ?: '/';
    $static = [
        '/' => ['manager.html', 'text/html; charset=utf-8'],
        '/demo' => ['demo.html', 'text/html; charset=utf-8'],
        '/sdk.js' => ['sdk.js', 'text/javascript; charset=utf-8'],
        '/manager.js' => ['manager.js', 'text/javascript; charset=utf-8'],
        '/sw.js' => ['sw.js', 'text/javascript; charset=utf-8'],
        '/qilink.css' => ['qilink.css', 'text/css; charset=utf-8'],
        '/manifest.webmanifest' => ['manifest.webmanifest', 'application/manifest+json'],
        '/icon.svg' => ['icon.svg', 'image/svg+xml'],
    ];
    if (isset($static[$sub])) {
        [$file, $type] = $static[$sub];
        $full = ROOT . '/assets/qilink/' . $file;
        header('Content-Type: ' . $type);
        header('X-Robots-Tag: ' . ($sub === '/' ? 'noindex' : 'noindex, nofollow'));
        if ($sub === '/sw.js') {
            header('Service-Worker-Allowed: ' . QILINK_PATH); // a PWA vive em /qilink (sem barra final)
        }
        if ($sub === '/sdk.js') {
            header('Access-Control-Allow-Origin: *'); // o SDK pode ser carregado por qualquer app
        }
        header('Cache-Control: ' . (str_ends_with($file, '.html') || $file === 'sw.js' ? 'no-cache' : 'public, max-age=300'));
        if (str_ends_with($file, '.html')) {
            // As páginas usam a versão dos ficheiros para não ficarem presas em cache.
            echo str_replace('{{v}}', (string) max(array_map(fn($f) => filemtime(ROOT . '/assets/qilink/' . $f), ['sdk.js', 'manager.js', 'qilink.css', 'sw.js'])), file_get_contents($full));
        } else {
            readfile($full);
        }
        return true;
    }
    if (str_starts_with($sub, '/api/')) {
        qilink_cors();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            http_response_code(204);
            return true;
        }
        header('X-Robots-Tag: noindex, nofollow');
        try {
            qilink_cleanup();
        } catch (PDOException $e) {
            // limpeza fica para o próximo pedido
        }
        qilink_api(substr($sub, 4), $_SERVER['REQUEST_METHOD'] ?? 'GET');
        return true;
    }
    not_found();
    return true;
}

function qilink_api(string $r, string $method): void
{
    $db = db();
    $post = $method === 'POST';
    $in = $post ? qilink_input() : $_GET;
    $t = time();

    /* --- Conta: login por código enviado por email --- */
    if ($r === '/login' && $post) {
        $email = mb_strtolower(qilink_str($in, 'email', 190));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            qilink_error('Enter a valid email address.');
        }
        $st = $db->prepare('SELECT COUNT(*) FROM qilink_codes WHERE (email = ? OR ip = ?) AND created_at > ?');
        $st->execute([$email, client_ip(), $t - 3600]);
        if ((int) $st->fetchColumn() >= 6) {
            qilink_error('Too many codes requested. Try again in an hour.', 429);
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $db->prepare('INSERT INTO qilink_codes (email, code_hash, ip, created_at, expires_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$email, password_hash($code, PASSWORD_DEFAULT), client_ip(), $t, $t + QILINK_CODE_TTL]);
        $sent = qilink_send_code($email, $code);
        $out = ['ok' => true, 'sent' => $sent];
        if (PHP_SAPI === 'cli-server') {
            $out['dev_code'] = $code; // só no servidor de desenvolvimento (sem email)
        }
        qilink_json($out);
    }
    if ($r === '/verify' && $post) {
        $email = mb_strtolower(qilink_str($in, 'email', 190));
        $code = preg_replace('/\D/', '', qilink_str($in, 'code', 20));
        $st = $db->prepare('SELECT * FROM qilink_codes WHERE email = ? AND expires_at > ? ORDER BY id DESC LIMIT 1');
        $st->execute([$email, $t]);
        $row = $st->fetch();
        if (!$row || $row['attempts'] >= 5) {
            qilink_error('Code expired. Ask for a new one.');
        }
        if (!password_verify($code, $row['code_hash'])) {
            $db->prepare('UPDATE qilink_codes SET attempts = attempts + 1 WHERE id = ?')->execute([$row['id']]);
            qilink_error('Wrong code.');
        }
        $db->prepare('DELETE FROM qilink_codes WHERE email = ?')->execute([$email]);
        $db->prepare('INSERT OR IGNORE INTO qilink_users (email, created_at) VALUES (?, ?)')->execute([$email, now()]);
        $db->prepare('UPDATE qilink_users SET last_login = ? WHERE email = ?')->execute([now(), $email]);
        $st = $db->prepare('SELECT * FROM qilink_users WHERE email = ?');
        $st->execute([$email]);
        $u = $st->fetch();
        if ($u['blocked']) {
            qilink_error('This account is blocked.', 403);
        }
        $token = qilink_token('u_');
        $db->prepare('INSERT INTO qilink_sessions (token_hash, user_id, created_at, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([qilink_hash($token), $u['id'], now(), $t + QILINK_USER_TTL]);
        qilink_json(['token' => $token, 'email' => $email]);
    }
    if ($r === '/logout' && $post) {
        $db->prepare('DELETE FROM qilink_sessions WHERE token_hash = ?')->execute([qilink_hash(qilink_bearer())]);
        qilink_json(['ok' => true]);
    }
    if ($r === '/me') {
        $u = qilink_user();
        $apps = array_column($db->query('SELECT id, name FROM qilink_apps')->fetchAll(), 'name', 'id');
        $st = $db->prepare('SELECT * FROM qilink_devices WHERE user_id = ? AND revoked_at IS NULL ORDER BY app_id, name');
        $st->execute([$u['id']]);
        $devices = array_map(function ($d) use ($apps) {
            $v = qilink_peer_view($d, $apps);
            unset($v['public_key']);
            $v['created_at'] = $d['created_at'];
            $v['fingerprint'] = substr(hash('sha256', $d['public_key']), 0, 16);
            return $v;
        }, $st->fetchAll());
        qilink_json(['email' => $u['email'], 'devices' => $devices, 'relay' => [
            'policy' => $u['relay'] === 'never' ? 'never' : 'auto',
            'site' => (bool) qilink_url_list(setting('qilink_turn_urls'), true),
            'own_urls' => $u['turn_urls'], 'own_user' => $u['turn_user'], 'own_has_pass' => $u['turn_pass'] !== '',
        ]]);
    }
    if ($r === '/settings' && $post) {
        $u = qilink_user();
        $urls = trim(qilink_str($in, 'turn_urls', 1000));
        $list = qilink_url_list($urls, true);
        if ($urls !== '' && !$list) {
            qilink_error('Relay address not valid. Use something like turn:relay.example.com:3478');
        }
        $pass = isset($in['turn_pass']) && is_string($in['turn_pass']) && $in['turn_pass'] !== '' ? mb_substr($in['turn_pass'], 0, 200) : $u['turn_pass'];
        db()->prepare('UPDATE qilink_users SET relay = ?, turn_urls = ?, turn_user = ?, turn_pass = ? WHERE id = ?')->execute([
            ($in['relay'] ?? '') === 'never' ? 'never' : 'auto', implode("\n", $list),
            $list ? qilink_str($in, 'turn_user', 200) : '', $list ? $pass : '', $u['id']]);
        qilink_json(['ok' => true]);
    }
    /* Pedido de emparelhamento: mostrar antes de aprovar. */
    if ($r === '/pairing') {
        qilink_user();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', qilink_str($in, 'code', 20)));
        $st = $db->prepare('SELECT p.*, a.name AS app_name FROM qilink_pairings p JOIN qilink_apps a ON a.id = p.app_id
            WHERE p.code = ? AND p.expires_at > ? AND p.device_id IS NULL');
        $st->execute([$code, $t]);
        $p = $st->fetch();
        if (!$p) {
            qilink_error('Code not found or expired.', 404);
        }
        qilink_json(['code' => $p['code'], 'app' => $p['app_id'], 'app_name' => $p['app_name'], 'origin' => $p['origin'], 'name' => $p['name'],
            'fingerprint' => substr(hash('sha256', $p['public_key']), 0, 16), 'expires_in' => $p['expires_at'] - $t]);
    }
    if ($r === '/approve' && $post) {
        $u = qilink_user();
        $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', qilink_str($in, 'code', 20)));
        $st = $db->prepare('SELECT * FROM qilink_pairings WHERE code = ? AND expires_at > ? AND device_id IS NULL');
        $st->execute([$code, $t]);
        $p = $st->fetch();
        if (!$p) {
            qilink_error('Code not found or expired.', 404);
        }
        $max = (int) setting('qilink_max_devices', '20');
        $st = $db->prepare('SELECT COUNT(*) FROM qilink_devices WHERE user_id = ? AND revoked_at IS NULL');
        $st->execute([$u['id']]);
        if ($max > 0 && (int) $st->fetchColumn() >= $max) {
            qilink_error("You already have $max devices. Revoke one first.", 403);
        }
        $id = bin2hex(random_bytes(8));
        $name = qilink_str($in, 'name', 60) ?: $p['name'];
        $db->prepare('INSERT INTO qilink_devices (id, user_id, app_id, name, public_key, created_at, last_seen, origin) VALUES (?, ?, ?, ?, ?, ?, 0, ?)')
            ->execute([$id, $u['id'], $p['app_id'], $name, $p['public_key'], now(), $p['origin']]);
        $db->prepare('UPDATE qilink_pairings SET device_id = ?, token = ? WHERE id = ?')
            ->execute([$id, qilink_issue_device_token($id), $p['id']]);
        qilink_json(['ok' => true, 'device' => $id]);
    }
    if (preg_match('#^/devices/([a-f0-9]{16})/(rename|revoke)$#', $r, $m) && $post) {
        $u = qilink_user();
        if ($m[2] === 'rename') {
            $name = qilink_str($in, 'name', 60);
            if ($name === '') {
                qilink_error('Enter a name.');
            }
            $db->prepare('UPDATE qilink_devices SET name = ? WHERE id = ? AND user_id = ?')->execute([$name, $m[1], $u['id']]);
        } else {
            $db->prepare('UPDATE qilink_devices SET revoked_at = ? WHERE id = ? AND user_id = ?')->execute([now(), $m[1], $u['id']]);
            $db->prepare('DELETE FROM qilink_tokens WHERE device_id = ?')->execute([$m[1]]);
        }
        qilink_json(['ok' => true]);
    }

    /* --- Dispositivo: emparelhamento --- */
    if ($r === '/config') {
        qilink_json(['ice_servers' => qilink_ice_servers(), 'online_seconds' => QILINK_ONLINE, 'manager' => abs_url(QILINK_PATH),
            'http_relay' => setting('qilink_http_relay', '1') !== '0', 'http_relay_max' => QILINK_RELAY_MAX]);
    }
    if ($r === '/pair' && $post) {
        $appId = strtolower(qilink_str($in, 'app_id', 60));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,59}$/', $appId)) {
            qilink_error('Invalid app id (use 2-60 letters, digits, dots, dashes or underscores).');
        }
        $origin = qilink_origin();
        $app = qilink_app($appId);
        if (!$app) {
            // Apps não precisam de registo: nascem no primeiro emparelhamento (o utilizador aprova-o, mostrando a origem).
            if ((int) $db->query('SELECT COUNT(*) FROM qilink_apps')->fetchColumn() >= 2000) {
                qilink_error('Too many apps registered.', 429);
            }
            $db->prepare('INSERT OR IGNORE INTO qilink_apps (id, name, origins, created_at) VALUES (?, ?, ?, ?)')
                ->execute([$appId, $appId, '', now()]);
            $app = qilink_app($appId);
        } elseif ($app['origins'] !== '' && !in_array($origin, preg_split('/[\s,]+/', strtolower($app['origins'])) ?: [], true)
            && $origin !== strtolower(rtrim(base_url(), '/'))) {
            // App registada pelo administrador com origens restritas.
            qilink_error('This app is restricted to other sites.', 403);
        }
        $jwk = $in['public_key'] ?? null;
        if (!is_array($jwk) || !qilink_jwk_pem($jwk)) {
            qilink_error('Invalid public key (expected an EC P-256 JWK).');
        }
        $st = $db->prepare('SELECT COUNT(*) FROM qilink_pairings WHERE ip = ? AND created_at > ?');
        $st->execute([client_ip(), $t - 3600]);
        if ((int) $st->fetchColumn() >= 30) {
            qilink_error('Too many pairing requests. Try again later.', 429);
        }
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= QILINK_PAIR_ALPHABET[random_int(0, strlen(QILINK_PAIR_ALPHABET) - 1)];
        }
        $id = bin2hex(random_bytes(12));
        $secret = qilink_token('p_');
        $pub = json_encode(['kty' => 'EC', 'crv' => 'P-256', 'x' => $jwk['x'], 'y' => $jwk['y']]);
        $db->prepare('INSERT INTO qilink_pairings (id, app_id, name, public_key, code, secret_hash, ip, created_at, expires_at, origin) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$id, $app['id'], qilink_str($in, 'name', 60) ?: 'New device', $pub, $code, qilink_hash($secret), client_ip(), $t, $t + QILINK_PAIR_TTL, $origin]);
        qilink_json(['pairing' => $id, 'secret' => $secret, 'code' => substr($code, 0, 4) . '-' . substr($code, 4),
            'approve_url' => abs_url(QILINK_PATH) . '#approve=' . $code, 'expires_in' => QILINK_PAIR_TTL]);
    }
    if ($r === '/pair/poll' && $post) {
        $st = $db->prepare('SELECT * FROM qilink_pairings WHERE id = ?');
        $st->execute([qilink_str($in, 'pairing', 40)]);
        $p = $st->fetch();
        if (!$p || !hash_equals($p['secret_hash'], qilink_hash(qilink_str($in, 'secret', 80)))) {
            qilink_error('Unknown pairing.', 404);
        }
        if ($p['device_id'] && $p['token']) {
            // O token só é entregue uma vez.
            $db->prepare('UPDATE qilink_pairings SET token = NULL, expires_at = ? WHERE id = ?')->execute([$t, $p['id']]);
            qilink_json(['status' => 'approved', 'device' => $p['device_id'], 'token' => $p['token']]);
        }
        qilink_json(['status' => $p['expires_at'] > $t ? 'pending' : 'expired']);
    }
    /* Renovar o token: o dispositivo prova que tem a chave privada. */
    if ($r === '/auth/challenge' && $post) {
        $id = qilink_str($in, 'device', 40);
        $nonce = bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO qilink_challenges (device_id, nonce, expires_at) VALUES (?, ?, ?)')->execute([$id, $nonce, $t + 120]);
        qilink_json(['nonce' => $nonce]);
    }
    if ($r === '/auth/token' && $post) {
        $id = qilink_str($in, 'device', 40);
        $nonce = qilink_str($in, 'nonce', 100);
        $st = $db->prepare('DELETE FROM qilink_challenges WHERE device_id = ? AND nonce = ? AND expires_at > ?');
        $st->execute([$id, $nonce, $t]);
        if ($st->rowCount() !== 1) {
            qilink_error('Challenge expired.', 401);
        }
        $st = $db->prepare('SELECT d.*, u.blocked FROM qilink_devices d JOIN qilink_users u ON u.id = d.user_id WHERE d.id = ?');
        $st->execute([$id]);
        $d = $st->fetch();
        if (!$d || $d['revoked_at'] || $d['blocked']) {
            qilink_error('This device was revoked.', 403);
        }
        if (!qilink_verify('qilink-auth:' . $nonce, qilink_str($in, 'signature', 200), $d['public_key'])) {
            qilink_error('Invalid signature.', 401);
        }
        qilink_json(['token' => qilink_issue_device_token($id)]);
    }

    /* --- Dispositivo: presença e sinalização --- */
    /* O próprio dispositivo pode mudar o seu nome (ex.: "Telemóvel do campo"). */
    if ($r === '/device/rename' && $post) {
        $d = qilink_device();
        $name = qilink_str($in, 'name', 60);
        if ($name === '') {
            qilink_error('Enter a name.');
        }
        qilink_write(fn() => $db->prepare('UPDATE qilink_devices SET name = ? WHERE id = ?')->execute([$name, $d['id']]));
        qilink_json(['ok' => true, 'name' => $name]);
    }
    if ($r === '/ice') {
        qilink_json(qilink_ice_for(qilink_device()));
    }
    if ($r === '/peers') {
        $d = qilink_device();
        $apps = array_column($db->query('SELECT id, name FROM qilink_apps')->fetchAll(), 'name', 'id');
        qilink_json(['me' => qilink_peer_view($d, $apps), 'peers' => array_map(fn($p) => qilink_peer_view($p, $apps), qilink_peers($d))]);
    }
    if ($r === '/signal' && $post) {
        $d = qilink_device();
        $to = qilink_str($in, 'to', 40);
        if (!in_array($to, array_column(qilink_peers($d), 'id'), true)) {
            qilink_error('You cannot reach that device.', 403);
        }
        $payload = json_encode($in['data'] ?? null);
        if (strlen((string) $payload) > QILINK_SIGNAL_MAX) {
            qilink_error('Message too large.', 413);
        }
        $st = $db->prepare('SELECT COUNT(*) FROM qilink_signals WHERE to_device = ?');
        $st->execute([$to]);
        if ((int) $st->fetchColumn() >= 300) {
            qilink_error('That device has too many pending messages.', 429);
        }
        qilink_write(fn() => $db->prepare('INSERT INTO qilink_signals (to_device, from_device, payload, created_at) VALUES (?, ?, ?, ?)')
            ->execute([$to, $d['id'], $payload, $t]));
        qilink_json(['ok' => true]);
    }
    /* Relay HTTP (último recurso, quando não há ligação direta): o servidor só guarda mensagens já cifradas
       de ponta a ponta pelos dispositivos, até o outro as ler (ou 30 min). */
    if ($r === '/relay/send' && $post) {
        if (setting('qilink_http_relay', '1') === '0') {
            qilink_error('The HTTP relay is turned off.', 403);
        }
        $d = qilink_device();
        $to = qilink_str($in, 'to', 40);
        if (!in_array($to, array_column(qilink_peers($d), 'id'), true)) {
            qilink_error('You cannot reach that device.', 403);
        }
        $payload = json_encode($in['data'] ?? null);
        $size = strlen((string) $payload);
        if ($size > QILINK_RELAY_MAX) {
            qilink_error('Message too large.', 413);
        }
        $st = $db->prepare('SELECT COUNT(*), COALESCE(SUM(size), 0) FROM qilink_relay WHERE to_device = ?');
        $st->execute([$to]);
        [$n, $bytes] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
        if ($n >= QILINK_RELAY_QUEUE || $bytes + $size > QILINK_RELAY_BYTES) {
            qilink_error('The other device has too much pending data. Try again in a moment.', 429);
        }
        qilink_write(fn() => $db->prepare('INSERT INTO qilink_relay (to_device, from_device, payload, size, created_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$to, $d['id'], $payload, $size, $t]));
        qilink_json(['ok' => true]);
    }
    if ($r === '/signals') {
        $d = qilink_device();
        $st = $db->prepare('SELECT id, from_device, payload, created_at FROM qilink_signals WHERE to_device = ? AND created_at > ? ORDER BY id LIMIT 100');
        $st->execute([$d['id'], $t - QILINK_SIGNAL_TTL]);
        $rows = $st->fetchAll();
        if ($rows) {
            $last = end($rows)['id'];
            qilink_write(fn() => $db->prepare('DELETE FROM qilink_signals WHERE to_device = ? AND id <= ?')->execute([$d['id'], $last]));
        }
        // Mensagens do relay HTTP (cifradas): entregues e apagadas de uma vez.
        $relay = [];
        $st = $db->prepare('SELECT id, from_device, payload, created_at FROM qilink_relay WHERE to_device = ? AND created_at > ? ORDER BY id LIMIT 40');
        $st->execute([$d['id'], $t - QILINK_RELAY_TTL]);
        $rrows = $st->fetchAll();
        if ($rrows) {
            $last = end($rrows)['id'];
            qilink_write(fn() => $db->prepare('DELETE FROM qilink_relay WHERE to_device = ? AND id <= ?')->execute([$d['id'], $last]));
            $relay = array_map(fn($s) => ['from' => $s['from_device'], 'data' => json_decode($s['payload'], true), 'at' => (int) $s['created_at']], $rrows);
        }
        qilink_json(['signals' => array_map(fn($s) => ['from' => $s['from_device'], 'data' => json_decode($s['payload'], true), 'at' => (int) $s['created_at']], $rows), 'relay' => $relay]);
    }
    qilink_error('Not found.', 404);
}

/* ---------- Backoffice ---------- */

function admin_qilink(string $method): void
{
    $db = db();
    if ($method === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action === 'settings') {
            setting_set('qilink_enabled', isset($_POST['enabled']) ? '1' : '0');
            setting_set('qilink_http_relay', isset($_POST['http_relay']) ? '1' : '0');
            setting_set('qilink_stun', trim(preg_replace('/[^\S\n]+/', ' ', (string) ($_POST['stun'] ?? '')) ?? ''));
            setting_set('qilink_max_devices', (string) max(0, min(1000, (int) ($_POST['max_devices'] ?? 20))));
            setting_set('qilink_turn_urls', implode("\n", qilink_url_list((string) ($_POST['turn_urls'] ?? ''), true)));
            setting_set('qilink_turn_mode', ($_POST['turn_mode'] ?? '') === 'static' ? 'static' : 'secret');
            setting_set('qilink_turn_ttl', (string) max(600, min(86400, (int) ($_POST['turn_ttl'] ?? 21600))));
            setting_set('qilink_turn_user', trim((string) ($_POST['turn_user'] ?? '')));
            foreach (['turn_secret', 'turn_pass'] as $k) { // vazio = manter
                if ((string) ($_POST[$k] ?? '') !== '') {
                    setting_set("qilink_$k", (string) $_POST[$k]);
                }
            }
            flash('Definições do QiLink guardadas.');
        } elseif ($action === 'app_save') {
            $id = slugify((string) ($_POST['id'] ?? ''));
            $name = trim((string) ($_POST['name'] ?? ''));
            $origins = [];
            foreach (preg_split('/[\s,]+/', (string) ($_POST['origins'] ?? '')) ?: [] as $o) {
                if (preg_match('#^https?://[a-z0-9.-]+(:\d+)?$#i', rtrim($o, '/'))) {
                    $origins[] = strtolower(rtrim($o, '/'));
                }
            }
            if ($id === '' || $name === '') {
                flash('A app precisa de identificador e nome.', 'error');
            } else {
                $db->prepare('INSERT INTO qilink_apps (id, name, origins, created_at) VALUES (?, ?, ?, ?)
                    ON CONFLICT(id) DO UPDATE SET name = excluded.name, origins = excluded.origins')
                    ->execute([$id, mb_substr($name, 0, 80), implode("\n", $origins), now()]);
                flash("App \"$id\" guardada.");
            }
        } elseif ($action === 'app_delete') {
            $id = (string) ($_POST['id'] ?? '');
            $st = $db->prepare('SELECT COUNT(*) FROM qilink_devices WHERE app_id = ? AND revoked_at IS NULL');
            $st->execute([$id]);
            if ((int) $st->fetchColumn() > 0) {
                flash('Esta app ainda tem dispositivos ativos. Revogue-os primeiro.', 'error');
            } else {
                $db->prepare('DELETE FROM qilink_apps WHERE id = ?')->execute([$id]);
                flash('App apagada.');
            }
        } elseif ($action === 'user_block' || $action === 'user_unblock') {
            $db->prepare('UPDATE qilink_users SET blocked = ? WHERE id = ?')->execute([$action === 'user_block' ? 1 : 0, (int) ($_POST['id'] ?? 0)]);
            if ($action === 'user_block') {
                $db->prepare('DELETE FROM qilink_sessions WHERE user_id = ?')->execute([(int) ($_POST['id'] ?? 0)]);
            }
            flash($action === 'user_block' ? 'Utilizador bloqueado.' : 'Utilizador desbloqueado.');
        } elseif ($action === 'maintenance') {
            $db->exec('DELETE FROM qilink_relay');
            $db->prepare('DELETE FROM qilink_signals WHERE created_at < ?')->execute([time() - QILINK_SIGNAL_TTL]);
            try {
                $db->exec('PRAGMA wal_checkpoint(TRUNCATE)');
                $db->exec('VACUUM');
                flash('Relay limpo e base de dados compactada.');
            } catch (PDOException $e) {
                flash('Relay limpo, mas não foi possível compactar agora: ' . $e->getMessage(), 'error');
            }
        } elseif ($action === 'device_revoke') {
            $db->prepare('UPDATE qilink_devices SET revoked_at = ? WHERE id = ?')->execute([now(), (string) ($_POST['id'] ?? '')]);
            $db->prepare('DELETE FROM qilink_tokens WHERE device_id = ?')->execute([(string) ($_POST['id'] ?? '')]);
            flash('Dispositivo revogado.');
        }
        redirect('/admin/qilink');
    }
    $t = time();
    $stats = [
        'users' => (int) $db->query('SELECT COUNT(*) FROM qilink_users')->fetchColumn(),
        'devices' => (int) $db->query('SELECT COUNT(*) FROM qilink_devices WHERE revoked_at IS NULL')->fetchColumn(),
        'online' => (int) $db->query('SELECT COUNT(*) FROM qilink_devices WHERE revoked_at IS NULL AND last_seen > ' . ($t - QILINK_ONLINE))->fetchColumn(),
        'pending' => (int) $db->query('SELECT COUNT(*) FROM qilink_signals')->fetchColumn(),
        'relay_n' => (int) $db->query('SELECT COUNT(*) FROM qilink_relay')->fetchColumn(),
        'relay_mb' => round((int) $db->query('SELECT COALESCE(SUM(size), 0) FROM qilink_relay')->fetchColumn() / 1048576, 1),
    ];
    $dbPath = (string) config('db_path', ROOT . '/data/site.sqlite');
    $stats['db_mb'] = is_file($dbPath) ? round(filesize($dbPath) / 1048576, 1) : 0;
    $stats['wal_mb'] = is_file($dbPath . '-wal') ? round(filesize($dbPath . '-wal') / 1048576, 1) : 0;
    admin_render('qilink', [
        'title' => 'QiLink',
        'stats' => $stats,
        'apps' => $db->query('SELECT a.*, (SELECT COUNT(*) FROM qilink_devices d WHERE d.app_id = a.id AND d.revoked_at IS NULL) AS devices
            FROM qilink_apps a ORDER BY a.id')->fetchAll(),
        'users' => $db->query('SELECT u.*, (SELECT COUNT(*) FROM qilink_devices d WHERE d.user_id = u.id AND d.revoked_at IS NULL) AS devices
            FROM qilink_users u ORDER BY u.id DESC LIMIT 200')->fetchAll(),
        'devices' => $db->query('SELECT d.*, u.email FROM qilink_devices d JOIN qilink_users u ON u.id = d.user_id
            WHERE d.revoked_at IS NULL ORDER BY d.last_seen DESC LIMIT 200')->fetchAll(),
    ]);
}
