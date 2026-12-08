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
- `{instance, wuid: "5511...@s.whatsapp.net", profileName, profilePictureUrl, state: "open", statusReason}` 📄
  (`wuid` vem sem o sufixo `:device`)
- `{instance, state: "close", statusReason: 401|428|...}` 📄
- `state: "refused"` 📄

O app trata `open` como connected, `connecting` como connecting e todo o resto como disconnected.
