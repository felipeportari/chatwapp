# ChatWapp

Atendimento ao cliente por WhatsApp para várias empresas na mesma instalação. Cada empresa tem seus
usuários (admin, supervisor e atendente), setores, conexões (números de WhatsApp), conversas com protocolo,
fila, transferência, notas internas, respostas rápidas, etiquetas, horário de atendimento, mensagens
automáticas e painel com indicadores. O painel da plataforma cadastra as empresas e mostra só contagens.

- **Stack:** Laravel 13, Filament 5 (Livewire 4), PostgreSQL, Redis, Laravel Reverb, Pest, Pint e Larastan.
- **WhatsApp:** Evolution API v2.3.8 em Docker (Baileys, pareamento por QR Code). Fixada nessa versão: da 2.4.0
  em diante a API exige licença e responde `503 LICENSE_REQUIRED` sem ela.
- **Isolamento:** toda tabela de negócio tem `tenant_id`, escopo global obrigatório, chaves estrangeiras compostas
  e uma suíte de testes só de isolamento (`tests/Isolation`). Detalhes em [docs/decisions.md](docs/decisions.md).

## Requisitos

- PHP 8.3 ou mais novo com as extensões `pdo_pgsql`, `pgsql`, `sodium`, `intl`, `mbstring`, `bcmath`,
  `fileinfo`, `gd`, `zip`, `curl` e `openssl`. No Windows, confira se `extension=pdo_pgsql` está ativo no
  `php.ini` (sem ela o app não conecta ao banco).
- `upload_max_filesize` e `post_max_size` de pelo menos `20M` no `php.ini`: os anexos vão até 16 MB.
- Composer 2, Node 22 e Docker com Compose.

## Instalação

1. Antes de subir os containers, veja as portas em uso. O `compose.yaml` publica Postgres em `5434`, Redis em
   `6381` e Evolution em `8081`. Se alguma estiver ocupada, troque `FORWARD_DB_PORT`, `FORWARD_REDIS_PORT` ou
   `FORWARD_EVOLUTION_PORT` (e as portas correspondentes do app) no `.env`.

   ```bash
   docker ps --format "table {{.Names}}\t{{.Ports}}"
   ```

2. Configure o ambiente. Troque `EVOLUTION_API_KEY` por uma sequência longa e aleatória: ela é a chave global
   da Evolution e só o app deve conhecê-la.

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

3. Suba a infraestrutura. Na primeira vez o Postgres cria também os bancos `evolution` e `chatwapp_testing`.

   ```bash
   docker compose up -d
   ```

4. Instale as dependências e gere os assets. O `filament:assets` publica o JavaScript da tela de atendimento
   (`public/js/app`, fora do git); rode de novo sempre que mudar `resources/js/filament`.

   ```bash
   composer install
   npm install
   npm run build
   php artisan filament:assets
   ```

5. Crie as tabelas e os dados de demonstração.

   ```bash
   php artisan migrate --seed
   ```

6. Rode os processos (um terminal para cada, ou um gerenciador de processos):

   ```bash
   php artisan serve --port=8000
   php artisan reverb:start --port=8090
   php artisan queue:work --queue=broadcasts,webhooks,messages,default,media
   php artisan schedule:work
   ```

   A ordem das filas importa: eventos de tela primeiro, depois webhooks, envios e, por último, download de mídia.

7. Acesse `http://localhost:8000/app` (empresas) e `http://localhost:8000/admin` (plataforma).

## Contas de demonstração

Todas com a senha `password`. O seeder não roda em produção.

| Painel | E-mail | Papel |
|---|---|---|
| Plataforma (`/admin`) | `admin@chatwapp.local` | Administrador da plataforma |
| Acme Materiais de Construção (`/app`) | `ana@acme.test` | Admin |
| | `sergio@acme.test` | Supervisor (Comercial, Suporte) |
| | `carla@acme.test` | Atendente (Comercial) |
| | `diego@acme.test` | Atendente (Suporte) |
| Bella Clínica Odontológica (`/app`) | `beatriz@bella.test` | Admin |
| | `rafael@bella.test` | Atendente (Agendamento) |

Cada empresa vem com setores, etiquetas, respostas rápidas, horário de atendimento, textos de mensagens
automáticas (desligadas) e algumas conversas em cada situação.

## Conectar um número

As conexões de demonstração não existem na Evolution, então nada é enviado por elas. Para usar o WhatsApp:

1. Em **Conexões**, exclua a conexão de demonstração (ou use a vaga livre: o limite de demonstração é 2) e crie
   uma nova.
2. Clique em **Conectar** e leia o QR Code em *WhatsApp > Aparelhos conectados* no celular.
3. A Evolution precisa alcançar o app pela URL em `EVOLUTION_WEBHOOK_URL`. Com a Evolution no Docker e o app
   no host, use `http://host.docker.internal:8000` (padrão do `.env.example`).

O que já foi conferido contra a Evolution instalada e o que ainda depende de um número pareado está em
[docs/evolution-notes.md](docs/evolution-notes.md).

## Variáveis de ambiente

As principais, além das do Laravel:

| Variável | Para quê |
|---|---|
| `EVOLUTION_BASE_URL` | Endereço da Evolution visto pelo app (`http://localhost:8081`). |
| `EVOLUTION_API_KEY` | Chave global da Evolution. Usada só para criar, listar e excluir instâncias. |
| `EVOLUTION_WEBHOOK_URL` | Endereço do app visto pela Evolution. O caminho `/webhooks/evolution/{token}` é acrescentado. |
| `EVOLUTION_TIMEOUT`, `EVOLUTION_CONNECT_TIMEOUT`, `EVOLUTION_RETRIES` | Tempo limite e novas tentativas das chamadas (padrão 15 s, 5 s e 2). |
| `REVERB_*` e `VITE_REVERB_*` | Servidor de tempo real (porta 8090) e o que o navegador usa para se conectar. |
| `DB_*`, `REDIS_*`, `FORWARD_*` | Postgres e Redis do `compose.yaml` e as portas publicadas no host. |

O banco e o app trabalham em UTC. Cada empresa escolhe o próprio fuso em **Configurações**; o painel da
plataforma usa `America/Sao_Paulo`.

## Testes e qualidade

Os testes usam o banco `chatwapp_testing` no mesmo Postgres e nunca chamam a Evolution de verdade (as respostas
vêm de `tests/Fixtures/evolution`).

```bash
php artisan test --parallel
vendor/bin/pint --test
vendor/bin/phpstan analyse --memory-limit=1G
```

- `tests/Isolation`: uma empresa tentando ler, alterar ou receber dados de outra, por tela, webhook, fila e
  tempo real.
- `tests/Arch`: regras de arquitetura (todo model de negócio com `BelongsToTenant`, travessia entre empresas só
  nos pontos permitidos, nada de `DB::table` ou `withoutGlobalScopes` no código do app).

## Produção

- `APP_ENV=production`, `APP_DEBUG=false`, HTTPS, e `php artisan config:cache`, `route:cache`, `view:cache` e
  `filament:optimize` a cada deploy.
- Não rode o seeder. Crie o administrador da plataforma com `php artisan platform:create-admin` (a senha é
  pedida no terminal) e cadastre as empresas pelo painel `/admin`.
- Mantenha os workers sempre de pé (Supervisor ou systemd) com a mesma ordem de filas, e o agendador com
  `* * * * * php artisan schedule:run`. Ele reconcilia o estado das conexões a cada 5 minutos e apaga os
  eventos brutos de webhook com mais de 14 dias.
- Reverb atrás do proxy com WebSocket (`wss`), ajustando `REVERB_HOST`, `REVERB_PORT` e `REVERB_SCHEME` para o
  endereço público. Reinicie Reverb e workers a cada deploy (`php artisan reverb:restart`, `queue:restart`).
- `upload_max_filesize` e `post_max_size` de pelo menos `20M`, e o mesmo limite no proxy (`client_max_body_size`).
- **Esconda o caminho do webhook nos logs.** O token em `/webhooks/evolution/{token}` identifica a conexão; não
  deixe ele no log de acesso do proxy. No nginx, por exemplo, use um `location /webhooks/evolution/` com
  `access_log off` ou um `log_format` que grave só o prefixo.
- A Evolution não deve ficar exposta na internet: só o app fala com ela. Guarde a chave global como segredo e
  mantenha a imagem fixada em `v2.3.8`.
- Senhas fortes para Postgres e Redis, e backup dos volumes `postgres-data` e `evolution-instances` (este guarda
  as sessões do WhatsApp; sem ele, todos os números precisam ser pareados de novo).

## Documentação

- [docs/decisions.md](docs/decisions.md): decisões de modelo, isolamento, fluxo de atendimento e relatórios.
- [docs/evolution-notes.md](docs/evolution-notes.md): rotas, payloads e comportamentos da Evolution instalada.
