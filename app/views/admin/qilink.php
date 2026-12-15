<?php
/** @var array $stats @var array $apps @var array $users @var array $devices */
$ago = function (int $ts): string {
    if (!$ts) {
        return 'nunca';
    }
    $d = time() - $ts;
    if ($d <= QILINK_ONLINE) {
        return '<strong class="ok-text">online</strong>';
    }
    return match (true) {
        $d < 3600 => 'há ' . intdiv($d, 60) . ' min',
        $d < 86400 => 'há ' . intdiv($d, 3600) . ' h',
        default => e(date('d/m/Y', $ts)),
    };
};
$editApp = $_GET['app'] ?? '';
$current = null;
foreach ($apps as $a) {
    if ($a['id'] === $editApp) {
        $current = $a;
    }
}
?>
<div class="head">
    <h1>QiLink</h1>
    <?php if (qilink_enabled()): ?><a class="btn" href="<?= QILINK_PATH ?>" target="_blank">Abrir a PWA de gestão ↗</a>
        <a class="btn" href="<?= QILINK_PATH ?>/demo" target="_blank">App de demonstração ↗</a><?php endif; ?>
</div>
<p class="hint">Diretório e sinalização para apps peer-to-peer: o site só guarda contas, dispositivos aprovados e chaves públicas,
    e ajuda os dispositivos a encontrarem-se. Os dados e ficheiros vão diretamente entre dispositivos (WebRTC), cifrados.</p>

<div class="stats">
    <div class="stat"><b><?= $stats['users'] ?></b><span>utilizadores</span></div>
    <div class="stat"><b><?= $stats['devices'] ?></b><span>dispositivos ativos</span></div>
    <div class="stat"><b><?= $stats['online'] ?></b><span>online agora</span></div>
    <div class="stat"><b><?= $stats['pending'] ?></b><span>mensagens de sinalização por entregar</span></div>
    <div class="stat"><b><?= $stats['relay_n'] ?> · <?= $stats['relay_mb'] ?> MB</b><span>mensagens do relay HTTP por entregar</span></div>
    <div class="stat"><b><?= $stats['db_mb'] ?> MB</b><span>base de dados (+ <?= $stats['wal_mb'] ?> MB de ficheiro -wal)</span></div>
</div>
<form method="post" style="margin:8px 0">
    <?= csrf_field() ?><input type="hidden" name="action" value="maintenance">
    <button class="btn" onclick="return confirm('Apagar as mensagens do relay por entregar e compactar a base de dados? Pode demorar alguns segundos.')">Limpar relay e compactar a base de dados</button>
    <span class="hint">Se o site estiver lento e o ficheiro -wal ou a base de dados forem grandes, use este botão.</span>
</form>

<section class="card">
    <h2>Apps</h2>
    <p class="hint">Cada app que usa o QiLink tem um identificador (usado no SDK: <code>QiLink.init({ appId })</code>) e as origens de onde
        pode chamar a API. Apps servidas neste site não precisam de origem. Os dispositivos só falam com dispositivos da mesma app e do mesmo utilizador.</p>
    <table class="table">
        <tr><th>Identificador</th><th>Nome</th><th>Origens</th><th>Dispositivos</th><th></th></tr>
        <?php foreach ($apps as $a): ?>
            <tr>
                <td><code><?= e($a['id']) ?></code></td>
                <td><?= e($a['name']) ?></td>
                <td><?= $a['origins'] !== '' ? nl2br(e($a['origins'])) : '<span class="hint">este site</span>' ?></td>
                <td><?= (int) $a['devices'] ?></td>
                <td class="nowrap">
                    <a class="btn small" href="?app=<?= e(urlencode($a['id'])) ?>#app-form">Editar</a>
                    <form method="post" style="display:inline" onsubmit="return confirm('Apagar a app <?= e($a['id']) ?>?')">
                        <?= csrf_field() ?><input type="hidden" name="action" value="app_delete"><input type="hidden" name="id" value="<?= e($a['id']) ?>">
                        <button class="btn small danger">Apagar</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
    </table>
    <form method="post" id="app-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="app_save">
        <h3><?= $current ? 'Editar app' : 'Registar app' ?></h3>
        <label>Identificador <input name="id" required pattern="[a-z0-9_-]+" value="<?= e($current['id'] ?? '') ?>" <?= $current ? 'readonly' : '' ?> placeholder="notas-familia"></label>
        <label>Nome <input name="name" required maxlength="80" value="<?= e($current['name'] ?? '') ?>" placeholder="Notas da família"></label>
        <label>Origens autorizadas (opcional, uma por linha; vazio = qualquer site, e o utilizador vê a origem ao aprovar)
            <textarea name="origins" rows="3" placeholder="https://app.exemplo.pt&#10;http://localhost:5173"><?= e($current['origins'] ?? '') ?></textarea></label>
        <button class="btn primary"><?= $current ? 'Guardar' : 'Registar' ?></button>
        <?php if ($current): ?><a class="btn" href="/admin/qilink">Cancelar</a><?php endif; ?>
    </form>
</section>

<section class="card">
    <h2>Utilizadores</h2>
    <?php if (!$users): ?>
        <p class="hint">Ainda ninguém entrou. Os utilizadores criam conta na PWA com o email (recebem um código).</p>
    <?php else: ?>
        <table class="table">
            <tr><th>Email</th><th>Dispositivos</th><th>Criado</th><th>Última entrada</th><th></th></tr>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><?= e($u['email']) ?><?= $u['blocked'] ? ' <strong class="danger-text">bloqueado</strong>' : '' ?></td>
                    <td><?= (int) $u['devices'] ?></td>
                    <td class="nowrap"><?= e(format_date($u['created_at'])) ?></td>
                    <td class="nowrap"><?= $u['last_login'] ? e(format_date($u['last_login'])) : '—' ?></td>
                    <td>
                        <form method="post">
                            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
                            <input type="hidden" name="action" value="<?= $u['blocked'] ? 'user_unblock' : 'user_block' ?>">
                            <button class="btn small<?= $u['blocked'] ? '' : ' danger' ?>"><?= $u['blocked'] ? 'Desbloquear' : 'Bloquear' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    <?php endif; ?>
</section>

<?php if ($devices): ?>
    <section class="card">
        <h2>Dispositivos</h2>
        <table class="table">
            <tr><th>Nome</th><th>App</th><th>Utilizador</th><th>Visto</th><th></th></tr>
            <?php foreach ($devices as $d): ?>
                <tr>
                    <td><?= e($d['name']) ?> <span class="hint"><?= e($d['id']) ?></span></td>
                    <td><code><?= e($d['app_id']) ?></code></td>
                    <td><?= e($d['email']) ?></td>
                    <td class="nowrap"><?= $ago((int) $d['last_seen']) ?></td>
                    <td>
                        <form method="post" onsubmit="return confirm('Revogar este dispositivo?')">
                            <?= csrf_field() ?><input type="hidden" name="action" value="device_revoke"><input type="hidden" name="id" value="<?= e($d['id']) ?>">
                            <button class="btn small danger">Revogar</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
    </section>
<?php endif; ?>

<form class="card" method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <h2>Definições</h2>
    <label><input type="checkbox" name="enabled" value="1"<?= qilink_enabled() ? ' checked' : '' ?>> Serviço ativo em <code><?= QILINK_PATH ?></code></label>
    <label><input type="checkbox" name="http_relay" value="1"<?= setting('qilink_http_relay', '1') !== '0' ? ' checked' : '' ?>> Relay HTTP (último recurso quando não há ligação direta: mensagens cifradas de ponta a ponta, guardadas até 30 min)</label>
    <label>Servidores STUN (um por linha)
        <textarea name="stun" rows="2"><?= e(setting('qilink_stun', 'stun:stun.l.google.com:19302')) ?></textarea></label>
    <p class="hint">Servem para cada dispositivo descobrir o seu endereço público.</p>
    <h3>Relay (TURN)</h3>
    <p class="hint">Quando dois dispositivos não têm caminho direto (algumas redes móveis, redes de empresa, Wi-Fi com isolamento),
        a ligação passa por um servidor TURN. Só é usado como último recurso, e os dados continuam cifrados de ponta a ponta:
        o relay reencaminha pacotes que não consegue ler. Cada utilizador pode recusar o relay ou indicar o seu próprio servidor na PWA.
        A HostGator partilhada não corre TURN: use, por exemplo, o <a href="https://github.com/coturn/coturn" target="_blank" rel="noopener">coturn</a> num VPS
        ou um serviço gerido.</p>
    <label>Servidores TURN (um por linha; vazio = sem relay)
        <textarea name="turn_urls" rows="3" placeholder="turn:relay.qivolt.com:3478?transport=udp&#10;turn:relay.qivolt.com:3478?transport=tcp&#10;turns:relay.qivolt.com:5349?transport=tcp"><?= e(setting('qilink_turn_urls')) ?></textarea></label>
    <label>Credenciais
        <select name="turn_mode">
            <option value="secret"<?= setting('qilink_turn_mode', 'secret') === 'secret' ? ' selected' : '' ?>>Temporárias por dispositivo (coturn com use-auth-secret) — recomendado</option>
            <option value="static"<?= setting('qilink_turn_mode') === 'static' ? ' selected' : '' ?>>Utilizador e palavra-passe fixos (serviços geridos)</option>
        </select></label>
    <label>Segredo partilhado (static-auth-secret do coturn)
        <input type="password" name="turn_secret" autocomplete="new-password" placeholder="<?= setting('qilink_turn_secret') !== '' ? '•••••••• (guardado; vazio = manter)' : '' ?>"></label>
    <label>Validade das credenciais temporárias (segundos)
        <input type="number" name="turn_ttl" min="600" max="86400" value="<?= e(setting('qilink_turn_ttl', '21600')) ?>"></label>
    <label>Utilizador fixo <input name="turn_user" value="<?= e(setting('qilink_turn_user')) ?>" autocomplete="off"></label>
    <label>Palavra-passe fixa <input type="password" name="turn_pass" autocomplete="new-password" placeholder="<?= setting('qilink_turn_pass') !== '' ? '•••••••• (guardada; vazio = manter)' : '' ?>"></label>
    <p class="hint">Com credenciais fixas, qualquer dispositivo aprovado as recebe: prefira as temporárias.
        No coturn: <code>use-auth-secret</code> e <code>static-auth-secret=&lt;o mesmo segredo&gt;</code>.</p>
    <label>Máximo de dispositivos por utilizador (0 = sem limite)
        <input type="number" name="max_devices" min="0" max="1000" value="<?= e(setting('qilink_max_devices', '20')) ?>"></label>
    <button class="btn primary">Guardar</button>
</form>
