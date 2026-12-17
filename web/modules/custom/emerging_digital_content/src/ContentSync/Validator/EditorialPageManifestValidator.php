<?php

declare(strict_types=1);

namespace Drupal\emerging_digital_content\ContentSync\Validator;

use Drupal\emerging_digital_content\ContentSync\Catalog\ContentSyncCatalog;
use Drupal\emerging_digital_content\ContentSync\Catalog\ContentSyncCatalogEntry;
use Drupal\emerging_digital_content\ContentSync\Policy\GovernedContentPolicy;

/**
 * Validates a proposed editorial Page manifest without loading Drupal entities.
 *
 * This is a structural check only, not a native entity validation, access
 * check, runtime dry-run, or publication authority. No writer calls this.
 */
final class EditorialPageManifestValidator {

  private const LANGUAGES = ['fr', 'en', 'nl'];

  private const BUNDLES = [
    'hero', 'text_block', 'services', 'ai_features',
    'case_clients', 'trust_list', 'cta',
  ];

  /**
   * Checks a proposed manifest and returns its per-language component order.
   *
   * @param array<string, mixed> $manifest
   *   Proposed metadata, not a Drupal entity payload.
   *
   * @return array<string, mixed>
   *   Structural result only. Asset bytes and revision IDs are not verified.
   */
  public function validate(array $manifest): array {
    $this->map($manifest, ['schema_version', 'page', 'media']);
    if ($manifest['schema_version'] !== 1) {
      throw new \InvalidArgumentException('Unsupported manifest version.');
    }
    $page = $this->map($manifest['page'], [
      'id', 'entity_type', 'bundle', 'legacy_uuid', 'expected_revision_id',
      'translations', 'components',
    ]);
    $id = $this->identifier($page['id']);
    if ($page['entity_type'] !== 'node' || $page['bundle'] !== 'page'
      || GovernedContentPolicy::isGoverned($id)) {
      throw new \InvalidArgumentException('Expected an ordinary Page.');
    }
    $this->revision($page['legacy_uuid'], $page['expected_revision_id'], FALSE);

    $translations = $this->map($page['translations'], self::LANGUAGES);
    $components = $this->items($page['components']);
    if ($components === []) {
      throw new \InvalidArgumentException('At least one component is required.');
    }
    $by_id = [];
    foreach ($components as $index => $item) {
      $component = $this->map($item, [
        'id', 'bundle', 'legacy_uuid', 'expected_revision_id', 'translations',
      ]);
      $component_id = $this->identifier($component['id']);
      if ($component_id === $id || isset($by_id[$component_id])
        || !in_array($component['bundle'], self::BUNDLES, TRUE)) {
        throw new \InvalidArgumentException('Invalid or duplicate component.');
      }
      $this->revision($component['legacy_uuid'], $component['expected_revision_id'], TRUE);
      $localized = $component['translations'];
      if (!is_array($localized) || $localized === []) {
        throw new \InvalidArgumentException('Missing component translations.');
      }
      foreach ($localized as $language => $translation) {
        if (!in_array($language, self::LANGUAGES, TRUE)) {
          throw new \InvalidArgumentException('Unexpected component language.');
        }
        $definition = $this->map($translation, ['content_sha256']);
        $this->digest($definition['content_sha256']);
      }
      $by_id[$component_id] = $localized;
      // The historical validator treats an absent UUID as a new component.
      if ($component['legacy_uuid'] === NULL) {
        unset($component['legacy_uuid']);
      }
      $components[$index] = $component;
    }
    $orders = [];
    foreach (self::LANGUAGES as $language) {
      $translation = $this->map($translations[$language], [
        'alias', 'status', 'title', 'component_ids',
      ]);
      $this->nonempty($translation['title']);
      $alias = $translation['alias'];
      if (!is_string($alias) || !preg_match('~^/[a-z0-9]+(?:[/-][a-z0-9]+)*$~D', $alias)) {
        throw new \InvalidArgumentException('Expected a local stored alias.');
      }
      $expected_status = $language === 'nl' ? 'unpublished' : 'published';
      if ($translation['status'] !== $expected_status) {
        throw new \InvalidArgumentException('Unexpected publication intent.');
      }
      $order = [];
      foreach ($this->items($translation['component_ids']) as $reference) {
        $reference = $this->identifier($reference);
        if (!isset($by_id[$reference][$language]) || in_array($reference, $order, TRUE)) {
          throw new \InvalidArgumentException('Invalid or duplicate localized reference.');
        }
        $order[] = $reference;
      }
      foreach ($by_id as $component_id => $localized) {
        // PHP converts numeric string keys to integers.
        if (isset($localized[$language]) && !in_array((string) $component_id, $order, TRUE)) {
          throw new \InvalidArgumentException('Unreferenced component translation.');
        }
      }
      $orders[$language] = $order;
    }

    // Reuse historical schema, alias, stable ID and UUID validation without
    // opening a catalogue file, loading a mapping, or changing the policy.
    $page['components'] = $components;
    $catalog = new ContentSyncCatalog('', [
      new ContentSyncCatalogEntry($page, 0, NULL),
    ]);
    $report = (new ContentSyncCatalogValidator())->validate($catalog);
    if ($report['errors'] !== []) {
      throw new \InvalidArgumentException('Content Sync catalogue: ' . implode('; ', $report['errors']));
    }

    // Proposed new assets only. No existing-media identity or update mode is
    // accepted. This cannot attest the safety of any future materialization.
    $media_ids = [];
    foreach ($this->items($manifest['media']) as $item) {
      $media = $this->map($item, ['id', 'mode', 'sha256', 'alt']);
      $media_id = $this->identifier($media['id']);
      if ($media['mode'] !== 'new' || isset($media_ids[$media_id])) {
        throw new \InvalidArgumentException('Invalid or duplicate media proposal.');
      }
      $this->digest($media['sha256']);
      foreach ($this->map($media['alt'], self::LANGUAGES) as $alt) {
        $this->nonempty($alt);
      }
      $media_ids[$media_id] = TRUE;
    }

    return [
      'result' => 'VALID_STRUCTURE',
      'component_order' => $orders,
      'media_count' => count($media_ids),
    ];
  }

  /**
   * Requires a closed map.
   *
   * @return array<string, mixed>
   *   Validated map.
   */
  private function map(mixed $value, array $keys): array {
    if (!is_array($value)) {
      throw new \InvalidArgumentException('Expected a map.');
    }
    $actual = array_keys($value);
    sort($actual);
    sort($keys);
    if ($actual !== $keys) {
      throw new \InvalidArgumentException('Missing or unexpected manifest keys.');
    }
    return $value;
  }

  /**
   * Requires an ordered list.
   *
   * @return list<mixed>
   *   Validated list.
   */
  private function items(mixed $value): array {
    if (!is_array($value) || !array_is_list($value)) {
      throw new \InvalidArgumentException('Expected a list.');
    }
    return $value;
  }

  /**
   * Requires a stable local business identifier.
   */
  private function identifier(mixed $value): string {
    if (!is_string($value) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,127}$/D', $value)) {
      throw new \InvalidArgumentException('Invalid identifier.');
    }
    return $value;
  }

  /**
   * Requires a nonempty string, without claiming native field validation.
   */
  private function nonempty(mixed $value): void {
    if (!is_string($value) || trim($value) === '') {
      throw new \InvalidArgumentException('Expected nonempty text.');
    }
  }

  /**
   * Requires a declared SHA-256 identity, not proof of asset bytes.
   */
  private function digest(mixed $value): void {
    if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/D', $value)) {
      throw new \InvalidArgumentException('Invalid SHA-256.');
    }
  }

  /**
   * Requires expected identity and revision together for existing content.
   */
  private function revision(mixed $uuid, mixed $revision, bool $allow_new): void {
    if ($allow_new && $uuid === NULL && $revision === NULL) {
      return;
    }
    // Reject surrounding whitespace before the historical UUID checks.
    if (!is_string($uuid) || trim($uuid) !== $uuid || !is_int($revision) || $revision <= 0) {
      throw new \InvalidArgumentException('Expected UUID and positive revision.');
    }
    // UUID syntax and duplicate detection are delegated to Content Sync.
  }

}
