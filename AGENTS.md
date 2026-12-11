# AGENTS.md

Documentation de contexte pour Codex et les contributeurs du projet Drupal
E-merging Digital. Elle doit rester courte, pratique et alignee avec le code.

## 1. Stack technique

- Drupal 11, base `drupal/recommended-project`.
- PHP DDEV : 8.4. Plateforme Composer : 8.3 dans `composer.json`.
- MariaDB 11.8 via DDEV.
- Docroot : `web/`.
- Theme custom : `web/themes/custom/emerging_digital`.
- Modules custom principaux : `emerging_digital_content`,
  `agency_project_tests`, `agency_ai_translation`.

## 2. Architecture projet

- Code custom uniquement dans `web/modules/custom`, `web/themes/custom` et
  `web/profiles/custom`.
- Configuration Drupal versionnee dans `config/sync`.
- Catalogue Content Sync dans
  `web/modules/custom/emerging_digital_content/content_sync`.
- Documentation projet dans `docs/`.
- Scripts d'exploitation dans `scripts/`.

## 2.0 Doctrine USE EXISTING FIRST

- Lire **obligatoirement** `docs/decisions/ADR-003-use-existing-first.md` avant
  toute nouvelle capacite custom substantielle, nouvelle abstraction, nouveau
  moteur, nouvel orchestrateur ou nouveau mecanisme d'exploitation.
- Invariant : **USE EXISTING FIRST**. Avant de concevoir du custom Agency,
  evaluer dans cet ordre :
  1. Drupal Core ;
  2. Drush et les APIs Drupal officielles ;
  3. DDEV et ses primitives officielles lorsque le besoin concerne les
     environnements locaux/developpement ;
  4. les modules contrib stables, maintenus et couverts par la Drupal Security
     Team lorsque pertinent ;
  5. les outils systeme standards deja adaptes au probleme (Git, Composer,
     MariaDB, rsync/SSH, systemd, etc.) ;
  6. les primitives Agency deja presentes ;
  7. seulement ensuite `EXTEND EXISTING`, puis `BUILD IN AGENCY` si un gap reel
     reste demontre.
- `USE DRUPAL` signifie **core + contrib + APIs/Drush adaptes au besoin**. Une
  absence de familiarite avec un outil existant ou l'absence de recherche n'est
  jamais un gap Drupal.
- `USE EXISTING FIRST` ne signifie pas ajouter une dependance a chaque besoin :
  une primitive systeme simple et eprouvee peut etre preferable a un module
  contrib supplementaire.
- Avant d'admettre une nouvelle dependance substantielle, appliquer le gate
  `DEPENDENCY_ADMISSION` defini dans
  `docs/decisions/ADR-003-use-existing-first.md`.
- Toute issue/PR introduisant une surface custom substantielle doit rendre
  explicite son `EXISTING_CAPABILITY_AUDIT` : Drupal core, Drush/API, DDEV,
  contrib stable/security-covered, outils systeme et primitives Agency deja
  presentes ; puis conclure `USE EXISTING`, `EXTEND EXISTING` ou `BUILD CUSTOM`.
- `BUILD CUSTOM` exige un `CUSTOM_GAP` precis, documente et demontre. Une
  preference personnelle, une implementation custom deja commencee ou un CI
  vert ne constituent pas un `CUSTOM_GAP`.
- Invariant de revue : **CI GREEN != ARCHITECTURE APPROVED**.
- Invariant de cout irrecuperable : **CUSTOM ALREADY WRITTEN != MUST KEEP**.
  Supprimer ou simplifier du code non merge lorsque l'existant couvre mieux le
  besoin.
- Budget de simplicite : une nouvelle couche n'est admissible que si elle
  apporte une garantie/capacite necessaire non couverte par l'existant et si son
  benefice justifie sa complexite operationnelle durable.
- Preferer configuration a framework, composition a reimplementation,
  delegation a duplication, API Drupal a SQL custom, Drush/DDEV a orchestrateur
  maison, et un fail-closed simple a une recovery sophistiquee inutile.
- Un downtime PREPROD borne est acceptable lorsque le besoin metier le permet et
  qu'il supprime une complexite transactionnelle disproportionnee sans reduire
  privacy, backup, rollback ou isolation.
- Pour le page building et l'IA de composition, evaluer et utiliser en priorite
  Drupal Canvas, Drupal AI, Canvas AI, AI Agents et les autres primitives
  upstream adaptees avant toute orchestration ou moteur Agency concurrent.
- Cette doctrine s'applique a **tous** les domaines du projet : contenu,
  deploiement, PREPROD/PROD, donnees, DDEV, IA, frontend et exploitation.

### Règle propriétaire : Drupal natif, sans sur-ingénierie

- Pour toute capacité standard de Drupal, notamment **l'ajout d'une langue**,
  utiliser **d'abord et par défaut les interfaces d'administration Drupal**
  et les modules natifs existants (Language, Locale, Content Translation,
  Configuration Translation, menus et alias). C'est le chemin d'exécution normal,
  pas une étape d'audit avant de développer du code.
- **Ne pas ajouter** de middleware, hook, contrôleur, route, script, service,
  orchestrateur, test, contrôle ou procédure spécifique pour reproduire une
  fonctionnalité que Drupal fournit déjà. Aucun développement ou contrôle
  supplémentaire « par précaution » sans demande **explicite du propriétaire**,
  et sans lacune précise démontrée dans l'existant.
- Lorsqu'une surcouche personnalisée fait obstacle à Drupal, la **simplifier ou
  la retirer** plutôt que d'en ajouter une seconde. Corriger d'abord le défaut
  réel, dans le plus petit périmètre, sans élargir le chantier.
- Cette règle ne supprime ni les permissions Drupal, ni les protections de
  publication des brouillons, ni les CI, HOLD ou approbations réellement
  obligatoires. Aucune exception implicite à la sécurité.

## 2.0.1 Doctrine DOD-first / Minimum Necessary / Delivery First

Cette doctrine s'applique a **chaque unite de travail Agency et a chaque domaine
projet**, sans exception de produit, contenu, frontend, Drupal, IA,
PREPROD/PROD, CI, tests, securite, operations, maintenance, recherche ou
gouvernance.

```text
VALUE_FIRST = REQUIRED
DELIVERY_FIRST = REQUIRED
DOD_FIRST = REQUIRED
MINIMUM_NECESSARY = REQUIRED
USE_EXISTING_FIRST = REQUIRED
DEV_AUTONOMY = REQUIRED_WITHIN_AUTHORIZED_SCOPE
CONTINUE_UNTIL_DOD = REQUIRED
NO_GATE_INFLATION = REQUIRED
NO_TEST_INFLATION = REQUIRED
NO_PROOF_FOR_PROOF_SAKE = REQUIRED
NO_CORRECTION_LOOP = REQUIRED
NO_PREEMPTIVE_HARDENING = REQUIRED
NO_INFRASTRUCTURE_SIDE_QUEST = REQUIRED
WHEN_DOD_IS_PROVEN = STOP
```

### Livraison Agency solo — maintenance Drupal (#1440)

- Revue technique indépendante du Delivery par PROJECT LEAD au HEAD exact,
  sous forme de revue GitHub COMMENT (REVIEW_PASS/REVIEW_FAIL). Ne pas demander
  de second reviewer humain ni tenter d'approuver sa propre PR. Respecter toute
  protection native réellement obligatoire, les CI et le scan de secrets.
- Après READY/SQUASH autorisés et CI main/scan PASS, sélectionner un unique
  candidat immuable et réutiliser le pipeline PREPROD existant. Aucun diagnostic
  SSH opérateur systématique ni nouvel exercice de restauration par mise à jour.
- En reprise après échec post-switch, le worker PREPROD vérifie le verrou,
  l'identité des releases et du point de retour arrière local, ainsi que
  l'intégrité gzip du dump antérieur exact et du dump frais avant mutation.
  Un dump gzip valide n'est pas une restauration testée. Ambiguïté ou échec =
  arrêt avant activation; aucune restauration automatique. Les HOLD et le GO
  humain exact PROD restent inchangés. Voir `docs/operations/preproduction.md`.

### Priorite au resultat fonctionnel

Avant toute action supplementaire, demander :

> Est-ce necessaire pour atteindre ou prouver la Definition of Done de l'unite
> de travail actuelle ?

- Si **oui**, faire uniquement le minimum necessaire.
- Si **non**, ne pas l'ajouter a l'unite de travail courante.
- Privilegier les resultats fonctionnels effectivement utilisables plutot que
  la production de rapports, de preuves administratives, de tickets ou de
  decisions intermediaires.
- Regrouper les operations admissibles dans une mission complete jusqu'au DOD.
- Un defaut materiel hors scope est signale au Project Lead plutot qu'absorbe
  silencieusement ; il releve d'un scope separe si necessaire.
- Ajouter des tests uniquement lorsque cela est necessaire pour prouver un
  comportement modifie ou un gate deja applicable.
- Ajouter un nouveau gate uniquement si un risque materiel non couvert est
  demontre.

### Autonomie des operations DEV

- Les operations ordinaires de creation, modification, traduction et integration
  de contenus Drupal en DEV constituent des travaux normaux de developpement.
- Privilegier Drupal Core, les Entity API, Drush, DDEV et les outils existants
  dans le perimetre autorise.
- Reutiliser les identites techniques legitimement autorisees, les permissions
  natives Drupal, les composants existants et les mecanismes de configuration
  propres a DEV.
- Les permissions necessaires aux operations editoriales DEV peuvent etre
  administrees par le titulaire habilite, selon le principe du moindre privilege
  et sans propagation implicite vers PREPROD ou PROD.
- Ne pas imposer de validation humaine intermediaire pour chaque operation
  deja autorisee.
- Pour les travaux DEV ordinaires deja autorises, appliquer le parcours direct
  du runbook commun Infrastructure : aucun transfert entre agents, rapport
  intermediaire ou nouvel accord facultatif par commande.
- Privilegier les integrations automatisees, reproductibles et verifiables
  plutot que les manipulations manuelles repetitives susceptibles d'introduire
  des erreurs.
- Ne pas solliciter le proprietaire pour une operation qu'un outil existant
  et autorise peut effectuer.
- Conserver les revues, validations, permissions et preconditions obligatoires.

### Resolution proportionnee des blocages

- Appliquer la classification existante des echecs dans `AGENTS.md`
  Infrastructure (Failure classification and external security reviews).
- Distinguer une indisponibilite technique, une erreur applicative, une
  permission manquante, une restriction organisationnelle et un refus effectif
  de securite de la plateforme.
- Une indisponibilite technique ou une erreur applicative ne constitue pas,
  a elle seule, un refus de securite de la plateforme.
- Pour un incident technique ordinaire, rechercher et appliquer directement
  la correction minimale dans le perimetre autorise.
- Pour une permission applicative manquante, identifier le besoin exact et
  privilegier l'administration native par une autorite habilitee.
- Ne pas transformer un incident ponctuel en interdiction generale ou
  permanente portant sur des operations independantes et autorisees.
- Ne pas inventer d'obligation de certification, de consultation externe,
  d'admission supplementaire ou de validation humaine sans fondement dans
  les regles effectivement applicables.
- Un refus effectif de securite reste opposable a l'operation refusee et
  ses equivalents. Ne pas contourner les controles d'acces ni modifier
  une identite, un canal ou des permissions dans ce but.
- R14 conserve sa portee exacte et ne constitue pas une interdiction generale
  des operations editoriales DEV independantes et legitimement autorisees.
- Les HOLD et CONTROLLED_STOP restent applicables dans leur perimetre reel.
  Une reprise exige la resolution effective de leur cause et les autorisations
  necessaires, sans repetition des validations deja acquises.
- Lorsqu'un blocage concerne une operation particuliere, poursuivre les autres
  operations independantes et autorisees qui contribuent utilement au DOD.
- Ne solliciter le proprietaire que lorsqu'une decision, une permission ou
  une intervention humaine est reellement indispensable.

### Finalisation et simplicite

- Ne pas durcir preventivement, accumuler des preuves pour elles-memes ni lancer
  une side quest d'infrastructure simplement parce qu'une amelioration est
  possible.
- Ne pas creer de nouveau module, service, script, workflow, abstraction ou
  procedure lorsque les mecanismes existants couvrent le besoin.
- Ne pas multiplier les tickets, PR documentaires, rapports et cycles de
  coordination sans valeur fonctionnelle demontree.
- Reutiliser les preuves et validations toujours applicables.
- Une fois le defaut prouve corrige, ne pas relancer une boucle de correction si
  le DOD est atteint.
- Retirer les diagnostics temporaires lorsqu'ils ne sont plus necessaires.
- Les environnements PREPROD et PROD conservent leurs protections, autorisations
  et validations obligatoires propres.
- Une fois le DOD prouve, **STOP** et retourner au Project Lead avec un resultat
  concis, fonctionnel et verifiable.

```text
AUTHORIZED_WORK_AND_DOD_NOT_REACHED = CONTINUE
ORDINARY_TECHNICAL_FAILURE = DIAGNOSE_AND_FIX_WITHIN_SCOPE
EXISTING_VALID_EVIDENCE = REUSE
UNRELATED_AUTHORIZED_WORK = CONTINUE
MANDATORY_ACCESS_CONTROL_OR_SECURITY_DENIAL = RESPECT
CI_GREEN_AND_DOD_PROVEN = STOP
CI_RED = ISOLATE_AND_FIX_ONLY_FIRST_MATERIAL_DOD_BLOCKER
POSSIBLE_IMPROVEMENT_NOT_REQUIRED_BY_DOD = OUT_OF_SCOPE
```


## 2.0.2 Doctrine Clarify Before Specify

Cette doctrine s'applique avant de transformer une intention utilisateur en
specification, tickets ou implementation lorsque le besoin comporte une
ambiguite materielle. Lire `docs/project-lead-clarification.md` pour le
contrat detaille.

```text
CLARIFY_BEFORE_SPECIFY = REQUIRED_WHEN_MATERIAL_AMBIGUITY_EXISTS
CLARIFICATION_PROPORTIONAL = REQUIRED
L0 = DIRECT_EXECUTION
L1 = TARGETED_CLARIFICATION
L2 = STRUCTURED_CLARIFICATION
WHAT_WHY_BEFORE_HOW = REQUIRED
STOP_CLARIFYING_WHEN_DECISIONS_ARE_SUFFICIENT = REQUIRED
DELIVERY_ESCALATES_STRUCTURAL_AMBIGUITY = REQUIRED
```

- Le Project Lead classe les nouveaux besoins substantiels en L0, L1 ou L2
  avant de figer une solution.
- **L0** : demande evidente, criteres de reussite explicites, faible ambiguite.
  Pas de grilling ni de spec lourde.
- **L1** : quelques decisions manquent. Poser seulement les questions qui
  peuvent changer la solution, puis avancer.
- **L2** : plusieurs decisions produit, UX, architecture, integration ou dette
  durable sont encore ouvertes. Clarifier progressivement avant la spec.
- Distinguer explicitement **faits**, **hypotheses** et **decisions** lorsque
  cela change le cadrage.
- Faire une recherche ou une exploration type `wayfinder` uniquement lorsqu'un
  fait externe ou plusieurs voies plausibles doivent etre evalues avant de
  decider.
- La sortie de clarification decrit d'abord le probleme, l'utilisateur, le
  resultat attendu, les comportements, decisions, contraintes, cas limites
  significatifs, criteres de reussite et hors-perimetre. Ne pas figer classes,
  services, plugins ou structures de code par defaut.
- Une specification n'est produite qu'apres stabilisation suffisante des
  decisions structurantes. Les tickets decoulent de la spec ; ils ne doivent
  pas inventer de nouvelles decisions produit.
- Si Delivery decouvre une ambiguite structurante, elle retourne au Project Lead
  au lieu de choisir silencieusement.
- Arreter la clarification des que suffisamment de decisions sont prises. Une
  question supplementaire possible n'est pas une raison suffisante pour la
  poser.
- Conserver les decisions durables dans les mecanismes existants : issue,
  commentaire durable, documentation projet ou ADR uniquement lorsqu'une vraie
  decision architecturale le justifie.
- Cette doctrine complete `DOD_FIRST` et `USE_EXISTING_FIRST` : elle doit
  reduire les corrections tardives, pas ajouter du processus aux taches simples.

## 2.0.3 Drupal ecosystem search / contrib candidate

Cette doctrine s'applique aux capacites Drupal custom substantielles et complete
`USE EXISTING FIRST`. Lire `docs/drupalorg-contribution-workflow.md` avant
toute preparation de contribution publique.

```text
DRUPAL_ECOSYSTEM_SEARCH = REQUIRED_WHEN_MATERIALLY_RELEVANT
CUSTOM_IMPLEMENTATION != CONTRIB_CANDIDATE_BY_DEFAULT
CONTRIB_CANDIDATE = YES | NO | UNCERTAIN
NO_BLIND_PUBLISHING = REQUIRED
NO_AUTONOMOUS_DRUPALORG_MUTATION = REQUIRED
HUMAN_ACCOUNTABILITY = REQUIRED
```

- Avant de construire une capacite raisonnablement susceptible d'exister deja,
  rechercher proportionnellement Drupal core, contrib, issues/MR et documentation
  pertinents. Une correction locale triviale n'exige pas une recherche lourde.
- Si une capacite custom parait reutilisable au-dela d'Agency, produire une
  evaluation factuelle avant de conclure qu'elle devrait devenir contrib.
- Une contribution potentielle doit distinguer : `KEEP_CUSTOM`,
  `EXISTING_CONTRIB`, `CORE` ou `NEW_PROJECT`.
- L'analyse tient compte au minimum de la generalite, du couplage client, de
  l'existant Drupal, de la generalisation API/config/entity, de la securite,
  privacy/IP, maintenance, valeur communaute, testabilite et cout de qualite.
- La lecture/recherche Drupal.org peut etre automatisee. La creation d'issue,
  commentaire, issue fork, push public, merge request, release ou autre mutation
  Drupal.org exige une autorite humaine/Project Lead explicite.
- Les contributions assistees par IA doivent respecter la politique Drupal.org
  courante : l'humain comprend, relit, teste, corrige, collabore avec les
  maintainers et declare l'usage significatif d'IA lorsqu'il soumet.
- Preferer `drupalorg-cli` et ses instructions/skills dynamiques lorsqu'ils
  couvrent le besoin. Ne pas vendoriser des copies de skills qui risquent de
  diverger ; revalider la release et la politique upstream avant une mutation.
- Ne pas creer d'orchestrateur Drupal.org, base de contributions, UI ou couche
  MCP Agency tant qu'un gap reel n'est pas demontre.

## 2.0.4 Publication editoriale : validation humaine et revue proportionnee

Cette doctrine s'applique aux publications editoriales, marketing et commerciales
destinees au public. Elle distingue un nouveau candidat editorial d'une
traduction ou revision deja presente dans Drupal PROD.

```text
HUMAN_APPROVAL_REQUIRED_BEFORE_PROD = REQUIRED
AGENT_CANNOT_SELF_APPROVE_PUBLICATION = REQUIRED
EXACT_CANDIDATE_IDENTITY_AND_PROVENANCE = REQUIRED
REPEAT_PREPROD_VISUAL_REVIEW_FOR_EXISTING_CONTENT = NOT_SYSTEMATIC
```

- **Nouveau contenu editorial** : le circuit dedie de creation d'Article
  reste regi par `docs/operations/editorial-candidate.md` et
  `docs/operations/governed-editorial-publication.md`. Sa materialisation
  PREPROD, son rendu, l'approbation humaine exacte et ses verrous techniques
  restent obligatoires tant que cette route n'est pas modifiee par une
  autorite distincte.
- **Contenu ou traduction deja existant dans Drupal PROD** : lorsque le
  proprietaire a deja accepte le contenu et qu'aucun changement de conception
  visuelle n'est demande, ne pas imposer une nouvelle synchronisation,
  materialisation ou revue PREPROD uniquement pour repeter une validation.
  L'identite exacte du candidat, les contenus/langues et l'absence de derive
  doivent etre verifies avec les mecanismes deja disponibles.
- **Parite des langues et controles transversaux** : la publication d'une
  traduction deja presente et approuvee dans Drupal PROD ne doit pas declencher
  a elle seule un nouvel audit juridique, RGPD, cookies ou conservation qui
  n'a pas ete demande pour les versions deja publiques du meme contenu. Une
  issue transversale preexistante et differee par le proprietaire se traite
  dans son propre perimetre ; son existence ou son etat OPEN ne cree pas
  automatiquement un HOLD additionnel propre a la nouvelle langue. Ne pas
  requalifier un controle reporte en precondition sous une autre etiquette.
  Cette regle ne certifie pas l'exactitude d'une declaration, ne leve aucun
  HOLD explicitement applicable et ne remplace pas les protections de
  confidentialite, securite, sauvegarde, rollback ou approbation humaine.
- Une publication PROD necessite toujours un **GO humain direct, explicite,
  non edite et lie au candidat exact** (revision/identite immuable et hash
  lorsqu'il existe), avec provenance verifiable. Un commentaire de bot,
  GitHub App ou agent, ou une approbation generale non liee au candidat,
  ne constitue pas ce GO.
- CI verte, fusion, dry-run, statut `READY_FOR_PROD`, revue technique,
  decision Project Lead ou approbation d'un autre candidat ne constituent
  jamais une autorisation de publication. Le Project Lead ne peut pas
  s'auto-attribuer l'approbation humaine.
- **Perimetre des suivis transversaux** : les tickets #1557 (conservation)
  et #1583 (cookies) restent autonomes pour FR/EN/NL. Leur seule existence
  ou leur ancien classement comme HOLD de revue DEV ne doit pas conditionner
  une publication editoriale ordinaire deja acceptee, sans changement du
  traitement des donnees ni nouvelle affirmation de conformite. Un HOLD
  explicite de confidentialite ou de securite reellement applicable a
  l'operation reste contraignant : on ne le marque jamais PASS par report
  administratif.
- **Refus d'acces authentifie agent** : l'interdiction liee au refus R14
  concerne strictement l'operation authentifiee refusee et ses equivalences.
  Elle ne doit ni devenir une demande de nouveau test authentifie ni bloquer
  par son seul historique une publication par le circuit existant, avec GO
  humain exact et sans refaire l'operation refusee. Aucun changement
  d'identite, de canal ou de droits ne peut contourner le refus.
- **Retour arriere Gandi proportionne avant publication editoriale** :
  pour une ecriture Drupal de contenu seulement, un snapshot manuel Gandi
  du volume PROD constitue le point de retour arriere de l'hebergeur
  lorsque l'operateur a verifie son identite, son etat utilisable, sa
  couverture des donnees persistantes concernees (base et fichiers) et
  la procedure de retour arriere. Ne pas imposer un nouvel exercice de
  restauration pour chaque publication si la capacite de restauration
  Agency est deja etablie par une preuve encore applicable (Infrastructure
  #6). Distinguer le snapshot de la sauvegarde independante testee :
  selon les invariants Infrastructure, une archive n'est certifiee valide
  qu'apres une restauration reussie ; une capture de listing Gandi n'est
  pas cette preuve. Reutiliser les sauvegardes deja prouvees et les dumps
  recents dont l'integrite est verifiee sans les assimiler entre eux.
  Si la couverture, la recuperation ou une garantie de sauvegarde
  obligatoire manque, CONTROLLED_STOP. Aucune variable ne remplace
  une verification reelle.
- **Maintenance corrective de paquets PHP / système déjà installés (règle permanente)** :
  quand le PLAN exact borne la modification à des versions corrigées dans une
  même branche compatible, sans ajout/suppression de paquets, migration de base,
  écriture de contenu ni mutation destructive, un **snapshot Gandi récent et
  vérifié du volume concerné** suffit comme point de retour arrière pour cette
  intervention. Avant APPLY, vérifier identité/date/état du snapshot, couverture
  des données persistantes nécessaires et procédure Gandi de retour arrière.
  **Ne pas exiger pour chaque correctif** de nouvelle archive chiffrée GPG,
  d'export hors serveur ou de nouveau test de restauration isolée. Conserver
  les sauvegardes existantes. Ce snapshot est un rollback de maintenance, **pas**
  une sauvegarde indépendante qualifiée comme restaurée. La récupération DR
  indépendante, les opérations destructives, les changements majeurs de base
  de données et les migrations conservent leurs exigences de reprise propres.
  Aucun changement implicite aux droits hôte/JIT, HOLD, PLAN de paquets exact,
  validation PHP-FPM/Drupal/HTTP après APPLY ou GO humain PROD distinct.
  La politique Infrastructure correspondante doit être publiée sur `main`
  avant toute opération bénéficiant de cette nouvelle règle.
- Avant une mutation PROD : verifier les protections de release pertinentes,
  les garanties de sauvegarde et de rollback proportionnees au type de mutation,
  les garanties de confidentialite, de securite et tous les HOLD applicables.
  Echec, derive ou HOLD actif = `CONTROLLED_STOP`, sans autre identite, chemin
  ou controle contourne.
- Cette simplification de doctrine **n'efface pas** les gardes deja presentes
  dans les workflows et scripts de publication. Leur adaptation eventuelle
  exige une autorite, une revue et une livraison distinctes de l'operation
  PROD qui en beneficiera ; aucune variable d'environnement ne remplace
  la verification d'une approbation reelle.
- Les nouvelles pages publiques commerciales, campagnes et pages marketing
  ou editoriales editor-owned sont FR+EN par defaut. Une publication FR-only
  exige une exception de langue humainement approuvee avant PROD.
- Les formulaires et nouveaux composants doivent rester coherents avec le
  design system approuve ; les obligations de langue et de securite des routes
  existantes sont conservees.

Les exigences specifiques a chaque circuit demeurent dans
`docs/operations/editorial-candidate.md` et
`docs/operations/governed-editorial-publication.md`.

## 2.1 Doctrine Drupal AI

- Pour toute tache touchant l'IA, la traduction IA ou une fonctionnalite IA du
  blog, lire **obligatoirement** `docs/drupal-ai-architecture.md` avant toute
  modification.
- Drupal AI est l'abstraction par defaut : ne pas ajouter d'appel direct a un
  provider/SDK IA sans exception explicitement decidee dans un ticket.
- L'IA assiste le workflow Drupal ; elle ne contourne pas permissions,
  traductions, revisions ou validation humaine et ne publie pas automatiquement
  par defaut.
- Aucun secret IA n'est versionne ; utiliser Drupal Key/configuration locale
  securisee.
- Preferer les composants Drupal AI stables aux implementations custom et ne pas
  introduire de branche `-dev`/experimentale sans ticket et preuve dedies.
- `agency_ai_translation` est une implementation legacy a converger avec Drupal
  AI/AI Translate seulement apres preuve de parite ; ne pas la supprimer ou
  l'etendre avec de nouveaux appels provider directs par habitude.

## 2.2 Capacites d'execution et d'inspection UI

- Lire **obligatoirement** `docs/operations/execution-capabilities.md` avant de
  conclure qu'un runner, DDEV, navigateur, Playwright, Playwright MCP, Chrome
  DevTools MCP ou une capacite d'inspection UI est indisponible.
- Agency dispose du runner auto-heberge dedie `agency-browser-runner-01` sur
  `preflight-runner-01`, compte `agency-runner`.
- Playwright Test, Chromium, Playwright MCP et Chrome DevTools MCP sont des
  capacites disponibles sur ce runner.
- Invariant : `operator-surface capability != project-executor capability`.
  L'absence d'un outil MCP directement visible dans un cockpit ChatGPT ne
  signifie pas que la capacite n'existe pas sur le runner.
- Les artifacts GitHub de Browser Validation (result JSON, evidence,
  screenshots, traces) peuvent etre recuperes et examines par un agent pour une
  revue visuelle reelle du rendu final.
- Avant `HUMAN_REQUIRED`, recharger le registre de capacites et verifier les
  routes machine gouvernees existantes.

## 2.3 Governed AI Experience / design system

- Avant toute decision concernant frontend, design system, Figma, SDC, Drupal
  Canvas, Drupal AI applique a l'interface, generation de composants ou
  generation/composition de pages, lire **obligatoirement** :
  `docs/decisions/ADR-001-governed-ai-experience.md`, `DESIGN.md` et
  `docs/governed-ai-experience.md`.
- `ADR-001` est **ACCEPTED** et autoritative tant qu'une ADR ulterieure ne la
  supersede pas explicitement.
- Invariant : **COMPOSE BEFORE CREATE**. Rechercher les primitives approuvees,
  composer avec elles et leurs variantes, puis ouvrir un gap de composant
  separe seulement si elles ne peuvent raisonnablement pas couvrir le besoin.
- Agency ne construit pas de moteur generique `prompt -> HTML/CSS/page
  arbitraire`. Pour toute nouvelle capacite, classifier d'abord `USE DRUPAL`,
  `EXTEND DRUPAL`, `BUILD IN AGENCY` ou `DEFER / EXPERIMENTAL`, avec preference
  `USE DRUPAL > EXTEND DRUPAL > BUILD IN AGENCY`.
- Le contexte de marque, tone of voice, audiences, terminologie et regles
  editoriales suit `docs/drupal-ai-context-architecture.md`; ne pas le recopier
  dans `DESIGN.md`.
- AI Playwright peut servir d'auto-inspection DEV-ONLY ; la Browser Validation
  Playwright de `docs/browser-validation.md` reste la preuve independante.

## 3. Workflow Git/branches

- 1 ticket GitHub = 1 branche Git = 1 Pull Request.
- Toujours partir de `main` a jour.
- Nommer la branche `feature/<slug-du-ticket>`.
- Ne jamais modifier directement `main`.
- La PR doit cibler `main` et referencer le ticket avec `Closes #X`.
- Aucun changement hors perimetre du ticket.

## 4. Governed Content / Content Sync

- Lire `docs/governed-content-trajectory.md` avant toute modification du
  catalogue Content Sync.
- La migration controlee des contenus ordinaires est **terminee depuis #441**.
  Le catalogue ne doit plus servir de precedent pour versionner du nouveau
  contenu marketing/editorial.
- Les sources machine autoritatives sont le catalogue
  `web/modules/custom/emerging_digital_content/content_sync/catalog.yml` et la
  policy `Drupal\emerging_digital_content\ContentSync\Policy\GovernedContentPolicy`.
  La documentation explique cet etat mais ne constitue pas une seconde liste
  d'admission.
- Le catalogue contient uniquement trois contenus explicitement Governed
  Content : `mentions-legales`, `politique-confidentialite`,
  `politique-cookies`.
- `GovernedContentPolicy::LEGACY_RELEASE_PENDING_IDS` est vide. Aucun contenu
  ordinaire ne doit etre ajoute ou readmis dans cette classe.
- Les 33 contenus ordinaires historiquement pilotes par Content Sync ont ete
  liberes et prouves : 3 cas clients du pilote #440, puis 30 contenus sous
  #441 (10 `ai_feature`, 14 `service` et 6 `page`). Ils sont editor-owned dans
  Drupal et ne doivent pas etre repris par Content Sync lors des deploiements.
- Les anciens payloads ordinaires RELEASED ne doivent pas etre recrees dans
  `content_sync/node/` par habitude. Toute nouvelle admission exige un ticket,
  une classe gouvernee justifiee, une identite stable, une procedure de
  review/promotion et un rollback explicite.
- Retirer de la gouvernance Git n'a jamais signifie supprimer ou depublier
  Drupal. Les preuves #440/#441 ont conserve node IDs, UUID, traductions,
  aliases et revisions pendant les releases et les rollbacks.
- Les commandes `emerging:content-sync:release` et `:readmit` restent des
  primitives de transition/rollback auditees ; elles ne definissent plus un
  backlog ordinaire a liberer.
- `GovernedContentCatalogPolicyTest`, la policy runtime et les tests de release
  protegent l'admission durable et empechent la readmission accidentelle des
  contenus ordinaires deja RELEASED.
- #442 fait converger la facade et la terminologie sans dupliquer le moteur.
  `emerging:governed-content` et `emerging:governed-content:validate` sont les
  noms operationnels a privilegier ; `emerging:content-sync` et
  `emerging:content-sync:validate` restent des noms de compatibilite.
- Valider avant toute application :
  `ddev drush emerging:governed-content:validate`.
- Toujours tester en lecture seule avant ecriture :
  `ddev drush emerging:governed-content --all --dry-run`.
- Application globale : `ddev drush emerging:governed-content --all`.
- Application ciblee :
  `ddev drush emerging:governed-content <content-id> --dry-run`, puis sans
  `--dry-run` lorsque le ticket l'autorise.
- La facade historique `emerging:content-sync*` doit rester fonctionnelle tant
  que #442 n'a pas defini et prouve une fenetre de deprecation/retrait.
- Le moteur Governed Content doit rester idempotent, lisible en dry-run et
  prudent en production.
- Ne pas recycler les `legacy_uuid`, mappings ou identifiants metier existants.
- Governed Content ne doit jamais contenir de secret, token, mot de passe, cle
  privee ou credential ; les references a Drupal Key restent des references.

## 5. Regles SEO

- Les landing pages services SEO utilisent le bundle `service`.
- `agence-drupal-belgique` est le blueprint editorial et technique des pages
  services.
- `field_short_description` alimente la meta description, Open Graph, Twitter
  Cards et Schema.org WebPage.
- `field_detailed_description` porte le contenu long structure : H2, listes,
  CTA et liens internes.
- Les aliases FR/EN doivent rester explicites, stables et declares dans Content
  Sync pour les contenus geres.
- Ne pas creer de nouveau content type pour une page service SEO sans ticket
  technique dedie.

## 6. Regles multilingues

- Le site est multilingue FR/EN/NL (français par défaut).
- Toute page geree par Content Sync doit declarer ses traductions FR et EN.
- Toute nouvelle page publique commerciale, landing de campagne ou page
  marketing/editoriale editor-owned doit etre FR+EN par defaut. Une publication
  FR-only exige une exception de langue explicitement approuvee par l'humain
  avant toute mutation PROD ; un agent ou le Project Lead ne peut pas l'inferer.
- Les aliases publics attendus sont prefixes par Drupal selon la langue
  (`/fr/...`, `/en/...`, `/nl/...`) mais les aliases declares restent neutres
  dans le catalogue (`/contact`, `/drupal-agency-belgium`, etc.).
- Ne jamais casser le language switcher, les hreflang ou les traductions de
  menus.
- Les textes SEO doivent etre differencies par langue, pas simplement dupliques.

## 6.1 Gouvernance de la langue de configuration

- Pour toute tache qui cree ou modifie de la configuration Drupal, une Recipe,
  une Config Action, une config entity Canvas ou une configuration materialisee
  par Drupal AI/agent, lire **obligatoirement**
  `docs/decisions/ADR-002-configuration-language-governance.md` et la policy
  courante `docs/configuration-language-policy.yml`.
- Invariant : la langue de configuration technique reste deterministe,
  reproductible et verifiable. Elle ne depend jamais accidentellement de la
  requete HTTP, de l'admin, de la langue d'interface, d'une Recipe ou d'un agent
  IA.
- L'intention historique de source/base du repository etait EN. Ce fait reste
  une preuve historique ; il ne definit plus la langue technique des futures
  ecritures.
- Les futures ecritures de configuration suivent la langue par defaut du site.
  Le site actuel est FR et le langcode technique resolu courant est donc `fr`.
- `drupal/config_language_lock` 1.0.x est **USE DRUPAL / ADOPTED** et actif avec
  `locked_langcode=fr` et `follow_site_default=true`.
- Un langcode technique FR ne determine pas a lui seul la langue semantique des
  valeurs traduisibles. Les semantiques effectives FR/EN doivent rester
  preservees.
- Ne jamais appliquer une normalisation large/manuelle de `config/sync`.
  Utiliser les mecanismes Drupal gouvernes et prouver le diff produit.
- Changer les reglages du lock ne reecrit pas automatiquement la configuration
  existante. Une sauvegarde/migration Drupal gouvernee est necessaire lorsqu'une
  normalisation de repository doit etre materialisee.
- Un futur changement de langue par defaut qui change le langcode technique
  resolu exige des preuves gouvernees et, si necessaire, une migration explicite
  du repository.
- #609 et #1314 restent des preuves historiques immuables. #1316 represente
  l'etat materialise courant de la policy.
- Une Recipe reste une transformation reproductible d'etat Drupal : verifier
  preconditions, configuration/Config Actions, langcodes/traductions,
  permissions, Canvas/SDC/AI impactes et etat final avant admission.
- `drupal/language_audit` reste au plus un outil DEV/investigation tant qu'il
  ne dispose pas d'une release stable supportee ; ne pas en faire une dependance
  production ni recreer son moteur sans gap demontre.
- Agency expose la policy et les snapshots/diffs ; Preflight reste un
  verificateur independant et Agency ne depend pas de son implementation
  interne.
- Lorsque Drupal core fournit une primitive suffisante, conserver la policy et
  les tests, prouver la non-regression puis retirer progressivement le workaround
  contrib devenu inutile.

## 7. Regles de maillage interne

- Les liens internes SEO doivent etre explicites dans les champs HTML quand ils
  portent une intention de navigation.
- Favoriser les liens vers `/services`, `/ia-drupal`, `/cas-clients`,
  `/contact` et les pages services pertinentes.
- Les pages services doivent contenir 2 a 4 liens internes utiles.
- Ne pas ajouter de liens artificiels ou redondants.
- Verifier les URL FR/EN apres Governed Content.

## 8. Promotions homepage/services

- Les cartes ajoutees aux grilles existantes passent par les `promotions`
  Content Sync.
- Les promotions enrichissent les paragraphes `services` de la homepage et/ou
  de la page Services sans ecraser les autres items.
- Ne pas modifier l'ordre ou le contenu des composants hors besoin du ticket.
- La homepage ne doit recevoir une promotion que si la priorite commerciale est
  explicite.

## 9. Menus

- Les menus sont hors perimetre de Content Sync.
- Ne pas creer, modifier, traduire, reordonner ou supprimer de liens de menus
  dans un ticket de contenu ou SEO, sauf demande explicite.
- Une commande `emerging:governed-content` doit laisser les entites
  `menu_link_content` intactes.

## 10. `system.site:page.front`

- Ne pas modifier `system.site:page.front` sans ticket explicite.
- La configuration actuelle pointe vers `/node/5` dans `config/sync`.
- La front publique est geree via le contenu `homepage` et ses aliases FR/EN.
- Toute correction de homepage doit preserver `<front>` et le smoke test.

## 11. Link Checker

- Module contrib : `drupal/linkchecker`.
- Rapport admin : `/admin/reports/linkchecker`.
- Configuration : `/admin/config/content/linkchecker`.
- Les champs HTML portant le maillage SEO sont analyses.
- Les champs `link` de paragraphes ne sont pas scannes pour eviter les faux
  positifs sur des URI internes neutres.
- Le Link Checker n'est pas bloquant pour le deploiement et n'est pas integre a
  GitHub Actions.

## 12. Commandes DDEV utiles

```bash
ddev start
ddev composer install
ddev drush cr
ddev drush updb -y
ddev drush cim -y
ddev drush cex -y
ddev drush status
ddev drush cron
```

## 13. Validations obligatoires

Executer avant de rendre un ticket :

```bash
git diff --check
ddev composer lint:phpcs
ddev composer lint:phpstan
ddev composer lint:drupal-check
```

## 14. Commandes de tests

```bash
ddev composer test:homepage-smoke
ddev composer test:contact
ddev composer test:project-functional
ddev composer test:ai-translation:stable
ddev composer ci
npm run browser:validate
```

Le CI doit inclure un smoke test Drupal `BrowserTestBase` minimal sur
`<front>` et echouer en cas d'erreur de rendu runtime.

Pour un changement frontend ou interactif, utiliser la Browser Validation
Playwright sur le runner Agency lorsque le ticket l'exige et examiner les
preuves visuelles publiees.

## 15. Bonnes pratiques Codex

- Lire le ticket, `AGENTS.md`, puis les fichiers touches avant modification.
- Lire `docs/decisions/ADR-003-use-existing-first.md` avant toute nouvelle
  abstraction/capacite custom substantielle et produire l'audit requis avant de
  conclure qu'un nouveau moteur Agency est necessaire.
- Lire `docs/operations/execution-capabilities.md` avant toute conclusion sur
  les capacites machine ou UI disponibles.
- Limiter les changements au perimetre exact du ticket.
- Preferer les patterns existants aux nouvelles abstractions.
- Ne jamais reformater ou refactoriser hors necessite.
- Pour les changements Governed Content, toujours lire la trajectoire, valider
  le catalogue et faire un dry-run avant toute ecriture.
- Pour les changements frontend, verifier le rendu public concerne.
- Mentionner clairement les validations lancees et leurs resultats.

## 16. Pieges connus

- DDEV utilise PHP 8.4 mais `composer.json` declare une plateforme PHP 8.3.
- L'absence d'un MCP dans la surface operateur courante n'implique pas son
  absence du runner Agency ; relire le registre de capacites.
- Les pages `service` ne portent pas directement les paragraphes
  `field_home_components`; les grilles sont enrichies via promotions.
- `node:page` a une meta description plus generique que `node:service`.
- Modifier les aliases peut casser le SEO, les hreflang et le Link Checker.
- Modifier les menus peut casser les traductions et le language switcher.
- `--prune=unpublish` est reserve aux cas maitrises ; ne jamais l'utiliser par
  habitude ni comme mecanisme de liberation d'un contenu ordinaire.

## 17. Interdictions importantes

- Ne pas modifier les menus.
- Ne pas modifier `system.site:page.front`.
- Ne pas modifier les workflows GitHub Actions sans ticket dedie.
- Ne pas modifier `scripts/deploy-production.sh`.
- Ne pas modifier les content types sans ticket dedie.
- Ne pas modifier les contenus YAML hors ticket de contenu explicite.
- Ne pas modifier les aliases hors ticket SEO/contenu explicite.
- Ne pas casser le moteur Governed Content ni la compatibilite Content Sync.
- Ne pas modifier la logique metier existante hors demande explicite.
- Ne jamais commiter de secret, token, cle ou fichier local sensible.
