<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_project_tests\Unit;

use Drupal\emerging_digital_content\ContentSync\Validator\EditorialPageManifestValidator;
use PHPUnit\Framework\TestCase;

/**
 * Exercises the pure editorial manifest validator on fictional data.
 *
 * @group agency_project_tests
 */
final class EditorialPageManifestValidatorTest extends TestCase {

  /**
   * Loads the existing value objects and validators without booting Drupal.
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    $path = dirname(__DIR__, 4) . '/emerging_digital_content/src/ContentSync';
    require_once $path . '/Catalog/ContentSyncCatalog.php';
    require_once $path . '/Catalog/ContentSyncCatalogEntry.php';
    require_once $path . '/Policy/GovernedContentPolicy.php';
    require_once $path . '/Validator/ContentSyncCatalogValidator.php';
    require_once $path . '/Validator/EditorialPageManifestValidator.php';
  }

  /**
   * Supports asymmetric component lists without mutating the input.
   */
  public function testValidAsymmetricManifest(): void {
    $manifest = self::fixture();
    $original = $manifest;
    $validator = new EditorialPageManifestValidator();
    $report = $validator->validate($manifest);
    self::assertSame([
      'result' => 'VALID_STRUCTURE',
      'component_order' => [
        'fr' => ['sample.hero'],
        'en' => ['sample.text', 'sample.hero'],
        'nl' => ['sample.text'],
      ],
      'media_count' => 1,
    ], $report);
    self::assertSame($original, $manifest);
    self::assertSame($report, $validator->validate($manifest));
  }

  /**
   * Retains numeric component identifiers as strings in localized orders.
   */
  public function testValidNumericComponentIdentifier(): void {
    $manifest = self::fixture();
    $manifest['page']['components'][1]['id'] = '123';
    $manifest['page']['translations']['en']['component_ids'][0] = '123';
    $manifest['page']['translations']['nl']['component_ids'][0] = '123';
    self::assertSame([
      'result' => 'VALID_STRUCTURE',
      'component_order' => [
        'fr' => ['sample.hero'],
        'en' => ['123', 'sample.hero'],
        'nl' => ['123'],
      ],
      'media_count' => 1,
    ], (new EditorialPageManifestValidator())->validate($manifest));
  }

  /**
   * Rejects unsupported shapes, identities, references and publication intent.
   */
  public function testRejectsInvalidManifest(): void {
    $cases = [];
    $bad = self::fixture();
    $bad['page']['translations']['nl']['status'] = 'published';
    $cases['public NL'] = $bad;

    $bad = self::fixture();
    $bad['page']['translations']['fr']['component_ids'][] = 'sample.text';
    $cases['untranslated reference'] = $bad;

    $bad = self::fixture();
    $bad['page']['translations']['en']['component_ids'] = ['sample.hero'];
    $cases['orphan translation'] = $bad;

    $bad = self::fixture();
    $bad['page']['translations']['fr']['component_ids'][] = 'sample.hero';
    $cases['duplicate reference'] = $bad;

    $bad = self::fixture();
    $bad['page']['components'][0]['legacy_uuid'] = $bad['page']['legacy_uuid'];
    $cases['duplicate UUID'] = $bad;

    $bad = self::fixture();
    $bad['page']['components'][0]['legacy_uuid'] = $bad['page']['legacy_uuid'] . "\n";
    $cases['duplicate UUID with trailing newline'] = $bad;

    $bad = self::fixture();
    $bad['page']['components'][0]['expected_revision_id'] = 0;
    $cases['missing revision'] = $bad;

    $bad = self::fixture();
    $bad['page']['components'][0]['bundle'] = 'unsupported';
    $cases['unsupported bundle'] = $bad;

    $bad = self::fixture();
    $bad['page']['id'] = 'mentions-legales';
    $cases['governed content'] = $bad;

    $bad = self::fixture();
    $bad['media'][0]['mode'] = 'update';
    $cases['media update'] = $bad;

    $bad = self::fixture();
    $bad['media'][0]['alt']['nl'] = '';
    $cases['missing ALT'] = $bad;

    $bad = self::fixture();
    $bad['media'][0]['sha256'] = 'bad-hash';
    $cases['invalid digest'] = $bad;

    $bad = self::fixture();
    $bad['page']['translations']['en']['alias'] = 'https://example.invalid';
    $cases['external alias'] = $bad;

    $bad = self::fixture();
    $bad['command'] = 'unsupported';
    $cases['unexpected control'] = $bad;

    $validator = new EditorialPageManifestValidator();
    foreach ($cases as $label => $manifest) {
      try {
        $validator->validate($manifest);
        self::fail('Accepted invalid manifest: ' . $label);
      }
      catch (\InvalidArgumentException $exception) {
        self::assertNotSame('', $exception->getMessage(), $label);
      }
    }
  }

  /**
   * Returns invented identities and metadata, not a Drupal content export.
   *
   * @return array<string, mixed>
   *   Synthetic manifest.
   */
  private static function fixture(): array {
    $hash = hash('sha256', 'fictional content metadata');
    return [
      'schema_version' => 1,
      'page' => [
        'id' => 'sample',
        'entity_type' => 'node',
        'bundle' => 'page',
        'legacy_uuid' => '11111111-1111-4111-8111-111111111111',
        'expected_revision_id' => 10,
        'translations' => [
          'fr' => [
            'alias' => '/exemple',
            'status' => 'published',
            'title' => 'Exemple',
            'component_ids' => ['sample.hero'],
          ],
          'en' => [
            'alias' => '/example',
            'status' => 'published',
            'title' => 'Example',
            'component_ids' => ['sample.text', 'sample.hero'],
          ],
          'nl' => [
            'alias' => '/voorbeeld',
            'status' => 'unpublished',
            'title' => 'Voorbeeld',
            'component_ids' => ['sample.text'],
          ],
        ],
        'components' => [
          [
            'id' => 'sample.hero',
            'bundle' => 'hero',
            'legacy_uuid' => '22222222-2222-4222-8222-222222222222',
            'expected_revision_id' => 20,
            'translations' => [
              'fr' => ['content_sha256' => $hash],
              'en' => ['content_sha256' => $hash],
            ],
          ],
          [
            'id' => 'sample.text',
            'bundle' => 'text_block',
            'legacy_uuid' => NULL,
            'expected_revision_id' => NULL,
            'translations' => [
              'en' => ['content_sha256' => $hash],
              'nl' => ['content_sha256' => $hash],
            ],
          ],
        ],
      ],
      'media' => [[
        'id' => 'sample.image',
        'mode' => 'new',
        'sha256' => $hash,
        'alt' => [
          'fr' => 'Illustration fictive',
          'en' => 'Fictional illustration',
          'nl' => 'Fictieve illustratie',
        ],
      ],
      ],
    ];
  }

}
