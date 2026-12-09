# Infraestrutura

Configuração que não é código de serviço. Preenche-se quando se fizer o `docker-compose.yml`.

- `nginx/`: load balancer / reverse proxy à frente da EAPI Web (REST e WebSocket). Serve o site React e
  reparte os pedidos `/api` por duas cópias iguais da EAPI Web (`eapi-web` e `eapi-web-2`), à vez (round robin).
  Se uma cópia falhar, fica de lado 10 s e os pedidos vão para a outra. O `/app` (WebSocket) vai para o
  único Reverb.
  - **Porque funciona com duas cópias:** a EAPI Web não guarda nada entre pedidos (login por JWT, sem sessão)
    e as duas montam a mesma pasta, com o mesmo `.env` e o mesmo `JWT_SECRET`: um token criado por uma é
    aceite pela outra.
  - **O que fica com uma só cópia:** o Reverb (guarda as ligações dos browsers), os consumidores MQTT (cada
    cópia receberia todas as mensagens e criaria alertas repetidos) e o `ms-alerts-scheduler` (a tarefa diária
    correria duas vezes).
  - **`resolve`:** o Nginx volta a perguntar ao DNS do Docker o IP de cada contentor de 10 em 10 s, por isso
    um contentor recriado não deixa o `/api` em 502.
  - **Ver a funcionar:** cada resposta da EAPI Web traz o cabeçalho `X-Instance` com o nome da cópia que a
    atendeu: no Postman, repetir `GET /api/health` e ver o valor alternar (separador Headers). Pela consola:
    `for i in {1..6}; do curl -sI http://localhost:8000/api/health | grep X-Instance; done` (com `HTTP_PORT=8000`).
    Também se vê em `docker compose logs -f eapi-web eapi-web-2`. Com
    `docker compose stop eapi-web-2` o site continua a funcionar.
- `rabbitmq/`: plugin MQTT ativo, utilizadores internos e permissões por tópico.
- `postgres/`: vazio. A base usa o schema `public` por defeito; as tabelas são criadas pelas migrações de sapi-users e sapi-vehicles.
