# Ambiente de desenvolvimento

- SO alvo: Debian 13 (Trixie)
- PHP 8.4 (repositório oficial Debian), Composer 2, Laravel 13
- Node.js LTS + npm, Vite, React, TypeScript
- Docker: PostgreSQL 17, Redis, RabbitMQ
- Nginx instalado; vhost fica para a fase de implantação (em dev: `php artisan serve` + Vite)

## Decisões
- Sem repositórios de terceiros por padrão. Se o Node do Debian for antigo demais para o Vite, o script 01 apresenta as opções (NodeSource ou nvm) e NÃO instala sozinho.
- Docker ausente: o script 01 só orienta (docker.io do Debian ou repositório oficial Docker) e aguarda decisão.
- SPA: Sanctum em modo cookie (stateful); Vite com proxy de /api e /sanctum para o Laravel (mesma origem em dev).
- Banco: PostgreSQL (nunca SQLite).
