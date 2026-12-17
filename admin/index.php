<?php
require __DIR__ . '/lib.php';

if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: index.php'); exit; }

$err = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_SESSION['ok'])) {
    check_csrf();
    if (($_SESSION['fails'] ?? 0) >= 5) { sleep(3); }
    if ($cfg['password_hash'] && password_verify($_POST['password'] ?? '', $cfg['password_hash'])) {
        session_regenerate_id(true);
        $_SESSION['ok'] = true; $_SESSION['fails'] = 0;
        header('Location: index.php'); exit;
    }
    $_SESSION['fails'] = ($_SESSION['fails'] ?? 0) + 1;
    usleep(600000);
    $err = 'Senha incorreta.';
}

if (empty($_SESSION['ok'])) {
    page_head('Entrar'); ?>
    <h1>Admin do blog</h1>
    <?php if ($err): ?><p class="msg err"><?= h($err) ?></p><?php endif; ?>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
        <label for="p">Senha</label>
        <input id="p" type="password" name="password" autofocus required>
        <p><button>Entrar</button></p>
    </form></body></html>
    <?php exit;
}

$files = []; $listErr = '';
try {
    foreach (gh('GET', 'src/blog') as $f) {
        if (($f['type'] ?? '') === 'file' && str_ends_with($f['name'], '.md')) $files[] = $f['name'];
    }
    rsort($files);
} catch (Throwable $e) { $listErr = $e->getMessage(); }

page_head('Posts'); ?>
<div class="row"><h1 style="flex:1;margin:0">Posts</h1>
  <a class="btn" href="edit.php">Novo post</a> <a href="index.php?logout">sair</a></div>
<?php if (($_GET['msg'] ?? '') === 'ok'): ?>
  <p class="msg">Enviado ao GitHub. O site é reconstruído e publicado em 1–2 minutos.</p>
<?php endif; ?>
<?php if ($listErr): ?><p class="msg err"><?= h($listErr) ?></p><?php endif; ?>
<ul class="posts">
<?php foreach ($files as $n):
    preg_match('/^(\d{4}-\d{2}-\d{2})-(.*)\.md$/', $n, $m); ?>
  <li><time><?= h($m[1] ?? '') ?></time>
      <a href="edit.php?f=<?= h(urlencode($n)) ?>"><?= h(str_replace('-', ' ', $m[2] ?? $n)) ?></a></li>
<?php endforeach; ?>
</ul></body></html>
