<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Command;

use Drupal\lws\Command\ListFormat;
use Drupal\lws\Storage\StorageRef;
use Drupal\lws_authz\Policy\Permission;
use Drupal\lws_authz\Policy\PolicyParser;
use Drupal\lws_authz\Policy\PolicyStore;
use Drupal\lws_authz\Policy\Target;
use Drupal\lws_storage\StorageRegistry;
use Ebremer\Lws\Json\Json;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console commands for the access policies of storages.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsPolicyCommands {

  public function __construct(
    private readonly StorageRegistry $storages,
    private readonly PolicyParser $parser,
    private readonly PolicyStore $policies,
  ) {}

  /**
   * Adds an access policy to a storage.
   *
   * @param \Symfony\Component\Console\Style\SymfonyStyle $io
   *   The input and output.
   * @param string $storage
   *   The storage slug.
   * @param string|null $assignee
   *   The agent URI, "public" or "authenticated".
   * @param list<string> $action
   *   What it permits.
   * @param list<string> $target
   *   The URIs of the resources it covers.
   * @param string $targetType
   *   Which resources in the containers it covers.
   * @param string|null $until
   *   When it ends.
   * @param string|null $client
   *   The only client it permits.
   * @param string|null $json
   *   A file with a permission object, instead of the other options.
   */
  #[AsCommand(
    name: 'lws:policy:add',
    description: 'Adds an access policy to a storage.',
    usages: [
      'alice public --target=https://storage.example/lws/alice/root/public/',
      'alice https://id.example/bob --action=read --action=create --until=2026-12-31T23:59:59Z',
    ],
  )]
  public function addPolicy(
    SymfonyStyle $io,
    #[Argument('The storage slug.')]
    string $storage,
    #[Argument('The agent URI; "public" for everyone, or "authenticated" for every authenticated agent. Not with --json.')]
    ?string $assignee = NULL,
    #[Option('read, create, modify or delete. Repeat for several; read by default.')]
    array $action = [],
    #[Option('A resource URI; a container, whose URI ends in a slash, includes everything in it. Repeat for several; the root container by default.')]
    array $target = [],
    #[Option('Which resources in the containers it covers: StorageResource (all), Container or DataResource.')]
    string $targetType = 'StorageResource',
    #[Option('An xsd:dateTime with a time zone, after which it permits nothing.')]
    ?string $until = NULL,
    #[Option('The client_id of the only client it permits.')]
    ?string $client = NULL,
    #[Option('A file with a permission object of an ODRL policy (lws10-odrl-profile §4.4), instead of the other options.')]
    ?string $json = NULL,
  ): int {
    $ref = $this->storage($storage);
    if ($json !== NULL) {
      $content = @file_get_contents($json);
      if ($content === FALSE) {
        throw new \InvalidArgumentException(sprintf('Cannot read %s.', $json));
      }
      $document = Json::decode($content);
    }
    else {
      $assignee = match ($assignee) {
        NULL => throw new \InvalidArgumentException('Name the assignee, or give --json.'),
        'public' => Permission::PUBLIC,
        'authenticated' => Permission::AUTHENTICATED,
        default => $assignee,
      };
      $document = Permission::document(
        $assignee,
        $action ?: ['read'],
        $targetType,
        $target ?: [$ref->uri . 'root/'],
        $until,
        $client,
      );
    }
    $policy = $this->policies->add($ref, $this->parser->parse($document, $ref));
    $io->getErrorStyle()->success(sprintf('Added policy %s to %s.', $policy->id(), $storage));
    return Command::SUCCESS;
  }

  /**
   * Lists the access policies of a storage.
   */
  #[AsCommand(name: 'lws:policy:list', description: 'Lists the access policies of a storage.')]
  public function listPolicies(
    SymfonyStyle $io,
    #[Argument('The storage slug.')]
    string $storage,
    #[Option('The format of the list; csv and json have every field.')]
    ListFormat $format = ListFormat::Table,
  ): int {
    $rows = [];
    foreach ($this->policies->forStorage($this->storage($storage)->id) as $id => $entity) {
      $policy = $entity->toPermission();
      $rows[$id] = [
        'id' => $id,
        'assignee' => $policy->assignee,
        'actions' => implode(', ', $policy->actions),
        'target' => Json::encode(array_map(static fn (Target $target): string|array => $target->toJson(), $policy->targets)),
        'constraints' => Json::encode(array_map(static fn ($constraint) => $constraint->toJson(), $policy->constraints)),
        'source' => $entity->getSource(),
      ];
    }
    $format->print($io, [
      'id' => 'ID',
      'assignee' => 'Assignee',
      'actions' => 'Actions',
      'target' => 'Target',
      'constraints' => 'Constraints',
      'source' => 'Source',
    ], $rows, ['id', 'assignee', 'actions', 'target', 'constraints']);
    return Command::SUCCESS;
  }

  /**
   * Deletes an access policy, with immediate effect.
   */
  #[AsCommand(name: 'lws:policy:delete', description: 'Deletes an access policy, with immediate effect.')]
  public function deletePolicy(
    SymfonyStyle $io,
    #[Argument('The storage slug.')]
    string $storage,
    #[Argument('The policy ID, as lws:policy:list shows it.')]
    int $id,
  ): int {
    $policy = $this->policies->load($this->storage($storage)->id, $id)
      ?? throw new \InvalidArgumentException(sprintf('%s has no policy %d.', $storage, $id));
    $policy->delete();
    $io->getErrorStyle()->success(sprintf('Deleted policy %d of %s.', $id, $storage));
    return Command::SUCCESS;
  }

  /**
   * A storage by slug.
   *
   * @throws \InvalidArgumentException
   */
  private function storage(string $slug): StorageRef {
    return $this->storages->get($slug) ?? throw new \InvalidArgumentException(sprintf('There is no storage %s.', $slug));
  }

}
