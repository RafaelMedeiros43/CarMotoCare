import { niceMax } from './adminLib.js'

const W = 640
const H = 240
const PAD = { top: 16, right: 12, bottom: 30, left: 34 }

/** Barras: novas contas por dia. `data`: [{ key, label, count }] */
export default function SignupsChart({ data, label = 'Novas contas por dia' }) {
  const max = niceMax(Math.max(0, ...data.map((d) => d.count)))
  const plotW = W - PAD.left - PAD.right
  const plotH = H - PAD.top - PAD.bottom
  const slot = plotW / data.length
  const barW = Math.min(28, slot * 0.6)
  const y = (value) => PAD.top + plotH - (value / max) * plotH
  const ticks = [0, max / 2, max]
  const total = data.reduce((sum, d) => sum + d.count, 0)

  return (
    <svg className="adm-chart" viewBox={`0 0 ${W} ${H}`} role="img"
      aria-label={`${label} nos últimos ${data.length} dias: ${total} no total`}>
      {ticks.map((t) => (
        <g key={t}>
          <line x1={PAD.left} x2={W - PAD.right} y1={y(t)} y2={y(t)} className="adm-chart__grid" />
          <text x={PAD.left - 8} y={y(t) + 4} textAnchor="end" className="adm-chart__tick">{t}</text>
        </g>
      ))}
      {data.map((d, i) => {
        const x = PAD.left + slot * i + (slot - barW) / 2
        return (
          <g key={d.key}>
            <rect x={x} y={y(d.count)} width={barW} height={Math.max(plotH - (y(d.count) - PAD.top), 0)} rx="4" className="adm-chart__bar">
              <title>{`${d.label}: ${d.count}`}</title>
            </rect>
            {d.count > 0 && <text x={x + barW / 2} y={y(d.count) - 5} textAnchor="middle" className="adm-chart__value">{d.count}</text>}
            {(i % 2 === data.length % 2 || data.length < 8) && (
              <text x={x + barW / 2} y={H - 10} textAnchor="middle" className="adm-chart__tick">{d.label}</text>
            )}
          </g>
        )
      })}
    </svg>
  )
}
