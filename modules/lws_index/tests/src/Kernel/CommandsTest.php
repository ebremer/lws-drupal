<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_index\Kernel;

use Drupal\Tests\lws\Traits\ConsoleTrait;
use Drupal\lws_index\Indexer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the command for the type index.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends IndexKernelTestBase {

  use ConsoleTrait;

  /**
   * Tests indexing every resource again.
   */
  public function testRebuild(): void {
    $headers = ['Slug' => 'note', 'Content-Type' => 'text/plain'];
    $this->assertSame(201, $this->as(self::ALICE, 'POST', '/lws/alice/root/', $headers, 'Note')->getStatusCode());
    $database = $this->container->get('database');
    $entries = static fn (): int => (int) $database->select(Indexer::TABLE)->countQuery()->execute()?->fetchField();
    $before = $entries();
    $this->assertGreaterThan(0, $before);
    $database->truncate(Indexer::TABLE)->execute();
    $this->runCommand('lws:index:rebuild');
    $this->assertStringContainsString('Indexed 2 resources.', $this->errorOutput);
    $this->assertSame($before, $entries());
  }

}
