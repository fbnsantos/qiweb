<h1>Definições</h1>
<form class="card narrow" method="post" style="margin-top: 20px">
    <?= csrf_field() ?>
    <label>Nome do site
        <input name="site_name" value="<?= e(setting('site_name')) ?>" required maxlength="80">
    </label>
    <label>Idioma do site (código, ex.: en, pt-PT)
        <input name="site_lang" value="<?= e(setting('site_lang', 'en')) ?>" pattern="[A-Za-z]{2,3}(-[A-Za-z]{2})?" maxlength="6">
    </label>
    <p class="hint">Os textos do topo da página inicial editam-se em <a href="/admin/home">Página inicial</a>; a descrição do site,
        a indexação no Google e a imagem de partilha em <a href="/admin/seo">SEO</a>.</p>

    <h3>Rodapé</h3>
    <label>Texto do rodapé (vazio = “© ano nome do site”)
        <input name="footer_text" value="<?= e(setting('footer_text')) ?>" maxlength="200">
    </label>
    <label>Ligações do rodapé, uma por linha: <code>Texto | endereço</code>
        <textarea name="footer_links" rows="4" placeholder="Privacy | /pkmt-privacy"><?= e(setting('footer_links')) ?></textarea>
    </label>

    <h3>Contactos</h3>
    <label>Email para receber aviso de cada novo contacto (opcional)
        <input type="email" name="contact_email" value="<?= e(setting('contact_email')) ?>" placeholder="nome@exemplo.com">
    </label>
    <p class="hint">Os pedidos ficam sempre guardados em <a href="/admin/contacts">Contactos</a>. O aviso por email depende do
        servidor conseguir enviar correio; se não chegar, confirme na lista.</p>

    <button class="btn primary">Guardar</button>
</form>

<?php
$last = json_decode(setting('mail_last'), true);
$port = (int) setting('smtp_port', '465');
$secure = setting('smtp_secure', 'ssl');
[$fromNow] = mail_from();
?>
<form class="card narrow" method="post" id="email" style="margin-top: 20px">
    <?= csrf_field() ?><input type="hidden" name="form" value="mail">
    <h2>Email</h2>
    <p class="hint">Usado nos códigos de entrada do <a href="/admin/qilink">QiLink</a> e nos avisos de contactos.
        Sem SMTP, o site usa o <code>mail()</code> do PHP, que em muitos alojamentos não entrega ou cai no spam.
        Para enviar a sério, crie uma conta de email no cPanel (por exemplo <code>no-reply@<?= e(preg_replace('/^www\./', '', (string) parse_url(base_url(), PHP_URL_HOST))) ?></code>)
        e indique-a aqui.</p>
    <?php if ($last): ?>
        <p class="<?= $last['ok'] ? 'ok-text' : 'danger-text' ?>">Último envio (<?= e($last['at']) ?>, para <?= e($last['to']) ?>):
            <?= $last['ok'] ? 'aceite' : 'falhou' ?> — <?= e($last['msg']) ?></p>
    <?php endif; ?>
    <label>Endereço do remetente <input type="email" name="mail_from" value="<?= e(setting('mail_from')) ?>" placeholder="<?= e($fromNow) ?>"></label>
    <label>Nome do remetente <input name="mail_from_name" value="<?= e(setting('mail_from_name')) ?>" placeholder="<?= e(setting('site_name')) ?>"></label>
    <h3>Servidor SMTP</h3>
    <label>Servidor (vazio = usar o mail() do PHP) <input name="smtp_host" value="<?= e(setting('smtp_host')) ?>" placeholder="mail.qivolt.com"></label>
    <label>Porta e segurança
        <span style="display:flex; gap:8px">
            <input type="number" name="smtp_port" value="<?= $port ?>" min="1" max="65535" style="max-width:110px">
            <select name="smtp_secure">
                <option value="ssl"<?= $secure === 'ssl' ? ' selected' : '' ?>>SSL (porta 465)</option>
                <option value="tls"<?= $secure === 'tls' ? ' selected' : '' ?>>STARTTLS (porta 587)</option>
                <option value="none"<?= $secure === 'none' ? ' selected' : '' ?>>Sem cifra (não recomendado)</option>
            </select>
        </span>
    </label>
    <label>Utilizador (normalmente o endereço completo) <input name="smtp_user" value="<?= e(setting('smtp_user')) ?>" autocomplete="off"></label>
    <label>Palavra-passe <input type="password" name="smtp_pass" value="" autocomplete="new-password"
            placeholder="<?= setting('smtp_pass') !== '' ? '•••••••• (guardada; deixe vazio para manter)' : '' ?>"></label>
    <p class="hint">No cPanel, em <em>Contas de email → Ligar dispositivos</em>, aparecem o servidor e as portas (“Servidor de saída”).
        O remetente deve ser a mesma conta, senão muitos servidores recusam ou marcam como spam.</p>
    <button class="btn primary">Guardar</button>
    <h3>Testar</h3>
    <label>Enviar um email de teste para <input type="email" name="test_to" value="<?= e(setting('contact_email')) ?>"></label>
    <button class="btn" name="test" value="1">Guardar e enviar teste</button>
</form>
