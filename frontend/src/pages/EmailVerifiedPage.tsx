import { Link } from 'react-router-dom'
import { AuthLayout } from '../components/layout/AuthLayout'

export default function EmailVerifiedPage() {
  return (
    <AuthLayout title="E-mail verificado" subtitle="Obrigado! Seu endereço de e-mail foi confirmado.">
      <Link to="/" className="block text-center text-sm text-accent hover:underline">
        Ir para o sistema
      </Link>
    </AuthLayout>
  )
}
