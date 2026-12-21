<?php

declare(strict_types=1);

namespace Drupal\emerging_digital_content\ContentSync;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\ContentEntityFormInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\emerging_digital_content\ContentSync\Catalog\Exception\ContentSyncCatalogException;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Stages a Content Sync proposal in the ordinary Page edit form.
 *
 * The upload only populates unsaved entity values. There is deliberately no
 * save, import command, content mapping write, or access grant in this class.
 */
final class EditorialPageProposal {

  private const FIELD = 'field_home_components';
  private const FILE = 'agency_editorial_file';
  private const STAGED = 'agency_editorial_proposal';
  private const MAX_BYTES = 524288;

  /**
   * Adds the upload control to an authorized existing Page edit form.
   */
  public static function alter(array &$form, FormStateInterface $form_state): void {
    $object = $form_state->getFormObject();
    if (!$object instanceof ContentEntityFormInterface) {
      return;
    }
    $page = $object->getEntity();
    if (!$page instanceof NodeInterface) {
      return;
    }

    if ($form_state->has(self::STAGED)) {
      $form['agency_editorial_notice'] = [
        '#type' => 'item',
        '#markup' => t('Proposal loaded, not saved. Review the normal edit fields, then save a new revision.'),
        '#weight' => -20,
      ];
      if (isset($form['revision'])) {
        $form['revision']['#default_value'] = TRUE;
        $form['revision']['#disabled'] = TRUE;
      }
      // A native preview round trip may discard form-specific conflict state.
      // The staged form itself is the review step; render review is PREPROD.
      if (isset($form['actions']['preview'])) {
        $form['actions']['preview']['#access'] = FALSE;
      }
      $form['#validate'][] = [self::class, 'validateStaged'];
      return;
    }
    if (!self::canStage($page, \Drupal::currentUser()) || !isset($form[self::FIELD], $form['title'], $form['revision'])) {
      return;
    }

    $form['agency_editorial_load'] = [
      '#type' => 'details',
      '#title' => t('Load editorial proposal'),
      '#description' => t('Load a JSON proposal for this page and language. This replaces the unsaved form values, not the saved content.'),
      '#weight' => -20,
    ];
    $form['agency_editorial_load'][self::FILE] = [
      '#type' => 'file',
      '#title' => t('Proposal JSON'),
      '#parents' => [self::FILE],
      '#accept' => '.json,application/json',
    ];
    $form['agency_editorial_load']['load'] = [
      '#type' => 'submit',
      '#value' => t('Load proposal'),
      '#name' => 'agency_editorial_load',
      '#validate' => [[self::class, 'validateUpload']],
      '#submit' => [[self::class, 'stage']],
      // This action never saves. The ordinary Save button retains its native
      // validation and submit handlers.
      '#limit_validation_errors' => [[self::FILE]],
    ];
  }

  /**
   * Checks actual entity/field access and excludes the governed catalogue.
   */
  public static function canStage(NodeInterface $page, AccountInterface $account): bool {
    if (!$account->isAuthenticated() || $page->isNew() || $page->bundle() !== 'page'
      || !$page->access('update', $account)
      || !$page->hasField(self::FIELD)
      || !$page->get(self::FIELD)->access('edit', $account)
      || !$page->get('title')->access('edit', $account)) {
      return FALSE;
    }
    // Only the already published Dutch Portfolio is admitted on explicit
    // PREPROD or PROD. All other published Dutch pages remain outside policy.
    if (!in_array($page->language()->getId(), ['fr', 'en', 'nl'], TRUE)) {
      return FALSE;
    }
    if ($page->language()->getId() === 'nl' && $page->isPublished()) {
      $preproduction = \Drupal::config('config_split.config_split.preproduction')->get('status');
      $production = \Drupal::config('config_split.config_split.production')->get('status');
      if ($page->uuid() !== '28345cad-8947-4f91-b77e-9251609a5bcc'
        || !(($preproduction === TRUE && $production === FALSE)
          || ($preproduction === FALSE && $production === TRUE))) {
        return FALSE;
      }
    }
    try {
      $catalog = \Drupal::service('emerging_digital_content.content_sync_catalog_loader')->load();
    }
    catch (ContentSyncCatalogException) {
      return FALSE;
    }
    $mappings = \Drupal::service('emerging_digital_content.content_sync_mapping_repository');
    foreach ($catalog->entries() as $entry) {
      $definition = $entry->toArray();
      $mapping = $mappings->findByContentId($entry->id());
      if (($definition['legacy_uuid'] ?? NULL) === $page->uuid()
        || ($mapping && $mapping->entityType() === 'node' && ($mapping->entityId() === (int) $page->id() || $mapping->entityUuid() === $page->uuid()))) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Validates only the non-saving upload action.
   */
  public static function validateUpload(array &$form, FormStateInterface $form_state): void {
    try {
      $files = \Drupal::request()->files->all('files');
      $file = $files[self::FILE] ?? NULL;
      if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > self::MAX_BYTES) {
        throw new \InvalidArgumentException('Choose a valid JSON proposal (maximum 512 KiB).');
      }
      $data = json_decode((string) file_get_contents($file->getPathname()), TRUE, 32, JSON_THROW_ON_ERROR);
      if (!is_array($data)) {
        throw new \InvalidArgumentException('Invalid proposal.');
      }
      $object = $form_state->getFormObject();
      if (!$object instanceof ContentEntityFormInterface || !($page = $object->getEntity()) instanceof NodeInterface) {
        throw new \InvalidArgumentException('Not a Page edit form.');
      }
      $draft = self::prepare($page, $data, \Drupal::currentUser());
      $form_state->setTemporaryValue(self::STAGED, $draft);
    }
    catch (\InvalidArgumentException | \JsonException $exception) {
      $form_state->setErrorByName(self::FILE, t('Proposal not loaded: @reason', ['@reason' => $exception->getMessage()]));
    }
  }

  /**
   * Rebuilds the native form with proposal values, never saving entities.
   */
  public static function stage(array &$form, FormStateInterface $form_state): void {
    $draft = $form_state->getTemporaryValue(self::STAGED);
    $object = $form_state->getFormObject();
    if (!$draft instanceof NodeInterface || !$object instanceof ContentEntityFormInterface) {
      return;
    }
    $object->setEntity($draft);
    $form_state->set(self::STAGED, [
      'uuid' => $draft->uuid(),
      'revision' => (int) $draft->getRevisionId(),
      'langcode' => $draft->language()->getId(),
    ]);
    // Rebuild every native widget from the unsaved proposal, not the previous
    // POST or Paragraphs widget state.
    $form_state->set('field_storage', []);
    $form_state->setUserInput([]);
    $form_state->setValues([]);
    $form_state->setProcessInput(FALSE);
    $form_state->setRebuild();
  }

  /**
   * Blocks a stale candidate before the normal native submit can save it.
   */
  public static function validateStaged(array &$form, FormStateInterface $form_state): void {
    $identity = $form_state->get(self::STAGED);
    if (!$identity || $form_state->getLimitValidationErrors() !== NULL) {
      return;
    }
    $object = $form_state->getFormObject();
    if (!$object instanceof ContentEntityFormInterface || !($page = $object->getEntity()) instanceof NodeInterface) {
      $form_state->setErrorByName(self::FIELD, t('Not a Page edit form.'));
      return;
    }
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $fresh = $storage->loadUnchanged($page->id());
    if (!$fresh instanceof NodeInterface || !$fresh->hasTranslation($identity['langcode'])
      || (int) $storage->getLatestRevisionId($fresh->id()) !== $identity['revision']
      || $fresh->uuid() !== $identity['uuid']
      || !self::canStage($fresh->getTranslation($identity['langcode']), \Drupal::currentUser())) {
      $form_state->setErrorByName(self::FIELD, t('The target revision or editing access has changed. Reopen the page and load a fresh proposal.'));
      return;
    }
    if (!$form_state->getValue('revision')) {
      $form_state->setErrorByName('revision', t('A proposal must be saved as a new revision.'));
    }
    if ($identity['langcode'] === 'nl') {
      $candidate = $object->buildEntity($form, $form_state);
      if (!$candidate instanceof NodeInterface
        || $candidate->isPublished() !== $fresh->getTranslation('nl')->isPublished()) {
        $form_state->setErrorByName('status', t('The Dutch proposal must keep its original publication status.'));
      }
    }
  }

  /**
   * Prepares one language and leaves all persistence to the ordinary form.
   *
   * @param \Drupal\node\NodeInterface $page
   *   Existing page translation from the native edit form.
   * @param array<string, mixed> $data
   *   Content Sync-style definition containing explicit target identities.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Actual editor, never an impersonated privileged account.
   */
  public static function prepare(NodeInterface $page, array $data, AccountInterface $account): NodeInterface {
    self::closed($data, ['schema_version', 'legacy_uuid', 'expected_revision_id', 'langcode', 'title', 'components']);
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    if (!self::canStage($page, $account) || $data['schema_version'] !== 1
      || $data['legacy_uuid'] !== $page->uuid() || $data['expected_revision_id'] !== (int) $page->getRevisionId()
      || $data['expected_revision_id'] !== (int) $storage->getLatestRevisionId($page->id())
      || $data['langcode'] !== $page->language()->getId()
      || !is_string($data['title']) || trim($data['title']) === ''
      || !is_array($data['components']) || !array_is_list($data['components']) || count($data['components']) > 50) {
      throw new \InvalidArgumentException('The page, language, revision, or access does not match the proposal.');
    }

    $draft = clone $page;
    $draft->setTitle($data['title']);
    $current = [];
    foreach ($page->get(self::FIELD)->referencedEntities() as $paragraph) {
      if (!$paragraph instanceof ParagraphInterface || isset($current[$paragraph->uuid()])) {
        throw new \InvalidArgumentException('The page has an ambiguous component reference.');
      }
      $current[$paragraph->uuid()] = $paragraph;
    }
    $bundles = $page->getFieldDefinition(self::FIELD)->getSetting('handler_settings')['target_bundles'] ?? [];
    $manager = \Drupal::entityTypeManager();
    $references = [];
    foreach ($data['components'] as $component) {
      if (!is_array($component)) {
        throw new \InvalidArgumentException('Invalid component.');
      }
      self::closed($component, ['bundle', 'legacy_uuid', 'expected_revision_id', 'fields']);
      $bundle = $component['bundle'];
      $uuid = $component['legacy_uuid'];
      if (!is_string($bundle) || !isset($bundles[$bundle]) || !is_array($component['fields'])) {
        throw new \InvalidArgumentException('Component bundle or fields are not allowed.');
      }
      if ($uuid === NULL && $component['expected_revision_id'] === NULL) {
        if (!$manager->getAccessControlHandler('paragraph')->createAccess($bundle, $account)) {
          throw new \InvalidArgumentException('Component creation is not permitted.');
        }
        $paragraph = $manager->getStorage('paragraph')->create(['type' => $bundle, 'langcode' => $data['langcode']]);
        if (!$paragraph instanceof ParagraphInterface) {
          throw new \InvalidArgumentException('Cannot create the proposed component.');
        }
        $paragraph->setParentEntity($draft, self::FIELD);
      }
      else {
        $source = is_string($uuid) ? ($current[$uuid] ?? NULL) : NULL;
        if (!$source instanceof ParagraphInterface || $source->bundle() !== $bundle
          || $component['expected_revision_id'] !== (int) $source->getRevisionId()
          || !$source->hasTranslation($data['langcode'])
          || $source->get('parent_type')->value !== 'node'
          || (string) $source->get('parent_id')->value !== (string) $page->id()
          || $source->get('parent_field_name')->value !== self::FIELD
          || !$source->getTranslation($data['langcode'])->access('update', $account)) {
          throw new \InvalidArgumentException('Existing component identity, revision, ownership or access does not match.');
        }
        // Keep the existing identity and let Paragraphs/ERR create revisions
        // on the parent Save. No other translation is assigned here.
        $paragraph = clone $source->getTranslation($data['langcode']);
        unset($current[$uuid]);
      }
      $display = EntityFormDisplay::collectRenderDisplay($paragraph, 'default');
      foreach ($component['fields'] as $name => $value) {
        if (!is_string($name) || !str_starts_with($name, 'field_') || !$paragraph->hasField($name)
          || !$display->getComponent($name) || !$paragraph->get($name)->access('edit', $account)
          || (!$paragraph->isDefaultTranslation() && !$paragraph->getFieldDefinition($name)->isTranslatable())) {
          throw new \InvalidArgumentException('A proposed field is not editable in this language.');
        }
        $paragraph->set($name, self::fieldValue($paragraph->getFieldDefinition($name), $value, $account));
      }
      // Validate native values in the actual editor context before showing the
      // proposal; final Save still runs the native form validators.
      if ($paragraph->validate()->count() > 0) {
        throw new \InvalidArgumentException('Native component validation rejected the proposal.');
      }
      $references[] = ['entity' => $paragraph];
    }
    // Never implicitly remove an existing component. Removal remains an
    // explicit action in the ordinary Page form.
    if ($current !== []) {
      throw new \InvalidArgumentException('The proposal must preserve every existing component.');
    }
    $draft->set(self::FIELD, $references);
    return $draft;
  }

  /**
   * Accepts existing Content Sync text/link field values, not entity writes.
   */
  private static function fieldValue(FieldDefinitionInterface $definition, mixed $value, AccountInterface $account): mixed {
    $type = $definition->getType();
    if ($type === 'string' && is_string($value)) {
      return $value;
    }
    if (in_array($type, ['text_long', 'text', 'text_with_summary'], TRUE) && is_array($value)) {
      self::closed($value, $type === 'text_with_summary' ? ['value', 'format', 'summary'] : ['value', 'format']);
      $format = is_string($value['format']) ? \Drupal::entityTypeManager()->getStorage('filter_format')->load($value['format']) : NULL;
      $allowed = $definition->getSetting('allowed_formats') ?? [];
      if (!$format || !$format->status() || !$format->access('use', $account)
        || ($allowed && !in_array($value['format'], $allowed, TRUE))
        || !is_string($value['value']) || (isset($value['summary']) && !is_string($value['summary']))) {
        throw new \InvalidArgumentException('The requested text format or value is not permitted.');
      }
      return $value;
    }
    if ($type === 'link' && is_array($value)) {
      self::closed($value, ['uri', 'title']);
      if (is_string($value['uri']) && is_string($value['title'])) {
        return $value;
      }
    }
    // Media and files stay under their own normal Drupal widgets. This
    // proposal never creates, imports, or modifies a shared media entity.
    throw new \InvalidArgumentException('Unsupported proposal field type or value.');
  }

  /**
   * Rejects unknown properties rather than assigning arbitrary entity fields.
   */
  private static function closed(array $data, array $keys): void {
    $actual = array_keys($data);
    sort($actual);
    sort($keys);
    if ($actual !== $keys) {
      throw new \InvalidArgumentException('Missing or unexpected proposal properties.');
    }
  }

}
