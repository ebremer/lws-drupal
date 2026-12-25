<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_notify\Kernel;

use Drupal\Tests\lws\Traits\ConsoleTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the commands for subscriptions and webhook signing keys.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends NotifyKernelTestBase {

  use ConsoleTrait;

  /**
   * Subscribes Alice to the root container.
   *
   * @return string
   *   The subscription's UUID.
   */
  private function subscription(): string {
    $response = $this->subscribe(self::ALICE, ['root/'], ['inbox' => self::INBOX]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    return basename((string) $response->headers->get('Location'));
  }

  /**
   * Tests listing and cancelling subscriptions.
   */
  public function testSubscriptions(): void {
    $uuid = $this->subscription();
    $rows = $this->runList('lws:notify:list', ['storage' => 'alice']);
    $this->assertSame([$uuid], array_keys($rows));
    $this->assertSame(self::ALICE, $rows[$uuid]['agent']);
    $this->assertSame(self::INBOX, $rows[$uuid]['inbox']);
    $this->assertSame(self::STORAGE . 'root/', $rows[$uuid]['topics']);
    $this->assertSame('active', $rows[$uuid]['status']);
    $this->assertSame(0, $rows[$uuid]['failures']);

    $cancel = ['storage' => 'alice', 'uuid' => $uuid];
    $this->runCommand('lws:notify:cancel', $cancel);
    $this->assertSame([], $this->runList('lws:notify:list', ['storage' => 'alice']));
    $this->assertCommandFails('The storage alice has no subscription ' . $uuid, 'lws:notify:cancel', $cancel);
    $this->assertCommandFails('There is no storage bob.', 'lws:notify:list', ['storage' => 'bob']);
  }

  /**
   * Tests rotating and listing the webhook signing keys.
   */
  public function testKeys(): void {
    $this->runCommand('lws:notify:key:rotate');
    $message = $this->errorOutput;
    $rows = $this->runList('lws:notify:key:list');
    $this->assertSame(['active'], array_column($rows, 'status'));
    $this->assertStringContainsString('Made the webhook signing key ' . array_key_first($rows) . ' in ', $message);
  }

  /**
   * Tests that what a command changes is announced when it ends.
   *
   * The console ends without ending the kernel.
   */
  public function testChangesByCommands(): void {
    $this->subscription();
    $this->createContainer('root/', 'notes');
    $before = count($this->deliveries);
    $resource = $this->resources->findByPath($this->loadStorage('alice'), 'root/notes/');
    $this->assertNotNull($resource);
    $this->storages->deleteResource($resource, TRUE);
    $this->assertCount($before, $this->deliveries, 'Not before the command ends.');
    $this->runCommand('lws:key:list');
    $this->assertCount($before + 1, $this->deliveries);
    $this->assertStringContainsString(self::STORAGE . 'root/notes/', $this->deliveries[$before]['body']);
  }

}
