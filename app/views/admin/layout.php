<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$nav = [
    '/admin' => 'Painel',
    '/admin/home' => 'Página inicial',
    '/admin/pages' => 'Páginas',
    '/admin/contacts' => 'Contactos',
    '/admin/appearance' => 'Aspeto',
    '/admin/stats' => 'Estatísticas',
    '/admin/seo' => 'SEO',
    '/admin/euromilhoes' => 'Euromilhões',
    '/admin/qilink' => 'QiLink',
    '/admin/media' => 'Imagens',
    '/admin/settings' => 'Definições',
    '/admin/update' => 'Atualizar (git)',
];
$isHomeEdit = !empty($isHome);
$flash = flash();
?><!doctype html>
<html lang="pt-PT">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf" content="<?= e(csrf_token()) ?>">
    <title><?= e($title ?? 'Backoffice') ?> · Backoffice</title>
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/admin.css?v=<?= filemtime(ROOT . '/assets/admin.css') ?>">
</head>
<body class="<?= !empty($bare) ? 'bare' : '' ?>">
<?php if (empty($bare)): ?>
    <aside class="side">
        <a class="logo" href="/admin"><?= e(setting('site_name')) ?></a>
        <nav>
            <?php foreach ($nav as $href => $label):
                $active = match ($href) {
                    '/admin' => $path === '/admin',
                    '/admin/home' => $isHomeEdit,
                    '/admin/pages' => str_starts_with($path, $href) && !$isHomeEdit,
                    default => str_starts_with($path, $href),
                }; ?>
                <a href="<?= $href ?>"<?= $active ? ' class="active"' : '' ?>><?= $label ?><?php
                    if ($href === '/admin/contacts' && ($newContacts = new_contacts_count())): ?> <span class="count"><?= $newContacts ?></span><?php endif; ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="side-foot">
            <a href="/" target="_blank">Ver site ↗</a>
            <a href="/admin/password">Palavra-passe</a>
            <form method="post" action="/admin/logout"><?= csrf_field() ?><button class="link">Sair</button></form>
        </div>
    </aside>
<?php endif; ?>
<main class="main">
    <?php if ($flash): ?><div class="flash <?= e($flash['type']) ?>"><?= e($flash['msg']) ?></div><?php endif; ?>
    <?= $content ?>
</main>
<script src="/assets/admin.js?v=<?= filemtime(ROOT . '/assets/admin.js') ?>"></script>
</body>
</html>
