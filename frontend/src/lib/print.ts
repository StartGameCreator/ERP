/**
 * Imprime um HTML num iframe invisível (não abre janela nem depende de pop-up liberado). Usado no cupom térmico.
 * O conteúdo deve vir já escapado (ver escapeHtml).
 */
export function printHtml(html: string): void {
  const frame = document.createElement('iframe')
  frame.setAttribute('aria-hidden', 'true')
  frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0'
  document.body.appendChild(frame)
  const doc = frame.contentDocument
  if (!doc || !frame.contentWindow) { frame.remove(); return }
  doc.open()
  doc.write(html)
  doc.close()
  const win = frame.contentWindow
  const done = () => setTimeout(() => frame.remove(), 1000)
  win.addEventListener('afterprint', done)
  setTimeout(() => { win.focus(); win.print(); done() }, 50)
}

export const escapeHtml = (value: string | number | null | undefined): string =>
  String(value ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string)
