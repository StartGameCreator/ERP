# 0031 — Marketing e rastreamento (Search Console, Analytics, pixels)

Data: 30/11/2026 · Situação: aceita

## Contexto

O usuário pediu Google Search Console, Google Analytics, Meta Pixel, TikTok, Google, Microsoft "e tudo mais" no
painel. Num ERP com dados de clientes, vendas e saúde, isso exige decidir **onde** as ferramentas rodam e **com que
consentimento**. As decisões abaixo foram tomadas por mim, conforme a autonomia combinada.

## Decisões

- **Só nas páginas públicas, nunca no sistema logado.**
  - As ferramentas rodam no login, na recuperação de senha, no convite e no **agendamento online**.
  - As telas internas têm dados pessoais e de negócio: enviá-los a Google, Meta etc. violaria a LGPD e pesaria no
    sistema.
  - Depois do login, se alguma ferramenta foi carregada, a entrada no sistema é feita com **recarregamento completo
    da página**, para nenhuma delas continuar ativa (o Clarity grava sessões e o pixel da Meta segue a navegação).
- **Três níveis, cada um com a sua configuração** (tabela `marketing_settings`, com RLS):

  | Nível | Onde vale |
  |---|---|
  | Plataforma | páginas públicas do domínio da plataforma |
  | Revendedor | páginas públicas do domínio da marca dele |
  | Empresa | **a página de agendamento online dela**; o agendamento é a conversão |

  - Na página de agendamento só carregam as ferramentas da empresa dona da página; nas outras páginas, as do dono do
    domínio. Uma não herda a outra.
- **Ferramentas suportadas** (só o **ID**, validado pelo formato; nunca script livre, o que evita XSS e tags
  maliciosas):

  | Categoria | Ferramentas |
  |---|---|
  | Estatística | Google Analytics 4 e Microsoft Clarity |
  | Marketing | Google Tag Manager, Google Ads (conta + rótulo da conversão), Meta Pixel, TikTok Pixel, Microsoft Advertising (UET), LinkedIn Insight e Pinterest |

  - Scripts carregados com os snippets oficiais, só depois do consentimento.
- **Consentimento (LGPD)**:
  - banner com "Aceitar todos", "Só os necessários" e "Personalizar" (estatística × marketing), mais o link da
    política de privacidade configurada;
  - **nada carrega antes da escolha**;
  - Google com **Consent Mode v2** (padrão negado; liberado por categoria);
  - a escolha fica no navegador.
- **Eventos padronizados → evento de cada ferramenta**:
  - página vista (inclusive na troca de rota da SPA);
  - **agendamento online concluído**: `generate_lead` e conversão do Google Ads no GA4, `Schedule` na Meta,
    `SubmitForm` no TikTok, `lead` no Pinterest, `submit_lead_form` na Microsoft e conversão do LinkedIn, todos com
    valor em R$;
  - login.
- **Search Console e outros verificadores** (só no domínio da plataforma ou do revendedor). O Laravel serve, por
  domínio, o que os buscadores leem **sem JavaScript**:
  - a página inicial (`/`) com as meta tags de verificação (Google, Bing `msvalidate.01`, Meta, Pinterest);
  - o arquivo HTML do Google (`googleXXXX.html`) e o `BingSiteAuth.xml`, só se cadastrados para aquele domínio;
  - `robots.txt`: permite a página inicial, `/login` e `/agendar/`, bloqueia o resto;
  - `sitemap.xml`: login e páginas de agendamento online do domínio.
  - Isso é feito por funções SECURITY DEFINER que devolvem só IDs públicos e endereços.
  - O nginx de produção encaminha esses caminhos ao Laravel; o resto da SPA continua estático.
- **Acesso**: tela **Marketing e rastreamento** (`/marketing`), com permissão `settings.manage`; cada nível vê e
  edita só o seu.

## Fora do escopo (agora)

- Envio de conversões pelo servidor (Meta Conversions API, TikTok Events API, Google Enhanced Conversions):
  precisam de tokens de cada conta e de dados do cliente com hash, com o devido aviso de privacidade.
- Páginas de marketing próprias (landing pages) e o editor de conteúdo para elas.
