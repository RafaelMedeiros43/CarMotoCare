import { useMemo } from 'react'
import Icon from '../../components/ui/Icons.jsx'
import useRemote from '../../hooks/useRemote.js'
import { getAdminStats, listAllUsers } from './adminApi.js'
import { signupsPerDay } from './adminLib.js'
import KibanaCard from './KibanaCard.jsx'
import { KIBANA_OPEN_URL } from './kibanaConfig.js'
import VehiclesSection from './VehiclesSection.jsx'
import AccountsSection from './AccountsSection.jsx'
import SignupsChart from './SignupsChart.jsx'
import '../../styles/maintenance.css'
import '../../styles/costs.css'
import './admin.css'

// Página só para administradores (role ADMIN no JWT). Tudo o que é de administração está nesta pasta.
// Dados: GET /admin/stats, GET /admin/users e GET /admin/users/{id}/vehicles (só rotas que a EAPI já tem)
const DAYS = 14

export default function Admin() {
  const stats = useRemote(getAdminStats, 'stats')
  const everyone = useRemote(listAllUsers, 'all-users')

  const chart = useMemo(() => signupsPerDay(everyone.data ?? [], DAYS), [everyone.data])
  const lastWeek = chart.slice(-7).reduce((sum, d) => sum + d.count, 0)
  const statValue = (value) => (stats.loading ? '…' : value ?? '—')

  return (
    <div className="acct mnt">
      <div className="mnt-head">
        <div className="acct__head">
          <h1>Administração</h1>
          <p>Contas, veículos e novas contas por dia, e acesso aos dados do broker</p>
        </div>
        <a href={KIBANA_OPEN_URL} target="_blank" rel="noreferrer" className="acct-btn acct-btn--primary">
          <Icon name="chartColumn" size={17} /> Abrir Kibana
        </a>
      </div>

      {stats.error && (
        <div className="form-error" role="alert">
          Não foi possível carregar os totais: {stats.error.message}{' '}
          <button type="button" className="link-arrow" onClick={stats.reload}>Tentar de novo</button>
        </div>
      )}

      <div className="cst-cards">
        <div className="cst-card cst-card--main">
          <span>Contas registadas</span>
          <strong>{statValue(stats.data?.users.total)}</strong>
          <small>Total de utilizadores e administradores</small>
        </div>
        <div className="cst-card">
          <span>Administradores</span>
          <strong>{statValue(stats.data?.users.admins)}</strong>
          <small>Contas com acesso a esta página</small>
        </div>
        <div className="cst-card">
          <span>Novas contas (7 dias)</span>
          <strong>{everyone.loading ? '…' : everyone.error ? '—' : lastWeek}</strong>
          <small>Calculado a partir da data de criação</small>
        </div>
      </div>

      <KibanaCard />

      <section className="acct-card">
        <div className="adm-card-head">
          <div>
            <h2>Novas contas por dia</h2>
            <p className="mnt-card__sub">Últimos {DAYS} dias · dados reais da base de dados de utilizadores</p>
          </div>
        </div>
        {everyone.error ? (
          <div className="form-error" role="alert">
            Não foi possível carregar as contas: {everyone.error.message}{' '}
            <button type="button" className="link-arrow" onClick={everyone.reload}>Tentar de novo</button>
          </div>
        ) : everyone.loading ? (
          <p className="muted">A carregar…</p>
        ) : (
          <SignupsChart data={chart} />
        )}
      </section>

      <VehiclesSection />

      <AccountsSection />
    </div>
  )
}
