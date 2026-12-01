<?php

namespace Drupal\Tests\lark\Kernel\Service;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\lark\Entity\LarkSource;
use Drupal\lark\Plugin\Lark\FieldTypeHandler\LinkHandler;
use Drupal\lark\Service\ExporterInterface;
use Drupal\lark\Service\Importer;
use Drupal\lark\Service\ImporterInterface;
use Drupal\lark\Service\Utility\EntityUtility;
use Drupal\link\LinkItemInterface;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\system\Entity\Menu;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests links whose targets are imported after the entity holding them.
 *
 * Entity IDs are assigned in save order, so a host with a lower ID than its
 * target is evidence that the host was saved first.
 */
#[CoversClass(Importer::class)]
#[CoversClass(LinkHandler::class)]
#[Group('lark')]
#[RunTestsInSeparateProcesses]
class DeferredLinkImportTest extends KernelTestBase {

  /**
   * UUIDs that sort in the order their names suggest.
   */
  protected const string UUID_FIRST = '11111111-0000-4000-8000-000000000001';
  protected const string UUID_SECOND = '99999999-0000-4000-8000-000000000002';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'lark', 'node', 'user', 'system', 'field', 'text', 'filter', 'link',
    'menu_link_content', 'path_alias', 'language', 'content_translation',
  ];

  /**
   * Absolute paths of the temporary source directories, keyed by source ID.
   *
   * @var string[]
   */
  protected array $sourceDirs = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('menu_link_content');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('lark_source');
    $this->installEntitySchema('configurable_language');
    $this->installConfig(['node', 'filter', 'language', 'content_translation', 'lark']);
    $this->installSchema('node', ['node_access']);

    // The importer's AdminAccountSwitcher needs user 1 to exist.
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_link',
      'entity_type' => 'node',
      'type' => 'link',
      'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_link',
      'entity_type' => 'node',
      'bundle' => 'page',
      'label' => 'Link',
    ])->save();

    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);

    Menu::create(['id' => 'test-menu', 'label' => 'Test menu'])->save();

    // Source IDs sort in import order.
    foreach (['a_source', 'b_source'] as $source_id) {
      $this->sourceDirs[$source_id] = sys_get_temp_dir() . '/lark-deferred-' . $source_id . '-' . uniqid();
      LarkSource::create([
        'id' => $source_id,
        'label' => $source_id,
        'directory' => $this->sourceDirs[$source_id],
      ])->save();
    }
    $this->config('lark.settings')->set('default_source', 'a_source')->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->sourceDirs as $directory) {
      if (is_dir($directory)) {
        $this->container->get('file_system')->deleteRecursive($directory);
      }
    }
    parent::tearDown();
  }

  /**
   * Tests a link to an entity imported later from the same source.
   */
  public function testLinkToEntityLaterInTheSameSource(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $this->exportAndDelete('a_source', $host, $target);

    $this->importer()->importSource('a_source', FALSE);

    $host = $this->loadPage(self::UUID_FIRST);
    $target = $this->loadPage(self::UUID_SECOND);
    $this->assertLessThan((int) $target->id(), (int) $host->id(), 'The host is saved before its target.');
    $this->assertLinkResolved($host, 0, $target);
  }

  /**
   * Tests a link to an entity in a source that is imported later.
   */
  public function testLinkToEntityInLaterSource(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $this->container->get(ExporterInterface::class)->exportEntity('a_source', 'node', (int) $host->id(), FALSE);
    $this->container->get(ExporterInterface::class)->exportEntity('b_source', 'node', (int) $target->id(), FALSE);
    $host->delete();
    $target->delete();

    $this->importer()->importSourcesAll(FALSE);

    $host = $this->loadPage(self::UUID_FIRST);
    $target = $this->loadPage(self::UUID_SECOND);
    $this->assertLessThan((int) $target->id(), (int) $host->id(), 'The host is saved before its target.');
    $this->assertLinkResolved($host, 0, $target);
  }

  /**
   * Tests two pages that link to each other.
   */
  public function testPagesLinkingToEachOther(): void {
    $one = $this->createPage(self::UUID_FIRST, 'One');
    $two = $this->createPage(self::UUID_SECOND, 'Two', [$one]);
    $one->set('field_link', [['uri' => 'entity:node/' . $two->id(), 'title' => 'To two']])->save();
    $this->exportAndDelete('a_source', $one, $two);

    $this->importer()->importSource('a_source', FALSE);

    $one = $this->loadPage(self::UUID_FIRST);
    $two = $this->loadPage(self::UUID_SECOND);
    $this->assertLinkResolved($one, 0, $two);
    $this->assertLinkResolved($two, 0, $one);
  }

  /**
   * Tests a deferred link among other links keeps its position.
   */
  public function testDeferredLinkKeepsItsDelta(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host');
    $host->set('field_link', [
      ['uri' => 'https://example.com/first', 'title' => 'First'],
      ['uri' => 'internal:/node/' . $target->id(), 'title' => 'Deferred'],
      ['uri' => 'https://example.com/last', 'title' => 'Last'],
    ])->save();
    $this->exportAndDelete('a_source', $host, $target);

    $this->importer()->importSource('a_source', FALSE);

    $host = $this->loadPage(self::UUID_FIRST);
    $target = $this->loadPage(self::UUID_SECOND);
    $this->assertCount(3, $host->get('field_link'));
    $this->assertSame('https://example.com/first', $this->linkValue($host, 0)['uri']);
    $this->assertSame('internal:/node/' . $target->id(), $this->linkValue($host, 1)['uri']);
    $this->assertSame('Deferred', $this->linkValue($host, 1)['title']);
    $this->assertSame('https://example.com/last', $this->linkValue($host, 2)['uri']);
  }

  /**
   * Tests a link held by a translation.
   */
  public function testLinkInTranslation(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host');
    $host->addTranslation('es', [
      'title' => 'Anfitrión',
      'field_link' => [['uri' => 'entity:node/' . $target->id(), 'title' => 'Destino']],
    ]);
    $host->save();
    $this->exportAndDelete('a_source', $host, $target);

    $this->importer()->importSource('a_source', FALSE);

    $host = $this->loadPage(self::UUID_FIRST);
    $target = $this->loadPage(self::UUID_SECOND);
    $this->assertTrue($host->get('field_link')->isEmpty());
    $this->assertLinkResolved($host->getTranslation('es'), 0, $target);
  }

  /**
   * Tests a link whose target is in no source.
   */
  public function testTargetThatNeverArrives(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $this->container->get(ExporterInterface::class)->exportEntity('a_source', 'node', (int) $host->id(), FALSE);
    $host->delete();
    $target->delete();

    $this->importer()->importSource('a_source', TRUE);

    $host = $this->loadPage(self::UUID_FIRST);
    $this->assertSame('route:<nolink>', $this->linkValue($host, 0)['uri']);
    $this->assertSame('To Target', $this->linkValue($host, 0)['title']);
    $this->assertSame('', $this->linkItem($host, 0)->getUrl()->toString());

    $build = $host->get('field_link')->view(['type' => 'link']);
    $markup = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('To Target', $markup);

    $warnings = array_map('strval', $this->container->get('messenger')->messagesByType(MessengerInterface::TYPE_WARNING));
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString(self::UUID_SECOND, $warnings[0]);
    $this->assertStringContainsString(self::UUID_FIRST, $warnings[0]);
    $this->assertStringContainsString('field_link', $warnings[0]);
  }

  /**
   * Tests that an entity holding a placeholder exports what it imported.
   */
  public function testPlaceholderExportsItsImportedValues(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $this->container->get(ExporterInterface::class)->exportEntity('a_source', 'node', (int) $host->id(), FALSE);
    $host->delete();
    $target->delete();
    $exported = Yaml::decode(file_get_contents($this->sourceDirs['a_source'] . '/node/page/' . self::UUID_FIRST . '.yml'));

    $this->importer()->importSource('a_source', FALSE);

    $host = $this->loadPage(self::UUID_FIRST);
    $this->assertSame('route:<nolink>', $this->linkValue($host, 0)['uri']);
    $values = $this->container->get(EntityUtility::class)->getEntityArray($host);
    $this->assertEquals($exported['default']['field_link'], $values['field_link']);
    $this->assertSame(
      [self::UUID_SECOND => 'node'],
      $this->container->get(EntityUtility::class)->getEntityExportReferences($host),
    );
  }

  /**
   * Tests that a placeholder resolves when its host is imported again.
   */
  public function testPlaceholderResolvesOnLaterImport(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $this->container->get(ExporterInterface::class)->exportEntity('a_source', 'node', (int) $host->id(), FALSE);
    $this->container->get(ExporterInterface::class)->exportEntity('b_source', 'node', (int) $target->id(), FALSE);
    $host->delete();
    $target->delete();

    $this->importer()->importSource('a_source', FALSE);
    $this->assertSame('route:<nolink>', $this->linkValue($this->loadPage(self::UUID_FIRST), 0)['uri']);

    $this->importer()->importSource('b_source', FALSE);
    $this->importer()->importSource('a_source', FALSE);

    $this->assertLinkResolved($this->loadPage(self::UUID_FIRST), 0, $this->loadPage(self::UUID_SECOND));
  }

  /**
   * Tests a menu link whose target is in no source.
   */
  public function testMenuLinkWhoseTargetNeverArrives(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $link = MenuLinkContent::create([
      'uuid' => self::UUID_FIRST,
      'title' => 'Menu item',
      'menu_name' => 'test-menu',
      'link' => ['uri' => 'entity:node/' . $target->id()],
    ]);
    $link->save();
    $this->container->get(ExporterInterface::class)->exportEntity('a_source', 'menu_link_content', (int) $link->id(), FALSE);
    $link->delete();
    $target->delete();

    $this->importer()->importSource('a_source', FALSE);

    $link = $this->container->get('entity.repository')->loadEntityByUuid('menu_link_content', self::UUID_FIRST);
    $this->assertInstanceOf(MenuLinkContent::class, $link);
    $this->assertSame('', $link->getUrlObject()->toString());

    $menu_tree = $this->container->get('menu.link_tree');
    $build = $menu_tree->build($menu_tree->load('test-menu', new MenuTreeParameters()));
    $markup = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('Menu item', $markup);
  }

  /**
   * Tests that a menu link resolved after its first save renders as a link.
   */
  public function testResolvedMenuLinkRendersInItsMenu(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $link = MenuLinkContent::create([
      'uuid' => self::UUID_FIRST,
      'title' => 'Menu item',
      'menu_name' => 'test-menu',
      'link' => ['uri' => 'entity:node/' . $target->id()],
    ]);
    $link->save();
    $this->container->get(ExporterInterface::class)->exportEntities('a_source', [$link, $target], FALSE);
    $link->delete();
    $target->delete();

    // The menu link is named first, so it is saved before its target.
    $this->importer()->importSourceExports('a_source', [self::UUID_FIRST, self::UUID_SECOND], FALSE);

    $target = $this->loadPage(self::UUID_SECOND);
    $link = $this->container->get('entity.repository')->loadEntityByUuid('menu_link_content', self::UUID_FIRST);
    $this->assertInstanceOf(MenuLinkContent::class, $link);
    $this->assertSame('/node/' . $target->id(), $link->getUrlObject()->toString());

    $menu_tree = $this->container->get('menu.link_tree');
    $build = $menu_tree->build($menu_tree->load('test-menu', new MenuTreeParameters()));
    $markup = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('href="/node/' . $target->id() . '"', $markup);
    $this->assertStringContainsString('Menu item', $markup);
  }

  /**
   * Tests that importing a set of exports resolves links among them.
   */
  public function testImportingListOfExportsResolvesLinksAmongThem(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $this->exportAndDelete('a_source', $host, $target);

    $this->importer()->importSourceExports('a_source', [self::UUID_FIRST, self::UUID_SECOND], FALSE);

    $host = $this->loadPage(self::UUID_FIRST);
    $target = $this->loadPage(self::UUID_SECOND);
    $this->assertLessThan((int) $target->id(), (int) $host->id(), 'The host is saved before its target.');
    $this->assertLinkResolved($host, 0, $target);
  }

  /**
   * Tests that resolving a link leaves the host as its export describes it.
   */
  public function testResolvingKeepsRevisionAndChangedTime(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $host->setChangedTime(1000000000)->save();
    $this->exportAndDelete('a_source', $host, $target);

    $this->importer()->importSource('a_source', FALSE);

    $host = $this->loadPage(self::UUID_FIRST);
    $this->assertLinkResolved($host, 0, $this->loadPage(self::UUID_SECOND));
    $this->assertSame(1000000000, (int) $host->getChangedTime());
    $this->assertSame(1, $this->countRevisions($host));
  }

  /**
   * Tests that importing a second time changes nothing.
   */
  public function testSecondImportChangesNothing(): void {
    $one = $this->createPage(self::UUID_FIRST, 'One');
    $two = $this->createPage(self::UUID_SECOND, 'Two', [$one]);
    $one->set('field_link', [['uri' => 'entity:node/' . $two->id(), 'title' => 'To two']])->save();
    $this->exportAndDelete('a_source', $one, $two);

    $this->importer()->importSource('a_source', FALSE);
    $before = $this->snapshot();

    // A fresh importer, as a second request would have.
    $this->container->get('kernel')->rebuildContainer();
    $this->container = $this->container->get('kernel')->getContainer();
    $this->importer()->importSource('a_source', TRUE);

    $this->assertSame($before, $this->snapshot());
    $this->assertSame([], $this->container->get('messenger')->messagesByType(MessengerInterface::TYPE_WARNING));
  }

  /**
   * Tests that importing leaves the importer's discovered exports as read.
   */
  public function testImportLeavesDiscoveredExportsUnchanged(): void {
    $target = $this->createPage(self::UUID_SECOND, 'Target');
    $host = $this->createPage(self::UUID_FIRST, 'Host', [$target]);
    $this->exportAndDelete('a_source', $host, $target);
    $source = LarkSource::load('a_source');
    $discovered = fn () => $this->importer()->discoverSourceExports($source)->map(fn ($export) => $export->getArrayCopy());
    $before = $discovered();
    $this->assertSame('entity:node/' . self::UUID_SECOND, $before[self::UUID_FIRST]['default']['field_link'][0]['uri']);

    $this->importer()->importSource('a_source', FALSE);
    $this->assertSame($before, $discovered());

    // A second import with the same importer reads the same values.
    $this->importer()->importSourceExport('a_source', self::UUID_FIRST, FALSE);
    $this->assertSame($before, $discovered());
    $this->assertLinkResolved($this->loadPage(self::UUID_FIRST), 0, $this->loadPage(self::UUID_SECOND));
  }

  /**
   * Creates a page with a known UUID, linking to other pages.
   *
   * @param string $uuid
   *   The UUID.
   * @param string $title
   *   The title.
   * @param \Drupal\node\NodeInterface[] $link_targets
   *   Pages to link to, one link item each.
   */
  protected function createPage(string $uuid, string $title, array $link_targets = []): NodeInterface {
    $links = [];
    foreach ($link_targets as $target) {
      $links[] = ['uri' => 'entity:node/' . $target->id(), 'title' => 'To ' . $target->label()];
    }
    $node = Node::create([
      'type' => 'page',
      'uuid' => $uuid,
      'title' => $title,
      'field_link' => $links,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Exports pages to a source, then deletes them.
   */
  protected function exportAndDelete(string $source_id, NodeInterface ...$nodes): void {
    $this->container->get(ExporterInterface::class)->exportEntities($source_id, $nodes, FALSE);
    foreach ($nodes as $node) {
      $node->delete();
    }
  }

  /**
   * Loads a page by UUID.
   */
  protected function loadPage(string $uuid): NodeInterface {
    $node = $this->container->get('entity.repository')->loadEntityByUuid('node', $uuid);
    $this->assertInstanceOf(NodeInterface::class, $node);
    return $node;
  }

  /**
   * Returns the importer.
   */
  protected function importer(): ImporterInterface {
    return $this->container->get(ImporterInterface::class);
  }

  /**
   * Asserts that a link item points to an entity by its local ID.
   */
  protected function assertLinkResolved(NodeInterface $host, int $delta, NodeInterface $target): void {
    $value = $this->linkValue($host, $delta);
    $this->assertSame('entity:node/' . $target->id(), $value['uri']);
    $this->assertArrayNotHasKey(LinkHandler::DEFERRED_TARGET_OPTION, $value['options'] ?? []);
    $this->assertSame('/node/' . $target->id(), $this->linkItem($host, $delta)->getUrl()->toString());
  }

  /**
   * Gets one item of a page's link field.
   */
  protected function linkItem(NodeInterface $host, int $delta): LinkItemInterface {
    $item = $host->get('field_link')->get($delta);
    $this->assertInstanceOf(LinkItemInterface::class, $item);
    return $item;
  }

  /**
   * Gets the stored values of one item of a page's link field.
   */
  protected function linkValue(NodeInterface $host, int $delta): array {
    return $this->linkItem($host, $delta)->getValue();
  }

  /**
   * Counts an entity's revisions.
   */
  protected function countRevisions(NodeInterface $node): int {
    return count($this->container->get('entity_type.manager')->getStorage('node')
      ->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition('nid', $node->id())
      ->execute());
  }

  /**
   * Describes every node: ID, revision, changed time and link values.
   */
  protected function snapshot(): array {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $snapshot = [];
    foreach ($storage->loadMultiple() as $node) {
      $snapshot[$node->uuid()] = [
        'id' => $node->id(),
        'revision' => $node->getRevisionId(),
        'revisions' => $this->countRevisions($node),
        'changed' => $node->getChangedTime(),
        'links' => $node->get('field_link')->getValue(),
      ];
    }
    ksort($snapshot);
    return $snapshot;
  }

}
