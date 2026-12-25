<?php

declare(strict_types=1);

namespace Drupal\lws\Cache;

use Drupal\Core\Cache\DatabaseBackendFactory;

/**
 * Makes the database's cache bins, which pass transaction conflicts on.
 */
final class ConflictAwareDatabaseBackendFactory extends DatabaseBackendFactory {

  /**
   * {@inheritdoc}
   */
  public function get($bin): ConflictAwareDatabaseBackend {
    return new ConflictAwareDatabaseBackend($this->connection, $this->checksumProvider, $bin, $this->serializer, $this->time, $this->getMaxRowsForBin($bin));
  }

}
