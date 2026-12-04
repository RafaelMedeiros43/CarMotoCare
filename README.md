<div align="center">

# 🚗 CarMotoCare 🏍️

**A manutenção do teu carro e da tua mota, sempre em dia.**

Regista os teus veículos, acompanha manutenções, prazos e custos, e recebe um alerta no momento
em que uma peça precisa de atenção, com a quilometragem a chegar diretamente do veículo.

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![React](https://img.shields.io/badge/React-19-61DAFB?logo=react&logoColor=black)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-17-4169E1?logo=postgresql&logoColor=white)
![RabbitMQ](https://img.shields.io/badge/RabbitMQ-MQTT-FF6600?logo=rabbitmq&logoColor=white)
![Docker](https://img.shields.io/badge/Docker-Compose-2496ED?logo=docker&logoColor=white)
![Estado](https://img.shields.io/badge/estado-em%20desenvolvimento-yellow)

</div>

---

## Sobre

Quem tem um carro ou uma mota sabe como é fácil esquecer a troca do óleo, o fim do seguro ou o
pagamento do IUC. O CarMotoCare junta tudo num só sítio: cada utilizador tem a sua garagem, e a
aplicação sabe quando cada peça foi trocada e de quantos em quantos quilómetros deve voltar a ser.

Um dispositivo OBD ligado ao veículo envia a quilometragem pela rede. Quando uma peça se aproxima
do fim do intervalo de manutenção, o alerta aparece no browser na hora, sem recarregar a página.

## Funcionalidades

- 👤 **Contas**: registo e início de sessão com tokens JWT.
- 🚘 **Garagem**: carros e motos, cada um com as suas peças e intervalos de manutenção.
- 🔧 **Manutenções**: histórico de intervenções, com as peças trocadas e a quilometragem.
- 📅 **Prazos legais**: IUC, seguro e outros prazos de cada veículo.
- 💶 **Custos**: despesas por veículo e por categoria.
- 📡 **Monitorização OBD**: a quilometragem chega do dispositivo por MQTT e é validada antes de ser
  guardada.
- 🔔 **Alertas em tempo real**: quando uma peça se aproxima do limite, o aviso aparece no sino
  da aplicação através de WebSocket.
- 🗺️ **Oficinas**: pesquisa de oficinas próximas com dados do OpenStreetMap.



## Como funciona

O sistema segue uma arquitetura **API-led com eventos**. O browser fala apenas com a Experience API;
as System APIs guardam os dados; e dois microserviços reagem às leituras do dispositivo OBD através
de um broker MQTT.

```mermaid
flowchart LR
    subgraph Cliente
        B[Browser<br/>React]
    end
    subgraph Veículo
        OBD[Dispositivo OBD]
    end

    B -- HTTP / WebSocket --> N[Nginx]
    N --> E[EAPI Web]
    N --> R[Reverb<br/>WebSocket]

    E --> SU[SAPI Utilizadores]
    E --> SV[SAPI Veículos]
    E --> SW[SAPI Oficinas]
    SU --> DB[(PostgreSQL)]
    SV --> DB

    OBD -- MQTT --> MQ{{RabbitMQ}}
    MQ --> MO[ms-obd<br/>valida leituras]
    MO --> SV
    MO -- estado do veículo --> MQ
    MQ --> MA[ms-alerts<br/>cria alertas]
    MA --> SV
    MA -- alerta criado --> MQ
    MQ --> E
    E --> R
```

O fluxo de um alerta: o OBD envia a quilometragem → o **ms-obd** valida-a e atualiza o veículo →
o **ms-alerts** verifica as peças e cria o alerta → a **EAPI** recebe o evento e entrega-o ao
**Reverb** → o browser do dono do veículo mostra-o no sino. Uma vez por dia (às 08:00), o **ms-alerts**
também cria os alertas por data (IUC, seguro, inspeção e peças com intervalo em meses), que chegam ao sino
pelo mesmo caminho.

## Tecnologias

| Camada | Tecnologia |
|---|---|
| Frontend | React 19 · Vite · Laravel Echo |
| Backend | Laravel 13 (PHP 8.3) · Laravel Reverb |
| Dados | PostgreSQL 17 |
| Mensagens | RabbitMQ 4 com MQTT |
| Infraestrutura | Docker Compose · Nginx |
| Contratos | OpenAPI 3.0.3 · contrato MQTT |

## Início rápido

É preciso ter apenas o **Git** e o **Docker** (com o Compose v2). PHP, Node e PostgreSQL correm dentro
dos contentores.

```bash
git clone https://github.com/RafaelMedeiros43/CarMotoCare.git
cd CarMotoCare
cp .env.example .env
```

No `.env`, preencher o `JWT_SECRET` (por exemplo com `openssl rand -hex 32`) e escolher as
palavras-passe da base de dados e do RabbitMQ. Depois:

```bash
docker compose up -d --build
```

Abrir **http://localhost** e criar uma conta. O primeiro arranque pode demorar alguns minutos.

> Instalação detalhada, testes, simulador OBD, reset da base e resolução de problemas:
> **[Guia de desenvolvimento](docs/development.md)**.

## Estado do projeto

- [x] Contas e autenticação
- [x] Veículos, peças e manutenções
- [x] Prazos legais e custos
- [x] Pesquisa de oficinas
- [x] Leituras OBD por MQTT (com simulador)
- [x] Alertas por quilometragem em tempo real
- [x] Alertas por data (IUC, seguro, inspeção)
- [x] Inspeções
- [ ] TLS no broker e HTTPS

## Documentação

| Documento | Conteúdo |
|---|---|
| [Guia de desenvolvimento](docs/development.md) | Instalar, correr, testar e manter |
| [Arquitetura](docs/architecture/architecture.md) | Serviços, responsabilidades e fluxos |
| [Contratos da API](docs/api/) | OpenAPI de cada serviço e coleção Postman |
| [Modelo de dados](docs/data/data-model.md) | Tabelas, regras de domínio e diagrama ER |
| [Contrato MQTT](docs/mqtt/mqtt-contract.md) | Tópicos, mensagens e permissões do broker |

<details>
<summary><b>Correspondência relatório ↔ código</b></summary>

| No relatório | No código |
|---|---|
| EAPI Web | `backend/eapi-web` |
| SAPI Utilizadores | `backend/sapi-users` |
| SAPI Veículos | `backend/sapi-vehicles` |
| SAPI Oficinas | `backend/sapi-workshops` |
| Microserviço OBD | `backend/ms-obd` |
| Microserviço Manutenção e Alertas | `backend/ms-alerts` |
| Dispositivo OBD Simulado | `obd-simulator` |

</details>

## Equipa

Desenvolvido pelo **Grupo 2** para a cadeira de **Engenharia de Software**, ano letivo 2026/2027.
