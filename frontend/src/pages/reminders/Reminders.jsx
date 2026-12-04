import { Link, useOutletContext } from 'react-router-dom'
import { useState } from 'react'
import Icon from '../../components/ui/Icons.jsx'
import SelectField from '../../components/ui/SelectField.jsx'
import useApi from '../../hooks/useApi.js'
import useRemote from '../../hooks/useRemote.js'
import { daysUntil, formatDate, formatKm, formatPlateDots, formatToday } from '../../lib/format.js'
import '../../styles/maintenance.css'
import './reminders.css'

// Figma: "26 Alertas e lembretes" e "26 Alertas e lembretes — Lembrete em atraso"
// Dados: GET /vehicles/{id}/deadlines (prazos PENDENTE de IUC, SEGURO e INSPECAO), os alertas de manutenção abertos
// (GET /alerts, já carregados pelo useGarage e atualizados em tempo real, os mesmos do sino) e `nextService` do veículo

const TYPE_FILTERS = [['', 'Todos os lembretes'], ['INSPECAO', 'Inspeção'], ['SEGURO', 'Seguro'], ['IUC', 'IUC'], ['MANUTENCAO', 'Manutenção']]
const DEADLINE_TEXT = {
  INSPECAO: { title: 'Inspeção periódica', action: 'Registar inspeção', to: '/inspecao' },
  SEGURO: { title: 'Pagamento do seguro', action: 'Registar custo', to: '/custos/registar' },
  IUC: { title: 'Pagamento do IUC', action: 'Registar custo', to: '/custos/registar' },
}
const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`

const load = (api, vehicles) =>
  Promise.all(vehicles.map((v) => api.listDeadlines(v.id).catch(() => []))).then((lists) =>
    Object.fromEntries(vehicles.map((v, i) => [v.id, lists[i]])))

// Manutenção com km previstos (o alerta ou a peça podem ter só data, se o intervalo for em meses)
const byKm = (item) => item.kind === 'MANUTENCAO' && item.targetKm != null
const isLate = (item) => (byKm(item) ? item.kmRemaining < 0 : item.days < 0)
// Mais atrasada primeiro; sem km (só data) no fim
const kmOrder = (item) => item.kmRemaining ?? Number.MAX_SAFE_INTEGER

// fromAlert: a peça já chegou ao limite (alerta aberto); sem alerta é só a próxima manutenção prevista
const maintenanceItem = (key, vehicle, { partId, partName, targetKm, kmRemaining, dueDate }, fromAlert) =>
  ({ key, kind: 'MANUTENCAO', partId, partName, targetKm, kmRemaining, dueDate, days: dueDate ? daysUntil(dueDate) : null, fromAlert, vehicle })

/**
 * Lembretes de um veículo: prazos pendentes (por data), alertas de manutenção abertos (por km em falta) e a próxima
 * manutenção, se essa peça ainda não tiver alerta. Os alertas de prazos ficam de fora: os prazos já vêm do GET /deadlines
 */
function remindersOf(vehicle, deadlines = [], alerts = []) {
  const items = deadlines
    .filter((d) => d.status === 'PENDENTE')
    .map((d) => ({ key: d.id, kind: d.type, dueDate: d.dueDate, days: daysUntil(d.dueDate), vehicle }))
    .sort((a, b) => a.days - b.days)
  const parts = alerts
    .filter((a) => a.vehicleId === vehicle.id && a.type === 'MANUTENCAO' && a.status === 'ABERTO')
    .map((a) => maintenanceItem(a.id, vehicle, { ...a, partName: a.title }, true))
  const next = vehicle.nextService
  if (next && !parts.some((p) => p.partId === next.partId)) parts.push(maintenanceItem(`km-${vehicle.id}`, vehicle, next, false))
  return [...items, ...parts.sort((a, b) => kmOrder(a) - kmOrder(b))]
}

function Row({ item }) {
  const { kind, vehicle } = item
  const isMaintenance = kind === 'MANUTENCAO'
  const isKm = byKm(item)
  const late = !isKm && item.days < 0
  const name = `${vehicle.brand} ${vehicle.model} · ${formatPlateDots(vehicle.plate)}`
  const title = item.fromAlert ? `Trocar: ${item.partName}` : `Próxima manutenção: ${item.partName}`
  const action = isMaintenance ? { title, action: 'Registar manutenção', to: '/manutencao/nova' } : DEADLINE_TEXT[kind]
  // Negativo: a peça já passou os km previstos
  const kmText = item.kmRemaining < 0 ? `Em atraso há ${formatKm(-item.kmRemaining)}` : `Faltam ${formatKm(item.kmRemaining)}`
  const when = late ? `Em atraso há ${plural(-item.days, 'dia', 'dias')}` : item.days === 0 ? 'Hoje' : `Em ${plural(item.days, 'dia', 'dias')}`
  return (
    <li className="rem-row">
      <span className={`rem-row__icon${isMaintenance ? ' is-blue' : ''}`}><Icon name={isMaintenance ? 'wrench' : 'clipboard'} size={22} /></span>
      <div className="rem-row__main">
        <div className="rem-row__tags">
          <span className="mon-badge mon-badge--muted">{isMaintenance ? 'Manutenção' : 'Obrigação legal'}</span>
          {isKm
            ? <span className="mon-badge rem-tag--blue">Por quilometragem</span>
            : <span className={`mon-badge ${late ? 'rem-tag--late' : 'mon-badge--warn'}`}>{when}</span>}
        </div>
        <h3>{action.title}</h3>
        <p>{name}{isKm && item.kmRemaining != null ? ` · ${kmText}` : ''}</p>
      </div>
      <div className="rem-row__when">
        <small>{isKm ? 'Km previstos' : 'Data limite'}</small>
        <strong className={late ? 'is-late' : ''}>{isKm ? formatKm(item.targetKm) : formatDate(item.dueDate)}</strong>
      </div>
      <Link to={action.to} className="acct-btn rem-row__btn">{action.action}</Link>
    </li>
  )
}

export default function Reminders() {
  const { vehicles, alerts, loading: garageLoading } = useOutletContext()
  const api = useApi()
  const [vehicleId, setVehicleId] = useState('')
  const [type, setType] = useState('')
  const { loading, data, error, reload } = useRemote(() => load(api, vehicles), vehicles.map((v) => v.id).join(','))

  if (garageLoading) return <p className="muted">A carregar…</p>

  const perVehicle = vehicles.map((v) => ({ vehicle: v, items: remindersOf(v, data?.[v.id], alerts) }))
  const matches = ({ kind }) => !type || kind === type
  // "Todos": os lembretes de todos os veículos, um veículo a seguir ao outro; com um veículo escolhido, só esse
  const shown = vehicleId ? perVehicle.filter((p) => p.vehicle.id === vehicleId) : perVehicle
  const rows = shown.flatMap((p) => p.items).filter(matches)
  // Prazos com a data ultrapassada e manutenções com os km ultrapassados
  const late = perVehicle.flatMap((p) => p.items).filter(isLate).length

  return (
    <div className="acct mnt">
      <div className="acct__head">
        <h1>Alertas e lembretes</h1>
        <p>{late
          ? `${plural(late, 'alerta em atraso', 'alertas em atraso')}. Os alertas desaparecem quando registar a respetiva intervenção`
          : 'Saiba o que se aproxima e a que veículo pertence cada prazo'}</p>
      </div>

      {vehicles.length === 0 ? (
        <section className="acct-card mnt-empty">
          <h2>Ainda não tem veículos</h2>
          <p>Adicione um veículo para acompanhar os prazos e a manutenção</p>
          <Link to="/veiculos/novo" className="acct-btn acct-btn--primary">Adicionar veículo</Link>
        </section>
      ) : (
        <>
          <div className="mnt-filters">
            <SelectField id="rem-vehicle" label="Veículo" value={vehicleId} onChange={setVehicleId} className="mnt-filters__vehicle"
              options={[['', `Todos os veículos (${vehicles.length})`], ...vehicles.map((v) => [v.id, `${v.brand} ${v.model} · ${formatPlateDots(v.plate)}`])]} />
            <SelectField id="rem-type" label="Tipo" value={type} onChange={setType} options={TYPE_FILTERS} />
          </div>

          {error ? (
            <div className="form-error" role="alert">
              Não foi possível carregar os prazos {error.message}{' '}
              <button type="button" className="link-arrow" onClick={reload}>Tentar de novo</button>
            </div>
          ) : (
            <section className="acct-card rem-card" aria-busy={loading}>
              <h2>Próximos cuidados</h2>
              <p className="mnt-card__sub">Referência: {formatToday()}</p>
              {loading ? (
                <div className="rem-skel" role="status">{[0, 1, 2].map((i) => <span key={i} className="mon-skel" />)}</div>
              ) : rows.length === 0 ? (
                <div className="cst-empty">
                  <strong>Sem lembretes</strong>
                  <span>Não há prazos pendentes para esta seleção</span>
                </div>
              ) : (
                <ul className="rem-list">{rows.map((item) => <Row key={item.key} item={item} />)}</ul>
              )}
            </section>
          )}

          <p className="rem-note">Os lembretes por quilometragem dependem da leitura mais recente do dispositivo OBD</p>
        </>
      )}
    </div>
  )
}
