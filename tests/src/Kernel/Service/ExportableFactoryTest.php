<?php

declare(strict_types=1);

namespace Drupal\Tests\lark\Kernel\Service;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lark\Entity\LarkSource;
use Drupal\lark\Exception\LarkEntityNotFoundException;
use Drupal\lark\Model\ExportableStatus;
use Drupal\lark\Service\ExportableFactory;
use Drupal\lark\Service\ExportableFactoryInterface;
use Drupal\lark\Service\ExporterInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests \Drupal\lark\Service\ExportableFactory.
 */
#[CoversClass(ExportableFactory::class)]
#[Group('lark')]
#[RunTestsInSeparateProcesses]
class ExportableFactoryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'lark', 'node', 'user', 'system', 'field', 'text', 'filter', 'file',
  ];

  /**
   * Export directories, keyed by source ID.
   *
   * @var string[]
   */
  protected array $directories = [];

  /**
   * Whether the factory's services were reset since the test's exports.
   *
   * @var bool
   */
  protected bool $freshFactory = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('lark_source');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['node', 'filter', 'lark']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
      'cardinality' => -1,
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_related',
      'entity_type' => 'node',
      'bundle' => 'article',
    ])->save();

    $this->createSource('first');
    $this->config('lark.settings')->set('default_source', 'first')->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->directories as $directory) {
      $this->container->get('file_system')->deleteRecursive($directory);
    }
    parent::tearDown();
  }

  /**
   * Tests that a dependency shared by several entities is listed once, first.
   */
  public function testEntitiesShareDependency(): void {
    $shared = $this->createNode('Shared');
    $first = $this->createNode('First', [$shared]);
    $second = $this->createNode('Second', [$shared]);

    $exportables = $this->factory()->createFromEntitiesWithDependencies([$first, $second]);

    $this->assertSame([$shared->uuid(), $first->uuid(), $second->uuid()], array_keys($exportables));
  }

  /**
   * Tests building an exportable from a source for content not on the site.
   */
  public function testCreateFromSourceForNewContent(): void {
    $dependency = $this->createNode('Dependency');
    $node = $this->createNode('Exported', [$dependency]);
    $this->export('first', $node);
    $node->delete();

    $exportable = $this->factory()->createFromSource('first', $node->uuid());

    $this->assertTrue($exportable->entity()->isNew());
    $this->assertSame('Exported', $exportable->entity()->label());
    $this->assertSame([$dependency->uuid() => 'node'], $exportable->getDependencies());
    $this->assertSame(ExportableStatus::NotImported, $exportable->getStatus());
  }

  /**
   * Tests that a source export is matched to the entity already on the site.
   */
  public function testCreateFromSourceForExistingContent(): void {
    $node = $this->createNode('Exported');
    $this->export('first', $node);

    $exportable = $this->factory()->createFromSource('first', $node->uuid());

    $this->assertEquals($node->id(), $exportable->entity()->id());
    $this->assertSame(ExportableStatus::InSync, $exportable->getStatus());
  }

  /**
   * Tests that a UUID missing from a source has no exportable.
   */
  public function testCreateFromSourceForUnknownUuid(): void {
    $this->assertNull($this->factory()->createFromSource('first', 'not-a-real-uuid'));
  }

  /**
   * Tests finding an entity on the site by UUID.
   */
  public function testCreateFromUuidFindsEntity(): void {
    $node = $this->createNode('On the site');
    $this->assertEquals($node->id(), $this->factory()->createFromUuid($node->uuid())->entity()->id());
  }

  /**
   * Tests finding content only in an enabled source by UUID.
   */
  public function testCreateFromUuidFindsSourceExport(): void {
    $node = $this->createNode('Only exported');
    $this->export('first', $node);
    $node->delete();

    $exportable = $this->factory()->createFromUuid($node->uuid());

    $this->assertTrue($exportable->entity()->isNew());
    $this->assertSame('Only exported', $exportable->entity()->label());
  }

  /**
   * Tests that disabled sources aren't searched by UUID.
   */
  public function testCreateFromUuidSkipsDisabledSources(): void {
    $node = $this->createNode('Disabled source');
    $this->export('first', $node);
    $node->delete();
    LarkSource::load('first')->disable()->save();

    $this->expectException(LarkEntityNotFoundException::class);
    $this->factory()->createFromUuid($node->uuid());
  }

  /**
   * Tests that the same UUID in two sources gives each source's exportable.
   */
  public function testSameUuidInTwoSources(): void {
    $this->createSource('second');
    $node = $this->createNode('First title');
    $this->export('first', $node);
    $node->setTitle('Second title')->save();
    $this->export('second', $node);

    $from_first = $this->factory()->createFromSourceWithDependencies('first', $node->uuid())[$node->uuid()];
    $from_second = $this->factory()->createFromSourceWithDependencies('second', $node->uuid())[$node->uuid()];

    $this->assertSame('first', $from_first->getSource()->id());
    $this->assertSame('First title', $from_first->getSourceExportArray()->getField('title')[0]['value']);
    $this->assertSame(ExportableStatus::OutOfSync, $from_first->getStatus());
    $this->assertSame('second', $from_second->getSource()->id());
    $this->assertSame('Second title', $from_second->getSourceExportArray()->getField('title')[0]['value']);
    $this->assertSame(ExportableStatus::InSync, $from_second->getStatus());
  }

  /**
   * Tests that a source lookup is not answered by an earlier entity lookup.
   */
  public function testSourceLookupAfterEntityLookup(): void {
    $this->createSource('second');
    $node = $this->createNode('First title');
    $this->export('first', $node);
    $node->setTitle('Second title')->save();
    $this->export('second', $node);

    $from_entity = $this->factory()->createFromEntityWithDependencies('node', (int) $node->id())[$node->uuid()];
    $from_second = $this->factory()->createFromSourceWithDependencies('second', $node->uuid())[$node->uuid()];
    $by_uuid = $this->factory()->createFromUuid($node->uuid());

    // The entity is matched to the first source holding it.
    $this->assertSame('first', $from_entity->getSource()->id());
    $this->assertSame('second', $from_second->getSource()->id());
    $this->assertSame(ExportableStatus::InSync, $from_second->getStatus());
    $this->assertSame('first', $by_uuid->getSource()->id());
  }

  /**
   * Tests that an entity lookup is not answered by an earlier source lookup.
   */
  public function testEntityLookupAfterSourceLookup(): void {
    $this->createSource('second');
    $node = $this->createNode('First title');
    $this->export('first', $node);
    $node->setTitle('Second title')->save();
    $this->export('second', $node);

    $this->factory()->createFromSourceWithDependencies('second', $node->uuid());
    $from_entity = $this->factory()->createFromEntityWithDependencies('node', (int) $node->id())[$node->uuid()];

    $this->assertSame('first', $from_entity->getSource()->id());
    $this->assertSame(ExportableStatus::OutOfSync, $from_entity->getStatus());
  }

  /**
   * Tests that meta option overrides stay with the lookup they were given to.
   */
  public function testOverridesDoNotReachLaterLookups(): void {
    file_put_contents('public://factory.txt', 'contents');
    $file = File::create(['uri' => 'public://factory.txt']);
    $file->setPermanent();
    $file->save();
    $overrides = [$file->uuid() => ['file_assets' => ['should_export' => TRUE]]];

    $overridden = $this->factory()->createFromEntityWithDependencies('file', (int) $file->id(), NULL, $overrides)[$file->uuid()];
    $plain = $this->factory()->createFromEntityWithDependencies('file', (int) $file->id())[$file->uuid()];
    $single = $this->factory()->createFromEntity($file);

    $this->assertSame(['should_export' => TRUE], $overridden->getOption('file_assets'));
    $this->assertFalse($plain->hasOption('file_assets'));
    $this->assertFalse($single->hasOption('file_assets'));
  }

  /**
   * Tests that changing a returned exportable doesn't change later ones.
   */
  public function testReturnedExportablesAreIndependent(): void {
    $node = $this->createNode('Independent');

    $first = $this->factory()->createFromEntity($node);
    $first->setOption('anything', ['changed' => TRUE]);
    $first->setDependencies(['not-a-real-uuid' => 'node']);
    $second = $this->factory()->createFromEntity($node);
    $by_uuid = $this->factory()->createFromUuid($node->uuid());

    $this->assertNotSame($first, $second);
    $this->assertFalse($second->hasOption('anything'));
    $this->assertSame([], $second->getDependencies());
    $this->assertFalse($by_uuid->hasOption('anything'));
  }

  /**
   * Tests that an entity saved after a lookup is exported as saved.
   */
  public function testSavedChangesAreSeen(): void {
    $node = $this->createNode('Before');
    $this->assertSame('Before', $this->factory()->createFromEntity($node)->toArray()['default']['title'][0]['value']);

    $node->setTitle('After')->save();
    $node = Node::load($node->id());

    $this->assertSame('After', $this->factory()->createFromEntity($node)->toArray()['default']['title'][0]['value']);
  }

  /**
   * Tests that an entity object saved after a lookup is exported as saved.
   */
  public function testSameObjectIsExportedAsItIsNow(): void {
    $node = Node::load($this->createNode('Before')->id());
    $this->assertSame('Before', $this->factory()->createFromEntity($node)->toArray()['default']['title'][0]['value']);

    // The same object, saved and not reloaded.
    $node->setTitle('Saved')->save();
    $this->assertSame('Saved', $this->factory()->createFromEntity($node)->toArray()['default']['title'][0]['value']);

    // And changed again without saving.
    $node->setTitle('Unsaved');
    $this->assertSame('Unsaved', $this->factory()->createFromEntity($node)->toArray()['default']['title'][0]['value']);
  }

  /**
   * Tests that an export written after a lookup changes the status.
   */
  public function testStatusFollowsExports(): void {
    $node = Node::load($this->createNode('Status')->id());
    $factory = $this->factory();
    $this->assertSame(ExportableStatus::NotExported, $factory->createFromEntity($node)->getStatus());

    $this->container->get(ExporterInterface::class)->exportEntity('first', 'node', (int) $node->id(), FALSE);

    $this->assertSame($factory, $this->container->get(ExportableFactoryInterface::class));
    $this->assertSame(ExportableStatus::InSync, $factory->createFromEntity($node)->getStatus());
    $this->assertSame(ExportableStatus::InSync, $factory->createFromUuid($node->uuid())->getStatus());
  }

  /**
   * Creates and saves a source with its own directory.
   */
  protected function createSource(string $id): void {
    $this->directories[$id] = sys_get_temp_dir() . '/lark-test-factory-' . $id . '-' . uniqid();
    LarkSource::create([
      'id' => $id,
      'label' => $id,
      'directory' => $this->directories[$id],
    ])->save();
  }

  /**
   * Creates and saves a node.
   *
   * @param string $title
   *   The title.
   * @param \Drupal\node\NodeInterface[] $related
   *   Nodes to reference.
   */
  protected function createNode(string $title, array $related = []): NodeInterface {
    $node = Node::create([
      'type' => 'article',
      'title' => $title,
      'field_related' => array_map(fn (NodeInterface $node) => ['target_id' => $node->id()], $related),
    ]);
    $node->save();
    return $node;
  }

  /**
   * Exports a node to a source.
   */
  protected function export(string $source_id, NodeInterface $node): void {
    $this->container->get(ExporterInterface::class)->exportEntity($source_id, 'node', (int) $node->id(), FALSE);
  }

  /**
   * Returns a fresh exportable factory, as a new request would have.
   */
  protected function factory(): ExportableFactoryInterface {
    if (!$this->freshFactory) {
      $this->container->get('kernel')->resetContainer();
      $this->container = \Drupal::getContainer();
      $this->freshFactory = TRUE;
    }
    return $this->container->get(ExportableFactoryInterface::class);
  }

}
