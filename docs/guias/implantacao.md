# Guia de implantação (produção)

Roteiro para publicar o ERP num servidor. O que depende de decisões ou recursos externos (servidor, domínio,
certificado A1, conta do Mercado Pago, e-mail) está marcado com **[externo]**. Ver também a Fase 20 no
`docs/CHECKLIST-MESTRE.md`.

## Arquitetura

```
Internet ──HTTPS──> nginx ─┬─ /            → frontend/dist (SPA + PWAs, arquivos estáticos)
                           ├─ /api, /sanctum → php-fpm 8.4 (Laravel, public/index.php)
                           └─ /storage     → storage/app/public (logotipos)
php-fpm ─> PostgreSQL 17 (aplicação conecta como papel restrito, com RLS)
        ─> Redis (cache, sessão, fila)
Worker da fila (systemd/supervisor): php artisan queue:work --queue=fiscal,default
Agendador (cron, a cada minuto):    php artisan schedule:run
```

Tamanho inicial sugerido: 2 vCPU e 4 GB de RAM para aplicação e banco juntos, até algumas dezenas de empresas.
Separe o banco quando crescer.

## Servidor

1. **[externo]** Servidor Linux (Debian 12/13 ou Ubuntu 24.04) com domínio apontado.
2. Pacotes:
   - nginx;
   - PHP 8.4 com php-fpm e as extensões `pgsql`, `intl`, `bcmath`, `gd`, `soap`, `zip`, `redis`, `opcache`;
   - Composer 2;
   - Node 24 (só para o build);
   - PostgreSQL 17 e **postgresql-client-17** (o backup usa o `pg_dump`);
   - Redis;
   - `openssl` e `certbot`.
3. Usuário de sistema próprio (ex.: `erp`); código em `/srv/erp`; `.env` com **permissão 600**.

## Publicação com Docker (recomendada)

Servidor só com Docker: a imagem já traz nginx, PHP, front-end compilado, fila e agendador; o Caddy emite e renova o
certificado HTTPS sozinho (portas 80 e 443 livres e o DNS do domínio apontando para o servidor).

```bash
cd /srv/erp                                   # código (git clone ou git archive)
cp .env.production.example .env && chmod 600 .env
# preencha: APP_KEY (base64:$(openssl rand -base64 32)), senhas (openssl rand -hex 24), APP_URL/FRONTEND_URL,
# SESSION_DOMAIN, SANCTUM_STATEFUL_DOMAINS, DB_HOST=postgres, REDIS_HOST=redis e ERP_DOMAINS=erp.seudominio.com.br
C="docker compose --env-file .env -f docker-compose.production.yml -f docker-compose.proxy.yml"
$C build app
$C --profile migrate run --rm migrate          # migrations, papéis/permissões e papel restrito (RLS)
$C up -d app queue scheduler caddy
$C exec app php artisan erp:create-admin admin@empresa.com --name="Administrador"
$C exec -e HOME=/tmp app php artisan erp:secrets:check
```

Atualização: copie o código novo, `$C build app`, `$C --profile migrate run --rm migrate` e `$C up -d`.
Para outro domínio (ex.: o da sua marca), acrescente-o em `ERP_DOMAINS` (separado por vírgula e espaço), em
`SANCTUM_STATEFUL_DOMAINS` e rode `$C up -d caddy`.

## Primeira publicação (sem Docker)

```bash
cd /srv/erp
git clone <repositório> . && git checkout <tag-ou-branch-de-release>
composer install --no-dev --optimize-autoloader
cp .env.production.example .env   # ou crie a partir da lista abaixo
php artisan key:generate --force
php artisan migrate --database=pgsql_owner --force
php artisan db:seed --database=pgsql_owner --class=RolesAndPermissionsSeeder --force
php artisan erp:db:app-role                # cria/atualiza o papel restrito (RLS) com DB_APP_PASSWORD
php artisan storage:link
php artisan config:cache && php artisan route:cache && php artisan event:cache
(cd frontend && npm ci && npm run build)   # gera frontend/dist (inclui sw.js, precache.json e os manifestos dos apps)
php artisan erp:create-admin admin@empresa.com --name="Administrador"
php artisan erp:secrets:check              # precisa terminar com "Nenhum erro."
```

### Variáveis de ambiente essenciais (`.env`)

| Variável | Valor em produção |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false` |
| `APP_URL` / `FRONTEND_URL` | `https://erp.seudominio.com.br` |
| `APP_KEY` | gerada uma vez; **guarde uma cópia fora do servidor** (sem ela backups e dados cifrados não abrem) |
| `DB_*` | dono das tabelas (só migrations); `DB_APP_USERNAME`/`DB_APP_PASSWORD`: papel restrito usado pela aplicação |
| `SESSION_DRIVER` / `SESSION_SECURE_COOKIE` / `SESSION_DOMAIN` | `redis` / `true` / domínio |
| `SANCTUM_STATEFUL_DOMAINS` | domínio do front-end (e dos revendedores) |
| `QUEUE_CONNECTION` / `CACHE_STORE` | `redis` |
| `MAIL_*` | **[externo]** SMTP com SPF/DKIM no domínio do remetente |
| `BACKUP_ENABLED` / `BACKUP_PASSPHRASE` / `BACKUP_DIR` / `BACKUP_KEEP_DAYS` | `true` / senha de 16+ caracteres guardada fora / pasta / dias |
| `RETENTION_*` | opcional (prazos da ADR 0029) |
| `BRAND_URL_SCHEME` | `https` |
| `TRUSTED_PROXIES` | `*` quando a aplicação só é acessível pelo proxy/balanceador com TLS (senão, links e cookies saem como http) |
| `FRONTEND_INDEX` | opcional: caminho do `frontend/dist/index.html` (padrão já aponta para ele) |

## nginx

```nginx
server {
    listen 443 ssl http2;
    server_name erp.seudominio.com.br;
    ssl_certificate     /etc/letsencrypt/live/erp.seudominio.com.br/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/erp.seudominio.com.br/privkey.pem;

    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;
    client_max_body_size 20m;   # XML de NF-e, certificados, planilhas

    root /srv/erp/frontend/dist;

    location ~ ^/(api|sanctum)/ {
        root /srv/erp/public;
        try_files $uri /index.php?$query_string;
    }
    location = /index.php {
        root /srv/erp/public;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /srv/erp/public/index.php;
    }
    location /storage/ { alias /srv/erp/storage/app/public/; }

    # Marketing/SEO (ADR 0031): página inicial com meta tags de verificação, robots, sitemap e arquivos do Google/Bing.
    location ~ "^/(robots\.txt|sitemap\.xml|BingSiteAuth\.xml|google[a-f0-9]{16}\.html)?$" {
        root /srv/erp/public;
        try_files /nonexistent /index.php?$query_string;
    }

    # Service worker e lista de arquivos: sempre buscar a versão nova (o resto tem hash no nome).
    location = /sw.js          { add_header Cache-Control "no-cache"; try_files $uri =404; }
    location = /precache.json  { add_header Cache-Control "no-cache"; try_files $uri =404; }
    location /assets/ { add_header Cache-Control "public, max-age=31536000, immutable"; try_files $uri =404; }

    # SPA: qualquer outra rota (ex.: /caixa, /garcom, /agendar/…) entrega o index.html.
    location / { try_files $uri /index.html; }
}
server { listen 80; server_name erp.seudominio.com.br; return 301 https://$host$request_uri; }
```

- **Domínios dos revendedores** (marca própria) **[externo]**:
  - cada domínio verificado (DNS TXT, Fase 4) precisa de certificado;
  - use um `server_name` por domínio com o certbot, ou um proxy com TLS automático sob demanda;
  - inclua os domínios em `SANCTUM_STATEFUL_DOMAINS`.

## Processos permanentes

`/etc/systemd/system/erp-queue.service`:

```ini
[Service]
User=erp
WorkingDirectory=/srv/erp
ExecStart=/usr/bin/php artisan queue:work --queue=fiscal,default --sleep=1 --tries=3 --max-time=3600
Restart=always
```

Agendador (`crontab -u erp -e`):

```
* * * * * cd /srv/erp && php artisan schedule:run >> /dev/null 2>&1
```

O agendador roda transmissão fiscal, consulta de pagamentos, lembretes, verificação de domínios, cobrança, backup e
retenção.

## Atualizações (cada nova versão)

```bash
php artisan down --render="errors::503"
git pull && composer install --no-dev --optimize-autoloader
php artisan migrate --database=pgsql_owner --force
php artisan db:seed --database=pgsql_owner --class=RolesAndPermissionsSeeder --force
php artisan erp:db:app-role
php artisan config:cache && php artisan route:cache && php artisan event:cache
(cd frontend && npm ci && npm run build)
sudo systemctl restart erp-queue php8.4-fpm
php artisan up
```

- Antes de atualizar, rode `php artisan erp:backup`.
- O service worker dos apps pega a versão nova na próxima abertura com internet.

## Backup e recuperação

- **Diário**: `erp:backup` (ADR 0029), criptografado.
- **[externo]** Copie a pasta de backups para **fora do servidor** (outro provedor, armazenamento de objetos, com
  versionamento). Ex.: `rclone sync /srv/erp/storage/backups remoto:erp-backups` no cron, depois do backup.
- **Teste a restauração todo mês** com `scripts/backup-restaurar.sh ARQUIVO erp_restauracao_teste`: restaura num
  banco novo, sem tocar no de produção.
- Guarde fora do servidor: `APP_KEY` (e as anteriores, `APP_PREVIOUS_KEYS`) e `BACKUP_PASSPHRASE`.

## Monitoramento

- `GET /api/v1/health` (sem login), para o monitor de disponibilidade.
- Logs em `storage/logs/laravel.log` (com rotação diária). Erros de backup e de transmissão fiscal ficam registrados.
- Fila: `php artisan queue:failed` (as falhas são limpas pela retenção após 30 dias).

## Integrações que dependem de credenciais **[externo]**

| Integração | O que falta | Onde configurar |
|---|---|---|
| NF-e / NFC-e (SEFAZ) | certificado **A1** válido de cada empresa e **CSC** (NFC-e); homologação antes de produção | Fiscal → Emissor |
| NFS-e (padrão nacional) | o mesmo A1; adesão do município | Fiscal → Emissor |
| Mercado Pago (Pix, cobranças, Point) | access token e segredo do webhook de cada empresa; URL `https://…/api/v1/webhooks/payments/mercadopago/{conta}` | Pagamentos → Conta |
| E-mail | SMTP com SPF/DKIM | `.env` (`MAIL_*`) |
| Domínios de revendedor | DNS + certificado TLS | Revendedores → Marca e domínio |

## Lista de verificação da publicação

- [ ] `php artisan erp:secrets:check` sem erros.
- [ ] HTTPS com redirecionamento; cookies seguros.
- [ ] A aplicação conecta como papel restrito (o check confere: sem superusuário nem BYPASSRLS).
- [ ] Worker da fila e cron ativos (o `schedule:list` mostra as tarefas).
- [ ] Backup diário funcionando, **cópia fora do servidor** e uma restauração de teste feita.
- [ ] Administrador da plataforma criado com MFA ligado.
- [ ] `/caixa` aberto uma vez com internet em cada caixa que vai operar off-line.
