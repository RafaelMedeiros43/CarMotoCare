import { useMemo } from 'react'
import useRemote from '../../hooks/useRemote.js'
import { formatKm } from '../../lib/format.js'
import { listAllVehicles } from './adminApi.js'
import { countByType, signupsPerDay } from './adminLib.js'
import SignupsChart from './SignupsChart.jsx'

const DAYS = 14

/** Veículos de todas as contas: totais por tipo e veículos adicionados por dia (GET /admin/users/{id}/vehicles) */
export default function VehiclesSection() {
  const { loading, data, error, reload } = useRemote(listAllVehicles, 'all-vehicles')
  const vehicles = useMemo(() => data ?? [], [data])
  const byType = useMemo(() => countByType(vehicles), [vehicles])
  const chart = useMemo(() => signupsPerDay(vehicles, DAYS), [vehicles])
  const avgKm = vehicles.length ? Math.round(vehicles.reduce((sum, v) => sum + (v.km ?? 0), 0) / vehicles.length) : null

  return (
    <section className="acct-card">
      <div className="adm-card-head">
        <div>
          <h2>Veículos na plataforma</h2>
          <p className="mnt-card__sub">Todas as contas · veículos adicionados nos últimos {DAYS} dias</p>
        </div>
      </div>

      {error ? (
        <div className="form-error" role="alert">
          Não foi possível carregar os veículos: {error.message}{' '}
          <button type="button" className="link-arrow" onClick={reload}>Tentar de novo</button>
        </div>
      ) : loading ? (
        <p className="muted">A carregar…</p>
      ) : (
        <>
          <div className="adm-mini">
            <div><span>Veículos</span><strong>{vehicles.length}</strong></div>
            <div><span>Automóveis</span><strong>{byType.CARRO}</strong></div>
            <div><span>Motociclos</span><strong>{byType.MOTO}</strong></div>
            <div><span>Quilometragem média</span><strong>{avgKm == null ? '—' : formatKm(avgKm)}</strong></div>
          </div>
          <SignupsChart data={chart} label="Veículos adicionados por dia" />
        </>
      )}
    </section>
  )
}
