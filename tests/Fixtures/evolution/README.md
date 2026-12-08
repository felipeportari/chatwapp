# Evolution payload fixtures

Webhook envelopes as delivered by Evolution API **v2.3.8** (`{{instance}}` and `{{token}}` are
filled in by `evolutionFixture()` in `tests/Pest.php`).

- `qrcode.updated.json`, `connection.update.*.json`: shapes confirmed with real calls.
- `messages.*`, `send.message.*`, `contacts.update.json`: built from the v2.3.8 source
  (`prepareMessage`, `messages.update` and `contacts` handlers in `whatsapp.baileys.service.ts`).
  **To be replaced by real captures** once a number is paired (see docs/evolution-notes.md).
