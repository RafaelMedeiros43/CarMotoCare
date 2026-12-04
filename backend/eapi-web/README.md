# EAPI Web

Experience API: a única API exposta (atrás do Nginx). Autentica com JWT, chama as System APIs e reencaminha os alertas do broker (`app/alert/created`) para o browser por WebSocket (Laravel Reverb).

**Contrato:** [`docs/api/eapi-web.yaml`](../../docs/api/eapi-web.yaml) (29 endpoints, mais `POST /broadcasting/auth`)

**No relatório:** EAPI Web

Subscreve: `app/alert/created`. Não tem base de dados própria.

## Alertas em tempo real

O mesmo código corre em três serviços do `docker-compose.yml`:

| Serviço | Comando | O que faz |
|---|---|---|
| `eapi-web` | `php artisan serve` | API REST; `POST /broadcasting/auth` autoriza o canal `private-users.{userId}` só ao dono do JWT (`routes/channels.php`) |
| `eapi-alerts-listener` | `php artisan alerts:listen` | ouve `app/alert/created` e, por cada alerta válido, dispara o evento `AlertCreated` (`app/Services/AlertForwardService.php`) |
| `reverb` | `php artisan reverb:start` | servidor WebSocket; recebe os eventos e envia-os aos browsers subscritos |

Só pode haver um `eapi-alerts-listener` ([contrato MQTT](../../docs/mqtt/mqtt-contract.md), secção 2): com dois, cada alerta chegava duas vezes.
