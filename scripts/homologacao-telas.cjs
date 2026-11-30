// Homologação (Fase 19): entra com cada papel de demonstração (php artisan erp:demo:seed) e abre TODAS as rotas do
// menu, registrando erros de JavaScript, respostas 5xx da API e telas de erro. Uso:
//   DEMO_PASSWORD='…' PLAYWRIGHT_CORE=/caminho/playwright-core CHROME=/usr/bin/google-chrome node scripts/homologacao-telas.cjs
//   (BASE padrão: http://localhost:5174; USERS=e-mail1,e-mail2 para testar só alguns papéis;
//    VIEWPORT=390x844 simula celular — também acusa tela com rolagem horizontal)
const path = require('path');
const fs = require('fs');
const { chromium } = require(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const BASE = process.env.BASE || 'http://localhost:5174';
const PASSWORD = process.env.DEMO_PASSWORD;
if (!PASSWORD) { console.error('Defina DEMO_PASSWORD (a senha usada no erp:demo:seed).'); process.exit(2); }
const USERS = process.env.USERS ? process.env.USERS.split(',') : ['admin.demo@example.com', 'gerente.demo@example.com', 'caixa.demo@example.com', 'saude.demo@example.com', 'revenda.demo@example.com'];
const EXTRA = ['/pdv', '/caixa', '/garcom', '/profile', '/settings'];   // telas fora do menu lateral
// Todas as rotas do menu (inclusive as de grupos recolhidos); sem permissão, a tela redireciona para o início.
const NAV = [...fs.readFileSync(path.join(__dirname, '../frontend/src/components/layout/nav.ts'), 'utf8').matchAll(/to: '([^']+)'/g)].map((m) => m[1]);
(async () => {
  const browser = await chromium.launch({ executablePath: process.env.CHROME || undefined, args: ['--headless=new', '--no-sandbox'] });
  const report = [];
  for (const email of USERS) {
    const [vw, vh] = (process.env.VIEWPORT || '1366x900').split('x').map(Number);
    const context = await browser.newContext({ viewport: { width: vw, height: vh }, isMobile: vw < 600, hasTouch: vw < 600 });
    const page = await context.newPage();
    const problems = [];
    let current = '';
    page.on('pageerror', (e) => problems.push(`${current} · erro JS: ${e.message.slice(0, 160)}`));
    page.on('console', (m) => { if (m.type() === 'error' && !/favicon|DevTools|Failed to load resource/.test(m.text())) problems.push(`${current} · console: ${m.text().slice(0, 160)}`) });
    page.on('response', (r) => { if (r.url().includes('/api/') && r.status() >= 500) problems.push(`${current} · API ${r.status()} ${r.request().method()} ${r.url().replace(BASE, '')}`) });
    await page.goto(`${BASE}/login`);
    await page.getByLabel('E-mail').fill(email);
    await page.getByLabel('Senha', { exact: true }).fill(PASSWORD);
    await page.getByRole('button', { name: 'Entrar' }).click();
    await page.waitForURL((u) => !u.pathname.startsWith('/login'), { timeout: 20000 });
    await page.waitForTimeout(1500);
    const links = await page.$$eval('aside a[href], nav a[href]', (as) => [...new Set(as.map((a) => a.getAttribute('href')).filter((h) => h && h.startsWith('/')))]);
    const pages = [...new Set([...links, ...NAV, ...EXTRA])];
    let ok = 0;
    for (const path of pages) {
      current = path;
      const before = problems.length;
      await page.goto(`${BASE}${path}`);
      await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
      await page.waitForTimeout(400);
      const crash = await page.locator('text=Unexpected Application Error').count();
      const errorState = await page.locator('[role="alert"]:has-text("Não foi possível carregar")').count();
      if (crash) problems.push(`${path} · tela quebrou (Unexpected Application Error)`);
      if (errorState) problems.push(`${path} · "Não foi possível carregar os dados"`);
      const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
      if (overflow > 2) problems.push(`${path} · rolagem horizontal de ${overflow}px (layout não cabe na tela)`);
      if (problems.length === before) ok++;
    }
    report.push({ email, telas: pages.length, sem_problema: ok, problemas: problems });
    await context.close();
  }
  await browser.close();
  for (const r of report) {
    console.log(`\n== ${r.email}: ${r.telas} telas, ${r.sem_problema} sem problema`);
    for (const p of r.problemas) console.log('  - ' + p);
  }
  process.exitCode = report.some((r) => r.problemas.length) ? 1 : 0;
})().catch((e) => { console.log('FALHOU:', e.message); process.exit(1) });
