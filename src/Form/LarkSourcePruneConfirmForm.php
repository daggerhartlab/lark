<?php

namespace Drupal\lark\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\lark\Model\ExportArray;
use Drupal\lark\Service\ExportFileManager;
use Drupal\lark\Service\ImporterInterface;
use Drupal\lark\Service\Render\PrunePreviewBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirms deleting exports, or all content, from a lark source.
 *
 * @phpstan-consistent-constructor
 */
class LarkSourcePruneConfirmForm extends ConfirmFormBase {

  public function __construct(
    protected ImporterInterface $importer,
    protected ExportFileManager $exportFileManager,
    protected PrunePreviewBuilder $previewBuilder,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get(ImporterInterface::class),
      $container->get(ExportFileManager::class),
      $container->get(PrunePreviewBuilder::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    $source = $this->getRequest()->attributes->get('lark_source');
    $prune_target = $this->getRequest()->attributes->get('prune_target');

    if ($prune_target === 'all') {
      return $this->t('Are you sure you want to delete all content in source "%label"?', [
        '%label' => $source->label(),
      ]);
    }

    $collection = $this->importer->discoverSourceExports($source);
    $label = $collection->has($prune_target) ? $this->previewBuilder->describe($collection->get($prune_target)) : '';

    if (!$this->exportFileManager->getRemovalSet($collection, $prune_target)->count()) {
      return $this->t('"%prune_target" can\'t be removed from the source "%label"', [
        '%label' => $source->label(),
        '%prune_target' => $label === '' ? $prune_target : $label,
      ]);
    }

    return $this->t('Are you sure you want to delete "%prune_target" and its dependencies from the source "%label"?', [
      '%label' => $source->label(),
      '%prune_target' => $label === '' ? $prune_target : $label,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t("The files are deleted from the source's directory, and this can't be undone. Content on this site is not changed.");
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    $source = $this->getRequest()->attributes->get('lark_source');
    return $source->toUrl();
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'lark_source_prune_confirm_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $source = $this->getRequest()->attributes->get('lark_source');
    $prune_target = $this->getRequest()->attributes->get('prune_target');
    $collection = $this->importer->discoverSourceExports($source);

    if ($prune_target !== 'all') {
      $collection = $collection->getWithDependencies($prune_target);
      if (!$collection->count()) {
        $this->messenger()->addWarning($this->t('No content found for %prune_target.', [
          '%prune_target' => $prune_target,
        ]));

        return $this->redirect($source->toUrl()->toString());
      }
    }

    $form['items'] = [
      '#tree' => TRUE,
    ];
    foreach ($collection as $uuid => $export) {
      $form['items'][$uuid] = [
        '#type' => 'value',
        '#value' => $uuid,
      ];
    }

    $all_exports = $this->importer->discoverSourceExports($source);
    $removal = $prune_target === 'all' ? $all_exports : $this->exportFileManager->getRemovalSet($all_exports, $prune_target);
    $broken_references = $this->exportFileManager->findExportsReferencingRemovalSet($all_exports, $removal);

    if ($broken_references->count()) {
      $form['broken_references_warning'] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['messages', 'messages--warning'],
        ],
        '#weight' => -10,
        'heading' => [
          '#markup' => '<p>' . $this->t('The following exports reference content being removed. Their links will not resolve after this prune, unless the target is re-imported later:') . '</p>',
        ],
        'list' => [
          '#theme' => 'item_list',
          '#items' => $broken_references->map(fn (ExportArray $export) => $this->previewBuilder->nameWithUuid($export)),
        ],
      ];
    }

    $preview = $this->previewBuilder->preview($all_exports, $prune_target === 'all' ? NULL : $prune_target);
    $form['preview'] = $this->previewBuilder->build($preview);
    if (!$all_exports->count()) {
      $form['preview']['empty'] = ['#markup' => '<p>' . $this->t('No exports found in this source.') . '</p>'];
    }

    $form = parent::buildForm($form, $form_state);

    // Nothing to confirm when nothing would be removed.
    if (!$preview['removed']) {
      $form['actions']['submit']['#access'] = FALSE;
      $form['description']['#access'] = FALSE;
    }
    else {
      $form['actions']['submit']['#value'] = $this->formatPlural(
        $this->previewBuilder->countFiles($preview),
        'Remove 1 file',
        'Remove @count files',
      );
      $form['actions']['submit']['#button_type'] = 'danger';
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    /** @var \Drupal\lark\Entity\LarkSourceInterface $source */
    $source = $this->getRequest()->attributes->get('lark_source');
    $prune_items = $form_state->getValue('items') ?? [];
    $removed = 0;
    foreach ($prune_items as $uuid) {
      $removed += $this->exportFileManager->removeExportWithDependencies($source->directoryProcessed(), $uuid);
    }

    $this->messenger()->addStatus($this->t('Removed @count exports.', [
      '@count' => $removed,
    ]));

    $form_state->setRedirectUrl($source->toUrl());
  }

}
