<?php

use App\Services\SuperPdp\SuperPdpEventPresentation;

it('uses the documented French labels and preserves the original code and message', function (string $code, string $label, string $category) {
    $event = SuperPdpEventPresentation::fromProvider($code, 'Texte original du fournisseur');

    expect($event->label)->toBe($label)->and($event->category)->toBe($category)
        ->and($event->code)->toBe($code)->and($event->message)->toBe('Texte original du fournisseur');
})->with([
    ['fr:200', 'Déposée', 'transmission'],
    ['fr:201', 'Envoyée', 'transmission'],
    ['fr:202', 'Reçue par la plateforme', 'transmission'],
    ['fr:203', 'Mise à disposition', 'transmission'],
    ['fr:204', 'Prise en charge', 'commercial'],
    ['fr:205', 'Approuvée', 'commercial'],
    ['fr:206', 'Approuvée partiellement', 'commercial'],
    ['fr:207', 'En litige', 'commercial'],
    ['fr:208', 'Suspendue', 'commercial'],
    ['fr:209', 'Complétée', 'commercial'],
    ['fr:210', 'Refusée', 'commercial'],
    ['fr:211', 'Paiement transmis', 'declared_payment'],
    ['fr:212', 'Encaissée', 'declared_payment'],
    ['fr:213', 'Rejetée', 'technical'],
]);

it('distinguishes the documented API events', function (string $suffix, string $label, string $category, string $tone) {
    $event = SuperPdpEventPresentation::fromProvider('api:'.$suffix, null);
    expect($event->label)->toBe($label)->and($event->category)->toBe($category)->and($event->tone)->toBe($tone);
})->with([
    ['uploaded', 'Dépôt enregistré après contrôle syntaxique', 'technical', 'info'],
    ['invalid', 'Erreur avant transmission au point d’accès externe', 'technical', 'danger'],
    ['validated', 'Contrôles sémantiques réussis', 'technical', 'success'],
    ['sent', 'Transmise au point d’accès distant', 'transmission', 'info'],
    ['rejected', 'Rejetée par le point d’accès distant', 'technical', 'danger'],
    ['received', 'Réception par un autre point d’accès', 'transmission', 'info'],
    ['acknowledged', 'Accusé de réception du point d’accès distant', 'technical', 'info'],
    ['accepted', 'Acceptée sans erreur par le point d’accès distant', 'technical', 'success'],
]);

it('recognizes every read code in the archived OpenAPI and distinguishes PPF response stages', function () {
    $spec = json_decode(file_get_contents(dirname(__DIR__, 4).'/resources/schemas/superpdp/1.39.0.beta/openapi.json'), true, 512, JSON_THROW_ON_ERROR);
    foreach ($spec['components']['schemas']['status_code']['enum'] as $code) {
        $event = SuperPdpEventPresentation::fromProvider($code, null);
        expect($event->category)->not->toBe('unknown');
        if (str_starts_with($code, 'ppf:')) {
            $tone = match (true) {
                str_ends_with($code, '-ack-error'), str_ends_with($code, '-rejected') => 'danger',
                str_ends_with($code, '-ack'), str_ends_with($code, '-response-ok') => 'success',
                default => 'info',
            };
            // The base file named rejected is a notice sent to the PPF.
            expect($event->category)->toBe('ppf')->and($event->tone)->toBe($code === 'ppf:rejected' ? 'info' : $tone);
        }
    }
    expect(SuperPdpEventPresentation::fromProvider('ppf:flow-1-response-ok', null)->label)
        ->toBe('Fichier traité avec succès par le PPF · flux 1');
});

it('keeps ambiguous and unrecognized codes neutral with their original provider text', function (?string $code, string $label) {
    $event = SuperPdpEventPresentation::fromProvider($code, 'Texte fournisseur');
    expect($event->label)->toBe($label)->and($event->code)->toBe($code)->and($event->message)->toBe('Texte fournisseur')
        ->and($event->tone)->toBe('neutral')->and($event->tracksInvoice())->toBeFalse();
})->with([
    ['fr:501', 'Irrecevable (description OpenAPI)'],
    ['fr:220', 'Événement français non défini'],
    ['ppf:refused-response-ok', 'Événement SUPER PDP'],
    ['api:future', 'Événement SUPER PDP'],
    ['fr:999', 'Événement SUPER PDP'],
    [null, 'Événement SUPER PDP'],
]);
