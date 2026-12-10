<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fills phonebook_name from the contact events still kept (14 days), with the
 * same rule as ContactsHandler: the latest name that is neither the contact's
 * profile name nor just digits. Events and contacts are matched inside the
 * same company only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            update contacts c
            set phonebook_name = latest.name
            from (
                select distinct on (contact.id) contact.id as contact_id, left(trim(item->>'pushName'), 255) as name
                from webhook_events e
                cross join lateral jsonb_array_elements(
                    case when jsonb_typeof(e.payload->'data') = 'array' then e.payload->'data' else jsonb_build_array(e.payload->'data') end
                ) as item
                join contacts contact
                    on contact.tenant_id = e.tenant_id
                    and (contact.jid = item->>'remoteJid' or contact.lid = item->>'remoteJid')
                where e.event in ('contacts.upsert', 'contacts.update')
                    and contact.push_name is not null
                    and trim(coalesce(item->>'pushName', '')) <> ''
                    and lower(trim(item->>'pushName')) <> lower(contact.push_name)
                    and trim(item->>'pushName') !~ '^[-+0-9(). ]+$'
                order by contact.id, e.id desc
            ) as latest
            where c.id = latest.contact_id
                and c.phonebook_name is null
            SQL);
    }

    public function down(): void
    {
        // Nothing to undo: the column itself goes away with the previous migration.
    }
};
