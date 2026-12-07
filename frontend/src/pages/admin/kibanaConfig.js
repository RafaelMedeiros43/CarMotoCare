// Endereços do Kibana usados na página de administração. O Kibana corre à parte (http://localhost:5601)
// Para mostrar um dashboard teu em vez do Discover, põe aqui o link dele (ver ADMIN-so-frontend.md)
// ou define VITE_KIBANA_EMBED_URL antes de fazer o build.
export const KIBANA_BASE = import.meta.env.VITE_KIBANA_BASE ?? 'http://localhost:5601'

// Discover com os últimos 15 minutos, a atualizar de 10 em 10 segundos
const DISCOVER = `${KIBANA_BASE}/app/discover#/?_g=(refreshInterval:(pause:!f,value:10000),time:(from:now-15m,to:now))`

export const KIBANA_EMBED_URL = import.meta.env.VITE_KIBANA_EMBED_URL ?? DISCOVER
export const KIBANA_OPEN_URL = import.meta.env.VITE_KIBANA_URL ?? KIBANA_EMBED_URL.replace('?embed=true', '').replace('&embed=true', '')
