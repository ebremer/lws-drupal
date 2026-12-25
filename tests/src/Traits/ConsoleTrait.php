<?php

declare(strict_types=1);

namespace Drupal\Tests\lws\Traits;

use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Runs the modules' console commands, as Drupal's console (dr) does.
 */
trait ConsoleTrait {

  /**
   * What the last command wrote to standard error, with its spacing collapsed.
   */
  protected string $errorOutput = '';

  /**
   * The console, with the commands of the installed modules.
   *
   * As \Drupal\Core\Command\DrupalApplication sets it up.
   */
  protected function console(): Application {
    $application = new Application();
    $application->setAutoExit(FALSE);
    $application->setCatchExceptions(FALSE);
    $application->setCommandLoader($this->container->get('console.command_loader'));
    $application->setDispatcher($this->container->get('event_dispatcher'));
    return $application;
  }

  /**
   * Runs a command, which asks nothing.
   *
   * @param string $command
   *   Its name.
   * @param array<string, mixed> $input
   *   Its arguments and options, by name; an option's with its dashes.
   * @param int $status
   *   The exit status it should have.
   *
   * @return string
   *   What it wrote to standard output.
   */
  protected function runCommand(string $command, array $input = [], int $status = 0): string {
    $tester = new ApplicationTester($this->console());
    $exit = $tester->run(['command' => $command] + $input, ['interactive' => FALSE, 'capture_stderr_separately' => TRUE]);
    $this->errorOutput = trim((string) preg_replace('/\s+/', ' ', $tester->getErrorOutput()));
    $this->assertSame($status, $exit, $command . ': ' . $this->errorOutput);
    return $tester->getDisplay(TRUE);
  }

  /**
   * The list a command prints as JSON.
   *
   * @param string $command
   *   The command.
   * @param array<string, mixed> $input
   *   Its arguments and options.
   *
   * @return array<string, array<string, mixed>>
   *   The rows, by key.
   */
  protected function runList(string $command, array $input = []): array {
    $rows = json_decode($this->runCommand($command, $input + ['--format' => 'json']), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertIsArray($rows);
    return $rows;
  }

  /**
   * Asserts that a command fails with a message.
   *
   * @param string $message
   *   Part of the message.
   * @param string $command
   *   The command.
   * @param array<string, mixed> $input
   *   Its arguments and options.
   */
  protected function assertCommandFails(string $message, string $command, array $input = []): void {
    try {
      $this->runCommand($command, $input);
    }
    catch (\Exception $e) {
      $this->assertStringContainsString($message, $e->getMessage());
      return;
    }
    $this->fail($command . ' fails.');
  }

}
