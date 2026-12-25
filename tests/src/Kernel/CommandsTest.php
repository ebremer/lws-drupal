<?php

declare(strict_types=1);

namespace Drupal\Tests\lws\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\lws\Traits\ConsoleTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Tests that every command of the modules is one of Drupal's console.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends KernelTestBase {

  use ConsoleTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'serialization',
    'externalauth',
    'lws',
    'lws_authz',
    'lws_storage',
    'lws_identity',
    'lws_index',
    'lws_notify',
    'lws_projection',
    'lws_agent_users',
  ];

  /**
   * Tests that each method with the attribute is tagged, and no other.
   */
  public function testEveryCommandIsRegistered(): void {
    $declared = [];
    foreach (glob(dirname(__DIR__, 3) . '/modules/*/src/Command/*Commands.php') ?: [] as $file) {
      $class = 'Drupal\\' . basename(dirname($file, 3)) . '\\Command\\' . basename($file, '.php');
      $this->assertTrue(class_exists($class), $class);
      foreach ((new \ReflectionClass($class))->getMethods() as $method) {
        foreach ($method->getAttributes(AsCommand::class) as $attribute) {
          $declared[] = $attribute->newInstance()->name;
        }
      }
    }
    sort($declared);
    $this->assertCount(30, $declared);

    $loader = $this->container->get('console.command_loader');
    $registered = array_values(array_filter($loader->getNames(), static fn (string $name): bool => str_starts_with($name, 'lws:')));
    sort($registered);
    $this->assertSame($declared, $registered);

    $console = $this->console();
    foreach ($registered as $name) {
      // Merges the console's own options with the command's, which fails if
      // two have one name.
      $command = $console->get($name);
      $command->mergeApplicationDefinition();
      $this->assertNotSame('', $command->getDescription(), $name);
      foreach ($command->getDefinition()->getArguments() as $argument) {
        $this->assertNotSame('', $argument->getDescription(), $name . ' ' . $argument->getName());
      }
    }
  }

}
