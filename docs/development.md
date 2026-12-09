# Guia de desenvolvimento

Tudo o que é preciso para instalar, correr, testar e manter o CarMotoCare no teu computador. A
apresentação do projeto está no [README](../README.md) e o desenho completo em [`docs/`](README.md).

## Índice

- [Arrancar com Docker](#arrancar-com-docker)
- [Dia a dia](#dia-a-dia)
- [Broker MQTT](#broker-mqtt)
- [Alertas em tempo real](#alertas-em-tempo-real)
- [Testes](#testes)
- [Base de dados](#base-de-dados)
- [Partilhar a aplicação (Cloudflare Tunnel)](#partilhar-a-aplicação-cloudflare-tunnel)
- [Problemas frequentes](#problemas-frequentes)
- [Estrutura](#estrutura)
- [Convenções](#convenções)
- [Regras de Git](#regras-de-git)

## Arrancar com Docker

### Requisitos

- Git
- Docker com o Docker Compose v2 (`docker compose`, sem hífen). No Windows e no macOS: Docker Desktop.
  Testado em Linux com Docker 29.1 e Compose 2.40.
- Portas livres: 80 (pode mudar-se, ver abaixo), 5432, 1883, 15672 e 8080 a 8085.

Não é preciso instalar PHP, Composer, Node nem PostgreSQL: correm dentro dos contentores.

### Primeiro arranque

Todos os comandos correm na pasta raiz do projeto.

1. Obter o código:

   ```bash
   git clone <url-do-repositório> carmotocare
   cd carmotocare
   ```

2. Criar o ficheiro de configuração:

   ```bash
   cp .env.example .env
   ```

3. Gerar o segredo dos tokens de sessão:

   ```bash
   openssl rand -hex 32
   ```

   Copiar o resultado para a linha `JWT_SECRET=` do `.env`. **Sem isto o login não funciona.**
   No Windows, o `openssl` está disponível no Git Bash.

4. No mesmo `.env`, escolher as palavras-passe `POSTGRES_PASSWORD` e `RABBITMQ_DEFAULT_PASS`
   **antes** do primeiro arranque. Se a porta 80 estiver ocupada, mudar `HTTP_PORT` (por exemplo `8000`).
   As palavras-passe dos utilizadores MQTT (ver [Broker MQTT](#broker-mqtt)) e o `REVERB_APP_SECRET` (ver
   [Alertas em tempo real](#alertas-em-tempo-real)) podem ficar com os valores de exemplo em desenvolvimento.

5. Construir e arrancar:

   ```bash
   docker compose up -d --build
   ```

   No primeiro arranque cada serviço instala as suas dependências e as SAPIs criam as tabelas. Pode
   demorar vários minutos. Acompanhar com `docker compose logs -f` (sair com `Ctrl+C`).

### Confirmar que funciona

```bash
docker compose ps
```

Todos os serviços devem aparecer como `Up`. O `rabbitmq-init` não aparece na lista porque só cria os
utilizadores do broker e termina (`docker compose ps -a` mostra-o como `Exited (0)`). Depois:

| Endereço | O que é |
|---|---|
| http://localhost | Site (com `HTTP_PORT=8000`: http://localhost:8000) |
| http://localhost/api/health | EAPI Web através do Nginx: responde `{"status":"UP"}` |
| http://localhost:15672 | Consola do RabbitMQ (utilizador e palavra-passe do `.env`) |

Para experimentar, criar uma conta no site em «Criar conta», ou carregar os
[dados de demonstração](#dados-de-demonstração).

Cada serviço também responde em `/health` só no próprio computador:

| Serviço | Porta |
|---|---|
| `eapi-web` | 8080 |
| `sapi-vehicles` | 8081 |
| `sapi-users` | 8082 |
| `sapi-workshops` | 8083 |
| `ms-obd` | 8084 |
| `ms-alerts` | 8085 |

A base de dados está em `localhost:5432`.

A EAPI Web tem duas cópias atrás do Nginx (load balancing, ver [`infra/README.md`](../infra/README.md)).
Só a `eapi-web` tem a porta 8080; a `eapi-web-2` não publica porta e só o Nginx lhe chega. Para ver os
pedidos a repartir-se: `docker compose logs -f eapi-web eapi-web-2` e navegar no site.

## Dia a dia

| Quero... | Comando |
|---|---|
| Ligar | `docker compose up -d` |
| Desligar (mantém os dados) | `docker compose stop` |
| Ver o estado | `docker compose ps` |
| Ver os registos de um serviço | `docker compose logs -f eapi-web` |
| Reiniciar um serviço | `docker compose restart eapi-web` |

As alterações ao código PHP têm efeito imediato. Nos outros casos:

| O que mudou | O que fazer |
|---|---|
| Frontend (`frontend/`) | `docker compose up -d --build nginx` |
| `backend/Dockerfile` ou `docker-entrypoint.sh` | `docker compose up -d --build` |
| `.env` da raiz | `docker compose up -d` |
| `.env` de um serviço | `docker compose restart <serviço>` (na EAPI Web: `docker compose restart eapi-web eapi-web-2`) |
| `composer.json` ou `composer.lock` | `docker compose exec <serviço> composer install` |
| Migrações novas | `docker compose restart sapi-users sapi-vehicles` |

### Depois de um `git pull`

```bash
docker compose up -d --build
```

Depois, conforme o que veio no `pull`:

- dependências novas: `composer install` no serviço (tabela acima). O arranque só instala dependências
  quando a pasta `vendor/` está vazia;
- migrações novas: reiniciar as SAPIs;
- variáveis novas num `.env.example`: acrescentá-las à mão ao `.env` correspondente, que não é
  substituído.

> **Utilizadores do broker:** um `.env` anterior a esta configuração não os tem. É preciso preencher as
> variáveis `MQTT_*` e `OBD_*` do [`.env.example`](../.env.example); sem isso o `rabbitmq-init` falha e o
> `ms-obd-consumer` não arranca. Na primeira atualização o RabbitMQ também começa do zero (perde as filas e
> os utilizadores criados à mão); os dados da aplicação não mudam.

> **Alertas em tempo real:** um `.env` anterior não tem as variáveis `REVERB_*`. Acrescentá-las a partir do
> [`.env.example`](../.env.example), instalar as dependências novas da EAPI e reconstruir o Nginx (a chave vai
> para o JavaScript do site):
>
> ```bash
> docker compose exec eapi-web composer install
> docker compose up -d --build
> ```

### Desenvolver o frontend com atualização automática

Opcional. Precisa de Node 22 no computador e do Docker ligado (o `/api` é reencaminhado para a porta 8080).

```bash
cd frontend
npm install
npm run dev
```

Neste modo o ecrã de login tem o botão «Seguinte», que entra com **dados falsos**. Para testar a
aplicação a sério, iniciar sessão com uma conta. Os alertas em tempo real não funcionam neste modo (o Reverb
só é acessível através do Nginx): usar o site do Docker.

## Broker MQTT

Cada cliente entra no RabbitMQ com o seu utilizador e só pode usar os seus tópicos
([contrato MQTT](mqtt/mqtt-contract.md), secção 1). O anónimo é recusado, e o `admin` serve só para a
consola. O serviço `rabbitmq-init` cria os utilizadores e as permissões em cada arranque, a partir do `.env`:

| Variáveis | Utilizador |
|---|---|
| `MQTT_MS_OBD_USER` e `MQTT_MS_OBD_PASSWORD` | `ms-obd` |
| `MQTT_MS_ALERTS_USER` e `MQTT_MS_ALERTS_PASSWORD` | `ms-alerts` |
| `MQTT_EAPI_USER` e `MQTT_EAPI_PASSWORD` | `eapi` |
| `MQTT_DEVICES` | um por dispositivo OBD: `deviceId:palavra-passe`, separados por vírgulas |

Os nomes dos três serviços são fixos. As palavras-passe dos dispositivos não podem ter `,` nem `:`.

- **Novo dispositivo ou palavra-passe nova:** mudar o `.env` e correr `docker compose up -d`. Emparelhar um
  dispositivo na app não o cria no broker.
- **Retirar um dispositivo** da `MQTT_DEVICES` não apaga o utilizador: apagá-lo com
  `docker compose exec rabbitmq rabbitmqctl delete_user <deviceId>`.
- **Verificar as permissões** (o `ms-obd` tem de ter arrancado pelo menos uma vez):

  ```bash
  docker compose run --rm rabbitmq-check
  ```

O TLS (porta 8883) ainda não está configurado: a porta 1883 só está aberta no próprio computador.

## Alertas em tempo real

Quando o `ms-alerts` cria um alerta, o browser recebe-o sem recarregar a página: aparece no sino da barra
superior ([contrato MQTT](mqtt/mqtt-contract.md), secção 5). Dois serviços tratam disto:

| Serviço | O que faz |
|---|---|
| `eapi-alerts-listener` | ouve `app/alert/created` no broker (utilizador `eapi`) e entrega cada alerta ao Reverb |
| `reverb` | servidor WebSocket (Laravel Reverb); o browser liga-se a ele pelo Nginx, em `/app` |

Cada utilizador só recebe os seus alertas: o canal é privado, e a EAPI só autoriza o dono (com o JWT).

As variáveis `REVERB_APP_ID`, `REVERB_APP_KEY` e `REVERB_APP_SECRET` do `.env` têm de ser iguais nos três
serviços que as usam, e o compose trata disso. A chave é pública (vai para o JavaScript do site); mudá-la
obriga a `docker compose up -d --build nginx`.

## Testes

Com os contentores ligados:

```bash
docker compose exec eapi-web php artisan test
docker compose exec sapi-users php artisan test
docker compose exec sapi-vehicles php artisan test
docker compose exec sapi-workshops php artisan test
docker compose exec ms-obd php artisan test
docker compose exec ms-alerts php artisan test
```

Cada SAPI com base de dados tem uma base só para testes (`carmotocare_test_users` e
`carmotocare_test_vehicles`), apagada e recriada a cada execução. A base de desenvolvimento nunca é usada:
o `phpunit.xml` aponta para a base de testes e o `tests/TestCase.php` recusa correr noutra base. Usa-se
PostgreSQL e não SQLite porque as migrações usam funcionalidades do PostgreSQL.

As bases de testes são criadas quando o volume do PostgreSQL é criado. Num volume anterior a essa
funcionalidade, criar uma vez à mão (trocar `carmotocare` se o `POSTGRES_USER` for outro):

```bash
docker compose exec postgres createdb -U carmotocare carmotocare_test_users
docker compose exec postgres createdb -U carmotocare carmotocare_test_vehicles
```

Notas para quem escreve testes:

- usar `use RefreshDatabase;` em cada classe de testes que mexa na base (ver os exemplos em
  `tests/Feature/UserModelTest.php` e `tests/Feature/DatabaseRulesTest.php`);
- nos testes da sapi-vehicles a tabela `users` existe (criada por `tests/database/migrations`), mas não há
  modelo `User`: inserir com `DB::table('users')->insert(...)`;
- cada teste corre numa transação que nunca é confirmada, por isso as FKs `DEFERRED` só são verificadas se o
  teste fizer `DB::statement('SET CONSTRAINTS ALL IMMEDIATE')`.

## Base de dados

### Dados de demonstração

Correr **uma vez**, numa base ainda sem estes dados e por esta ordem (os veículos pertencem ao utilizador
de demonstração):

```bash
docker compose exec sapi-users php artisan db:seed
docker compose exec sapi-vehicles php artisan db:seed
```

Contas criadas: `demo@carmotocare.pt` com a palavra-passe `demo1234` e o administrador `admin@carmotocare.pt`
com `admin1234`. Só para desenvolvimento: não carregar numa instalação exposta na Internet.

### Administradores

Cada conta tem um papel, `USER` (por defeito) ou `ADMIN`, que vai no claim `role` do JWT. Os endpoints
`GET /admin/...` da EAPI (`/admin/stats`, `/admin/users`, `/admin/users/{userId}`,
`/admin/users/{userId}/vehicles`) só respondem a administradores (403 aos outros). Nenhum endpoint muda o papel;
o primeiro administrador cria-se na SAPI (depois de `docker compose restart sapi-users`, para correr a migração):

```bash
docker compose exec sapi-users php artisan users:role ana@carmotocare.pt ADMIN
docker compose exec sapi-users php artisan users:role ana@carmotocare.pt USER   # recusa retirar o último ADMIN, salvo com --force
```

A pessoa tem de iniciar sessão outra vez para o novo token trazer o papel. O papel do JWT é uma cópia do momento do
login: quem o perde mantém o acesso até o token expirar (`JWT_TTL_SECONDS`, 1 h por defeito). Contratos em
[`api/eapi-web.yaml`](api/eapi-web.yaml) e [`api/sapi-users.yaml`](api/sapi-users.yaml).

### Reset

A sapi-users e a sapi-vehicles partilham a mesma base e o mesmo schema (`public`), e `vehicles.user_id` tem
chave estrangeira para `users` ([modelo de dados](data/data-model.md), D3). Por isso **não se usa
`php artisan migrate:fresh`**: corrido numa SAPI, apagava também as tabelas da outra.

> **Atenção:** os comandos seguintes apagam todos os dados da base de desenvolvimento.

Correr um de cada vez (trocar `carmotocare` se o `POSTGRES_USER` ou o `POSTGRES_DB` forem outros):

```bash
docker compose exec postgres psql -U carmotocare -d carmotocare -c "DROP SCHEMA public CASCADE; CREATE SCHEMA public;"
```

Recriar a tabela `users` e esperar que a SAPI esteja pronta:

```bash
docker compose restart sapi-users
docker compose up -d --wait sapi-users
```

Recriar as tabelas dos veículos:

```bash
docker compose restart sapi-vehicles
```

`migrate:rollback` segue a ordem inversa: primeiro na sapi-vehicles, depois na sapi-users. Ao contrário, o
rollback da sapi-users para com um erro, porque `users` não pode ser apagada enquanto `vehicles` existir.

Para apagar **tudo** (base de dados, RabbitMQ e dependências instaladas) e voltar ao primeiro arranque:

```bash
docker compose down -v
docker compose up -d --build
```

## Partilhar a aplicação (Cloudflare Tunnel)

Opcional. Cria um endereço público temporário para a aplicação que está no teu computador, útil para a
mostrar a alguém ou abrir no telemóvel.

1. Instalar o `cloudflared`
   ([instruções](https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/downloads/)).
2. Com a aplicação ligada, correr (usar a porta definida em `HTTP_PORT`):

   ```bash
   cloudflared tunnel --url http://localhost:80
   ```

3. Abrir o endereço `https://....trycloudflare.com` que aparece no terminal. Desligar com `Ctrl+C`.

> **Atenção:** quem tiver o endereço consegue aceder, e a aplicação está em modo de desenvolvimento.
> Ligar o túnel só quando for preciso. O endereço muda sempre que o `cloudflared` é reiniciado. O
> instalador descarregado não deve ir para o repositório.

## Problemas frequentes

| Sintoma | Causa provável | Solução |
|---|---|---|
| O login dá erro | `JWT_SECRET` vazio ou com menos de 32 caracteres | Preencher no `.env` da raiz e correr `docker compose up -d` |
| O PostgreSQL não arranca | Não existe `.env` na raiz ou a palavra-passe está vazia | Fazer os passos 2 a 4 do primeiro arranque |
| `port is already allocated` | Outra aplicação usa a porta | Para o site, mudar `HTTP_PORT`; para as outras, fechar essa aplicação |
| `sapi-users is unhealthy` no primeiro arranque | A instalação das dependências demorou mais do que o tempo de espera | Esperar um pouco e repetir `docker compose up -d` |
| O site abre mas o `/api` dá 502 | As duas cópias da EAPI estão em baixo ou ainda a arrancar (com uma só em baixo, o Nginx usa a outra) | Ver `docker compose ps eapi-web eapi-web-2` e `docker compose logs eapi-web eapi-web-2`. O Nginx volta a encontrá-las sozinho até 10 s depois de arrancarem |
| `Class ... not found` depois de um `pull` | Dependências novas por instalar | `docker compose exec <serviço> composer install` |
| Mudei a palavra-passe da base e deixou de ligar | O volume foi criado com a antiga | Repor a antiga, ou `docker compose down -v` (apaga os dados) |
| Os testes dizem que a base de testes não existe | Volume antigo | Criar as bases (ver [Testes](#testes)) |
| No Linux não consigo editar o `.env` de um serviço | Os contentores correm como `root` | `sudo chown -R "$(id -u):$(id -g)" backend` |
| O simulador OBD não arranca com o `docker compose up` | Está no perfil `simulator`, fora do arranque normal | `docker compose --profile simulator up obd-simulator` (ver [`obd-simulator/README.md`](../obd-simulator/README.md)) |
| `service "rabbitmq-init" didn't complete successfully` | Falta ou está errada uma variável `MQTT_*` no `.env` | Ver `docker compose logs rabbitmq-init`, corrigir e repetir `docker compose up -d` |
| O simulador é recusado pelo broker | O `OBD_DEVICE_ID` não está na `MQTT_DEVICES` ou a palavra-passe é diferente | Acertar o `.env` e correr `docker compose up -d` |
| Os alertas novos só aparecem ao recarregar a página | Faltam as `REVERB_*` no `.env`, o Nginx foi construído com outra chave, ou o `reverb`/`eapi-alerts-listener` está em baixo | Ver `docker compose logs reverb eapi-alerts-listener`; depois `docker compose up -d --build nginx` |
| O Kibana / Elasticsearch não arrancam com o `docker compose up` | Estão no perfil `elastic`, fora do arranque normal | `docker compose --profile elastic up -d` (ver [`elastic-bridge/README.md`](../elastic-bridge/README.md)) |
| O ms-obd descarta as leituras do simulador (V5) | `SPEED_FACTOR` alto para o limite de velocidade do ms-obd | Subir `MAX_SPEED_KMH` em `backend/ms-obd/.env` e reiniciar o `ms-obd-consumer` (ver [`obd-simulator/README.md`](../obd-simulator/README.md)) |

## Estrutura

```
carmotocare/
├── docs/            desenho da fase 2 (contratos OpenAPI, arquitetura, modelo de dados, MQTT)
├── infra/           configuração do Nginx, RabbitMQ e PostgreSQL
├── backend/
│   ├── eapi-web/        Experience API: REST + JWT + WebSocket (a única exposta)
│   ├── sapi-users/      contas e autenticação
│   ├── sapi-vehicles/   veículos, peças, prazos, manutenções, inspeções, alertas, OBD
│   ├── sapi-workshops/  pesquisa de oficinas (Overpass / OpenStreetMap)
│   ├── ms-obd/          valida leituras do OBD e atualiza a quilometragem
│   └── ms-alerts/       cria alertas por km e por data
├── frontend/        React + Vite
├── elastic-bridge/  ponte MQTT → Elasticsearch (observabilidade, opcional)
└── obd-simulator/   simulador do dispositivo OBD
```

## Convenções

- Código em inglês; textos da interface em português. Os nomes seguem os contratos em `docs/api/`.
- Em cada serviço Laravel: Controller → Request (validação) → Service (regras) → Model ou Client →
  Resource (JSON). Nada de lógica nos controllers.
- Erros no formato RFC 7807 (`Problem`), como nos contratos.
- Configuração só em `.env`; nunca fazer commit de palavras-passe.
- Se uma alteração mudar um contrato, o modelo de dados ou um tópico, atualiza o ficheiro em `docs/`
  no mesmo pull request.

## Regras de Git

- A `main` está protegida: tudo entra por pull request, revisto por outro membro.
- Uma branch por tarefa: `feature/<serviço>-<descrição>` (ex.: `feature/sapi-vehicles-crud`),
  `fix/<descrição>`, `docs/<descrição>`.
- Commits curtos com prefixo: `feat:`, `fix:`, `docs:`, `chore:`, `test:`.
