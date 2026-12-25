<?php

declare(strict_types=1);

namespace Drupal\Tests\lws_authz\Kernel;

use Drupal\Tests\lws\Traits\ConsoleTrait;
use Drupal\Tests\lws_storage\Kernel\LwsStorageKernelTestBase;
use Drupal\lws_authz\Entity\TrustedAuthorizationServerInterface;
use Drupal\lws_authz\Entity\TrustedIssuerInterface;
use Ebremer\Lws\Auth\SigningKey;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the commands for trusted servers and providers, and signing keys.
 */
#[Group('lws')]
#[RunTestsInSeparateProcesses]
final class CommandsTest extends LwsStorageKernelTestBase {

  use ConsoleTrait;

  /**
   * A file with a key set of one key, private member and all.
   */
  private function keySet(): string {
    $file = $this->siteDirectory . '/jwks.json';
    file_put_contents($file, json_encode(['keys' => [SigningKey::generateP256()->jwk() + ['kid' => 'one']]], JSON_THROW_ON_ERROR));
    return $file;
  }

  /**
   * Tests trusting authorization servers.
   */
  public function testServers(): void {
    $this->runCommand('lws:as:add', ['id' => 'main', 'issuer' => 'https://main.example', '--default' => TRUE]);
    $this->assertStringContainsString('Trusted https://main.example as main, the default, with keys from its metadata.', $this->errorOutput);
    $this->assertSame('main', $this->config('lws_authz.settings')->get('authorization_server'));
    $this->runCommand('lws:as:add', [
      'id' => 'pinned',
      'issuer' => 'https://pinned.example',
      '--label' => 'Pinned',
      '--jwks' => $this->keySet(),
    ]);
    $pinned = $this->container->get('entity_type.manager')->getStorage('lws_trusted_as')->load('pinned');
    $this->assertInstanceOf(TrustedAuthorizationServerInterface::class, $pinned);
    $this->assertStringNotContainsString('"d"', (string) $pinned->getJwks(), 'Only public members are kept.');

    $rows = $this->runList('lws:as:list');
    $this->assertEqualsCanonicalizing(['local', 'main', 'pinned', 'test'], array_keys($rows));
    $this->assertSame([
      'id' => 'main',
      'label' => 'https://main.example',
      'issuer' => 'https://main.example',
      'keys' => 'discovered',
      'default' => 'yes',
    ], $rows['main']);
    $this->assertSame([
      'id' => 'pinned',
      'label' => 'Pinned',
      'issuer' => 'https://pinned.example',
      'keys' => 'pinned',
      'default' => '',
    ], $rows['pinned']);

    $this->runCommand('lws:as:delete', ['id' => 'pinned']);
    $this->assertArrayNotHasKey('pinned', $this->runList('lws:as:list'));
    $this->assertCommandFails('There is no authorization server pinned.', 'lws:as:delete', ['id' => 'pinned']);
    $this->assertCommandFails('"local" names', 'lws:as:add', ['id' => 'local', 'issuer' => 'https://main.example']);
    $this->assertCommandFails('lower-case letters', 'lws:as:add', ['id' => 'Main', 'issuer' => 'https://main.example']);
    $this->assertCommandFails('HTTPS URL', 'lws:as:add', ['id' => 'ftp', 'issuer' => 'ftp://main.example']);
    $other = ['id' => 'other', 'issuer' => 'https://other.example', '--jwks' => '/nowhere'];
    $this->assertCommandFails('Cannot read', 'lws:as:add', $other);
  }

  /**
   * Tests trusting OpenID Providers.
   */
  public function testProviders(): void {
    $this->runCommand('lws:op:add', [
      'id' => 'keycloak',
      'issuer' => 'https://idp.example/realms/main',
      '--any-audience' => TRUE,
    ]);
    $provider = $this->container->get('entity_type.manager')->getStorage('lws_trusted_issuer')->load('keycloak');
    $this->assertInstanceOf(TrustedIssuerInterface::class, $provider);
    $this->assertFalse($provider->requiresAsAudience());
    $this->assertTrue($provider->verifiesSubject());
    $this->runCommand('lws:op:add', [
      'id' => 'strict',
      'issuer' => 'https://strict.example',
      '--any-subject' => TRUE,
      '--jwks' => $this->keySet(),
    ]);

    $rows = $this->runList('lws:op:list');
    $this->assertSame(['keycloak', 'strict'], array_keys($rows));
    $this->assertSame(['discovered', 'the client', 'those naming it', 'enabled'], [
      $rows['keycloak']['keys'],
      $rows['keycloak']['audience'],
      $rows['keycloak']['subjects'],
      $rows['keycloak']['status'],
    ]);
    $this->assertSame(['pinned', 'this server and the client', 'any'], [
      $rows['strict']['keys'],
      $rows['strict']['audience'],
      $rows['strict']['subjects'],
    ]);

    $again = ['id' => 'again', 'issuer' => 'https://strict.example'];
    $this->assertCommandFails('The provider strict has this issuer.', 'lws:op:add', $again);
    $this->runCommand('lws:op:delete', ['id' => 'strict']);
    $this->assertSame(['keycloak'], array_keys($this->runList('lws:op:list')));
    $this->assertCommandFails('There is no OpenID Provider strict.', 'lws:op:delete', ['id' => 'strict']);
  }

  /**
   * Tests rotating and listing the site's signing keys.
   */
  public function testKeys(): void {
    $this->assertSame([], $this->runList('lws:key:list'));
    $this->runCommand('lws:key:rotate');
    $this->assertMatchesRegularExpression('/Made the signing key \S+ in \S+; it signs from now on\./', $this->errorOutput);
    $rows = array_values($this->runList('lws:key:list'));
    $this->assertCount(1, $rows);
    $this->assertSame('active', $rows[0]['status']);
    $this->assertStringContainsString($rows[0]['kid'], $this->runCommand('lws:key:list'));
  }

}
