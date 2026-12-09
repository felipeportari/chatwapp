# Evolution payload fixtures

Webhook envelopes as delivered by Evolution API **v2.3.8** (`{{instance}}` and `{{token}}` are
filled in by `evolutionFixture()` in `tests/Pest.php`). Names, numbers and ids are made up: never
copy a real contact into a fixture.

- **Shapes from real captures** (paired number, 08/12/2026): `qrcode.updated`, `connection.update.*`,
  `messages.upsert.text`, `send.message.text`, `messages.update.delivered`, `contacts.upsert`,
  `contacts.update`.
- **Built from the v2.3.8 source** (`prepareMessage`, `messages.update` and `contacts` handlers in
  `whatsapp.baileys.service.ts`), still to be confirmed with real captures: the other `messages.*`
  (media, quotes, reactions, deletes, the `pn`/`lid` variants) and `send.message.*`.
  See docs/evolution-notes.md.
