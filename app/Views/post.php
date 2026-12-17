<!doctype html>
<html lang="<?= \App\Core\View::lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></title>
    <?= \App\Core\View::themeStylesheetTag() ?>
</head>
<body>
<?php \App\Core\View::partial('topnav'); ?>
<main class="shell narrow">
    <?php \App\Core\View::partial('post-card', ['post' => $post]); ?>
</main>
<script src="<?= \App\Core\View::assetUrl('topnav-auth.js') ?>" defer></script>
<script src="<?= \App\Core\View::assetUrl('lightbox.js') ?>" defer></script>
</body>
</html>
