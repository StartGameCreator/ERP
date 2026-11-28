# Fundação (Fase 2A)
Módulos em `app/Modules`: Shared (envelope, erros, request-id, permissão), Audit (log imutável), Tenants (resellers, tenants, branches, domains, brands), Identity (auth, MFA, perfil, papéis).
- Login SPA: cookie Sanctum (`/sanctum/csrf-cookie` + `/api/v1/auth/login`). Apps: `/auth/token`.
- MFA: TOTP + 8 códigos de recuperação (hash sha256) + bloqueio de reuso de código.
- Auditoria: trait `Auditable` nos modelos; `audit_logs` append-only (trigger PostgreSQL).
- Permissões: `->middleware('permission:codigo')`; administrador da plataforma passa em tudo.
- Limitações conhecidas: sem tradução pt-BR das mensagens de validação; sessões de navegador não são listadas (só tokens de app); RLS e escopo automático por tenant ficam na Fase 3.
