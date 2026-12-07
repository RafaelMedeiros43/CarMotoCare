import { request, requestWithTotal } from '../../api/client.js'

// Só para contas com papel ADMIN (a EAPI responde 403 aos outros). Todas são só de leitura.

const query = (params) => {
  const search = new URLSearchParams()
  for (const [key, value] of Object.entries(params)) if (value !== undefined && value !== null && value !== '') search.set(key, value)
  const text = search.toString()
  return text ? `?${text}` : ''
}

// GET /admin/stats => { users: { total, admins } }
export const getAdminStats = () => request('/admin/stats')

// GET /admin/users?q&role&limit&offset => { items: User[], total } (mais recentes primeiro; limit máx. 100)
export const listAdminUsers = ({ q, role, limit = 20, offset = 0 } = {}) =>
  requestWithTotal(`/admin/users${query({ q, role, limit, offset })}`)

// GET /admin/users/{userId}/vehicles => { items: Vehicle[], total }
export const listUserVehicles = (userId) =>
  requestWithTotal(`/admin/users/${encodeURIComponent(userId)}/vehicles${query({ limit: 100 })}`)

// Todas as contas (páginas de 100, até 1000), para o gráfico de novas contas por dia
export async function listAllUsers() {
  const all = []
  let total = Infinity
  for (let offset = 0; all.length < total && offset < 1000; offset += 100) {
    const page = await listAdminUsers({ limit: 100, offset })
    total = page.total
    all.push(...page.items)
    if (page.items.length === 0) break
  }
  return all
}

// Todos os veículos de todas as contas (um pedido GET /admin/users/{id}/vehicles por conta, até 200 contas)
export async function listAllVehicles() {
  const users = (await listAllUsers()).slice(0, 200)
  const pages = await Promise.all(users.map((u) => listUserVehicles(u.id)))
  return pages.flatMap((page) => page.items)
}
