<?php

declare(strict_types=1);

namespace Drupal\Tests\lark\Kernel\Service;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lark\Entity\LarkSource;
use Drupal\lark\Model\ExportCollection;
use Drupal\lark\Service\ExporterInterface;
use Drupal\lark\Service\ExportFileManager;
use Drupal\lark\Service\Render\PrunePreviewBuilder;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests \Drupal\lark\Service\Render\PrunePreviewBuilder.
 *
 * The exports describe two pages. "About Us" has two text paragraphs and a
 * gallery paragraph that references a shared page; "Other" references the
 * shared page too.
 */
#[CoversClass(PrunePreviewBuilder::class)]
#[Group('lark')]
#[RunTestsInSeparateProcesses]
class PrunePreviewBuilderTest extends KernelTestBase {

  protected const string UUID_ABOUT = '11111111-0000-4000-8000-000000000001';
  protected const string UUID_OTHER = '22222222-0000-4000-8000-000000000002';
  protected const string UUID_SHARED = '33333333-0000-4000-8000-000000000003';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'lark', 'node', 'user', 'system', 'field', 'text', 'filter', 'file',
    'paragraphs', 'entity_reference_revisions',
  ];

  /**
   * The absolute path of the export directory.
   *
   * @var string
   */
  protected string $exportDir;

  /**
   * UUIDs of the paragraphs on "About Us", in field order.
   *
   * @var string[]
   */
  protected array $paragraphUuids = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('lark_source');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['node', 'filter', 'lark']);
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();

    NodeType::create(['type' => 'page', 'name' => 'Basic page'])->save();
    ParagraphsType::create(['id' => 'text_block', 'label' => 'Text block'])->save();
    ParagraphsType::create(['id' => 'gallery', 'label' => 'Gallery'])->save();
    $this->createField('node', 'page', 'field_components', 'Components', 'entity_reference_revisions', ['target_type' => 'paragraph']);
    $this->createField('node', 'page', 'field_related', 'Related', 'entity_reference', ['target_type' => 'node']);
    $this->createField('paragraph', 'text_block', 'field_text', 'Text', 'text_long');
    $this->createField('paragraph', 'gallery', 'field_related', 'Related', 'entity_reference', ['target_type' => 'node']);

    $this->exportDir = sys_get_temp_dir() . '/lark-test-prune-preview-' . uniqid();
    LarkSource::create(['id' => 'test_source', 'label' => 'Test Source', 'directory' => $this->exportDir])->save();
    $this->config('lark.settings')->set('default_source', 'test_source')->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (is_dir($this->exportDir)) {
      $this->container->get('file_system')->deleteRecursive($this->exportDir);
    }
    parent::tearDown();
  }

  /**
   * Tests pruning an export with dependencies of its own and a shared one.
   */
  public function testTargetWithOwnAndSharedDependencies(): void {
    $preview = $this->builder()->preview($this->exportPages(), self::UUID_ABOUT);

    $this->assertSame([
      [0, 'Basic page', 'About Us', FALSE],
      [1, 'Components › 1 › Text block', 'First & foremost, a paragraph of text', FALSE],
      [1, 'Components › 2 › Text block', 'Second paragraph', FALSE],
      [1, 'Components › 3 › Gallery', '', FALSE],
    ], array_map(fn (array $row) => [$row['depth'], $row['place'], $row['label'], $row['repeat']], $preview['removed']));
    $this->assertSame(
      [self::UUID_ABOUT, ...$this->paragraphUuids],
      array_column($preview['removed'], 'uuid'),
    );
    $this->assertSame(['node', 'paragraph', 'paragraph', 'paragraph'], array_column($preview['removed'], 'entity_type'));
    $this->assertSame(['page', 'text_block', 'text_block', 'gallery'], array_column($preview['removed'], 'bundle'));
    // A page has a label; a paragraph has an excerpt, or nothing.
    $this->assertSame([FALSE, TRUE, TRUE, TRUE], array_column($preview['removed'], 'is_excerpt'));
    $this->assertSame(4, $this->builder()->countFiles($preview));
    $this->assertSame([
      ['node/page/' . self::UUID_ABOUT . '.yml'],
      ['paragraph/text_block/' . $this->paragraphUuids[0] . '.yml'],
      ['paragraph/text_block/' . $this->paragraphUuids[1] . '.yml'],
      ['paragraph/gallery/' . $this->paragraphUuids[2] . '.yml'],
    ], array_column($preview['removed'], 'files'));

    $this->assertCount(1, $preview['kept']);
    $this->assertSame(self::UUID_SHARED, $preview['kept'][0]['uuid']);
    $this->assertSame('Components › 3 › Gallery › Related › 1 › Basic page', $preview['kept'][0]['place']);
    $this->assertSame('Shared page', $preview['kept'][0]['label']);
    $this->assertSame(['node/page/' . self::UUID_SHARED . '.yml'], $preview['kept'][0]['files']);
    $this->assertSame(['node: Other (' . self::UUID_OTHER . ')'], $preview['kept'][0]['needed_by']);
    $this->assertSame([], $preview['blocked_by']);
  }

  /**
   * Tests that the preview removes what the prune removes.
   */
  public function testPreviewMatchesThePrune(): void {
    $collection = $this->exportPages();
    $preview = $this->builder()->preview($collection, self::UUID_ABOUT);

    $removed = $this->container->get(ExportFileManager::class)->removeExportWithDependencies($this->exportDir, self::UUID_ABOUT);

    $this->assertSame(count($preview['removed']), $removed);
    $remaining = array_keys($this->container->get(ExportFileManager::class)->discoverExports($this->exportDir)->getArrayCopy());
    sort($remaining);
    $this->assertSame([self::UUID_OTHER, self::UUID_SHARED], $remaining);
  }

  /**
   * Tests pruning an export that another export still needs.
   */
  public function testTargetNeededByAnotherExport(): void {
    $preview = $this->builder()->preview($this->exportPages(), self::UUID_SHARED);

    $this->assertSame([], $preview['removed']);
    $this->assertCount(1, $preview['kept']);
    $this->assertSame(self::UUID_SHARED, $preview['kept'][0]['uuid']);
    $this->assertSame('Basic page', $preview['kept'][0]['place']);

    $blocked_by = $preview['blocked_by'];
    sort($blocked_by);
    // The pages that need it, not the paragraph one of them needs it through.
    $this->assertSame([
      'node: About Us (' . self::UUID_ABOUT . ')',
      'node: Other (' . self::UUID_OTHER . ')',
    ], $blocked_by);
  }

  /**
   * Tests pruning a whole source.
   */
  public function testWholeSource(): void {
    $preview = $this->builder()->preview($this->exportPages(), NULL);

    $this->assertSame([
      [0, 'Basic page', 'About Us', FALSE],
      [1, 'Components › 1 › Text block', 'First & foremost, a paragraph of text', FALSE],
      [1, 'Components › 2 › Text block', 'Second paragraph', FALSE],
      [1, 'Components › 3 › Gallery', '', FALSE],
      [2, 'Related › 1 › Basic page', 'Shared page', FALSE],
      [0, 'Basic page', 'Other', FALSE],
      [1, 'Related › 1 › Basic page', 'Shared page', TRUE],
    ], array_map(fn (array $row) => [$row['depth'], $row['place'], $row['label'], $row['repeat']], $preview['removed']));
    $this->assertSame([], $preview['kept']);
    $this->assertSame([], $preview['blocked_by']);
    // Six exports; the shared page is listed twice and counted once.
    $this->assertSame(6, $this->builder()->countFiles($preview));
  }

  /**
   * Tests that excerpts are quoted and labels are not.
   */
  public function testExcerptsAreQuoted(): void {
    $build = $this->builder()->build($this->builder()->preview($this->exportPages(), self::UUID_ABOUT));
    $markup = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('“First &amp; foremost, a paragraph of text”', $markup);
    $this->assertStringContainsString('>About Us<', $markup);
    $this->assertStringNotContainsString('“About Us”', $markup);
    $this->assertStringNotContainsString('“”', $markup);
    $this->assertStringContainsString('Will be removed (4 files)', $markup);
  }

  /**
   * Tests exports of bundles and fields the site doesn't have.
   */
  public function testMachineNamesWhenSiteHasNoConfig(): void {
    $this->writeExport('node/missing/root.yml', [
      '_meta' => [
        'entity_type' => 'node',
        'bundle' => 'missing',
        'uuid' => 'uuid-root',
        'default_langcode' => 'en',
        'depends' => ['uuid-referenced' => 'node', 'uuid-embedded' => 'unknown_type', 'uuid-unplaced' => 'node'],
      ],
      'default' => [
        'title' => [['value' => 'Root']],
        'field_gone' => [
          ['target_uuid' => 'uuid-elsewhere', 'target_entity_type' => 'node'],
          ['target_uuid' => 'uuid-referenced', 'target_entity_type' => 'node'],
        ],
        'body' => [['value' => '<drupal-media data-entity-uuid="uuid-embedded"></drupal-media>', 'format' => 'html']],
      ],
    ]);
    foreach (['uuid-referenced' => 'node', 'uuid-unplaced' => 'node', 'uuid-embedded' => 'unknown_type'] as $uuid => $entity_type) {
      $this->writeExport($entity_type . '/missing/' . $uuid . '.yml', [
        '_meta' => [
          'entity_type' => $entity_type,
          'bundle' => 'missing',
          'uuid' => $uuid,
          'default_langcode' => 'en',
          'depends' => [],
        ],
        'default' => ['title' => [['value' => 'Title of ' . $uuid]], 'field_gone' => [['value' => 'Not an excerpt']]],
      ]);
    }
    $collection = $this->container->get(ExportFileManager::class)->discoverExports($this->exportDir);

    $preview = $this->builder()->preview($collection, 'uuid-root');

    $this->assertSame([
      'uuid-root' => [0, 'missing', 'Root'],
      'uuid-referenced' => [1, 'field_gone › 2 › missing', 'Title of uuid-referenced'],
      'uuid-embedded' => [1, 'body › missing', ''],
      'uuid-unplaced' => [1, 'missing', 'Title of uuid-unplaced'],
    ], array_combine(
      array_column($preview['removed'], 'uuid'),
      array_map(fn (array $row) => [$row['depth'], $row['place'], $row['label']], $preview['removed']),
    ));
  }

  /**
   * Tests that a file export lists its asset with its export file.
   */
  public function testFileExportListsItsAsset(): void {
    $export = [
      '_meta' => [
        'entity_type' => 'file',
        'bundle' => 'file',
        'uuid' => 'uuid-file',
        'default_langcode' => 'en',
        'depends' => [],
      ],
      'default' => ['filename' => [['value' => 'photo.jpg']], 'uri' => [['value' => 'public://photo.jpg']]],
    ];
    $this->writeExport('file/file/uuid-file.yml', $export);
    file_put_contents($this->exportDir . '/file/file/uuid-file--photo.jpg', 'asset');
    $export['_meta']['uuid'] = 'uuid-bare';
    $this->writeExport('file/file/uuid-bare.yml', $export);
    $collection = $this->container->get(ExportFileManager::class)->discoverExports($this->exportDir);

    $preview = $this->builder()->preview($collection, NULL);

    $this->assertSame([
      'uuid-bare' => ['file/file/uuid-bare.yml'],
      'uuid-file' => ['file/file/uuid-file.yml', 'file/file/uuid-file--photo.jpg'],
    ], array_combine(array_column($preview['removed'], 'uuid'), array_column($preview['removed'], 'files')));
    $this->assertSame(['photo.jpg', 'photo.jpg'], array_column($preview['removed'], 'label'));
  }

  /**
   * Tests that an excerpt is cut to a readable length.
   */
  public function testLongExcerptIsTruncated(): void {
    $paragraph = Paragraph::create([
      'type' => 'text_block',
      'field_text' => ['value' => '<p>' . str_repeat('word ', 60) . '</p>', 'format' => 'plain_text'],
    ]);
    $paragraph->save();
    $node = Node::create(['type' => 'page', 'title' => 'Long', 'field_components' => [$paragraph]]);
    $node->save();
    $this->container->get(ExporterInterface::class)->exportEntity('test_source', 'node', (int) $node->id(), FALSE);
    $collection = $this->container->get(ExportFileManager::class)->discoverExports($this->exportDir);

    $label = $this->builder()->describe($collection->get($paragraph->uuid()));

    $this->assertLessThanOrEqual(80, mb_strlen($label));
    $this->assertStringStartsWith('word word', $label);
    $this->assertStringEndsWith('…', $label);
  }

  /**
   * Creates the pages and exports them.
   *
   * @return \Drupal\lark\Model\ExportCollection
   *   Every export in the source.
   */
  protected function exportPages(): ExportCollection {
    $shared = $this->createPage(self::UUID_SHARED, 'Shared page');
    $paragraphs = [
      Paragraph::create([
        'type' => 'text_block',
        'field_text' => [
          'value' => "<p>First &amp; foremost,\n a <strong>paragraph</strong> of text</p>",
          'format' => 'plain_text',
        ],
      ]),
      Paragraph::create([
        'type' => 'text_block',
        'field_text' => ['value' => 'Second paragraph', 'format' => 'plain_text'],
      ]),
      Paragraph::create(['type' => 'gallery', 'field_related' => [$shared]]),
    ];
    foreach ($paragraphs as $paragraph) {
      $paragraph->save();
      $this->paragraphUuids[] = $paragraph->uuid();
    }
    $about = $this->createPage(self::UUID_ABOUT, 'About Us', ['field_components' => $paragraphs]);
    $other = $this->createPage(self::UUID_OTHER, 'Other', ['field_related' => [$shared]]);

    $this->container->get(ExporterInterface::class)->exportEntities('test_source', [$about, $other], FALSE);
    return $this->container->get(ExportFileManager::class)->discoverExports($this->exportDir);
  }

  /**
   * Creates and saves a page.
   */
  protected function createPage(string $uuid, string $title, array $values = []): NodeInterface {
    $node = Node::create(['type' => 'page', 'uuid' => $uuid, 'title' => $title] + $values);
    $node->save();
    return $node;
  }

  /**
   * Creates a field with unlimited values on a bundle.
   */
  protected function createField(string $entity_type, string $bundle, string $name, string $label, string $type, array $settings = []): void {
    if (!FieldStorageConfig::loadByName($entity_type, $name)) {
      FieldStorageConfig::create([
        'field_name' => $name,
        'entity_type' => $entity_type,
        'type' => $type,
        'settings' => $settings,
        'cardinality' => FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      ])->save();
    }
    FieldConfig::create([
      'field_name' => $name,
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'label' => $label,
    ])->save();
  }

  /**
   * Writes an export file.
   *
   * @param string $path
   *   Path relative to the export directory.
   * @param array $export
   *   The export.
   */
  protected function writeExport(string $path, array $export): void {
    $filepath = $this->exportDir . '/' . $path;
    if (!is_dir(dirname($filepath))) {
      mkdir(dirname($filepath), 0777, TRUE);
    }
    file_put_contents($filepath, Yaml::encode($export));
  }

  /**
   * Returns the preview builder.
   */
  protected function builder(): PrunePreviewBuilder {
    return $this->container->get(PrunePreviewBuilder::class);
  }

}
