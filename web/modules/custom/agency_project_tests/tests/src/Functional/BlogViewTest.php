<?php

declare(strict_types=1);

namespace Drupal\Tests\agency_project_tests\Functional;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\File\FileExists;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\BrowserTestBase;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Yaml\Yaml;

/**
 * Verifies the public Blog view contract.
 *
 * @group agency_project_tests
 * @group blog
 */
#[RunTestsInSeparateProcesses]
#[Group('blog')]
final class BlogViewTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected $profile = 'standard';

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Verifies published filtering, ordering and pagination on /blog.
   */
  public function testBlogListsPublishedArticlesWithPager(): void {
    NodeType::create([
      'type' => 'article',
      'name' => 'Article',
      'new_revision' => TRUE,
      'display_submitted' => TRUE,
    ])->save();

    $definition = Yaml::parseFile(DRUPAL_ROOT . '/../config/sync/views.view.blog.yml');
    if (!is_array($definition)) {
      throw new \RuntimeException('The Blog view configuration must be a YAML mapping.');
    }

    unset($definition['uuid']);
    View::create($definition)->save();
    \Drupal::service('router.builder')->rebuild();

    Node::create([
      'type' => 'article',
      'title' => 'Oldest published article',
      'status' => 1,
      'created' => 1000,
    ])->save();

    for ($index = 2; $index <= 10; $index++) {
      Node::create([
        'type' => 'article',
        'title' => sprintf('Published article %02d', $index),
        'status' => 1,
        'created' => 1000 + $index,
      ])->save();
    }

    Node::create([
      'type' => 'article',
      'title' => 'Draft article must stay hidden',
      'status' => 0,
      'created' => 2000,
    ])->save();

    $this->drupalGet('/blog');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '.view-blog');
    $this->assertSession()->pageTextContains('Published article 10');
    $this->assertSession()->pageTextNotContains('Oldest published article');
    $this->assertSession()->pageTextNotContains('Draft article must stay hidden');
    $this->assertSession()->elementExists('css', '.pager');

    $this->drupalGet('/blog', ['query' => ['page' => 1]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Oldest published article');
    $this->assertSession()->pageTextNotContains('Draft article must stay hidden');
  }

  /**
   * Renders the same native image inline in three languages and in the listing.
   */
  public function testChroniqueImagePlacement(): void {
    $this->container->get('module_installer')->install([
      'language',
      'content_translation',
      'image',
      'text',
      'text_with_summary',
      'block',
    ]);
    $this->container = \Drupal::getContainer();
    $this->container->get('theme_installer')->install(['emerging_digital']);
    $this->config('system.theme')->set('default', 'emerging_digital')->save();
    // The test installation does not import Agency's Article configuration.
    NodeType::create([
      'type' => 'article',
      'name' => 'Article',
      'new_revision' => TRUE,
    ])->save();

    foreach (['fr', 'nl', 'en'] as $langcode) {
      if (!ConfigurableLanguage::load($langcode)) {
        ConfigurableLanguage::createFromLangcode($langcode)->save();
      }
    }
    $this->config('language.negotiation')
      ->set('url.source', 'path_prefix')
      ->set('url.prefixes', ['fr' => 'fr', 'nl' => 'nl', 'en' => 'en'])
      ->save();
    $this->config('language.types')
      ->set('all', ['language_interface', 'language_content', 'language_url'])
      ->set('configurable', ['language_interface', 'language_content'])
      ->set('negotiation.language_interface.enabled', ['language-url' => -8, 'language-selected' => -6])
      ->set('negotiation.language_content.enabled', ['language-url' => -8, 'language-selected' => 12])
      ->set('negotiation.language_url.enabled', ['language-url' => -8])
      ->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);

    if (!FieldStorageConfig::loadByName('node', 'body')) {
      FieldStorageConfig::create([
        'field_name' => 'body',
        'entity_type' => 'node',
        'type' => 'text_with_summary',
        'cardinality' => 1,
      ])->save();
    }
    FieldConfig::create([
      'field_name' => 'body',
      'entity_type' => 'node',
      'bundle' => 'article',
      'label' => 'Body',
      'translatable' => TRUE,
    ])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_feature_image',
      'entity_type' => 'node',
      'type' => 'image',
      'cardinality' => 1,
      'translatable' => TRUE,
      'settings' => ['uri_scheme' => 'public'],
    ])->save();
    $featureDefinition = Yaml::parseFile(DRUPAL_ROOT . '/../config/sync/field.field.node.article.field_feature_image.yml');
    unset($featureDefinition['uuid']);
    self::assertSame('file', $featureDefinition['third_party_settings']['content_translation']['translation_sync']['file']);
    FieldConfig::create($featureDefinition)->save();
    FieldStorageConfig::create([
      'field_name' => 'field_chronique_dialogue_image',
      'entity_type' => 'node',
      'type' => 'image',
      'cardinality' => 1,
      'translatable' => TRUE,
      'settings' => ['uri_scheme' => 'public'],
    ])->save();
    $dialogueDefinition = Yaml::parseFile(DRUPAL_ROOT . '/../config/sync/field.field.node.article.field_chronique_dialogue_image.yml');
    unset($dialogueDefinition['uuid']);
    self::assertSame('file', $dialogueDefinition['third_party_settings']['content_translation']['translation_sync']['file']);
    FieldConfig::create($dialogueDefinition)->save();
    foreach (['default', 'teaser'] as $mode) {
      $display = EntityViewDisplay::load("node.article.$mode") ?? EntityViewDisplay::create([
        'targetEntityType' => 'node',
        'bundle' => 'article',
        'mode' => $mode,
        'status' => TRUE,
      ]);
      $display->setStatus(TRUE);
      $display->setComponent('body', [
        'type' => $mode === 'teaser' ? 'text_summary_or_trimmed' : 'text_default',
        'label' => 'hidden',
      ]);
      if ($mode === 'default') {
        $display->setComponent('field_chronique_dialogue_image', [
          'type' => 'image',
          'label' => 'hidden',
          'settings' => ['image_style' => '', 'image_link' => ''],
        ]);
      }
      $display->setComponent('field_feature_image', [
        'type' => 'image',
        'label' => 'hidden',
        'settings' => ['image_style' => '', 'image_link' => ''],
      ])->save();
    }
    // Exercise the real basic_html allowlist, including Drupal's heading IDs.
    $format = FilterFormat::load('basic_html') ?? FilterFormat::create([
      'format' => 'basic_html',
      'name' => 'Basic HTML',
    ]);
    $definition = Yaml::parseFile(DRUPAL_ROOT . '/../config/sync/filter.format.basic_html.yml');
    $format->setFilterConfig('filter_html', $definition['filters']['filter_html'])->save();

    $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl1cdoAAAAASUVORK5CYII=', TRUE);
    self::assertIsString($bytes);
    $file = $this->container->get('file.repository')->writeData($bytes, 'public://chronique-test.png', FileExists::Replace);
    $file->setPermanent();
    $file->save();

    $image = ['target_id' => $file->id(), 'alt' => 'Illustration FR'];
    $node = Node::create([
      'type' => 'article',
      'langcode' => 'fr',
      'title' => 'Chronique FR',
      'status' => 1,
      'body' => [
        'value' => '<p>Intro FR</p><p><em>Caption FR</em></p>' .
          '<h3 id="agency-feature-image">Transcript FR</h3><p>Dialogue FR</p>',
        'format' => 'basic_html',
      ],
      'field_feature_image' => $image,
    ]);
    foreach (['nl', 'en'] as $langcode) {
      $label = strtoupper($langcode);
      $node->addTranslation($langcode, [
        'title' => "Chronique $label",
        'status' => 1,
        'body' => [
          'value' => "<p>Intro $label</p><p><em>Caption $label</em></p>" .
            "<h3 id=\"agency-feature-image\">Transcript $label</h3><p>Dialogue $label</p>",
          'format' => 'basic_html',
        ],
        'field_feature_image' => ['target_id' => $file->id(), 'alt' => "Illustration $label"],
      ]);
    }
    $node->save();
    $historical = Node::create([
      'type' => 'article',
      'langcode' => 'fr',
      'title' => 'Historical article',
      'status' => 1,
      'body' => ['value' => '<p>Historical body</p>', 'format' => 'basic_html'],
      'field_feature_image' => $image,
    ]);
    $historical->save();
    $view = Yaml::parseFile(DRUPAL_ROOT . '/../config/sync/views.view.blog.yml');
    unset($view['uuid']);
    View::create($view)->save();
    drupal_flush_all_caches();

    foreach (['fr', 'nl', 'en'] as $langcode) {
      $label = strtoupper($langcode);
      $this->getSession()->visit($this->baseUrl . "/$langcode/node/" . $node->id());
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementsCount('css', '.ed-article figure.ed-article__media', 1);
      $figure = $this->assertSession()->elementExists('css', '.ed-article__body p + figure.ed-article__media');
      $rendered_image = $figure->find('css', 'img');
      self::assertNotNull($rendered_image);
      self::assertSame("Illustration $label", $rendered_image->getAttribute('alt'));
      $caption = $figure->find('css', 'figcaption');
      self::assertNotNull($caption);
      self::assertSame("Caption $label", $caption->getText());
      $this->assertSession()->elementExists('css', '.ed-article__body figure + h3#agency-feature-image + p');
      $this->assertSession()->pageTextContains("Dialogue $label");
      $this->getSession()->visit($this->baseUrl . "/$langcode/blog");
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->pageTextContains("Chronique $label");
      $this->assertSession()->elementExists('css', '.view-blog .ed-blog-card__media img[alt="Illustration ' . $label . '"]');
      $this->assertSession()->elementNotExists('css', '.view-blog #agency-feature-image');
    }

    // Once each translation gets a native second image, only this Article
    // switches to hero-at-top + localized dialogue inside the same body.
    $featureIds = [];
    $dialogueIds = [];
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    foreach (['fr', 'nl', 'en'] as $langcode) {
      $label = strtoupper($langcode);
      $featureFile = $this->container->get('file.repository')->writeData(
        $bytes, "public://chronique-feature-$langcode.png", FileExists::Replace
      );
      $featureFile->setPermanent();
      $featureFile->save();
      $featureIds[$langcode] = (int) $featureFile->id();
      $dialogueFile = $this->container->get('file.repository')->writeData(
        $bytes, "public://chronique-dialogue-$langcode.png", FileExists::Replace
      );
      $dialogueFile->setPermanent();
      $dialogueFile->save();
      $dialogueIds[$langcode] = (int) $dialogueFile->id();
      $storage->resetCache([$node->id()]);
      $node = $storage->load($node->id());
      $translation = $node->getTranslation($langcode);
      $translation->set('field_feature_image', [
        'target_id' => $featureFile->id(),
        'alt' => "Illustration $label",
      ]);
      $translation->set('field_chronique_dialogue_image', [
        'target_id' => $dialogueFile->id(),
        'alt' => "Dialogue $label",
      ]);
      $translation->save();
    }
    self::assertCount(3, array_unique($featureIds));
    self::assertCount(3, array_unique($dialogueIds));
    self::assertCount(6, array_unique(array_merge(array_values($featureIds), array_values($dialogueIds))));
    $storage->resetCache([$node->id()]);
    $node = $storage->load($node->id());
    foreach ($dialogueIds as $langcode => $fid) {
      $translation = $node->getTranslation($langcode);
      $feature = $translation->get('field_feature_image');
      self::assertSame($featureIds[$langcode], (int) $feature->target_id);
      self::assertSame('Illustration ' . strtoupper($langcode), $feature->alt);
      $image = $translation->get('field_chronique_dialogue_image');
      self::assertSame($fid, (int) $image->target_id);
      self::assertSame('Dialogue ' . strtoupper($langcode), $image->alt);
    }
    drupal_flush_all_caches();
    foreach (['fr', 'nl', 'en'] as $langcode) {
      $label = strtoupper($langcode);
      $this->getSession()->visit($this->baseUrl . "/$langcode/node/" . $node->id());
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->elementsCount('css', '.ed-article figure.ed-article__media', 2);
      $this->assertSession()->elementExists('css', '.ed-article__shell > figure.ed-article__media img[alt="Illustration ' . $label . '"]');
      $this->assertSession()->elementExists('css', '.ed-article__body figure.ed-article__media img[alt="Dialogue ' . $label . '"]');
      $this->assertSession()->elementExists('css', '.ed-article__body figure + h3#agency-feature-image + p');
      $this->getSession()->visit($this->baseUrl . "/$langcode/blog");
      $this->assertSession()->elementExists('css', '.view-blog .ed-blog-card__media img[alt="Illustration ' . $label . '"]');
      $this->assertSession()->elementNotExists('css', '.view-blog img[alt="Dialogue ' . $label . '"]');
    }

    $this->getSession()->visit($this->baseUrl . '/fr/node/' . $historical->id());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '.ed-article__shell > figure.ed-article__media + .ed-article__body');
    $this->assertSession()->elementNotExists('css', '.ed-article__body figure');
  }

}
