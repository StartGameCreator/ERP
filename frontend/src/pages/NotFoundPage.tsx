import { Link } from 'react-router-dom'
import { AuthLayout } from '../components/layout/AuthLayout'

export default function NotFoundPage() {
  return (
    <AuthLayout title="Página não encontrada" subtitle="O endereço acessado não existe.">
      <Link to="/" className="block text-center text-sm text-accent hover:underline">
        Voltar ao início
      </Link>
    </AuthLayout>
  )
}
