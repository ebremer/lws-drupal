<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_storage\Kernel;

use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\lws\Cache\ConflictAwareDatabaseBackend;

/**
 * A cache bin whose writes inside a transaction can meet a deadlock.
 */
final class DeadlockingCacheBackend extends ConflictAwareDatabaseBackend {

  /**
   * How many of the next writes inside a transaction meet one.
   */
  public int $deadlocks = 0;

  /**
   * How often the bin threw one.
   */
  public int $thrown = 0;

  /**
   * What the next deletes during an entity save or delete do first.
   *
   * @var list<\Closure(): void>
   */
  public array $duringSave = [];

  /**
   * {@inheritdoc}
   */
  public function setMultiple(array $items): void {
    try {
      parent::setMultiple($items);
    }
    catch (DatabaseExceptionWrapper $e) {
      $this->thrown++;
      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string, array{data: mixed, expire?: int, tags?: array<string>}> $items
   *   The items, by cache ID.
   */
  protected function doSetMultiple(array $items): void {
    if ($this->deadlocks > 0 && $this->connection->inTransaction()) {
      $this->deadlocks--;
      $pdo = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
      $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
      throw new DatabaseExceptionWrapper($pdo->getMessage(), 0, $pdo);
    }
    parent::doSetMultiple($items);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string> $cids
   *   Cache IDs.
   */
  public function deleteMultiple(array $cids): void {
    // An entity save or delete has a savepoint in the operation's transaction.
    if ($this->duringSave !== [] && $this->connection->transactionManager()->has('savepoint_1')) {
      array_shift($this->duringSave)();
    }
    parent::deleteMultiple($cids);
  }

}
