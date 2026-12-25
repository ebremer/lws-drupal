<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_agent_users\Kernel;

use Drupal\Tests\lws\Traits\ConsoleTrait;
use Drupal\lws_agent_users\AgentUsers;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the commands for the users agents act as.
 */
#[Group('lws_agent_users')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends AgentUsersKernelTestBase {

  use ConsoleTrait;

  /**
   * Tests linking, finding and unlinking an agent.
   */
  public function testLink(): void {
    $bob = $this->createUser([], 'bob');
    $this->assertSame(self::BOB . " acts as no user.\n", $this->runCommand('lws:agent-users:find', ['agent' => self::BOB]));
    $this->runCommand('lws:agent-users:link', ['user' => 'bob', 'agent' => self::BOB]);
    $this->assertStringContainsString(self::BOB . ' acts as bob.', $this->errorOutput);
    $this->assertStringStartsWith(self::BOB . ' acts as bob (' . $bob->id() . '), in the groups ', $this->runCommand('lws:agent-users:find', ['agent' => self::BOB]));

    $this->createUser([], 'eve');
    $eve = ['user' => 'eve', 'agent' => self::BOB];
    $this->assertCommandFails('This agent already acts as bob.', 'lws:agent-users:link', $eve);
    $this->runCommand('lws:agent-users:unlink', ['user' => (string) $bob->id()]);
    $this->assertSame(self::BOB . " acts as no user.\n", $this->runCommand('lws:agent-users:find', ['agent' => self::BOB]));
    $this->assertCommandFails('There is no user mallory.', 'lws:agent-users:unlink', ['user' => 'mallory']);
  }

  /**
   * Tests deleting the accounts of agents unseen for long.
   */
  public function testPrune(): void {
    $long = time() - 40 * 86400;
    $this->createUser([], 'gone', FALSE, [
      AgentUsers::URI_FIELD => 'https://agents.example/gone',
      AgentUsers::PROVISIONED_FIELD => TRUE,
      'created' => $long,
      'access' => $long,
    ]);
    $this->config('lws_agent_users.settings')->set('prune_after_days', 30)->save();
    $this->runCommand('lws:agent-users:prune');
    $this->assertStringContainsString('Deleted 1 accounts.', $this->errorOutput);
    $this->assertNull($this->agentUsers->userOf('https://agents.example/gone'));
  }

}
