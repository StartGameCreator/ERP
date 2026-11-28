# ERP SaaS White Label Multivertical

Plataforma SaaS multiempresa, multirrevendedor e multimarcas.

## Stack
Laravel 13 (API) · PHP 8.4 · PostgreSQL 17 · Redis · RabbitMQ · React + TypeScript + Vite · React Native · Nginx · Docker

## Estrutura
| Pasta | Conteúdo |
|---|---|
| backend/ | API Laravel |
| frontend/ | SPA React + TS + Vite |
| mobile/, apps/* | Aplicativos (fases futuras) |
| infrastructure/ | Docker e infra |
| docs/ | Arquitetura, banco, API, segurança, decisões |
| scripts/ | Instalação e validação do ambiente |

## Ambiente local (Fase 1)
Execute na ordem, a partir da pasta do pacote:
1. `bash scripts/01-instalar-pacotes.sh` – instala o que faltar (pede confirmação)
2. `bash scripts/02-criar-projeto.sh` – cria /opt/projetos/erp-white-label, Laravel, React e sobe o Docker
3. `bash scripts/03-validar.sh` – valida tudo e gera o relatório

Detalhes em `docs/architecture/ambiente.md` e `infrastructure/README.md`.

## Regras
Sem segredos no Git. Sem dados ou integrações simulados. Módulos só são concluídos com testes.

## Iniciar / parar
- Linux/WSL: `bash scripts/iniciar.sh` · `bash scripts/parar.sh`
- Windows: dois cliques em `iniciar.bat` / `parar.bat` (usam o WSL)

| Serviço | Endereço |
|---|---|
| API Laravel | http://localhost:8001 |
| Frontend (Vite) | http://localhost:5173 |
| RabbitMQ painel | http://localhost:15672 |
