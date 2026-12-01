<?php

declare(strict_types=1);

namespace Drupal\lark\Plugin\Lark\FieldTypeHandler;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\lark\Attribute\LarkFieldTypeHandler;
use Drupal\lark\Plugin\Lark\DeferredReferenceHandlerInterface;
use Drupal\lark\Plugin\Lark\FieldTypeHandlerBase;
use Drupal\lark\Routing\EntityTypeInfo;
use Drupal\lark\Service\DeferredReferenceCollector;
use Drupal\path_alias\AliasManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Makes link field URIs portable across environments.
 *
 * A link stored as 'entity:node/773' carries a local entity ID that means
 * nothing anywhere else. On export the ID is swapped for the target's UUID and
 * the target is annotated; on import it is swapped back for the local ID.
 *
 * The target is recorded as a *soft reference*, never a dependency. A node
 * whose link points at a page absent from this environment is still a complete,
 * valid node, so the target must not be dragged into the export set.
 *
 * A link imported before its target is saved as a placeholder: a URI that
 * renders as plain text, with the target kept in the item's options. The
 * placeholder is resolved at the end of the import run if the target has been
 * imported by then, or by a later import of the entity holding the link. It
 * exports as the portable URI it was imported from.
 *
 * Core's link widget doesn't keep link options, so saving the edit form of an
 * entity holding a placeholder leaves a plain '<nolink>' link. Its export on
 * another site still holds the target.
 */
#[LarkFieldTypeHandler(
  id: 'link_handler',
  label: new TranslatableMarkup('Link Handler'),
  description: new TranslatableMarkup('Handles link fields.'),
  fieldTypes: ['link'],
)]
class LinkHandler extends FieldTypeHandlerBase implements DeferredReferenceHandlerInterface {

  /**
   * The link option holding the target of a link saved as a placeholder.
   *
   * Its value has the keys 'entity_type', 'uuid' and 'scheme'.
   */
  public const string DEFERRED_TARGET_OPTION = 'lark_target';

  /**
   * The URI saved for a link whose target doesn't exist.
   */
  public const string PLACEHOLDER_URI = 'route:<nolink>';

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    EntityTypeManagerInterface $entityTypeManager,
    EntityRepositoryInterface $entityRepository,
    LoggerChannelFactoryInterface $loggerFactory,
    protected ?AliasManagerInterface $aliasManager = NULL,
    protected ?DeferredReferenceCollector $deferredReferences = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $entityTypeManager, $entityRepository, $loggerFactory);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('entity.repository'),
      $container->get(LoggerChannelFactoryInterface::class),
      // path_alias is an optional core module, while this handler runs wherever
      // the 'link' field type exists. Without it there are no aliases to
      // resolve, so alias reference recording simply does not happen - the rest
      // of the handler is unaffected.
      $container->has(AliasManagerInterface::class) ? $container->get(AliasManagerInterface::class) : NULL,
      $container->get(DeferredReferenceCollector::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function alterExportValue(array $values, ContentEntityInterface $entity, FieldItemListInterface $field): array {
    foreach ($values as $delta => $item_value) {
      if (!isset($item_value['uri']) || !is_string($item_value['uri'])) {
        continue;
      }

      // The placeholder's target is Lark's own bookkeeping and is never
      // exported, including one left behind on a link that was changed since.
      $deferred = $this->getDeferredTarget($item_value);
      if (is_array($item_value['options'] ?? NULL)) {
        unset($values[$delta]['options'][self::DEFERRED_TARGET_OPTION]);
      }

      if ($deferred) {
        $values[$delta]['uri'] = $this->buildUri($deferred['scheme'], $deferred['entity_type'], $deferred['uuid']);
        $values[$delta]['target_uuid'] = $deferred['uuid'];
        $values[$delta]['target_entity_type'] = $deferred['entity_type'];
        continue;
      }

      $parsed = $this->parseUri($item_value['uri']);
      if (!$parsed) {
        continue;
      }

      $resolved = $this->resolveTarget($parsed);
      if (!$resolved) {
        continue;
      }

      $values[$delta]['uri'] = $this->buildUri($parsed['scheme'], $resolved['entity_type_id'], $resolved['uuid']);
      $values[$delta]['target_uuid'] = $resolved['uuid'];
      $values[$delta]['target_entity_type'] = $resolved['entity_type_id'];
    }

    return $values;
  }

  /**
   * {@inheritdoc}
   */
  public function alterImportValue(array $values, FieldItemListInterface $field): array {
    foreach ($values as $delta => $item_value) {
      // Values already holding a placeholder are resolved like annotated ones.
      $deferred = is_array($item_value) ? $this->getDeferredTarget($item_value) : NULL;
      if ($deferred) {
        $uuid = $deferred['uuid'];
        $entity_type_id = $deferred['entity_type'];
        $scheme = $deferred['scheme'];
        unset($values[$delta]['options'][self::DEFERRED_TARGET_OPTION]);
      }
      elseif (!empty($item_value['target_uuid']) && !empty($item_value['target_entity_type'])) {
        $uuid = $item_value['target_uuid'];
        $entity_type_id = $item_value['target_entity_type'];
        $scheme = str_starts_with((string) ($item_value['uri'] ?? ''), 'internal:/') ? 'internal' : 'entity';
      }
      else {
        continue;
      }

      // These are Lark's own annotations, not link field properties. They must
      // come off before the values reach the field or setting it will raise on
      // the unknown properties.
      unset($values[$delta]['target_uuid'], $values[$delta]['target_entity_type']);

      $target = $this->entityRepository->loadEntityByUuid($entity_type_id, $uuid);
      if ($target) {
        $values[$delta]['uri'] = $this->buildUri($scheme, $entity_type_id, (string) $target->id());
        continue;
      }

      // Link targets are soft references, so an entity whose target has not
      // been imported yet must still import, and must still render.
      $options = $values[$delta]['options'] ?? [];
      $options = is_array($options) ? $options : [];
      $options[self::DEFERRED_TARGET_OPTION] = [
        'entity_type' => $entity_type_id,
        'uuid' => $uuid,
        'scheme' => $scheme,
      ];
      $values[$delta]['options'] = $options;
      $values[$delta]['uri'] = self::PLACEHOLDER_URI;

      $host = $field->getEntity();
      $this->deferredReferences?->add($host->getEntityTypeId(), (string) $host->uuid(), $field->getName());
    }

    return $values;
  }

  /**
   * {@inheritdoc}
   */
  public function resolveDeferredReferences(FieldItemListInterface $field): bool {
    $changed = FALSE;
    foreach ($field as $item) {
      $value = $item->getValue();
      $deferred = $this->getDeferredTarget($value);
      if (!$deferred) {
        continue;
      }

      $target = $this->entityRepository->loadEntityByUuid($deferred['entity_type'], $deferred['uuid']);
      if (!$target) {
        continue;
      }

      unset($value['options'][self::DEFERRED_TARGET_OPTION]);
      $value['uri'] = $this->buildUri($deferred['scheme'], $deferred['entity_type'], (string) $target->id());
      $item->setValue($value);
      $changed = TRUE;
    }

    return $changed;
  }

  /**
   * {@inheritdoc}
   */
  public function getDeferredReferences(FieldItemListInterface $field): array {
    $references = [];
    foreach ($field as $item) {
      $deferred = $this->getDeferredTarget($item->getValue());
      if ($deferred) {
        $references[$deferred['uuid']] = $deferred['entity_type'];
      }
    }

    return $references;
  }

  /**
   * Gets the target of a link item saved as a placeholder.
   *
   * @param array $item_value
   *   The values of one link item.
   *
   * @return array|null
   *   Keys 'entity_type', 'uuid' and 'scheme' ('entity'|'internal'), or NULL
   *   when the item is not a placeholder: its URI is not the placeholder URI,
   *   or its options hold no target.
   */
  protected function getDeferredTarget(array $item_value): ?array {
    // A link whose URI was changed since is no longer a placeholder, even if
    // its options still hold the target.
    if (($item_value['uri'] ?? NULL) !== self::PLACEHOLDER_URI) {
      return NULL;
    }

    $options = $item_value['options'] ?? NULL;
    $deferred = is_array($options) ? ($options[self::DEFERRED_TARGET_OPTION] ?? NULL) : NULL;
    if (!is_array($deferred) || empty($deferred['entity_type']) || empty($deferred['uuid'])) {
      return NULL;
    }

    return [
      'entity_type' => (string) $deferred['entity_type'],
      'uuid' => (string) $deferred['uuid'],
      'scheme' => ($deferred['scheme'] ?? '') === 'internal' ? 'internal' : 'entity',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getFieldReferences(FieldItemListInterface $field): array {
    $langcode = $field->getEntity()->language()->getId();

    $references = [];
    foreach ($field as $item) {
      $deferred = $this->getDeferredTarget($item->getValue());
      if ($deferred) {
        $references[$deferred['uuid']] = $deferred['entity_type'];
        continue;
      }

      $uri = (string) ($item->uri ?? '');
      $parsed = $this->parseUri($uri) ?? $this->parseAliasUri($uri, $langcode);
      if (!$parsed) {
        continue;
      }

      $resolved = $this->resolveTarget($parsed);
      if ($resolved) {
        $references[$resolved['uuid']] = $resolved['entity_type_id'];
      }
    }

    return $references;
  }

  /**
   * Resolve an alias-based internal URI to an entity, for reference recording.
   *
   * An 'internal:/faqs' link is already portable: PathHandler exports a node's
   * path alias keyed by the path_alias entity's UUID and recreates it on
   * import, so the alias travels with the content. Entity IDs, by contrast,
   * are auto-increment and diverge between environments - which makes an alias
   * link *more* portable than 'entity:node/762', not less.
   *
   * What an alias link lacks is a recorded reference. Without one, a menu's
   * content dependencies are invisible in its export, a missing target imports
   * as a silent dead link rather than a logged warning, and the prune warning
   * cannot see the link at all. This method closes that gap by resolving the
   * alias purely to identify the target.
   *
   * The stored URI is deliberately never rewritten - see that this is called
   * only from getFieldReferences(), never from alterExportValue(). The editor
   * wrote an alias because they meant an alias.
   *
   * @param string $uri
   *   The stored URI.
   * @param string $langcode
   *   Language of the entity holding the field, so a translation resolves
   *   against its own language's aliases.
   *
   * @return array|null
   *   A parsed target in the same shape parseUri() returns, or NULL when the
   *   URI is not an alias, the alias does not resolve, or it resolves to
   *   something that is not a single-segment entity path.
   */
  protected function parseAliasUri(string $uri, string $langcode): ?array {
    // path_alias is optional; with no alias manager there is nothing to
    // resolve.
    if (!$this->aliasManager) {
      return NULL;
    }

    if (!str_starts_with($uri, 'internal:/') || $uri === 'internal:/') {
      return NULL;
    }

    $path = substr($uri, strlen('internal:'));

    // Strip any query string or fragment before resolving; '/faqs?x=1#y' is
    // still the /faqs alias.
    $path = preg_replace('/[?#].*$/', '', $path);
    if ($path === '' || $path === '/') {
      return NULL;
    }

    $internal_path = $this->aliasManager->getPathByAlias($path, $langcode);
    if ($internal_path === $path) {
      // No alias matched. Either a real internal path we already handle, or a
      // dead link - either way there is nothing new to resolve.
      return NULL;
    }

    // Re-use the existing, tested matcher on the resolved path. Multi-segment
    // canonical paths such as '/taxonomy/term/5' do not match, exactly as
    // 'internal:/taxonomy/term/5' does not match today - consistent rather
    // than surprising.
    return $this->parseUri('internal:' . $internal_path);
  }

  /**
   * Parse a URI that addresses an entity by local ID or by UUID.
   *
   * Handles 'entity:<entity_type>/<id>' and 'internal:/<entity_type>/<id>' in
   * both local-ID and UUID form. The UUID form is what a URI looks like after
   * export, and also what it still looks like after an import degrades
   * because its target was absent - recognising it here is what makes a
   * subsequent re-export idempotent instead of destructive. Everything else -
   * external URLs, 'route:' URIs, alias-based internal paths, and
   * multi-segment entity paths such as '/taxonomy/term/5' - returns NULL and
   * is left alone.
   *
   * @param string $uri
   *   The stored URI.
   *
   * @return array|null
   *   Keys 'scheme' ('entity'|'internal'), 'entity_type_id', 'identifier' and
   *   'identifier_type' ('id'|'uuid'), or NULL.
   */
  protected function parseUri(string $uri): ?array {
    $uuid = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    if (preg_match('#^entity:([a-z0-9_]+)/(\d+)$#', $uri, $matches)) {
      return [
        'scheme' => 'entity',
        'entity_type_id' => $matches[1],
        'identifier' => $matches[2],
        'identifier_type' => 'id',
      ];
    }

    if (preg_match('#^internal:/([a-z0-9_]+)/(\d+)$#', $uri, $matches)) {
      return [
        'scheme' => 'internal',
        'entity_type_id' => $matches[1],
        'identifier' => $matches[2],
        'identifier_type' => 'id',
      ];
    }

    if (preg_match('#^entity:([a-z0-9_]+)/(' . $uuid . ')$#', $uri, $matches)) {
      return [
        'scheme' => 'entity',
        'entity_type_id' => $matches[1],
        'identifier' => $matches[2],
        'identifier_type' => 'uuid',
      ];
    }

    if (preg_match('#^internal:/([a-z0-9_]+)/(' . $uuid . ')$#', $uri, $matches)) {
      return [
        'scheme' => 'internal',
        'entity_type_id' => $matches[1],
        'identifier' => $matches[2],
        'identifier_type' => 'uuid',
      ];
    }

    return NULL;
  }

  /**
   * Rebuild a URI in the given scheme.
   *
   * @param string $scheme
   *   Either 'entity' or 'internal'.
   * @param string $entity_type_id
   *   Target entity type ID.
   * @param string $identifier
   *   A local entity ID when writing for Drupal, a UUID when writing an export.
   *
   * @return string
   *   The URI.
   */
  protected function buildUri(string $scheme, string $entity_type_id, string $identifier): string {
    return $scheme === 'internal'
      ? "internal:/{$entity_type_id}/{$identifier}"
      : "entity:{$entity_type_id}/{$identifier}";
  }

  /**
   * Resolve a parsed URI to the reference it should record.
   *
   * ID-form identifiers are resolved by loading the entity locally, exactly
   * as before. UUID-form identifiers are resolved with
   * EntityRepositoryInterface::loadEntityByUuid(); when that target is not
   * found locally the reference is still returned, built from the UUID and
   * entity type already in the URI, so that a link degraded by a prior
   * import keeps its annotations and its `_meta.references` entry across a
   * re-export instead of losing them.
   *
   * @param array $parsed
   *   The result of parseUri().
   *
   * @return array|null
   *   Keys 'uuid', 'entity_type_id' and 'entity' (the loaded entity, or NULL
   *   when a UUID-form URI's target could not be loaded), or NULL when the
   *   entity type is unknown, not exportable, or (for ID-form URIs) the ID
   *   does not resolve to an entity.
   */
  protected function resolveTarget(array $parsed): ?array {
    if (!$this->isExportableEntityType($parsed['entity_type_id'])) {
      return NULL;
    }

    if ($parsed['identifier_type'] === 'uuid') {
      $entity = $this->entityRepository->loadEntityByUuid($parsed['entity_type_id'], $parsed['identifier']);
      return [
        'uuid' => $parsed['identifier'],
        'entity_type_id' => $parsed['entity_type_id'],
        'entity' => $entity,
      ];
    }

    $entity = $this->entityTypeManager->getStorage($parsed['entity_type_id'])->load($parsed['identifier']);
    if (!$entity) {
      return NULL;
    }

    return [
      'uuid' => $entity->uuid(),
      'entity_type_id' => $entity->getEntityTypeId(),
      'entity' => $entity,
    ];
  }

  /**
   * Whether an entity type is one Lark exports.
   *
   * @param string $entity_type_id
   *   Entity type ID parsed from the URI.
   *
   * @return bool
   *   TRUE if the type is known to Drupal and flagged exportable by Lark.
   */
  protected function isExportableEntityType(string $entity_type_id): bool {
    if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
      return FALSE;
    }

    return (bool) $this->entityTypeManager->getDefinition($entity_type_id)->get(EntityTypeInfo::IS_EXPORTABLE);
  }

}
