<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lws\Command\ListFormat;
use Drupal\lws\Routing\LwsUrlGenerator;
use Drupal\lws_storage\Content\ContentSweeper;
use Drupal\lws_storage\Entity\LwsStorageInterface;
use Drupal\lws_storage\StorageManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console commands for LWS storages.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsStorageCommands {

  public function __construct(
    private readonly StorageManager $storages,
    private readonly LwsUrlGenerator $urls,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ContentSweeper $sweeper,
  ) {}

  /**
   * Creates a storage and its root container.
   *
   * @param \Symfony\Component\Console\Style\SymfonyStyle $io
   *   The input and output.
   * @param string $slug
   *   The URI segment naming the storage.
   * @param string|null $label
   *   A human-readable name.
   * @param list<string> $controller
   *   The URIs of the agents with full control.
   * @param int|null $owner
   *   The ID of the user who administers it.
   * @param string|null $authorizationServer
   *   The ID of its authorization server.
   * @param int|null $quota
   *   The most content it may hold, in bytes.
   * @param int|null $pageSize
   *   The members on one page of a container listing.
   */
  #[AsCommand(
    name: 'lws:storage:create',
    description: 'Creates a storage and its root container.',
    usages: ['alice --controller=https://id.example/alice'],
  )]
  public function createStorage(
    SymfonyStyle $io,
    #[Argument('The URI segment naming the storage: lower-case letters, digits and hyphens.')]
    string $slug,
    #[Option('A human-readable name; defaults to the slug.')]
    ?string $label = NULL,
    #[Option('The URI of an agent with full control of the storage. Repeat for several.')]
    array $controller = [],
    #[Option('The ID of the Drupal user who administers the storage.')]
    ?int $owner = NULL,
    #[Option('The ID of the authorization server whose tokens it accepts: "local" for this site\'s own, or a trusted server\'s; defaults to the site default (see lws:as:list).')]
    ?string $authorizationServer = NULL,
    #[Option('The most content the storage may hold, in bytes. No limit by default.')]
    ?int $quota = NULL,
    #[Option('The members on one page of a container listing. The site default (lws_storage.settings:page_size) by default.')]
    ?int $pageSize = NULL,
  ): int {
    $storage = $this->storages->createStorage($slug, $label ?? $slug, $controller, $owner, $authorizationServer, $quota, $pageSize);
    $io->getErrorStyle()->success(sprintf('Created storage %s at %s', $storage->getSlug(), $this->urls->storageUri($storage->getSlug())));
    return Command::SUCCESS;
  }

  /**
   * Lists storages.
   */
  #[AsCommand(name: 'lws:storage:list', description: 'Lists storages.')]
  public function listStorages(
    SymfonyStyle $io,
    #[Option('The format of the list; csv and json have every field.')]
    ListFormat $format = ListFormat::Table,
  ): int {
    $rows = [];
    foreach ($this->entityTypeManager->getStorage('lws_storage')->loadMultiple() as $storage) {
      if ($storage instanceof LwsStorageInterface) {
        $rows[$storage->getSlug()] = [
          'slug' => $storage->getSlug(),
          'label' => $storage->label(),
          'uri' => $this->urls->storageUri($storage->getSlug()),
          'controllers' => implode(', ', $storage->getControllers()),
          'authorization_server' => $storage->getAuthorizationServerId() ?? '(default)',
          'used' => $storage->getUsedBytes(),
          'quota' => $storage->getQuotaBytes() ?? '',
          'status' => $storage->isEnabled() ? 'enabled' : 'blocked',
        ];
      }
    }
    ksort($rows);
    $format->print($io, [
      'slug' => 'Slug',
      'label' => 'Label',
      'uri' => 'Storage URI',
      'controllers' => 'Controllers',
      'authorization_server' => 'Authorization server',
      'used' => 'Used',
      'quota' => 'Quota',
      'status' => 'Status',
    ], $rows, ['slug', 'uri', 'controllers', 'authorization_server', 'status']);
    return Command::SUCCESS;
  }

  /**
   * Deletes LWS content that nothing refers to any more.
   *
   * Unused file entities of former versions and deleted resources, and bytes
   * left without a file entity by a process that died while writing. Bytes
   * younger than an hour are kept: they may belong to a write in progress.
   */
  #[AsCommand(
    name: 'lws:gc',
    description: 'Deletes LWS content that nothing refers to any more.',
    help: 'Files queued by deletes are deleted on cron, by the queue lws_storage_gc.',
  )]
  public function collectGarbage(SymfonyStyle $io): int {
    $swept = $this->sweeper->sweep();
    $io->getErrorStyle()->success(sprintf('Deleted %d unused file entities and %d stray files.', $swept['files'], $swept['bytes']));
    return Command::SUCCESS;
  }

  /**
   * Deletes a storage and everything in it.
   */
  #[AsCommand(name: 'lws:storage:delete', description: 'Deletes a storage and everything in it.')]
  public function deleteStorage(
    SymfonyStyle $io,
    #[Argument('The slug of the storage to delete.')]
    string $slug,
    #[Option('Delete it without asking.', shortcut: 'y')]
    bool $yes = FALSE,
  ): int {
    $storages = $this->entityTypeManager->getStorage('lws_storage')->loadByProperties(['slug' => $slug]);
    $storage = reset($storages);
    if (!$storage instanceof LwsStorageInterface) {
      throw new \InvalidArgumentException(sprintf('There is no storage %s.', $slug));
    }
    if (!$yes && !$io->confirm(sprintf('Delete the storage %s and every resource in it?', $slug), FALSE)) {
      $io->getErrorStyle()->warning(sprintf('Kept storage %s.', $slug));
      return Command::FAILURE;
    }
    $storage->delete();
    $io->getErrorStyle()->success(sprintf('Deleted storage %s.', $slug));
    return Command::SUCCESS;
  }

}
