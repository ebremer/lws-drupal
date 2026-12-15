<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Form\FormBuilderInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\lws_authz\AccessService\AccessRecords;
use Drupal\lws_authz\Policy\Constraint;
use Drupal\lws_authz\Policy\Permission;
use Drupal\lws_authz\Policy\PolicyStore;
use Drupal\lws_authz\Policy\Target;
use Drupal\lws_storage\LwsStorageAccessControlHandler;
use Drupal\lws_storage\StorageRegistry;
use Drupal\lws_storage\Entity\LwsStorageInterface;
use Drupal\lws_storage\Form\ShareForm;

/**
 * The access page of a storage: who may do what in it (DESIGN.md §6.5).
 *
 * Its controllers may do anything, and need no policy. Everyone else may do
 * what the policies listed here permit, which administrators add here and
 * controllers by granting access over LWS. Access requests wait here to be
 * approved, which grants them, or denied.
 */
final class StorageAccessController implements ContainerInjectionInterface {

  use AutowireTrait;
  use StringTranslationTrait;

  public function __construct(
    private readonly PolicyStore $policies,
    private readonly AccessRecords $records,
    private readonly StorageRegistry $storages,
    private readonly FormBuilderInterface $formBuilder,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * Who may manage a storage's access: administrators, and its owner.
   */
  public static function access(AccountInterface $account, LwsStorageInterface $lws_storage): AccessResultInterface {
    return AccessResult::allowedIfHasPermission($account, 'administer lws storages')
      ->orIf(LwsStorageAccessControlHandler::owns($account, $lws_storage));
  }

  /**
   * The page title.
   */
  public function title(LwsStorageInterface $lws_storage): TranslatableMarkup {
    return $this->t('Access to @storage', ['@storage' => (string) $lws_storage->label()]);
  }

  /**
   * The page: the controllers, the policies, and the Share form.
   *
   * @return array<string, mixed>
   *   A render array.
   */
  public function page(LwsStorageInterface $lws_storage): array {
    $build['controllers'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Controllers, who may do anything'),
      '#items' => $lws_storage->getControllers(),
      '#empty' => $this->t('None.'),
    ];
    $ref = $this->storages->ref($lws_storage);
    $requests = [];
    foreach ($this->records->pending((int) $lws_storage->id()) as $request) {
      $asked = [];
      foreach ($request->getDocument()['access'] ?? [] as $policy) {
        $asked[] = sprintf('%s: %s', implode(', ', (array) ($policy['action'] ?? [])), implode(' ', (array) ($policy['target']['value'] ?? [])));
      }
      $requests[] = [
        (string) $request->getCreator(),
        ['data' => ['#theme' => 'item_list', '#items' => $asked]],
        $this->dateFormatter->format((int) $request->get('created')->value, 'short'),
        [
          'data' => [
            '#type' => 'operations',
            '#links' => [
              'approve' => [
                'title' => $this->t('Approve'),
                'url' => Url::fromRoute('lws_storage.access_request', [
                  'lws_storage' => $lws_storage->id(),
                  'lws_access' => $request->id(),
                  'decision' => 'approve',
                ]),
              ],
              'deny' => [
                'title' => $this->t('Deny'),
                'url' => Url::fromRoute('lws_storage.access_request', [
                  'lws_storage' => $lws_storage->id(),
                  'lws_access' => $request->id(),
                  'decision' => 'deny',
                ]),
              ],
            ],
          ],
        ],
      ];
    }
    $build['requests'] = [
      '#type' => 'table',
      '#caption' => $this->t('Access requests'),
      '#header' => [$this->t('From'), $this->t('Asks to'), $this->t('Submitted'), $this->t('Operations')],
      '#rows' => $requests,
      '#empty' => $this->t('No access requests are waiting.'),
    ];

    $rows = [];
    foreach ($this->policies->forStorage((int) $lws_storage->id()) as $id => $entity) {
      $grant = $this->records->grantOf($ref, $entity->getSource());
      $policy = $entity->toPermission();
      $rows[] = [
        self::assignee($policy->assignee),
        implode(', ', $policy->actions),
        [
          'data' => [
            '#theme' => 'item_list',
            '#items' => array_map(self::target(...), $policy->targets),
          ],
        ],
        implode('; ', array_map(self::constraint(...), $policy->constraints)),
        $grant === NULL ? $entity->getSource() : $this->records->uri($ref, $grant),
        $this->dateFormatter->format((int) $entity->get('created')->value, 'short'),
        [
          'data' => [
            '#type' => 'operations',
            '#links' => [
              'delete' => [
                'title' => $grant === NULL ? $this->t('Remove') : $this->t('Revoke the grant'),
                'url' => Url::fromRoute('lws_storage.access_delete', [
                  'lws_storage' => $lws_storage->id(),
                  'lws_policy' => $id,
                ]),
              ],
            ],
          ],
        ],
      ];
    }
    $build['policies'] = [
      '#type' => 'table',
      '#caption' => $this->t('Access policies'),
      '#header' => [
        $this->t('Who'),
        $this->t('May'),
        $this->t('In'),
        $this->t('If'),
        $this->t('Source'),
        $this->t('Made'),
        $this->t('Operations'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('Nobody but its controllers has access to this storage.'),
    ];
    $build['share'] = $this->formBuilder->getForm(ShareForm::class, $lws_storage);
    $build['#cache']['max-age'] = 0;
    return $build;
  }

  /**
   * How a target reads: a resource, or a container with what is in it.
   */
  public static function target(Target $target): string {
    if (!$target->collection) {
      return $target->uri;
    }
    $refinements = $target->refinements === [] ? '' : ' (' . implode('; ', array_map(self::constraint(...), $target->refinements)) . ')';
    return (string) new TranslatableMarkup('@uri and everything in it@refinements', [
      '@uri' => $target->uri,
      '@refinements' => $refinements,
    ]);
  }

  /**
   * How a constraint or refinement reads.
   */
  public static function constraint(Constraint $constraint): string {
    return sprintf('%s %s %s', $constraint->leftOperand, $constraint->operator, implode(', ', (array) $constraint->rightOperand));
  }

  /**
   * How an assignee reads.
   */
  public static function assignee(string $assignee): string {
    return match ($assignee) {
      Permission::PUBLIC => (string) new TranslatableMarkup('Everyone'),
      Permission::AUTHENTICATED => (string) new TranslatableMarkup('Every authenticated agent'),
      default => $assignee,
    };
  }

}
