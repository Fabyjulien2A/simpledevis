# Validation complète des tests SimpleDevis

Audit du 28 novembre 2026.

## Résultats finaux

Les deux exécutions complètes ont réussi. Leur inventaire nominatif, leur empreinte de sources et leur nombre d’assertions sont identiques. Aucun échec ni erreur n’indique de contamination entre les suites Saloon, Validator, OAuth, PDF ou les autres familles dans les deux ordres vérifiés.

| Mesure | Ordre normal | Graine 1709 | Audit ciblé |
|---|---:|---:|---:|
| Tests exécutés | 4 966 | 4 966 | 457 |
| Réussis | 4 966 | 4 966 | 457 |
| Échecs | 0 | 0 | 0 |
| Erreurs | 0 | 0 | 0 |
| Assertions | 32 518 | 32 518 | 4 560 |
| Ignorés | 0 | 0 | 0 |
| Incomplets | 0 | 0 | 0 |
| Risqués | 0 | 0 | 0 |
| Avertissements et notices | 0 | 0 | 0 |
| Dépréciations | 308 occurrences, 86 tests | 308 occurrences, 86 tests | 0 |
| Durée Pest | 18 min 56,09 s | 19 min 11,32 s | 6 min 43,06 s |
| Pic d’allocation PHP relevé | 430 Mio | 428 Mio | — |
| Cas historiques validés nominativement | 198/198 | 198/198 | — |

Les dépréciations concernent `BigDecimal::stripTrailingZeros()`. Les tests concernés terminent avec leurs assertions. Les deux exécutions complètes ont rendu le code de sortie 0 et respecté la limite de mémoire. Les durées Pest commencent après la préparation de la copie. La durée de l’audit ciblé additionne ses deux lots de 189 et 268 cas.

Empreinte SHA-256 des sources des deux passages complets  
`327865fe9de6172566e25a1014a6ee334ba4cb0571300ed7e227a73a320da435`

### Relevé des 198 échecs initiaux

| Catégorie de l’audit | Réussis en ordre normal | Réussis avec la graine 1709 |
|---|---:|---:|
| OAuth historique | 33/33 | 33/33 |
| Interface d’émission électronique | 7/7 | 7/7 |
| Résolveur global Saloon | 70/70 | 70/70 |
| Façade Validator et conteneur | 38/38 | 38/38 |
| `PendingRequest` du dépôt expérimental | 44/44 | 44/44 |
| Logos et archives PDF | 6/6 | 6/6 |
| **Total** | **198/198** | **198/198** |

Le relevé retrouve 193 identités exactes. Pour cinq cas OAuth, il associe le libellé ou le jeu de données historique au scénario équivalent exécuté, avec la justification de chaque correspondance. Aucun des 198 contrôles n’est resté sans correspondance, en échec ou ignoré. [Relevé nominatif](audit-tests-complet-198-resultats.csv)

### Résultats par famille fonctionnelle

| Famille | Réussis en ordre normal | Réussis avec la graine 1709 |
|---|---:|---:|
| CII, qualification et préparation | 1 972 | 1 972 |
| Émission et dépôt | 601 | 601 |
| Annuaire, routage et vérification des parties | 581 | 581 |
| Facturation, devis, parties et avoirs | 523 | 523 |
| OAuth et diagnostics OAuth | 404 | 404 |
| Périmètre sandbox et outils hors ligne | 303 | 303 |
| Autres fonctions et socle | 246 | 246 |
| PDF, logos, courriel et téléchargement | 177 | 177 |
| Réception et suivi | 159 | 159 |
| **Total** | **4 966** | **4 966** |

Les résultats par cas et les compteurs JUnit sont conservés dans le dépôt. [Inventaire complet des cas](audit-tests-complet-inventaire.csv) · [Synthèse structurée](audit-tests-complet-resultats.json)

## Périmètre et comparaison historique

Le fichier [phpunit.xml](../phpunit.xml) déclare les suites `Unit` et `Feature`. Pest a découvert 4 966 cas dans chacune des deux exécutions complètes. Les jeux de données Pest sont comptés comme des cas individuels.

Le relevé initial comptait 4 957 cas. Les neuf cas supplémentaires se répartissent comme suit.

| Périmètre | Avant | Après | Écart |
|---|---:|---:|---:|
| OAuth historique | 48 | 55 | +7 |
| Interface d’émission électronique | 19 | 20 | +1 |
| Archives de logos PDF | 36 | 37 | +1 |

Pour OAuth, la reconnexion est vérifiée avec un contexte qualifié et un contexte hérité (+1). Le refus d’un contexte existant incompatible couvre l’environnement, le client et l’URL (+2). Quatre cas vérifient une modification concurrente pendant la vérification finale (+4). Les deux cas OAuth où le jeu de données a changé vérifient toujours un numéro distant tiers et un schéma distant incompatible. Le scénario de concurrence des workers tient compte de la réservation désormais validée en transaction avant le POST.

Le cas d’interface ajouté vérifie l’affichage du registre accepté quand le périmètre du suivi est incompatible. Le cas PDF ajouté utilise la même image synthétique à l’intérieur et à l’extérieur du chroot Dompdf.

## Reproduction

Les commandes sont à lancer depuis la racine du dépôt, sous Windows avec PHP CLI, ses extensions XAMPP, PowerShell et Python 3. Le lanceur copie les dépendances Composer installées et les ressources Vite déjà construites sous `public/build`. La campagne a utilisé PHP 8.2.12, Pest 3.8.6, PHPUnit 11.5.50, Laravel 12.56.0, Saloon 4.0.0 et Dompdf 3.1.5. Les exécutions complètes utilisent chacune un processus Pest et sa propre copie temporaire. Quelques tests démarrent leurs propres sous-processus pour vérifier le chargement du profil sandbox, les verrous et les outils CLI. Le script existant des 457 cas conserve ses deux lots.

```powershell
powershell.exe -NoProfile -ExecutionPolicy Bypass -File docs/audit-tests-complet.ps1 -Mode Normal
powershell.exe -NoProfile -ExecutionPolicy Bypass -File docs/audit-tests-complet.ps1 -Mode Aleatoire -Seed 1709
powershell.exe -NoProfile -ExecutionPolicy Bypass -File docs/audit-tests-complet.ps1 -Mode Cibles
```

Le lanceur copie le code, les dépendances installées et les fixtures, y compris les nouveaux fichiers de test. Il laisse en place le stockage applicatif, le lien public vers ce stockage et les profils d’environnement d’origine. Il prépare un profil `testing` et un profil sandbox fictif pour les tests du chargement explicite. Ce dernier test désactive PDO dans son sous-processus.

Avant chaque exécution, la prévalidation démarre Laravel et vérifie `APP_ENV=testing`, le pilote PDO SQLite, `:memory:`, la liste des schémas SQLite et l’emplacement du stockage isolé. Le seul pilote PDO chargé est SQLite. PHP CLI utilise un fichier INI temporaire, les wrappers HTTP et FTP désactivés et les fonctions de connexion bloquées. Les sous-processus PHP héritent d’un INI avec `allow_url_fopen=0`. La limite est de 1 024 Mio pour les exécutions complètes et de 512 Mio pour les deux lots du script ciblé. Le relevé initial avait documenté une interruption à 128 Mio. Le paramètre `-MemoryLimitMiB` permet de régler uniquement la limite du processus complet.

Les transports métier passent par les doubles des suites. Les fichiers générés et les archives de test restent dans les copies temporaires ou leurs répertoires dédiés. Les options du projet sont préservées.

Après exécution, renseigner les trois chemins de rapports locaux affichés par le lanceur, puis reconstruire les inventaires.

```powershell
$normal = '<repertoire affiche pour Normal>'
$aleatoire = '<repertoire affiche pour Aleatoire>'
$cibles = '<repertoire affiche pour Cibles>'
$lots = Get-ChildItem (Join-Path $cibles 'temp/*/lot-*.xml') | Sort-Object Name
python docs/audit-tests-complet-resultats.py --normal $normal --aleatoire $aleatoire --cibles $lots[0].FullName $lots[1].FullName
```

Le rapprochement utilise le fichier relatif, la classe, le libellé du cas et le jeu de données. Les cinq correspondances OAuth sont explicites dans le script et dans le relevé historique. L’inventaire intégral utilise une empreinte SHA-256 de cette même identité. Le relevé des 198 cas conserve le numéro de ligne du CSV initial et masque les adresses et identifiants longs dans les libellés affichés. Le dépôt conserve les résultats structurés et les références aux cas, sans copier les sorties brutes, traces, requêtes, corps de réponse ou chemins personnels.

## Incidents du banc d’audit

Les deux premiers passages ont exécuté 4 966 cas chacun. Ils ont retrouvé les 198 cas historiques et obtenu 4 965 réussites et un échec de `SandboxDatabaseIsolationTest.php` par ordre. Le profil sandbox fictif du lanceur omettait l’identifiant local, le schéma et le numéro de l’entreprise sandbox. Le sous-processus renvoyait un diagnostic à la place de sa seconde ligne JSON. Après ajout des trois champs fictifs au lanceur, la reproduction a renvoyé les deux lignes attendues et confirmé que PDO était fermé. Les deux ordres ont été relancés depuis des copies neuves. Le test et l’application sont restés inchangés.

Un fichier SQLite local inutilisé a été copié à la préparation, puis supprimé des copies temporaires. Le lanceur exclut désormais ces fichiers. Les prévalidations avaient confirmé la connexion en mémoire et le fichier source est intact.

Certains libellés de jeux de données contiennent des octets UTF-8 incomplets dans le JUnit brut. L’analyse encode ces octets en échappements ASCII avant de lire le XML, en conservant leur valeur dans l’identité. Les totaux JUnit, les cas terminés et le rapprochement historique restent vérifiables.

## Couverture et limites

Le classement fonctionnel repose sur le nom du fichier de test. Il décrit les cas effectivement exécutés par famille et ne constitue pas une mesure de couverture des lignes ou des branches.

Les exécutions couvrent notamment les parcours locaux de facturation, les contrôles d’accès, l’émission et le dépôt simulés, les contrôles OAuth et de périmètre, la qualification CII, la réception, le suivi et l’intégration des logos dans les PDF. Les résultats portent sur ces contrôles et transports fictifs.

Stripe et Cashier figurent dans les dépendances et les routes de facturation. La suite ne fournit pas de scénarios dédiés pour le Checkout payant, le portail de facturation, les webhooks ou le cycle de vie d’un abonnement Stripe avec un transport simulé. Le test d’inscription couvre l’inscription locale. La révocation OAuth distante et la synchronisation automatique planifiée restent en dehors de la validation fonctionnelle.
