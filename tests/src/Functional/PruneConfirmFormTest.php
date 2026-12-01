<?php

declare(strict_types=1);

namespace Drupal\Tests\lark\Functional;

use Drupal\Component\Serialization\Yaml;
use Drupal\lark\Entity\LarkSource;
use Drupal\lark\Form\LarkSourcePruneConfirmForm;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the prune confirmation form.
 *
 * The source holds a root page with a page only it depends on and a page it
 * shares with another root.
 */
#[CoversClass(LarkSourcePruneConfirmForm::class)]
#[Group('lark')]
#[RunTestsInSeparateProcesses]
class PruneConfirmFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['lark', 'node', 'user'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The absolute path of the export directory.
   *
   * @var string
   */
  protected string $exportDir;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalCreateContentType(['type' => 'page', 'name' => 'Basic page']);

    $this->exportDir = sys_get_temp_dir() . '/lark-test-prune-form-' . uniqid();
    LarkSource::create(['id' => 'test_source', 'label' => 'Test Source', 'directory' => $this->exportDir])->save();
    $this->writeExport('uuid-root', 'Root page', ['uuid-own' => 'node', 'uuid-shared' => 'node']);
    $this->writeExport('uuid-own', 'Own page');
    $this->writeExport('uuid-shared', 'Shared page');
    // A title with characters that must be escaped once, not twice.
    $this->writeExport('uuid-other', "Other & another's page", ['uuid-shared' => 'node']);

    $this->drupalLogin($this->drupalCreateUser([
      'lark administer configuration',
      'access administration pages',
    ]));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->exportDir) && is_dir($this->exportDir)) {
      $this->container->get('file_system')->deleteRecursive($this->exportDir);
    }
    parent::tearDown();
  }

  /**
   * Tests pruning an export that shares a dependency with another export.
   */
  public function testRemovedAndKeptAreListedThenPruned(): void {
    $this->drupalGet('/admin/config/lark/source/test_source/prune/uuid-root/confirm');
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Are you sure you want to delete "Root page" and its dependencies');

    $removed = $assert->elementExists('css', '.lark-prune-removed');
    $this->assertStringContainsString('Will be removed (2 files)', $removed->getText());
    $this->assertStringContainsString('Root page', $removed->getText());
    $this->assertStringContainsString('Own page', $removed->getText());
    $this->assertStringContainsString('node/page/uuid-own.yml', $removed->getText());
    $this->assertCount(1, $removed->findAll('css', '.lark-prune-item__branch'));
    $assert->elementNotExists('css', '.lark-prune-removed .indentation');
    $this->assertStringNotContainsString('Shared page', $removed->getText());

    $kept = $assert->elementExists('css', '.lark-prune-kept');
    $this->assertStringContainsString('Kept, still needed by another export (1 export)', $kept->getText());
    $this->assertStringContainsString('Shared page', $kept->getText());
    $this->assertStringContainsString('Blocked from pruning. Needed by', $kept->getText());
    $this->assertStringContainsString("node: Other & another's page (uuid-other)", $kept->getText());

    $assert->pageTextContains("The files are deleted from the source's directory, and this can't be undone. Content on this site is not changed.");
    $assert->buttonNotExists('Confirm');
    $this->submitForm([], 'Remove 2 files');

    $assert->pageTextContains('Removed 2 exports.');
    $this->assertFileDoesNotExist($this->exportDir . '/node/page/uuid-root.yml');
    $this->assertFileDoesNotExist($this->exportDir . '/node/page/uuid-own.yml');
    $this->assertFileExists($this->exportDir . '/node/page/uuid-shared.yml');
    $this->assertFileExists($this->exportDir . '/node/page/uuid-other.yml');
  }

  /**
   * Tests that an export another export needs can't be confirmed.
   */
  public function testNeededExportCannotBePruned(): void {
    $this->drupalGet('/admin/config/lark/source/test_source/prune/uuid-shared/confirm');
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);

    $assert->pageTextContains('"Shared page" can\'t be removed from the source "Test Source"');
    $assert->pageTextNotContains('Are you sure');
    $assert->pageTextContains("This export can't be removed, because these exports still need it:");
    $assert->pageTextContains('node: Root page (uuid-root)');
    $assert->pageTextContains("node: Other & another's page (uuid-other)");
    $assert->responseNotContains('&amp;amp;');
    $assert->responseNotContains('&amp;#039;');
    $assert->elementNotExists('css', '.lark-prune-removed');
    $assert->elementExists('css', '.lark-prune-kept');
    $assert->elementNotExists('css', '#edit-submit');
    $assert->pageTextNotContains("can't be undone");
    $assert->linkExists('Cancel');
    $this->assertCount(4, glob($this->exportDir . '/node/page/*.yml'));
  }

  /**
   * Tests pruning the whole source.
   */
  public function testPruneAllListsEveryExportUnderItsRoot(): void {
    $this->drupalGet('/admin/config/lark/source/test_source/prune/all/confirm');
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);

    $removed = $assert->elementExists('css', '.lark-prune-removed');
    foreach (['Root page', 'Own page', "Other & another's page", 'Shared page', 'Shared page (also listed above)'] as $text) {
      $this->assertStringContainsString($text, $removed->getText());
    }
    $assert->elementNotExists('css', '.lark-prune-kept');

    // The shared page is listed twice and counted once.
    $this->assertStringContainsString('Will be removed (4 files)', $removed->getText());
    $this->submitForm([], 'Remove 4 files');

    $this->assertCount(0, glob($this->exportDir . '/node/page/*.yml'));
  }

  /**
   * Writes a page's export file.
   *
   * @param string $uuid
   *   The export's UUID.
   * @param string $title
   *   The page's title.
   * @param array $depends
   *   Dependencies, keyed by UUID.
   */
  protected function writeExport(string $uuid, string $title, array $depends = []): void {
    $filepath = $this->exportDir . '/node/page/' . $uuid . '.yml';
    if (!is_dir(dirname($filepath))) {
      mkdir(dirname($filepath), 0777, TRUE);
    }
    file_put_contents($filepath, Yaml::encode([
      '_meta' => [
        'entity_type' => 'node',
        'bundle' => 'page',
        'uuid' => $uuid,
        'default_langcode' => 'en',
        'depends' => $depends,
      ],
      'default' => [
        'type' => [['target_id' => 'page']],
        'title' => [['value' => $title]],
      ],
    ]));
  }

}
