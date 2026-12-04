<?php

namespace App\Services\SuperPdp;

/** Display metadata for independent observations in the archived OpenAPI 1.39.0.beta contract. */
final readonly class SuperPdpEventPresentation
{
    private const EVENTS = [
        'fr:200' => ['Déposée', 'transmission'],
        'fr:201' => ['Envoyée', 'transmission'],
        'fr:202' => ['Reçue par la plateforme', 'transmission'],
        'fr:203' => ['Mise à disposition', 'transmission'],
        'fr:204' => ['Prise en charge', 'commercial'],
        'fr:205' => ['Approuvée', 'commercial', 'success'],
        'fr:206' => ['Approuvée partiellement', 'commercial', 'warning'],
        'fr:207' => ['En litige', 'commercial', 'warning'],
        'fr:208' => ['Suspendue', 'commercial', 'warning'],
        'fr:209' => ['Complétée', 'commercial'],
        'fr:210' => ['Refusée', 'commercial', 'danger'],
        'fr:211' => ['Paiement transmis', 'declared_payment'],
        'fr:212' => ['Encaissée', 'declared_payment'],
        'fr:213' => ['Rejetée', 'technical', 'danger'],
        // Mentioned only in the description (501) or creation enum (220).
        'fr:501' => ['Irrecevable (description OpenAPI)', 'unknown', 'neutral'],
        'fr:220' => ['Événement français non défini', 'unknown', 'neutral'],
        'api:uploaded' => ['Dépôt enregistré après contrôle syntaxique', 'technical'],
        'api:invalid' => ['Erreur avant transmission au point d’accès externe', 'technical', 'danger'],
        'api:validated' => ['Contrôles sémantiques réussis', 'technical', 'success'],
        'api:sent' => ['Transmise au point d’accès distant', 'transmission'],
        'api:rejected' => ['Rejetée par le point d’accès distant', 'technical', 'danger'],
        'api:received' => ['Réception par un autre point d’accès', 'transmission'],
        'api:acknowledged' => ['Accusé de réception du point d’accès distant', 'technical'],
        'api:accepted' => ['Acceptée sans erreur par le point d’accès distant', 'technical', 'success'],
    ];

    private const PPF_FILES = [
        'validated' => 'dépôt déclaré',
        'refused' => 'refus déclaré',
        'payment-received' => 'encaissement déclaré',
        'rejected' => 'rejet déclaré',
        'flow-1' => 'flux 1',
    ];

    private function __construct(
        public ?string $code,
        public ?string $message,
        public string $label,
        public string $category,
        public string $tone,
    ) {}

    public static function fromProvider(?string $code, ?string $message): self
    {
        $definition = self::EVENTS[$code ?? ''] ?? self::ppfDefinition($code)
            ?? ['Événement SUPER PDP', 'unknown', 'neutral'];

        return new self($code, $message, $definition[0], $definition[1], $definition[2] ?? 'info');
    }

    public function categoryLabel(): string
    {
        return match ($this->category) {
            'technical' => 'Technique',
            'transmission' => 'Transmission',
            'commercial' => 'Traitement commercial',
            'declared_payment' => 'Paiement déclaré',
            'ppf' => 'Échange avec le PPF',
            default => 'Signification non confirmée',
        };
    }

    public function tracksInvoice(): bool
    {
        return in_array($this->category, ['technical', 'transmission', 'commercial'], true);
    }

    public function badgeClass(): string
    {
        return match ($this->tone) {
            'info' => 'bg-blue-100 text-blue-700',
            'success' => 'bg-green-100 text-green-700',
            'warning' => 'bg-amber-100 text-amber-700',
            'danger' => 'bg-red-100 text-red-700',
            default => 'bg-gray-100 text-gray-700',
        };
    }

    private static function ppfDefinition(?string $code): ?array
    {
        foreach (self::PPF_FILES as $type => $label) {
            $prefix = 'ppf:'.$type;
            $definition = match ($code) {
                $prefix => ['Fichier déposé au PPF', 'info'],
                $prefix.'-ack' => ['Fichier reçu et techniquement valide', 'success'],
                $prefix.'-ack-error' => ['Fichier reçu mais techniquement invalide', 'danger'],
                $prefix.'-rejected' => ['Fichier rejeté après traitement par le PPF', 'danger'],
                'ppf:flow-1-response-ok' => $type === 'flow-1' ? ['Fichier traité avec succès par le PPF', 'success'] : null,
                default => null,
            };
            if ($definition !== null) {
                return [$definition[0].' · '.$label, 'ppf', $definition[1]];
            }
        }

        return null;
    }
}
