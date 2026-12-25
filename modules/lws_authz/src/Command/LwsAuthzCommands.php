<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Command;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lws\Command\ListFormat;
use Drupal\lws_authz\AuthorizationServers;
use Drupal\lws_authz\Entity\TrustedAuthorizationServerInterface;
use Drupal\lws_authz\Entity\TrustedIssuerInterface;
use Drupal\lws_authz\Server\LocalAuthorizationServer;
use Drupal\lws_authz\Server\SigningKeys;
use Drupal\lws_authz\Token\JsonWebKeySet;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console commands for trusted servers and providers, and this site's keys.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsAuthzCommands {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly AuthorizationServers $servers,
    private readonly LocalAuthorizationServer $local,
    private readonly SigningKeys $keys,
  ) {}

  /**
   * Trusts an authorization server, or updates one already trusted.
   */
  #[AsCommand(
    name: 'lws:as:add',
    description: 'Trusts an authorization server, or updates one already trusted.',
    usages: ['main https://as.example --default'],
  )]
  public function addServer(
    SymfonyStyle $io,
    #[Argument('A machine name for the server: lower-case letters, digits and underscores.')]
    string $id,
    #[Argument('Its issuer identifier: the "iss" of its tokens.')]
    string $issuer,
    #[Option('A human-readable name; defaults to the issuer.')]
    ?string $label = NULL,
    #[Option('A file with the JSON Web Key Set of its signing keys, to pin them. Only public key members are kept. Without it, the keys are fetched from its metadata.')]
    ?string $jwks = NULL,
    #[Option('Make it the server of storages that name none.')]
    bool $default = FALSE,
  ): int {
    if (preg_match('/^[a-z0-9_]+$/', $id) !== 1) {
      throw new \InvalidArgumentException('The ID must be lower-case letters, digits and underscores.');
    }
    if ($id === LocalAuthorizationServer::ID) {
      throw new \InvalidArgumentException('"local" names this site\'s own authorization server.');
    }
    if (!in_array(parse_url($issuer, PHP_URL_SCHEME), ['https', 'http'], TRUE)) {
      throw new \InvalidArgumentException('The issuer must be an HTTPS URL.');
    }
    $keys = $jwks === NULL ? NULL : self::keyFile($jwks);

    $storage = $this->entityTypeManager->getStorage('lws_trusted_as');
    $server = $storage->load($id) ?? $storage->create(['id' => $id]);
    assert($server instanceof TrustedAuthorizationServerInterface);
    $server->set('label', $label ?? $issuer);
    $server->set('issuer', $issuer);
    $server->set('jwks', $keys);
    $server->save();
    if ($default) {
      $this->configFactory->getEditable('lws_authz.settings')->set('authorization_server', $id)->save();
    }
    $io->getErrorStyle()->success(sprintf(
      'Trusted %s as %s%s, with %s.',
      $issuer,
      $id,
      $default ? ', the default' : '',
      $keys === NULL ? 'keys from its metadata' : 'pinned keys',
    ));
    return Command::SUCCESS;
  }

  /**
   * Lists this site's authorization server and the trusted ones.
   */
  #[AsCommand(name: 'lws:as:list', description: "Lists this site's authorization server and the trusted ones.")]
  public function listServers(
    SymfonyStyle $io,
    #[Option('The format of the list; csv and json have every field.')]
    ListFormat $format = ListFormat::Table,
  ): int {
    $default = $this->servers->defaultId();
    $rows = [
      LocalAuthorizationServer::ID => [
        'id' => LocalAuthorizationServer::ID,
        'label' => (string) $this->local->label(),
        'issuer' => $this->local->getIssuer(),
        'keys' => $this->local->isAvailable() ? 'this site\'s' : 'none: no key directory',
        'default' => $default === LocalAuthorizationServer::ID ? 'yes' : '',
      ],
    ];
    foreach ($this->entityTypeManager->getStorage('lws_trusted_as')->loadMultiple() as $server) {
      if ($server instanceof TrustedAuthorizationServerInterface) {
        $rows[(string) $server->id()] = [
          'id' => $server->id(),
          'label' => $server->label(),
          'issuer' => $server->getIssuer(),
          'keys' => $server->getJwks() === NULL ? 'discovered' : 'pinned',
          'default' => $server->id() === $default ? 'yes' : '',
        ];
      }
    }
    $format->print($io, [
      'id' => 'ID',
      'label' => 'Label',
      'issuer' => 'Issuer',
      'keys' => 'Keys',
      'default' => 'Default',
    ], $rows, ['id', 'issuer', 'keys', 'default']);
    return Command::SUCCESS;
  }

  /**
   * Stops trusting an authorization server.
   */
  #[AsCommand(name: 'lws:as:delete', description: 'Stops trusting an authorization server.')]
  public function deleteServer(
    SymfonyStyle $io,
    #[Argument('The machine name of the server.')]
    string $id,
  ): int {
    $server = $this->entityTypeManager->getStorage('lws_trusted_as')->load($id)
      ?? throw new \InvalidArgumentException(sprintf('There is no authorization server %s.', $id));
    $server->delete();
    $io->getErrorStyle()->success(sprintf('No longer trusting %s.', $id));
    return Command::SUCCESS;
  }

  /**
   * Trusts an OpenID Provider, or updates one already trusted.
   */
  #[AsCommand(
    name: 'lws:op:add',
    description: 'Trusts an OpenID Provider, or updates one already trusted.',
    help: 'It is trusted for the subjects whose documents name it, unless --any-subject is given.',
    usages: ['keycloak https://idp.example/realms/main --any-audience'],
  )]
  public function addProvider(
    SymfonyStyle $io,
    #[Argument('A machine name for the provider: lower-case letters, digits and underscores.')]
    string $id,
    #[Argument('Its issuer identifier: the "iss" of its ID Tokens.')]
    string $issuer,
    #[Option('A human-readable name; defaults to the issuer.')]
    ?string $label = NULL,
    #[Option('A file with the JSON Web Key Set of its signing keys, to pin them. Without it, they are discovered.')]
    ?string $jwks = NULL,
    #[Option('Accept ID Tokens that do not name this authorization server in "aud". They must name their "azp" there either way.')]
    bool $anyAudience = FALSE,
    #[Option('Trust it for any subject, without dereferencing the subject\'s document.')]
    bool $anySubject = FALSE,
  ): int {
    if (preg_match('/^[a-z0-9_]+$/', $id) !== 1) {
      throw new \InvalidArgumentException('The ID must be lower-case letters, digits and underscores.');
    }
    if (!in_array(parse_url($issuer, PHP_URL_SCHEME), ['https', 'http'], TRUE)) {
      throw new \InvalidArgumentException('The issuer must be an HTTPS URL.');
    }
    $storage = $this->entityTypeManager->getStorage('lws_trusted_issuer');
    foreach ($storage->loadByProperties(['issuer' => $issuer]) as $other) {
      if ($other->id() !== $id) {
        throw new \InvalidArgumentException(sprintf('The provider %s has this issuer.', $other->id()));
      }
    }
    $provider = $storage->load($id) ?? $storage->create(['id' => $id]);
    assert($provider instanceof TrustedIssuerInterface);
    $provider->set('label', $label ?? $issuer);
    $provider->set('issuer', $issuer);
    $provider->set('jwks', $jwks === NULL ? NULL : self::keyFile($jwks));
    $provider->set('require_as_audience', !$anyAudience);
    $provider->set('verify_subject', !$anySubject);
    $provider->set('status', TRUE);
    $provider->save();
    $io->getErrorStyle()->success(sprintf(
      'Trusted the OpenID Provider %s as %s: %s; %s.',
      $issuer,
      $id,
      $anyAudience ? 'its ID Tokens must name their client' : 'its ID Tokens must name this server and their client',
      $anySubject ? 'for any subject' : 'for subjects whose documents name it',
    ));
    return Command::SUCCESS;
  }

  /**
   * Lists the trusted OpenID Providers.
   */
  #[AsCommand(name: 'lws:op:list', description: 'Lists the trusted OpenID Providers.')]
  public function listProviders(
    SymfonyStyle $io,
    #[Option('The format of the list; csv and json have every field.')]
    ListFormat $format = ListFormat::Table,
  ): int {
    $rows = [];
    foreach ($this->entityTypeManager->getStorage('lws_trusted_issuer')->loadMultiple() as $provider) {
      if ($provider instanceof TrustedIssuerInterface) {
        $rows[(string) $provider->id()] = [
          'id' => $provider->id(),
          'label' => $provider->label(),
          'issuer' => $provider->getIssuer(),
          'keys' => $provider->getJwks() === NULL ? 'discovered' : 'pinned',
          'audience' => $provider->requiresAsAudience() ? 'this server and the client' : 'the client',
          'subjects' => $provider->verifiesSubject() ? 'those naming it' : 'any',
          'status' => $provider->status() ? 'enabled' : 'disabled',
        ];
      }
    }
    $format->print($io, [
      'id' => 'ID',
      'label' => 'Label',
      'issuer' => 'Issuer',
      'keys' => 'Keys',
      'audience' => 'Audience',
      'subjects' => 'Subjects',
      'status' => 'Status',
    ], $rows, ['id', 'issuer', 'keys', 'audience', 'subjects', 'status']);
    return Command::SUCCESS;
  }

  /**
   * Stops trusting an OpenID Provider.
   */
  #[AsCommand(name: 'lws:op:delete', description: 'Stops trusting an OpenID Provider.')]
  public function deleteProvider(
    SymfonyStyle $io,
    #[Argument('The machine name of the provider.')]
    string $id,
  ): int {
    $provider = $this->entityTypeManager->getStorage('lws_trusted_issuer')->load($id)
      ?? throw new \InvalidArgumentException(sprintf('There is no OpenID Provider %s.', $id));
    $provider->delete();
    $io->getErrorStyle()->success(sprintf('No longer trusting the OpenID Provider %s.', $id));
    return Command::SUCCESS;
  }

  /**
   * Makes a new signing key for this site's authorization server.
   *
   * The new key signs from now on. The previous one stays published for as
   * long as tokens it signed may be valid; keys past that are deleted. Run it
   * as the web server's user: a key file is readable by its owner only.
   */
  #[AsCommand(
    name: 'lws:key:rotate',
    description: "Makes a new signing key for this site's authorization server.",
    help: "The new key signs from now on. The previous one stays published for as long as tokens it signed may be valid. Run it as the web server's user: a key file is readable by its owner only.",
  )]
  public function rotateKey(SymfonyStyle $io): int {
    $directory = $this->keys->directory()
      ?? throw new \InvalidArgumentException("No signing key directory is configured: set \$settings['lws_authz_key_directory'] or the private file path.");
    $kid = $this->keys->rotate();
    $io->getErrorStyle()->success(sprintf('Made the signing key %s in %s; it signs from now on.', $kid, $directory));
    return Command::SUCCESS;
  }

  /**
   * Lists the signing keys of this site's authorization server.
   */
  #[AsCommand(name: 'lws:key:list', description: "Lists the signing keys of this site's authorization server.")]
  public function listKeys(
    SymfonyStyle $io,
    #[Option('The format of the list.')]
    ListFormat $format = ListFormat::Table,
  ): int {
    $rows = [];
    foreach ($this->keys->inventory() as $i => $key) {
      $rows[$key['kid']] = [
        'kid' => $key['kid'],
        'created' => gmdate('Y-m-d H:i:s', $key['created']) . 'Z',
        'status' => $i === 0 ? 'active' : ($key['published'] ? 'published' : 'retired'),
      ];
    }
    $format->print($io, ['kid' => 'Key ID', 'created' => 'Made', 'status' => 'Status'], $rows);
    return Command::SUCCESS;
  }

  /**
   * A key set from a file, as pinned keys: public members only.
   *
   * @throws \InvalidArgumentException
   */
  private static function keyFile(string $file): string {
    $json = @file_get_contents($file);
    if ($json === FALSE) {
      throw new \InvalidArgumentException(sprintf('Cannot read %s.', $file));
    }
    $keys = JsonWebKeySet::parse($json);
    if ($keys->count() === 0) {
      throw new \InvalidArgumentException('The key set has no signing keys of a kind this site verifies: EC P-256 or P-384, Ed25519, or RSA of 2048 bits or more.');
    }
    return json_encode($keys->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  }

}
