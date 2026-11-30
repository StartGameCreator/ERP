import { expect, test } from '@playwright/test'
import type { Page } from '@playwright/test'

const email = process.env.E2E_EMAIL
const password = process.env.E2E_PASSWORD

test.skip(!email || !password, 'Defina E2E_EMAIL e E2E_PASSWORD para rodar os testes de ponta a ponta')

async function login(page: Page) {
  await page.goto('/login')
  await page.getByLabel('E-mail', { exact: true }).fill(email!)
  await page.getByLabel('Senha', { exact: true }).fill(password!)
  await page.getByRole('button', { name: 'Entrar', exact: true }).click()
  await expect(page.getByRole('main')).toBeVisible()
  await expect(page.getByRole('heading', { level: 1 })).toContainText('Olá')
}

test('a tela de login cabe na tela, sem rolagem horizontal', async ({ page }) => {
  await page.goto('/login')
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(1)
  await expect(page.getByRole('button', { name: 'Entrar', exact: true })).toBeVisible()
})

test('menu lateral fixo no desktop e gaveta no celular', async ({ page, viewport }) => {
  await login(page)
  const aside = page.getByRole('complementary', { name: 'Navegação lateral' })
  const isDesktop = (viewport?.width ?? 0) >= 1024

  if (isDesktop) {
    await expect(aside).toBeVisible()
    await page.getByRole('button', { name: 'Recolher menu lateral' }).click()
    await expect(page.getByRole('button', { name: 'Expandir menu lateral' })).toBeVisible()
  } else {
    await expect(aside).toBeHidden()
    await page.getByRole('button', { name: 'Abrir menu' }).click()
    const drawer = page.getByRole('dialog', { name: 'Menu' })
    await expect(drawer).toBeVisible()
    await drawer.getByRole('link', { name: 'Meu perfil' }).click()
    await expect(page).toHaveURL(/\/profile$/)
    await expect(drawer).toBeHidden()
  }
})

test('o dashboard não gera rolagem horizontal', async ({ page }) => {
  await login(page)
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(1)
})

test('tema escuro persiste ao recarregar', async ({ page }) => {
  await login(page)
  await page.getByRole('button', { name: 'Alternar tema claro/escuro' }).click()
  const theme = await page.evaluate(() => document.documentElement.dataset.theme)
  await page.reload()
  await expect(page.getByRole('main')).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.dataset.theme)).toBe(theme)
})

test('a tabela de auditoria rola dentro do próprio contêiner (sem estourar a página)', async ({ page }) => {
  await login(page)
  await page.goto('/profile')
  await expect(page.getByRole('region', { name: 'Sessões do navegador' })).toBeVisible()
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(1)
})
