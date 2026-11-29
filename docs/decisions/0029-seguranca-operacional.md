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

## LGPD: direitos do titular e retenção

- **Relatório do titular** (`GET /people/{id}/privacy-export`, permissão `people.manage`, botão "LGPD" em Pessoas):
  - JSON com cadastro, vendas, títulos, notas fiscais, agendamentos e pets;
  - a ficha de saúde entra só se quem gera tem acesso ao prontuário;
  - fica na auditoria.
- **Anonimização** (`POST /people/{id}/anonymize`, com motivo e confirmação; botão "Anonimizar"):
  - apaga nome, documento, contato e endereço da pessoa física e o nome/contato nos agendamentos dela;
  - **também no histórico da auditoria**: os valores antigos/novos daquela pessoa viram `{"redacted": true}`. O
    gatilho da auditoria só permite isso nas linhas da pessoa indicada pela própria anonimização e só nessas colunas;
    data, autor e evento ficam.
  - A própria anonimização não grava os dados antigos (`saveQuietly`) e registra só o id e o motivo.
  - **Fica o que a lei manda guardar**: vendas, títulos e notas fiscais (5 anos) ligados ao registro anonimizado.
  - Não se anonimiza quem tem **prontuário** (guarda de 20 anos, CFM 1.821/2007), empresa (a LGPD protege pessoa
    física) ou o "consumidor final" do PDV.
- **Retenção** (`php artisan erp:retention:purge`, todo dia às 4h; `--dry-run` só conta). Prazos ajustáveis por
  variável de ambiente:

  | Dado | Prazo padrão |
  |---|---|
  | Auditoria | 5 anos (mínimo 1 ano) |
  | Notificações lidas | 180 dias |
  | Avisos de pagamento já processados | 90 dias |
  | Falhas de fila | 30 dias |
  | Nome e telefone de reservas antigas já atendidas | 1 ano |

  - A auditoria continua **só de inclusão**: o gatilho aceita DELETE apenas de linhas anteriores à data de corte
    informada na sessão, e essa data precisa ter pelo menos 1 ano. Registros recentes seguem intocáveis.
  - Documentos fiscais e prontuários **não** passam por aqui.

## Gestão de segredos

- **`php artisan erp:secrets:check`**: diagnóstico sem mostrar valores, com OK, ALERTA ou ERRO; sai com erro se
  houver ERRO, para usar na implantação. Confere:
  - `APP_KEY` de 256 bits;
  - em produção: debug desligado, `APP_URL` https e cookie de sessão seguro;
  - senhas fortes e diferentes (dono do banco × papel da aplicação);
  - a conexão da aplicação sem superusuário nem BYPASSRLS;
  - a senha do backup;
  - o `.env` sem leitura por outros usuários;
  - se os dados criptografados abrem.
- **Rotação da `APP_KEY`**:
  1. gerar a nova chave;
  2. pôr a antiga em `APP_PREVIOUS_KEYS`;
  3. rodar `php artisan erp:secrets:reencrypt`, que regrava os campos cifrados (MFA, certificado/CSC, token do
     Mercado Pago, ficha de saúde) com a nova.
  - O **prontuário** é imutável e não é regravado: a chave antiga **nunca** pode sair de `APP_PREVIOUS_KEYS`
    enquanto houver prontuário cifrado com ela.
- Segredos ficam só no `.env` (permissão 600, fora do git) ou no cofre do provedor na implantação; nunca no banco
  em texto aberto, nunca nos logs.

## Testes de segurança e financeiros

- **`SecurityPolicyTest`** percorre **todas** as rotas da API:
  - Só a lista explícita de rotas públicas funciona sem login (login, recuperação de senha, webhook, agendamento
    online, saúde, marca). As demais respondem 401 sem sessão.
  - Toda rota autenticada exige uma `permission:` (exceto a própria conta e as tabelas fiscais de referência).
  - **Sem IDOR**: um usuário de uma empresa, com todas as permissões e módulos, não lê nem altera registros de outra
    empresa pelo id em nenhum módulo (vendas, compras, títulos, caixa, notas, comandas, pets, pacientes, safras,
    lotes de convênio, pessoas, produtos, filiais, usuários).
  - Uma rota nova esquecida sem proteção quebra o teste.
- **`FinancialIntegrityTest`**: o dinheiro fecha em todo caminho.
  - Parcelas somam o total para vários valores e quantidades, com a sobra na primeira.
  - Caixa: o esperado é a abertura mais o dinheiro e menos o troco; Pix/cartão ficam em aberto até a conciliação;
    o fechamento é sem diferença.
  - Baixas parciais com juros e desconto fecham no título e na conta.
  - O desconto do pedido é rateado nos itens.
  - **Encontrou um erro real (corrigido)**: sem o módulo fiscal, o desconto do pedido não era rateado nos itens, e a
    **devolução reembolsava o preço cheio** (ex.: R$ 30 em vez de R$ 27). Agora o rateio é o mesmo com ou sem módulo
    fiscal; há teste de regressão.
