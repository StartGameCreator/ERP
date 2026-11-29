# 0029 — Segurança operacional: backup, LGPD/retenção e segredos (transversais)

Data: 29/11/2026 · Situação: aceita

## Backup

- **`php artisan erp:backup`**, agendado todo dia às 3h de Brasília quando `BACKUP_ENABLED=true`. Gera:
  - o banco, via `pg_dump` em formato custom, como dono das tabelas: inclui políticas RLS, funções e gatilhos;
  - os **arquivos enviados** (`storage/app`: logotipos, certificados, XMLs);
  - um `manifest.json` (data, banco, lote de migrations).
- Tudo num pacote **criptografado** (`openssl enc -aes-256-cbc -pbkdf2 -iter 200000`) com a senha
  `BACKUP_PASSPHRASE` (16+ caracteres; sem ela o comando não grava nada).
  - A senha vai por variável de ambiente, nunca na linha de comando.
  - Ao lado fica o SHA-256 do arquivo.
- **Retenção**: apaga apenas os próprios arquivos (`erp-backup-*.tar.enc`) com mais de `BACKUP_KEEP_DAYS` dias
  (padrão 14); nada mais da pasta é tocado.
- Falha em qualquer etapa interrompe o backup, registra no log e não deixa arquivos temporários.
- **Cópia para fora do servidor** (outro provedor, objeto/S3) é obrigatória em produção e fica na implantação
  (Fase 20): depende do destino escolhido.
- **Docker (desenvolvimento)**: `scripts/backup-docker.sh` faz o mesmo usando o `pg_dump` do contêiner do banco.
- **Restauração** (`scripts/backup-restaurar.sh ARQUIVO BANCO_NOVO [--docker]`):
  - confere o checksum e restaura **num banco novo**;
  - recusa banco com tabelas, salvo `--sobrescrever`, que apaga o conteúdo;
  - os arquivos vão para `restaurado/`, para conferência;
  - o banco restaurado precisa da **mesma `APP_KEY`** para ler os campos criptografados.
- **Testado de verdade**: backup do ambiente Docker restaurado num banco novo, com o mesmo número de tabelas e
  migrations; senha errada não abre.
