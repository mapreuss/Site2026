<?php
require __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');

function fail(string $m, int $c = 400): never { http_response_code($c); echo json_encode(['error' => $m]); exit; }

if (empty($_SESSION['ok'])) fail('Não autenticado.', 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') fail('Método inválido.', 405);
check_csrf();
ini_set('memory_limit', '512M');

$up = $_FILES['image'] ?? null;
if (!$up || $up['error'] !== UPLOAD_ERR_OK) {
    fail($up && $up['error'] === UPLOAD_ERR_INI_SIZE ? 'Arquivo maior que o limite do PHP (upload_max_filesize).' : 'Falha no upload.');
}
$info = @getimagesize($up['tmp_name']);
$types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'];
if (!$info || !isset($types[$info[2]])) fail('Formato não suportado (use JPG, PNG, WebP ou GIF).');
$type = $info[2]; $ext = $types[$type];

$data = file_get_contents($up['tmp_name']);

if ($type !== IMAGETYPE_GIF) { // GIF passa direto para não perder animação
    $img = match ($type) {
        IMAGETYPE_JPEG => imagecreatefromjpeg($up['tmp_name']),
        IMAGETYPE_PNG  => imagecreatefrompng($up['tmp_name']),
        IMAGETYPE_WEBP => imagecreatefromwebp($up['tmp_name']),
    };
    if (!$img) fail('Não consegui ler a imagem.');

    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) { // corrige rotação de fotos de celular
        $o = @exif_read_data($up['tmp_name'])['Orientation'] ?? 1;
        $deg = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($deg) $img = imagerotate($img, $deg, 0);
    }
    $max = (int)($cfg['max_width'] ?? 1600);
    if (imagesx($img) > $max) $img = imagescale($img, $max, -1, IMG_BICUBIC);

    ob_start();
    match ($type) {
        IMAGETYPE_JPEG => imagejpeg($img, null, 85), // re-encode também remove EXIF (GPS etc.)
        IMAGETYPE_PNG  => (function () use ($img) { imagealphablending($img, false); imagesavealpha($img, true); imagepng($img, null, 6); })(),
        IMAGETYPE_WEBP => imagewebp($img, null, 85),
    };
    $data = ob_get_clean();
}

$base = slugify(pathinfo($up['name'], PATHINFO_FILENAME));
$dir  = 'src/uploads/' . date('Y/m');
$name = "$base.$ext";
try {
    if (gh_get("$dir/$name")) $name = $base . '-' . bin2hex(random_bytes(2)) . ".$ext";
    gh_put("$dir/$name", $data, "Imagem: $name");
} catch (Throwable $e) { fail($e->getMessage(), 502); }

echo json_encode(['path' => '/uploads/' . date('Y/m') . "/$name"]);
