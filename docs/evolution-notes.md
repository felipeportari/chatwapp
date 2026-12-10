# Evolution API: o que vale na versão instalada

Versão instalada: **`evoapicloud/evolution-api:v2.3.8`**, a última estável em 07/12/2026. Não exige
licença.

Fontes, em ordem de confiança:

1. **Chamadas reais** à instância local (curl e o próprio app). Marcadas com ✅.
2. **Código-fonte TypeScript da v2.3.8.** A imagem publica `dist/main.js.map` com `sourcesContent`, então o
   código abaixo foi lido direto da versão instalada, não da documentação online. Marcado com 📄.

Toda chamada passa por `App\Services\Evolution\EvolutionClient`.

## Autenticação

- Header `apikey`. ✅
- O guard aceita a **chave global** ou o **token da instância** quando a rota tem `/{instanceName}`. ✅📄
- Token errado: `401 {"status":401,"error":"Unauthorized"}`. ✅
- O token da instância **pode ser escolhido por nós** em `POST /instance/create` (`token`). A Evolution
  devolve o mesmo valor em `hash`. O app gera 48 caracteres aleatórios e guarda criptografado. ✅📄
- O app usa a chave global só em `instance/create`, `instance/fetchInstances` e `instance/delete`.

## Instâncias

| Ação | Método e rota | Observação |
|---|---|---|
| Criar | `POST /instance/create` | Corpo: `instanceName`, `token`, `integration: "WHATSAPP-BAILEYS"`, `qrcode: false`, `groupsIgnore: true` e os demais settings. Resposta: `{instance:{instanceName,instanceId,status:"close"}, hash, settings:{...}}`. ✅ |
| QR / conectar | `GET /instance/connect/{name}` | `{pairingCode, code, base64:"data:image/png;base64,...", count}`. Chamar de novo durante o pareamento devolve o QR atual. ✅ |
| Estado | `GET /instance/connectionState/{name}` | `{instance:{instanceName, state}}`. `state` ∈ `open`, `connecting`, `close` (e `refused` nos eventos). ✅ |
| Reiniciar | **`POST`** `/instance/restart/{name}` | É POST, não PUT. Quando a instância está pareando, devolve o mesmo objeto do connect. ✅ |
| Desconectar | `DELETE /instance/logout/{name}` | **400** `instance is not connected` quando já está desconectada. O app trata como sucesso. ✅ |
| Excluir | `DELETE /instance/delete/{name}` | **404** quando não existe. O app trata como sucesso. Também aceita o token da instância, mas o app usa a chave global. ✅ |
| Listar | `GET /instance/fetchInstances?instanceName=` | Devolve o `token` de cada instância. Só é usado com a chave global. ✅ |

## Webhook

- `POST /webhook/set/{name}` com corpo `{"webhook": {enabled, url, byEvents, base64, events[], headers?}}`.
  O formato plano antigo (`webhookUrl`, `webhookByEvents`) **não** vale nesta rota. ✅📄
- `GET /webhook/find/{name}` devolve a configuração salva. ✅
- O app usa `byEvents: false` (uma URL só), `base64: false` e assina os 8 eventos de
  `config/evolution.php`. ✅
- `POST /settings/set/{name}` com `{rejectCall, msgCall, groupsIgnore, alwaysOnline, readMessages, readStatus,
  syncFullHistory}`. O app reaplica `groupsIgnore: true`. 📄
- Webhook global desligado (`WEBHOOK_GLOBAL_ENABLED=false`).

### Envelope recebido ✅📄

```json
{
  "event": "connection.update",
  "instance": "cw-01m99gcy1mvxqygpm0bj7mtab0",
  "data": { "...": "..." },
  "destination": "http://host.docker.internal:8000/webhooks/evolution/{token}",
  "date_time": "2026-12-07T21:21:03.257Z",
  "sender": "5511...@s.whatsapp.net",
  "server_url": "http://localhost:8081",
  "apikey": "<token da instância>"
}
```

- Na v2.3.8, `event` chega minúsculo e com ponto (`messages.upsert`). Mesmo assim o app normaliza
  (minúsculas, `_` → `.`) antes de rotear, para aceitar também `MESSAGES_UPSERT`.
- **`apikey` é o token da instância.** O controller remove esse campo antes de gravar em `webhook_events`.
- **`destination` é a URL do webhook, com o token do webhook.** Também é removido antes de gravar (decisão 80). ✅
- `date_time` vem no horário local do container, mas com sufixo `Z`. **Não é confiável.** O app usa
  `messageTimestamp` (epoch em segundos) para as mensagens e o próprio relógio para o resto.
- `sender` pode não vir.
- A Evolution reenvia o webhook quando recebe erro: `retryWebhookRequest`. Em produção, o app sempre
  responde rápido, e o processamento real fica na fila.

### `qrcode.updated` ✅

```json
{"qrcode": {"instance": "cw-...", "pairingCode": null, "code": "2@...", "base64": "data:image/png;base64,..."}}
```

Quando o limite de QR é atingido (`QRCODE_LIMIT`, 30 no compose), chega
`{"message": "QR code limit reached, please login again", "statusCode": 500}` e, em seguida, um
`connection.update` com `state: "refused"`. 📄

### `connection.update` ✅📄

- `{instance, state: "connecting", statusReason: 200}` ✅
- `{instance, wuid: "5511...@s.whatsapp.net", profilePictureUrl: "https://...", state: "open", statusReason: 200}` ✅
  (`wuid` vem sem o sufixo `:device`). `profileName` só vem quando a Evolution já sabe o nome da conta
  (`getProfileName`); no primeiro pareamento não veio. 📄
- `{instance, state: "close", statusReason: 401|428|...}` 📄
- `state: "refused"` 📄

O app trata `open` como connected, `connecting` como connecting e todo o resto como disconnected.

## Mensagens (webhook)

Capturado com número pareado em 08/12/2026 (✅): texto recebido, `send.message` de um envio pelo app,
`messages.update` e a sincronização de contatos. O resto (mídia, citação, reação, exclusão) ainda vem
só do código-fonte (📄); os fixtures correspondentes estão marcados em `tests/Fixtures/evolution/README.md`.

### `messages.upsert` e `send.message`

`data` é um objeto (um item). O handler aceita também lista e `{messages: [...]}`, por segurança.

Texto recebido de um Android ✅:

```json
{
  "key": {"id": "AC67...", "fromMe": false, "remoteJid": "5511...@s.whatsapp.net", "participant": null,
          "remoteJidAlt": "5511...@s.whatsapp.net", "addressingMode": "lid"},
  "pushName": "Nome do perfil",
  "status": "DELIVERY_ACK",
  "message": {"conversation": "Oi", "messageContextInfo": {"messageSecret": [], "deviceListMetadata": {}}},
  "messageType": "conversation",
  "messageTimestamp": 1796688000,
  "instanceId": "...",
  "source": "android"
}
```

Uma resposta citada traz também `contextInfo: {stanzaId, participant, quotedMessage}` 📄.

- **@lid.** Quando `remoteJid` é `@lid` e existe `remoteJidAlt` com o telefone, a Evolution põe o telefone
  em `remoteJid`. Na captura real, `remoteJidAlt` **também** veio com o telefone: o lid não aparece no
  upsert. ✅ O `addressingMode` continua `lid`. O app junta `remoteJid` e `remoteJidAlt` e separa por
  sufixo (`@s.whatsapp.net` ou `@lid`). Pode chegar só o lid, sem telefone 📄.
- **`send.message`** é emitido pela própria Evolution ao enviar (`sendText`, `sendMedia`...), às vezes
  **antes** de a resposta HTTP do envio voltar. Formato real ✅: `key` só com `{id, fromMe: true, remoteJid}`,
  `pushName: "Você"`, `status: "PENDING"`, `source: "web"`, `message` só com o conteúdo e `contextInfo`
  com `{mentionedJid, groupMentions, disappearingMode, ephemeralSettingTimestamp}`.
- Mensagens enviadas pelo celular chegam como `messages.upsert` com `fromMe: true`.
- `messageType` é a chave de `message`: `conversation`, `extendedTextMessage`, `imageMessage`,
  `videoMessage`, `ptvMessage`, `audioMessage` (`ptt: true` para áudio de voz), `documentMessage`,
  `documentWithCaptionMessage`, `stickerMessage`, `locationMessage`, `liveLocationMessage`,
  `contactMessage`, `contactsArrayMessage`, `reactionMessage`, entre outros. Envelopes
  `ephemeralMessage` e `viewOnceMessage(V2)` são desembrulhados. Tipos desconhecidos viram
  "não suportado" no app, com o tipo original guardado em `metadata.original_type`.
- Grupos (`@g.us`), status (`status@broadcast`) e canais (`@newsletter`) são ignorados. O app também
  reaplica `groupsIgnore: true` nas configurações da instância.
- A mídia **não** vem no webhook (`base64: false`). O app baixa por `POST /chat/getBase64FromMediaMessage/{name}`
  com `{"message": {"key": ..., "message": ...}, "convertToMp4": false}`, que devolve
  `{mediaType, fileName, caption, size, mimetype, base64}`. 📄

### `messages.update`

```json
{"keyId": "3EB0...", "remoteJid": "1284...@lid", "fromMe": true, "status": "DELIVERY_ACK",
 "instanceId": "...", "messageId": "<id interno da Evolution>"}
```

Na captura real ✅: sem `participant`; `remoteJid` é o **@lid** do contato, mesmo para uma mensagem enviada
ao telefone (o app aprende o lid por aqui, decisão 82); o `DELIVERY_ACK` chegou **antes** dos
`SERVER_ACK`, e o `SERVER_ACK` veio repetido três vezes.

Status: `ERROR`, `PENDING`, `SERVER_ACK`, `DELIVERY_ACK`, `READ`, `PLAYED` (strings; o app aceita
também os números 0–5 do Baileys). Mapeamento: `PENDING` → pending, `SERVER_ACK` → sent,
`DELIVERY_ACK` → delivered, `READ`/`PLAYED` → read, `ERROR` → failed. O status nunca regride no app.
Um update pode chegar antes da mensagem (corrida com o `send.message`); o app guarda o status por
15 minutos e aplica quando a mensagem aparece.

### `messages.delete`

`{"remoteJid": "...", "fromMe": false, "id": "3EB0...", "status": "DELETED"}`. O app marca
`revoked_at` e mantém o conteúdo para o histórico interno.

### `contacts.update` / `contacts.upsert`

Lista de `{"remoteJid": "...", "pushName": "...", "profilePicUrl": "https://..." | null, "instanceId": "..."}` ✅.
O handler aceita também um objeto.

- Ao parear chega a agenda inteira do celular, **grupos incluídos** (`@g.us`), em vários `contacts.upsert`
  com `profilePicUrl: null`; logo depois, `contacts.update` com a mesma lista e a foto buscada. ✅
- `pushName` aqui mistura fontes. No `contacts.upsert` do pareamento é `contact.name || verifiedName ||
  dígitos` 📄 (o nome **da agenda do celular conectado**), mas a sincronização de histórico manda
  `name ?? notify`, ou seja, o nome do perfil quando o número não está na agenda. Depois, a cada mensagem
  recebida, chegam `contacts.update` de um item só, ora com o nome da agenda, ora com o do perfil. ✅ O app
  guarda como nome da agenda só um nome diferente do perfil e que não seja só dígitos (decisão 84).
- Durante essa sincronização a Evolution registra erros internos `[OnWhatsappCache] PrismaClientKnownRequestError`
  no próprio log. Não afetam os webhooks.

## Envio

Todas as rotas abaixo usam o token da instância. Com número pareado, só o envio de texto pelo app foi
exercitado até agora; o resto continua 📄.

- `POST /message/sendText/{name}`: `{number, text, quoted?}`. ✅ (texto com assinatura do atendente,
  entregue, com o `send.message` e os status de volta.)
- `POST /message/sendMedia/{name}`: `{number, mediatype: image|video|document|audio|ptv, mimetype, media (base64
  sem prefixo ou URL), fileName?, caption?, quoted?}`. Imagens são convertidas para JPEG pela própria Evolution.
- `POST /message/sendWhatsAppAudio/{name}`: `{number, audio (base64 ou URL), quoted?}`. Converte para
  `audio/ogg; codecs=opus` e envia com `ptt: true`.
- `number` aceita telefone ou JID completo, inclusive `@lid`. Antes de enviar, a Evolution chama
  `whatsappNumber` e responde **400** com `{exists: false, jid, number}` quando o número não tem WhatsApp.
- `quoted`: `{key: {id, remoteJid, fromMe}, message: {conversation: "texto"}}`. Com `message` presente, a
  Evolution não precisa buscar a mensagem citada no banco dela.
- Resposta (201): o `WAMessage` gravado, `{key: {remoteJid, fromMe: true, id}, pushName, status: "PENDING",
  message, messageType, messageTimestamp, instanceId, source}`. O app usa `key.id` como `wa_message_id`.
- **Corrida:** `sendDataWebhook(SEND_MESSAGE)` é chamado **antes** do `return` da rota. O webhook
  `send.message` pode, portanto, chegar ao app antes da resposta HTTP. Veja a decisão 36.
- `POST /chat/whatsappNumbers/{name}`: `{numbers: [...]}` → `[{jid, exists, number, name?, lid?}]`. Números `@lid`
  fora do cache voltam como válidos sem consulta. No ramo de cache, `lid` pode vir com o texto `"lid"` (um
  marcador, não um JID); o app ignora.
- `POST /chat/markMessageAsRead/{name}`: `{readMessages: [{remoteJid, fromMe: false, id}]}`.
