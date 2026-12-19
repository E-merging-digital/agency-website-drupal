<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_project_tests\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Form\FormState;
use Drupal\emerging_digital_content\ContentSync\EditorialPageProposal;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Exercises native proposal staging with synthetic Drupal entities and rights.
 *
 * @group agency_project_tests
 */
final class EditorialPageProposalKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language',
    'entity_reference_revisions', 'paragraphs', 'file', 'path_alias',
    'emerging_digital_content',
  ];

  /**
   * The synthetic Page.
   */
  private Node $page;

  /**
   * The synthetic existing component.
   */
  private Paragraph $paragraph;

  /**
   * The authorized synthetic editor.
   */
  private User $editor;

  /**
   * The editor without text format permission.
   */
  private User $restrictedEditor;

  /**
   * The user without Page update permission.
   */
  private User $reader;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('path_alias');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('emerging_digital_content', ['emerging_digital_content_sync_mapping']);
    $this->installConfig(['filter', 'node', 'system', 'user', 'paragraphs']);

    NodeType::create(['type' => 'page', 'name' => 'Page', 'new_revision' => TRUE])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text block'])->save();
    FilterFormat::create(['format' => 'proposal_html', 'name' => 'Proposal HTML', 'status' => TRUE, 'filters' => []])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_text', 'entity_type' => 'paragraph',
      'type' => 'text_long', 'translatable' => TRUE,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_text', 'entity_type' => 'paragraph',
      'bundle' => 'text_block', 'label' => 'Text', 'translatable' => TRUE,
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
      'targetEntityType' => 'paragraph', 'bundle' => 'text_block', 'mode' => 'default', 'status' => TRUE,
    ])->setComponent('field_text', ['type' => 'text_textarea'])->save();

    // Reserve UID 1 for the synthetic fixture. The test editors are ordinary
    // role-bearing users, never administrators.
    User::create(['uid' => 1, 'name' => 'fixture-root', 'status' => TRUE])->save();
    Role::create([
      'id' => 'proposal_editor',
      'label' => 'Proposal editor',
      'permissions' => ['access content', 'edit any page content', 'use text format proposal_html'],
    ])->save();
    Role::create([
      'id' => 'restricted_editor',
      'label' => 'Restricted editor',
      'permissions' => ['access content', 'edit any page content'],
    ])->save();
    $this->editor = User::create(['name' => 'editor', 'status' => TRUE, 'roles' => ['proposal_editor']]);
    $this->editor->save();
    $this->restrictedEditor = User::create(['name' => 'restricted', 'status' => TRUE, 'roles' => ['restricted_editor']]);
    $this->restrictedEditor->save();
    $this->reader = User::create(['name' => 'reader', 'status' => TRUE]);
    $this->reader->save();

    $this->paragraph = Paragraph::create([
      'type' => 'text_block',
      'field_text' => ['value' => 'Original component', 'format' => 'proposal_html'],
    ]);
    $this->page = Node::create([
      'type' => 'page', 'title' => 'Original title', 'status' => TRUE,
      'field_home_components' => [['entity' => $this->paragraph]],
    ]);
    $this->page->save();
    $this->page = Node::load($this->page->id());
    $paragraph = $this->page->get('field_home_components')->entity;
    self::assertInstanceOf(Paragraph::class, $paragraph);
    $this->paragraph = $paragraph;
  }

  /**
   * Returns a proposal targeting only the synthetic existing revision.
   */
  private function proposal(): array {
    return [
      'schema_version' => 1,
      'legacy_uuid' => $this->page->uuid(),
      'expected_revision_id' => (int) $this->page->getRevisionId(),
      'langcode' => 'en',
      'title' => 'Proposed title',
      'components' => [
        [
          'bundle' => 'text_block',
          'legacy_uuid' => $this->paragraph->uuid(),
          'expected_revision_id' => (int) $this->paragraph->getRevisionId(),
          'fields' => ['field_text' => ['value' => 'Proposed component', 'format' => 'proposal_html']],
        ],
        [
          'bundle' => 'text_block',
          'legacy_uuid' => NULL,
          'expected_revision_id' => NULL,
          'fields' => ['field_text' => ['value' => 'New component', 'format' => 'proposal_html']],
        ],
      ],
    ];
  }

  /**
   * Staging changes form values only, not the database or existing revision.
   */
  public function testProposalStaging(): void {
    $this->container->get('current_user')->setAccount($this->editor);
    self::assertTrue(EditorialPageProposal::canStage($this->page, $this->editor));
    $draft = EditorialPageProposal::prepare($this->page, $this->proposal(), $this->editor);
    self::assertSame('Proposed title', $draft->label());
    $components = $draft->get('field_home_components')->referencedEntities();
    self::assertCount(2, $components);
    self::assertSame($this->paragraph->uuid(), $components[0]->uuid());
    self::assertSame('Proposed component', $components[0]->get('field_text')->value);
    self::assertTrue($components[1]->isNew());

    $object = $this->container->get('entity_type.manager')->getFormObject('node', 'edit');
    $object->setEntity($this->page);
    $state = new FormState();
    $state->setFormObject($object);
    $state->setTemporaryValue('agency_editorial_proposal', $draft);
    $form = [];
    EditorialPageProposal::stage($form, $state);
    self::assertTrue($state->isRebuilding());
    self::assertSame('Proposed title', $object->getEntity()->label());
    self::assertSame('Original title', Node::load($this->page->id())->label());
    $storage = $this->container->get('entity_type.manager')->getStorage('paragraph');
    self::assertInstanceOf(RevisionableStorageInterface::class, $storage);
    $original = $storage->loadRevision($this->paragraph->getRevisionId());
    self::assertSame('Original component', $original->get('field_text')->value);
    self::assertSame((int) $this->page->getRevisionId(), (int) $this->container->get('entity_type.manager')->getStorage('node')->getLatestRevisionId($this->page->id()));
  }

  /**
   * Missing node or text-format access must deny staging.
   */
  public function testAccessDenied(): void {
    self::assertFalse(EditorialPageProposal::canStage($this->page, $this->reader));
    $this->container->get('current_user')->setAccount($this->restrictedEditor);
    self::assertTrue(EditorialPageProposal::canStage($this->page, $this->restrictedEditor));
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The requested text format or value is not permitted.');
    EditorialPageProposal::prepare($this->page, $this->proposal(), $this->restrictedEditor);
  }

  /**
   * A stale revision must deny staging before assigning any proposed values.
   */
  public function testStaleRevisionDenied(): void {
    $this->container->get('current_user')->setAccount($this->editor);
    $data = $this->proposal();
    $data['expected_revision_id']++;
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The page, language, revision, or access does not match the proposal.');
    EditorialPageProposal::prepare($this->page, $data, $this->editor);
  }

}
