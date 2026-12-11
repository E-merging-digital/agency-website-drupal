<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_project_tests\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Exercises the trusted Article mutation helper against a real Drupal kernel.
 *
 * @group agency_project_tests
 * @group governed_editorial_publication
 */
#[Group('governed_editorial_publication')]
final class GovernedEditorialPublicationKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'text_with_summary',
    'filter',
    'node',
    'taxonomy',
    'language',
    'content_translation',
    'path',
    'path_alias',
  ];

  /**
   * Trusted editorial publisher under test.
   */
  private object $publisher;

  /**
   * Existing Blog category term ID used by the payload.
   */
  private int $categoryTid;

  /**
   * Sentinel node ID used to prove no unrelated content changes.
   */
  private int $sentinelNid;

  /**
   * Sentinel revision ID captured before publication.
   */
  private int $sentinelRevisionId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter']);

    foreach (['fr', 'en'] as $langcode) {
      if (ConfigurableLanguage::load($langcode) === NULL) {
        ConfigurableLanguage::createFromLangcode($langcode)->save();
      }
    }

    NodeType::create([
      'type' => 'article',
      'name' => 'Article',
      'new_revision' => TRUE,
    ])->save();

    Vocabulary::create([
      'vid' => 'blog_categories',
      'name' => 'Blog categories',
    ])->save();

    FilterFormat::create([
      'format' => 'basic_html',
      'name' => 'Basic HTML',
      'filters' => [],
    ])->save();

    User::create([
      'uid' => 1,
      'name' => 'agency-editorial-test-admin',
      'status' => 1,
    ])->save();

    $this->createArticleFields();
    $this->container
      ->get('content_translation.manager')
      ->setEnabled('node', 'article', TRUE);

    $category = Term::create([
      'vid' => 'blog_categories',
      'langcode' => 'fr',
      'name' => 'Conseil',
    ]);
    $category->addTranslation('en', ['name' => 'Consulting']);
    $category->save();
    $this->categoryTid = (int) $category->id();

    $sentinel = Node::create([
      'type' => 'article',
      'langcode' => 'fr',
      'title' => 'Sentinel',
      'uid' => 1,
      'status' => 1,
      'field_short_description' => [
        [
          'value' => 'Unchanged sentinel',
          'format' => 'basic_html',
        ],
      ],
      'body' => [
        [
          'value' => '<p>Sentinel body.</p>',
          'format' => 'basic_html',
        ],
      ],
      'field_blog_category' => [['target_id' => $this->categoryTid]],
    ]);
    $sentinel->save();
    $this->sentinelNid = (int) $sentinel->id();
    $this->sentinelRevisionId = (int) $sentinel->getRevisionId();

    $class = 'AgencyEditorialPublication';
    if (!class_exists($class, FALSE)) {
      if (!defined('AGENCY_EDITORIAL_LIBRARY_ONLY')) {
        define('AGENCY_EDITORIAL_LIBRARY_ONLY', TRUE);
      }
      require_once dirname(DRUPAL_ROOT) . '/scripts/runner/editorial-publication.php';
    }
    $factory = [$class, 'fromContainer'];
    if (!is_callable($factory)) {
      throw new \RuntimeException('Trusted editorial helper factory did not load.');
    }
    $publisher = $factory($this->container);
    self::assertIsObject($publisher);
    $this->publisher = $publisher;
  }

  /**
   * Creates FR+EN once and becomes idempotent for the same issue/hash.
   */
  public function testApplyCreatesTranslatedArticleAndIsIdempotent(): void {
    $payload = $this->validPayload();
    $hash = str_repeat('a', 64);

    $dryRun = $this->publisher->dryRun($payload, 401, $hash);
    self::assertSame('PASS', $dryRun['status']);
    self::assertSame('READY', $dryRun['verdict']);

    $applied = $this->publisher->apply($payload, 401, $hash);
    self::assertSame('PASS', $applied['status']);
    self::assertSame('APPLIED', $applied['verdict']);
    self::assertSame($this->categoryTid, $applied['node']['category_tid']);
    self::assertGreaterThan(0, $applied['node']['revision_id']);

    $node = Node::load($applied['node']['id']);
    self::assertNotNull($node);
    self::assertSame('Checklist avant une refonte', $node->label());
    self::assertTrue($node->hasTranslation('en'));
    self::assertSame(
      'Website redesign checklist',
      $node->getTranslation('en')->label(),
    );
    self::assertSame('basic_html', $node->get('body')->format);
    self::assertSame(
      'basic_html',
      $node->getTranslation('en')->get('body')->format,
    );

    $mapping = $this->container->get('state')->get('agency_editorial.issue.401');
    self::assertSame($applied['node']['id'], $mapping['node_id']);
    self::assertSame($hash, $mapping['payload_sha256']);

    $idempotent = $this->publisher->apply($payload, 401, $hash);
    self::assertSame('PASS', $idempotent['status']);
    self::assertSame('IDEMPOTENT', $idempotent['verdict']);
    self::assertSame($applied['node']['id'], $idempotent['node']['id']);

    $sentinel = Node::load($this->sentinelNid);
    self::assertNotNull($sentinel);
    self::assertSame('Sentinel', $sentinel->label());
    self::assertSame($this->sentinelRevisionId, (int) $sentinel->getRevisionId());
  }

  /**
   * Category selection is restricted to an existing Blog taxonomy term.
   */
  public function testMissingCategoryFailsClosed(): void {
    $payload = $this->validPayload();
    $payload['category'] = ['tid' => 999999, 'name' => 'Missing'];

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Selected Blog category does not exist.');
    $this->publisher->dryRun($payload, 401, str_repeat('b', 64));
  }

  /**
   * The schema refuses another bundle or an injected text-format field.
   */
  public function testPayloadCannotWidenBundleOrTextFormat(): void {
    $payload = $this->validPayload();
    $payload['bundle'] = 'page';

    try {
      $this->publisher->dryRun($payload, 401, str_repeat('c', 64));
      self::fail('A non-Article bundle was accepted.');
    }
    catch (\InvalidArgumentException $exception) {
      self::assertStringContainsString('Only bundle=article', $exception->getMessage());
    }

    $payload = $this->validPayload();
    $payload['body_format'] = 'full_html';
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('payload keys must be exactly');
    $this->publisher->dryRun($payload, 401, str_repeat('d', 64));
  }

  /**
   * A title collision without the technical mapping must never create a clone.
   */
  public function testUnmappedExactTitleCollisionFailsClosed(): void {
    $payload = $this->validPayload();
    Node::create([
      'type' => 'article',
      'langcode' => 'fr',
      'title' => $payload['fr']['title'],
      'uid' => 1,
      'status' => 1,
    ])->save();

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('exact FR title already exists');
    $this->publisher->dryRun($payload, 401, str_repeat('e', 64));
  }

  /**
   * Only #1491 may cite its six approved source URLs in either translation.
   */
  public function testIssue1491AcceptsSixExactDocumentaryLinksInBothLanguages(): void {
    $urls = [
      'https://commons.wikimedia.org/wiki/File:Lens-Saint-Servais_-_Wet_meadows.jpg',
      'https://creativecommons.org/licenses/by-sa/3.0/',
      'https://hesbenergie.be/geer-ligney/',
      'https://www.qu4tre.be/infos/amenagement-du-territoire/projet-eolien-citoyen-a-geer-entre-sympathisants-et-opposants/2017535',
      'https://www.cesewallonie.be/avis/parc-de-sept-eoliennes-geer-ligney-geer-braives-et-hannut',
      'https://portailcitoyens.be/',
    ];
    $links = implode('', array_map(
      static fn (string $url): string => '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Source</a>',
      $urls,
    ));

    $payload = $this->validPayload();
    $payload['issue_number'] = 1491;
    foreach (['fr', 'en'] as $langcode) {
      $payload[$langcode]['body_html'] = '<p>' . $links . '</p>';
    }

    $this->publisher->validatePayload($payload, 1491);
    self::assertCount(6, $urls);
  }

  /**
   * Approved #1491 source URLs are not a general external-link exception.
   */
  public function testIssue1491ExternalLinksRejectOtherIssuesAndUrlVariants(): void {
    $original = 'https://commons.wikimedia.org/wiki/File:Lens-Saint-Servais_-_Wet_meadows.jpg';
    $cases = [
      [401, $original],
      [1500, 'https://portailcitoyens.be/'],
      [1491, 'http://commons.wikimedia.org/wiki/File:Lens-Saint-Servais_-_Wet_meadows.jpg'],
      [1491, 'https://other.commons.wikimedia.org/wiki/File:Lens-Saint-Servais_-_Wet_meadows.jpg'],
      [1491, $original . '/other'],
      [1491, $original . '?source=article'],
      [1491, $original . '#source'],
      [1491, 'https://unapproved.example/'],
      [1491, 'javascript:alert(1)'],
    ];

    foreach ($cases as [$issueNumber, $url]) {
      $payload = $this->validPayload();
      $payload['issue_number'] = $issueNumber;
      $payload['fr']['body_html'] = '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Source</a></p>';
      try {
        $this->publisher->validatePayload($payload, $issueNumber);
        self::fail("External link accepted for issue $issueNumber: $url");
      }
      catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString('external or unsafe link', $exception->getMessage());
      }
    }
  }

  /**
   * Even the exact approved URL may not carry an active HTML attribute.
   */
  public function testIssue1491DocumentaryLinkRejectsUnsafeAttributes(): void {
    $payload = $this->validPayload();
    $payload['issue_number'] = 1491;
    $payload['en']['body_html'] = '<p><a href="https://portailcitoyens.be/" onclick="alert(1)">Visit</a></p>';

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('forbidden attribute onclick');
    $this->publisher->validatePayload($payload, 1491);
  }

  /**
   * Only Article #1544 may cite these seven official documentary source URLs.
   */
  public function testIssue1544AcceptsSevenExactOfficialLinksInBothLanguages(): void {
    $urls = [
      'https://statbel.fgov.be/en/news/artificial-intelligence-gaining-ground-belgian-enterprises',
      'https://ec.europa.eu/eurostat/web/products-eurostat-news/w/ddn-20251211-2',
      'https://www.digitalwallonia.be/fr/publications/entreprises2025/',
      'https://www.digitalwallonia.be/entreprises2025/methodologie/',
      'https://www.digitalwallonia.be/fr/publications/start-ia-tremplin-ia-etude-impact-2026/',
      'https://efacture.belgium.be/fr/FAQ/questions-generales-b2b',
      'https://einvoice.belgium.be/en/FAQ/general-questions-b2b',
    ];
    $links = implode('', array_map(
      static fn (string $url): string => '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Source</a>',
      $urls,
    ));

    $payload = $this->validPayload();
    $payload['issue_number'] = 1544;
    foreach (['fr', 'en'] as $langcode) {
      $payload[$langcode]['body_html'] = '<p>' . $links . '</p>';
    }

    $this->publisher->validatePayload($payload, 1544);
    self::assertCount(7, $urls);
  }

  /**
   * An exact official source URL does not authorize lookalikes or other issues.
   */
  public function testIssue1544OfficialSourcesRejectOtherIssuesAndUrlVariants(): void {
    $original = 'https://ec.europa.eu/eurostat/web/products-eurostat-news/w/ddn-20251211-2';
    $cases = [
      [401, $original],
      [1491, $original],
      [1540, $original],
      [1544, 'http://ec.europa.eu/eurostat/web/products-eurostat-news/w/ddn-20251211-2'],
      [1544, 'https://evil.ec.europa.eu/eurostat/web/products-eurostat-news/w/ddn-20251211-2'],
      [1544, 'https://ec.europa.eu.evil.example/eurostat/web/products-eurostat-news/w/ddn-20251211-2'],
      [1544, 'https://ec.europa.eu@evil.example/eurostat/web/products-eurostat-news/w/ddn-20251211-2'],
      [1544, $original . '?ref=agency'],
      [1544, $original . '#source'],
      [1544, $original . '/additional'],
      [1544, '//ec.europa.eu/eurostat/web/products-eurostat-news/w/ddn-20251211-2'],
      [1544, 'javascript:alert(1)'],
      [1544, 'data:text/html,x'],
      [1544, 'https://example.invalid/'],
    ];

    foreach ($cases as [$issueNumber, $url]) {
      $payload = $this->validPayload();
      $payload['issue_number'] = $issueNumber;
      $payload['fr']['body_html'] = '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Source</a></p>';
      try {
        $this->publisher->validatePayload($payload, $issueNumber);
        self::fail("External link accepted for issue $issueNumber: $url");
      }
      catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString('external or unsafe link', $exception->getMessage());
      }
    }
  }

  /**
   * Official links may not carry executable or decorative HTML attributes.
   */
  public function testIssue1544OfficialLinksRejectUnsafeHtmlAttributes(): void {
    $payload = $this->validPayload();
    $payload['issue_number'] = 1544;
    $payload['en']['body_html'] = '<p><a href="https://einvoice.belgium.be/en/FAQ/general-questions-b2b" onclick="alert(1)">Source</a></p>';

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('forbidden attribute onclick');
    $this->publisher->validatePayload($payload, 1544);
  }

  /**
   * Only Article #1602 may cite the six approved sources in all languages.
   */
  public function testIssue1602AcceptsExactDocumentaryLinksInThreeLanguages(): void {
    $urls = [
      'https://cheatsheetseries.owasp.org/cheatsheets/Secure_Coding_with_AI_Cheat_Sheet.html',
      'https://csrc.nist.gov/pubs/sp/800/218/final',
      'https://dora.dev/research/2025/dora-report/',
      'https://github.blog/news-insights/octoverse/octoverse-commits-pushes-reach-new-highs-in-2026-as-developers-build-with-agents/',
      'https://martinfowler.com/bliki/VibeCoding.html',
      'https://metr.org/blog/2026-02-24-uplift-update/',
    ];
    $links = implode('', array_map(
      static fn (string $url): string => '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Source</a>',
      $urls,
    ));
    $payload = $this->validPayload();
    $payload['schema_version'] = 2;
    $payload['issue_number'] = 1602;
    $payload['nl'] = $payload['en'];
    foreach (['fr', 'nl', 'en'] as $langcode) {
      $payload[$langcode]['body_html'] = '<p>' . $links . '</p>';
    }
    $this->publisher->validatePayload($payload, 1602);
    self::assertCount(6, $urls);
  }

  /**
   * The documentary exception is issue-specific and exact, not domain-wide.
   */
  public function testIssue1602RejectsOtherIssuesAndUrlVariants(): void {
    $original = 'https://metr.org/blog/2026-02-24-uplift-update/';
    $cases = [
      [1603, $original],
      [1602, 'http://metr.org/blog/2026-02-24-uplift-update/'],
      [1602, $original . '?source=article'],
      [1602, $original . '#source'],
      [1602, $original . 'other'],
      [1602, 'https://metr.org/'],
      [1602, 'https://metr.org.evil.example/blog/2026-02-24-uplift-update/'],
      [1602, 'https://metr.org@evil.example/blog/2026-02-24-uplift-update/'],
      [1602, 'javascript:alert(1)'],
    ];
    foreach ($cases as [$issueNumber, $url]) {
      $payload = $this->validPayload();
      $payload['schema_version'] = 2;
      $payload['issue_number'] = $issueNumber;
      $payload['nl'] = $payload['en'];
      $payload['nl']['body_html'] = '<p><a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">Source</a></p>';
      try {
        $this->publisher->validatePayload($payload, $issueNumber);
        self::fail("External link accepted for issue $issueNumber: $url");
      }
      catch (\InvalidArgumentException $exception) {
        self::assertStringContainsString('external or unsafe link', $exception->getMessage());
      }
    }
  }

  /**
   * Even approved documentary URLs cannot carry active HTML attributes.
   */
  public function testIssue1602RejectsUnsafeAttributes(): void {
    $payload = $this->validPayload();
    $payload['schema_version'] = 2;
    $payload['issue_number'] = 1602;
    $payload['nl'] = $payload['en'];
    $payload['nl']['body_html'] = '<p><a href="https://metr.org/blog/2026-02-24-uplift-update/" onclick="alert(1)">Source</a></p>';
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('forbidden attribute onclick');
    $this->publisher->validatePayload($payload, 1602);
  }

  /**
   * The Chronique opts into one native heading anchor in all three bodies.
   */
  public function testIssue1607RequiresBoundedInlineImagePlacement(): void {
    $payload = $this->validPayload();
    $payload['schema_version'] = 2;
    $payload['issue_number'] = 1607;
    $payload['nl'] = $payload['en'];
    $placement = '<p>Intro</p><p><em>Caption</em></p><h3 id="agency-feature-image">Transcript</h3>';
    foreach (['fr', 'nl', 'en'] as $langcode) {
      $payload[$langcode]['body_html'] = $placement . '<p>Dialogue</p>';
    }
    $this->publisher->validatePayload($payload, 1607);

    $cases = [
      '<p>No placement</p>',
      '<h3 id="agency-feature-image">Transcript</h3><p>Dialogue</p>',
      '<p>Intro</p><h3 id="agency-feature-image">Transcript</h3>',
      '<p><em>Caption</em></p><h3 id="agency-feature-image">Transcript</h3>',
      '<p>Intro</p><p><em>Caption</em></p><blockquote><h3 id="agency-feature-image">Transcript</h3></blockquote>',
      $placement . $placement,
      str_replace('id="agency-feature-image"', 'id="agency-feature-image" onclick="alert(1)"', $placement),
      str_replace('agency-feature-image', 'another-anchor', $placement),
      str_replace(['<h3', '</h3>'], ['<h2', '</h2>'], $placement),
      $placement . '<img src="https://example.invalid/image.png" alt="Unapproved">',
      $placement . '<img data-entity-type="file" data-entity-uuid="123">',
      $placement . '<a href="https://example.invalid">Unapproved</a>',
    ];
    foreach (['fr', 'nl', 'en'] as $langcode) {
      foreach ($cases as $body) {
        $invalid = $payload;
        $invalid[$langcode]['body_html'] = $body;
        try {
          $this->publisher->validatePayload($invalid, 1607);
          self::fail("Invalid placement accepted for $langcode: $body");
        }
        catch (\InvalidArgumentException $exception) {
          self::assertStringContainsString("$langcode.body_html", $exception->getMessage());
        }
      }
    }

    $payload['issue_number'] = 1608;
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('forbidden attribute id');
    $this->publisher->validatePayload($payload, 1608);
  }

  /**
   * Creates the exact fields the trusted helper may mutate.
   */
  private function createArticleFields(): void {
    FieldStorageConfig::create([
      'field_name' => 'body',
      'entity_type' => 'node',
      'type' => 'text_with_summary',
      'cardinality' => 1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'body',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Content',
      'translatable' => TRUE,
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_short_description',
      'entity_type' => 'node',
      'type' => 'text_long',
      'cardinality' => 1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_short_description',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Short description',
      'translatable' => TRUE,
    ])->save();

    FieldStorageConfig::create([
      'field_name' => 'field_blog_category',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
      'cardinality' => 1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_blog_category',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Blog category',
      'translatable' => TRUE,
      'settings' => [
        'handler' => 'default:taxonomy_term',
        'handler_settings' => [
          'target_bundles' => ['blog_categories' => 'blog_categories'],
        ],
      ],
    ])->save();
  }

  /**
   * Returns a payload that conforms to the v1 closed schema.
   */
  private function validPayload(): array {
    return [
      'schema_version' => 1,
      'issue_number' => 401,
      'bundle' => 'article',
      'published' => TRUE,
      'category' => [
        'tid' => $this->categoryTid,
        'name' => 'Conseil',
      ],
      'fr' => [
        'title' => 'Checklist avant une refonte',
        'short_description' => 'Préparer une refonte avant la maquette.',
        'body_html' => '<h2>Préparer le projet</h2><p>Conserver ce qui fonctionne.</p><dl><dt>Audit</dt><dd>Prioriser les risques.</dd></dl><p><a href="/contact">Contact</a></p>',
      ],
      'en' => [
        'title' => 'Website redesign checklist',
        'short_description' => 'Prepare a redesign before the mockups.',
        'body_html' => '<h2>Prepare the project</h2><p>Keep what already works.</p><dl><dt>Audit</dt><dd>Prioritise risks.</dd></dl><p><a href="/contact">Contact</a></p>',
      ],
    ];
  }

}
