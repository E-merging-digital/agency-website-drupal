<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_project_tests\Functional;

use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Smoke test de la homepage.
 *
 * @group agency_project_tests
 * @group homepage_smoke
 */
#[RunTestsInSeparateProcesses]
#[Group('homepage_smoke')]
final class HomepageRenderTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $profile = 'standard';

  /**
   * Vérifie que la homepage se charge sans erreur runtime.
   */
  public function testHomepageLoads(): void {
    // Standard 11.5 defaults to the administrative welcome page.
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $page = Node::create(['type' => 'page', 'title' => 'Homepage', 'status' => 1]);
    $page->save();
    $this->config('system.site')->set('page.front', '/node/' . $page->id())->save();

    $this->drupalGet('<front>');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('The website encountered an unexpected error.');
  }

}
