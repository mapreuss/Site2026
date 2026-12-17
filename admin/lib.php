<?php
declare(strict_types=1);

session_name('blog_admin');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Strict',
    'secure'   => !empty($_SERVER['HTTPS']),
]);
session_start();
date_default_timezone_set('America/Sao_Paulo');

$cfg = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : null;
if (!$cfg) { http_response_code(500); exit('Crie o admin/config.php a partir do config.example.php'); }

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/* ---------- Login ----------
 * Cookie assinado (HMAC) válido por 30 dias. Não depende dos arquivos de sessão do PHP,
 * que a hospedagem apaga após ~24 min sem requisições (inclusive enquanto você escreve). */

const AUTH_COOKIE = 'blog_auth';
const AUTH_DAYS   = 30;

function auth_key(): string { global $cfg; return hash('sha256', ($cfg['password_hash'] ?? '') . '|' . ($cfg['token'] ?? '')); }
function auth_cookie_opts(int $exp): array {
    return ['expires' => $exp, 'path' => rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/admin/x'), '/') . '/',
            'httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS'])];
}
/** Expiração do login atual, ou null se não há login válido. */
function auth_exp(): ?int {
    if (!preg_match('/^(\d{10})\.([a-f0-9]{64})$/', (string)($_COOKIE[AUTH_COOKIE] ?? ''), $m)) return null;
    if ((int)$m[1] < time() || !hash_equals(hash_hmac('sha256', $m[1], auth_key()), $m[2])) return null;
    return (int)$m[1];
}
function is_logged(): bool { return auth_exp() !== null; }
function login_set(): void {
    $exp = time() + AUTH_DAYS * 86400;
    $val = $exp . '.' . hash_hmac('sha256', (string)$exp, auth_key());
    setcookie(AUTH_COOKIE, $val, auth_cookie_opts($exp));
    $_COOKIE[AUTH_COOKIE] = $val;
}
function login_clear(): void {
    setcookie(AUTH_COOKIE, '', auth_cookie_opts(1));
    unset($_COOKIE[AUTH_COOKIE]);
}

/** Logado: token fixo derivado do login (não expira com a sessão). Deslogado: token da sessão (só p/ a tela de senha). */
function csrf(): string {
    $e = auth_exp();
    if ($e !== null) return hash_hmac('sha256', 'csrf|' . $e, auth_key());
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
}
function check_csrf(): void {
    $t = $_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '';
    if (!hash_equals(csrf(), (string)$t)) { http_response_code(400); exit('Sessão expirada. Recarregue a página.'); }
}
function require_login(): void {
    if (!is_logged()) { header('Location: index.php'); exit; }
}

/* ---------- GitHub (Contents API) ---------- */

function gh(string $method, string $path, ?array $body = null): array {
    global $cfg;
    $url = "https://api.github.com/repos/{$cfg['owner']}/{$cfg['repo']}/contents/" . $path;
    if ($method === 'GET') $url .= '?ref=' . rawurlencode($cfg['branch']);
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 90,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $cfg['token'],
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: blog-admin',
            'Content-Type: application/json',
        ],
    ];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    if ($res === false) throw new RuntimeException('Falha de rede: ' . curl_error($ch));
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $data = json_decode($res, true);
    if (!is_array($data)) $data = [];
    if ($code >= 400) throw new RuntimeException(($data['message'] ?? 'Erro do GitHub') . " (HTTP $code)", $code);
    return $data;
}

/** Busca vários arquivos em paralelo. Retorna caminho => conteúdo (ou null se falhou). */
function gh_get_many(array $paths): array {
    global $cfg;
    $mh = curl_multi_init();
    curl_multi_setopt($mh, CURLMOPT_MAX_HOST_CONNECTIONS, 10);
    $hs = [];
    foreach ($paths as $p) {
        $ch = curl_init("https://api.github.com/repos/{$cfg['owner']}/{$cfg['repo']}/contents/$p?ref=" . rawurlencode($cfg['branch']));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $cfg['token'],
                'Accept: application/vnd.github.raw+json',
                'X-GitHub-Api-Version: 2022-11-28',
                'User-Agent: blog-admin',
            ],
        ]);
        curl_multi_add_handle($mh, $ch);
        $hs[$p] = $ch;
    }
    do {
        $st = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $p => $ch) {
        $out[$p] = curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200 ? (string)curl_multi_getcontent($ch) : null;
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

/** Retorna ['sha'=>..., 'content'=>...] ou null se não existir. */
function gh_get(string $path): ?array {
    try {
        $d = gh('GET', $path);
    } catch (RuntimeException $e) {
        if ($e->getCode() === 404) return null;
        throw $e;
    }
    return ['sha' => $d['sha'], 'content' => base64_decode(str_replace("\n", '', $d['content'] ?? ''))];
}

function gh_put(string $path, string $content, string $message, ?string $sha = null): void {
    global $cfg;
    $b = ['message' => $message, 'content' => base64_encode($content), 'branch' => $cfg['branch']];
    if ($sha) $b['sha'] = $sha;
    gh('PUT', $path, $b);
}

function gh_delete(string $path, string $sha, string $message): void {
    global $cfg;
    gh('DELETE', $path, ['message' => $message, 'sha' => $sha, 'branch' => $cfg['branch']]);
}

/* ---------- Posts: front matter ---------- */

function valid_name(string $n): bool {
    return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.md$/', $n) && !str_contains($n, '..');
}

/** Separa o front matter em blocos por chave (preserva campos desconhecidos) e o corpo. */
function split_post(string $raw): array {
    $raw = str_replace("\r\n", "\n", $raw);
    if (!preg_match('/\A---\n(.*?)\n---[ \t]*\n?(.*)\z/s', $raw, $m)) return [[], $raw];
    $blocks = []; $cur = null;
    foreach (explode("\n", $m[1]) as $line) {
        if (preg_match('/^([A-Za-z_][\w-]*):/', $line, $k)) { $cur = $k[1]; $blocks[$cur] = $line; }
        elseif ($cur !== null) $blocks[$cur] .= "\n" . $line;
    }
    return [$blocks, ltrim($m[2], "\n")];
}

function fm_scalar(?string $block): string {
    if ($block === null) return '';
    $v = trim(preg_replace('/^[^:]+:/', '', $block, 1));
    if (preg_match("/^'(.*)'$/s", $v, $m)) return str_replace("''", "'", $m[1]);
    if (preg_match('/^"(.*)"$/s', $v, $m)) return (string)(json_decode($v) ?? $m[1]);
    return $v;
}

function fm_list(?string $block): array {
    if ($block === null) return [];
    $out = [];
    foreach (explode("\n", $block) as $l) {
        if (preg_match('/^\s*-\s*(.+)$/', $l, $m)) $out[] = fm_scalar('x: ' . $m[1]);
    }
    return $out;
}

function yq(string $s): string { return "'" . str_replace("'", "''", preg_replace('/\s+/', ' ', trim($s))) . "'"; }

/** $set: chave => string | array | bool | ''(remove). true vira `chave: true`; false remove. Mantém os demais blocos como estavam. */
function build_post(array $blocks, array $set, string $body): string {
    foreach ($set as $k => $v) {
        if ($v === '' || $v === [] || $v === null || $v === false) { unset($blocks[$k]); continue; }
        if ($v === true) { $blocks[$k] = "$k: true"; continue; }
        $blocks[$k] = is_array($v)
            ? "$k:\n" . implode("\n", array_map(fn($i) => '    - ' . yq($i), $v))
            : "$k: " . yq($v);
    }
    $body = rtrim(str_replace("\r\n", "\n", $body));
    return "---\n" . implode("\n", $blocks) . "\n---\n\n" . $body . "\n";
}

function slugify(string $s): string {
    $s = mb_strtolower($s, 'UTF-8');
    $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','ä'=>'a','é'=>'e','è'=>'e','ê'=>'e','ë'=>'e',
        'í'=>'i','ì'=>'i','î'=>'i','ï'=>'i','ó'=>'o','ò'=>'o','ô'=>'o','õ'=>'o','ö'=>'o',
        'ú'=>'u','ù'=>'u','û'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n','ý'=>'y']);
    $s = trim(preg_replace('/[^a-z0-9]+/', '-', $s), '-');
    return $s !== '' ? $s : 'post';
}

function iso_date(string $input, string $original): string {
    if ($original !== '' && substr($original, 0, 16) === $input) return $original; // não mexe se não mudou
    $d = DateTime::createFromFormat('Y-m-d\TH:i', $input);
    return ($d ?: new DateTime())->format('c');
}

/* ---------- Layout ---------- */

function page_head(string $title): void { ?>
<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title><?= h($title) ?> · Admin</title>
<style>
 :root{color-scheme:light dark;--bd:#8885;--ac:#c2185b}
 body{font:16px/1.5 system-ui,sans-serif;max-width:860px;margin:0 auto;padding:1rem}
 h1{font-size:1.4rem} a{color:var(--ac)}
 label{display:block;font-weight:600;margin:1rem 0 .25rem}
 input[type=text],input[type=datetime-local],input[type=password],textarea{width:100%;box-sizing:border-box;padding:.55rem;border:1px solid var(--bd);border-radius:6px;font:inherit;background:transparent;color:inherit}
 textarea{min-height:420px;font-family:ui-monospace,monospace;font-size:.95rem}
 button,.btn{padding:.55rem 1rem;border:0;border-radius:6px;background:var(--ac);color:#fff;font:inherit;cursor:pointer;text-decoration:none;display:inline-block}
 button.sec{background:#888}.danger{background:#b00020}
 .row{display:flex;gap:.5rem;flex-wrap:wrap;align-items:center;margin:.5rem 0}
 .msg{padding:.6rem 1rem;border-radius:6px;background:#2e7d3233;margin:1rem 0}.err{background:#b0002033}
 .tag{font-size:.75rem;padding:.1rem .5rem;border-radius:99px;background:#f9a82533;border:1px solid #f9a825}
 ul.posts{list-style:none;padding:0}ul.posts li{padding:.5rem 0;border-bottom:1px solid var(--bd);display:flex;gap:1rem}
 ul.posts time{color:#888;font-variant-numeric:tabular-nums}
 #preview{border:1px solid var(--bd);border-radius:6px;padding:1rem;display:none}#preview img{max-width:100%}
 small{color:#888}
</style></head><body>
<?php }
