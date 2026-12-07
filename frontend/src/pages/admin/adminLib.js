// Cálculos da página de administração (sem pedidos)

const pad = (n) => String(n).padStart(2, '0')
const dayKey = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`

/** Novas contas por dia nos últimos `days` dias (hoje incluído): [{ key, label, count }] */
export function signupsPerDay(users, days = 14, now = new Date()) {
  const buckets = []
  for (let i = days - 1; i >= 0; i--) {
    const d = new Date(now.getFullYear(), now.getMonth(), now.getDate() - i)
    buckets.push({ key: dayKey(d), label: `${pad(d.getDate())}/${pad(d.getMonth() + 1)}`, count: 0 })
  }
  const byKey = new Map(buckets.map((b) => [b.key, b]))
  for (const user of users) {
    if (!user.createdAt) continue
    const bucket = byKey.get(dayKey(new Date(user.createdAt)))
    if (bucket) bucket.count += 1
  }
  return buckets
}

/** Arredonda o máximo do eixo para um valor "redondo" (4, 5, 10, 20…) */
export function niceMax(value) {
  if (value <= 4) return 4
  const step = 10 ** Math.floor(Math.log10(value))
  return Math.ceil(value / step) * step
}

export const ROLE_LABEL = { USER: 'Utilizador', ADMIN: 'Administrador' }

/** Contagem por tipo de veículo: { CARRO, MOTO } */
export function countByType(vehicles) {
  return vehicles.reduce((acc, v) => ({ ...acc, [v.type]: (acc[v.type] ?? 0) + 1 }), { CARRO: 0, MOTO: 0 })
}
