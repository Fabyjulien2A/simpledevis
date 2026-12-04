# Essai supervisé du suivi sortant SUPER PDP

Le pilote vise une seule nouvelle facture Burger Queen → Tricatel dans la base sandbox déjà migrée. Les factures nº 84 et 85 restent hors périmètre. Le numéro de facture, l’identifiant distant et l’UUID de tentative servent à la vérification visuelle. La configuration du pilote prend l’identifiant local numérique de la nouvelle facture, relevé dans son URL ou dans son lien de préparation.

## Créer, valider et déposer depuis SimpleDevis

1. Démarrer SimpleDevis avec `php artisan serve --env=sandbox --host=127.0.0.1 --port=8000 --no-reload`. Ouvrir `http://127.0.0.1:8000` et se connecter en tant que Burger Queen. Vérifier le bandeau sandbox et l’accès au stockage privé. Garder le suivi automatique fermé pendant tout le dépôt.
2. Dans **Factures**, créer un nouveau brouillon avec le profil **Sandbox SUPER PDP**. Sélectionner le client professionnel Tricatel appartenant à Burger Queen. Vérifier les adresses postales et les champs requis, saisir une ligne de test et contrôler les dates, la TVA et les totaux. Choisir **Valider définitivement** après revue de la notice **Facture de test — sans valeur fiscale**. Relever la référence `SBX-…` et l’ID local de cette nouvelle facture. Confirmer ensemble que ce document est distinct des nº 84 et 85.
3. Au moment convenu pour ouvrir les appels réels sandbox, vérifier les deux connexions dans **Facturation électronique**. Si nécessaire, chaque propriétaire utilise **Renouveler la connexion** ou **Reconnecter SUPER PDP** sur son compte. Sur la nouvelle facture Burger Queen, choisir **Préparer l’envoi électronique**, puis **Vérifier les parties sandbox**. Ouvrir le lien privé dans une session distincte connectée à Tricatel et choisir **Vérifier la destination Tricatel**. Revenir sur Burger Queen et attendre **Vérification réussie**. Les preuves et le jeton vendeur doivent encore être valides à la préparation et au dépôt.
4. Lors de l’ouverture convenue de la préparation, utiliser dans `.env.sandbox` `SUPERPDP_CII_WEB_ENABLED=true` et `SUPERPDP_CII_SANDBOX_CLIENT_ID` égal au client OAuth sandbox déjà configuré, puis redémarrer le serveur sandbox. Sur la nouvelle facture, cliquer sur **Préparer le document CII** pour autoriser sa conversion et sa validation sandbox. Contrôler la validation réelle et le contenu de l’archive privée. Si les preuves ont expiré, les renouveler via l’interface et, si elle le demande, utiliser **Revalider le CII archivé**.
5. Après revue et accord pour ce dépôt unique, ouvrir `SUPERPDP_HTTP_SANDBOX_ENABLED=true` et `SUPERPDP_HTTP_SANDBOX_OWNER_ENABLED=true` dans le profil sandbox et redémarrer le serveur. Sur la nouvelle facture, cocher l’accord et cliquer sur **Autoriser le dépôt sandbox**. **Envoyer électroniquement** réserve une tentative. Vérifier son nouvel UUID, cocher l’accord et cliquer une fois sur **Confirmer l’envoi électronique** avant expiration. Attendre **Dépôt accepté par SUPER PDP** et relever l’identifiant distant affiché dans **Suivi de la facturation électronique**. Un résultat refusé, incertain ou privé d’identifiant distant suspend le scénario pour examen.

## Programmer exactement deux créneaux

Une fois le dépôt accepté, fermer les ouvertures temporaires de CII et de dépôt. Lors de la bascule convenue, activer les quatre paramètres suivants ensemble, uniquement dans `.env.sandbox`, après avoir noté leurs valeurs initiales et celles des autres paramètres temporaires. Remplacer `ID_LOCAL` par les seuls chiffres de l’ID validé à l’étape 2.

```dotenv
SUPERPDP_SANDBOX_OUTGOING_STATUS_READ_ENABLED=true
SUPERPDP_SANDBOX_OUTGOING_STATUS_PILOT_ENABLED=true
SUPERPDP_SANDBOX_OUTGOING_STATUS_PILOT_INVOICE_ID=ID_LOCAL
SUPERPDP_SANDBOX_OUTGOING_STATUS_AUTO_SYNC_ENABLED=true
```

Pour observer deux lectures simples, vérifier que le jeton Burger Queen couvre la fin du second créneau avec plus de cinq minutes de marge et garder le renouvellement OAuth automatique sortant fermé pendant l’essai. Conserver la cadence des factures récentes de 15 minutes. Actualiser la fiche pour relever l’état de départ sans utiliser **Synchroniser les statuts**. Confirmer que le planificateur Laravel général ne tourne pas sur ce sandbox pendant l’observation. Les commandes ci-dessous sont à exécuter ensemble seulement le jour du test.

Le pilote respecte l’échéance de cette facture et la pause de quota partagée du suivi sortant. Il laisse la position de rotation du lot général intacte. Une cible invalide ou non admissible entraîne un refus, sans traitement général.

Dans PowerShell, depuis la racine du projet sur le poste Windows réglé à l’heure de Paris, programmer deux déclenchements uniques. Saisir une date et une heure futures aux minutes 05, 20, 35 ou 50, avec suffisamment de temps pour vérifier l’action avant le premier départ.

```powershell
$taskName = 'SimpleDevis-Sandbox-SuiviSortant-Pilote'
$firstSlot = [datetime]::ParseExact(
    (Read-Host 'Premier créneau Paris (aaaa-MM-jj HH:mm)'),
    'yyyy-MM-dd HH:mm', [Globalization.CultureInfo]::InvariantCulture
)
if ($firstSlot -le (Get-Date) -or $firstSlot.Minute -notin 5, 20, 35, 50) {
    throw 'Choisir une heure future à la minute 05, 20, 35 ou 50.'
}
if (Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue) {
    throw 'Ce nom de tâche existe déjà. Examiner la tâche existante avant de continuer.'
}
$project = (Get-Location).Path
if (-not (Test-Path -LiteralPath (Join-Path $project 'artisan'))) {
    throw 'Se placer à la racine de SimpleDevis.'
}
$php = (Get-Command php.exe -CommandType Application -ErrorAction Stop).Source
$action = New-ScheduledTaskAction -Execute $php -WorkingDirectory $project `
    -Argument 'artisan superpdp:sync-outgoing-statuses --env=sandbox --pilot-scheduled'
$triggers = @(
    New-ScheduledTaskTrigger -Once -At $firstSlot
    New-ScheduledTaskTrigger -Once -At ($firstSlot.AddMinutes(15))
)
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$principal = New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) `
    -LogonType Interactive -RunLevel Limited
Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $triggers -Settings $settings -Principal $principal
(Get-ScheduledTask -TaskName $taskName).Actions | Format-List Execute, Arguments, WorkingDirectory
(Get-ScheduledTask -TaskName $taskName).Triggers | Format-Table StartBoundary, Enabled
```

Garder la session Windows ouverte et le poste éveillé. L’action appelle directement Artisan pour le suivi sortant. `--pilot-scheduled` exige un pilote valide et applique les mêmes minutes que l’événement Laravel. Elle n’invoque ni `schedule:run`, ni la réception `superpdp:sync-invoices`, ni une autre tâche Laravel. L’appel Artisan habituel `superpdp:sync-outgoing-statuses --env=sandbox` applique le même ciblage dès que le pilote est configuré. Ne pas l’exécuter entre les deux déclenchements afin de conserver une observation automatique.

## Observer et désactiver

- Après chaque créneau, relever `Get-ScheduledTaskInfo -TaskName $taskName` et chercher le **Bilan du créneau pilote sortant sandbox** dans le journal Laravel. Le résultat attendu est une tentative terminée, zéro échec et `stop=done` à chaque passage. Une facture éligible dont l’échéance est encore future donne `pilot_not_due`. Un quota, un verrou occupé ou un passage hors créneau ne valide pas la lecture.
- Recharger la fiche de la nouvelle facture après chaque passage. Relever **Dernière synchronisation** à l’heure de Paris, le même identifiant distant, le dernier événement et l’historique. Le deuxième passage peut réussir avec zéro nouvel événement. Vérifier que l’historique reste sans doublons et conserver les deux bilans avec les heures de Paris et les horodatages UTC du registre. Pour contrôler les nº 84 et 85, comparer les données de suivi locales avant et après sans action de synchronisation.
- Après le second passage, désactiver la tâche avec `Disable-ScheduledTask -TaskName $taskName` et vérifier qu’aucune instance n’est encore en cours. Fermer d’abord `SUPERPDP_SANDBOX_OUTGOING_STATUS_AUTO_SYNC_ENABLED`, retirer le paramètre d’ID et remettre l’option pilote à sa valeur initiale. Restaurer ensuite les valeurs initiales des options temporaires de lecture, de préparation, d’émission et d’OAuth, puis redémarrer le serveur sandbox pour recharger le profil.
- Après conservation des deux bilans, supprimer uniquement la tâche pilote avec `Unregister-ScheduledTask -TaskName $taskName -Confirm`. Conserver la nouvelle facture et ses preuves, le CII, le dépôt, les événements, le curseur et l’état de suivi pour la traçabilité. Les tables migrées restent en place. La désactivation ne requiert aucune écriture sur les factures nº 84 et 85.
