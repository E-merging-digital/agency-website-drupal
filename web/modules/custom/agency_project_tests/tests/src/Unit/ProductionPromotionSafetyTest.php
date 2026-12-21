<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_project_tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Protects governed same-artifact production promotion.
 *
 * @group agency_project_tests
 * @group production_promotion
 */
final class ProductionPromotionSafetyTest extends TestCase {

  /**
   * Promotion keeps exact owner GO authority inside the reusable workflow.
   */
  public function testWorkflowRequiresExactHumanGoIdentity(): void {
    $workflow = $this->workflow();

    self::assertStringContainsString('workflow_call:', $workflow);
    self::assertStringNotContainsString('issue_comment:', $workflow);
    self::assertStringNotContainsString('workflow_dispatch:', $workflow);
    self::assertStringNotContainsString("\n  push:\n", $workflow);
    self::assertStringContainsString(
      "github.event.comment.user.login == 'E-merging-digital'",
      $workflow,
    );
    self::assertStringContainsString(
      "github.event.comment.author_association == 'OWNER'",
      $workflow,
    );
    self::assertStringContainsString(
      '/agency-production-promote\\ go\\ sha=',
      $workflow,
    );
    foreach ([
      'artifact=',
      'composer=',
      'build=',
      'preprod=',
      'auth_body_sha',
      'comment_id',
    ] as $required) {
      self::assertStringContainsString($required, $workflow);
    }
  }

  /**
   * Builder and PREPROD provenance must both be terminal and exact.
   */
  public function testWorkflowBindsBuilderAndPreprodProofToCandidate(): void {
    $workflow = $this->workflow();

    foreach ([
      '.github/workflows/build-release-candidate.yml',
      "'.conclusion'",
      "'.head_sha'",
      'agency-release-candidate-${{ steps.auth.outputs.candidate_sha }}',
      '.github/workflows/deploy-preproduction.yml',
      'agency-preproduction-evidence-$CANDIDATE_SHA-$PREPROD_RUN',
      '/attempts/$attempt/jobs?per_page=100',
      '/artifacts?per_page=100&name=$proof_name',
      'Deploy immutable candidate and validate PREPROD',
      'Upload PREPROD evidence',
      '.run_attempt == $attempt',
      '.expired == false',
      '.total_count == ($jobs | length)',
      '.total_count == ($artifacts | length)',
      '$created >= $window[0] and $created <= $window[1]',
      'EVIDENCE_ARTIFACT_ID: ${{ steps.preprod.outputs.evidence_artifact_id }}',
      '/actions/artifacts/{artifact_id}',
      'metadata["workflow_run"]["id"] != int(run_id)',
      'metadata["expired"] is not False',
      'endpoint + "/zip"',
      'hashlib.sha256(payload).hexdigest() != digest',
      'archive.testzip()',
      'parts in entries',
      'stat.S_IFREG',
      'proof.mkdir()',
      'target.open("xb")',
      'expected_artifact_sha256=$ARTIFACT_SHA',
      'composer_lock_sha256=$COMPOSER_SHA',
      'governed_content=PASS',
      'side_effects=PASS',
      'basic_auth_credentials=PASS',
      'http_smoke=PASS',
      "'.visual_desktop'",
      "'.visual_mobile'",
    ] as $required) {
      self::assertStringContainsString($required, $workflow);
    }
  }

  /**
   * Functional staleness fails closed during the #812 tooling cutover.
   */
  public function testWorkflowRejectsFunctionalChangesAfterCandidateBaseline(): void {
    $workflow = $this->workflow();

    self::assertStringContainsString('git merge-base', $workflow);
    self::assertStringContainsString('git diff --name-only', $workflow);
    self::assertStringContainsString(
      'Candidate is stale: live main changed functional path',
      $workflow,
    );
    foreach ([
      '.github/workflows/promote-production.yml',
      '.github/workflows/deploy-production.yml',
      'scripts/production-promotion/*',
      'docs/operations/preproduction.md',
    ] as $allowedCutoverPath) {
      self::assertStringContainsString($allowedCutoverPath, $workflow);
    }
  }

  /**
   * Same-artifact production scripts may never rebuild the candidate.
   */
  public function testPromotionScriptsContainNoRebuildPath(): void {
    foreach ([
      'scripts/production-promotion/promote-candidate.sh',
      'scripts/production-promotion/launch-promotion.sh',
      'scripts/production-promotion/inspect-promotion.sh',
    ] as $path) {
      $script = $this->script($path);
      self::assertStringNotContainsString('git clone', $script);
      self::assertStringNotContainsString('composer install', $script);
      self::assertStringNotContainsString('git pull', $script);
    }
  }

  /**
   * The server re-verifies payload identity and writes an anti-replay receipt.
   */
  public function testServerPromotionVerifiesIdentityAndPreventsReplay(): void {
    $script = $this->script('scripts/production-promotion/promote-candidate.sh');

    foreach ([
      'EXPECTED_SHA="${1:-}"',
      'EXPECTED_ARTIFACT_SHA256="${2:-}"',
      'EXPECTED_COMPOSER_LOCK_SHA256="${3:-}"',
      'AUTH_COMMENT_ID="${4:-}"',
      'AUTH_BODY_SHA256="${5:-}"',
      'candidate.json SHA mismatch.',
      'candidate.json artifact digest mismatch.',
      'candidate.json Composer lock digest mismatch.',
      'Extracted composer.lock digest mismatch.',
      'This exact candidate artifact already has a successful production promotion receipt.',
      'rollback_boundary=PREVIOUS_RELEASE_PLUS_DB_BACKUP',
      'authorization_comment_id=',
      'authorization_body_sha256=',
      'mv -f "$receipt_tmp" "$RECEIPT"',
    ] as $required) {
      self::assertStringContainsString($required, $script);
    }
  }

  /**
   * Both production paths fail closed without the canonical config payload.
   */
  public function testProductionReleaseRequiresCanonicalConfigSyncBeforeSwitch(): void {
    foreach ([
      'scripts/deploy-production.sh',
      'scripts/production-promotion/promote-candidate.sh',
    ] as $path) {
      $script = $this->script($path);

      self::assertStringContainsString(
        '"$NEW_RELEASE/config/sync"',
        $script,
        $path,
      );
      self::assertStringContainsString(
        "find \"\$NEW_RELEASE/config/sync\" -maxdepth 1 -type f -name '*.yml' -print -quit",
        $script,
        $path,
      );
      self::assertStringContainsString(
        'Canonical config/sync payload is present before release activation.',
        $script,
        $path,
      );

      $configSync = strpos(
        $script,
        'Canonical config/sync payload is present before release activation.',
      );
      $switch = strpos($script, 'ln -sfn "$NEW_RELEASE" "$CURRENT_LINK"');

      self::assertIsInt($configSync, $path);
      self::assertIsInt($switch, $path);
      self::assertTrue($configSync < $switch, $path);
    }
  }

  /**
   * Both production paths normalize canonical config permissions before switch.
   */
  public function testProductionConfigPermissionsAreNormalizedBeforeSwitch(): void {
    foreach ([
      'scripts/deploy-production.sh',
      'scripts/production-promotion/promote-candidate.sh',
    ] as $path) {
      $script = $this->script($path);
      $directoryNormalization =
        'find "$NEW_RELEASE/vendor" "$NEW_RELEASE/web" "$NEW_RELEASE/config" -xdev -type d -exec chmod a+rx {} +';
      $fileNormalization =
        'find "$NEW_RELEASE/vendor" "$NEW_RELEASE/web" "$NEW_RELEASE/config" -xdev -type f -exec chmod a+r {} +';

      self::assertStringContainsString($directoryNormalization, $script, $path);
      self::assertStringContainsString($fileNormalization, $script, $path);
      self::assertStringNotContainsString('$NEW_RELEASE/web/config', $script, $path);

      $configGuard = strpos(
        $script,
        'Canonical config/sync payload is present before release activation.',
      );
      $switch = strpos($script, 'ln -sfn "$NEW_RELEASE" "$CURRENT_LINK"');

      self::assertIsInt($configGuard, $path);
      self::assertIsInt($switch, $path);

      if ($path === 'scripts/deploy-production.sh') {
        $normalization = strpos(
          $script,
          "normalize_runtime_permissions
",
          $configGuard,
        );
        self::assertIsInt($normalization, $path);
        self::assertTrue($configGuard < $normalization, $path);
        self::assertTrue($normalization < $switch, $path);
      }
      else {
        $normalizeDirectories = strpos(
          $script,
          $directoryNormalization,
          $configGuard,
        );
        $normalizeFiles = strpos(
          $script,
          $fileNormalization,
          $configGuard,
        );
        self::assertIsInt($normalizeDirectories, $path);
        self::assertIsInt($normalizeFiles, $path);
        self::assertTrue($configGuard < $normalizeDirectories, $path);
        self::assertTrue($normalizeDirectories < $normalizeFiles, $path);
        self::assertTrue($normalizeFiles < $switch, $path);
      }
    }
  }

  /**
   * Production operational invariants remain part of same-artifact activation.
   */
  public function testServerPromotionPreservesOperationalSequence(): void {
    $script = $this->script('scripts/production-promotion/promote-candidate.sh');

    foreach ([
      'vendor/bin/drush sql:dump --gzip',
      'system.maintenance_mode 1',
      'ln -sfn "$NEW_RELEASE" "$CURRENT_LINK"',
      '"$CURRENT_LINK/vendor/bin/drush" updb -y',
      '"$CURRENT_LINK/vendor/bin/drush" cim -y',
      'config/splits/production',
      'emerging:governed-content:validate',
      'emerging:governed-content --all --dry-run',
      'emerging:governed-content --all',
      '"$CURRENT_LINK/vendor/bin/drush" cr',
      'system.maintenance_mode 0',
      'No automatic database rollback is attempted after schema/config mutation.',
    ] as $required) {
      self::assertStringContainsString($required, $script);
    }
  }

  /**
   * Both production activation paths reconcile after CIM and before split.
   */
  public function testProductionDeploymentsReconcileSpecialLanguagesAfterCim(): void {
    foreach ([
      'scripts/deploy-production.sh',
      'scripts/production-promotion/promote-candidate.sh',
    ] as $path) {
      $script = $this->script($path);

      foreach ([
        'SPECIAL_LANGUAGE_RECONCILER="$CURRENT_LINK/scripts/runner/reconcile-config-language-special-entities-1318.php"',
        'AGENCY_CONFIG_LANGUAGE_SPECIAL_RECONCILE=1',
        '"$CURRENT_LINK/vendor/bin/drush" php:script "$SPECIAL_LANGUAGE_RECONCILER"',
        "config_language_special_reconcile='PASS'",
        'config_language_special_reconcile=',
      ] as $required) {
        self::assertStringContainsString($required, $script, $path . ': ' . $required);
      }

      $cim = strpos($script, '"$CURRENT_LINK/vendor/bin/drush" cim -y');
      $reconcile = strpos(
        $script,
        'AGENCY_CONFIG_LANGUAGE_SPECIAL_RECONCILE=1',
      );
      $split = strpos($script, 'config/splits/production');

      self::assertNotFalse($cim, $path);
      self::assertNotFalse($reconcile, $path);
      self::assertNotFalse($split, $path);
      self::assertTrue($cim < $reconcile, $path);
      self::assertTrue($reconcile < $split, $path);

      self::assertSame(
        1,
        substr_count(
          $script,
          '"$CURRENT_LINK/vendor/bin/drush" php:script "$SPECIAL_LANGUAGE_RECONCILER"',
        ),
        $path,
      );
      self::assertStringContainsString('set -Eeuo pipefail', $script, $path);
      self::assertStringNotContainsString(
        'php:script "$SPECIAL_LANGUAGE_RECONCILER" ||',
        $script,
        $path,
      );
    }
  }

  /**
   * Issue #990 accepts the non-executable #983 helper before activation.
   */
  public function testPromotionConvergesConfigSyncFromExactCandidateBeforeActivation(): void {
    $promotion = $this->script('scripts/production-promotion/promote-candidate.sh');
    $legacyDeploy = $this->script('scripts/deploy-production.sh');
    $root = dirname(DRUPAL_ROOT);
    $helperPath = $root . '/scripts/production-settings/converge-config-sync-directory.sh';

    $this->assertReadableNonExecutableFile($helperPath);

    foreach ([
      'SETTINGS_FILE="$SHARED_DIR/settings/settings.php"',
      'CONFIG_SYNC_CONVERGER="$NEW_RELEASE/scripts/production-settings/converge-config-sync-directory.sh"',
      '[[ -f "$CONFIG_SYNC_CONVERGER" && -r "$CONFIG_SYNC_CONVERGER" ]]',
      'Exact candidate config sync converger is unavailable or unreadable.',
      'bash -n "$CONFIG_SYNC_CONVERGER"',
      'bash "$CONFIG_SYNC_CONVERGER" "$SETTINGS_FILE"',
    ] as $required) {
      self::assertStringContainsString($required, $promotion);
    }

    self::assertStringNotContainsString('-x "$CONFIG_SYNC_CONVERGER"', $promotion);
    self::assertDoesNotMatchRegularExpression(
      '~^"\$CONFIG_SYNC_CONVERGER" "\$SETTINGS_FILE"$~m',
      $promotion,
    );
    self::assertStringNotContainsString(
      '$ACTIVE_RELEASE/scripts/production-settings/converge-config-sync-directory.sh',
      $promotion,
    );

    $preflight = strpos($promotion, 'Preflight active production Drupal and database.');
    $helper = strpos($promotion, 'CONFIG_SYNC_CONVERGER="$NEW_RELEASE/scripts/production-settings/converge-config-sync-directory.sh"');
    $syntax = strpos($promotion, 'bash -n "$CONFIG_SYNC_CONVERGER"');
    $convergence = strpos($promotion, 'bash "$CONFIG_SYNC_CONVERGER" "$SETTINGS_FILE"');
    $backup = strpos($promotion, 'vendor/bin/drush sql:dump --gzip');
    $maintenance = strpos($promotion, 'system.maintenance_mode 1');
    $newReleaseBootstrap = strpos($promotion, '(cd "$NEW_RELEASE" && vendor/bin/drush status --fields=bootstrap >/dev/null)');
    $switch = strpos($promotion, 'ln -sfn "$NEW_RELEASE" "$CURRENT_LINK"');

    foreach ([
      $preflight,
      $helper,
      $syntax,
      $convergence,
      $backup,
      $maintenance,
      $newReleaseBootstrap,
      $switch,
    ] as $position) {
      self::assertIsInt($position);
    }

    self::assertTrue($preflight < $helper);
    self::assertTrue($helper < $syntax);
    self::assertTrue($syntax < $convergence);
    self::assertTrue($convergence < $backup);
    self::assertTrue($backup < $maintenance);
    self::assertTrue($maintenance < $newReleaseBootstrap);
    self::assertTrue($newReleaseBootstrap < $switch);

    self::assertStringContainsString('set -Eeuo pipefail', $promotion);
    self::assertMatchesRegularExpression(
      '~^bash "\$CONFIG_SYNC_CONVERGER" "\$SETTINGS_FILE"$~m',
      $promotion,
    );
    self::assertStringNotContainsString(
      'bash "$CONFIG_SYNC_CONVERGER" "$SETTINGS_FILE" ||',
      $promotion,
    );
    self::assertStringNotContainsString('preg_replace(', $promotion);

    self::assertStringContainsString(
      'PRODUCTION_SETTINGS_CONVERGER="$NEW_RELEASE/scripts/production-settings/converge-config-sync-directory.sh"',
      $legacyDeploy,
    );
    self::assertStringContainsString(
      'bash "$PRODUCTION_SETTINGS_CONVERGER" "$PRODUCTION_SETTINGS_FILE"',
      $legacyDeploy,
    );
  }

  /**
   * Helper permissions accept group write while rejecting execute bits.
   */
  public function testHelperPermissionInvariantIsIndependentOfUmask(): void {
    $path = tempnam(sys_get_temp_dir(), 'agency-promotion-permissions-');
    if ($path === FALSE) {
      self::fail('Unable to create temporary permission fixture.');
    }

    try {
      self::assertTrue(chmod($path, 0664));
      clearstatcache(TRUE, $path);
      self::assertSame(0664, ((int) fileperms($path)) & 0777);
      $this->assertReadableNonExecutableFile($path);

      self::assertTrue(chmod($path, 0764));
      clearstatcache(TRUE, $path);
      self::assertNotSame(0, ((int) fileperms($path)) & 0111);
      self::assertTrue(is_executable($path));
    }
    finally {
      clearstatcache(TRUE, $path);
      if (file_exists($path)) {
        unlink($path);
      }
    }
  }

  /**
   * Detached worker shares the same server lock as the emergency lane.
   */
  public function testPromotionWorkerIsDetachedLockedAndIdentityBound(): void {
    $launcher = $this->script('scripts/production-promotion/launch-promotion.sh');
    $inspector = $this->script('scripts/production-promotion/inspect-promotion.sh');

    foreach ([
      'LOCK_FILE="/var/www/agency/shared/deploy.lock"',
      'flock -n 9',
      'write_result LOCKED 75',
      'nohup setsid --wait',
      'expected_artifact_sha256=',
      'expected_composer_lock_sha256=',
      'authorization_comment_id=',
      'authorization_body_sha256=',
    ] as $required) {
      self::assertStringContainsString($required, $launcher);
    }

    foreach ([
      'result_artifact_mismatch',
      'result_composer_mismatch',
      'result_authorization_comment_mismatch',
      'result_authorization_digest_mismatch',
      'worker_exited_without_result',
      'worker_pid_reused',
    ] as $required) {
      self::assertStringContainsString($required, $inspector);
    }

    foreach (['drush ', 'composer ', 'git clone', 'sudo ', 'systemctl '] as $forbidden) {
      self::assertStringNotContainsString($forbidden, $inspector);
    }
  }

  /**
   * Post-deploy health, smoke and browser evidence are mandatory.
   */
  public function testWorkflowRequiresTerminalProductionEvidence(): void {
    $workflow = $this->workflow();

    foreach ([
      'Validate production health and canonical smoke',
      'for endpoint in live ready; do',
      '"$PROD_URL/health/$endpoint"',
      '/fr/blog',
      'monitoring_signal=PASS',
      'Run production Playwright desktop and mobile proof',
      'artifacts/browser-validation/result.json',
      'Publish non-sensitive production promotion receipt',
      'previous release + pre-promotion DB backup',
    ] as $required) {
      self::assertStringContainsString($required, $workflow);
    }
  }

  /**
   * Asserts that a helper is readable and has no execute bits.
   */
  private function assertReadableNonExecutableFile(string $path): void {
    self::assertFileExists($path);
    self::assertTrue(is_file($path));
    self::assertTrue(is_readable($path));
    self::assertFalse(is_executable($path));
    self::assertSame(0, ((int) fileperms($path)) & 0111);
  }

  /**
   * Returns and validates the governed promotion workflow.
   */
  private function workflow(): string {
    $root = dirname(DRUPAL_ROOT);
    $path = $root . '/.github/workflows/promote-production.yml';

    self::assertFileExists($path);
    self::assertIsArray(Yaml::parseFile($path));

    return (string) file_get_contents($path);
  }

  /**
   * Returns a repository-owned promotion script.
   */
  private function script(string $relativePath): string {
    $root = dirname(DRUPAL_ROOT);
    $path = $root . '/' . $relativePath;
    self::assertFileExists($path);

    return (string) file_get_contents($path);
  }

}
