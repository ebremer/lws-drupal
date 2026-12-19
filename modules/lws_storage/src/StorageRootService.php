<?php

declare(strict_types=1);

namespace Drupal\lws_storage;

use Drupal\lws\Storage\Specification;
use Drupal\lws\Storage\StorageServiceInterface;
use Ebremer\Lws\ServiceType;

/**
 * The StorageRoot service every storage description must contain (§5.1.4).
 *
 * It names the version of LWS Core the storage implements, as it must.
 */
final class StorageRootService implements StorageServiceInterface {

  /**
   * {@inheritdoc}
   */
  public function services(string $storageUri, string $slug): array {
    return [
      [
        'type' => ServiceType::STORAGE_ROOT,
        'serviceEndpoint' => $storageUri . 'root/',
        'conformsTo' => [Specification::CORE],
      ],
    ];
  }

}
