# Module Brevo : fournisseur Symfony Mailer optionnel

## Architecture validée (17/11/2026)

Ce module reprend le périmètre de `xcore-legacy-module-brevo` sans recopier son client HTTP. XCore gérait lui-même les appels `POST https://api.brevo.com/v3/smtp/email`, les destinataires, HTML/texte et les pièces jointes. Symfony 8.1 fournit désormais le bridge officiel `symfony/brevo-mailer`, qui prend en charge ces opérations ; Brevo n'a pas vocation à en dupliquer l'implémentation.

`BrevoBundle` déclare trois services distincts :
- `BrevoTransportProvider`, tag `symsvel.mails.transport_provider`, ajoute **brevo** aux transports nommés proposés par Mails ;
- `BrevoSettingDefinitionProvider`, tag `symsvel.settings.definition_provider`, fournit `api_key` dans le namespace propriétaire `brevo`, donc `brevo.api_key`, secret, privé, non bloquant à l'installation ;
- `BrevoSettingsTransportFactory`, tag natif `mailer.transport_factory`, reconnaît exclusivement `symsvel-brevo://default`, fabrique un `DeferredBrevoTransport` **sans consulter la clé**. C'est seulement lors de `send()` que ce transport lit `brevo.api_key` via `SettingManager`, construit le DSN `brevo+api://KEY@default` et délègue au `BrevoTransportFactory` natif.

Le bundle ajoute `framework.mailer.transports.brevo = symsvel-brevo://default` dans `prependExtension`, uniquement lorsqu'il est installé. Cette configuration doit être vérifiée par un crash-test Symfony du Back réellement assemblé ; la recette Flex n'ajoute aucun endpoint ni route. Aucune valeur sensible n'est stockée dans le code, `module.json` ou la recette.

## Configuration et responsabilité

Les clés de Settings sont :
- `brevo.api_key` : identifiant de l'API Brevo v3, fourni et géré dans le BO Settings, chiffré au repos par Settings ;
- `mails.transport` : choix `brevo` parmi les providers Mails, toujours facultatif au Setup ;
- `mails.sender_email` et `mails.sender_name` : expéditeur commun géré par Mails. Contrairement à XCore, Brevo ne déclare pas d'expéditeur concurrent et n'ajoute aucun fallback.

Lorsqu'un mail transactionnel est envoyé par `ConfiguredMailSender`, Mails fixe `X-Transport: brevo` et Symfony Mailer choisit le transport nommé. La route Messenger `SendEmailMessage: sync` du Back fait tenter l'envoi dans la requête, conformément à la décision prise le 17/11/2026 ; Brevo n'ajoute ni job Doctrine, ni queue, ni runner. La sélection de Mailpit doit continuer à fonctionner sans clé Brevo : le provider reste optionnel et n'effectue aucun appel réseau au démarrage. L'absence de clé alors que Brevo est choisi déclenche une exception explicite, sans révéler la clé.

Symfony Brevo Mailer gère nativement MIME, pièces jointes, destinataires, transport HTTPS et erreurs d'API ; aucune fonction transactionnelle App/Auth/BO ne réside dans ce module. La clé est relue pour **chaque envoi Brevo**. Même lorsqu'un conteneur Symfony initialise tous les transports nommés, une clé absente n'empêche donc ni Mailpit ni SMTP de fonctionner. Le test `BrevoSettingsTransportFactoryTest` vérifie que la création du transport est possible sans clé et que seule la tentative d'envoi Brevo échoue. Les workers durables devront être testés séparément si utilisés à l'avenir.

## Installation et compatibilité

Le package Composer est `symsvel-framework/module-brevo`, module `Brevo` de schéma 1, dépendant de `mails` et `settings`. Les dépendances ciblent désormais Mails et Settings `^1.0.2` ; l'ancien squelette `SymsvelModuleBrevo` ne doit pas être publié tel quel. Une recette Flex propre déclare `SymSvel\Module\Brevo\BrevoBundle` sans route inutile. La publication effective sur le dépôt central de recettes et le registry privé doit être vérifiée avant tout `symsvel require` sur CT ; aucune modification de `main` n'est effectuée dans cette passe.

## Validation et tests

`BrevoBundleTest` vérifie l'enregistrement des services tagués, la qualification du secret Settings et la présence de l'option Brevo dans le catalogue Mails sans sondage réseau. `BrevoSettingsTransportFactoryTest` utilise SQLite en mémoire et le vrai `SettingManager` pour vérifier le chiffrement, puis un `MockHttpClient` pour tester le bridge et son payload HTTP sans contacter Brevo ; l'absence de clé et les DSN incorrects sont également testés. CI PHP 8.4 via runners GitHub-hosted. Restent obligatoires : CI verte, compilation réelle du conteneur Symfony/recette, synchronisation Settings, test de sélection et envoi avec clé réelle ou simulateur contrôlé, puis crash-tests utilisateur.

Aucune migration Doctrine, modification de Core ou de Back, nouveau paramètre de production obligatoire, ni effet de bord d'installation d'un serveur local n'est ajouté.

## Préparation d'une release stable 1.0.0 (17/11/2026)

Au 17/11/2026, l'implémentation Brevo sur `dev` exigeait `dev-dev` pour Mails et Settings. Cette contrainte historique est remplacée par les contraintes stables ci-dessous. Les seules releases stables Mails/Settings alors disponibles (`0.1.0`) sont des squelettes initiaux : elles ne fournissent pas `MailTransportProviderInterface`, `SettingManager` ou `SettingDefinitionProviderInterface`. La chaîne de dépendances stable est plus large : Mails requiert Settings `dev-dev`, et Settings requiert ACLs `dev-dev` sur leurs branches actuelles. Une publication installable nécessite donc d'assainir aussi les versions stables de ces dépendances, sans substituer des squelettes anciens. **Ne pas simplement remplacer les contraintes `dev-dev` par `^0.1`** : cela créerait un package installable par Composer mais non exécutable.

Plan de publication : finaliser et valider les releases stables de Mails et Settings avec ces contrats, mettre à jour les contraintes Composer de Brevo et leurs tests, vérifier la compilation d'un vrai Back, la recette Flex `module-brevo`, l'envoi vers Mailpit sans clé Brevo, puis un envoi réel Brevo avec clé API en CT local. Après validation utilisateur des CT, merger la PR Brevo et publier un nouveau tag `1.0.0` (sans modifier le tag historique `0.1.0` mal nommé). Déployer Satis, vérifier l'absence de l'ancien nom et la résolution installable `symsvel-framework/module-brevo:1.0.0`.

Sur un projet de canal `dev`, utiliser `symsvel require symsvel-framework/module-brevo` **sans option `--dev`** : la CLI reprend la provenance `dev` déjà enregistrée lors de `create-project` et le Tooling configure le dépôt VCS correspondant. Ce chemin permet de commencer les CT avant la publication stable.

## Préparation finale (29/11/2026)

CT d'installation dev et d'envoi réel Brevo confirmé par le mainteneur. Les tags Mails v1.0.2 et Settings v1.0.2 exposent les interfaces requises ; ACLs v1.0.1 est disponible pour les tests. Composer cible respectivement ^1.0.2, ^1.0.2 et ^1.0.1, avec alias dev-dev 1.0.x-dev pour Brevo. La recette Flex 1.0 est présente dans le registre source central. La branche par défaut dev résout le nom Composer correct ; conserver le tag historique sans le modifier. Après CI verte et validation du retour Mailpit et de la désinstallation, fusionner la PR #1, publier v1.0.0 et vérifier le catalogue stable déployé. Ne pas retirer la blacklist de l'ancien nom : elle empêche précisément la distribution du squelette historique. Aucun changement du transport ni de la configuration.


## Brevo individuel / Individual Brevo (dev)

FR : le service BrevoIndividualTransportProvider implémente le contrat complémentaire AppIndividualTransportProviderInterface et le tag symsvel.mails.individual_transport_provider lorsque ce contrat existe. Les anciennes versions de Mails restent compatibles avec le transport nommé global ; aucun chargement de l'adaptateur individuel sans interface. La clé personnelle est stockée et chiffrée par Mails, jamais lue dans Settings. Aucun nouvel endpoint, table ou migration Brevo. Les champs et libellés sont traduits par le domaine Symfony mails (FR/EN, fallback EN). L'adaptateur délègue au bridge Symfony officiel, avec endpoint fixe HTTPS, client dédié non instrumenté, redirections désactivées, vérification TLS, timeout 8 s et durée HTTP 15 s. Aucun secret ou diagnostic distant dans les exceptions renvoyées. La validation locale ne prouve pas l'authenticité de la clé ; seul le test explicite qualifie l'envoi. Le fournisseur doit également autoriser l'adresse expéditrice. Les tests MockHttpClient contrôlent les clés A/B/A, le destinataire, le payload, les traductions et les erreurs masquées. La CI teste la compatibilité stable et Mails dev intégré dans une résolution Composer isolée, sans modifier les manifestes publiés. Les références temporaires aux candidats sont retirées après le merge coordonné du 05/12/2026 ; les contraintes de release seront qualifiées avant publication. Envoi réel et CT local restent obligatoires.

EN: BrevoIndividualTransportProvider implements the complementary AppIndividualTransportProviderInterface and symsvel.mails.individual_transport_provider tag when that contract exists. Older Mails versions keep the global named transport; the individual adapter is not loaded without the interface. Mails owns encrypted personal keys; Settings is never consulted for these sends. No additional Brevo endpoint, table or migration. Field and provider labels use the native Symfony mails domain (FR/EN, EN fallback). The adapter delegates to the official Symfony bridge, using a fixed HTTPS endpoint, a dedicated uninstrumented client, disabled redirects, TLS verification, an 8-second timeout and 15-second HTTP duration. Returned exceptions omit secrets and remote diagnostics. Local validation does not establish key validity; explicit delivery testing qualifies it. The provider must also authorize the sender address. MockHttpClient tests cover A/B/A keys, recipient, payload, translations and masked failures. CI tests stable compatibility and integrated Mails dev through isolated Composer resolution, without changing published manifests. Temporary candidate references are removed after the coordinated merge on 2026-12-05; release constraints will be qualified before publication. Actual delivery and local CT remain mandatory.


## Découverte CLI / CLI discovery

FR : les métadonnées publiques `extra.symsvel-module.catalogue` du package Composer déclarent le nom et la description FR/EN ainsi que les composants requis (`requiresAny`: []). Satis les publie sur le canal correspondant ; la CLI peut alors proposer ce module facultatif pendant create-project. Aucun changement de dépendances, de configuration ni d'activation métier. La disponibilité dépend de la version effectivement indexée.

EN: public Composer metadata `extra.symsvel-module.catalogue` declares the EN/FR name and description and required components (`requiresAny`: []). Satis publishes it on the corresponding channel so the CLI can offer this optional module during create-project. No dependency, configuration or feature activation changes. Availability depends on the version actually indexed.
