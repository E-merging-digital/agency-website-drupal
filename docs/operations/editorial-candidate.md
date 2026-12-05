# Editorial Candidate V1 — Article FR/EN in PREPROD

Status: **SOURCE_IMPLEMENTED / SYNTHETIC PROOF PENDING / REAL PREPROD PROOF PENDING**
Owner: #959 under parent capability #872.
First real consumer after merge: #958.

## V2 — Trois langues par défaut pour les futurs Articles (#1540)

Après activation gouvernée, les **nouveaux** Articles (issue n° 1595 ou ultérieure)
doivent utiliser le même marqueur GitHub
`<!-- agency-editorial-payload:v1 -->`, mais un JSON fermé `schema_version: 2`
avec **trois blocs obligatoires** `fr`, `nl` et `en`. Chacun contient
`title`, `short_description` et `body_html`. Les autres clés, l'encodage
canonique/hachage et la provenance OWNER restent inchangés ; le V1 FR/EN reste
admis pour les candidats historiques, notamment #1594 (aucune migration implicite).

Un seul nœud Drupal est créé en PREPROD avec les trois Content Translations,
les alias Pathauto natifs et un WebP commun aux **trois ALT localisés**.
La lecture du média refuse une traduction NL manquante, divergente ou sans ALT.
Le GO propriétaire direct et non édité doit préciser l'URL NL réelle ainsi que
les URL FR/EN, et contenir `ALT_FR_NL_EN = APPROVED` pour un candidat V2.
Le validateur refuse toute URL NL ou ALT NL manquants : pas de promotion
FR/EN partielle pour un candidat V2.

**Important :** le présent contrat ne publie pas automatiquement l'ancien n°4
(#1594), les neuf traductions approuvées de #1417 ou l'article historique nid40
soumis à HOLD. Leurs identités et autorisations restent distinctes.

### Placement de l'image dans le récit (#1607)

Pour le seul pilote #1607, chaque corps FR/NL/EN doit contenir exactement
un titre H3 de transcription directement dans le corps, après l'introduction
et une légende `<p><em>…</em></p>`, avec l'ouverture canonique
`<h3 id="agency-feature-image">`. Le thème place le rendu Drupal du champ
`field_feature_image` avant la légende, intégrée au `figcaption`, puis affiche
la transcription accessible. Il conserve le champ dans
le listing et ne le duplique pas en détail. Si le média est absent, le corps
reste lisible. Les autres Articles sans cette convention restent inchangés.
Le marqueur appartient au HTML du payload haché ; aucune URL d'image,
référence File, autre attribut ou nouveau tag n'est admis. Le fichier et les
ALT restent gouvernés par le manifeste natif existant. Les schémas V1/V2
et les contrôles de provenance/promotion ne changent pas.

## Scope

V1 is deliberately Article-only:

```text
bundle = article
operation = CREATE / PREPROD review materialization
FR = REQUIRED
EN = REQUIRED
PROD_WRITE = NONE
```

It does not create a generic entity writer, candidate service, registry, state machine, Content Sync route, Governed Content route, Canvas integration or automatic PROD publication.

## Durable candidate

The durable candidate is the existing #576 owner-authored Article payload comment:

```text
<!-- agency-editorial-payload:v1 -->
{ ...existing #576 closed Article JSON... }
```

No second Article schema exists. Candidate metadata is derived from that existing record:

```text
candidate_id       = agency-article-<issue_number>
candidate_revision = GitHub payload comment id
payload_sha256     = SHA-256 of #576 canonical JSON + one newline
source_issue       = existing issue_number
bundle             = existing bundle=article
publication_intent = existing published boolean
```

The canonical JSON/hash rules are the same as #576: UTF-8 JSON, sorted keys, compact separators and exactly one trailing newline.

```text
GitHub issue/comment = durable governed candidate/control record
PREPROD Drupal       = disposable rendered review materialization
PROD Drupal          = editorial source of truth only after later human-approved publication
```

A PREPROD refresh may discard the rendered node without losing the candidate record.

## Project-wide human publication invariant

The PREPROD review model is a project invariant for new public editorial and
commercial content, not an Article-V1 convenience:

```text
PREPROD_RENDER_REQUIRED_BEFORE_PROD = REQUIRED
HUMAN_APPROVAL_REQUIRED_BEFORE_PROD = REQUIRED
AGENT_CANNOT_SELF_APPROVE_PUBLICATION = REQUIRED
```

CI green, merge, PREPROD apply, browser validation, technical readiness or a
Project Lead decision may establish technical readiness for review. None of them
is human render approval.

A PROD apply must bind a direct human approval to the exact candidate reviewed:

```text
candidate_revision
payload_sha256
PREPROD FR URL
PREPROD EN URL, unless a direct human FR-only exception is explicitly approved
explicit APPROVE_THIS_EXACT_PREPROD_CANDIDATE_FOR_PROD intent
```

The shared fail-closed parser is
`scripts/validation/editorial-human-approval.php`. It accepts only an unedited
OWNER comment from the expected GitHub user where the REST issue-comment record
contains `performed_via_github_app` and that value is `null`. Bot users,
GitHub-App-mediated comments, missing provenance, ambiguous provenance and edited
approval comments are rejected. An agent may prepare a candidate or trigger a
technical command, but it cannot manufacture the human approval comment.

The exact bounded approval body is:

```text
<!-- agency-human-prod-approval:v1 -->
intent=APPROVE_THIS_EXACT_PREPROD_CANDIDATE_FOR_PROD
candidate_revision=<exact immutable comment id>
payload_sha256=<exact canonical SHA-256>
preprod_fr_url=<exact PREPROD FR URL>
preprod_en_url=<exact PREPROD EN URL | NONE>
language_mode=FR_EN | FR_ONLY_EXCEPTION_APPROVED
```

A changed candidate revision/hash invalidates the prior approval. An edited
approval is not reused: a new direct human comment is required.

New public commercial pages, campaign landings and editor-owned marketing pages
are FR+EN by default. `FR_ONLY_EXCEPTION_APPROVED` is an explicit human language
exception, never an inferred agent or Project Lead decision.

## Existing capability reuse

The route reuses:

1. #576 `AgencyEditorialPublication` closed Article schema and validation;
2. #576 initial FR Article + EN translation creation through Drupal Entity API;
3. #576 issue-to-node/hash mapping and exact replay idempotence;
4. #576 `EditorialPathautoFinalizer` for FR/EN aliases;
5. existing PREPROD SSH identity `agency-preprod` and pinned host trust;
6. existing `/var/www/agency-preprod/current` Drush bootstrap;
7. existing `scripts/preproduction/validate-runtime.sh` before and after execution;
8. existing single command dispatcher.

The only V1 extension is PREPROD-targeted candidate replacement when the same issue receives a different approved payload hash. It remains hard-coded to Article fields already owned by #576 and uses Drupal Entity API only.

## Commands

The existing top-level dispatcher recognizes exactly:

```text
/agency-editorial-candidate inspect
/agency-editorial-candidate dry-run
/agency-editorial-candidate apply
```

The reusable workflow is `.github/workflows/trusted-editorial-preprod-candidate.yml`. It receives only `PREPROD_SSH_PRIVATE_KEY` and `PREPROD_SERVER_HOST`; no PROD SSH secret is mapped.

`apply` requires a previous bot-authored PREPROD candidate dry-run PASS for the exact tuple:

```text
payload_sha256
candidate_revision
live main SHA
```

A later owner-authored payload comment changes `candidate_revision`; any content change changes `payload_sha256`. Either invalidates the prior apply approval.

Immediately before the PREPROD SSH key is materialized, the workflow reloads live main and reloads the latest owner-authored payload comment, then recalculates the same #576 canonical hash. Any drift fails closed.

## PREPROD execution boundary

The runner fixes all operational targets:

```text
SSH user     = agency-preprod
project root = /var/www/agency-preprod
current      = /var/www/agency-preprod/current
Drush        = current/vendor/bin/drush
```

The caller cannot supply a shell command, Drush command, server path or Unix user. Host trust is repository-pinned. Payload transport is data-only and the on-host SHA-256 is verified before Drupal bootstrap mutation.

PREPROD runtime isolation is validated both before and after the candidate operation. Existing checks cover cron, mail transport/credentials, Config Split, Google Tag, Link Checker host binding and external AI/OpenAI egress.

```text
PROD_ACCESS = NONE
PROD_WRITE = NONE
PROD_SECRET = NONE
ARBITRARY_SHELL = NONE
ARBITRARY_DRUSH = NONE
ARBITRARY_PATH = NONE
ARBITRARY_BUNDLE = NONE
```

## Idempotence and changed payloads

Exact replay of the same issue/hash delegates to #576 and returns `IDEMPOTENT`; it creates neither a duplicate Article nor an unnecessary revision.

For a changed payload, the PREPROD-only helper requires the existing mapping to point to the expected FR Article and validates the new payload through #576 before mutating the already-mapped PREPROD preview. The same node receives a new revision, the EN translation remains present, the category must already exist, and the mapping is updated to the new payload SHA. A second replay of that new hash must again converge to `IDEMPOTENT`.

This changed-payload behavior is only for disposable PREPROD review. It does not extend #576 PROD publication to arbitrary updates.

## Review URLs and evidence

Successful PREPROD execution returns metadata only:

```text
candidate_id
candidate_revision
payload_sha256
node_id
revision_id
FR alias / PREPROD URL
EN alias / PREPROD URL
PREPROD current release
PREPROD runtime validation = PASS
PROD_WRITE = NONE
```

The payload/Article body is not uploaded as evidence. The durable source remains the owner-authored GitHub payload comment.

PREPROD Basic Auth/noindex/protection remains unchanged. Rendering the Article in protected PREPROD never grants PROD publication authority. The human owner must review the real PREPROD rendering and post the exact direct approval before a PROD apply can pass.

## Image boundary

V1 does not include a feature image. #584 remains the proven bounded Article image primitive, but it is not duplicated or widened here.

```text
TEXT/METADATA PREPROD FIRST
IMAGE FOLLOW-UP ONLY AFTER PROVEN GAP
```

## Phase boundary

Before merge, #959 is repository implementation and synthetic/exact-head validation only:

```text
PREPROD_ACCESS = NONE
REAL_PREPROD_#958 = NOT_YET_EXECUTED
PROD_ACCESS = NONE
PROD_WRITE = NONE
MERGE = NOT_PERFORMED_BY_DELIVERY
```

After Project Lead accepts and merges the implementation, the first real proof remains on #958: post the exact #576 Article payload, dry-run the candidate, apply the exact approved hash to PREPROD, validate FR/EN rendering with existing browser capability where available, and return the PREPROD URLs/hash for direct human review. PROD publication is a later separately authorized step and remains fail-closed until that exact human approval exists.

Primary sources:

- `.github/workflows/agency-command-dispatch.yml`
- `.github/workflows/trusted-editorial-preprod-candidate.yml`
- `.github/workflows/trusted-editorial-publication.yml`
- `scripts/validation/editorial-human-approval.php`
- `scripts/runner/editorial-publication.php`
- `scripts/runner/editorial-preprod-candidate.php`
- `scripts/runner/editorial-preprod-candidate-runner.php`
- `scripts/runner/run-editorial-preprod-candidate.sh`
- `scripts/preproduction/validate-runtime.sh`
- `web/modules/custom/agency_project_tests/tests/src/Kernel/GovernedEditorialPublicationKernelTest.php`
- `web/modules/custom/agency_project_tests/tests/src/Kernel/GovernedEditorialPreprodCandidateKernelTest.php`
