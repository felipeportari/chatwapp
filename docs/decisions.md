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

## Fase 3: recebimento

30. **Contato sem telefone.** `contacts.jid` (telefone) e `contacts.lid` são opcionais, mas pelo menos um
    é obrigatório (CHECK). Cada um tem índice único parcial por tenant. Um contato que só tem lid recebe o
    telefone quando ele aparecer.
31. **Fusão de contatos.** Se um payload revela que um lid conhecido e um telefone conhecido são a mesma
    pessoa, o contato só-lid é fundido no contato do telefone: conversas mudam de dono; se as duas
    tinham conversa ativa na mesma conexão, as mensagens vão para a do telefone e a outra é apagada.
    A resolução de identidade roda sob um lock por tenant (`tenant:{id}:lock:contacts`).
32. **Uma conversa ativa por contato e conexão.** Índice único parcial `WHERE status <> 'closed'`. Nova
    mensagem depois de finalizada abre uma nova conversa com novo protocolo.
33. **Protocolo.** `{ano}{sequência de 6 dígitos}`, sequência por tenant e ano em `protocol_sequences`
    (linha travada com `lockForUpdate`). Único por tenant.
34. **Conversa nova entra como "Aguardando"** no departamento padrão da conexão (ou sem departamento).
35. **Mensagem enviada pelo celular** entra na conversa ativa como saída, sem atendente. Se não houver
    conversa ativa, abre uma em "Aguardando". Não conta como não lida.
36. **Eco do envio sem duplicar.** Envio e processamento de `fromMe` usam o mesmo lock por conexão
    (`tenant:{t}:lock:instance:{i}:outbound`). O processamento de um `fromMe` sem id conhecido primeiro
    tenta "adotar" uma mensagem nossa pendente/falha sem id do WhatsApp (mesmo contato, tipo, texto e
    criada há menos de 10 minutos). A chave única `(instance_id, wa_message_id)` é a última barreira.
37. **Status fora de ordem.** O status só avança (`MessageStatus::advance`). Update de mensagem ainda
    desconhecida fica no cache por 15 minutos e é aplicado quando ela chega.
38. **Reações** viram mensagem do tipo reação ligada à mensagem alvo, na conversa da mensagem alvo,
    sem contar como não lida.
39. **Eventos de contato** só atualizam contatos existentes (nome e foto `https`). A agenda do celular
    não cria contatos. O nome deixou de vir deles: veja a 81.
40. **Empresa suspensa continua recebendo.** As mensagens são gravadas; o bloqueio é de acesso e envio.
41. **Mídia.** Baixada em job (fila `media`, 4 tentativas) pela Evolution, gravada no disco privado em
    `tenants/{id}/media/AAAA/MM/{uuid}.{ext}` e servida só por `/app/media/{id}`, que passa pelo escopo de
    tenant (outra empresa recebe 404) e pela policy da conversa (403). A rota confere que o caminho está
    na pasta do tenant e responde com `nosniff` e CSP restritiva.
42. **Visibilidade.** Admin vê tudo; supervisor, as conversas dos seus departamentos; atendente, a fila
    ("Aguardando") dos seus departamentos e as conversas atribuídas a ele. A mesma regra filtra listas e
    autoriza registros e canais.
43. **Tempo real.** Reverb na porta 8090 (a Evolution usa 8081 no host). Canais privados
    `tenant.{id}` e `tenant.{id}.conversation.{id}`, autorizados só pelo guard `web`. Os eventos levam
    apenas ids e status; o cliente recarrega pelo painel, que reaplica as regras. Eventos de cliente
    (whisper) desligados (`accept_client_events_from = none`). Os eventos saem pela fila `broadcasts`,
    com uma tentativa: se o Reverb cair, recebimento e envio seguem normais e a tela se atualiza pelo
    polling de reserva.
44. **Conexão excluída** ainda é encontrada pelo token do webhook, para responder 200 e descartar o
    evento sem gravar (evita reenvios da Evolution).

## Fase 4: tela de atendimento e envio

45. **Echo sem pacotes npm.** O Filament já traz Laravel Echo e pusher-js (`dist/echo.js`). O app só configura
    `filament.broadcasting.echo` para o Reverb quando `BROADCAST_CONNECTION=reverb`; só a chave pública vai
    para o navegador. O painel `/admin` tem broadcasting desligado. O canal `App.Models.User.{id}`, que o
    Filament assina para notificações, autoriza apenas o próprio usuário.
46. **Quem escreve ao cliente.** Só quem está com a conversa: status "Em atendimento" e atribuída ao usuário.
    Conversa aguardando precisa ser assumida antes. Admin e supervisor seguem a mesma regra (veem, mas para
    responder assumem ou transferem).
47. **Assumir é atômico.** A conversa é relida com `SELECT ... FOR UPDATE` dentro de uma transação e o status é
    conferido antes de mudar: com dois cliques simultâneos, um vence e o outro recebe "Outro atendente já
    assumiu esta conversa.". Todas as mudanças de estado da fase 5 seguem o mesmo padrão.
48. **Confirmação de leitura.** Ao abrir (ou receber mensagem com a conversa aberta), só o atendente que está
    com a conversa zera as não lidas e envia a leitura ao WhatsApp. Supervisor olhando não marca como lida,
    para o cliente não ver "lido" sem ninguém atendendo. A empresa pode desligar o envio da leitura
    (`settings.mark_as_read`, ligado por padrão). A tabela `settings` (uma linha por empresa) foi criada
    agora, já com os campos da fase 6.
49. **Histórico do contato.** A conversa mostra também os atendimentos anteriores do contato para quem está
    com o contato agora: admin sempre; os demais quando enxergam uma conversa não finalizada dele (fila do
    setor ou atribuída). A rota de mídia segue a mesma regra. Fora disso, cada um vê só o que a visibilidade
    da conversa permite.
50. **Abas.** Minhas, Aguardando e Finalizadas para todos, e "Em andamento" (conversas abertas de toda a
    equipe visível) para admin e supervisor. A fila é ordenada da mais antiga para a mais nova; as outras abas,
    pela última mensagem.
51. **Aviso de conversa nova na fila.** O servidor compara os ids pendentes visíveis ao usuário a cada evento
    em tempo real e no poll de reserva (60 s), e só avisa o que é novo para aquele usuário. O som é gerado com
    WebAudio (sem arquivo). A notificação do navegador aparece só com a aba em segundo plano e permissão
    concedida (botão "Ativar avisos").
52. **Envio sem repetição automática.** O job tenta uma vez: um timeout pode já ter entregado a mensagem, e o
    eco do webhook adota a mensagem marcada como falha. O botão "Reenviar" só aparece para mensagem nossa
    em falha e sem id do WhatsApp. Os erros mostrados são traduzidos (número sem WhatsApp, conexão
    desconectada, empresa suspensa...).
53. **Arquivos.** Até 16 MB (limite de mídia do WhatsApp; também é o limite do upload temporário do
    Livewire). O tipo sai do MIME detectado no servidor: imagem, vídeo mp4, áudio ou documento. Áudio vai por
    `sendWhatsAppAudio`, que a Evolution converte para opus e envia como áudio do WhatsApp, tocando em
    qualquer aparelho; legenda junto com áudio vira uma mensagem de texto separada.
54. **Assinatura.** Com a opção ligada, texto e legendas recebem `*Nome:*` + quebra de linha no início. O corpo
    gravado é exatamente o enviado, para o eco do webhook casar com a mensagem pendente.
55. **Nova conversa.** O número digitado vira só dígitos; sem `+` e com 10 ou 11 dígitos, recebe o 55. O app
    consulta `/chat/whatsappNumbers` e usa o JID devolvido. A conversa abre "Em atendimento" com quem
    iniciou, no setor padrão da conexão. Se o contato já tem atendimento em andamento na conexão, ele é
    reaproveitado; se o usuário não pode vê-lo, recebe só o protocolo e o atendente.
56. **Componentes da tela.** Lista, conversa e painel do contato são componentes Livewire separados. Os ids
    são `#[Locked]` e cada requisição recarrega o registro pelo escopo de tenant e passa pela policy. Se a
    conversa sair do alcance do usuário (assumida por outro, transferida), a coluna mostra "não está mais
    disponível" em vez de erro.

## Fase 5: fluxo de atendimento

57. **Eventos fora de `messages`.** Início, assumir, transferir, finalizar, reabrir e notas ficam em
    `conversation_events` (tenant_id, FK composta para a conversa e para o autor, autor vira nulo se o usuário
    for excluído). Nada dessa tabela é enviado ao cliente: as ações de atendimento nunca chamam a Evolution
    (há teste com `Http::preventStrayRequests`).
58. **Quem faz o quê.** Transferir: quem está com a conversa, admin ou supervisor que a vê, e qualquer um que veja
    uma conversa aguardando na sua fila. Finalizar: quem está com a conversa, admin ou supervisor que a vê
    (inclusive conversa aguardando). Reabrir: quem estava com ela, admin ou supervisor. Nota: quem vê a
    conversa. Empresa suspensa não muda nada (só leitura).
59. **Transferência.** Para um setor (volta a "Aguardando" na fila dele, sem atendente) ou para um atendente
    do setor (fica "Em atendimento" com ele). Só membros do setor aparecem na lista; um admin fora do setor
    também é aceito pelo serviço. O destino igual ao atual é recusado. Setor e atendente são buscados pelo
    escopo de tenant, então ids de outra empresa não existem (o formulário também os rejeita). A nota opcional
    fica no evento e aparece na linha do tempo. Quem transferiu perde o acesso se não puder mais ver a conversa.
60. **Reabrir** devolve o mesmo protocolo para quem reabre, "Em atendimento". É recusado se o contato já tiver
    outro atendimento em andamento na mesma conexão (o erro mostra o protocolo) ou se a conexão foi excluída.
61. **Notas internas na linha do tempo.** Aparecem entre as mensagens, em amarelo e com cadeado, para todos que
    podem ler a conversa; os demais eventos aparecem como linhas centrais. Ficaram na conversa (e não no
    painel do contato) para funcionar em telas pequenas, onde o painel some.
62. **Empate de horário.** Os horários têm precisão de segundo; no mesmo segundo, início/assumir/reabrir vêm
    antes das mensagens e finalizar vem depois.
63. **Ações no cabeçalho.** Finalizar e Reabrir ficam visíveis (só ícone abaixo de telas 2xl); Transferir e
    Nota interna ficam no menu "Mais ações". Uma ação recusada pela regra de negócio (ex.: destino igual) mostra
    um aviso e mantém o modal aberto.

## Fase 6: respostas rápidas, etiquetas, configurações, contatos e painéis

64. **Respostas rápidas.** Atalho por empresa, gravado em minúsculas e sem a "/" inicial (único por
    `tenant_id`). Admin e supervisor cadastram; todos usam. No campo de mensagem, "/" abre a lista filtrada pelo
    atalho; setas, Enter ou Tab escolhem. O servidor preenche as variáveis ao carregar a conversa e o texto
    final entra no campo, então o atendente vê e pode editar antes de enviar.
65. **Variáveis.** `{{nome}}` (nome salvo, senão o nome do perfil), `{{protocolo}}` e `{{atendente}}`. Valor
    vazio some e a pontuação em volta é ajustada ("Olá, {{nome}}!" sem nome vira "Olá!"). Texto sem variável é
    enviado exatamente como foi escrito.
66. **Etiquetas** são da empresa (nome único por `tenant_id`, cor de uma lista fixa) e ficam no contato, não na
    conversa: valem para todos os atendimentos dele. A tabela `contact_tag` tem `tenant_id` e FKs compostas para
    os dois lados, então não há como ligar contato e etiqueta de empresas diferentes. Admin e supervisor
    cadastram; quem vê a conversa marca e desmarca no painel do contato. A lista de conversas filtra por etiqueta.
67. **Contatos** são uma agenda da empresa: todos veem e editam nome, etiquetas e observações. A tela não cria
    nem exclui (contatos nascem de mensagens ou de "Nova conversa"). "Abrir conversa" leva ao atendimento mais
    recente que o usuário pode ver; se não houver, o botão não aparece.
68. **Configurações** só para admin: fuso da empresa, confirmação de leitura, assinatura, horário de
    atendimento e mensagens automáticas. Ao salvar, campos ocultos (mensagem de uma opção desligada) mantêm o
    valor gravado em vez de serem apagados.
69. **Horário de atendimento** é relógio de parede no fuso da empresa, por dia ISO (1 = segunda), com início e
    fim no mesmo dia. Desligado (ou nunca configurado) significa sempre aberto.
70. **Mensagens automáticas.** Saudação: conversa nova criada pelo cliente dentro do horário. Ausência: fora do
    horário, enquanto a conversa está aguardando. Encerramento: ao finalizar. Cada uma vai no máximo uma vez por
    conversa: a coluna `*_sent_at` é reservada com um UPDATE condicional antes do envio, então webhook repetido
    ou dois workers não duplicam. Não vão para mensagens com mais de 10 minutos (histórico chegando depois de o
    celular ficar offline), nem para empresa suspensa, nem por conexão excluída.
71. **Como a mensagem automática aparece.** Sai sem assinatura, sem atendente (`user_id` nulo) e marcada como
    automática; não conta como primeira resposta nem altera não lidas. O encerramento pode usar `{{atendente}}`
    (quem finalizou); saudação e ausência não têm atendente.
72. **Exclusão de setor** é recusada (com aviso) enquanto houver conexão, inclusive excluída, ou conversa
    apontando para ele, para não deixar histórico sem setor.
73. **Painel da empresa.** Todos os números partem das conversas que o usuário pode ver (mesma regra da tela de
    atendimento): o atendente vê os próprios números e a fila dos seus setores; volume por atendente, por setor
    e situação das conexões são só para admin e supervisor. Os períodos são calculados no fuso da empresa e
    são meio abertos (`>= início` e `< fim`), então nada conta em dois dias.
74. **Primeira resposta média** considera conversas abertas pelo cliente no período que já tiveram resposta
    humana. Ficam de fora as iniciadas pelo atendente (evento "started") e as com `first_response_at` anterior
    a `created_at` (diferença de relógio entre o WhatsApp e o servidor).
75. **Painel da plataforma** mostra só contagens (empresas, conexões por status, mensagens por dia e uso por
    empresa contra os limites do plano). Nenhum conteúdo de conversa, contato ou mensagem aparece para o admin
    da plataforma. As consultas atravessam empresas pelo contexto aberto no middleware do painel admin.
76. **Travessia do painel da plataforma nas requisições do Livewire.** O Livewire roda o middleware persistente
    do painel num pipeline que não faz nada e só depois processa o componente, então um `CrossTenant::run()` em
    volta do `$next()` já estaria fechado quando os widgets (carregados sob demanda) consultam. Nessas
    requisições o middleware da plataforma abre a travessia até o fim da requisição
    (`CrossTenant::openForRestOfRequest()`; o contexto é um binding com escopo de requisição). O painel da empresa
    começa com `ForbidCrossTenantAccess`, que fecha qualquer travessia aberta antes, e o Filament já recusa (404)
    uma requisição com componentes de dois painéis. Os testes em `tests/Isolation/PlatformLivewireTest.php`
    passam pelo endpoint real do Livewire, porque `Livewire::test()` não executa middleware persistente.

## Entrega

77. **Dados de demonstração e primeiro admin.** `db:seed` cria o admin da plataforma e as duas empresas com
    setores, usuários, etiquetas, respostas rápidas, horário, textos de mensagens automáticas (desligadas), uma
    conexão de demonstração e conversas em cada situação. A conexão não existe na Evolution (o `last_error`
    avisa), então nada é enviado. Rodar de novo não duplica nada, e o seeder se recusa a rodar em produção,
    onde o admin é criado com `php artisan platform:create-admin` (senha pedida no terminal, mínimo 12
    caracteres, nunca como opção da linha de comando).
78. **Laravel Boost não foi instalado.** O esqueleto pedia `laravel/boost`, mas pacotes fora da lista exigem
    justificativa e ele não é necessário para o produto. `CLAUDE.md` e `AGENTS.md` foram trocados por notas do
    projeto para agentes.
79. **Testes sem HTTP real.** `Tests\TestCase` liga `Http::preventStrayRequests()` em todos os testes: uma chamada
    não simulada à Evolution (ou a qualquer outro serviço) falha o teste em vez de passar despercebida.
80. **O envelope do webhook não é gravado inteiro.** A Evolution repete em `destination` a URL do webhook, que
    contém o token do webhook. O controller remove `destination` (além de `apikey`) antes de gravar em
    `webhook_events`, e uma migração limpou os eventos já gravados. O `date_time` do envelope continua guardado,
    mas não é usado: vem no horário local do container com sufixo `Z`.
81. **Eventos de contato só atualizam a foto** (ajusta a 39; **substituída pela 84**). No `contacts.upsert`/`contacts.update` o `pushName`
    é o nome da agenda do celular conectado (ou o nome verificado, ou só os dígitos), não o nome que o cliente
    escolheu. Gravar isso mostraria a agenda do aparelho no app. O nome do perfil continua vindo das mensagens.
    Ao parear, a Evolution manda a agenda inteira, grupos incluídos; nada disso vira contato.
82. **O @lid também é aprendido pelos status.** Num número pareado, o `messages.upsert` chega com `remoteJid` e
    `remoteJidAlt` iguais ao telefone (o lid se perde na troca que a Evolution faz), enquanto o
    `messages.update` nomeia a conversa pelo `@lid`. Quando um status chega para uma mensagem de um contato
    com telefone, o app grava o lid nesse contato (com as regras da resolução de contatos, inclusive a fusão
    com um contato só-lid da mesma empresa). Assim, uma mensagem que chegue depois só com o lid não cria um
    segundo contato. O lid aprendido fica na empresa que recebeu o status.
83. **Tela de atendimento responsiva.** A página ocupa exatamente a altura da tela abaixo da barra superior
    (classes `cw-inbox-*` no tema), e só as colunas rolam, então o campo de mensagem nunca fica fora da tela.
    Em celular e tablet a conversa aberta substitui o título da página. O painel do contato é coluna só a
    partir de 1536px (`2xl`), porque com o menu lateral aberto três colunas deixavam a conversa com ~300px;
    abaixo disso ele abre por cima da conversa, pelo botão "Dados do contato". "Assumir" fica no rodapé
    abaixo de 1280px. Os filtros da lista ficam recolhidos num botão (abrem sozinhos quando há filtro ativo)
    e o filtro de conexão só aparece quando a empresa tem mais de uma. Nas tabelas, colunas secundárias
    somem em telas pequenas (`visibleFrom`).
84. **Nome salvo na agenda do celular** (substitui a 81). A empresa quer ver os clientes com o nome que salvou
    no celular conectado. Ele fica num campo próprio (`contacts.phonebook_name`), e o nome mostrado segue a
    ordem: nome digitado pela equipe > nome da agenda > nome do perfil do WhatsApp > número. Os eventos de
    contato da Evolution não dizem de onde vem o `pushName` (agenda, nome verificado, perfil ou só os dígitos),
    então só vale como nome da agenda um nome diferente do nome do perfil já conhecido e que não seja só número;
    antes da primeira mensagem do contato (perfil desconhecido) nada é gravado. Continua valendo que a agenda não
    cria contatos. O nome da agenda pode ser um apelido interno, então **nunca vai para o cliente**: `{{nome}}`
    nas mensagens automáticas usa o nome digitado pela equipe ou o do perfil. Uma migração preencheu o campo a
    partir dos eventos guardados (14 dias), sempre dentro da mesma empresa.
