<?php
require __DIR__ . '/lib.php';
require_login();

$file  = $_GET['f'] ?? '';
$isNew = $file === '';
if (!$isNew && !valid_name($file)) { http_response_code(400); exit('Arquivo inválido'); }

$err = '';
$sha = null; $blocks = []; $body = ''; $isDraft = $isNew; $notice = '';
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
        $isDraft         = fm_scalar($blocks['draft'] ?? null) === 'true';
        if (($_GET['msg'] ?? '') === 'draft') $notice = 'Rascunho salvo às ' . date('H:i') . '. Não aparece no site.';
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_csrf();

        if (($_POST['action'] ?? '') === 'delete' && !$isNew) {
            [$cur] = load_current($file);
            gh_delete("src/blog/$file", $cur, 'Remove post: ' . $file);
            header('Location: index.php?msg=deleted'); exit;
        }

        $asDraft = ($_POST['action'] ?? '') === 'draft';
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
            // rascunho que está sendo publicado: o endereço acompanha a data de publicação
            if (!$asDraft && fm_scalar($blocks['draft'] ?? null) === 'true'
                && preg_match('#^/\d{4}/\d{2}/\d{2}/(.+)/$#', fm_scalar($blocks['permalink'] ?? null), $pm)) {
                $dd = DateTime::createFromFormat('Y-m-d\TH:i', $v['date']);
                if ($dd) $set['permalink'] = '/' . $dd->format('Y/m/d') . '/' . $pm[1] . '/';
            }
        }
        $set += ['excerpt' => $v['excerpt'], 'image' => $v['image'], 'categories' => $cats, 'draft' => $asDraft];

        $content = build_post($isNew ? [] : $blocks, $set, $body);
        gh_put("src/blog/$file", $content, ($asDraft ? 'Rascunho: ' : ($isNew ? 'Novo post: ' : 'Edita post: ')) . $v['title'], $cur);
        if ($asDraft) { header('Location: edit.php?f=' . urlencode($file) . '&msg=draft'); exit; }
        header('Location: index.php?msg=ok'); exit;
    }
} catch (Throwable $e) { $err = $e->getMessage(); }

page_head($isNew ? 'Novo post' : 'Editar post'); ?>
<div class="row"><h1 style="flex:1;margin:0"><?= $isNew ? 'Novo post' : 'Editar post' ?></h1><a href="index.php">← voltar</a></div>
<?php if ($err): ?><p class="msg err"><?= h($err) ?></p><?php endif; ?>
<?php if ($notice): ?><p class="msg"><?= h($notice) ?></p><?php endif; ?>
<?php if (!$isNew && $isDraft): ?><p><span class="tag">rascunho</span> <small>ainda não está no site</small></p><?php endif; ?>
<p class="msg" id="rec" hidden>Há texto não salvo neste navegador (<span id="rect"></span>).
  <button type="button" id="recY">Restaurar</button> <button type="button" class="sec" id="recN">Descartar</button></p>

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
    <button type="submit" name="action" value="publish"><?= $isDraft ? 'Publicar' : 'Salvar e publicar' ?></button>
    <button type="submit" name="action" value="draft" class="sec">Salvar rascunho</button>
    <small>Publicar vai direto para o site. Rascunho só salva no GitHub, sem aparecer no site.</small>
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

// Backup local: guarda o que você digita neste navegador, caso algo dê errado antes de salvar.
const KEY = 'rascunho:' + <?= json_encode($isNew ? 'novo' : $file) ?>;
const FIELDS = ['title','date','slug','excerpt','categories','image','body'].filter(n => $('#' + n));
const CMP = ['title','excerpt','categories','image','body'];
const snap = () => Object.fromEntries(FIELDS.map(n => [n, $('#' + n).value]));
const same = (a, b) => CMP.every(n => (a[n] ?? '') === (b[n] ?? ''));
let held = false;
try {
  const st = JSON.parse(localStorage.getItem(KEY) || 'null');
  if (st && !same(st.v, snap())) {
    held = true; $('#rec').hidden = false; $('#rect').textContent = new Date(st.t).toLocaleString('pt-BR');
    $('#recY').onclick = () => { FIELDS.forEach(n => { if (n !== 'date' || st.v.date) $('#' + n).value = st.v[n] ?? $('#' + n).value; }); $('#rec').hidden = true; held = false; };
    $('#recN').onclick = () => { localStorage.removeItem(KEY); $('#rec').hidden = true; held = false; };
  } else localStorage.removeItem(KEY);
} catch (e) {}
let timer;
$('#f').addEventListener('input', () => {
  clearTimeout(timer);
  timer = setTimeout(() => { if (!held) try { localStorage.setItem(KEY, JSON.stringify({t: Date.now(), v: snap()})); } catch (e) {} }, 1000);
});

$('#tgl').onclick = () => {
  const p = $('#preview'), on = p.style.display !== 'block';
  p.style.display = on ? 'block' : 'none'; $('#body').style.display = on ? 'none' : '';
  $('#tgl').textContent = on ? 'Editar' : 'Pré-visualizar';
  if (on) p.innerHTML = marked.parse($('#body').value);
};
</script></body></html>
