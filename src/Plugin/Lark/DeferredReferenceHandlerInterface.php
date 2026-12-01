<?php

declare(strict_types=1);

namespace Drupal\lark\Plugin\Lark;

use Drupal\Core\Field\FieldItemListInterface;

/**
 * For field type handlers that can resolve a reference after its host is saved.
 *
 * An entity can be imported before an entity it softly references, such as the
 * target of a link. A handler implementing this interface saves a placeholder
 * for such a reference in alterImportValue() and records the field with
 * \Drupal\lark\Service\DeferredReferenceCollector. When the import run ends,
 * the importer calls the handler again for each recorded field and saves the
 * host if anything was resolved.
 */
interface DeferredReferenceHandlerInterface {

  /**
   * Resolves the placeholders on a field whose targets now exist.
   *
   * Sets the resolved values on the field. The caller saves the entity.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $field
   *   The field, on a saved entity.
   *
   * @return bool
   *   TRUE if any value on the field was changed.
   */
  public function resolveDeferredReferences(FieldItemListInterface $field): bool;

  /**
   * Gets the targets of the placeholders a field still holds.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $field
   *   The field.
   *
   * @return array
   *   UUID : entity_type_id pairs.
   */
  public function getDeferredReferences(FieldItemListInterface $field): array;

}
