# Decisões

Decisões pequenas tomadas durante a implementação. Cada item diz o que foi decidido e por quê.

## Fase 1: base e tenancy

1. **Portas locais.** Na máquina de desenvolvimento, 5432, 5433, 3000 e 8080 já estavam ocupadas (outro
   Postgres e outra Evolution). O `compose.yaml` publica Postgres em **5434**, Redis em **6381** e Evolution em
   **8081**. Reverb usa **8090**. Tudo pode ser trocado pelas variáveis `FORWARD_*` e `REVERB_*` do `.env`.
2. **Versão da Evolution.** No dia da instalação (07/12/2026), a última tag estável no Docker Hub era
   `v2.3.8` (23/11/2026). As tags `2.4.0-rc*` exigem licença, então a `v2.3.8` ficou fixada. Ela responde
   sem `LICENSE_REQUIRED`.
3. **`predis/predis`.** O PHP de desenvolvimento (Windows) não tem a extensão `phpredis`. O Predis é o cliente
   Redis em PHP puro que o próprio Laravel suporta (`REDIS_CLIENT=predis`). Em produção com `phpredis` instalado,
   basta trocar a variável.
4. **Banco de testes.** Os testes rodam em Postgres real (`chatwapp_testing`, criado pelo
   `docker/postgres/init.sql`), não em SQLite. As chaves estrangeiras compostas e os índices parciais que
   garantem o isolamento só existem no Postgres.
5. **Horários.** O banco guarda tudo em UTC (`app.timezone = UTC`). O painel mostra as datas no fuso da
   empresa (`tenants.timezone`, padrão `America/Sao_Paulo`) através de `FilamentTimezone`. O painel da
   plataforma usa o padrão.
6. **Ponto único de travessia do escopo.** A classe `App\Tenancy\CrossTenant::run()` é a única forma de
   consultar sem o filtro de tenant. Ela não usa `withoutGlobalScopes()`: liga uma flag no `TenantContext` que
   o `TenantScope` respeita. Um teste de arquitetura limita quem pode chamá-la:
   - o middleware do painel `/admin`, que só roda depois da autenticação do guard `platform`;
   - o `CrossTenantUserProvider`, porque o login, o "lembrar-me" e a redefinição de senha buscam o usuário
     por e-mail ou id antes de existir tenant;
   - jobs de plataforma (`App\Jobs\Platform`) e comandos de plataforma (`App\Console\Commands\Platform`);
   - o resolvedor de instância do webhook (fase 2), que localiza a instância pelo hash do token.
7. **`TenantContext::run()` desliga a travessia.** Dentro de um `CrossTenant::run()`, entrar em
   `TenantContext::run($id)` volta a filtrar pelo tenant `$id`. Assim um job de plataforma que precise agir
   "como" uma empresa nunca enxerga as outras.
8. **Sem contexto, exceção.** O escopo lança `MissingTenantContextException` quando não há tenant explícito,
   não há usuário autenticado no guard `web` e a travessia não está ativa.
9. **Criação e alteração protegidas.** `BelongsToTenant` preenche `tenant_id` ao criar, recusa criar com o
   `tenant_id` de outra empresa e torna `tenant_id` imutável.
10. **Chaves estrangeiras compostas.** Toda tabela de negócio tem `UNIQUE (tenant_id, id)`. As relações entre
    tabelas de negócio usam FKs compostas `(tenant_id, x_id) → x(tenant_id, id)`, então o próprio banco
    recusa ligar, por exemplo, um setor da empresa B a um usuário da empresa A.
11. **Pivôs com `tenant_id`.** `department_user` (e `contact_tag`, na fase 6) também têm `tenant_id`, com
    pivot model que usa `BelongsToTenant`.
12. **Vazamento de contexto entre jobs.** O `TenantContext` é um binding `scoped`, que o container descarta
    entre jobs. O middleware `ScopeToTenant` restaura o estado anterior num `finally`. Para conexões que não
    são `sync`, ouvintes de `JobProcessing`, `JobProcessed` e `JobFailed` também zeram o contexto.
13. **E-mail único na plataforma.** A validação de e-mail do usuário consulta `users` inteira, de propósito:
    o login acontece antes de existir tenant. A consequência aceita é que o admin de uma empresa descobre
    que um e-mail já existe em outra empresa ao tentar cadastrá-lo.
14. **Convite em vez de senha.** Todo usuário criado, tanto o primeiro admin pela plataforma quanto os
    criados pelo admin da empresa, recebe um e-mail para definir a senha. O link usa o broker `users` e vale
    3 dias. A senha inicial é aleatória e nunca aparece.
15. **Empresa suspensa.** `User::canAccessPanel()` recusa o painel `/app`: o login falha, e uma sessão
    aberta passa a receber 403. O bloqueio de envio entra na fase 4.
16. **Exclusão de empresa.** A ação suspende a empresa na hora e despacha `PurgeTenant`. O job remove as
    instâncias na Evolution (a partir da fase 2) e o diretório `tenants/{id}` do disco, e depois apaga o
    tenant. As FKs `tenant_id … ON DELETE CASCADE` levam todos os dados juntos.
17. **Limite de usuários.** A policy esconde o botão quando o limite foi atingido. A criação confere o
    limite de novo sob um lock `tenant:{id}:lock:users`, para evitar corrida entre dois admins.
18. **Traduções.** O Filament já vem com pt-BR. Para o Laravel, foram escritos `lang/pt_BR` (validação,
    auth, senhas e paginação) à mão, sem pacote extra.

## Fase 2: conexões

19. **Código-fonte da Evolution como referência.** A imagem traz o `main.js.map` com o código-fonte. Os
    formatos foram conferidos nele e em chamadas reais. Veja `docs/evolution-notes.md`.
20. **Token da instância gerado pelo app.** `POST /instance/create` aceita `token`. O app gera o token,
    guarda criptografado (`encrypted` cast) e usa nas chamadas da instância.
21. **Token do webhook.** São 64 caracteres aleatórios. A coluna `webhook_token_hash` guarda o sha256,
    usado para localizar a instância, com índice único. A coluna `webhook_token` guarda o valor
    criptografado, usado para re-registrar a URL.
22. **Divergência de instância no webhook.** Quando o `instance` do payload não confere com a instância
    do token, o app responde **422**, registra um `warning` e não grava nada.
23. **Um número em uma só instância.** Um índice único parcial no Postgres garante a regra:
    `instances(phone_number) WHERE status = 'connected' AND deleted_at IS NULL`. Quando o `connection.update`
    `open` traz um número que já está conectado em outra instância (de qualquer empresa), o `save` viola o
    índice. O app então faz logout da nova instância e grava em `last_error` uma mensagem que não diz qual
    empresa usa o número. O índice dispensa consultas entre tenants.
24. **Exclusão de conexão é soft delete.** O histórico de conversas e mensagens referencia a instância.
    Excluir remove a instância na Evolution, marca `deleted_at` e invalida o webhook (o controller ignora
    instâncias excluídas).
25. **QR Code no cache.** O QR é efêmero. Fica em `tenant:{id}:instance:{id}:qr` por 60 s, alimentado pelo
    webhook `qrcode.updated` e pela chamada `connect`. O modal consulta a cada 3 s. A cada 15 s, também
    pergunta à Evolution (`connectionState`) como reserva.
26. **Retry só em chamada idempotente.** O `EvolutionClient` repete GET, DELETE e as configurações em
    erro de rede ou 5xx. Envio de mensagem nunca é repetido automaticamente.
27. **Reconciliação.** `instances:reconcile` roda a cada 5 minutos. É um comando de plataforma: lista
    as instâncias com `CrossTenant` e despacha um `SyncInstanceState` por instância, já no contexto do
    tenant dela.
28. **Expiração dos eventos brutos.** `webhook-events:prune` roda todo dia às 03:15 e apaga eventos com
    mais de 14 dias. O `model:prune` padrão não serve aqui, porque roda sem contexto de tenant.
29. **Token na URL e logs.** O token fica no caminho da URL, como pede a especificação. Em produção,
    o log de acesso do servidor web não deve gravar o caminho de `/webhooks/evolution/*`, ou deve
    mascará-lo. Isso está no README.
