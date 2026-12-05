# Guia de testes (Docker + Postman)

## 1. Preparar (uma vez)

```powershell
docker compose up -d --build
docker compose exec sapi-users php artisan db:seed      # cria demo@ (USER) e admin@ (ADMIN)
docker compose exec sapi-vehicles php artisan db:seed   # veículos do utilizador demo
```

| Conta | E-mail | Palavra-passe | Papel |
|---|---|---|---|
| Utilizador | `demo@carmotocare.pt` | `demo1234` | `USER` |
| Administrador | `admin@carmotocare.pt` | `admin1234` | `ADMIN` |

São contas diferentes: o papel vai no claim `role` do JWT. Para promover outra conta:
`docker compose exec sapi-users php artisan users:role ana@carmotocare.pt ADMIN`.

## 2. Testes automáticos (PHPUnit, sem rede nem broker)

```powershell
docker compose exec sapi-users     php artisan test
docker compose exec sapi-vehicles  php artisan test
docker compose exec sapi-workshops php artisan test
docker compose exec ms-obd         php artisan test
docker compose exec ms-alerts      php artisan test   # só /health: o serviço ainda não tem lógica
docker compose exec eapi-web       php artisan test
docker compose exec eapi-web       php artisan test --filter="SapiUsersClientTest|AdminTest"
```

Elastic bridge (biblioteca standard, não precisa de Elasticsearch):

```powershell
python elastic-bridge/tests/test_bridge.py
```

## 3. Elasticsearch + Kibana

```powershell
docker compose --profile elastic up -d
docker compose --profile simulator up obd-simulator     # outro terminal: gera telemetria
docker compose logs -f elastic-bridge                   # "Indexados N/N documento(s)"
```

Verificações rápidas:

```powershell
curl.exe http://localhost:9200/_cluster/health
curl.exe "http://localhost:9200/carmotocare-events/_count"
curl.exe "http://localhost:9200/carmotocare-events/_search?size=3&sort=@timestamp:desc"
```

Kibana: <http://localhost:5601/app/discover>.

## 4. Postman

Importar `docs/api/CarMotoCare_postman_collection.json` e correr (Runner) por ordem:

- **0. Saúde** – todos os serviços.
- **1–2** – registo, login, veículos (conta criada na coleção).
- **5. Utilizador vs Administrador** – faz login com as duas contas e guarda `demoToken` e `adminToken`.
  Confirma que o USER recebe **403** em todas as rotas `/admin/*`, que sem token ou com token inválido é **401**
  e que o ADMIN vê `/admin/stats`, `/admin/users` (filtros `q` e `role`) e os veículos de um utilizador.
- **6. Elasticsearch + Kibana** – só passa com o perfil `elastic` ligado (secção 3).

Na CLI (opcional): `newman run docs/api/CarMotoCare_postman_collection.json --folder "5. Utilizador vs Administrador (EAPI Web) — correr por ordem"`.

## 5. Antes do commit

```powershell
git status                 # o .env NÃO deve aparecer (está no .gitignore)
git add -A
git commit -m "test: admin vs utilizador, Elastic e coleção Postman"
```
