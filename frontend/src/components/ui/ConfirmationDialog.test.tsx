import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { describe, expect, it, vi } from 'vitest'
import { ConfirmationDialog } from './ConfirmationDialog'

describe('ConfirmationDialog', () => {
  it('confirma e cancela', async () => {
    const onConfirm = vi.fn()
    const onCancel = vi.fn()
    render(
      <ConfirmationDialog open title="Excluir" description="Tem certeza?" confirmLabel="Excluir" danger onConfirm={onConfirm} onCancel={onCancel} />,
    )
    expect(screen.getByRole('dialog', { name: 'Excluir' })).toBeInTheDocument()
    await userEvent.click(screen.getByRole('button', { name: 'Excluir' }))
    expect(onConfirm).toHaveBeenCalled()
    await userEvent.click(screen.getByRole('button', { name: 'Cancelar' }))
    expect(onCancel).toHaveBeenCalled()
  })

  it('não renderiza o conteúdo quando fechado', () => {
    render(<ConfirmationDialog open={false} title="Excluir" description="Tem certeza?" onConfirm={() => undefined} onCancel={() => undefined} />)
    expect(screen.queryByText('Tem certeza?')).not.toBeInTheDocument()
  })
})
