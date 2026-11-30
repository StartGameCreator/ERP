# Acesso e segurança

## Entrar no sistema

- **Login** com e-mail e senha. Depois de várias tentativas erradas, o acesso é bloqueado por alguns minutos.
- **Verificação em duas etapas (MFA)**: em *Meu perfil*, ative com um aplicativo autenticador (Google Authenticator,
  Microsoft Authenticator…). O sistema entrega 8 **códigos de recuperação** — guarde-os; cada um vale uma vez.
  Um mesmo código do aplicativo não pode ser usado duas vezes.
- **Esqueci a senha**: o e-mail de redefinição sempre responde "se existir, enviamos" (não revela quem tem conta).
- **Convite**: novos usuários recebem um e-mail para criar a própria senha (o convite vence em 7 dias).
- **Aplicativos**: além da tela (cookie de sessão), há login por token para aplicativos e dispositivos (*Meu perfil → dispositivos*).

## Quem vê o quê

```
Plataforma ─ vê tudo
 └ Revendedor ─ vê as próprias empresas (cadastro, assinatura, usuários); não opera os dados internos delas
    └ Empresa ─ vê só os próprios dados, em todas as suas filiais
```

Um registro de outra empresa responde **"não encontrado"** — o sistema não confirma nem que ele existe.

O isolamento tem duas camadas:

1. **Aplicação** — toda consulta é filtrada pela empresa do usuário.
2. **Banco de dados** — o PostgreSQL bloqueia linhas de outras empresas mesmo que a aplicação erre (Row Level
   Security). A aplicação conecta com um usuário restrito do banco (`erp_app`), que não pode desligar essa proteção.

## Papéis e permissões

Papéis padrão (a empresa pode criar os seus em *Papéis*):

| Papel | Para quem | Principais permissões |
|---|---|---|
| Administrador da plataforma | Dono do sistema | Todas |
| Administrador do revendedor | Revendedor | Empresas, filiais, usuários, papéis, marca, planos e cobrança das suas empresas |
| Administrador da empresa | Dono/gestor da empresa | Tudo da empresa, inclusive regras fiscais, emissor de notas e PDV |
| Gerente | Gerência da loja | Cadastros, estoque, vendas, compras, financeiro, emitir notas, PDV (sem alterar regras fiscais nem usuários) |
| Funcionário | Vendedor / caixa | Consultar cadastros e estoque, vender, operar o caixa e o PDV |

Lista de permissões:

| Código | Permite |
|---|---|
| `tenants.view` / `tenants.manage` | Ver / gerenciar empresas |
| `branches.view` / `branches.manage` | Ver / gerenciar filiais |
| `users.view` / `users.manage` · `roles.manage` | Usuários e papéis |
| `audit.view` · `settings.manage` · `brand.manage` | Auditoria, configurações, marca |
| `people.*` · `products.*` | Cadastros (`view` consultar, `manage` alterar e importar) |
| `stock.*` · `sales.*` · `purchases.*` | Estoque, vendas, compras |
| `finance.view` / `finance.manage` · `cash.operate` | Financeiro; abrir e fechar o caixa |
| `fiscal.view` · `fiscal.manage` · `fiscal.issue` | Ver dados fiscais; regras/regime/emissor; emitir notas |
| `pos.sell` | Vender no PDV |
| `billing.view` / `billing.manage` | Própria assinatura; vender planos |

## Módulos do plano

Além da permissão, a empresa precisa ter o **módulo** no plano (`estoque`, `financeiro`, `fiscal`, `pdv`…). O
revendedor só pode incluir módulos que o plano dele permite.

## Auditoria

Toda criação, alteração e exclusão importante fica registrada (quem, quando, valores antes e depois, IP, requisição) em
*Auditoria*. O registro não pode ser alterado nem apagado (proteção no banco). Segredos — senhas, certificado digital,
CSC, XML das notas — **nunca** entram na auditoria.

## Revendedores e marca (White Label)

- Cada revendedor tem **nome, e-mail de suporte, cores, logotipo, favicon** e pode ter **domínio próprio** (verificado
  por registro TXT no DNS). Quem acessa pelo domínio do revendedor vê a marca dele.
- Cores com contraste mínimo garantido (4,5:1); imagens PNG/JPG/WebP até 1 MB (SVG não é aceito por segurança).
- A marca é só visual: não muda permissões nem regras.

## Limites

Revendedor: número máximo de empresas. Empresa: máximo de usuários e de filiais. Ao atingir o limite, a criação é
recusada com a mensagem do limite.

## Segredos e dados sensíveis

| Dado | Como é guardado |
|---|---|
| Senhas de usuário | Hash (irreversível) |
| Certificado A1, senha do certificado, CSC | Criptografados com a chave da aplicação (`APP_KEY`); nunca saem pela API |
| Códigos de recuperação do MFA | Hash |
| `.env` (senhas do banco, chaves) | Fora do Git |

Logs: `storage/logs` — `app` (14 dias), `security` (90 dias: falhas de login, bloqueios, MFA, acessos negados),
`audit` (365 dias).

Decisões técnicas: [ADR 0002](../decisions/0002-auth-spa-e-apps.md), [ADR 0005](../decisions/0005-multi-tenancy.md).
