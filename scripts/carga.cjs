// Teste de carga (transversal; Fase 19). Entra com um usuário de demonstração (token Bearer) e dispara requisições
// concorrentes nos endpoints mais usados, medindo tempo (p50/p95/p99), requisições por segundo e erros.
// Uso: DEMO_PASSWORD='…' BASE=http://127.0.0.1:8080 CONC=20 SECONDS=15 node scripts/carga.cjs
// Rode contra a imagem de PRODUÇÃO (nginx + php-fpm): o servidor de desenvolvimento atende uma requisição por vez.
const BASE = (process.env.BASE || 'http://127.0.0.1:8080') + '/api/v1';
const CONC = Number(process.env.CONC || 20);
const SECONDS = Number(process.env.SECONDS || 15);
const EMAIL = process.env.EMAIL || 'caixa.demo@example.com';
const PASSWORD = process.env.DEMO_PASSWORD;
if (!PASSWORD) { console.error('Defina DEMO_PASSWORD.'); process.exit(2); }

const pct = (sorted, p) => sorted[Math.min(sorted.length - 1, Math.floor(sorted.length * p))] ?? 0;

async function main() {
  const login = await fetch(`${BASE}/auth/token`, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ email: EMAIL, password: PASSWORD, device_name: 'teste-de-carga' }) });
  if (!login.ok) throw new Error(`login ${login.status}: ${await login.text()}`);
  const token = (await login.json()).data.token;
  const headers = { Accept: 'application/json', Authorization: `Bearer ${token}` };
  const boot = await (await fetch(`${BASE}/pos/bootstrap`, { headers })).json();
  const branch = boot.data.branches[0].id;
  const today = new Date().toISOString().slice(0, 10);
  const endpoints = [
    ['saúde (sem login)', '/health', false],
    ['sessão (me)', '/me'],
    ['PDV: abrir', '/pos/bootstrap'],
    ['PDV: buscar produto', '/pos/lookup?q=bolo'],
    ['SEUPDV: catálogo', '/pos/catalog'],
    ['produtos (lista)', '/products?per_page=25'],
    ['salão (Food)', `/food/floor?branch_id=${branch}`],
    ['agenda do dia', `/agenda/day?branch_id=${branch}&date=${today}`],
  ];
  console.log(`Base ${BASE} · ${CONC} conexões simultâneas · ${SECONDS}s por endpoint\n`);
  console.log('Endpoint'.padEnd(24), 'req/s'.padStart(7), 'p50'.padStart(7), 'p95'.padStart(7), 'p99'.padStart(7), 'erros'.padStart(7));
  const rows = [];
  for (const [name, path, auth = true] of endpoints) {
    const times = [];
    let errors = 0;
    const until = Date.now() + SECONDS * 1000;
    await Promise.all(Array.from({ length: CONC }, async () => {
      while (Date.now() < until) {
        const t = performance.now();
        try {
          const r = await fetch(BASE + path, { headers: auth ? headers : { Accept: 'application/json' } });
          await r.arrayBuffer();
          if (!r.ok) errors++;
        } catch { errors++ }
        times.push(performance.now() - t);
      }
    }));
    times.sort((a, b) => a - b);
    const row = { name, rps: times.length / SECONDS, p50: pct(times, 0.5), p95: pct(times, 0.95), p99: pct(times, 0.99), errors, total: times.length };
    rows.push(row);
    console.log(name.padEnd(24), row.rps.toFixed(1).padStart(7), `${row.p50.toFixed(0)}ms`.padStart(7), `${row.p95.toFixed(0)}ms`.padStart(7), `${row.p99.toFixed(0)}ms`.padStart(7), String(errors).padStart(7));
  }
  await fetch(`${BASE}/auth/logout`, { method: 'POST', headers });
  process.exitCode = rows.some((r) => r.errors > 0) ? 1 : 0;
}
main().catch((e) => { console.error('FALHOU:', e.message); process.exit(1) });
