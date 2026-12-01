<?php

namespace Drupal\Tests\lark\Kernel\Paragraphs;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lark\Entity\LarkSource;
use Drupal\lark\Service\ExporterInterface;
use Drupal\lark\Service\Importer;
use Drupal\lark\Service\ImporterInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a paragraph's link to an entity imported after the paragraph.
 *
 * A paragraph is a dependency of its host, so it is always saved first. A
 * paragraph linking to its own host is therefore always deferred.
 */
#[CoversClass(Importer::class)]
#[Group('lark')]
#[RunTestsInSeparateProcesses]
class ParagraphDeferredLinkTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'lark', 'node', 'user', 'system', 'field', 'text', 'filter', 'link',
    'paragraphs', 'entity_reference_revisions', 'file',
  ];

  /**
   * The absolute path of the temporary export directory.
   *
   * @var string
   */
  protected string $exportDir;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('lark_source');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('file');
    $this->installConfig(['node', 'filter', 'lark']);
    $this->installSchema('node', ['node_access']);

    // The importer's AdminAccountSwitcher needs user 1 to exist.
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();

    ParagraphsType::create(['id' => 'cta', 'label' => 'Call to action'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_link',
      'entity_type' => 'paragraph',
      'type' => 'link',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_link',
      'entity_type' => 'paragraph',
      'bundle' => 'cta',
      'label' => 'Link',
    ])->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_paragraphs',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_paragraphs',
      'entity_type' => 'node',
      'bundle' => 'page',
      'label' => 'Paragraphs',
    ])->save();

    $this->exportDir = sys_get_temp_dir() . '/lark-paragraph-deferred-' . uniqid();
    LarkSource::create([
      'id' => 'test_source',
      'label' => 'Test Source',
      'directory' => $this->exportDir,
    ])->save();
    $this->config('lark.settings')->set('default_source', 'test_source')->save();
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
   * Tests a paragraph linking to its own host, imported as a single export.
   */
  public function testParagraphLinkingToItsHost(): void {
    $paragraph = Paragraph::create(['type' => 'cta']);
    $paragraph->save();
    $node = Node::create([
      'type' => 'page',
      'title' => 'Host',
      'field_paragraphs' => [$paragraph],
    ]);
    $node->save();
    $paragraph = Paragraph::load($paragraph->id());
    $paragraph->set('field_link', ['uri' => 'entity:node/' . $node->id(), 'title' => 'Back to top']);
    $paragraph->save();
    $node = Node::load($node->id());
    $node->set('field_paragraphs', [$paragraph]);
    $node->save();

    $node_uuid = $node->uuid();
    $paragraph_uuid = $paragraph->uuid();
    $this->container->get(ExporterInterface::class)->exportEntity('test_source', 'node', (int) $node->id(), FALSE);
    $node->delete();
    $paragraph->delete();

    $this->container->get(ImporterInterface::class)->importSourceExport('test_source', $node_uuid, FALSE);

    $repository = $this->container->get('entity.repository');
    $node = $repository->loadEntityByUuid('node', $node_uuid);
    $paragraph = $repository->loadEntityByUuid('paragraph', $paragraph_uuid);
    $this->assertInstanceOf(ContentEntityInterface::class, $node);
    $this->assertInstanceOf(ContentEntityInterface::class, $paragraph);

    // The link is resolved on the paragraph, and on the revision of it that
    // the host references.
    $this->assertSame('entity:node/' . $node->id(), $paragraph->get('field_link')->getValue()[0]['uri']);
    $this->assertSame((int) $paragraph->getRevisionId(), (int) $node->get('field_paragraphs')->getValue()[0]['target_revision_id']);
    $referenced = $node->get('field_paragraphs')->referencedEntities()[0];
    $this->assertSame((int) $paragraph->getRevisionId(), (int) $referenced->getRevisionId());
    $this->assertSame('entity:node/' . $node->id(), $referenced->get('field_link')->getValue()[0]['uri']);

    $this->assertSame(1, $this->countRevisions($paragraph));
    $this->assertSame(1, $this->countRevisions($node));
  }

  /**
   * Counts an entity's revisions.
   */
  protected function countRevisions(ContentEntityInterface $entity): int {
    return count($this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId())
      ->getQuery()
      ->accessCheck(FALSE)
      ->allRevisions()
      ->condition($entity->getEntityType()->getKey('id'), $entity->id())
      ->execute());
  }

}
