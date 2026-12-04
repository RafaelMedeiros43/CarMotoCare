import { useCallback, useEffect, useState } from 'react'
import useApi from './useApi.js'
import { useAuth } from '../context/AuthContext.jsx'
import { listenToAlerts } from '../api/realtime.js'

// Os alertas são acessórios: se falharem, os veículos continuam a aparecer
const fetchGarage = (api) => Promise.all([api.listVehicles(), api.listAlerts().catch(() => [])])

// Alerta novo do WebSocket: entra no topo da lista e soma 1 aos alertas abertos do veículo
// O mesmo alerta pode chegar duas vezes o repetido é ignorado
function addAlert(state, alert) {
  if (state.alerts.some((a) => a.id === alert.id)) return state
  const vehicles = state.vehicles?.map((v) => (v.id === alert.vehicleId ? { ...v, openAlerts: (v.openAlerts ?? 0) + 1 } : v))
  return { ...state, alerts: [alert, ...state.alerts], vehicles: vehicles ?? state.vehicles }
}

/** Veículos e alertas do utilizador + veículo selecionado (partilhado pelo menu lateral e pelas páginas) */
export default function useGarage() {
  const api = useApi()
  const [state, setState] = useState({ vehicles: null, alerts: [], error: '' })
  const [selectedId, setSelectedId] = useState(null)

  // Guarda o resultado. Mantém o veículo selecionado se ainda existir; senão escolhe o primeiro
  const apply = useCallback(([vehicles, alerts]) => {
    setState({ vehicles, alerts, error: '' })
    setSelectedId((current) => (vehicles.some((v) => v.id === current) ? current : vehicles[0]?.id ?? null))
  }, [])

  useEffect(() => {
    let cancelled = false
    fetchGarage(api)
      .then((result) => !cancelled && apply(result))
      .catch((e) => !cancelled && setState({ vehicles: [], alerts: [], error: e.message }))
    return () => { cancelled = true }
  }, [api, apply])

  // Alertas em tempo real enquanto houver sessão. Ao terminar a sessão (token null) a ligação fecha
  // O id do utilizador vem de GET /users/me (AuthContext), por isso liga só depois de a conta carregar
  const { token, user } = useAuth()
  const userId = user?.id
  useEffect(() => {
    if (!token || !userId) return undefined
    return listenToAlerts({ token, userId, onAlert: (alert) => setState((current) => addAlert(current, alert)) })
  }, [token, userId])

  // Volta a pedir os dados (ex.: depois de remover um veículo). Se falhar, mantém a lista e mostra o erro
  const reload = useCallback(async () => {
    try {
      apply(await fetchGarage(api))
    } catch (e) {
      setState((current) => ({ ...current, error: e.message }))
    }
  }, [api, apply])

  const vehicles = state.vehicles ?? []
  return {
    loading: state.vehicles === null,
    error: state.error,
    vehicles,
    alerts: state.alerts,
    selected: vehicles.find((v) => v.id === selectedId) ?? null,
    selectVehicle: setSelectedId,
    reload,
  }
}
