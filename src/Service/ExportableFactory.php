<?php

namespace Drupal\lark\Service;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\lark\Exception\LarkEntityNotFoundException;
use Drupal\lark\Model\Exportable;
use Drupal\lark\Model\ExportableInterface;
use Drupal\lark\Entity\LarkSourceInterface;
use Drupal\lark\Model\ExportArray;
use Drupal\lark\Routing\EntityTypeInfo;
use Drupal\lark\Service\Utility\EntityUtility;
use Drupal\lark\Service\Utility\StatusResolver;

/**
 * Factory for creating Exportable instances from various sources.
 */
class ExportableFactory implements ExportableFactoryInterface {

  /**
   * Unprepared exportables, keyed by entity UUID.
   *
   * Building an exportable from an entity is the expensive step. These are
   * kept as built and never handed out: every caller gets a clone, prepared
   * for the source and overrides it asked for.
   *
   * @var \Drupal\lark\Model\Exportable[]
   */
  protected array $exportableCache = [];

  /**
   * ExportableFactory constructor.
   *
   * @param \Drupal\Core\Entity\EntityRepositoryInterface $entityRepository
   *   Entity repository.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Entity type manager.
   * @param \Drupal\lark\Service\Utility\EntityUtility $entityUtility
   *   Entity utility service.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   File system service.
   * @param \Drupal\lark\Service\ImporterInterface $importer
   *   Importer service.
   * @param \Drupal\lark\Service\MetaOptionManager $metaOptionManager
   *   Meta option manager.
   * @param \Drupal\lark\Service\LarkSourceManager $sourceManager
   *   Source utility service.
   * @param \Drupal\lark\Service\Utility\StatusResolver $statusResolver
   *   Status resolver.
   */
  public function __construct(
    protected EntityRepositoryInterface $entityRepository,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityUtility $entityUtility,
    protected FileSystemInterface $fileSystem,
    protected ImporterInterface $importer,
    protected MetaOptionManager $metaOptionManager,
    protected LarkSourceManager $sourceManager,
    protected StatusResolver $statusResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function createFromEntity(ContentEntityInterface $entity): ExportableInterface {
    // Always built from the object given, so changes made to it since an
    // earlier lookup are exported.
    $this->exportableCache[$entity->uuid()] = new Exportable($entity);
    return $this->prepareExportable(clone $this->exportableCache[$entity->uuid()]);
  }

  /**
   * {@inheritdoc}
   */
  public function createFromEntityWithDependencies(string $entity_type_id, int $entity_id, ?LarkSourceInterface $source = NULL, array $meta_option_overrides = []): array {
    $entity = $this->entityTypeManager->getStorage($entity_type_id)
      ->load($entity_id);
    if (!$entity) {
      throw new LarkEntityNotFoundException("Entity of type {$entity_type_id} and ID {$entity_id} not found.");
    }

    if (!$entity->getEntityType()->get(EntityTypeInfo::IS_EXPORTABLE)) {
      throw new LarkEntityNotFoundException("Entity of type {$entity_type_id} and ID {$entity_id} is not a content entity.");
    }

    $exportables = [];
    $this->addEntityWithDependencies($exportables, $entity, $source, $meta_option_overrides);
    return $exportables;
  }

  /**
   * {@inheritdoc}
   */
  public function createFromEntitiesWithDependencies(array $entities, ?LarkSourceInterface $source = NULL, array $meta_option_overrides = []): array {
    $exportables = [];
    foreach ($entities as $entity) {
      $this->addEntityWithDependencies($exportables, $entity, $source, $meta_option_overrides);
    }

    return $exportables;
  }

  /**
   * Adds an entity and its dependencies to a list of exportables.
   *
   * Exportables already in the list keep their position and are not built
   * again, so a dependency shared by several entities is built once.
   *
   * @param \Drupal\lark\Model\ExportableInterface[] $exportables
   *   The list to add to, keyed by UUID, in dependency order.
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param \Drupal\lark\Entity\LarkSourceInterface|null $source
   *   The source to prepare the exportables for, if any.
   * @param array $meta_option_overrides
   *   Meta option overrides, keyed by UUID.
   */
  protected function addEntityWithDependencies(array &$exportables, ContentEntityInterface $entity, ?LarkSourceInterface $source, array $meta_option_overrides): void {
    $items = [];
    $items = $this->entityUtility->getEntityUuidEntityTypePairs($entity, $items);
    foreach ($items as $item_uuid => $item_entity_type_id) {
      if (isset($exportables[$item_uuid])) {
        continue;
      }

      /** @var \Drupal\Core\Entity\ContentEntityInterface $item_entity */
      $item_entity = $this->entityRepository->loadEntityByUuid($item_entity_type_id, $item_uuid);
      $exportables[$item_uuid] = $this->prepareExportable($this->newExportable($item_entity), $source, $meta_option_overrides);
    }
  }

  /**
   * Gets a new, unprepared exportable for an entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   *
   * @return \Drupal\lark\Model\Exportable
   *   An exportable the caller owns.
   */
  protected function newExportable(ContentEntityInterface $entity): Exportable {
    $uuid = $entity->uuid();

    // Callers pass entities as loaded from storage. Saving an entity replaces
    // the object its storage returns, so a different object means the kept
    // exportable may be out of date.
    if (!isset($this->exportableCache[$uuid]) || $this->exportableCache[$uuid]->entity() !== $entity) {
      $this->exportableCache[$uuid] = new Exportable($entity);
    }

    return clone $this->exportableCache[$uuid];
  }

  /**
   * {@inheritdoc}
   */
  public function createFromSource(string $source_id, string $uuid): ?ExportableInterface {
    /** @var \Drupal\lark\Entity\LarkSourceInterface $source */
    $source = $this->sourceManager->load($source_id);
    $collection = $this->importer->discoverSourceExports($source);
    return $collection->has($uuid) ? $this->createFromExportArray($collection->get($uuid), $source) : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function createFromSourceWithDependencies(string $source_id, string $root_uuid): array {
    /** @var \Drupal\lark\Entity\LarkSourceInterface $source */
    $source = $this->sourceManager->load($source_id);
    $collection = $this->importer->discoverSourceExport($source, $root_uuid);
    $exportables = [];
    foreach ($collection as $uuid => $export) {
      $exportables[$uuid] = $this->createFromExportArray($export, $source);
    }

    return $exportables;
  }

  /**
   * {@inheritdoc}
   */
  public function createFromExportArray(ExportArray $export, ?LarkSourceInterface $source = NULL): ExportableInterface {
    $entity = $this->entityRepository->loadEntityByUuid($export->entityTypeId(), $export->uuid());

    if (!$entity) {
      $entity = $this->entityTypeManager->getStorage($export->entityTypeId())
        ->create($export->fields('default'));
    }

    $exportable = $entity->isNew() ? new Exportable($entity) : $this->newExportable($entity);
    $this->prepareExportable($exportable, $source);

    // Override entity export values with source export values.
    $exportable
      ->setDependencies($export->dependencies())
      ->setOptions($export->options());

    // Set status in comparison to the sourceExportArray.
    $exportable->setStatus($this->statusResolver->resolveStatus($exportable));
    return $exportable;
  }

  /**
   * {@inheritdoc}
   */
  public function createFromUuid(string $uuid): ExportableInterface {
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type) {
      if (!$entity_type->get(EntityTypeInfo::IS_EXPORTABLE)) {
        continue;
      }

      $found = $this->entityTypeManager->getStorage($entity_type->id())
        ->loadByProperties([
          'uuid' => $uuid,
        ]);
      if ($found) {
        return $this->createFromEntity(reset($found));
      }
    }

    /** @var \Drupal\lark\Entity\LarkSourceInterface[] $sources */
    $sources = $this->sourceManager->loadByProperties([
      'status' => 1,
    ]);
    foreach ($sources as $source) {
      $exportable = $this->createFromSource($source->id(), $uuid);
      if ($exportable) {
        return $exportable;
      }
    }

    throw new LarkEntityNotFoundException("UUID not found in database nor source exports: {$uuid}");
  }

  /**
   * Prepares the exportable for use.
   *
   * @param \Drupal\lark\Model\ExportableInterface $exportable
   *   Exportable to prepare.
   * @param \Drupal\lark\Entity\LarkSourceInterface|null $source
   *   Pass in a Source to prepare the exportable specifically for that source.
   * @param array $meta_option_overrides
   *   Keyed by uuid.
   *
   * @return \Drupal\lark\Model\ExportableInterface
   *   The prepared exportable.
   */
  protected function prepareExportable(ExportableInterface $exportable, ?LarkSourceInterface $source = NULL, array $meta_option_overrides = []): ExportableInterface {
    $entity = $exportable->entity();

    // If no source was passed in, use the exportable's source.
    if (!$source && $exportable->getSource()) {
      $source = $exportable->getSource();
    }

    // If no source is set, attempt to find it amongst all sources.
    if (!$source) {
      $source = $this->sourceManager->resolveSource($exportable);
    }

    // If no source found, use the default source.
    if (!$source) {
      $source = $this->sourceManager->getDefaultSource();
    }

    // Set status once we have a source.
    $exportable->setSource($source);
    $exportable->setStatus($this->statusResolver->resolveStatus($exportable));

    // Prepare the export destination.
    $destination_directory = $source->getDestinationDirectory(
      $entity->getEntityTypeId(),
      $entity->bundle(),
    );
    $this->fileSystem->prepareDirectory($destination_directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);

    $destination_filepath = $source->getDestinationFilepath(
      $entity->getEntityTypeId(),
      $entity->bundle(),
      $exportable->getFilename(),
    );

    $exportable->setFilepath($destination_filepath);

    // Override exportable options.
    $uuid = $entity->uuid();
    foreach ($this->metaOptionManager->getInstances() as $meta_option) {
      if (!$meta_option->applies($entity)) {
        continue;
      }

      // Override meta options for the exportable. An empty override removes
      // the option.
      if (!array_key_exists($meta_option->id(), $meta_option_overrides[$uuid] ?? [])) {
        continue;
      }

      $override = $meta_option_overrides[$uuid][$meta_option->id()];
      if ($override) {
        $exportable->setOption($meta_option->id(), $override);
      }
      else {
        $options = $exportable->getOptions();
        unset($options[$meta_option->id()]);
        $exportable->setOptions($options);
      }
    }

    return $exportable;
  }

}
