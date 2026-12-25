<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_projection\Kernel;

use Drupal\Tests\lws\Traits\ConsoleTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Tests the command for projections, and what other commands change.
 */
#[Group('lws_projection')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends ProjectionKernelTestBase {

  use ConsoleTrait;

  /**
   * Tests syncing projections.
   */
  public function testSync(): void {
    $this->assertCommandFails('There are no projections.', 'lws:projection:sync');
    $hello = $this->node('article', 'Hello');
    $this->projection();
    $this->runCommand('lws:projection:sync', ['projection' => 'content']);
    $this->assertStringContainsString('Synced Content at /content/.', $this->errorOutput);
    $this->assertSame(200, $this->read($hello)->getStatusCode());
    $this->runCommand('lws:projection:sync');
    $this->assertCommandFails('There is no projection other.', 'lws:projection:sync', ['projection' => 'other']);
  }

  /**
   * Tests that content any command changes is projected when it ends.
   *
   * The console ends without ending the kernel.
   */
  public function testChangesByCommands(): void {
    $this->projection();
    $this->runQueue();
    $node = NULL;
    $command = new Command('test:node');
    $command->setCode(function () use (&$node): int {
      $node = $this->node('article', 'Made by a command');
      return Command::SUCCESS;
    });
    $application = new Application();
    $application->setAutoExit(FALSE);
    $application->setDispatcher($this->container->get('event_dispatcher'));
    $application->addCommand($command);
    $this->assertSame(0, (new ApplicationTester($application))->run(['command' => 'test:node']));
    $this->assertNotNull($node);
    $this->assertSame(200, $this->read($node)->getStatusCode());
  }

}
