<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_identity\Kernel;

use Drupal\Tests\lws\Traits\ConsoleTrait;
use Drupal\lws_identity\InvalidAgentKeyException;
use Ebremer\Lws\Auth\SigningKey;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the commands for the agents of this site's users, and their keys.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends IdentityKernelTestBase {

  use ConsoleTrait;

  /**
   * Tests adding, showing and removing an agent's keys.
   */
  public function testKeys(): void {
    $alice = $this->agentUser('alice');
    $file = $this->siteDirectory . '/key.pub.json';
    file_put_contents($file, json_encode(SigningKey::generateP256()->publicKey->jwk(), JSON_THROW_ON_ERROR));
    $add = ['user' => 'alice', 'file' => $file];
    $this->runCommand('lws:agent:key-add', $add + ['--label' => 'laptop', '--expires' => '2099-01-01']);
    $this->assertStringContainsString($this->uris->uriOf($alice), $this->errorOutput);

    // By ID, and with the URI apart from the list.
    $rows = $this->runList('lws:agent:show', ['user' => (string) $alice->id()]);
    $this->assertSame('Agent: ' . $this->uris->uriOf($alice), $this->errorOutput);
    $this->assertCount(1, $rows);
    $kid = (string) array_key_first($rows);
    $this->assertSame(['laptop', '2099-01-01T00:00:00Z'], [$rows[$kid]['label'], $rows[$kid]['expires']]);

    $delete = ['user' => 'alice', 'kid' => $kid];
    $this->runCommand('lws:agent:key-delete', $delete);
    $this->assertSame([], $this->runList('lws:agent:show', ['user' => 'alice']));
    $this->assertCommandFails('The agent of alice has no key ' . $kid, 'lws:agent:key-delete', $delete);
    $this->assertCommandFails('is not a date or time', 'lws:agent:key-add', $add + ['--expires' => 'someday']);
    $this->assertCommandFails('Cannot read', 'lws:agent:key-add', ['file' => $file . '.gone'] + $add);
    $this->assertCommandFails('There is no user bob.', 'lws:agent:show', ['user' => 'bob']);
  }

  /**
   * Tests that generating a key prints the private key and nothing else.
   */
  public function testGenerateKey(): void {
    $alice = $this->agentUser('alice');
    $output = $this->runCommand('lws:agent:key-generate', [
      'user' => 'alice',
      '--algorithm' => 'EdDSA',
      '--label' => 'bot',
    ]);
    $private = json_decode($output, TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(['Ed25519', 'EdDSA'], [$private['crv'], $private['alg']]);
    $this->assertNotEmpty($private['d']);
    $this->assertStringNotContainsString($private['d'], $this->errorOutput);
    $key = $this->keys->find((int) $alice->id(), $private['kid']);
    $this->assertNotNull($key);
    $this->assertArrayNotHasKey('d', $key->getJwk());
    $this->assertSame('bot', $key->label());

    $this->expectException(InvalidAgentKeyException::class);
    $this->runCommand('lws:agent:key-generate', ['user' => 'alice', '--algorithm' => 'HS256']);
  }

  /**
   * Tests making a storage for an agent.
   */
  public function testProvision(): void {
    $alice = $this->agentUser('alice');
    $this->runCommand('lws:agent:provision', ['user' => 'alice']);
    $this->assertSame([$this->uris->uriOf($alice)], $this->loadStorage('alice')->getControllers());
  }

}
