<?php

namespace Drupal\lark\Service\Utility;

use Drupal\Component\Diff\Diff;
use Drupal\Component\Serialization\Yaml;
use Drupal\lark\Model\ExportableStatus;
use Drupal\lark\Model\ExportableInterface;
use Drupal\lark\Model\LarkSettings;
use Drupal\lark\Service\LarkSourceManager;

/**
 * Determines the status of an exportable entity.
 *
 * Also prepares exports for comparison.
 */
class StatusResolver {

  /**
   * StatusResolver constructor.
   *
   * @param \Drupal\lark\Service\LarkSourceManager $sourceManager
   *   The source resolver.
   * @param \Drupal\lark\Model\LarkSettings $larkSettings
   *   The lark settings.
   */
  public function __construct(
    protected LarkSourceManager $sourceManager,
    protected LarkSettings $larkSettings,
  ) {}

  /**
   * Determine the status of an exportable relative to the Source's ExportArray.
   *
   * @param \Drupal\lark\Model\ExportableInterface $exportable
   *   The exportable entity.
   *
   * @return \Drupal\lark\Model\ExportableStatus
   *   The status code.
   *
   * @throws \Drupal\Component\Plugin\Exception\PluginException
   */
  public function resolveStatus(ExportableInterface $exportable): ExportableStatus {
    $entity = $exportable->entity();
    $source = $this->sourceManager->resolveSource($exportable);

    if (!$source) {
      return ExportableStatus::NotExported;
    }

    // Set the source since we took the trouble of finding it. This will also
    // set the sourceExportArray on the exportable.
    if (!$exportable->getSource()) {
      $exportable->setSource($source);
    }

    if ($entity->isNew()) {
      return ExportableStatus::NotImported;
    }

    $sourceExportArray = $exportable->getSourceExportArray();

    // The database doesn't store our meta options, and during a diff they
    // wouldn't have changed.
    if ($sourceExportArray->options()) {
      $exportable->setOptions($sourceExportArray->options());
    }

    $left = $sourceExportArray->cleanArray();
    $left = $this->processExportArrayForComparison($left);
    $right = $this->processExportArrayForComparison($exportable->toArray());

    if ($left === $right) {
      return ExportableStatus::InSync;
    }

    return ExportableStatus::OutOfSync;
  }

  /**
   * Convert an exportable entity to a diff object.
   *
   * @param \Drupal\lark\Model\ExportableInterface $exportable
   *   The exportable entity.
   *
   * @return \Drupal\Component\Diff\Diff
   *   The diff object.
   */
  public function exportableToDiff(ExportableInterface $exportable): Diff {
    // Process for comparison.
    $left_array = $this->processExportArrayForComparison($exportable->getSourceExportArray()->cleanArray());
    $right_array = $this->processExportArrayForComparison($exportable->toArray());

    return new Diff(
      explode("\n", Yaml::encode($left_array)),
      explode("\n", Yaml::encode($right_array))
    );
  }

  /**
   * Processes the export array for comparison.
   *
   * Removes values that differ from one environment to another.
   *
   * @param array $array
   *   The export array.
   *
   * @return array
   *   The processed export array.
   */
  protected function processExportArrayForComparison(array $array): array {
    // Exports from Lark 2.2 and earlier recorded the entity's ID and label.
    unset($array['_meta']['entity_id'], $array['_meta']['label']);
    $array = $this->removeReferenceIds($array);
    $this->deepUnsetAll($array, $this->larkSettings->ignoredComparisonKeysArray());
    return $array;
  }

  /**
   * Removes database IDs from reference properties.
   *
   * Exports from Lark 2.2 and earlier recorded them; they differ between
   * environments.
   *
   * @param array $data
   *   Export data.
   *
   * @return array
   *   The data without IDs, and without reference properties left empty.
   */
  protected function removeReferenceIds(array $data): array {
    foreach ($data as $key => $value) {
      if (!is_array($value)) {
        continue;
      }

      if ($key === 'original_values') {
        unset($value['target_id'], $value['target_revision_id'], $value['pid']);
        if (!$value) {
          unset($data[$key]);
          continue;
        }
      }

      $data[$key] = $this->removeReferenceIds($value);
    }

    return $data;
  }

  /**
   * Unsets all array keys and object properties of the given names.
   *
   * @param array $data
   *   An iterable object or array to modify.
   * @param string[] $fields
   *   The names of the keys or properties to remove.
   */
  protected function deepUnsetAll(array &$data, array $fields): void {
    foreach ($fields as &$f) {
      unset($data[$f]);
    }

    foreach ($data as &$value) {
      if (is_array($value)) {
        $this->deepUnsetAll($value, $fields);
      }
    }
  }

}
