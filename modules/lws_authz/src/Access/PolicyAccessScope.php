<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Access;

use Drupal\lws\Access\Action;
use Drupal\lws\Access\AgentAccessScopeInterface;
use Drupal\lws\Access\ResourceContext;
use Drupal\lws\Agent\RequestingAgent;
use Drupal\lws\Storage\StorageRef;
use Drupal\lws_authz\Policy\PolicyEvaluator;

/**
 * What one agent may read in one storage, for container listings and searches.
 *
 * The agent's read permissions are loaded once; each question is then
 * answered in memory.
 */
final class PolicyAccessScope implements AgentAccessScopeInterface {

  /**
   * Constructs the scope.
   *
   * @param \Drupal\lws\Agent\RequestingAgent $agent
   *   The agent.
   * @param \Drupal\lws\Storage\StorageRef $storage
   *   The storage.
   * @param list<\Drupal\lws_authz\Policy\Permission> $permissions
   *   The permissions that let the agent read something in the storage.
   * @param int $now
   *   The time of the request.
   * @param bool $controls
   *   Whether the agent controls the storage, and may read everything.
   */
  public function __construct(
    private readonly RequestingAgent $agent,
    private readonly StorageRef $storage,
    private readonly array $permissions,
    private readonly int $now,
    private readonly bool $controls,
  ) {}

  /**
   * {@inheritdoc}
   *
   * True when a permission's asset collection covers the container, without
   * refinements, so that the agent may read everything below it whatever its
   * kind, format or types, and its constraints hold.
   */
  public function readsSubtree(ResourceContext $container): bool {
    if ($this->controls) {
      return TRUE;
    }
    foreach ($this->permissions as $permission) {
      foreach ($permission->constraints as $constraint) {
        if (PolicyEvaluator::dependsOnResource($constraint)) {
          continue 2;
        }
      }
      foreach ($permission->targets as $target) {
        if ($target->collection && $target->refinements === [] && PolicyEvaluator::covers($target, $container)
          && PolicyEvaluator::holds($permission->constraints, Action::Read, $this->agent, $container, $this->now)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   *
   * A permission covers the resources it targets and, for an asset
   * collection, everything below its container (PolicyEvaluator::covers());
   * one whose collection is the root container's, everything.
   */
  public function readableTargets(): ?array {
    if ($this->controls) {
      return NULL;
    }
    $root = $this->storage->uri . 'root/';
    $targets = [];
    foreach ($this->permissions as $permission) {
      foreach ($permission->targets as $target) {
        if ($target->collection && $target->uri === $root) {
          return NULL;
        }
        $targets[] = $target->uri;
      }
    }
    return array_values(array_unique($targets));
  }

  /**
   * {@inheritdoc}
   */
  public function mayRead(ResourceContext $resource): bool {
    if ($this->controls) {
      return TRUE;
    }
    foreach ($this->permissions as $permission) {
      if (PolicyEvaluator::permits($permission, Action::Read, $this->agent, $resource, $this->now)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
