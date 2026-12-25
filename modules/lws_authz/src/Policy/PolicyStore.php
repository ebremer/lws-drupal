<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lws\Storage\StorageRef;
use Drupal\lws_authz\Entity\LwsPolicyInterface;

/**
 * Stores the access policies of storages: one permission each.
 */
final class PolicyStore {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * The policies of a storage for any of some assignees.
   *
   * @param int $storageId
   *   The storage.
   * @param list<string> $assignees
   *   The assignees.
   *
   * @return list<\Drupal\lws_authz\Policy\Permission>
   *   Their permissions.
   */
  public function forAssignees(int $storageId, array $assignees): array {
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('storage', $storageId)
      ->condition('assignee', $assignees, 'IN')
      ->execute();
    $policies = [];
    foreach ($this->storage()->loadMultiple($ids) as $entity) {
      assert($entity instanceof LwsPolicyInterface);
      $permission = $entity->toPermission();
      // The database may compare case-insensitively; URIs do not.
      if (in_array($permission->assignee, $assignees, TRUE)) {
        $policies[] = $permission;
      }
    }
    return $policies;
  }

  /**
   * All the policies of a storage, oldest first.
   *
   * @return array<int, \Drupal\lws_authz\Entity\LwsPolicyInterface>
   *   The policies, by ID.
   */
  public function forStorage(int $storageId): array {
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('storage', $storageId)
      ->sort('id')
      ->execute();
    $policies = [];
    foreach ($this->storage()->loadMultiple($ids) as $id => $entity) {
      assert($entity instanceof LwsPolicyInterface);
      $policies[(int) $id] = $entity;
    }
    return $policies;
  }

  /**
   * A policy of a storage by ID, if there is one.
   */
  public function load(int $storageId, int $id): ?LwsPolicyInterface {
    $policy = $this->storage()->load($id);
    return $policy instanceof LwsPolicyInterface && $policy->getStorageId() === $storageId ? $policy : NULL;
  }

  /**
   * Stores a policy.
   *
   * @param \Drupal\lws\Storage\StorageRef $storage
   *   The storage it applies in.
   * @param \Drupal\lws_authz\Policy\Permission $permission
   *   The permission, as the parser read it.
   * @param string $source
   *   Where it comes from: "admin", or "grant:{id}".
   * @param int $uid
   *   The Drupal user who made it; 0 for none, as for a command or a grant.
   */
  public function add(StorageRef $storage, Permission $permission, string $source = 'admin', int $uid = 0): LwsPolicyInterface {
    $entity = $this->storage()->create(['storage' => $storage->id, 'source' => $source, 'uid' => $uid]);
    assert($entity instanceof LwsPolicyInterface);
    $entity->setPermission($permission)->save();
    return $entity;
  }

  /**
   * The permissions of the policies from one source, such as an access grant.
   *
   * @return list<\Drupal\lws_authz\Policy\Permission>
   *   The permissions.
   */
  public function forSource(string $source): array {
    return array_values(array_map(
      static fn (LwsPolicyInterface $entity): Permission => $entity->toPermission(),
      $this->bySource($source),
    ));
  }

  /**
   * Deletes the policies from one source, as when a grant is revoked.
   */
  public function deleteBySource(string $source): void {
    $this->storage()->delete($this->bySource($source));
  }

  /**
   * The policy entities from one source.
   *
   * @return array<int, \Drupal\lws_authz\Entity\LwsPolicyInterface>
   *   The policies, by ID.
   */
  private function bySource(string $source): array {
    $ids = $this->storage()->getQuery()->accessCheck(FALSE)->condition('source', $source)->sort('id')->execute();
    $policies = [];
    foreach ($this->storage()->loadMultiple($ids) as $id => $entity) {
      // The database may compare case-insensitively.
      if ($entity instanceof LwsPolicyInterface && $entity->getSource() === $source) {
        $policies[(int) $id] = $entity;
      }
    }
    return $policies;
  }

  /**
   * Deletes the policies of a storage, as when it is deleted.
   */
  public function deleteForStorage(int $storageId): void {
    $this->storage()->delete($this->forStorage($storageId));
  }

  /**
   * Deletes policies made by administrators that can no longer permit.
   *
   * Policies of access grants go with their grants.
   *
   * @return int
   *   How many were deleted.
   */
  public function purgeExpired(int $now): int {
    $ids = $this->storage()->getQuery()
      ->accessCheck(FALSE)
      ->condition('source', 'admin')
      ->condition('not_after', $now, '<')
      ->range(0, 500)
      ->execute();
    $this->storage()->delete($this->storage()->loadMultiple($ids));
    return count($ids);
  }

  /**
   * The entity storage of policies.
   */
  private function storage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('lws_policy');
  }

}
