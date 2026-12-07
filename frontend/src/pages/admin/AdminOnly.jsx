import { Navigate } from 'react-router-dom'
import { useAuth } from '../../context/AuthContext.jsx'

// Rota só para administradores (claim role = ADMIN, vem de GET /users/me).
// A proteção a sério é da EAPI (403 em /admin/*); isto só esconde a página
export default function AdminOnly({ children }) {
  const { user } = useAuth()
  if (!user) return <p className="muted">A carregar…</p>
  return user.role === 'ADMIN' ? children : <Navigate to="/painel" replace />
}
