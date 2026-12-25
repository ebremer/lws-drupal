<?php

declare(strict_types=1);

namespace Drupal\lws\Cache;

use Drupal\Core\Cache\DatabaseBackend;
use Drupal\lws\Database\TransactionConflict;

/**
 * A cache bin in the database that passes transaction conflicts on.
 *
 * Saving or loading an entity writes to the cache too, in the transaction
 * that is open. When such a write meets a deadlock, MySQL and MariaDB roll
 * all of the transaction back. Until Drupal 11.4, core's bins threw the
 * error, and whoever began the transaction could run it again. From 11.5 on
 * they take any error for a missing table, and send the query again: it then
 * succeeds outside a transaction, and so does every query after it, while
 * those before it are undone.
 *
 * Inside a transaction, a write is therefore tried here first, and a conflict
 * is thrown. Every other error is left to core, which makes a missing table.
 */
class ConflictAwareDatabaseBackend extends DatabaseBackend {

  /**
   * {@inheritdoc}
   *
   * @param array<string, array{data: mixed, expire?: int, tags?: array<string>}> $items
   *   The items, by cache ID.
   */
  public function setMultiple(array $items): void {
    $this->write(
      fn () => $this->doSetMultiple($items),
      fn () => parent::setMultiple($items),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string> $cids
   *   Cache IDs.
   */
  public function deleteMultiple(array $cids): void {
    $this->write(
      function () use ($cids): void {
        foreach ($this->chunks($cids) as $chunk) {
          $this->connection->delete($this->bin)->condition('cid', $chunk, 'IN')->execute();
        }
      },
      fn () => parent::deleteMultiple($cids),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function deleteAll(): void {
    $this->write(
      fn () => $this->connection->truncate($this->bin)->execute(),
      fn () => parent::deleteAll(),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string> $cids
   *   Cache IDs.
   */
  public function invalidateMultiple(array $cids): void {
    $this->write(
      function () use ($cids): void {
        foreach ($this->chunks($cids) as $chunk) {
          $this->connection->update($this->bin)
            ->fields(['expire' => $this->time->getRequestTime() - 1])
            ->condition('cid', $chunk, 'IN')
            ->execute();
        }
      },
      fn () => parent::invalidateMultiple($cids),
    );
  }

  /**
   * Writes to the bin, and throws a conflict that ends the transaction.
   *
   * @param \Closure(): mixed $query
   *   The write, without anything to recover from an error.
   * @param \Closure(): mixed $core
   *   The same write as core does it.
   *
   * @throws \Exception
   *   The conflict, when there is one inside a transaction.
   */
  private function write(\Closure $query, \Closure $core): void {
    if ($this->connection->inTransaction()) {
      try {
        $query();
        return;
      }
      catch (\Exception $e) {
        if (TransactionConflict::is($e)) {
          throw $e;
        }
      }
    }
    $core();
  }

  /**
   * Cache IDs as the table has them, as many at a time as core sends.
   *
   * @param array<string> $cids
   *   Cache IDs.
   *
   * @return list<list<string>>
   *   The normalized IDs, in chunks.
   */
  private function chunks(array $cids): array {
    return array_chunk(array_values(array_map($this->normalizeCid(...), $cids)), 1000);
  }

}
