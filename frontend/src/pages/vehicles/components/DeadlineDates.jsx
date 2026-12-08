import { useState } from 'react'
import { useNavigate, useOutletContext } from 'react-router-dom'
import Field from '../../../components/ui/Field.jsx'
import useApi from '../../../hooks/useApi.js'
import useRemote from '../../../hooks/useRemote.js'
import { formatDate } from '../../../lib/format.js'
import { dateToIso, maskDate } from '../../../lib/vehicleForm.js'

// Datas dos prazos pendentes (GET /vehicles/{id}/deadlines). Mudar uma data não regista nenhum custo:
// PUT /deadlines/{id}/due-date; um prazo que ainda não existe é criado com POST /deadlines

const TYPES = [['IUC', 'IUC válido até'], ['SEGURO', 'Seguro válido até'], ['INSPECAO', 'Inspeção válida até']]
const isoToField = (iso) => (iso ? maskDate(iso.split('-').reverse().join('')) : '')

function DatesForm({ vehicle, pending }) {
  const { reload, selectVehicle } = useOutletContext()
  const api = useApi()
  const navigate = useNavigate()
  const [form, setForm] = useState(() => Object.fromEntries(TYPES.map(([type]) => [type, isoToField(pending[type]?.dueDate)])))
  const [errors, setErrors] = useState({})
  const [formError, setFormError] = useState('')
  const [saving, setSaving] = useState(false)

  const onSubmit = async (e) => {
    e.preventDefault()
    setFormError('')
    const found = {}
    const changes = []
    for (const [type] of TYPES) {
      const current = pending[type]
      if (form[type] === '') {
        if (current) found[type] = `Indique uma data (a atual é ${formatDate(current.dueDate)})`
        continue
      }
      const dueDate = dateToIso(form[type])
      if (!dueDate) found[type] = 'Use o formato DD / MM / AAAA com uma data real'
      else if (dueDate !== current?.dueDate) changes.push({ type, dueDate, id: current?.id })
    }
    setErrors(found)
    if (Object.keys(found).length) return

    setSaving(true)
    try {
      for (const { type, dueDate, id } of changes) {
        if (id) await api.changeDueDate(vehicle.id, id, dueDate)
        else await api.createDeadline(vehicle.id, { type, dueDate })
      }
      await reload() // um alerta da data antiga pode ter fechado
      selectVehicle(vehicle.id)
      navigate(`/veiculos/${vehicle.id}`)
    } catch (err) {
      setFormError(err.message)
      setSaving(false)
    }
  }

  return (
    <form onSubmit={onSubmit} noValidate>
      {formError && <div className="form-error" role="alert">{formError}</div>}
      <div className="addv-fields">
        {TYPES.map(([type, label]) => (
          <Field key={type} name={`due-${type}`} label={label} error={errors[type]}>
            {(d) => (
              <input id={`due-${type}`} value={form[type]} placeholder="DD / MM / AAAA" inputMode="numeric" autoComplete="off"
                disabled={saving} aria-invalid={errors[type] ? 'true' : undefined} aria-describedby={d}
                onChange={(e) => setForm((f) => ({ ...f, [type]: maskDate(e.target.value) }))} />
            )}
          </Field>
        ))}
      </div>
      <hr className="acct-sep" />
      <div className="acct-actions">
        <button type="submit" className="acct-btn acct-btn--primary" disabled={saving}>{saving ? 'A guardar…' : 'Guardar datas'}</button>
      </div>
    </form>
  )
}

export default function DeadlineDates({ vehicle }) {
  const api = useApi()
  const { data, error, reload } = useRemote(() => api.listDeadlines(vehicle.id), vehicle.id)
  const pending = data && Object.fromEntries(data.filter((d) => d.status === 'PENDENTE').map((d) => [d.type, d]))

  return (
    <section className="acct-card addv-card">
      <div className="addv-intro">
        <h2>Datas do IUC, seguro e inspeção</h2>
        <p>Corrija aqui uma data errada. Para registar um pagamento use os Custos.</p>
      </div>
      {error ? (
        <div className="form-error" role="alert">
          Não foi possível carregar as datas. {error.message}{' '}
          <button type="button" className="link-arrow" onClick={reload}>Tentar de novo</button>
        </div>
      ) : pending ? <DatesForm vehicle={vehicle} pending={pending} /> : <p className="muted">A carregar…</p>}
    </section>
  )
}
