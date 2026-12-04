# Finalisation de SimpleDevis

L’objectif est de rendre SimpleDevis commercialisable pour les artisans et petites entreprises. Le développement se déroule localement. La qualification compte des résultats réellement obtenus, avec une distinction entre simulation, validation sandbox et qualification préalable à la production.

## Critères d’acceptation par chantier

| Chantier | Critères |
| --- | --- |
| 1. Suivi sortant | Un passage réel de la commande automatique en pilote sur la seule facture sandbox nº 86. Événements, curseur, horodatage et isolation vérifiés. Options temporaires fermées ensuite. |
| 2. Architecture électronique | Services réutilisables, responsabilités identifiables et séparation effective des périmètres sandbox et production. |
| 3. Vérification des parties | Identités et routage justifiés par les preuves disponibles, réutilisation bornée et traitement explicite des résultats absents ou ambigus. |
| 4. CII | Préparation et validation orchestrées sur les données figées. Intégrité, réutilisation idempotente et revalidation du CII archivé. |
| 5. Émission | Parcours simple avec accord explicite de l’utilisateur, réservation et dépôt uniques, reprise sûre et états compréhensibles. |
| 6. Réconciliation | Résolution des transmissions incertaines sur corrélation positive, journal durable et absence de renvoi automatique. |
| 7. Achats | Synchronisation, recherche, filtres, pagination, original, chronologie et droits isolés par entreprise. |
| 8. Planification | Commandes isolées et désactivables, verrous partagés, quotas, reprises, supervision et consignes d’exploitation. |
| 9. E-reporting | Classification, préparation, validation et suivi selon les obligations établies et les capacités documentées du fournisseur. |
| 10. OAuth | Liaison et état lisibles, contrôle d’identité, chiffrement, renouvellement sérialisé, reconnexion sûre et déconnexion. |
| 11. Interfaces | États non contradictoires, parcours clairs, dates utilisateur cohérentes, accessibilité et consultation sur mobile. |
| 12. Stripe | Cycle de vie simulé, prix configuré côté serveur, signatures, événements idempotents, droit d’accès correct et portail isolé. |
| 13. Décimaux | Dépréciations corrigées avec les mêmes résultats, arrondis et données historiques. |
| 14. Isolation | Propriété des données, secrets, fichiers privés et opérations de maintenance protégés avec régressions ciblées. |
| 15. Performance | Corriger les requêtes et chargements coûteux mesurés sans changer les résultats. |
| 16. Commercialisation | Inscription, onboarding, pages et assistance utilisables. Informations juridiques et commerciales à faire valider par le propriétaire. |
| 17. Déploiement | Prérequis, configuration, planification, migrations, sauvegardes, retour arrière, supervision et qualification documentés. |
| 18. Validation | Parcours simulés et concurrence isolée, puis suite intégrale comparée à la référence de 5 023 tests et 34 359 assertions. |

## Limites opérationnelles

- La base sandbox réelle sert uniquement au passage de suivi nº 86 explicitement autorisé. Les migrations réelles nécessitent un accord distinct. Les factures nº 84 et 85 et les données définitives et archives de la nº 86 sont préservées.
- Les tests utilisent SQLite en mémoire ou MariaDB temporaire avec transports simulés et blocage réseau PHP indépendant. Les identifiants et secrets restent hors des rapports.
- Le périmètre inclut les développements locaux et la préparation du déploiement. La production en ligne, les dépôts réels, les paiements Stripe et les transmissions réelles d’e-reporting restent fermés.

Le [suivi de la mission](finalisation-simpledevis-suivi.md) donne les résultats et le point de reprise.
