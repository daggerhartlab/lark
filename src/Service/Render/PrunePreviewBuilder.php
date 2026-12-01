<?php

declare(strict_types=1);

namespace Drupal\lark\Service\Render;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\lark\Model\ExportArray;
use Drupal\lark\Model\ExportCollection;
use Drupal\lark\Service\ExportFileManager;

/**
 * Describes what pruning a source would remove, from its export files.
 *
 * The structure and the values come from the export files, since those are
 * what a prune removes. Field and bundle labels come from the site, with the
 * machine names in the files as the fallback.
 */
class PrunePreviewBuilder {

  use StringTranslationTrait;

  /**
   * Separates the parts of an export's place under its parent.
   */
  protected const string SEPARATOR = ' › ';

  /**
   * The longest excerpt shown for an export with no label.
   */
  protected const int EXCERPT_LENGTH = 80;

  /**
   * Field types an excerpt can be taken from.
   */
  protected const array TEXT_FIELD_TYPES = ['string', 'string_long', 'text', 'text_long', 'text_with_summary'];

  /**
   * Field definitions, keyed by entity type ID and bundle.
   *
   * @var array<string, \Drupal\Core\Field\FieldDefinitionInterface[]>
   */
  protected array $fieldDefinitions = [];

  public function __construct(
    protected ExportFileManager $exportFileManager,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected EntityTypeBundleInfoInterface $bundleInfo,
  ) {}

  /**
   * Works out what pruning would remove and keep.
   *
   * @param \Drupal\lark\Model\ExportCollection $collection
   *   Every export in the source.
   * @param string|null $target_uuid
   *   The UUID of the export to prune, or NULL to prune the whole source.
   *
   * @return array
   *   An array with the keys:
   *   - removed: rows for the exports that would be removed, as a tree in
   *     display order. Each has 'uuid', 'depth', 'place', 'label',
   *     'is_excerpt' (TRUE when the label is an excerpt of the export's text,
   *     or there is none), 'entity_type', 'bundle', 'files' (the export's
   *     file and its asset,
   *     as paths within the source) and 'repeat', which is TRUE when the
   *     export was already listed under another parent.
   *   - kept: rows for the dependencies that would stay because another
   *     export needs them. Each has 'uuid', 'place', 'label', 'is_excerpt',
   *     'entity_type', 'bundle', 'files' and 'needed_by', a list of labels.
   *   - blocked_by: labels of the exports that need the target, when it can't
   *     be removed. Empty otherwise.
   */
  public function preview(ExportCollection $collection, ?string $target_uuid): array {
    if ($target_uuid === NULL) {
      $candidates = $collection;
      $removal = $collection;
      $roots = $collection->getRootLevel()->map(fn (ExportArray $export) => $this->describe($export));
      asort($roots, SORT_NATURAL | SORT_FLAG_CASE);
      $roots = array_keys($roots);
    }
    else {
      $candidates = $collection->getWithDependencies($target_uuid);
      $removal = $this->exportFileManager->getRemovalSet($collection, $target_uuid);
      $roots = $collection->has($target_uuid) ? [$target_uuid] : [];
    }

    // Walk every candidate once, so a kept export knows its place too.
    $nodes = [];
    $listed = [];
    foreach ($roots as $root_uuid) {
      $root = $collection->get($root_uuid);
      $this->walk($collection, $root, 0, $this->bundleLabel($root->entityTypeId(), $root->bundle()), $nodes, $listed, []);
    }
    // Exports that depend on each other have no root; list them on their own.
    foreach ($candidates as $uuid => $export) {
      if (!isset($listed[$uuid])) {
        $this->walk($collection, $export, 0, $this->bundleLabel($export->entityTypeId(), $export->bundle()), $nodes, $listed, []);
      }
    }

    $preview = ['removed' => [], 'kept' => [], 'blocked_by' => []];
    $kept_listed = [];
    foreach ($nodes as $node) {
      /** @var \Drupal\lark\Model\ExportArray $export */
      $export = $node['export'];
      $row = [
        'uuid' => $export->uuid(),
        'place' => $node['place'],
        'label' => $this->describe($export),
        'is_excerpt' => $this->label($export) === '',
        'entity_type' => $export->entityTypeId(),
        'bundle' => $export->bundle(),
        'files' => $this->files($export),
      ];

      if ($removal->has($export->uuid())) {
        $preview['removed'][] = $row + ['depth' => $node['depth'], 'repeat' => $node['repeat']];
      }
      elseif (!isset($kept_listed[$export->uuid()])) {
        $kept_listed[$export->uuid()] = TRUE;
        $row['place'] = $node['path'];
        $row['needed_by'] = $this->labels($this->outermost($this->exportFileManager->findExportsDependingOn($collection->diff($removal), $export->uuid())));
        $preview['kept'][] = $row;
      }
    }

    if ($target_uuid !== NULL && $collection->has($target_uuid) && !$removal->has($target_uuid)) {
      $preview['blocked_by'] = $this->labels($this->outermost($this->exportFileManager->findExportsDependingOn($collection, $target_uuid)));
    }

    return $preview;
  }

  /**
   * Builds the render array for a preview.
   *
   * @param array $preview
   *   A preview from ::preview().
   *
   * @return array
   *   A render array.
   */
  public function build(array $preview): array {
    $build = [];

    if ($preview['blocked_by']) {
      $build['blocked'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--warning']],
        'heading' => [
          '#markup' => '<p>' . $this->t("This export can't be removed, because these exports still need it:") . '</p>',
        ],
        'list' => [
          '#theme' => 'item_list',
          '#items' => $preview['blocked_by'],
        ],
      ];
    }

    if ($preview['removed']) {
      $rows = [];
      foreach ($preview['removed'] as $row) {
        // The export being pruned is known by its label; what hangs off it is
        // known by where it sits.
        $is_root = $row['depth'] === 0;
        $label = $this->displayLabel($row);
        if ($row['repeat']) {
          $label = (string) $label === '' ? $this->t('Also listed above') : $this->t('@label (also listed above)', ['@label' => $label]);
        }
        $rows[] = [
          ['data' => $this->buildItem($row['depth'], $is_root ? $label : $row['place'], $is_root ? $row['place'] : $label)],
          ['data' => $this->buildFiles($row['files'])],
        ];
      }

      $build['removed'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['lark-prune-removed']],
        'heading' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#value' => $this->formatPlural(
            $this->countFiles($preview),
            'Will be removed (1 file)',
            'Will be removed (@count files)',
          ),
        ],
        'table' => [
          '#theme' => 'table',
          '#header' => [$this->t('Export'), $this->t('Files')],
          '#rows' => $rows,
          '#attributes' => ['class' => ['lark-prune-table']],
        ],
      ];
    }

    if ($preview['kept']) {
      $rows = [];
      foreach ($preview['kept'] as $row) {
        $rows[] = [
          ['data' => $this->buildItem(0, $this->displayLabel($row), $row['place'])],
          ['data' => $this->buildFiles($row['files'])],
          ['data' => ['#theme' => 'item_list', '#items' => $row['needed_by']]],
        ];
      }

      $build['kept'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['lark-prune-kept']],
        'heading' => [
          '#type' => 'html_tag',
          '#tag' => 'h2',
          '#value' => $this->formatPlural(
            count($preview['kept']),
            'Kept, still needed by another export (1 export)',
            'Kept, still needed by another export (@count exports)',
          ),
        ],
        'table' => [
          '#theme' => 'table',
          '#header' => [$this->t('Export'), $this->t('Files'), $this->t('Blocked from pruning. Needed by')],
          '#rows' => $rows,
          '#attributes' => ['class' => ['lark-prune-table']],
        ],
      ];
    }

    if ($build) {
      $build['#attached']['library'][] = 'lark/admin';
    }

    return $build;
  }

  /**
   * Counts the files a prune would delete.
   *
   * @param array $preview
   *   A preview from ::preview().
   *
   * @return int
   *   The number of export files and assets, each counted once.
   */
  public function countFiles(array $preview): int {
    $files = [];
    foreach ($preview['removed'] as $row) {
      $files = array_merge($files, $row['files']);
    }

    return count(array_unique($files));
  }

  /**
   * Gets a row's label as shown: an excerpt is quoted, a label is not.
   *
   * @param array $row
   *   A row from ::preview().
   *
   * @return string|\Stringable
   *   The text.
   */
  protected function displayLabel(array $row): string|\Stringable {
    return $row['is_excerpt'] && $row['label'] !== ''
      ? $this->t('“@excerpt”', ['@excerpt' => $row['label']])
      : $row['label'];
  }

  /**
   * Builds the cell that names an export.
   *
   * @param int $depth
   *   How deep the export is in the tree.
   * @param string|\Stringable $primary
   *   The text the export is known by. The secondary text takes its place
   *   when this is empty.
   * @param string|\Stringable $secondary
   *   Further text, shown smaller beneath it.
   *
   * @return array
   *   A render array.
   */
  protected function buildItem(int $depth, string|\Stringable $primary, string|\Stringable $secondary): array {
    if ((string) $primary === '') {
      $primary = $secondary;
      $secondary = '';
    }

    return [
      '#type' => 'inline_template',
      // The indentation is inline so the tree reads without the stylesheet.
      '#template' => '<div class="lark-prune-item" style="padding-inline-start: {{ depth * 1.5 }}rem">{% if depth %}<span class="lark-prune-item__branch" aria-hidden="true">↳</span> {% endif %}<span class="lark-prune-item__primary">{{ primary }}</span>{% if secondary %}<div class="lark-prune-item__secondary">{{ secondary }}</div>{% endif %}</div>',
      '#context' => ['depth' => $depth, 'primary' => $primary, 'secondary' => $secondary],
    ];
  }

  /**
   * Builds the cell that lists an export's files.
   *
   * @param string[] $files
   *   Paths within the source.
   *
   * @return array
   *   A render array.
   */
  protected function buildFiles(array $files): array {
    return [
      '#type' => 'inline_template',
      '#template' => '{% for file in files %}<div class="lark-prune-file"><code>{{ file }}</code></div>{% endfor %}',
      '#context' => ['files' => $files],
    ];
  }

  /**
   * Gets the files an export is made of.
   *
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export.
   *
   * @return string[]
   *   The export's file and, for a file entity whose asset was exported, the
   *   asset, as paths within the source: entity type, bundle and filename.
   */
  protected function files(ExportArray $export): array {
    $path = (string) ($export->getMeta('path') ?? '');
    if ($path === '') {
      return [];
    }

    $directory = dirname($path);
    $within_source = implode('/', array_slice(explode(DIRECTORY_SEPARATOR, $directory), -2));
    $files = [$within_source . '/' . basename($path)];
    if ($export->isFile() && $export->fileAssetFilename() && $export->fileAssetIsExported($directory)) {
      $files[] = $within_source . '/' . $export->fileAssetFilename();
    }

    return $files;
  }

  /**
   * Gets the text that identifies an export to a person.
   *
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export.
   *
   * @return string
   *   The value of the entity type's label field. For an entity type with no
   *   label field, such as a paragraph, an excerpt of the export's first text
   *   field. Empty when the export has neither.
   */
  public function describe(ExportArray $export): string {
    $label = $this->label($export);
    return $label === '' ? $this->excerpt($export) : $label;
  }

  /**
   * Gets the value of an export's label field.
   *
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export.
   *
   * @return string
   *   The label. Empty when the entity type has no label field or the export
   *   has no value for it.
   */
  protected function label(ExportArray $export): string {
    $entity_type = $this->entityTypeManager->getDefinition($export->entityTypeId(), FALSE);
    $label_key = $entity_type?->getKey('label');
    $label = $label_key ? ($export->getField($label_key)[0]['value'] ?? NULL) : NULL;
    return is_string($label) ? trim($label) : '';
  }

  /**
   * Gets an excerpt of the first text an export holds.
   *
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export.
   *
   * @return string
   *   Plain text from the first value of a configurable text field, cut to a
   *   readable length. Empty when there is none, or the site doesn't have the
   *   export's bundle.
   */
  protected function excerpt(ExportArray $export): string {
    $definitions = $this->getFieldDefinitions($export->entityTypeId(), $export->bundle());
    foreach ($export->fields() as $field_name => $items) {
      $definition = $definitions[$field_name] ?? NULL;
      if (
        !is_array($items)
        || !$definition
        || $definition->getFieldStorageDefinition()->isBaseField()
        || !in_array($definition->getType(), static::TEXT_FIELD_TYPES, TRUE)
      ) {
        continue;
      }

      foreach ($items as $item) {
        $text = is_array($item) ? ($item['value'] ?? NULL) : NULL;
        if (!is_string($text)) {
          continue;
        }

        $text = trim((string) preg_replace('/\s+/u', ' ', Html::decodeEntities(strip_tags($text))));
        if ($text !== '') {
          return Unicode::truncate($text, static::EXCERPT_LENGTH, TRUE, TRUE);
        }
      }
    }

    return '';
  }

  /**
   * Gets a line naming an export: its type, what describes it and its UUID.
   *
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export.
   *
   * @return string
   *   The line.
   */
  public function nameWithUuid(ExportArray $export): string {
    $label = $this->describe($export);
    return $label === ''
      ? (string) $this->t('@type (@uuid)', ['@type' => $export->entityTypeId(), '@uuid' => $export->uuid()])
      : (string) $this->t('@type: @label (@uuid)', [
        '@type' => $export->entityTypeId(),
        '@label' => $label,
        '@uuid' => $export->uuid(),
      ]);
  }

  /**
   * Names each export of a collection.
   *
   * @param \Drupal\lark\Model\ExportCollection $collection
   *   The exports.
   *
   * @return string[]
   *   One line per export.
   */
  protected function labels(ExportCollection $collection): array {
    return array_values($collection->map(fn (ExportArray $export) => $this->nameWithUuid($export)));
  }

  /**
   * Leaves out the exports that another export of the collection depends on.
   *
   * An export lists everything below it as a dependency, so a page and its
   * paragraph both depend on what the paragraph references. Naming the page
   * says more than naming both.
   *
   * @param \Drupal\lark\Model\ExportCollection $collection
   *   The exports.
   *
   * @return \Drupal\lark\Model\ExportCollection
   *   The exports no other export of the collection depends on.
   */
  protected function outermost(ExportCollection $collection): ExportCollection {
    $outermost = $collection->getRootLevel();
    // Exports that depend on each other have no outermost one.
    return $outermost->count() ? $outermost : $collection;
  }

  /**
   * Lists an export and its dependencies, depth first.
   *
   * @param \Drupal\lark\Model\ExportCollection $collection
   *   Every export in the source.
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export to list.
   * @param int $depth
   *   How deep the export is in the tree.
   * @param string $place
   *   The export's place under its parent.
   * @param array $nodes
   *   The list being built. Each node has 'export', 'depth', 'place', 'path'
   *   (the places from the root's dependency down to this export) and
   *   'repeat'.
   * @param array $listed
   *   UUIDs already listed, as keys.
   * @param string[] $path
   *   The places from the root's dependency down to the parent.
   */
  protected function walk(ExportCollection $collection, ExportArray $export, int $depth, string $place, array &$nodes, array &$listed, array $path): void {
    $repeat = isset($listed[$export->uuid()]);
    $path = $depth === 0 ? [] : [...$path, $place];
    $nodes[] = [
      'export' => $export,
      'depth' => $depth,
      'place' => $place,
      'path' => $path ? implode(static::SEPARATOR, $path) : $place,
      'repeat' => $repeat,
    ];

    // An export's dependencies are listed where it first appears.
    if ($repeat) {
      return;
    }
    $listed[$export->uuid()] = TRUE;

    foreach ($this->placeDependencies($collection, $export) as $dependency_uuid => $dependency_place) {
      $this->walk($collection, $collection->get($dependency_uuid), $depth + 1, $dependency_place, $nodes, $listed, $path);
    }
  }

  /**
   * Finds where an export's values refer to each of its dependencies.
   *
   * @param \Drupal\lark\Model\ExportCollection $collection
   *   Every export in the source.
   * @param \Drupal\lark\Model\ExportArray $export
   *   The export.
   *
   * @return string[]
   *   The place of each dependency that is in the source, keyed by UUID, in
   *   the order the export's fields refer to them. A reference field gives
   *   "Field › position › Bundle"; a dependency found in a text value, such as
   *   an embed, gives "Field › Bundle". One found nowhere is left to the
   *   dependency that needs it, or gives its bundle if none does.
   */
  protected function placeDependencies(ExportCollection $collection, ExportArray $export): array {
    $dependencies = array_filter(
      array_keys($export->dependencies()),
      fn ($uuid) => $uuid !== $export->uuid() && $collection->has((string) $uuid),
    );
    if (!$dependencies) {
      return [];
    }

    $bundle_label = function (string $uuid) use ($collection): string {
      $dependency = $collection->get($uuid);
      return $this->bundleLabel($dependency->entityTypeId(), $dependency->bundle());
    };

    $places = [];
    $fields_by_langcode = array_merge([$export->fields()], array_values($export->translations()));
    foreach ($fields_by_langcode as $fields) {
      foreach ($fields as $field_name => $items) {
        if (!is_array($items)) {
          continue;
        }

        $field_label = $this->fieldLabel($export->entityTypeId(), $export->bundle(), (string) $field_name);
        foreach (array_values($items) as $position => $item) {
          if (!is_array($item)) {
            continue;
          }

          $target_uuid = $item['target_uuid'] ?? NULL;
          if (is_string($target_uuid) && in_array($target_uuid, $dependencies, TRUE)) {
            $places[$target_uuid] ??= implode(static::SEPARATOR, [
              $field_label,
              $position + 1,
              $bundle_label($target_uuid),
            ]);
            continue;
          }

          foreach ($item as $value) {
            if (!is_string($value)) {
              continue;
            }
            foreach ($dependencies as $uuid) {
              if (!isset($places[$uuid]) && str_contains($value, (string) $uuid)) {
                $places[$uuid] = implode(static::SEPARATOR, [$field_label, $bundle_label((string) $uuid)]);
              }
            }
          }
        }
      }
    }

    // An export lists everything below it as a dependency. One its own values
    // don't refer to belongs under the dependency that needs it, if any.
    foreach ($dependencies as $uuid) {
      if (isset($places[$uuid])) {
        continue;
      }

      foreach ($dependencies as $other_uuid) {
        if ($other_uuid !== $uuid && $collection->get((string) $other_uuid)->hasDependency((string) $uuid)) {
          continue 2;
        }
      }

      $places[$uuid] = $bundle_label((string) $uuid);
    }

    return $places;
  }

  /**
   * Gets a field's label on this site, or its machine name.
   */
  protected function fieldLabel(string $entity_type_id, string $bundle, string $field_name): string {
    $definition = $this->getFieldDefinitions($entity_type_id, $bundle)[$field_name] ?? NULL;
    return $definition ? (string) $definition->getLabel() : $field_name;
  }

  /**
   * Gets a bundle's label on this site, or its machine name.
   */
  protected function bundleLabel(string $entity_type_id, string $bundle): string {
    if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
      return $bundle;
    }

    $label = $this->bundleInfo->getBundleInfo($entity_type_id)[$bundle]['label'] ?? NULL;
    return $label === NULL ? $bundle : (string) $label;
  }

  /**
   * Gets a bundle's field definitions, or none if the site doesn't have it.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface[]
   *   Field definitions keyed by field name.
   */
  protected function getFieldDefinitions(string $entity_type_id, string $bundle): array {
    $key = $entity_type_id . ':' . $bundle;
    if (!isset($this->fieldDefinitions[$key])) {
      $entity_type = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      $known = $entity_type
        && $entity_type->entityClassImplements(FieldableEntityInterface::class)
        && isset($this->bundleInfo->getBundleInfo($entity_type_id)[$bundle]);
      $this->fieldDefinitions[$key] = $known ? $this->entityFieldManager->getFieldDefinitions($entity_type_id, $bundle) : [];
    }

    return $this->fieldDefinitions[$key];
  }

}
