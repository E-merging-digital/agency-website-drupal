<?php

declare(strict_types=1);

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\FileInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Finalizes an exact PREPROD-approved Article promotion after its image exists.
 */
final class AgencyEditorialPromotion {

  private const BUNDLE = 'article';
  private const SOURCE_LANGCODE = 'fr';
  private const TRANSLATION_LANGCODE = 'en';
  private const NL_LANGCODE = 'nl';
  private const AUTHOR_UID = 1;
  private const STATE_PREFIX = 'agency_editorial.issue.';
  private const IMAGE_FIELD = 'field_feature_image';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly StateInterface $state,
    private readonly AccountSwitcherInterface $accountSwitcher,
  ) {}

  /**
   * Builds the helper from Drupal public services.
   */
  public static function fromContainer(ContainerInterface $container): self {
    return new self(
      $container->get('entity_type.manager'),
      $container->get('state'),
      $container->get('account_switcher'),
    );
  }

  /**
   * Publishes only the mapped Article that exactly matches content and image.
   *
   * @return array<string, mixed>
   *   Bounded promotion evidence.
   */
  public function finalize(
    array $payload,
    array $imageProfile,
    int $issueNumber,
    string $payloadSha,
  ): array {
    if (($payload['issue_number'] ?? NULL) !== $issueNumber
      || ($payload['bundle'] ?? NULL) !== self::BUNDLE
      || ($payload['published'] ?? NULL) !== TRUE) {
      throw new InvalidArgumentException('PROD promotion requires the exact published Article payload.');
    }
    if (($imageProfile['issue_number'] ?? NULL) !== $issueNumber
      || ($imageProfile['bundle'] ?? NULL) !== self::BUNDLE
      || ($imageProfile['field_name'] ?? NULL) !== self::IMAGE_FIELD
      || ($imageProfile['article_payload_sha256'] ?? NULL) !== $payloadSha) {
      throw new InvalidArgumentException('PROD promotion image profile does not match the exact Article payload.');
    }

    $node = $this->loadMappedNode($issueNumber, $payloadSha);
    $this->assertExactContent($node, $payload);
    $this->assertExactImage($node, $imageProfile, $payload);

    $translations = [self::TRANSLATION_LANGCODE];
    if (($payload['schema_version'] ?? NULL) === 2) {
      $translations[] = self::NL_LANGCODE;
    }
    $states = [$node->isPublished()];
    foreach ($translations as $langcode) {
      if (!$node->hasTranslation($langcode)) {
        throw new RuntimeException('Article missing a required translation before promotion.');
      }
      $states[] = $node->getTranslation($langcode)->isPublished();
    }
    if (!in_array(FALSE, $states, TRUE)) {
      return [
        'status' => 'PASS',
        'verdict' => 'IDEMPOTENT',
        'issue_number' => $issueNumber,
        'payload_sha256' => $payloadSha,
        'node' => $this->nodeResult($node),
      ];
    }
    if (count(array_unique($states)) !== 1) {
      throw new RuntimeException('Article language publication states diverge before promotion.');
    }

    $author = $this->loadAuthor();
    $this->accountSwitcher->switchTo($author);
    try {
      $node->setPublished(TRUE);
      foreach ($translations as $langcode) {
        $node->getTranslation($langcode)->setPublished(TRUE);
      }
      $node->setNewRevision(TRUE);
      $node->setRevisionUserId(self::AUTHOR_UID);
      $node->setRevisionLogMessage(sprintf(
        'Agency PREPROD-first editorial promotion issue #%d payload %s',
        $issueNumber,
        $payloadSha,
      ));

      $violations = $node->validate();
      if ($violations->count() > 0) {
        $messages = [];
        foreach ($violations as $violation) {
          $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
        }
        throw new RuntimeException('Promoted Article validation failed: ' . implode(' | ', $messages));
      }

      $node->save();
    }
    finally {
      $this->accountSwitcher->switchBack();
    }

    $nodeId = (int) $node->id();
    $this->entityTypeManager->getStorage('node')->resetCache([$nodeId]);
    $reloaded = $this->loadMappedNode($issueNumber, $payloadSha);
    $this->assertExactContent($reloaded, $payload);
    $this->assertExactImage($reloaded, $imageProfile, $payload);
    $published = $reloaded->isPublished();
    foreach ($translations as $langcode) {
      $published = $published && $reloaded->hasTranslation($langcode)
        && $reloaded->getTranslation($langcode)->isPublished();
    }
    if (!$published) {
      throw new RuntimeException('Exact Article did not converge to the required published languages.');
    }

    return [
      'status' => 'PASS',
      'verdict' => 'PROMOTED',
      'issue_number' => $issueNumber,
      'payload_sha256' => $payloadSha,
      'node' => $this->nodeResult($reloaded),
    ];
  }

  /**
   * Loads the Article mapped to the exact issue/hash pair.
   */
  private function loadMappedNode(int $issueNumber, string $payloadSha): NodeInterface {
    $mapping = $this->state->get(self::STATE_PREFIX . $issueNumber);
    if (!is_array($mapping)
      || !is_int($mapping['node_id'] ?? NULL)
      || !is_string($mapping['payload_sha256'] ?? NULL)
      || !hash_equals($payloadSha, $mapping['payload_sha256'])) {
      throw new RuntimeException('Exact editorial issue/hash mapping is missing or stale.');
    }
    $node = $this->entityTypeManager->getStorage('node')->load($mapping['node_id']);
    if (!$node instanceof NodeInterface || $node->bundle() !== self::BUNDLE) {
      throw new RuntimeException('Exact editorial mapping does not point to an Article.');
    }
    if (!$node->hasTranslation(self::TRANSLATION_LANGCODE)) {
      throw new RuntimeException('Exact editorial mapping is missing the EN translation.');
    }
    return $node;
  }

  /**
   * Refuses candidate drift between PREPROD approval and PROD publication.
   */
  private function assertExactContent(NodeInterface $node, array $payload): void {
    $categoryTid = (int) ($payload['category']['tid'] ?? 0);
    $checks = [
      $node->label() === ($payload['fr']['title'] ?? NULL),
      (string) $node->get('field_short_description')->value === ($payload['fr']['short_description'] ?? NULL),
      (string) $node->get('body')->value === ($payload['fr']['body_html'] ?? NULL),
      (int) $node->get('field_blog_category')->target_id === $categoryTid,
    ];
    $languages = [self::TRANSLATION_LANGCODE];
    if (($payload['schema_version'] ?? NULL) === 2) {
      $languages[] = self::NL_LANGCODE;
    }
    foreach ($languages as $langcode) {
      if (!$node->hasTranslation($langcode)) {
        throw new RuntimeException('Required Article translation is missing.');
      }
      $translation = $node->getTranslation($langcode);
      $checks[] = $translation->label() === ($payload[$langcode]['title'] ?? NULL);
      $checks[] = (string) $translation->get('field_short_description')->value === ($payload[$langcode]['short_description'] ?? NULL);
      $checks[] = (string) $translation->get('body')->value === ($payload[$langcode]['body_html'] ?? NULL);
      $checks[] = (int) $translation->get('field_blog_category')->target_id === $categoryTid;
    }
    if (in_array(FALSE, $checks, TRUE)) {
      throw new RuntimeException('Mapped Article content drifted from the exact approved candidate.');
    }
  }

  /**
   * Refuses publication until the exact governed image and FR/EN ALT exist.
   */
  private function assertExactImage(NodeInterface $node, array $profile, array $payload): void {
    if (!$node->hasField(self::IMAGE_FIELD)) {
      throw new RuntimeException('Article has no governed feature-image field.');
    }
    $alt = $profile['alt'] ?? [];
    $languages = array_keys($alt);
    sort($languages);
    $expected = ($payload['schema_version'] ?? NULL) === 2
      ? ['en', 'fr', 'nl']
      : ['en', 'fr'];
    if ($languages !== $expected) {
      throw new RuntimeException('Article promotion image language contract is invalid.');
    }
    if (isset($profile['localized_assets'])) {
      $assets = $profile['localized_assets'];
      $assetLanguages = array_keys($assets);
      sort($assetLanguages);
      if ($assetLanguages !== $expected || $expected !== ['en', 'fr', 'nl']) {
        throw new RuntimeException('Localized promotion image languages mismatch.');
      }
      foreach ($languages as $langcode) {
        if (!$node->hasTranslation($langcode)) {
          throw new RuntimeException('Localized promotion translation missing.');
        }
        $field = $node->getTranslation($langcode)->get(self::IMAGE_FIELD);
        $item = $field->first();
        $fid = (int) ($item?->get('target_id')->getValue() ?? 0);
        $file = $fid > 0 ? $this->entityTypeManager->getStorage('file')->load($fid) : NULL;
        $asset = $assets[$langcode];
        if ($field->count() !== 1 || !$file instanceof FileInterface || $file->isTemporary()
          || $file->getFileUri() !== 'public://articles/' . $asset['filename']
          || $file->getMimeType() !== $asset['mime'] || (int) $file->getSize() !== $asset['max_bytes']
          || !hash_equals($asset['sha256'], (string) @hash_file('sha256', $file->getFileUri()))
          || $item->get('alt')->getValue() !== $alt[$langcode]) {
          throw new RuntimeException('Localized promotion image drifted from the approved language asset.');
        }
      }
      return;
    }
    $frFid = NULL;
    foreach ($languages as $langcode) {
      if (!$node->hasTranslation($langcode)) {
        throw new RuntimeException('Article promotion requires every image translation.');
      }
      $item = $node->getTranslation($langcode)->get(self::IMAGE_FIELD)->first();
      $fid = $item?->get('target_id')->getValue();
      if ($fid === NULL || (int) $fid <= 0 || ($frFid !== NULL && (int) $fid !== (int) $frFid)) {
        throw new RuntimeException(count($languages) === 2
          ? 'Article promotion requires one exact FR/EN feature image.'
          : 'Article promotion requires one exact shared feature image.');
      }
      $frFid = (int) $fid;
      if ((string) ($item?->get('alt')->getValue() ?? '') !== $alt[$langcode]) {
        throw new RuntimeException(count($languages) === 2
          ? 'Article promotion requires the exact approved FR/EN ALT values.'
          : 'Article promotion requires the exact localized ALT values.');
      }
    }

    $file = $this->entityTypeManager->getStorage('file')->load((int) $frFid);
    if (!$file instanceof FileInterface) {
      throw new RuntimeException('Approved Article feature image File entity is missing.');
    }
    $actualHash = hash_file('sha256', $file->getFileUri());
    $expectedHash = $profile['asset']['sha256'] ?? NULL;
    if (!is_string($actualHash)
      || !is_string($expectedHash)
      || !hash_equals($expectedHash, $actualHash)) {
      throw new RuntimeException('Article feature image bytes drifted from the approved asset.');
    }
  }

  /**
   * Loads the fixed publication author.
   */
  private function loadAuthor(): UserInterface {
    $author = $this->entityTypeManager->getStorage('user')->load(self::AUTHOR_UID);
    if (!$author instanceof UserInterface || !$author->isActive()) {
      throw new RuntimeException('Required Drupal author uid=1 is missing or blocked.');
    }
    return $author;
  }

  /**
   * Returns metadata-only promotion evidence.
   *
   * @return array<string, mixed>
   *   Safe Article metadata.
   */
  private function nodeResult(NodeInterface $node): array {
    $result = [
      'id' => (int) $node->id(),
      'revision_id' => (int) $node->getRevisionId(),
      'published_fr' => $node->isPublished(),
      'published_en' => $node->getTranslation(self::TRANSLATION_LANGCODE)->isPublished(),
    ];
    if ($node->hasTranslation(self::NL_LANGCODE)) {
      $result['published_nl'] = $node->getTranslation(self::NL_LANGCODE)->isPublished();
    }
    return $result;
  }

}
