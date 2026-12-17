<?php
// Copie este arquivo para config.php (no servidor) e preencha. NUNCA commite o config.php.
return [
    // Gere com: php -r 'echo password_hash("SUA_SENHA", PASSWORD_DEFAULT), "\n";'
    'password_hash' => '',

    // Token fino do GitHub (Settings > Developer settings > Fine-grained tokens),
    // restrito a este repositório, com permissão "Contents: Read and write".
    'token'  => '',
    'owner'  => 'mapreuss',
    'repo'   => 'site2026',
    'branch' => 'main',

    'author' => 'marta',        // valor do campo "author" nos posts novos
    'max_width' => 1600,        // largura máxima das imagens enviadas (px)
];
