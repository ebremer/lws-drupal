<?php

declare(strict_types=1);

namespace Drupal\lws\Database;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Transaction;
use Drupal\Core\Database\TransactionOutOfOrderException;

/**
 * Runs work in a transaction, and again when the database gives up on it.
 */
final class RetriedTransaction {

  /**
   * How often the work runs at most.
   */
  private const ATTEMPTS = 3;

  /**
   * Runs work in a transaction, and commits it.
   *
   * When the database gives up on the transaction because of a concurrent
   * one, a deadlock or a lock it waited too long for, the work runs again in
   * a new one, up to ATTEMPTS times in all; then the conflict is thrown, which
   * the LWS URL space answers with 503 (LwsExceptionSubscriber). Inside an
   * outer transaction the work runs once: the database rolled back all of the
   * outer one, which only its owner can try again.
   *
   * @param \Drupal\Core\Database\Connection $database
   *   The database.
   * @param \Closure(): T $work
   *   The work. It may run more than once, so it reads what it needs anew.
   * @param (\Closure(): void)|null $rolledBack
   *   Undoes what an attempt did outside the database, such as caching or
   *   writing content, after its transaction rolled back.
   *
   * @return T
   *   What the work returns.
   *
   * @template T
   */
  public static function run(Connection $database, \Closure $work, ?\Closure $rolledBack = NULL): mixed {
    $attempts = $database->inTransaction() ? 1 : self::ATTEMPTS;
    for ($attempt = 1;; $attempt++) {
      $transaction = $database->startTransaction();
      try {
        $result = $work();
      }
      catch (\Throwable $e) {
        self::rollBack($database, $transaction, $e);
        // Released before the next attempt starts its transaction: core ends
        // a rolled-back root transaction, and runs its post-transaction
        // callbacks, only when the object goes.
        unset($transaction);
        if ($rolledBack !== NULL) {
          $rolledBack();
        }
        if ($attempt < $attempts && TransactionConflict::is($e)) {
          // A short, random wait, so that two that collided do not collide
          // again at once.
          usleep(random_int(5000, 25000) * $attempt);
          continue;
        }
        throw $e;
      }
      // Core commits when the object goes.
      unset($transaction);
      return $result;
    }
  }

  /**
   * Rolls back a transaction, which the database may have done already.
   *
   * MySQL and MariaDB answer a deadlock by rolling back all of the
   * transaction, with its savepoints, but PDO still takes it for open. Core
   * then fails to roll back to the savepoint an entity save made, and leaves
   * the savepoint on its stack, where it is in the way of this transaction's
   * rollback.
   */
  private static function rollBack(Connection $database, Transaction $transaction, \Throwable $reason): void {
    try {
      $transaction->rollBack();
    }
    catch (TransactionOutOfOrderException $e) {
      if (!TransactionConflict::is($reason)) {
        throw $e;
      }
      // Tells PDO that the transaction is over.
      $database->query('ROLLBACK');
      // Core leaves this to its drivers, which do it when they notice that
      // the database ended a transaction. They look only when they are at the
      // savepoint, which went with the entity save.
      $database->transactionManager()->voidClientTransaction();
      // Core takes a voided transaction for one that a change to the schema
      // committed, unless it is rolled back, which it warns about. Without
      // this, the post-transaction callbacks would hear that it committed.
      @$transaction->rollBack();
    }
  }

}
