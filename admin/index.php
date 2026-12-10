<?php
$pageTitle = 'Админ-панель';
?>
<div class="auth-card">
    <h1 class="auth-title">Админ-панель</h1>
    <div class="home-links">
        <a href="<?= BASE_URL ?>/index.php?page=admin-users" class="home-link home-link-admin">Управление учениками</a>
        <a href="<?= BASE_URL ?>/index.php?page=admin-parents" class="home-link home-link-admin">Управление родителями</a>
        <a href="<?= BASE_URL ?>/index.php?page=admin-groups" class="home-link home-link-admin">Управление классами</a>
        <a href="<?= BASE_URL ?>/index.php?page=admin-change-password" class="home-link home-link-admin">Сбросить пароль</a>
        <a href="<?= BASE_URL ?>/index.php?page=admin-activity" class="home-link home-link-admin">Активность учеников</a>
        <a href="<?= BASE_URL ?>/index.php?page=admin-attempts" class="home-link home-link-admin">Попытки решения</a>
    </div>
</div>
