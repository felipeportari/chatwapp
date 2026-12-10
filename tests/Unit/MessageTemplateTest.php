<?php

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use App\Support\MessageTemplate;

function templateConversation(?string $name, ?string $pushName = null): Conversation
{
    $conversation = new Conversation(['protocol' => '2026000042']);
    $conversation->setRelation('contact', new Contact(['name' => $name, 'push_name' => $pushName]));

    return $conversation;
}

test('variables are filled', function () {
    $text = MessageTemplate::render('Olá, {{nome}}! Sou {{atendente}}, protocolo {{protocolo}}.', templateConversation('Maria'), new User(['name' => 'Carla']));

    expect($text)->toBe('Olá, Maria! Sou Carla, protocolo 2026000042.');
});

test('the WhatsApp name is used when the contact has no saved name', function () {
    expect(MessageTemplate::render('Oi {{nome}}', templateConversation(null, 'Mari')))->toBe('Oi Mari');
});

test('the name saved in the phone address book is never sent to the customer', function () {
    $conversation = templateConversation(null, 'Mari');
    $conversation->contact->phonebook_name = 'Mari - cobrança atrasada';

    expect($conversation->contact->display_name)->toBe('Mari - cobrança atrasada')
        ->and(MessageTemplate::render('Oi {{nome}}', $conversation))->toBe('Oi Mari');
});

test('missing values leave tidy punctuation', function (string $template, string $expected) {
    expect(MessageTemplate::render($template, templateConversation(null)))->toBe($expected);
})->with([
    ['Olá, {{nome}}!', 'Olá!'],
    ['Olá {{nome}}, tudo bem?', 'Olá, tudo bem?'],
    ['Atendente: {{atendente}}', 'Atendente:'],
]);

test('text without variables is left untouched', function () {
    expect(MessageTemplate::render("  Linha 1\n\nLinha 2 ,  ok  ", templateConversation('Maria')))->toBe("  Linha 1\n\nLinha 2 ,  ok  ");
});
