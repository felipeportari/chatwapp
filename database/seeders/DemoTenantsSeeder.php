<?php

namespace Database\Seeders;

use App\Enums\ConversationEventType;
use App\Enums\ConversationStatus;
use App\Enums\InstanceStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\UserRole;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationEvent;
use App\Models\Department;
use App\Models\Instance;
use App\Models\Message;
use App\Models\QuickReply;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Conversations\ProtocolGenerator;
use App\Support\BusinessHours;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Two demo companies: departments, users, settings, tags, quick replies, one
 * demo connection (not on the gateway, so nothing is ever sent) and a few
 * conversations. All passwords: "password".
 *
 * Safe to run again: records are matched by name, and conversations are only
 * added to a company that has none.
 */
class DemoTenantsSeeder extends Seeder
{
    public const DEMO_CONNECTION_NOTE = 'Conexão de demonstração, sem número pareado. Exclua-a e crie uma nova para usar o WhatsApp.';

    public function run(TenantContext $context, ProtocolGenerator $protocols): void
    {
        foreach ($this->companies() as $company) {
            $tenant = Tenant::query()->firstOrCreate(['name' => $company['name']], [
                'max_users' => 10,
                'max_instances' => 2,
            ]);

            $context->run($tenant->id, function () use ($company, $protocols) {
                $departments = collect($company['departments'])
                    ->mapWithKeys(fn (string $name) => [$name => Department::query()->firstOrCreate(['name' => $name])]);

                $users = collect();

                foreach ($company['users'] as [$name, $email, $role, $depts]) {
                    $user = User::query()->firstOrCreate(['email' => $email], [
                        'name' => $name,
                        'role' => $role,
                        'password' => 'password',
                    ]);
                    $user->departments()->sync($departments->only($depts)->pluck('id')->all());
                    $users[$name] = $user;
                }

                Setting::current()->update($company['settings']);

                $tags = collect($company['tags'])
                    ->mapWithKeys(fn (string $color, string $name) => [$name => Tag::query()->firstOrCreate(['name' => $name], ['color' => $color])]);

                foreach ($company['quick_replies'] as $shortcut => $body) {
                    QuickReply::query()->firstOrCreate(['shortcut' => $shortcut], ['body' => $body]);
                }

                if (Conversation::query()->exists()) {
                    return;
                }

                $instance = $this->demoInstance($company['connection'], $departments[$company['connection_department']]);

                foreach ($company['conversations'] as $conversation) {
                    $this->conversation($conversation, $instance, $departments, $users, $tags, $protocols);
                }
            });
        }
    }

    private function demoInstance(string $label, Department $department): Instance
    {
        $webhookToken = Str::random(64);

        $instance = new Instance([
            'label' => $label,
            'department_id' => $department->id,
            'status' => InstanceStatus::Disconnected,
        ]);

        $instance->forceFill([
            'evolution_name' => 'cw-'.Str::lower((string) Str::ulid()),
            'token' => Str::random(48),
            'webhook_token' => $webhookToken,
            'webhook_token_hash' => Instance::hashWebhookToken($webhookToken),
            'last_error' => self::DEMO_CONNECTION_NOTE,
        ])->save();

        return $instance;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  Collection<string, Department>  $departments
     * @param  Collection<string, User>  $users
     * @param  Collection<string, Tag>  $tags
     */
    private function conversation(array $spec, Instance $instance, Collection $departments, Collection $users, Collection $tags, ProtocolGenerator $protocols): void
    {
        [$name, $phone, $contactTags] = $spec['contact'];
        $start = CarbonImmutable::now()->subMinutes($spec['minutes_ago'])->startOfMinute();
        $at = fn (int $minutes) => $start->addMinutes($minutes);

        $contact = Contact::query()->create(['push_name' => $name, 'phone' => $phone, 'jid' => $phone.'@s.whatsapp.net']);
        $contact->tags()->sync($tags->only($contactTags)->pluck('id')->all());

        $agent = isset($spec['agent']) ? $users[$spec['agent']] : null;

        $conversation = new Conversation([
            'contact_id' => $contact->id,
            'instance_id' => $instance->id,
            'department_id' => $departments[$spec['department']]->id,
            'user_id' => $agent?->id,
            'status' => $spec['status'],
            'protocol' => $protocols->next(),
        ]);
        $conversation->forceFill(['created_at' => $start, 'updated_at' => $start])->save();

        $last = null;
        $firstResponse = null;
        $unread = 0;

        foreach ($spec['messages'] as [$direction, $minutes, $body]) {
            $inbound = $direction === 'in';
            $author = $inbound ? null : $agent;

            $message = new Message([
                'conversation_id' => $conversation->id,
                'contact_id' => $contact->id,
                'instance_id' => $instance->id,
                'user_id' => $author?->id,
                'direction' => $inbound ? MessageDirection::In : MessageDirection::Out,
                'type' => MessageType::Text,
                'body' => $body,
                'wa_message_id' => 'DEMO'.Str::upper(Str::random(16)),
                'status' => $inbound ? MessageStatus::Delivered : MessageStatus::Read,
                'sent_at' => $at($minutes),
            ]);
            $message->forceFill(['created_at' => $at($minutes), 'updated_at' => $at($minutes)])->save();

            $firstResponse ??= $author ? $at($minutes) : null;
            $unread = $inbound ? $unread + 1 : 0;
            $last = $message;
        }

        foreach ($spec['events'] ?? [] as [$type, $minutes, $userName, $body, $data]) {
            $event = new ConversationEvent([
                'conversation_id' => $conversation->id,
                'user_id' => $users[$userName]->id,
                'type' => $type,
                'body' => $body,
                'data' => $data,
            ]);
            $event->forceFill(['created_at' => $at($minutes)])->save();
        }

        $closed = $spec['status'] === ConversationStatus::Closed;

        $conversation->forceFill([
            'last_message_preview' => $last ? mb_substr($last->preview(), 0, 200) : null,
            'last_message_at' => $last?->sent_at,
            'first_response_at' => $firstResponse,
            'unread_count' => $closed ? 0 : $unread,
            'closed_at' => $closed ? $at($spec['closed_after']) : null,
        ])->save();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function companies(): array
    {
        $note = ConversationEventType::Note;
        $assumed = ConversationEventType::Assumed;
        $transferred = ConversationEventType::Transferred;
        $closed = ConversationEventType::Closed;

        return [
            [
                'name' => 'Acme Materiais de Construção',
                'departments' => ['Comercial', 'Suporte', 'Financeiro'],
                'users' => [
                    ['Ana Admin', 'ana@acme.test', UserRole::Admin, ['Comercial', 'Suporte', 'Financeiro']],
                    ['Sérgio Supervisor', 'sergio@acme.test', UserRole::Supervisor, ['Comercial', 'Suporte']],
                    ['Carla Atendente', 'carla@acme.test', UserRole::Agent, ['Comercial']],
                    ['Diego Atendente', 'diego@acme.test', UserRole::Agent, ['Suporte']],
                ],
                'settings' => [
                    'signature_enabled' => true,
                    'business_hours' => array_replace_recursive(BusinessHours::defaults(), [
                        'enabled' => true,
                        'days' => ['6' => ['open' => true, 'from' => '08:00', 'to' => '12:00']],
                    ]),
                    'greeting_message' => 'Olá, {{nome}}! Bem-vindo à Acme. Seu protocolo é {{protocolo}}. Já vamos te atender.',
                    'away_message' => 'Olá, {{nome}}! Nosso horário é de segunda a sexta, das 8h às 18h, e sábado até as 12h. Respondemos assim que abrirmos.',
                    'closing_message' => 'Atendimento {{protocolo}} finalizado. Obrigado pelo contato, {{nome}}!',
                ],
                'tags' => ['VIP' => 'warning', 'Atacado' => 'info', 'Inadimplente' => 'danger'],
                'quick_replies' => [
                    'ola' => 'Olá, {{nome}}! Aqui é {{atendente}}, da Acme. Como posso ajudar?',
                    'pix' => 'Nossa chave Pix é o CNPJ 00.000.000/0001-00. Depois do pagamento, envie o comprovante por aqui.',
                    'protocolo' => 'O protocolo do seu atendimento é {{protocolo}}.',
                    'horario' => 'Atendemos de segunda a sexta, das 8h às 18h, e aos sábados das 8h às 12h.',
                ],
                'connection' => 'Loja (demonstração)',
                'connection_department' => 'Comercial',
                'conversations' => [
                    [
                        'contact' => ['João Pereira', '5511990000101', ['VIP']],
                        'department' => 'Comercial',
                        'status' => ConversationStatus::Pending,
                        'minutes_ago' => 12,
                        'messages' => [
                            ['in', 0, 'Boa tarde! Vocês têm cimento CP II em estoque?'],
                            ['in', 1, 'Preciso de 40 sacos para entrega amanhã.'],
                        ],
                    ],
                    [
                        'contact' => ['Marina Costa', '5511990000102', ['Atacado']],
                        'department' => 'Comercial',
                        'status' => ConversationStatus::Open,
                        'agent' => 'Carla Atendente',
                        'minutes_ago' => 45,
                        'messages' => [
                            ['in', 0, 'Oi, queria um orçamento de porcelanato 60x60.'],
                            ['out', 3, 'Olá, Marina! Aqui é a Carla. Quantos metros quadrados você precisa?'],
                            ['in', 6, 'Uns 45 m², para a sala e a cozinha.'],
                        ],
                        'events' => [[$assumed, 2, 'Carla Atendente', null, null]],
                    ],
                    [
                        'contact' => ['Roberto Alves', '5511990000103', []],
                        'department' => 'Suporte',
                        'status' => ConversationStatus::Open,
                        'agent' => 'Diego Atendente',
                        'minutes_ago' => 95,
                        'messages' => [
                            ['in', 0, 'Meu pedido 4821 chegou com uma peça quebrada.'],
                            ['out', 5, 'Sinto muito, Roberto. Pode mandar uma foto da peça?'],
                            ['in', 9, 'Mandei agora há pouco pelo e-mail.'],
                        ],
                        'events' => [
                            [$assumed, 4, 'Diego Atendente', null, null],
                            [$note, 10, 'Diego Atendente', 'Cliente recorrente. Trocar sem custo de frete.', null],
                        ],
                    ],
                    [
                        'contact' => ['Paulo Mendes', '5511990000104', []],
                        'department' => 'Suporte',
                        'status' => ConversationStatus::Pending,
                        'minutes_ago' => 30,
                        'messages' => [
                            ['in', 0, 'Comprei um aquecedor e não sei como instalar o registro.'],
                            ['in', 2, 'Vocês têm algum técnico que indica?'],
                        ],
                        'events' => [
                            [$transferred, 4, 'Carla Atendente', 'Dúvida técnica sobre instalação.', ['from_department' => 'Comercial', 'from_user' => null, 'to_department' => 'Suporte', 'to_user' => null]],
                        ],
                    ],
                    [
                        'contact' => ['Fernanda Lima', '5511990000105', ['Inadimplente']],
                        'department' => 'Financeiro',
                        'status' => ConversationStatus::Closed,
                        'agent' => 'Ana Admin',
                        'minutes_ago' => 26 * 60,
                        'closed_after' => 15,
                        'messages' => [
                            ['in', 0, 'Pode me mandar a segunda via do boleto?'],
                            ['out', 4, 'Claro, Fernanda! Enviei para o seu e-mail cadastrado.'],
                            ['in', 10, 'Recebi, obrigada!'],
                        ],
                        'events' => [
                            [$assumed, 3, 'Ana Admin', null, null],
                            [$closed, 15, 'Ana Admin', null, null],
                        ],
                    ],
                    [
                        'contact' => ['Gustavo Ribeiro', '5511990000106', ['Atacado', 'VIP']],
                        'department' => 'Comercial',
                        'status' => ConversationStatus::Closed,
                        'agent' => 'Carla Atendente',
                        'minutes_ago' => 3 * 24 * 60,
                        'closed_after' => 40,
                        'messages' => [
                            ['in', 0, 'Bom dia! Qual o prazo de entrega para Campinas?'],
                            ['out', 2, 'Bom dia, Gustavo! Entregamos em até 2 dias úteis.'],
                            ['in', 30, 'Perfeito, vou fechar o pedido pelo site.'],
                        ],
                        'events' => [
                            [$assumed, 1, 'Carla Atendente', null, null],
                            [$closed, 40, 'Carla Atendente', null, null],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'Bella Clínica Odontológica',
                'departments' => ['Agendamento', 'Pós-atendimento'],
                'users' => [
                    ['Beatriz Admin', 'beatriz@bella.test', UserRole::Admin, ['Agendamento', 'Pós-atendimento']],
                    ['Rafael Atendente', 'rafael@bella.test', UserRole::Agent, ['Agendamento']],
                ],
                'settings' => [
                    'business_hours' => array_replace_recursive(BusinessHours::defaults(), [
                        'enabled' => true,
                        'days' => collect(range(1, 5))->mapWithKeys(fn (int $day) => [(string) $day => ['open' => true, 'from' => '09:00', 'to' => '19:00']])->all(),
                    ]),
                    'greeting_message' => 'Olá, {{nome}}! Você está falando com a Clínica Bella. Em instantes alguém da recepção responde.',
                    'away_message' => 'Olá, {{nome}}! Atendemos de segunda a sexta, das 9h às 19h. Deixe sua mensagem que retornamos.',
                    'closing_message' => 'Obrigada pelo contato, {{nome}}! Protocolo {{protocolo}}.',
                ],
                'tags' => ['Ortodontia' => 'primary', 'Convênio' => 'info', 'Particular' => 'gray'],
                'quick_replies' => [
                    'ola' => 'Olá, {{nome}}! Aqui é {{atendente}}, da Clínica Bella. Como posso ajudar?',
                    'agenda' => 'Temos horários na terça às 14h ou na quinta às 9h. Qual fica melhor?',
                    'confirmar' => 'Consulta confirmada! Chegue 10 minutos antes e traga um documento com foto.',
                ],
                'connection' => 'Recepção (demonstração)',
                'connection_department' => 'Agendamento',
                'conversations' => [
                    [
                        'contact' => ['Luciana Rocha', '5521990000201', ['Ortodontia']],
                        'department' => 'Agendamento',
                        'status' => ConversationStatus::Pending,
                        'minutes_ago' => 8,
                        'messages' => [
                            ['in', 0, 'Oi! Gostaria de marcar uma avaliação para aparelho.'],
                        ],
                    ],
                    [
                        'contact' => ['Carlos Eduardo', '5521990000202', ['Convênio']],
                        'department' => 'Agendamento',
                        'status' => ConversationStatus::Open,
                        'agent' => 'Rafael Atendente',
                        'minutes_ago' => 50,
                        'messages' => [
                            ['in', 0, 'Vocês atendem pelo convênio?'],
                            ['out', 2, 'Atendemos, sim! Quer agendar uma consulta?'],
                            ['in', 5, 'Quero, de preferência à tarde.'],
                        ],
                        'events' => [[$assumed, 1, 'Rafael Atendente', null, null]],
                    ],
                    [
                        'contact' => ['Sandra Melo', '5521990000203', ['Particular']],
                        'department' => 'Pós-atendimento',
                        'status' => ConversationStatus::Closed,
                        'agent' => 'Beatriz Admin',
                        'minutes_ago' => 2 * 24 * 60,
                        'closed_after' => 20,
                        'messages' => [
                            ['in', 0, 'A sensibilidade depois da limpeza é normal?'],
                            ['out', 6, 'É normal nos primeiros dias, Sandra. Se continuar depois de uma semana, nos avise.'],
                            ['in', 12, 'Combinado, obrigada.'],
                        ],
                        'events' => [
                            [$assumed, 5, 'Beatriz Admin', null, null],
                            [$closed, 20, 'Beatriz Admin', null, null],
                        ],
                    ],
                ],
            ],
        ];
    }
}
