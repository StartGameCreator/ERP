# Checklist de implementação (histórico — a fonte atual é docs/CHECKLIST-MESTRE.md)
## Fase 1 – Ambiente: [x] concluída (23/23)
## Fase 2A – Back-end: [x] concluída (34 testes passando)
## Fase 2B – Front-end
- [ ] Validado no servidor (`npm run build` e `npm test` verdes) ← preencher após rodar
- [x] React + TS strict + Vite + Router + TanStack Query + RHF + Zod + Zustand + Tailwind + Lucide
- [x] Tokens de design (docs/design-tokens.md), tema claro/escuro persistente
- [x] Telas: login (com MFA), recuperar/redefinir senha, e-mail verificado, dashboard, perfil, configurações, auditoria
- [x] Componentes: AppShell, Sidebar, Topbar, Breadcrumbs, PageHeader, DashboardCard, DataTable, SearchInput, FilterPanel, FormField, Modal, Drawer, Dropdown, Toast, ConfirmationDialog, Loading/Empty/ErrorState
- [x] Testes: validação, cliente HTTP, rotas protegidas/permissões, login, tema, layout responsivo (contrato de classes), tabela, diálogo
- [ ] Pendente: teste visual/responsivo em navegador real; tradução de mensagens do back-end
