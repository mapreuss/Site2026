<?php
require __DIR__ . '/lib.php';
require_login();

$file  = $_GET['f'] ?? '';
$isNew = $file === '';
if (!$isNew && !valid_name($file)) { http_response_code(400); exit('Arquivo inválido'); }

$err = '';
$sha = null; $blocks = []; $body = '';
$v = ['title' => '', 'date' => date('Y-m-d\TH:i'), 'excerpt' => '', 'image' => '', 'categories' => '', 'slug' => ''];

function load_current(string $file): array {
    $f = gh_get("src/blog/$file");
    if (!$f) throw new RuntimeException('Post não encontrado.');
    [$blocks, $body] = split_post($f['content']);
    return [$f['sha'], $blocks, $body];
}

try {
    if (!$isNew) {
        [$sha, $blocks, $body] = load_current($file);
        $v['title']      = fm_scalar($blocks['title'] ?? null);
        $v['date']       = substr(fm_scalar($blocks['date'] ?? null), 0, 16) ?: $v['date'];
        $v['excerpt']    = fm_scalar($blocks['excerpt'] ?? null);
        $v['image']      = fm_scalar($blocks['image'] ?? null);
        $v['categories'] = implode(', ', fm_list($blocks['categories'] ?? null));
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_csrf();

        if (($_POST['action'] ?? '') === 'delete' && !$isNew) {
            [$cur] = load_current($file);
            gh_delete("src/blog/$file", $cur, 'Remove post: ' . $file);
            header('Location: index.php?msg=ok'); exit;
        }

        foreach (['title','date','excerpt','image','categories','slug'] as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
        $body = (string)($_POST['body'] ?? '');
        if ($v['title'] === '') throw new RuntimeException('Dê um título ao post.');

        $cats = array_values(array_filter(array_map('trim', explode(',', $v['categories']))));
        $set = ['title' => $v['title']];

        if ($isNew) {
            $d = DateTime::createFromFormat('Y-m-d\TH:i', $v['date']) ?: new DateTime();
            $slug = slugify($v['slug'] !== '' ? $v['slug'] : $v['title']);
            $file = $d->format('Y-m-d') . '-' . $slug . '.md';
            if (gh_get("src/blog/$file")) throw new RuntimeException("Já existe um post com esse endereço ($file). Mude o título ou o slug.");
            $set += ['date' => iso_date($v['date'], ''), 'author' => $cfg['author'] ?? 'marta'];
            $set['permalink'] = '/' . $d->format('Y/m/d') . '/' . $slug . '/';
            $cur = null;
        } else {
            [$cur, $blocks] = load_current($file);
            if ($cur !== ($_POST['sha'] ?? '')) throw new RuntimeException('O post mudou no GitHub desde que você abriu. Recarregue antes de salvar.');
            $set['date'] = iso_date($v['date'], fm_scalar($blocks['date'] ?? null));
        }
        $set += ['excerpt' => $v['excerpt'], 'image' => $v['image'], 'categories' => $cats];

        $content = build_post($isNew ? [] : $blocks, $set, $body);
        gh_put("src/blog/$file", $content, ($isNew ? 'Novo post: ' : 'Edita post: ') . $v['title'], $cur);
        header('Location: index.php?msg=ok'); exit;
    }
} catch (Throwable $e) { $err = $e->getMessage(); }

page_head($isNew ? 'Novo post' : 'Editar post'); ?>
<div class="row"><h1 style="flex:1;margin:0"><?= $isNew ? 'Novo post' : 'Editar post' ?></h1><a href="index.php">← voltar</a></div>
<?php if ($err): ?><p class="msg err"><?= h($err) ?></p><?php endif; ?>

<form method="post" id="f">
  <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
  <input type="hidden" name="sha" value="<?= h($sha) ?>">

  <label for="title">Título</label>
  <input type="text" id="title" name="title" value="<?= h($v['title']) ?>" required>

  <div class="row" style="align-items:flex-end">
    <div style="flex:1;min-width:14rem"><label for="date">Data</label>
      <input type="datetime-local" id="date" name="date" value="<?= h($v['date']) ?>"></div>
    <?php if ($isNew): ?>
    <div style="flex:1;min-width:14rem"><label for="slug">Endereço (opcional)</label>
      <input type="text" id="slug" name="slug" value="<?= h($v['slug']) ?>" placeholder="vem do título"></div>
    <?php endif; ?>
  </div>

  <label for="excerpt">Resumo</label>
  <input type="text" id="excerpt" name="excerpt" value="<?= h($v['excerpt']) ?>">

  <label for="categories">Categorias <small>(separadas por vírgula)</small></label>
  <input type="text" id="categories" name="categories" value="<?= h($v['categories']) ?>">

  <label for="image">Imagem de capa <small>(caminho ou URL)</small></label>
  <div class="row"><input type="text" id="image" name="image" value="<?= h($v['image']) ?>" style="flex:1">
    <button type="button" class="sec" data-upload="cover">Enviar capa</button></div>

  <label for="body">Texto <small>(Markdown)</small></label>
  <div class="row">
    <button type="button" class="sec" data-upload="body">Inserir imagem</button>
    <button type="button" class="sec" id="tgl">Pré-visualizar</button>
    <small id="status"></small>
  </div>
  <textarea id="body" name="body"><?= h($body) ?></textarea>
  <div id="preview"></div>

  <div class="row" style="margin-top:1rem">
    <button>Publicar</button>
    <small>Vai direto para o site (commit na branch <?= h($cfg['branch']) ?>).</small>
  </div>
</form>

<?php if (!$isNew): ?>
<form method="post" onsubmit="return confirm('Excluir este post?')" style="margin-top:2rem">
  <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="delete">
  <button class="danger">Excluir post</button>
</form>
<?php endif; ?>

<input type="file" id="pick" accept="image/jpeg,image/png,image/webp,image/gif" hidden>
<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<script>
const $ = s => document.querySelector(s), csrf = <?= json_encode(csrf()) ?>;
let mode = 'body';
document.querySelectorAll('[data-upload]').forEach(b => b.onclick = () => { mode = b.dataset.upload; $('#pick').click(); });

$('#pick').onchange = async e => {
  const file = e.target.files[0]; e.target.value = '';
  if (!file) return;
  $('#status').textContent = 'Enviando e redimensionando…';
  const fd = new FormData(); fd.append('image', file);
  try {
    const r = await fetch('upload.php', {method: 'POST', body: fd, headers: {'X-CSRF': csrf}});
    const j = await r.json();
    if (!r.ok) throw new Error(j.error || 'Erro no envio');
    if (mode === 'cover') $('#image').value = j.path;
    else {
      const alt = prompt('Texto alternativo da imagem (descrição para leitores de tela):', '') ?? '';
      const t = $('#body'), s = t.selectionStart, md = `\n\n![${alt}](${j.path})\n\n`;
      t.setRangeText(md, s, t.selectionEnd, 'end');
    }
    $('#status').textContent = 'Imagem enviada: ' + j.path + ' (só aparece no site após a publicação)';
  } catch (err) { $('#status').textContent = '⚠ ' + err.message; }
};

$('#tgl').onclick = () => {
  const p = $('#preview'), on = p.style.display !== 'block';
  p.style.display = on ? 'block' : 'none'; $('#body').style.display = on ? 'none' : '';
  $('#tgl').textContent = on ? 'Editar' : 'Pré-visualizar';
  if (on) p.innerHTML = marked.parse($('#body').value);
};
</script></body></html>
