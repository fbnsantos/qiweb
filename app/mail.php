<?php
declare(strict_types=1);

/*
 * Envio de email do site (códigos do QiLink, avisos de contactos).
 *
 * Com SMTP configurado em Definições → Email, envia por SMTP autenticado com uma conta de email real
 * (no cPanel: a conta criada em "Contas de email"; servidor mail.dominio, porta 465 SSL ou 587 STARTTLS).
 * Sem SMTP, usa o mail() do PHP, que em muitos alojamentos não entrega ou vai para o spam.
 * O resultado do último envio fica em Definições para se perceber o que falhou.
 */

function mail_from(): array
{
    $host = preg_replace('/^www\./', '', (string) (parse_url(base_url(), PHP_URL_HOST) ?: 'localhost'));
    $addr = setting('mail_from');
    if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
        $addr = filter_var(setting('smtp_user'), FILTER_VALIDATE_EMAIL) ? setting('smtp_user') : "no-reply@$host";
    }
    return [$addr, setting('mail_from_name', setting('site_name', 'Website'))];
}

function smtp_configured(): bool
{
    return setting('smtp_host') !== '';
}

/** Envia um email de texto. Devolve true se o servidor o aceitou. */
function site_mail(string $to, string $subject, string $body, ?string $replyTo = null): bool
{
    $clean = fn(string $s) => trim(preg_replace('/[\r\n]+/', ' ', $s) ?? '');
    $to = $clean($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        mail_log(false, $to, 'Endereço inválido.');
        return false;
    }
    [$from, $fromName] = mail_from();
    $enc = fn(string $s) => preg_match('/[^\x20-\x7e]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s;
    $headers = [
        'From' => $enc($clean($fromName)) . " <$from>",
        'Reply-To' => $replyTo && filter_var($clean($replyTo), FILTER_VALIDATE_EMAIL) ? $clean($replyTo) : null,
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'Content-Transfer-Encoding' => 'base64',
    ];
    $headers = array_filter($headers);
    $payload = chunk_split(base64_encode($body), 76, "\r\n");
    try {
        if (smtp_configured()) {
            smtp_send($from, $to, $enc($clean($subject)), $headers, $payload);
            mail_log(true, $to, 'Aceite pelo servidor SMTP ' . setting('smtp_host') . '. A entrega final depende dele: se não chegar, veja o spam e o registo de entregas desse servidor.');
            return true;
        }
        if (!function_exists('mail')) {
            throw new RuntimeException('A função mail() está desativada neste servidor. Configure o SMTP.');
        }
        $h = '';
        foreach ($headers as $k => $v) {
            $h .= "$k: $v\r\n";
        }
        // Alguns alojamentos recusam o -f (remetente do envelope): tenta sem ele.
        if (!@mail($to, $enc($clean($subject)), $payload, $h, '-f' . $from) && !@mail($to, $enc($clean($subject)), $payload, $h)) {
            throw new RuntimeException('O mail() do PHP recusou o envio. Configure o SMTP.');
        }
        mail_log(true, $to, 'Entregue ao mail() do PHP (sem garantia de entrega: se não chegar, configure o SMTP).');
        return true;
    } catch (Throwable $e) {
        mail_log(false, $to, $e->getMessage());
        error_log('Email: ' . $e->getMessage());
        return false;
    }
}

function mail_log(bool $ok, string $to, string $msg): void
{
    try {
        setting_set('mail_last', json_encode(['at' => now(), 'ok' => $ok, 'to' => $to, 'msg' => mb_substr($msg, 0, 300)], JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) {
        // nunca falhar o pedido por causa do registo
    }
}

/** Cliente SMTP mínimo: SSL (465) ou STARTTLS (587), AUTH LOGIN. Lança exceção com a resposta do servidor se falhar. */
function smtp_send(string $from, string $to, string $subject, array $headers, string $payload): void
{
    $host = setting('smtp_host');
    $port = (int) setting('smtp_port', '465');
    $secure = setting('smtp_secure', $port === 465 ? 'ssl' : 'tls');
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true, 'peer_name' => $host]]);
    $fp = @stream_socket_client(($secure === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        throw new RuntimeException("Não foi possível ligar a $host:$port ($errstr).");
    }
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): array {
        $text = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $text .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') {
                break;
            }
        }
        return [(int) substr($text, 0, 3), trim($text)];
    };
    $cmd = function (string $c, array $ok, ?string $show = null) use ($fp, $read): string {
        fwrite($fp, $c . "\r\n");
        [$code, $text] = $read();
        if (!in_array($code, $ok, true)) {
            throw new RuntimeException('SMTP ' . ($show ?? strtok($c, ' ')) . ": $text");
        }
        return $text;
    };
    try {
        [$code, $text] = $read();
        if ($code !== 220) {
            throw new RuntimeException("SMTP: $text");
        }
        $me = (string) (parse_url(base_url(), PHP_URL_HOST) ?: 'localhost');
        $ehlo = $cmd("EHLO $me", [250]);
        if ($secure === 'tls') {
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('SMTP: falhou o STARTTLS.');
            }
            $ehlo = $cmd("EHLO $me", [250]);
        }
        if (setting('smtp_user') !== '') {
            $cmd('AUTH LOGIN', [334]);
            $cmd(base64_encode(setting('smtp_user')), [334], 'utilizador');
            $cmd(base64_encode(setting('smtp_pass')), [235], 'palavra-passe');
        }
        $cmd("MAIL FROM:<$from>", [250]);
        $cmd("RCPT TO:<$to>", [250, 251]);
        $cmd('DATA', [354]);
        $host2 = substr(strrchr($from, '@') ?: '@localhost', 1);
        $msg = "Date: " . date('r') . "\r\nTo: <$to>\r\nSubject: $subject\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . "@$host2>\r\n";
        foreach ($headers as $k => $v) {
            $msg .= "$k: $v\r\n";
        }
        $cmd($msg . "\r\n" . $payload . "\r\n.", [250], 'DATA');
        $cmd('QUIT', [221, 250]);
    } finally {
        fclose($fp);
    }
}
