<?php

declare(strict_types=1);

namespace Drupal\lws;

use Drupal\Core\Cache\DatabaseBackendFactory;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\lws\Cache\ConflictAwareDatabaseBackendFactory;

/**
 * Has the database's cache bins pass transaction conflicts on.
 *
 * A site that caches elsewhere, or has put another class in the place of
 * core's, keeps what it has.
 */
final class LwsServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if (!$container->hasDefinition('cache.backend.database')) {
      return;
    }
    $definition = $container->getDefinition('cache.backend.database');
    if ($definition->getClass() === DatabaseBackendFactory::class) {
      $definition->setClass(ConflictAwareDatabaseBackendFactory::class);
    }
  }

}
