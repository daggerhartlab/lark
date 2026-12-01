# Changelog

All notable changes to this module are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this module adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.3.0] - 2026-12-01

### Added

- `DeferredReferenceHandlerInterface`, for field type handlers that resolve a
  reference after the entity holding it is saved, and the
  `DeferredReferenceCollector` service they record those fields with (#113).

### Changed

- Lark's administration pages moved from `/admin/lark` to
  `/admin/config/lark`, and its menu links from Content to Configuration.
  Lark Transaction's pages moved from
  `/admin/config/development/lark/transactions` to
  `/admin/config/lark/transactions`. Route names are unchanged. The earlier
  paths are not redirected (#111).
- The prune confirmation shows what a prune will do: the exports it removes,
  as a tree under the export being pruned, with each dependency named by the
  field and position that refers to it, and separately the dependencies it
  keeps because another export still needs them. Exports with no label, such
  as paragraphs, show an excerpt of their text. An export that another export
  still needs can no longer be confirmed (#106).
- Exports no longer include `_meta.label`, which repeated the entity's label
  field. For a paragraph it was built from its parent's label, so renaming
  the parent marked the paragraph's export out of sync. Exports written by
  earlier versions still import, and the label is ignored when comparing
  (#117).
- Exports no longer include values that differ between environments:
  `_meta.entity_id`, `_meta.path`, and `target_id`, `target_revision_id` and
  `pid` in reference fields' `original_values`. Exports written by earlier
  versions still import, and these values are ignored when comparing (#104).

### Removed

- `ExportArray::entityId()` and `ExportArray::setEntityId()`; exports no longer
  record the entity ID (#104).
- `ExportArray::label()` and `ExportArray::setLabel()`; exports no longer
  record the entity's label outside its values (#117).

### Fixed

- A link to an entity imported later in the same run, from the same source or
  a later one, is now resolved when the run ends. Before, it kept an
  `entity:<type>/<uuid>` URI that made the page holding it fail to render
  until the import was run again (#113).
- A link whose target doesn't exist is imported as plain text
  (`route:<nolink>`) with its target kept in the link's options, and resolves
  when its entity is imported after the target exists. Sites holding
  `entity:<type>/<uuid>` links from earlier imports are fixed by running the
  import again. Saving the edit form of an entity holding such a link discards
  the kept target; see "Links to other content" in the README (#113).
- Importing no longer changes the exports the importer has discovered. A
  second import in the same request, or anything that read a source through
  the importer after an import, received values the first import had
  already processed (#114).
- The prune confirmation's warning about links that will stop resolving only
  counts exports that are removed, not dependencies that are kept (#106).
- `ExportableFactory` no longer answers a lookup with an exportable built for
  another source, for another kind of lookup, or with another call's meta
  option overrides. Exportables it returns are no longer shared between
  callers, and reflect entities saved and exports written earlier in the same
  request (#98).
- Changing a reference property such as an image's alt text or a file's
  description now marks the export out of sync (#104).
- An export written on another environment, with a different source path, no
  longer shows as out of sync (#104).

## [2.2.1] - 2026-11-26

### Added

- Composer suggestions for the modules Lark integrates with (#94).

### Changed

- Require a token on the import action links.

### Fixed

- Re-importing an existing file with the Rename asset import setting no longer
  copies its asset and points the file at the copy (#87).
- Setting a file's asset choices back to the defaults in the export form now
  clears the earlier override (#89).
- An archive import that didn't finish no longer blocks later archive imports,
  and importing several archives in one request imports each of them (#93).
- Pruning an export no longer deletes dependencies that a kept export still
  needs (#96).
- An entity that references itself is no longer listed as its own dependency
  (#65).

## [2.2.0] - 2026-11-24

### Added

- Export media, files, and Entity Embed entities embedded in formatted text as
  dependencies (#60).

### Changed

- Require Drupal 11.3 or later and PHP 8.3 or later, and support Drupal 12
  (#66).
- Implement hooks in OOP hook classes, and remove `lark.module` (#73).
- Declare the `lark_source` entity type with an attribute instead of an
  annotation (#74).
- Store the `should_export_assets` and `should_import_assets` settings as
  booleans. Run database updates to convert existing values (#67).
- Harden handling of serialized field values during import.
- For code that extends Lark: `FieldTypeHandlerManagerInterface` extends
  `PluginManagerInterface`, and `EntityController` and `MenuController` take
  the request stack in their constructors (#67).

### Removed

- Support for Drupal 10 and for Drupal 11 before 11.3 (#66).
- `SourceManager::findSourceByUuid()`, which could not return a result and
  failed on every call (#67).

### Fixed

- Importing a path alias failed on sites without Pathauto when the export had
  no Pathauto state (#67).
- Importing an entity whose default language is not on the site, but one of
  its translations is, failed with a fatal error (#67).
- The Lark entity operation varies by the user's permissions in cached
  operation lists (#73).

## [2.1.5] - 2026-10-22

### Fixed

- Remove incorrect menu links (#59).

## [2.1.4] - 2026-10-08

### Changed

- Release tags are created by a workflow. No changes to the module.

## [2.1.3] - 2026-09-23

### Added

- Support for config pages (#58).
- Export and import pathauto settings (#57).

## [2.1.2] - 2026-09-04

### Fixed

- Include the module version in tagged releases.

## [2.1.1] - 2026-09-04

### Added

- Provide a module version when the repo is tagged (#56).

### Fixed

- PHP deprecations (#55).

## [2.1.0] - 2026-09-03

### Added

- Menu handling (#50).
- Show path alias details when exporting links (#54).

### Fixed

- Permissions for the Lark tabs (#51).

## [2.0.8] - 2026-07-23

### Fixed

- Exporting non-translatable content.

## [2.0.7] - 2025-11-18

### Fixed

- Exporting file assets.

## [2.0.6] - 2025-11-14

### Fixed

- Exporting file assets along with file entities.

## [2.0.5] - 2025-07-24

### Fixed

- Exporting file assets of translated media.

## [2.0.4] - 2025-06-25

### Fixed

- Clear field values when importing an existing entity, in case the imported
  values are fewer than the existing values.

## [2.0.3] - 2025-06-25

### Fixed

- Recursion during export.

## [2.0.2] - 2025-04-29

### Fixed

- Import form.

## [2.0.1] - 2025-04-25

### Fixed

- Exporting.
- Pruning sources.

## [2.0.0] - 2025-03-04

### Added

- Upload an archive to a source, and import an archive with Drush.
- Prune exports, individually or all at once from the source page.

### Changed

- Refactored sources, exportables, and rendering into services. Code that
  used the 1.x utility classes must be updated.

## [1.22] - 2025-01-26

### Fixed

- Set meta options when creating an exportable.

## [1.2.1] - 2025-01-26

### Fixed

- Attempting to load a file that was not exported.

## [1.2.0] - 2025-01-26

### Added

- Settings that control how file assets are handled during export and import.
- Show image file assets on the export form.

### Changed

- Export status summary is more descriptive.

### Removed

- The option to rename on export.

## [1.1.4] - 2025-01-24

### Fixed

- File copies on remote filesystems.

## [1.1.3] - 2025-01-06

### Changed

- Cache export discovery to speed up operations.

### Fixed

- Prevent exporting circular references.

## [1.1.2] - 2025-01-03

### Changed

- Prefix exported file assets with the UUID of their file entity.

## [1.1.1] - 2024-12-31

### Fixed

- Line endings in settings.

## [1.1.0] - 2024-12-31

### Added

- Handle path aliases by UUID.

## [1.0.2] - 2024-12-30

### Added

- `hook_lark_should_export_entity()`, so modules can skip exporting entities.

## [1.0.1] - 2024-12-17

### Changed

- License is GPL-2.0-or-later.

## [1.0.0] - 2024-12-17

Initial release with YAML export and import.

[Unreleased]: https://github.com/daggerhartlab/lark/compare/2.3.0...HEAD
[2.3.0]: https://github.com/daggerhartlab/lark/compare/2.2.1...2.3.0
[2.2.1]: https://github.com/daggerhartlab/lark/compare/2.2.0...2.2.1
[2.2.0]: https://github.com/daggerhartlab/lark/compare/2.1.5...2.2.0
[2.1.5]: https://github.com/daggerhartlab/lark/compare/2.1.4...2.1.5
[2.1.4]: https://github.com/daggerhartlab/lark/compare/2.1.3...2.1.4
[2.1.3]: https://github.com/daggerhartlab/lark/compare/2.1.2...2.1.3
[2.1.2]: https://github.com/daggerhartlab/lark/compare/2.1.1...2.1.2
[2.1.1]: https://github.com/daggerhartlab/lark/compare/2.1.0...2.1.1
[2.1.0]: https://github.com/daggerhartlab/lark/compare/2.0.8...2.1.0
[2.0.8]: https://github.com/daggerhartlab/lark/compare/2.0.7...2.0.8
[2.0.7]: https://github.com/daggerhartlab/lark/compare/2.0.6...2.0.7
[2.0.6]: https://github.com/daggerhartlab/lark/compare/2.0.5...2.0.6
[2.0.5]: https://github.com/daggerhartlab/lark/compare/2.0.4...2.0.5
[2.0.4]: https://github.com/daggerhartlab/lark/compare/2.0.3...2.0.4
[2.0.3]: https://github.com/daggerhartlab/lark/compare/2.0.2...2.0.3
[2.0.2]: https://github.com/daggerhartlab/lark/compare/2.0.1...2.0.2
[2.0.1]: https://github.com/daggerhartlab/lark/compare/2.0.0...2.0.1
[2.0.0]: https://github.com/daggerhartlab/lark/compare/1.22...2.0.0
[1.22]: https://github.com/daggerhartlab/lark/compare/1.2.1...1.22
[1.2.1]: https://github.com/daggerhartlab/lark/compare/1.2.0...1.2.1
[1.2.0]: https://github.com/daggerhartlab/lark/compare/1.1.4...1.2.0
[1.1.4]: https://github.com/daggerhartlab/lark/compare/1.1.3...1.1.4
[1.1.3]: https://github.com/daggerhartlab/lark/compare/1.1.2...1.1.3
[1.1.2]: https://github.com/daggerhartlab/lark/compare/1.1.1...1.1.2
[1.1.1]: https://github.com/daggerhartlab/lark/compare/1.1.0...1.1.1
[1.1.0]: https://github.com/daggerhartlab/lark/compare/1.0.2...1.1.0
[1.0.2]: https://github.com/daggerhartlab/lark/compare/1.0.1...1.0.2
[1.0.1]: https://github.com/daggerhartlab/lark/compare/1.0.0...1.0.1
[1.0.0]: https://github.com/daggerhartlab/lark/releases/tag/1.0.0
