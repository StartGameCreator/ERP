import { useMutation } from '@tanstack/react-query'
import { QRCodeSVG } from 'qrcode.react'
import { useState } from 'react'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/FormField'
import { Modal } from '../../components/ui/Modal'
import { toApiError } from '../../lib/api'
import { useAuthStore } from '../../stores/authStore'
import { toast } from '../../stores/toastStore'
import { fetchMe } from '../auth/api'
import { mfaConfirm, mfaDisable, mfaSetup } from './api'

type Step = 'idle' | 'scan' | 'codes' | 'disable'

export function MfaPanel() {
  const user = useAuthStore((s) => s.user)
  const setUser = useAuthStore((s) => s.setUser)
  const [step, setStep] = useState<Step>('idle')
  const [setup, setSetup] = useState<{ secret: string; otpauth_url: string } | null>(null)
  const [code, setCode] = useState('')
  const [password, setPassword] = useState('')
  const [codes, setCodes] = useState<string[]>([])
  const [error, setError] = useState<string | null>(null)

  const refresh = async () => setUser(await fetchMe())
  const fail = (e: unknown) => setError(toApiError(e).message)
  const close = () => {
    setStep('idle')
    setCode('')
    setPassword('')
    setError(null)
  }

  const start = useMutation({
    mutationFn: mfaSetup,
    onSuccess: (data) => {
      setSetup(data)
      setStep('scan')
    },
    onError: (e: unknown) => toast.error('Não foi possível iniciar', toApiError(e).message),
  })
  const confirm = useMutation({
    mutationFn: () => mfaConfirm(code),
    onSuccess: async (recovery) => {
      setCodes(recovery)
      setStep('codes')
      setCode('')
      setError(null)
      await refresh()
    },
    onError: fail,
  })
  const disable = useMutation({
    mutationFn: () => mfaDisable({ password, code }),
    onSuccess: async () => {
      close()
      toast.success('Autenticação em duas etapas desativada')
      await refresh()
    },
    onError: fail,
  })

  if (!user) return null

  return (
    <div className="flex flex-col gap-3">
      <p className="text-sm text-muted">
        {user.mfa_enabled
          ? 'Sua conta está protegida com autenticação em duas etapas.'
          : 'Adicione uma camada extra de segurança usando um aplicativo autenticador (Google Authenticator, Microsoft Authenticator, Authy…).'}
      </p>
      <div>
        {user.mfa_enabled ? (
          <Button variant="danger" onClick={() => setStep('disable')}>
            Desativar
          </Button>
        ) : (
          <Button variant="primary" loading={start.isPending} onClick={() => start.mutate()}>
            Ativar autenticação em duas etapas
          </Button>
        )}
      </div>

      <Modal
        open={step === 'scan'}
        onClose={close}
        title="Configurar autenticador"
        footer={
          <>
            <Button onClick={close}>Cancelar</Button>
            <Button variant="primary" loading={confirm.isPending} disabled={code.length < 6} onClick={() => confirm.mutate()}>
              Confirmar
            </Button>
          </>
        }
      >
        {setup && (
          <div className="flex flex-col items-center gap-4">
            <p className="text-sm text-muted">Escaneie o QR Code no aplicativo e digite o código de 6 dígitos.</p>
            <div className="rounded-card bg-white p-3">
              <QRCodeSVG value={setup.otpauth_url} size={176} />
            </div>
            <p className="break-all text-center text-xs text-muted">
              Não consegue escanear? Use a chave: <code className="text-fg">{setup.secret}</code>
            </p>
            <div className="w-full">
              <TextField label="Código de 6 dígitos" inputMode="numeric" autoComplete="one-time-code" value={code} onChange={(e) => setCode(e.target.value)} error={error ?? undefined} />
            </div>
          </div>
        )}
      </Modal>

      <Modal open={step === 'codes'} onClose={close} title="Códigos de recuperação" footer={<Button variant="primary" onClick={close}>Guardei os códigos</Button>}>
        <p className="mb-3 text-sm text-muted">
          Guarde estes códigos em local seguro. Cada um vale uma única vez e <strong>não será exibido novamente</strong>.
        </p>
        <ul className="grid grid-cols-2 gap-2 font-mono text-sm">
          {codes.map((c) => (
            <li key={c} className="rounded-ctl bg-surface-2 px-3 py-2">
              {c}
            </li>
          ))}
        </ul>
      </Modal>

      <Modal
        open={step === 'disable'}
        onClose={close}
        title="Desativar autenticação em duas etapas"
        footer={
          <>
            <Button onClick={close}>Cancelar</Button>
            <Button variant="danger" loading={disable.isPending} disabled={!password || !code} onClick={() => disable.mutate()}>
              Desativar
            </Button>
          </>
        }
      >
        <div className="flex flex-col gap-4">
          <TextField label="Senha" type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} />
          <TextField label="Código do autenticador ou de recuperação" value={code} onChange={(e) => setCode(e.target.value)} error={error ?? undefined} />
        </div>
      </Modal>
    </div>
  )
}
