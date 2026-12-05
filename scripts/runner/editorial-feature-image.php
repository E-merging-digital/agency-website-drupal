<?php

declare(strict_types=1);

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\State\StateInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Bounded helper for a governed editor-owned Article feature image.
 */
final class AgencyEditorialFeatureImage {

  private const BUNDLE = 'article';
  private const FIELD_NAME = 'field_feature_image';
  private const SOURCE_LANGCODE = 'fr';
  private const TRANSLATION_LANGCODE = 'en';
  private const AUTHOR_UID = 1;
  private const STATE_PREFIX = 'agency_editorial.issue.';
  private const DESTINATION_DIRECTORY = 'public://articles';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly StateInterface $state,
    private readonly FileRepositoryInterface $fileRepository,
    private readonly FileSystemInterface $fileSystem,
    private readonly AccountSwitcherInterface $accountSwitcher,
  ) {}

  /**
   * Builds the helper from Drupal public services.
   */
  public static function fromContainer(ContainerInterface $container): self {
    return new self(
      $container->get('entity_type.manager'),
      $container->get('state'),
      $container->get('file.repository'),
      $container->get('file_system'),
      $container->get('account_switcher'),
    );
  }

  /**
   * Read-only inspection of the exact profile/asset/article state.
   *
   * @return array<string, mixed>
   *   Structured evidence.
   */
  public function inspect(array $profile, int $issueNumber, string $assetPath): array {
    $profile = $this->validateProfile($profile, $issueNumber);
    $asset = $this->validateAsset($profile, $assetPath);
    $node = $this->loadMappedNode($profile, $issueNumber);
    $classification = $this->classifyCurrentImage($node, $profile);

    return [
      'status' => 'PASS',
      'verdict' => $classification['verdict'],
      'mode' => 'inspect',
      'issue_number' => $issueNumber,
      'article_payload_sha256' => $profile['article_payload_sha256'],
      'asset' => $asset,
      'node' => $this->nodeResult($node, $classification),
    ];
  }

  /**
   * Performs the same validation as apply without saving anything.
   *
   * @return array<string, mixed>
   *   Structured evidence.
   */
  public function dryRun(array $profile, int $issueNumber, string $assetPath): array {
    $result = $this->inspect($profile, $issueNumber, $assetPath);
    $result['mode'] = 'dry-run';
    return $result;
  }

  /**
   * Attaches the exact profile-owned image or repairs only its ALT values.
   *
   * @return array<string, mixed>
   *   Structured evidence.
   */
  public function apply(array $profile, int $issueNumber, string $assetPath, bool $governedProdPromotion = FALSE): array {
    if (isset($profile['localized_assets'])) {
      if (!$governedProdPromotion || $issueNumber < 1542) {
        throw new RuntimeException('Localized images require the governed native PROD promotion.');
      }
      return $this->applyLocalized($profile, $issueNumber, $assetPath);
    }
    if ($governedProdPromotion && $issueNumber !== 1404) {
      throw new RuntimeException('Governed WebP creation is restricted to issue #1404 PROD promotion.');
    }
    if ($governedProdPromotion) {
      // Only the approval-gated PROD promotion runtime supplies this capability.
      // Standalone image apply retains the existing-FID-only rule.
      $profile = $this->validateProfile($profile, $issueNumber);
      $this->validateAsset($profile, $assetPath);
      $staged = $this->loadMappedNode($profile, $issueNumber);
      $initial = $this->classifyCurrentImage($staged, $profile, TRUE);
      $before = [
        'verdict' => $initial['verdict'],
        'node' => $this->nodeResult($staged, $initial),
      ];
    }
    else {
      $before = $this->dryRun($profile, $issueNumber, $assetPath);
    }
    if ($before['verdict'] === 'IDEMPOTENT') {
      if ($governedProdPromotion) {
        $before = $this->dryRun($profile, $issueNumber, $assetPath);
      }
      $before['mode'] = 'apply';
      return $before;
    }
    if ($issueNumber === 1404 && $before['verdict'] !== ($governedProdPromotion ? 'READY' : 'RELINK_REQUIRED')) {
      throw new RuntimeException('Issue #1404 apply requires the exact governed image state.');
    }
    if (!in_array($before['verdict'], ['READY', 'REPAIR_REQUIRED', 'REPLACE_APPROVED', 'RELINK_REQUIRED'], TRUE)) {
      throw new RuntimeException('Feature image apply requires an approved image state.');
    }

    $profile = $this->validateProfile($profile, $issueNumber);
    $node = $this->loadMappedNode($profile, $issueNumber);
    $author = $this->loadAuthor();
    $oldRevisionId = (int) $node->getRevisionId();
    $classification = $this->classifyCurrentImage($node, $profile, $governedProdPromotion);
    if ($issueNumber === 1404 && (
      $classification['verdict'] !== ($governedProdPromotion ? 'READY' : 'RELINK_REQUIRED')
      || $classification['fid'] !== $before['node']['image']['fid']
    )) {
      throw new RuntimeException('Issue #1404 FID evidence changed before apply.');
    }

    $this->accountSwitcher->switchTo($author);
    try {
      $file = $classification['file'] ?? NULL;
      if (!$file instanceof FileInterface) {
        if ($issueNumber === 1404) {
          if (!$governedProdPromotion || $classification['verdict'] !== 'READY'
            || $node->isPublished()
            || $node->getTranslation(self::TRANSLATION_LANGCODE)->isPublished()) {
            throw new RuntimeException('Issue #1404 may materialize a File only for a staged unpublished PROD Article.');
          }
        }
        $file = $this->materializeFile($profile, $assetPath);
      }
      $fid = (int) $file->id();
      if ($fid <= 0) {
        throw new RuntimeException('Feature image file did not receive a valid FID.');
      }

      $node->set(self::FIELD_NAME, [[
        'target_id' => $fid,
        'alt' => $profile['alt']['fr'],
      ]]);
      $translation = $node->getTranslation(self::TRANSLATION_LANGCODE);
      $translation->set(self::FIELD_NAME, [[
        'target_id' => $fid,
        'alt' => $profile['alt']['en'],
      ]]);
      if (array_key_exists('nl', $profile['alt'])) {
        $node->getTranslation('nl')->set(self::FIELD_NAME, [[
          'target_id' => $fid,
          'alt' => $profile['alt']['nl'],
        ]]);
      }

      $node->setNewRevision(TRUE);
      $node->setRevisionUserId(self::AUTHOR_UID);
      $node->setRevisionLogMessage(sprintf(
        'Agency editorial feature image issue #%d asset %s',
        $issueNumber,
        $profile['asset']['sha256'],
      ));

      $violations = $node->validate();
      if ($violations->count() > 0) {
        $messages = [];
        foreach ($violations as $violation) {
          $messages[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
        }
        throw new RuntimeException('Feature image Article validation failed: ' . implode(' | ', $messages));
      }

      $node->save();
      $nodeId = (int) $node->id();
      $this->entityTypeManager->getStorage('node')->resetCache([$nodeId]);
      $reloaded = $this->loadMappedNode($profile, $issueNumber);
      if ((int) $reloaded->getRevisionId() <= $oldRevisionId) {
        throw new RuntimeException('Feature image mutation did not create the required Article revision.');
      }

      $after = $this->classifyCurrentImage($reloaded, $profile);
      if ($after['verdict'] !== 'IDEMPOTENT') {
        throw new RuntimeException('Feature image mutation did not converge to the exact governed state.');
      }

      return [
        'status' => 'PASS',
        'verdict' => in_array($before['verdict'], ['READY', 'REPLACE_APPROVED'], TRUE) ? 'APPLIED' : 'REPAIRED',
        'mode' => 'apply',
        'issue_number' => $issueNumber,
        'article_payload_sha256' => $profile['article_payload_sha256'],
        'asset' => $this->validateAsset($profile, $assetPath),
        'node' => $this->nodeResult($reloaded, $after),
      ];
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Validate every localized file before staging any Article mutation.
   */
  public function validateLocalizedAssets(array $profile, int $issueNumber, string $assetPath): array {
    $this->validateProfile($profile, $issueNumber);
    if (!isset($profile['localized_assets']) || !str_ends_with($assetPath, '.webp')) {
      throw new InvalidArgumentException('Localized WebP transport is missing.');
    }
    $paths = [];
    foreach ($profile['localized_assets'] as $lang => $asset) {
      $path = $lang === 'fr' ? $assetPath : substr($assetPath, 0, -5) . '-' . $lang . '.webp';
      $single = $profile;
      $single['asset'] = $asset;
      unset($single['localized_assets']);
      $this->validateAsset($single, $path);
      if (filesize($path) !== $asset['max_bytes']) {
        throw new RuntimeException('Localized image size differs from the exact source.');
      }
      $decoded = @imagecreatefromstring((string) file_get_contents($path));
      if (!$decoded instanceof \GdImage || imagesx($decoded) !== $asset['width']
        || imagesy($decoded) !== $asset['height']) {
        throw new RuntimeException('Localized WebP decode differs from the exact source.');
      }
      imagedestroy($decoded);
      $paths[$lang] = $path;
    }
    return $paths;
  }

  /**
   * Only empty or fully exact staged image state is admissible.
   */
  private function localizedState(NodeInterface $node, array $profile): string {
    $empty = 0;
    $published = [];
    foreach ($profile['localized_assets'] as $lang => $asset) {
      $translation = $node->getTranslation($lang);
      $published[] = $translation->isPublished();
      $field = $translation->get(self::FIELD_NAME);
      if (!$field->getFieldDefinition()->isTranslatable()) {
        throw new RuntimeException('Localized Article image field is not translatable.');
      }
      if ($field->isEmpty()) {
        $empty++;
        continue;
      }
      $item = $field->first();
      $file = $this->entityTypeManager->getStorage('file')->load((int) $item->get('target_id')->getValue());
      if ($field->count() !== 1 || !$file instanceof FileInterface || $file->isTemporary()
        || $file->getFileUri() !== self::DESTINATION_DIRECTORY . '/' . $asset['filename']
        || $file->getMimeType() !== $asset['mime'] || (int) $file->getSize() !== $asset['max_bytes']
        || !hash_equals($asset['sha256'], (string) @hash_file('sha256', $file->getFileUri()))
        || $item->get('alt')->getValue() !== $profile['alt'][$lang]) {
        throw new RuntimeException('Localized staged image differs from the exact approved language asset.');
      }
    }
    if ($empty !== 0 && $empty !== count($profile['localized_assets'])) {
      throw new RuntimeException('Partial localized image state is ambiguous.');
    }
    if (count(array_unique($published)) !== 1 || ($empty > 0 && in_array(TRUE, $published, TRUE))) {
      throw new RuntimeException('Localized image mutation requires an unpublished Article.');
    }
    return $empty === 0 ? 'IDEMPOTENT' : 'READY';
  }

  /**
   * Attach the complete approved language set in one unpublished revision.
   */
  private function applyLocalized(array $profile, int $issueNumber, string $assetPath): array {
    $paths = $this->validateLocalizedAssets($profile, $issueNumber, $assetPath);
    $node = $this->loadMappedNode($profile, $issueNumber);
    if ($this->localizedState($node, $profile) === 'IDEMPOTENT') {
      return ['status' => 'PASS', 'verdict' => 'IDEMPOTENT'];
    }
    $oldRevisionId = (int) $node->getRevisionId();
    $this->accountSwitcher->switchTo($this->loadAuthor());
    try {
      foreach ($paths as $lang => $path) {
        $single = $profile;
        $single['asset'] = $profile['localized_assets'][$lang];
        unset($single['localized_assets']);
        $file = $this->materializeFile($single, $path);
        $node->getTranslation($lang)->set(self::FIELD_NAME, [[
          'target_id' => (int) $file->id(), 'alt' => $profile['alt'][$lang],
        ]]);
      }
      $node->setNewRevision(TRUE);
      $node->setRevisionUserId(self::AUTHOR_UID);
      $node->setRevisionLogMessage(sprintf('Agency localized feature images issue #%d', $issueNumber));
      if ($node->validate()->count() > 0) {
        throw new RuntimeException('Localized image Article validation failed.');
      }
      $node->save();
      $this->entityTypeManager->getStorage('node')->resetCache([(int) $node->id()]);
      $reloaded = $this->loadMappedNode($profile, $issueNumber);
      if ((int) $reloaded->getRevisionId() <= $oldRevisionId
        || $this->localizedState($reloaded, $profile) !== 'IDEMPOTENT') {
        throw new RuntimeException('Localized images did not converge to the approved revision.');
      }
      return ['status' => 'PASS', 'verdict' => 'APPLIED'];
    }
    finally {
      $this->accountSwitcher->switchBack();
    }
  }

  /**
   * Validates the repository-owned closed profile.
   *
   * @return array<string, mixed>
   *   The validated profile.
   */
  public function validateProfile(array $profile, int $issueNumber): array {
    if (array_key_exists('localized_assets', $profile)) {
      $assets = $profile['localized_assets'];
      if ($issueNumber < 1542 || !is_array($assets) || !is_array($profile['alt'] ?? NULL)) {
        throw new InvalidArgumentException('Localized image profile requires native Article translations.');
      }
      $this->assertExactKeys($assets, ['fr', 'en', 'nl'], 'localized_assets');
      $this->assertExactKeys($profile['alt'], ['fr', 'en', 'nl'], 'alt');
      if ($assets['fr'] !== ($profile['asset'] ?? NULL)) {
        throw new InvalidArgumentException('Localized FR asset must match the primary transport.');
      }
      $single = $profile;
      unset($single['localized_assets']);
      foreach ($assets as $lang => $asset) {
        $basePath = 'assets/editorial/native-preprod-' . $issueNumber;
        $expectedPath = $basePath . ($lang === 'fr' ? '' : '-' . $lang) . '.webp';
        if (!is_array($asset) || ($asset['path'] ?? NULL) !== $expectedPath) {
          throw new InvalidArgumentException('Localized asset path does not match its language.');
        }
        // Reuse the original closed native WebP validator for each asset.
        $single['asset'] = $asset;
        $single['asset']['path'] = $basePath . '.webp';
        $this->validateProfile($single, $issueNumber);
      }
      $hashes = array_unique(array_column($assets, 'sha256'));
      if (count($hashes) < 2 || ($issueNumber === 1607 && count($hashes) !== 3)) {
        throw new InvalidArgumentException('Localized asset hashes are not distinct as required.');
      }
      return $profile;
    }
    $this->assertExactKeys(
      $profile,
      ['issue_number', 'bundle', 'article_payload_sha256', 'field_name', 'asset', 'alt'],
      'profile',
    );
    if (($profile['issue_number'] ?? NULL) !== $issueNumber) {
      throw new InvalidArgumentException('Feature image profile issue_number mismatch.');
    }
    if (($profile['bundle'] ?? NULL) !== self::BUNDLE) {
      throw new InvalidArgumentException('Feature image route is Article-only.');
    }
    if (($profile['field_name'] ?? NULL) !== self::FIELD_NAME) {
      throw new InvalidArgumentException('Feature image route may mutate only field_feature_image.');
    }
    if (!is_string($profile['article_payload_sha256'] ?? NULL)
      || !preg_match('/^[0-9a-f]{64}$/', $profile['article_payload_sha256'])) {
      throw new InvalidArgumentException('article_payload_sha256 must be lowercase SHA-256.');
    }
    if (!is_array($profile['asset'] ?? NULL)) {
      throw new InvalidArgumentException('asset must be an object.');
    }
    $this->assertExactKeys(
      $profile['asset'],
      ['path', 'filename', 'sha256', 'mime', 'width', 'height', 'max_bytes'],
      'asset',
    );
    $asset = $profile['asset'];
    if ($issueNumber === 1491) {
      // One exact JPEG correction; other Article profiles remain PNG-only.
      if ($asset['path'] !== 'assets/editorial/issue-1491-lens-saint-servais-flamenc-2007.jpg'
        || $asset['filename'] !== 'issue-1491-lens-saint-servais-flamenc-2007-8e1cf32c.jpg'
        || $asset['sha256'] !== '8e1cf32c125973a6e3c0103d7b36f7f997fc6fa87b59bda5b835b4c13b5094a2'
        || $asset['mime'] !== 'image/jpeg'
        || $asset['width'] !== 3214
        || $asset['height'] !== 2146
        || $asset['max_bytes'] !== 4112433) {
        throw new InvalidArgumentException('Issue #1491 accepts only the approved original JPEG.');
      }
    }
    elseif ($issueNumber === 1404) {
      // Exact owner-provided WebP; no other issue may admit WebP.
      if ($asset['path'] !== 'assets/editorial/issue-1404-mcp-permissions-editorial-v1.webp'
        || $asset['filename'] !== 'agency-mcp-permissions-editorial-v1.webp'
        || $asset['sha256'] !== '0c504f2f72d1fa9cb6569c404fd9d0ae0853d3cfdc49ae422076b19c3bcd24c6'
        || $asset['mime'] !== 'image/webp'
        || $asset['width'] !== 1672
        || $asset['height'] !== 941
        || $asset['max_bytes'] !== 55408) {
        throw new InvalidArgumentException('Issue #1404 accepts only the approved owner WebP.');
      }
    }
    elseif ($issueNumber >= 1542) {
      // Native Drupal PREPROD WebP profile: issued only from a pinned, live
      // File API snapshot. Historical repository-owned cases are unchanged.
      if ($asset['path'] !== 'assets/editorial/native-preprod-' . $issueNumber . '.webp'
        || !is_string($asset['filename'])
        || !preg_match('/^agency-native-[0-9a-f]{16}\\.webp$/', $asset['filename'])
        || !is_string($asset['sha256'])
        || substr($asset['sha256'], 0, 16) !== substr($asset['filename'], strlen('agency-native-'), 16)
        || $asset['mime'] !== 'image/webp') {
        throw new InvalidArgumentException('Future Article requires an exact native PREPROD WebP profile.');
      }
    }
    else {
      if (!is_string($asset['path'])
        || !preg_match('#^assets/editorial/[a-z0-9][a-z0-9._-]*\.png$#', $asset['path'])) {
        throw new InvalidArgumentException('Asset path must be a bounded repository PNG path.');
      }
      if (!is_string($asset['filename'])
        || !preg_match('/^[a-z0-9][a-z0-9._-]*\.png$/', $asset['filename'])) {
        throw new InvalidArgumentException('Asset filename must be a bounded PNG filename.');
      }
      if ($asset['mime'] !== 'image/png') {
        throw new InvalidArgumentException('Other feature-image profiles accept only image/png.');
      }
    }
    if (!is_string($asset['sha256']) || !preg_match('/^[0-9a-f]{64}$/', $asset['sha256'])) {
      throw new InvalidArgumentException('Asset sha256 must be lowercase SHA-256.');
    }
    foreach (['width', 'height', 'max_bytes'] as $key) {
      if (!is_int($asset[$key] ?? NULL) || $asset[$key] <= 0) {
        throw new InvalidArgumentException("asset.$key must be a positive integer.");
      }
    }
    if ($issueNumber !== 1491 && ($asset['width'] > 2400 || $asset['height'] > 1600 || $asset['max_bytes'] > 5000000)) {
      throw new InvalidArgumentException('Feature image profile exceeds the bounded image limits.');
    }

    if ($issueNumber === 1404 && (($profile['alt']['fr'] ?? NULL)
        !== 'Une application métier communique avec un agent IA à travers une passerelle qui limite les autorisations accordées.'
      || ($profile['alt']['en'] ?? NULL)
        !== 'A business application connects to an AI agent through a gateway that limits the permissions granted.')) {
      throw new InvalidArgumentException('Issue #1404 requires the exact reviewed FR/EN ALT values.');
    }
    if (!is_array($profile['alt'] ?? NULL)) {
      throw new InvalidArgumentException('alt must be an object.');
    }
    $languages = ['fr', 'en'];
    if (array_key_exists('nl', $profile['alt'])) {
      $languages[] = 'nl';
    }
    $this->assertExactKeys($profile['alt'], $languages, 'alt');
    foreach ($languages as $langcode) {
      $this->assertPlainTextAlt($profile['alt'][$langcode] ?? NULL, "alt.$langcode");
    }

    return $profile;
  }

  /**
   * Validates the exact asset bytes supplied by trusted main.
   *
   * @return array<string, mixed>
   *   Safe asset metadata.
   */
  private function validateAsset(array $profile, string $assetPath): array {
    if ($assetPath === '' || !is_file($assetPath) || !is_readable($assetPath)) {
      throw new RuntimeException('Trusted feature image asset is missing or unreadable.');
    }
    $size = filesize($assetPath);
    if (!is_int($size) || $size <= 0 || $size > $profile['asset']['max_bytes']) {
      throw new RuntimeException('Trusted feature image asset size is outside the profile limit.');
    }
    $hash = hash_file('sha256', $assetPath);
    if (!is_string($hash) || !hash_equals($profile['asset']['sha256'], $hash)) {
      throw new RuntimeException('Trusted feature image asset hash mismatch.');
    }
    $info = getimagesize($assetPath);
    if (!is_array($info)) {
      throw new RuntimeException('Trusted feature image is not a readable raster image.');
    }
    $mime = $info['mime'] ?? '';
    if ($mime !== $profile['asset']['mime']) {
      throw new RuntimeException('Trusted feature image MIME mismatch.');
    }
    if (($info[0] ?? 0) !== $profile['asset']['width'] || ($info[1] ?? 0) !== $profile['asset']['height']) {
      throw new RuntimeException('Trusted feature image dimensions mismatch.');
    }

    return [
      'sha256' => $hash,
      'mime' => $mime,
      'width' => (int) $info[0],
      'height' => (int) $info[1],
      'bytes' => $size,
      'filename' => $profile['asset']['filename'],
    ];
  }

  /**
   * Loads the Article bound to the exact issue and original payload hash.
   */
  private function loadMappedNode(array $profile, int $issueNumber): NodeInterface {
    $mapping = $this->state->get(self::STATE_PREFIX . $issueNumber);
    if (!is_array($mapping)) {
      throw new RuntimeException('Feature image route requires an existing editorial issue mapping.');
    }
    $nodeId = $mapping['node_id'] ?? NULL;
    $payloadSha = $mapping['payload_sha256'] ?? NULL;
    if (!is_int($nodeId) || !is_string($payloadSha)) {
      throw new RuntimeException('Editorial issue mapping is incomplete.');
    }
    if (!hash_equals($profile['article_payload_sha256'], $payloadSha)) {
      throw new RuntimeException('Feature image profile does not match the mapped Article payload hash.');
    }

    $node = $this->entityTypeManager->getStorage('node')->load($nodeId);
    if (!$node instanceof NodeInterface || $node->bundle() !== self::BUNDLE) {
      throw new RuntimeException('Editorial issue mapping points to an invalid Article.');
    }
    if (!$node->hasField(self::FIELD_NAME)) {
      throw new RuntimeException('Article is missing field_feature_image.');
    }
    if (!$node->hasTranslation(self::TRANSLATION_LANGCODE)) {
      throw new RuntimeException('Feature image route requires the EN translation.');
    }
    if (array_key_exists('nl', $profile['alt']) && !$node->hasTranslation('nl')) {
      throw new RuntimeException('Feature image route requires the NL translation.');
    }
    return $node;
  }

  /**
   * Classifies current image state without mutation.
   *
   * @return array<string, mixed>
   *   Classification plus existing File entity when applicable.
   */
  private function classifyCurrentImage(NodeInterface $node, array $profile, bool $governedProdPromotion = FALSE): array {
    $frItem = $node->get(self::FIELD_NAME)->first();
    $enItem = $node->getTranslation(self::TRANSLATION_LANGCODE)
      ->get(self::FIELD_NAME)
      ->first();
    $frFid = $frItem?->get('target_id')->getValue();
    $enFid = $enItem?->get('target_id')->getValue();
    $hasNl = array_key_exists('nl', $profile['alt']);
    $nlItem = $hasNl ? $node->getTranslation('nl')->get(self::FIELD_NAME)->first() : NULL;
    $nlFid = $nlItem?->get('target_id')->getValue();
    if ($hasNl && $nlFid !== NULL && $frFid !== NULL && (int) $nlFid !== (int) $frFid) {
      throw new RuntimeException('NL feature-image File ID must match FR.');
    }

    if ($frFid === NULL && $enFid === NULL) {
      if ($hasNl && $nlFid !== NULL) {
        throw new RuntimeException('NL feature image diverges from empty FR/EN.');
      }
      if (($profile['issue_number'] ?? NULL) === 1404 && !$governedProdPromotion) {
        throw new RuntimeException('Issue #1404 requires two existing image references.');
      }
      return [
        'verdict' => 'READY',
        'file' => NULL,
        'fid' => NULL,
        'uri' => NULL,
        'sha256' => NULL,
        'alt_fr' => '',
        'alt_en' => '',
      ];
    }
    if ($frFid === NULL || $enFid === NULL) {
      throw new RuntimeException('FR/EN feature image file references diverge; refusing ambiguous repair.');
    }
    if ((int) $frFid !== (int) $enFid) {
      if (($profile['issue_number'] ?? NULL) !== 1404) {
        throw new RuntimeException('FR/EN feature image file references diverge; refusing ambiguous repair.');
      }
      $storage = $this->entityTypeManager->getStorage('file');
      $frFile = $storage->load((int) $frFid);
      $enFile = $storage->load((int) $enFid);
      $fid = self::selectIssue1404ExistingFid($profile,
        [
          'fid' => (int) $frFid,
          'exists' => $frFile instanceof FileInterface && !$frFile->isTemporary(),
          'sha256' => $frFile instanceof FileInterface ? @hash_file('sha256', $frFile->getFileUri()) : NULL,
          'alt' => $frItem?->get('alt')->getValue(),
        ],
        [
          'fid' => (int) $enFid,
          'exists' => $enFile instanceof FileInterface && !$enFile->isTemporary(),
          'sha256' => $enFile instanceof FileInterface ? @hash_file('sha256', $enFile->getFileUri()) : NULL,
          'alt' => $enItem?->get('alt')->getValue(),
        ],
      );
      return [
        'verdict' => 'RELINK_REQUIRED',
        'file' => $frFile,
        'fid' => $fid,
        'uri' => $frFile->getFileUri(),
        'sha256' => $profile['asset']['sha256'],
        'alt_fr' => $profile['alt']['fr'],
        'alt_en' => $profile['alt']['en'],
      ];
    }

    $file = $this->entityTypeManager->getStorage('file')->load((int) $frFid);
    if (!$file instanceof FileInterface) {
      throw new RuntimeException('Article feature image points to a missing File entity.');
    }
    $uri = $file->getFileUri();
    $hash = hash_file('sha256', $uri);
    $altFr = (string) ($frItem?->get('alt')->getValue() ?? '');
    $altEn = (string) ($enItem?->get('alt')->getValue() ?? '');
    $altNl = (string) ($nlItem?->get('alt')->getValue() ?? '');
    if (($profile['issue_number'] ?? NULL) !== 1404) {
      $altFr = trim($altFr);
      $altEn = trim($altEn);
      $altNl = trim($altNl);
    }

    if (!is_string($hash) || !hash_equals($profile['asset']['sha256'], $hash)) {
      // Closed PREPROD #1491 replacement. Never clear FID 4 to simulate READY.
      if (($profile['issue_number'] ?? NULL) === 1491
        && (int) $node->id() === 44
        && (int) $frFid === 4
        && $uri === 'public://articles/issue-1491-lens-saint-servais-original-eebc7392.png'
        && is_string($hash)
        && hash_equals('eebc73921e28b181d8f97009b00cd5ca5deb988320a45f89d46c98287d73ee49', $hash)
        && hash_equals($profile['alt']['fr'], $altFr)
        && hash_equals($profile['alt']['en'], $altEn)) {
        return [
          'verdict' => 'REPLACE_APPROVED',
          'file' => NULL,
          'fid' => 4,
          'uri' => $uri,
          'sha256' => $hash,
          'alt_fr' => $altFr,
          'alt_en' => $altEn,
        ];
      }
      throw new RuntimeException('Article already has a different feature image asset.');
    }
    $altsMatch = hash_equals($profile['alt']['fr'], $altFr)
      && hash_equals($profile['alt']['en'], $altEn)
      && (!$hasNl || ($nlFid !== NULL && hash_equals($profile['alt']['nl'], $altNl)));
    if (($profile['issue_number'] ?? NULL) === 1404 && !$altsMatch) {
      throw new RuntimeException('Issue #1404 image ALT does not match the approved FR/EN profile.');
    }

    return [
      'verdict' => $altsMatch ? 'IDEMPOTENT' : 'REPAIR_REQUIRED',
      'file' => $file,
      'fid' => (int) $file->id(),
      'uri' => $uri,
      'sha256' => $hash,
      'alt_fr' => $altFr,
      'alt_en' => $altEn,
      'alt_nl' => $hasNl ? $altNl : NULL,
    ];
  }

  /**
   * Selects only an already existing FR FID when both #1404 files prove identical.
   *
   * No candidate mutation is allowed; the mapped Article was checked upstream.
   */
  public static function selectIssue1404ExistingFid(array $profile, array $fr, array $en): int {
    $expectedSha = $profile['asset']['sha256'] ?? NULL;
    if (($profile['issue_number'] ?? NULL) !== 1404
      || !is_string($expectedSha)
      || !is_int($fr['fid'] ?? NULL) || $fr['fid'] <= 0
      || !is_int($en['fid'] ?? NULL) || $en['fid'] <= 0
      || $fr['fid'] === $en['fid']
      || ($fr['exists'] ?? NULL) !== TRUE
      || ($en['exists'] ?? NULL) !== TRUE
      || !is_string($fr['sha256'] ?? NULL)
      || !is_string($en['sha256'] ?? NULL)
      || !hash_equals($expectedSha, $fr['sha256'])
      || !hash_equals($expectedSha, $en['sha256'])
      || !is_string($fr['alt'] ?? NULL)
      || !is_string($en['alt'] ?? NULL)
      || !hash_equals($profile['alt']['fr'], $fr['alt'])
      || !hash_equals($profile['alt']['en'], $en['alt'])
    ) {
      throw new RuntimeException('Issue #1404 FID reconciliation evidence is incomplete or ambiguous.');
    }
    return $fr['fid'];
  }

  /**
   * Creates or reuses the deterministic File entity for the exact asset.
   */
  private function materializeFile(array $profile, string $assetPath): FileInterface {
    $directory = self::DESTINATION_DIRECTORY;
    if (!$this->fileSystem->prepareDirectory(
      $directory,
      FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS,
    )) {
      throw new RuntimeException('Governed feature image destination directory is not writable.');
    }

    $destination = $directory . '/' . $profile['asset']['filename'];
    $fileStorage = $this->entityTypeManager->getStorage('file');
    $existing = $fileStorage->loadByProperties(['uri' => $destination]);
    if (count($existing) > 1) {
      throw new RuntimeException('Multiple File entities already use the governed destination URI.');
    }
    if ($existing !== []) {
      $file = reset($existing);
      if (!$file instanceof FileInterface) {
        throw new RuntimeException('Governed destination did not resolve to a File entity.');
      }
      $hash = hash_file('sha256', $file->getFileUri());
      if (!is_string($hash) || !hash_equals($profile['asset']['sha256'], $hash)) {
        throw new RuntimeException('Governed destination already contains different bytes.');
      }
      if ($file->isTemporary()) {
        $file->setPermanent();
        $file->save();
      }
      return $file;
    }
    if (file_exists($destination)) {
      $hash = hash_file('sha256', $destination);
      if (!is_string($hash) || !hash_equals($profile['asset']['sha256'], $hash)) {
        throw new RuntimeException('Governed destination exists without File entity and has different bytes.');
      }
      $file = $fileStorage->create([
        'uri' => $destination,
        'filename' => $profile['asset']['filename'],
        'status' => 1,
        'uid' => self::AUTHOR_UID,
      ]);
      if (!$file instanceof FileInterface) {
        throw new RuntimeException('Could not create File entity for existing governed asset bytes.');
      }
      $file->setPermanent();
      $file->save();
      return $file;
    }

    $bytes = file_get_contents($assetPath);
    if (!is_string($bytes) || $bytes === '') {
      throw new RuntimeException('Could not read trusted feature image bytes.');
    }
    $file = $this->fileRepository->writeData($bytes, $destination, FileExists::Error);
    $file->setPermanent();
    $file->setOwnerId(self::AUTHOR_UID);
    $file->save();
    return $file;
  }

  /**
   * Loads the fixed technical author.
   */
  private function loadAuthor(): UserInterface {
    $author = $this->entityTypeManager->getStorage('user')->load(self::AUTHOR_UID);
    if (!$author instanceof UserInterface || !$author->isActive()) {
      throw new RuntimeException('Required Drupal author uid=1 is missing or blocked.');
    }
    return $author;
  }

  /**
   * Builds bounded node/image evidence.
   *
   * @return array<string, mixed>
   *   Evidence safe for artifact/comment projection.
   */
  private function nodeResult(NodeInterface $node, array $classification): array {
    return [
      'id' => (int) $node->id(),
      'uuid' => $node->uuid(),
      'revision_id' => (int) $node->getRevisionId(),
      'image' => [
        'fid' => $classification['fid'],
        'uri' => $classification['uri'],
        'sha256' => $classification['sha256'],
        'alt_fr' => $classification['alt_fr'],
        'alt_en' => $classification['alt_en'],
        'alt_nl' => $classification['alt_nl'] ?? NULL,
      ],
    ];
  }

  /**
   * Enforces exact object keys.
   */
  private function assertExactKeys(array $value, array $expected, string $label): void {
    $actual = array_keys($value);
    sort($actual);
    sort($expected);
    if ($actual !== $expected) {
      throw new InvalidArgumentException($label . ' keys must be exactly: ' . implode(', ', $expected));
    }
  }

  /**
   * Enforces bounded plain-text ALT values.
   */
  private function assertPlainTextAlt(mixed $value, string $label): void {
    if (!is_string($value)) {
      throw new InvalidArgumentException("$label must be text.");
    }
    $trimmed = trim($value);
    if ($trimmed === '' || mb_strlen($trimmed) > 300) {
      throw new InvalidArgumentException("$label must contain 1 to 300 characters.");
    }
    if (strip_tags($trimmed) !== $trimmed || preg_match('/[\r\n\x00-\x08\x0B\x0C\x0E-\x1F]/u', $trimmed)) {
      throw new InvalidArgumentException("$label must be single-line plain text.");
    }
  }

}

if (!defined('AGENCY_EDITORIAL_FEATURE_IMAGE_LIBRARY_ONLY')) {
  $mode = getenv('AGENCY_EDITORIAL_IMAGE_MODE') ?: '';
  $issueRaw = getenv('AGENCY_EDITORIAL_IMAGE_ISSUE') ?: '';
  $profilePath = getenv('AGENCY_EDITORIAL_IMAGE_PROFILE_PATH') ?: '';
  $assetPath = getenv('AGENCY_EDITORIAL_IMAGE_ASSET_PATH') ?: '';
  $resultPath = getenv('AGENCY_EDITORIAL_IMAGE_RESULT_PATH') ?: '';

  $writeResult = static function (array $result) use ($resultPath): void {
    if ($resultPath === '') {
      throw new RuntimeException('AGENCY_EDITORIAL_IMAGE_RESULT_PATH is required.');
    }
    file_put_contents(
      $resultPath,
      json_encode(
        $result,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
      ) . PHP_EOL,
    );
  };

  try {
    if (!preg_match('/^[1-9][0-9]*$/', $issueRaw)) {
      throw new InvalidArgumentException('AGENCY_EDITORIAL_IMAGE_ISSUE must be positive numeric.');
    }
    if (!in_array($mode, ['inspect', 'dry-run', 'apply'], TRUE)) {
      throw new InvalidArgumentException('Unsupported AGENCY_EDITORIAL_IMAGE_MODE.');
    }
    if ($profilePath === '' || !is_file($profilePath)) {
      throw new RuntimeException('Trusted feature image profile is missing.');
    }
    $config = json_decode((string) file_get_contents($profilePath), TRUE, 16, JSON_THROW_ON_ERROR);
    if (!is_array($config) || ($config['schema_version'] ?? NULL) !== 1 || !is_array($config['profiles'] ?? NULL)) {
      throw new InvalidArgumentException('Trusted feature image profile registry is invalid.');
    }
    $issueNumber = (int) $issueRaw;
    $profile = $config['profiles'][(string) $issueNumber] ?? NULL;
    if (!is_array($profile)) {
      throw new RuntimeException('No trusted feature image profile exists for this issue.');
    }

    $helper = AgencyEditorialFeatureImage::fromContainer(\Drupal::getContainer());
    $result = match ($mode) {
      'inspect' => $helper->inspect($profile, $issueNumber, $assetPath),
      'dry-run' => $helper->dryRun($profile, $issueNumber, $assetPath),
      'apply' => $helper->apply($profile, $issueNumber, $assetPath),
    };
    $writeResult($result);
  }
  catch (Throwable $exception) {
    $writeResult([
      'status' => 'FAIL',
      'verdict' => 'FAIL_CLOSED',
      'mode' => $mode,
      'issue_number' => ctype_digit($issueRaw) ? (int) $issueRaw : NULL,
      'message' => $exception->getMessage(),
    ]);
    exit(1);
  }
}
