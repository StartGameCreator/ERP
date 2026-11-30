import { useEffect, useRef, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { Modal } from '../../components/ui/Modal'

import { cameraScanSupported } from './camera'
import type { BarcodeDetectorCtor } from './camera'

/** Lê código de barras pela câmera traseira; devolve o primeiro código lido e fecha. */
export function CameraScanner({ open, onDetected, onClose }: { open: boolean; onDetected: (code: string) => void; onClose: () => void }) {
  const video = useRef<HTMLVideoElement>(null)
  const [cameraError, setError] = useState<string | null>(null)
  const supported = cameraScanSupported()
  const error = supported ? cameraError : 'Este navegador não lê códigos pela câmera. Use o Chrome no Android ou digite o código.'

  useEffect(() => {
    if (!open || !supported) return
    let stream: MediaStream | null = null
    let stopped = false
    const Detector = (window as unknown as { BarcodeDetector: BarcodeDetectorCtor }).BarcodeDetector
    const detector = new Detector({ formats: ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39', 'itf'] })

    const loop = async () => {
      if (stopped || !video.current) return
      try {
        const codes = await detector.detect(video.current)
        if (codes[0]?.rawValue) {
          stopped = true
          navigator.vibrate?.(80)
          onDetected(codes[0].rawValue)
          return
        }
      } catch {
        /* quadro ainda sem imagem: tenta de novo */
      }
      window.setTimeout(() => void loop(), 180)
    }

    navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
      .then((s) => {
        stream = s
        if (video.current) {
          video.current.srcObject = s
          void video.current.play().then(() => void loop())
        }
      })
      .catch(() => setError('Não foi possível usar a câmera. Permita o acesso à câmera no navegador.'))

    return () => {
      stopped = true
      stream?.getTracks().forEach((t) => t.stop())
      setError(null)
    }
  }, [open, supported, onDetected])

  return (
    <Modal open={open} onClose={onClose} title="Ler código de barras" footer={<Button onClick={onClose}>Fechar</Button>}>
      {error ? (
        <p role="alert" className="text-sm text-danger">{error}</p>
      ) : (
        <div className="relative overflow-hidden rounded-card bg-black">
          <video ref={video} muted playsInline className="aspect-[4/3] w-full object-cover" aria-label="Imagem da câmera" />
          <div aria-hidden="true" className="pointer-events-none absolute inset-x-8 top-1/2 h-0.5 -translate-y-1/2 bg-danger/80" />
          <p className="absolute inset-x-0 bottom-2 text-center text-xs text-white">Aponte para o código de barras</p>
        </div>
      )}
    </Modal>
  )
}
