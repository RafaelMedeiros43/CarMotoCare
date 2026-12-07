import { useState } from 'react'
import SelectField from '../../components/ui/SelectField.jsx'
import { listAdminUsers, listUserVehicles } from './adminApi.js'
import useRemote from '../../hooks/useRemote.js'
import { formatDate, formatKm, formatPlateDots } from '../../lib/format.js'
import { ROLE_LABEL } from './adminLib.js'

const PAGE_SIZE = 10
const ROLE_OPTIONS = [['', 'Todos os papéis'], ['USER', 'Utilizadores'], ['ADMIN', 'Administradores']]

function UserVehicles({ userId }) {
  const { loading, data, error, reload } = useRemote(() => listUserVehicles(userId), userId)
  if (loading) return <p className="muted adm-sub">A carregar veículos…</p>
  if (error) {
    return (
      <p className="form-error adm-sub" role="alert">
        Não foi possível carregar os veículos: {error.message}{' '}
        <button type="button" className="link-arrow" onClick={reload}>Tentar de novo</button>
      </p>
    )
  }
  if (data.items.length === 0) return <p className="muted adm-sub">Esta conta ainda não tem veículos</p>
  return (
    <ul className="adm-vehicles">
      {data.items.map((v) => (
        <li key={v.id}>
          <strong>{v.brand} {v.model}</strong>
          <span>{v.type === 'MOTO' ? 'Motociclo' : 'Automóvel'} · {formatPlateDots(v.plate)}</span>
          <span>{formatKm(v.km)}</span>
        </li>
      ))}
    </ul>
  )
}

/** Contas registadas: GET /admin/users (pesquisa, papel, paginação) e GET /admin/users/{id}/vehicles */
export default function AccountsSection() {
  const [searchText, setSearchText] = useState('')
  const [filters, setFilters] = useState({ q: '', role: '' })
  const [page, setPage] = useState(0)
  const [openId, setOpenId] = useState(null)

  const list = useRemote(
    () => listAdminUsers({ q: filters.q, role: filters.role, limit: PAGE_SIZE, offset: page * PAGE_SIZE }),
    `${filters.q}|${filters.role}|${page}`,
  )

  const total = list.data?.total ?? 0
  const pages = Math.max(1, Math.ceil(total / PAGE_SIZE))
  const from = total === 0 ? 0 : page * PAGE_SIZE + 1
  const to = Math.min(total, (page + 1) * PAGE_SIZE)

  const search = (e) => {
    e.preventDefault()
    setPage(0)
    setOpenId(null)
    setFilters((f) => ({ ...f, q: searchText.trim() }))
  }
  const changeRole = (role) => {
    setPage(0)
    setOpenId(null)
    setFilters((f) => ({ ...f, role }))
  }
  const goTo = (next) => {
    setOpenId(null)
    setPage(next)
  }

  return (
    <section className="acct-card">
      <div className="adm-card-head">
        <div>
          <h2>Contas</h2>
          <p className="mnt-card__sub">Mais recentes primeiro. Clique numa conta para ver os veículos</p>
        </div>
      </div>

      <div className="mnt-filters">
        <form className="adm-search" onSubmit={search} role="search">
          <div className="acct-field">
            <label htmlFor="adm-q">Procurar</label>
            <input id="adm-q" type="search" value={searchText} onChange={(e) => setSearchText(e.target.value)}
              placeholder="Nome ou e-mail" maxLength={100} />
          </div>
          <button type="submit" className="acct-btn">Procurar</button>
        </form>
        <SelectField id="adm-role" label="Papel" value={filters.role} onChange={changeRole} options={ROLE_OPTIONS} />
      </div>

      {list.error ? (
        <div className="form-error" role="alert">
          Não foi possível carregar as contas: {list.error.message}{' '}
          <button type="button" className="link-arrow" onClick={list.reload}>Tentar de novo</button>
        </div>
      ) : (
        <div className="adm-table">
          <div className="adm-row adm-row--head">
            <span>Nome</span><span>E-mail</span><span>Papel</span><span>Criada em</span><span />
          </div>
          {list.loading && <p className="muted adm-empty">A carregar…</p>}
          {!list.loading && list.data.items.length === 0 && <p className="muted adm-empty">Nenhuma conta encontrada</p>}
          {(list.data?.items ?? []).map((u) => (
            <div key={u.id} className="adm-item">
              <div className="adm-row">
                <strong>{u.name}</strong>
                <span className="adm-email">{u.email}</span>
                <span><i className={`adm-role adm-role--${u.role.toLowerCase()}`}>{ROLE_LABEL[u.role] ?? u.role}</i></span>
                <span className="muted">{u.createdAt ? formatDate(u.createdAt.slice(0, 10)) : '—'}</span>
                <button type="button" className="link-arrow" aria-expanded={openId === u.id}
                  onClick={() => setOpenId(openId === u.id ? null : u.id)}>
                  {openId === u.id ? 'Fechar' : 'Veículos'}
                </button>
              </div>
              {openId === u.id && <UserVehicles userId={u.id} />}
            </div>
          ))}
        </div>
      )}

      <div className="mnt-card__foot">
        <span>{total === 0 ? 'Sem contas' : `${from}–${to} de ${total}`}</span>
        <span className="adm-pager">
          <button type="button" className="acct-btn" disabled={page === 0 || list.loading} onClick={() => goTo(page - 1)}>Anterior</button>
          <span>Página {page + 1} de {pages}</span>
          <button type="button" className="acct-btn" disabled={page + 1 >= pages || list.loading} onClick={() => goTo(page + 1)}>Seguinte</button>
        </span>
      </div>
    </section>
  )
}
