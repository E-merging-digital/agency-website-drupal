<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_project_tests\Functional;

use Drupal\config_split\Entity\ConfigSplitEntity;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\emerging_digital_content\ContentSync\EditorialPageProposal;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises the proposal upload and native Save with translated Paragraphs.
 *
 * @group agency_project_tests
 */
#[RunTestsInSeparateProcesses]
final class EditorialPageProposalTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'node', 'language', 'content_translation', 'filter', 'text', 'file',
    'paragraphs', 'path', 'path_alias', 'canvas', 'default_content',
    'menu_link_content', 'pathauto', 'serialization', 'hal', 'taxonomy',
    'config_split',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The synthetic Page ID.
   */
  private int $pageId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Install just the module in the isolated test site, not its packaged
    // editorial content. Dependencies and their configuration are installed
    // normally by BrowserTestBase above.
    $installer = $this->container->get('config.installer');
    $installer->setSyncing(TRUE)->setSourceStorage(new MemoryStorage());
    try {
      $this->container->get('module_installer')->install(['emerging_digital_content'], FALSE);
    }
    finally {
      $this->container = \Drupal::getContainer();
      $this->container->get('config.installer')->setSyncing(FALSE);
    }

    foreach (['fr', 'nl'] as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }
    $this->config('system.site')->set('default_langcode', 'fr')->save();
    $this->config('language.negotiation')
      ->set('url.source', 'path_prefix')
      ->set('url.prefixes', ['fr' => 'fr', 'en' => 'en', 'nl' => 'nl'])
      ->save();
    $this->config('language.types')
      ->set('all', ['language_interface', 'language_content', 'language_url'])
      ->set('configurable', ['language_interface', 'language_content'])
      ->set('negotiation.language_interface.enabled', ['language-url' => -8, 'language-selected' => -6])
      ->set('negotiation.language_content.enabled', ['language-url' => -8, 'language-selected' => 12])
      ->set('negotiation.language_url.enabled', ['language-url' => -8])
      ->save();

    NodeType::create(['type' => 'page', 'name' => 'Page', 'new_revision' => TRUE])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text block'])->save();
    FilterFormat::create(['format' => 'proposal_html', 'name' => 'Proposal HTML', 'status' => TRUE, 'filters' => []])->save();

    foreach (['node' => 'page', 'paragraph' => 'text_block'] as $type => $bundle) {
      ContentLanguageSettings::loadByEntityTypeBundle($type, $bundle)
        ->setDefaultLangcode('fr')
        ->setLanguageAlterable(TRUE)
        ->save();
      $this->container->get('content_translation.manager')->setEnabled($type, $bundle, TRUE);
    }
    FieldStorageConfig::create([
      'field_name' => 'field_text', 'entity_type' => 'paragraph',
      'type' => 'text_long', 'translatable' => TRUE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_text', 'entity_type' => 'paragraph',
      'bundle' => 'text_block', 'label' => 'Text', 'translatable' => TRUE,
      'required' => TRUE,
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_home_components', 'entity_type' => 'node',
      'type' => 'entity_reference_revisions', 'settings' => ['target_type' => 'paragraph'],
      'cardinality' => -1, 'translatable' => TRUE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_home_components', 'entity_type' => 'node',
      'bundle' => 'page', 'label' => 'Components', 'translatable' => TRUE,
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => ['target_bundles' => ['text_block' => 'text_block']],
      ],
    ])->save();
    EntityFormDisplay::create([
      'targetEntityType' => 'paragraph', 'bundle' => 'text_block',
      'mode' => 'default', 'status' => TRUE,
    ])->setComponent('field_text', ['type' => 'text_textarea'])->save();
    EntityFormDisplay::create([
      'targetEntityType' => 'node', 'bundle' => 'page',
      'mode' => 'default', 'status' => TRUE,
    ])->setComponent('title', ['type' => 'string_textfield'])
      ->setComponent('status', ['type' => 'boolean_checkbox'])
      ->setComponent('field_home_components', [
        'type' => 'paragraphs',
        'settings' => ['edit_mode' => 'open', 'form_display_mode' => 'default'],
      ])->removeComponent('path')->save();

    $editor = $this->drupalCreateUser([
      'access content', 'edit any page content', 'translate page node',
      'view own unpublished content', 'use text format proposal_html',
      'administer node published status',
    ]);
    self::assertNotFalse($editor);

    $components = [];
    foreach (['A', 'B'] as $letter) {
      $paragraph = Paragraph::create([
        'type' => 'text_block', 'langcode' => 'fr',
        'field_text' => ['value' => 'FR ' . $letter, 'format' => 'proposal_html'],
      ]);
      foreach (['en', 'nl'] as $language) {
        $paragraph->addTranslation($language, [
          'field_text' => ['value' => strtoupper($language) . ' ' . $letter, 'format' => 'proposal_html'],
        ]);
      }
      $components[] = ['entity' => $paragraph];
    }
    $page = Node::create([
      'type' => 'page', 'langcode' => 'fr', 'title' => 'FR original',
      'uuid' => '28345cad-8947-4f91-b77e-9251609a5bcc',
      'status' => TRUE, 'uid' => $editor->id(),
      'field_home_components' => $components,
    ]);
    $page->save();
    $refs = $page->get('field_home_components')->getValue();
    $page->addTranslation('en', [
      'title' => 'EN original', 'status' => TRUE,
      'field_home_components' => array_reverse($refs),
    ]);
    $page->addTranslation('nl', [
      'title' => 'NL original', 'status' => FALSE,
      'field_home_components' => $refs,
    ]);
    $page->setNewRevision(TRUE);
    $page->save();
    $this->pageId = (int) $page->id();

    foreach (['fr', 'en', 'nl'] as $language) {
      PathAlias::create([
        'path' => '/node/' . $this->pageId,
        'alias' => '/proposal-' . $language,
        'langcode' => $language,
      ])->save();
    }
    drupal_flush_all_caches();
    $this->drupalLogin($editor);
  }

  /**
   * Upload affects only widgets; Save preserves history and other languages.
   */
  public function testNativeProposalSaveAndConflict(): void {
    $original = $this->loadPage();
    $initial_revision = (int) $original->getRevisionId();
    $initial = $this->snapshot($original);
    $paragraph_storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    $initial_count = $paragraph_storage->getQuery()->accessCheck(FALSE)->count()->execute();

    // FR adds a new component. EN and NL retain their own reference order.
    $this->loadProposal('fr', TRUE);
    self::assertSame($initial_revision, (int) $this->loadPage()->getRevisionId());
    self::assertSame($initial, $this->snapshot($this->loadPage()));
    self::assertSame($initial_count, $paragraph_storage->getQuery()->accessCheck(FALSE)->count()->execute());
    $this->assertSession()->fieldValueEquals('title[0][value]', 'FR proposal');
    $this->assertSession()->fieldValueEquals('field_home_components[0][subform][field_text][0][value]', 'FR proposed 0');
    $this->assertSession()->fieldValueEquals('field_home_components[2][subform][field_text][0][value]', 'FR new');
    $this->submitForm([], 'Save');

    $saved = $this->loadPage();
    self::assertNotSame($initial_revision, (int) $saved->getRevisionId());
    self::assertSame('FR proposal', $saved->label());
    self::assertTrue($saved->isPublished());
    $fr = $saved->get('field_home_components')->referencedEntities();
    self::assertCount(3, $fr);
    self::assertSame($initial['fr']['components'][0]['uuid'], $fr[0]->uuid());
    self::assertSame($initial['fr']['components'][1]['uuid'], $fr[1]->uuid());
    self::assertSame('FR proposed 0', $fr[0]->get('field_text')->value);
    self::assertSame('FR new', $fr[2]->get('field_text')->value);
    foreach (['en', 'nl'] as $language) {
      self::assertSame($initial[$language], $this->snapshot($saved)[$language]);
    }
    self::assertSame($initial, $this->snapshot($this->loadPage($initial_revision)));

    // Edit EN through the same actual widget, without changing its structure.
    $this->loadProposal('en');
    $this->assertSession()->fieldValueEquals('title[0][value]', 'EN proposal');
    $this->assertSession()->fieldValueEquals('field_home_components[0][subform][field_text][0][value]', 'EN proposed 0');
    $before_en = $this->snapshot($saved);
    $before_en_revision = (int) $saved->getRevisionId();
    $this->submitForm([], 'Save');
    $saved = $this->loadPage();
    self::assertNotSame($before_en_revision, (int) $saved->getRevisionId());
    $after_en = $this->snapshot($saved);
    self::assertSame('EN proposal', $after_en['en']['title']);
    self::assertSame('EN proposed 0', $after_en['en']['components'][0]['text']);
    self::assertTrue($after_en['en']['published']);
    self::assertSame(array_column($before_en['en']['components'], 'uuid'), array_column($after_en['en']['components'], 'uuid'));
    self::assertSame($before_en['fr'], $after_en['fr']);
    self::assertSame($before_en['nl'], $after_en['nl']);
    self::assertSame($before_en, $this->snapshot($this->loadPage($before_en_revision)));
    self::assertSame($initial, $this->snapshot($this->loadPage($initial_revision)));

    // NL may be edited only as a draft.
    $this->loadProposal('nl');
    $before_nl = $this->snapshot($saved);
    $before_nl_revision = (int) $saved->getRevisionId();
    $this->submitForm(['status[value]' => TRUE], 'Save');
    $this->assertSession()->pageTextContains('The Dutch proposal must keep its original publication status.');
    self::assertSame($before_nl_revision, (int) $this->loadPage()->getRevisionId());
    self::assertSame($before_nl, $this->snapshot($this->loadPage()));
    $this->loadProposal('nl');
    $this->submitForm([], 'Save');
    $saved = $this->loadPage();
    $after_nl = $this->snapshot($saved);
    self::assertSame('NL proposal', $after_nl['nl']['title']);
    self::assertFalse($after_nl['nl']['published']);
    self::assertSame(array_column($before_nl['nl']['components'], 'uuid'), array_column($after_nl['nl']['components'], 'uuid'));
    self::assertSame($before_nl['fr'], $after_nl['fr']);
    self::assertSame($before_nl['en'], $after_nl['en']);

    // The form must reject a concurrent revision created after upload.
    $this->loadProposal('fr');
    $concurrent = $this->loadPage();
    $concurrent->setTitle('Concurrent edit');
    $concurrent->setNewRevision(TRUE);
    $concurrent->save();
    $conflict_revision = (int) $concurrent->getRevisionId();
    $conflict = $this->snapshot($this->loadPage());
    $this->submitForm([], 'Save');
    self::assertSame($conflict_revision, (int) $this->loadPage()->getRevisionId());
    self::assertSame($conflict, $this->snapshot($this->loadPage()));
    $this->assertSession()->pageTextContains('The target revision or editing access has changed.');
  }

  /**
   * Only the published Portfolio can be staged in explicit PREPROD or PROD.
   */
  public function testPublishedDutchPortfolioExplicitEnvironmentOnly(): void {
    $page = $this->loadPage();
    $page->getTranslation('nl')->setPublished();
    $page->setNewRevision(TRUE);
    $page->save();
    $page = $this->loadPage();
    $nl = $page->getTranslation('nl');
    $before = $this->snapshot($page);
    $revision = (int) $page->getRevisionId();

    // Missing environment state must fail closed, even for the exact UUID.
    self::assertFalse(EditorialPageProposal::canStage($nl, $this->loggedInUser));
    foreach (['preproduction', 'production'] as $environment) {
      ConfigSplitEntity::create([
        'id' => $environment,
        'label' => $environment,
        'storage' => 'collection',
        'status' => FALSE,
      ])->save();
    }
    self::assertFalse(EditorialPageProposal::canStage($nl, $this->loggedInUser));
    $this->config('config_split.config_split.preproduction')->set('status', TRUE)->save();
    $this->config('config_split.config_split.production')->set('status', TRUE)->save();
    self::assertFalse(EditorialPageProposal::canStage($nl, $this->loggedInUser));
    $this->config('config_split.config_split.production')->set('status', FALSE)->save();
    self::assertTrue(EditorialPageProposal::canStage($nl, $this->loggedInUser));
    $this->config('config_split.config_split.preproduction')->set('status', FALSE)->save();
    self::assertFalse(EditorialPageProposal::canStage($nl, $this->loggedInUser));
    $this->config('config_split.config_split.production')->set('status', TRUE)->save();
    self::assertTrue(EditorialPageProposal::canStage($nl, $this->loggedInUser));

    $other = Node::create([
      'type' => 'page', 'langcode' => 'nl', 'title' => 'Other published page',
      'status' => TRUE, 'uid' => $this->loggedInUser->id(),
    ]);
    $other->save();
    self::assertFalse(EditorialPageProposal::canStage($other, $this->loggedInUser));
    $reader = $this->drupalCreateUser(['access content']);
    self::assertNotFalse($reader);
    self::assertFalse(EditorialPageProposal::canStage($nl, $reader));

    // PROD staging is unsaved; native Save rejects attempted depublishing.
    $this->loadProposal('nl', TRUE);
    self::assertSame($before, $this->snapshot($this->loadPage()));
    $this->submitForm(['status[value]' => FALSE], 'Save');
    $this->assertSession()->pageTextContains('The Dutch proposal must keep its original publication status.');
    self::assertSame($revision, (int) $this->loadPage()->getRevisionId());
    self::assertSame($before, $this->snapshot($this->loadPage()));

    $this->loadProposal('nl', TRUE);
    $this->submitForm([], 'Save');
    $saved = $this->loadPage();
    $after = $this->snapshot($saved);
    self::assertNotSame($revision, (int) $saved->getRevisionId());
    self::assertTrue($after['nl']['published']);
    self::assertSame('NL proposal', $after['nl']['title']);
    self::assertSame($before['nl']['alias'], $after['nl']['alias']);
    self::assertCount(3, $after['nl']['components']);
    self::assertSame('NL new', $after['nl']['components'][2]['text']);
    self::assertSame(array_column($before['nl']['components'], 'uuid'), array_slice(array_column($after['nl']['components'], 'uuid'), 0, 2));
    self::assertSame($before['fr'], $after['fr']);
    self::assertSame($before['en'], $after['en']);
    self::assertSame($before, $this->snapshot($this->loadPage($revision)));
  }

  /**
   * Loads the current or a historical Page revision from storage.
   */
  private function loadPage(?int $revision = NULL): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$this->pageId]);
    $page = $revision === NULL ? $storage->load($this->pageId) : $storage->loadRevision($revision);
    self::assertInstanceOf(Node::class, $page);
    return $page;
  }

  /**
   * Captures translated content, status, order, identities and revision IDs.
   */
  private function snapshot(Node $page): array {
    $result = [];
    foreach (['fr', 'en', 'nl'] as $language) {
      $translation = $page->getTranslation($language);
      $components = [];
      foreach ($translation->get('field_home_components')->referencedEntities() as $paragraph) {
        $component = $paragraph->getTranslation($language);
        $components[] = [
          'uuid' => $component->uuid(),
          'revision' => (int) $component->getRevisionId(),
          'text' => $component->get('field_text')->value,
        ];
      }
      $this->container->get('path_alias.manager')->cacheClear();
      $result[$language] = [
        'title' => $translation->label(),
        'published' => $translation->isPublished(),
        'alias' => $this->container->get('path_alias.manager')->getAliasByPath('/node/' . $this->pageId, $language),
        'components' => $components,
      ];
    }
    return $result;
  }

  /**
   * Uploads a synthetic JSON proposal through the actual Page edit form.
   */
  private function loadProposal(string $language, bool $add = FALSE): void {
    $page = $this->loadPage()->getTranslation($language);
    $components = [];
    foreach ($page->get('field_home_components')->referencedEntities() as $delta => $paragraph) {
      $components[] = [
        'bundle' => 'text_block',
        'legacy_uuid' => $paragraph->uuid(),
        'expected_revision_id' => (int) $paragraph->getRevisionId(),
        'fields' => ['field_text' => [
          'value' => strtoupper($language) . ' proposed ' . $delta,
          'format' => 'proposal_html',
        ]],
      ];
    }
    if ($add) {
      $components[] = [
        'bundle' => 'text_block', 'legacy_uuid' => NULL,
        'expected_revision_id' => NULL,
        'fields' => ['field_text' => ['value' => strtoupper($language) . ' new', 'format' => 'proposal_html']],
      ];
    }
    $data = [
      'schema_version' => 1,
      'legacy_uuid' => $page->uuid(),
      'expected_revision_id' => (int) $page->getRevisionId(),
      'langcode' => $language,
      'title' => strtoupper($language) . ' proposal',
      'components' => $components,
    ];
    $uri = 'temporary://editorial-proposal.json';
    file_put_contents($uri, json_encode($data, JSON_THROW_ON_ERROR));
    $file = $this->container->get('file_system')->realpath($uri);
    $this->drupalGet($page->toUrl('edit-form', [
      'language' => $this->container->get('language_manager')->getLanguage($language),
    ]));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldValueEquals('title[0][value]', $page->label());
    $this->submitForm(['files[agency_editorial_file]' => $file], 'Load proposal');
    $this->assertSession()->pageTextContains('Proposal loaded, not saved.');
  }

}
