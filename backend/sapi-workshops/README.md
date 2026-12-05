# SAPI Oficinas

System API interna: pesquisa de oficinas próximas na Overpass API (OpenStreetMap). Sem base de dados.

**Contrato:** [`docs/api/sapi-workshops.yaml`](../../docs/api/sapi-workshops.yaml) (2 endpoints)

**No relatório:** SAPI Oficinas

Devolve 502 se a Overpass estiver indisponível.

## Configuração

No `.env` do serviço, `OVERPASS_URLS` é a lista de servidores Overpass, por ordem; se um falhar, tenta o seguinte. Quem já tinha `.env` tem de acrescentar a linha do `.env.example` (sem ela, o código usa servidores que hoje não respondem).

As respostas da Overpass ficam 24 h em cache (ficheiro), por ponto e raio exatos. Para começar do zero: `docker compose exec sapi-workshops php artisan cache:clear`.

A EAPI Web encaminha `GET /workshops` para aqui (só com sessão iniciada) e espera até 30 s.
