<?php

declare(strict_types=1);

namespace Drupal\lark\Service;

use Drupal\Core\Archiver\ArchiveTar;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\Core\Entity\SynchronizableInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Installer\InstallerKernel;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lark\Exception\LarkImportException;
use Drupal\lark\Model\ExportArray;
use Drupal\lark\Entity\LarkSourceInterface;
use Drupal\lark\Model\ExportCollection;
use Drupal\lark\Plugin\Lark\DeferredReferenceHandlerInterface;
use Drupal\lark\Routing\EntityTypeInfo;

/**
 * Import entities and their dependencies.
 *
 * This service is aware of the export data structure and knows how to extract
 * the necessary information to create or update entities based on the data.
 */
class Importer implements ImporterInterface {

  use StringTranslationTrait;

  /**
   * Discovered export collections, keyed by source id.
   *
   * @var \Drupal\lark\Model\ExportCollection[]
   */
  protected array $discoveryCache = [];

  /**
   * LarkEntityImporter constructor.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager service.
   * @param \Drupal\lark\Service\EntityUpdaterInterface $upserter
   *   Service for upserting entities.
   * @param \Drupal\lark\Service\ExportFileManager $exportFileManager
   *   Service for discovering exports.
   * @param \Drupal\lark\Service\FieldTypeHandlerManagerInterface $fieldTypeManager
   *   The lark field type handler plugin manager.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager service.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger service.
   * @param \Drupal\lark\Service\MetaOptionManager $metaOptionManager
   *   Meta options manager.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger service.
   * @param \Drupal\lark\Service\LarkSourceManager $sourceManager
   *   The source manager service.
   * @param \Drupal\lark\Service\DeferredReferenceCollector $deferredReferences
   *   The fields whose references are resolved when the run ends.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityUpdaterInterface $upserter,
    protected ExportFileManager $exportFileManager,
    protected FieldTypeHandlerManagerInterface $fieldTypeManager,
    protected FileSystemInterface $fileSystem,
    protected LanguageManagerInterface $languageManager,
    protected LoggerChannelInterface $logger,
    protected MetaOptionManager $metaOptionManager,
    protected MessengerInterface $messenger,
    protected LarkSourceManager $sourceManager,
    protected DeferredReferenceCollector $deferredReferences,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function importSourcesAll(bool $show_messages = TRUE): void {
    /** @var \Drupal\lark\Entity\LarkSourceInterface[] $sources */
    $sources = $this->sourceManager->loadByProperties([
      'status' => 1,
    ]);

    foreach ($sources as $source) {
      $this->importFromSource($source, $show_messages);
    }

    // Once, after the last source, so references between sources resolve.
    $this->resolveDeferredReferences($show_messages);
  }

  /**
   * {@inheritdoc}
   */
  public function importSource(string $source_id, bool $show_messages = TRUE): void {
    /** @var \Drupal\lark\Entity\LarkSourceInterface $source */
    $source = $this->sourceManager->load($source_id);
    $this->importFromSource($source, $show_messages);
    $this->resolveDeferredReferences($show_messages);
  }

  /**
   * Imports every export in a source, leaving deferred references unresolved.
   *
   * @param \Drupal\lark\Entity\LarkSourceInterface $source
   *   The source, which doesn't need to be saved.
   * @param bool $show_messages
   *   Whether to show messages.
   */
  protected function importFromSource(LarkSourceInterface $source, bool $show_messages): void {
    $collection = $this->discoverSourceExports($source);

    try {
      $this->upsertEntities($collection);
      $this->validateImportResults($collection, $show_messages);
    }
    catch (\Exception $exception) {
      if ($show_messages) {
        $this->messenger->addError($exception->getMessage());
      }
      $this->logger->error($exception->getMessage());
    }
  }

  /**
   * {@inheritdoc}
   */
  public function importArchive(string $path_to_archive, bool $show_messages = TRUE): void {
    // Extract to an unsaved source of its own, so imports never share a
    // directory or cached discovery.
    $suffix = bin2hex(random_bytes(8));
    $source = $this->sourceManager->getTmpSource();
    $source->set('id', '_tmp_archive_' . $suffix);
    $source->setDirectory($source->directory() . DIRECTORY_SEPARATOR . 'lark-archive-' . $suffix);
    $directory = $source->directoryProcessed();

    try {
      $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $this->fileSystem->copy($path_to_archive, $directory, FileExists::Replace);
      $path_to_archive = $directory . DIRECTORY_SEPARATOR . basename($path_to_archive);
      $archive = new ArchiveTar($path_to_archive);
      $archive->extract($directory);
      $this->importFromSource($source, $show_messages);
      $this->resolveDeferredReferences($show_messages);
    }
    catch (\Exception $exception) {
      if ($show_messages) {
        $this->messenger->addError($exception->getMessage());
      }
      $this->logger->error($exception->getMessage());
    }
    finally {
      $this->fileSystem->deleteRecursive($directory);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function importSourceExport(string $source_id, string $uuid, bool $show_messages = TRUE): void {
    $source = $this->sourceManager->load($source_id);
    $collection = $this->discoverSourceExport($source, $uuid);
    if (!$collection->has($uuid)) {
      $message = $this->t('No export found with UUID @uuid in source @source.', [
        '@uuid' => $uuid,
        '@source' => $source->id(),
      ]);
      if ($show_messages) {
        $this->messenger->addError($message);
      }
      $this->logger->error($message);
      return;
    }

    try {
      $this->upsertEntities($collection);
      $this->validateImportResults($collection, $show_messages);
    }
    catch (\Exception $exception) {
      if ($show_messages) {
        $this->messenger->addError($exception->getMessage());
      }
      $this->logger->error($exception->getMessage());
    }

    $this->resolveDeferredReferences($show_messages);
  }

  /**
   * {@inheritdoc}
   */
  public function importSourceExports(string $source_id, array $uuids, bool $show_messages = TRUE): void {
    if (!$uuids) {
      return;
    }

    $source = $this->sourceManager->load($source_id);
    $collection = new ExportCollection();
    $missing = [];

    foreach ($uuids as $uuid) {
      $discovered = $this->discoverSourceExport($source, $uuid);
      if (!$discovered->has($uuid)) {
        $missing[] = $uuid;
        continue;
      }

      // merge() preserves the position an export already holds, so a
      // dependency placed by an earlier UUID is not pushed later by this one.
      $collection->merge($discovered);
    }

    if ($missing) {
      $message = $this->t('No export found in source @source for: @uuids', [
        '@source' => $source->id(),
        '@uuids' => implode(', ', $missing),
      ]);
      if ($show_messages) {
        $this->messenger->addWarning($message);
      }
      $this->logger->warning($message);
    }

    if (count($collection) === 0) {
      return;
    }

    try {
      $this->upsertEntities($collection);
      $this->validateImportResults($collection, $show_messages, TRUE, $source->label());
    }
    catch (\Exception $exception) {
      if ($show_messages) {
        $this->messenger->addError($exception->getMessage());
      }
      $this->logger->error($exception->getMessage());
    }

    $this->resolveDeferredReferences($show_messages);
  }

  /**
   * {@inheritdoc}
   */
  public function discoverSourceExports(LarkSourceInterface $source): ExportCollection {
    if (array_key_exists($source->id(), $this->discoveryCache)) {
      return $this->discoveryCache[$source->id()];
    }

    $this->discoveryCache[$source->id()] = $this->exportFileManager->discoverExports($source->directoryProcessed());
    return $this->discoveryCache[$source->id()];
  }

  /**
   * {@inheritdoc}
   */
  public function discoverSourceExport(LarkSourceInterface $source, string $uuid): ExportCollection {
    return $this->discoverSourceExports($source)->getWithDependencies($uuid);
  }

  /**
   * Validate import results.
   *
   * @param \Drupal\lark\Model\ExportCollection $collection
   *   Lark source exports data.
   * @param bool $show_messages
   *   Whether to show messages.
   * @param bool $bulk
   *   Whether this is a bulk import (multiple starting UUIDs, such as a
   *   menu's links). When TRUE, per-entity messenger output is replaced with
   *   a single summary message and per-entity logging drops to debug level,
   *   so importing hundreds of entities from one button press does not
   *   flood the messages area and watchdog. Single-entity imports keep their
   *   existing per-entity messenger and logger output.
   * @param string|null $source_label
   *   The source label to use in the bulk summary message.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  protected function validateImportResults(ExportCollection $collection, bool $show_messages, bool $bulk = FALSE, ?string $source_label = NULL): void {
    $imported_count = 0;
    $failures = [];

    foreach ($collection as $uuid => $export) {
      $entity_type = $export->entityTypeId();
      $entity = $this->entityTypeManager->getStorage($entity_type)->loadByProperties(['uuid' => $uuid]);
      if ($entity) {
        $entity = reset($entity);
        $message = $this->t('Imported @entity_type "@label" as "@entity_id".', [
          '@entity_type' => $entity_type,
          '@label' => $entity->label(),
          '@entity_id' => $entity->id(),
        ]);

        $imported_count++;
        if ($bulk) {
          $this->logger->debug($message);
        }
        else {
          if ($show_messages) {
            $this->messenger->addMessage($message);
          }
          $this->logger->notice($message);
        }
      }
      else {
        $message = $this->t('Failed to import @entity_type with UUID @uuid.', [
          '@entity_type' => $entity_type,
          '@uuid' => $uuid,
        ]);

        if ($bulk) {
          $failures[] = $message;
          $this->logger->debug($message);
        }
        else {
          if ($show_messages) {
            $this->messenger->addError($message);
          }
          $this->logger->error($message);
        }
      }
    }

    if (!$bulk) {
      return;
    }

    if ($imported_count > 0) {
      $summary = $this->formatPlural(
        $imported_count,
        'Imported 1 entity from @source.',
        'Imported @count entities from @source.',
        ['@source' => $source_label ?? '']
      );
      if ($show_messages) {
        $this->messenger->addStatus($summary);
      }
      $this->logger->notice($summary);
    }

    if ($failures) {
      $error_summary = $this->formatPlural(
        count($failures),
        '1 entity failed to import from @source.',
        '@count entities failed to import from @source.',
        ['@source' => $source_label ?? '']
      );
      if ($show_messages) {
        $this->messenger->addError($error_summary);
      }
      $this->logger->error($error_summary . ' ' . implode(' ', $failures));
    }
  }

  /**
   * Imports content entities from disk.
   *
   * @param \Drupal\lark\Model\ExportCollection $collection
   *   The source exports data, which has information on the entities to create
   *   in the necessary dependency order.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  protected function upsertEntities(ExportCollection $collection): void {
    if (count($collection) === 0) {
      return;
    }

    foreach ($collection as $discovered_export) {
      // Importing changes the export's values. Work on a copy, so the
      // discovered exports stay as their files are.
      $export = clone $discovered_export;
      $this->validateExport($export);
      $this->normalizeDefaultLanguage($export);
      // A field type handler can save a new entity before its values are set,
      // to get its ID, so the entity is created with its label.
      $label_key = $this->entityTypeManager->getDefinition($export->entityTypeId())->getKey('label');
      $label = $label_key ? ($export->getField($label_key)[0]['value'] ?? NULL) : NULL;
      $entity = $this->upserter->getOrCreateEntity(
        $export->uuid(),
        $export->entityTypeId(),
        $export->bundle(),
        $export->defaultLangcode(),
        is_string($label) ? $label : NULL,
      );

      $this->processValuesForImport($entity, $export);
      $this->upserter->setEntityValues($entity, $export);

      // Allow meta options to act immediately before saving.
      foreach ($this->metaOptionManager->getInstances() as $meta_option) {
        if ($meta_option->applies($entity)) {
          $meta_option->preImportSave($entity, $export);
        }
      }

      // @todo Validate the entity before saving, once the "modified by another
      //   user" issue is understood.
      $entity->save();
    }
  }

  /**
   * Resolves the references that were deferred during this run.
   *
   * An entity can be saved before an entity it softly references, such as the
   * target of a link. Its field type handler saves a placeholder and records
   * the field; by now every entity of the run exists, so the placeholders that
   * can be resolved are, and the rest are reported.
   *
   * @param bool $show_messages
   *   Whether to show messages.
   */
  protected function resolveDeferredReferences(bool $show_messages): void {
    foreach ($this->deferredReferences->takeAll() as $entity_type_id => $hosts) {
      foreach ($hosts as $uuid => $field_names) {
        try {
          $this->resolveDeferredReferencesOnEntity($entity_type_id, (string) $uuid, $field_names, $show_messages);
        }
        catch (\Exception $exception) {
          $message = $this->t('Failed to resolve the references of @entity_type @uuid: @error', [
            '@entity_type' => $entity_type_id,
            '@uuid' => $uuid,
            '@error' => $exception->getMessage(),
          ]);
          if ($show_messages) {
            $this->messenger->addError($message);
          }
          $this->logger->error($message);
        }
      }
    }
  }

  /**
   * Resolves the deferred references of one entity, and saves it if needed.
   *
   * @param string $entity_type_id
   *   The entity type ID.
   * @param string $uuid
   *   The entity's UUID.
   * @param string[] $field_names
   *   The fields holding deferred references.
   * @param bool $show_messages
   *   Whether to show messages.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  protected function resolveDeferredReferencesOnEntity(string $entity_type_id, string $uuid, array $field_names, bool $show_messages): void {
    $entities = $this->entityTypeManager->getStorage($entity_type_id)->loadByProperties(['uuid' => $uuid]);
    $entity = reset($entities);
    if (!$entity instanceof ContentEntityInterface) {
      return;
    }

    $changed = FALSE;
    $unresolved = [];
    foreach ($field_names as $field_name) {
      if (!$entity->hasField($field_name)) {
        continue;
      }

      // An untranslatable field holds the same values in every translation.
      $langcodes = $entity->getFieldDefinition($field_name)->isTranslatable()
        ? array_keys($entity->getTranslationLanguages())
        : [$entity->getUntranslated()->language()->getId()];

      foreach ($langcodes as $langcode) {
        $field = $entity->getTranslation($langcode)->get($field_name);
        foreach ($this->fieldTypeManager->getInstancesByFieldType($field->getFieldDefinition()->getType()) as $handler) {
          if (!$handler instanceof DeferredReferenceHandlerInterface) {
            continue;
          }

          $changed = $handler->resolveDeferredReferences($field) || $changed;
          foreach ($handler->getDeferredReferences($field) as $target_uuid => $target_entity_type_id) {
            $unresolved[$field_name][$target_uuid] = $target_entity_type_id;
          }
        }
      }
    }

    if ($changed) {
      // Saved in place: a new revision would leave references to this
      // revision pointing at the placeholder, and a syncing save keeps the
      // imported changed time.
      if ($entity instanceof RevisionableInterface) {
        $entity->setNewRevision(FALSE);
      }
      if ($entity instanceof SynchronizableInterface) {
        $entity->setSyncing(TRUE);
      }
      $entity->save();
    }

    foreach ($unresolved as $field_name => $targets) {
      foreach ($targets as $target_uuid => $target_entity_type_id) {
        $message = $this->t('Unresolved reference: no @entity_type with UUID @uuid for field @field on @host_type @host_uuid. It is saved without a destination until that entity is imported.', [
          '@entity_type' => $target_entity_type_id,
          '@uuid' => $target_uuid,
          '@field' => $field_name,
          '@host_type' => $entity_type_id,
          '@host_uuid' => $uuid,
        ]);
        if ($show_messages) {
          $this->messenger->addWarning($message);
        }
        $this->logger->warning($message);
      }
    }
  }

  /**
   * Validate a single export array.
   *
   * @param \Drupal\lark\Model\ExportArray $export
   *   Decoded yaml export data.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  protected function validateExport(ExportArray $export): void {
    if (empty($export->uuid())) {
      throw new LarkImportException('The uuid metadata must be specified as [_meta][uuid].');
    }
    if (empty($export->entityTypeId())) {
      throw new LarkImportException('The entity type metadata must be specified as [_meta][entity_type].');
    }
    if (empty($export->bundle())) {
      throw new LarkImportException('The bundle metadata must be specified as [_meta][bundle].');
    }
    if (empty($export->path())) {
      throw new LarkImportException('The export file yaml path must be specified as [_meta][path].');
    }
    if (empty($export->defaultLangcode())) {
      throw new LarkImportException('The default_langcode metadata must be specified as [_meta][default_langcode].');
    }

    $entity_type = $this->entityTypeManager->getDefinition($export->entityTypeId());
    /** @var \Drupal\Core\Entity\EntityTypeInterface $entity_type */
    if (!$entity_type->get(EntityTypeInfo::IS_EXPORTABLE)) {
      throw new LarkImportException("Only content entities can be imported. Export {$export->uuid()} is a '{$export->entityTypeId()}'.");
    }
  }

  /**
   * Verifies that the site knows the default language of the normalized entity.
   *
   * Will attempt to switch to an alternative translation or just import it
   * with the site default language.
   *
   * @param \Drupal\lark\Model\ExportArray $export
   *   The normalized entity data.
   */
  protected function normalizeDefaultLanguage(ExportArray $export) {
    $default_langcode = $export->defaultLangcode();
    $default_language = $this->languageManager->getDefaultLanguage();
    // Check the language. If the default language isn't known, import as one
    // of the available translations if one exists with those values. If none
    // exists, create the entity in the default language.
    // During the installer, when installing with an alternative language,
    // `en` is still the default when modules are installed so check the
    // default language instead.
    if (!$this->languageManager->getLanguage($default_langcode) || (InstallerKernel::installationAttempted() && $default_language->getId() !== $default_langcode)) {
      $use_default = TRUE;
      foreach ($export->translations() as $langcode => $translation_data) {
        if ($this->languageManager->getLanguage($langcode)) {
          $export->setDefaultLangcode($langcode);
          $export->setFields(\array_merge($export->fields('default'), $translation_data));
          $export->unsetTranslation($langcode);
          $use_default = FALSE;
          break;
        }
      }

      if ($use_default) {
        $export->setDefaultLangcode($default_language->getId());
      }
    }
  }

  /**
   * Allow lark field type plugins to alter the import values.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity being imported.
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export data.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   */
  protected function processValuesForImport(ContentEntityInterface $entity, ExportArray $export) {
    foreach ($export->fields('default') as $field_name => $values) {
      if (is_array($values) && $entity->hasField($field_name)) {
        $field = $entity->get($field_name);
        $value = $this->fieldTypeManager->alterImportValues($export->getField($field_name), $field);
        $export->setField($field_name, $value);
      }
    }

    foreach ($export->translations() as $langcode => $translation) {
      foreach ($translation as $field_name => $values) {
        if (is_array($values) && $entity->hasField($field_name)) {
          $field = $entity->get($field_name);
          $value = $this->fieldTypeManager->alterImportValues($export->getField($field_name, $langcode), $field);
          $export->setField($field_name, $value, $langcode);
        }
      }
    }
  }

}
