import { useEffect, useState } from 'react'
import Icon from '../../components/ui/Icons.jsx'
import { KIBANA_BASE, KIBANA_EMBED_URL, KIBANA_OPEN_URL } from './kibanaConfig.js'

/**
 * Mostra o Kibana dentro da página (iframe). O elastic-bridge guarda cada mensagem MQTT no Elasticsearch
 * (leituras OBD, estado do veículo e alertas) e o Kibana mostra-as em tempo real.
 * Pré-requisito: serviço kibana com SERVER_SECURITYRESPONSEHEADERS_DISABLEEMBEDDEDCONTENTRESTRICTION=true no docker-compose.yml
 */
export default function KibanaCard() {
  // 'checking' | 'up' | 'down': um pedido no-cors só falha se o Kibana não estiver a responder
  const [state, setState] = useState('checking')

  useEffect(() => {
    let alive = true
    fetch(`${KIBANA_BASE}/api/status`, { mode: 'no-cors' })
      .then(() => alive && setState('up'))
      .catch(() => alive && setState('down'))
    return () => { alive = false }
  }, [])

  return (
    <section className="acct-card adm-kibana">
      <div className="adm-kibana__top">
        <span className="adm-kibana__icon"><Icon name="gauge" size={22} /></span>
        <div>
          <h2>Dados a passar no broker</h2>
          <p>Mensagens MQTT guardadas no Elasticsearch, atualizadas a cada 10 segundos (últimos 15 minutos)</p>
        </div>
        <a href={KIBANA_OPEN_URL} target="_blank" rel="noreferrer" className="acct-btn">Abrir em nova janela</a>
      </div>

      {state === 'down' ? (
        <div className="adm-kibana__off" role="status">
          O Kibana não está a responder em <code>{KIBANA_BASE}</code>. Arranca-o com{' '}
          <code>docker compose --profile elastic up -d</code> e recarrega a página
        </div>
      ) : (
        <iframe
          className="adm-kibana__frame"
          title="Kibana — dados a passar"
          src={KIBANA_EMBED_URL}
          loading="lazy"
        />
      )}
    </section>
  )
}
