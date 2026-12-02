// Alertas em tempo real: WebSocket com o Reverb (protocolo Pusher), atrás do Nginx em /app
// Como ligar está na descrição do docs/api/eapi-web.yaml; o resto da app não sabe que existe um WebSocket
import Echo from 'laravel-echo'
import Pusher from 'pusher-js'

const API_URL = import.meta.env.VITE_API_URL ?? '/api'
const KEY = import.meta.env.VITE_REVERB_APP_KEY

/**
 * Ouve os alertas novos do utilizador (canal privado users.{userId}, evento alert.created).
 * onAlert recebe um Alert com a mesma forma de GET /alerts. Devolve a função que desliga.
 */
export function listenToAlerts({ token, userId, onAlert }) {
  const https = window.location.protocol === 'https:'
  const port = Number(window.location.port) || (https ? 443 : 80)

  const echo = new Echo({
    broadcaster: 'reverb',
    Pusher,
    key: KEY,
    // Mesmo endereço e porta do site: o Nginx passa o /app ao Reverb
    wsHost: window.location.hostname,
    wsPort: port,
    wssPort: port,
    forceTLS: https,
    enabledTransports: ['ws', 'wss'],
    // A EAPI só assina o canal do dono do token (POST /broadcasting/auth)
    authEndpoint: `${API_URL}/broadcasting/auth`,
    auth: { headers: { Authorization: `Bearer ${token}` } },
  })

  // O ponto diz ao Echo que o nome é exatamente "alert.created" (vem do broadcastAs da EAPI)
  echo.private(`users.${userId}`).listen('.alert.created', onAlert)

  return () => echo.disconnect()
}
