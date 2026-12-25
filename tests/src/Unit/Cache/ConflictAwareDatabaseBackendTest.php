<?php

declare(strict_types=1);

namespace Drupal\Tests\lws\Unit\Cache;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\PhpSerialize;
use Drupal\Core\Cache\CacheTagsChecksumInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Database\Query\Delete;
use Drupal\Core\Database\Query\Truncate;
use Drupal\Core\Database\Query\Update;
use Drupal\Core\Database\Query\Upsert;
use Drupal\lws\Cache\ConflictAwareDatabaseBackend;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a cache write inside a transaction throws a conflict.
 */
#[CoversClass(ConflictAwareDatabaseBackend::class)]
#[Group('lws')]
final class ConflictAwareDatabaseBackendTest extends UnitTestCase {

  /**
   * Every write, by the class of its query.
   *
   * @return array<string, array{class-string, non-empty-string, \Closure(\Drupal\lws\Cache\ConflictAwareDatabaseBackend): void}>
   *   The query's class, the connection's method that makes it, and the write.
   */
  public static function writes(): array {
    $set = static fn (ConflictAwareDatabaseBackend $bin) => $bin->set('a', 'A');
    $items = ['a' => ['data' => 'A'], 'b' => ['data' => 'B']];
    $setMultiple = static fn (ConflictAwareDatabaseBackend $bin) => $bin->setMultiple($items);
    $delete = static fn (ConflictAwareDatabaseBackend $bin) => $bin->delete('a');
    $deleteMultiple = static fn (ConflictAwareDatabaseBackend $bin) => $bin->deleteMultiple(['a', 'b']);
    $deleteAll = static fn (ConflictAwareDatabaseBackend $bin) => $bin->deleteAll();
    $invalidate = static fn (ConflictAwareDatabaseBackend $bin) => $bin->invalidate('a');
    $invalidateMultiple = static fn (ConflictAwareDatabaseBackend $bin) => $bin->invalidateMultiple(['a', 'b']);
    return [
      'set' => [Upsert::class, 'upsert', $set],
      'setMultiple' => [Upsert::class, 'upsert', $setMultiple],
      'delete' => [Delete::class, 'delete', $delete],
      'deleteMultiple' => [Delete::class, 'delete', $deleteMultiple],
      'deleteAll' => [Truncate::class, 'truncate', $deleteAll],
      'invalidate' => [Update::class, 'update', $invalidate],
      'invalidateMultiple' => [Update::class, 'update', $invalidateMultiple],
    ];
  }

  /**
   * Tests that the first conflict is thrown, and the query not sent again.
   *
   * @param class-string $class
   *   The query's class.
   * @param non-empty-string $method
   *   The connection's method that makes it.
   * @param \Closure(\Drupal\lws\Cache\ConflictAwareDatabaseBackend): void $write
   *   The write.
   */
  #[DataProvider('writes')]
  public function testConflictIsThrown(string $class, string $method, \Closure $write): void {
    $pdo = new \PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
    $pdo->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock; try restarting transaction'];
    $conflict = new DatabaseExceptionWrapper($pdo->getMessage(), 0, $pdo);

    $query = $this->getMockBuilder($class)->disableOriginalConstructor()->getMock();
    foreach (['fields', 'key', 'condition', 'values'] as $fluent) {
      if (method_exists($class, $fluent)) {
        $query->method($fluent)->willReturnSelf();
      }
    }
    $query->expects($this->once())->method('execute')->willThrowException($conflict);
    $connection = $this->createMock(Connection::class);
    $connection->method('inTransaction')->willReturn(TRUE);
    $connection->expects($this->once())->method($method)->with('cache_test')->willReturn($query);
    $connection->expects($this->never())->method('schema');
    $checksum = $this->createStub(CacheTagsChecksumInterface::class);
    $checksum->method('getCurrentChecksum')->willReturn('0');

    $bin = new ConflictAwareDatabaseBackend($connection, $checksum, 'test', new PhpSerialize(), $this->createStub(TimeInterface::class));
    try {
      $write($bin);
      $this->fail('The conflict is thrown.');
    }
    catch (DatabaseExceptionWrapper $e) {
      $this->assertSame($conflict, $e);
    }
  }

}
