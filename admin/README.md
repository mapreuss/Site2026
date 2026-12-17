# Admin do blog (PHP, sem banco)

Painel para escrever posts e subir imagens. Ele não guarda nada no servidor:
cada post/imagem vira um commit no GitHub (`src/blog/*.md`, `src/uploads/AAAA/MM/*`),
e o workflow `deploy.yaml` reconstrói o site e envia por FTP (≈1–2 min).

## Instalação (uma vez)

1. **Token do GitHub**: Settings → Developer settings → Fine-grained tokens →
   só o repositório `site2026`, permissão **Contents: Read and write**.
2. **Hash da senha**:
   ```bash
   php -r 'echo password_hash("SUA_SENHA", PASSWORD_DEFAULT), "\n";'
   ```
3. Publique o site (push na `main`) para a pasta `admin/` chegar em `public_html/admin/`.
4. No servidor, copie `admin/config.example.php` para `admin/config.php` (via FTP/gerenciador de
   arquivos) e preencha `password_hash` e `token`. Esse arquivo **não** está no git e o deploy
   não o apaga.
5. Acesse `https://seu-site/admin/`. Use HTTPS.

## Requisitos do PHP
PHP 8.1+ com `curl`, `gd` e `mbstring` (`exif` é opcional, corrige a rotação de fotos de celular).
Para fotos grandes, confira `upload_max_filesize` / `post_max_size` (8M+ é o ideal).

## Como funciona
- **Novo post**: cria `src/blog/AAAA-MM-DD-slug.md` com `permalink: /AAAA/MM/DD/slug/`.
- **Editar**: preserva os campos do front matter que o painel não conhece (id, guid, etc.).
  Se o post mudou no GitHub depois que você abriu, o painel avisa em vez de sobrescrever.
- **Imagens**: redimensionadas para no máx. 1600px e recodificadas (remove EXIF/GPS);
  GIFs sobem como estão. Só aparecem no site depois do deploy.
- **Segurança**: senha com hash, sessão com cookie HttpOnly/SameSite, token CSRF,
  `config.php` bloqueado por `.htaccess` (Apache). Em nginx, bloqueie `admin/config.php` no servidor.
