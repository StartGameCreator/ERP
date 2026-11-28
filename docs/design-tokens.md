# Design tokens (Fase 2B)

Definidos em `frontend/src/index.css`. Inspirados no Fluent Design (Windows 11), sem usar identidade da Microsoft.

| Grupo | Tokens |
|---|---|
| Cores semânticas | canvas, surface, surface-2, line, fg, muted, accent(+hover/fg/soft), danger, success, warning (+soft) |
| Tipografia | `--font-sans` (Segoe UI Variable → system-ui). Escala: classes `text-*` do Tailwind |
| Espaçamento | Escala padrão do Tailwind (múltiplos de 4px) |
| Raios | `rounded-ctl` 4px · `rounded-card` 8px · `rounded-flyout` 12px |
| Elevação | `shadow-card` (1) · `shadow-flyout` (2) · `shadow-dialog` (3) |
| Transições | `ease-fluent` (cubic-bezier .16,1,.3,1), 150–200 ms; respeita `prefers-reduced-motion` |
| Breakpoints | Tailwind: sm 640 · md 768 · lg 1024 (menu lateral fixo) · xl 1280 |
| Temas | `<html data-theme="light|dark">`; escolha salva em localStorage e no perfil (API) |

White Label (Fase 4): cada revendedor sobrescreve `--accent`, `--accent-hover`, `--accent-fg`, `--accent-soft` mantendo contraste AA.
