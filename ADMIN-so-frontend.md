# Admin só com o backend que já existe

Não precisa de nenhuma alteração no backend. Usa só estas rotas da EAPI Web (já em `main`):
`GET /admin/stats`, `GET /admin/users` (com `X-Total-Count`) e `GET /admin/users/{id}/vehicles`

Tudo do admin está em `frontend/src/pages/admin/`:
Admin.jsx, KibanaCard.jsx, SignupsChart.jsx, VehiclesSection.jsx, AccountsSection.jsx, AdminOnly.jsx, adminApi.js, adminLib.js, admin.css
Fora da pasta só mudam: App.jsx (rota), components/layout/AppShell.jsx (menu só para ADMIN), components/ui/Icons.jsx e api/client.js (`requestWithTotal`)


Ficar admin: `docker compose exec sapi-users php artisan users:role o-teu@email.pt ADMIN` (depois termina a sessão e entra outra vez)

## Kibana dentro da página (iframe)

Em `/admin` o cartão "Dados a passar no broker" mostra o Kibana (Discover, últimos 15 min, a atualizar de 10 em 10 s) sem sair do site

Alterações:
- `docker-compose.yml`: serviço `kibana` com `SERVER_SECURITYRESPONSEHEADERS_DISABLEEMBEDDEDCONTENTRESTRICTION: "true"` (uma linha; sem isto o Kibana recusa ser mostrado noutra página)
- `frontend/src/pages/admin/KibanaCard.jsx`, `kibanaConfig.js`, `Admin.jsx`, `admin.css`

Aplicar: copiar os ficheiros, depois `docker compose --profile elastic up -d --build` (recria o Kibana com a nova opção e o nginx com o front)
Se o Kibana estiver desligado, o cartão avisa em vez de mostrar uma moldura vazia

Usar um dashboard em vez do Discover:
1. Kibana → Dashboards → Create dashboard → adicionar gráficos (por exemplo, contagem por `kind` e eventos ao longo do tempo, com a data view "CarMotoCare — dados a passar") → guardar
2. Abrir o dashboard, copiar o link e acrescentar `?embed=true` antes do `#` (ou `&embed=true`)
3. Colar em `KIBANA_EMBED_URL` no `kibanaConfig.js`

Nota: o Kibana não tem autenticação, quem abrir http://localhost:5601 vê os dados, mas so aparece para os admins
