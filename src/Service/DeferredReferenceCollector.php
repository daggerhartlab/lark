<?php

declare(strict_types=1);

namespace Drupal\lark\Service;

/**
 * Collects the fields whose references could not be resolved during an import.
 *
 * Field type handlers record a field here when they save a placeholder for a
 * reference whose target doesn't exist yet. The importer takes the records at
 * the end of its run and asks the handlers to resolve them.
 *
 * @see \Drupal\lark\Plugin\Lark\DeferredReferenceHandlerInterface
 */
class DeferredReferenceCollector {

  /**
   * Field names keyed by host entity type ID, then host UUID, then field name.
   *
   * @var array<string, array<string, array<string, string>>>
   */
  protected array $records = [];

  /**
   * Records a field holding an unresolved reference.
   *
   * @param string $entity_type_id
   *   The entity type ID of the entity holding the field.
   * @param string $uuid
   *   The UUID of the entity holding the field.
   * @param string $field_name
   *   The field name.
   */
  public function add(string $entity_type_id, string $uuid, string $field_name): void {
    $this->records[$entity_type_id][$uuid][$field_name] = $field_name;
  }

  /**
   * Returns the recorded fields and forgets them.
   *
   * @return array<string, array<string, string[]>>
   *   Field names, keyed by host entity type ID and then host UUID.
   */
  public function takeAll(): array {
    $records = [];
    foreach ($this->records as $entity_type_id => $hosts) {
      foreach ($hosts as $uuid => $field_names) {
        $records[$entity_type_id][$uuid] = array_values($field_names);
      }
    }

    $this->records = [];
    return $records;
  }

}
