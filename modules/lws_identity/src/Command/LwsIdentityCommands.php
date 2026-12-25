<?php

declare(strict_types=1);

namespace Drupal\lws_identity\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lws\Command\ListFormat;
use Drupal\lws_identity\AgentDocuments;
use Drupal\lws_identity\AgentKeys;
use Drupal\lws_identity\AgentUris;
use Drupal\lws_identity\InvalidAgentKeyException;
use Drupal\lws_identity\Provisioner;
use Drupal\user\UserInterface;
use Ebremer\Lws\Auth\SigningKey;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console commands for the agents of this site's users, and their keys.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsIdentityCommands {

  public function __construct(
    private readonly AgentUris $uris,
    private readonly AgentKeys $keys,
    private readonly Provisioner $provisioner,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Shows a user's agent URI and keys.
   */
  #[AsCommand(
    name: 'lws:agent:show',
    description: "Shows a user's agent URI and keys.",
    help: 'The agent URI goes to standard error, and the list of its keys to standard output.',
    usages: ['alice'],
  )]
  public function show(
    SymfonyStyle $io,
    #[Argument('The user: a name, an ID or an e-mail address.')]
    string $user,
    #[Option('The format of the list of keys.')]
    ListFormat $format = ListFormat::Table,
  ): int {
    $account = $this->user($user);
    $io->getErrorStyle()->writeln(sprintf(
      '%s: %s',
      AgentDocuments::hasAgent($account) ? 'Agent' : 'No agent (blocked, or without the "use lws agent identity" permission)',
      $this->uris->uriOf($account),
    ), OutputInterface::OUTPUT_RAW);
    $rows = [];
    foreach ($this->keys->keysOf((int) $account->id()) as $key) {
      $expires = $key->getExpires();
      $rows[$key->getKeyId()] = [
        'kid' => $key->getKeyId(),
        'label' => (string) $key->label(),
        'type' => AgentKeys::describe($key->getJwk()),
        'expires' => $expires === NULL ? '' : gmdate('Y-m-d\TH:i:s\Z', $expires),
      ];
    }
    $format->print($io, ['kid' => 'Key ID', 'label' => 'Label', 'type' => 'Type', 'expires' => 'Expires'], $rows);
    return Command::SUCCESS;
  }

  /**
   * Adds a public key to a user's agent.
   */
  #[AsCommand(
    name: 'lws:agent:key-add',
    description: "Adds a public key to a user's agent.",
    usages: ['alice key.pub.json --label=laptop'],
  )]
  public function addKey(
    SymfonyStyle $io,
    #[Argument('The user: a name, an ID or an e-mail address.')]
    string $user,
    #[Argument('A file with the public JWK, or "-" to read it from standard input.')]
    string $file,
    #[Option('What the key is for; its key ID by default.')]
    string $label = '',
    #[Option('When the key stops working: a date or time PHP understands, in UTC, such as 2027-01-01 or "+90 days". Never by default.')]
    ?string $expires = NULL,
  ): int {
    $account = $this->user($user);
    $json = @file_get_contents($file === '-' ? 'php://stdin' : $file);
    if ($json === FALSE) {
      throw new \RuntimeException(sprintf('Cannot read %s.', $file));
    }
    $key = $this->keys->add($account, $json, $label, self::expires($expires));
    $io->getErrorStyle()->success(sprintf('Added the key %s to %s', $key->getKeyId(), $this->uris->uriOf($account)));
    return Command::SUCCESS;
  }

  /**
   * Generates a key pair for a user's agent, and prints the private key.
   */
  #[AsCommand(
    name: 'lws:agent:key-generate',
    description: "Generates a key pair for a user's agent, and prints the private key.",
    help: 'The private key goes to standard output, as a JWK which a program can then sign credentials with, and is not stored. Everything else goes to standard error.',
    usages: ['alice --label=backup-bot > alice.jwk'],
  )]
  public function generateKey(
    SymfonyStyle $io,
    #[Argument('The user: a name, an ID or an e-mail address.')]
    string $user,
    #[Option('ES256, ES384 or EdDSA.')]
    string $algorithm = 'ES256',
    #[Option('What the key is for; its key ID by default.')]
    string $label = '',
    #[Option('When the key stops working: a date or time PHP understands, in UTC. Never by default.')]
    ?string $expires = NULL,
  ): int {
    $account = $this->user($user);
    try {
      $signingKey = SigningKey::generate($algorithm);
    }
    catch (\InvalidArgumentException $e) {
      throw new InvalidAgentKeyException($e->getMessage(), 0, $e);
    }
    $public = $signingKey->publicKey->jwk() + ['alg' => $signingKey->algorithm()];
    $key = $this->keys->add($account, $public, $label, self::expires($expires));
    // Only this output ever holds the private key: it is not stored.
    $private = $signingKey->jwk() + [
      'alg' => $signingKey->algorithm(),
      'kid' => $key->getKeyId(),
    ];
    $io->writeln(json_encode($private, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
    $io->getErrorStyle()->success(sprintf('Added the key %s to %s. Keep the private key printed to standard output: it is not stored.', $key->getKeyId(), $this->uris->uriOf($account)));
    return Command::SUCCESS;
  }

  /**
   * Removes a key from a user's agent.
   */
  #[AsCommand(name: 'lws:agent:key-delete', description: "Removes a key from a user's agent.")]
  public function deleteKey(
    SymfonyStyle $io,
    #[Argument('The user: a name, an ID or an e-mail address.')]
    string $user,
    #[Argument('The key ID, as lws:agent:show lists it.')]
    string $kid,
  ): int {
    $account = $this->user($user);
    $key = $this->keys->find((int) $account->id(), $kid)
      ?? throw new \InvalidArgumentException(sprintf('The agent of %s has no key %s.', $account->getAccountName(), $kid));
    $key->delete();
    $io->getErrorStyle()->success(sprintf('Removed the key %s.', $kid));
    return Command::SUCCESS;
  }

  /**
   * Creates a storage for a user's agent, controlled by it.
   */
  #[AsCommand(
    name: 'lws:agent:provision',
    description: "Creates a storage for a user's agent, controlled by it.",
    help: 'The storage is named after the user, controlled by their agent and owned by them, even if they had one before.',
    usages: ['alice'],
  )]
  public function provision(
    SymfonyStyle $io,
    #[Argument('The user: a name, an ID or an e-mail address.')]
    string $user,
  ): int {
    $storage = $this->provisioner->provision($this->user($user));
    $io->getErrorStyle()->success(sprintf('Created the storage %s.', $storage->getSlug()));
    return Command::SUCCESS;
  }

  /**
   * The user a name, an ID or an e-mail address names.
   *
   * @throws \InvalidArgumentException
   *   When there is none.
   */
  private function user(string $name): UserInterface {
    $storage = $this->entityTypeManager->getStorage('user');
    $users = ctype_digit($name) ? [$storage->load((int) $name)] : $storage->loadByProperties([str_contains($name, '@') ? 'mail' : 'name' => $name]);
    $user = reset($users);
    if (!$user instanceof UserInterface || $user->isAnonymous()) {
      throw new \InvalidArgumentException(sprintf('There is no user %s.', $name));
    }
    return $user;
  }

  /**
   * The Unix time an --expires option names, or NULL.
   *
   * @throws \InvalidArgumentException
   */
  private static function expires(?string $value): ?int {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    $time = strtotime($value . ' UTC');
    if ($time === FALSE) {
      $time = strtotime($value);
    }
    if ($time === FALSE) {
      throw new \InvalidArgumentException(sprintf('%s is not a date or time.', $value));
    }
    return $time;
  }

}
