<?php
require __DIR__ . '/lib.php';

if (isset($_GET['logout'])) { login_clear(); $_SESSION = []; header('Location: index.php'); exit; }

$err = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !is_logged()) {
    check_csrf();
    if (($_SESSION['fails'] ?? 0) >= 5) { sleep(3); }
    if ($cfg['password_hash'] && password_verify($_POST['password'] ?? '', $cfg['password_hash'])) {
        login_set(); $_SESSION['fails'] = 0;
        header('Location: index.php'); exit;
    }
    $_SESSION['fails'] = ($_SESSION['fails'] ?? 0) + 1;
    usleep(600000);
    $err = 'Senha incorreta.';
}

if (!is_logged()) {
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

$posts = []; $listErr = '';
try {
    $names = [];
    foreach (gh('GET', 'src/blog') as $f) {
        if (($f['type'] ?? '') === 'file' && str_ends_with($f['name'], '.md')) $names[] = $f['name'];
    }
    rsort($names);
    $raw = gh_get_many(array_map(fn($n) => "src/blog/$n", $names));
    foreach ($names as $n) {
        preg_match('/^(\d{4}-\d{2}-\d{2})-(.*)\.md$/', $n, $m);
        [$bl] = split_post($raw["src/blog/$n"] ?? '');
        $posts[] = [
            'file'  => $n,
            'date'  => $m[1] ?? '',
            'title' => fm_scalar($bl['title'] ?? null) ?: str_replace('-', ' ', $m[2] ?? $n),
            'draft' => fm_scalar($bl['draft'] ?? null) === 'true',
        ];
    }
    usort($posts, fn($a, $b) => [$b['draft'], $b['file']] <=> [$a['draft'], $a['file']]); // rascunhos primeiro
} catch (Throwable $e) { $listErr = $e->getMessage(); }

page_head('Posts'); ?>
<div class="row"><h1 style="flex:1;margin:0">Posts</h1>
  <a class="btn" href="edit.php">Novo post</a> <a href="index.php?logout">sair</a></div>
<?php if (($_GET['msg'] ?? '') === 'ok'): ?>
  <p class="msg">Enviado ao GitHub. O site é reconstruído e publicado em 1–2 minutos.</p>
<?php elseif (($_GET['msg'] ?? '') === 'deleted'): ?>
  <p class="msg">Post excluído. O site é reconstruído em 1–2 minutos.</p>
<?php endif; ?>
<?php if ($listErr): ?><p class="msg err"><?= h($listErr) ?></p><?php endif; ?>
<ul class="posts">
<?php foreach ($posts as $p): ?>
  <li><time><?= h($p['date']) ?></time>
      <a href="edit.php?f=<?= h(urlencode($p['file'])) ?>"><?= h($p['title']) ?></a>
      <?php if ($p['draft']): ?><span class="tag">rascunho</span><?php endif; ?></li>
<?php endforeach; ?>
</ul></body></html>
