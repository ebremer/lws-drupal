<?php

declare(strict_types=1);

namespace Drupal\lws_notify\Command;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\lws\Command\ListFormat;
use Drupal\lws\Storage\StorageRegistryInterface;
use Drupal\lws_authz\Server\SigningKeys;
use Drupal\lws_notify\Subscriptions;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Console commands for subscriptions and this site's webhook signing keys.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsNotifyCommands {

  public function __construct(
    private readonly Subscriptions $subscriptions,
    #[Autowire(service: 'lws_notify.signing_keys')]
    private readonly SigningKeys $keys,
    private readonly StorageRegistryInterface $storages,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Lists the subscriptions to a storage, live or ended.
   */
  #[AsCommand(name: 'lws:notify:list', description: 'Lists the subscriptions to a storage, live or ended.')]
  public function listSubscriptions(
    SymfonyStyle $io,
    #[Argument('The storage slug.')]
    string $storage,
    #[Option('The format of the list; csv and json have every field.')]
    ListFormat $format = ListFormat::Table,
  ): int {
    $ref = $this->storages->get($storage) ?? throw new \InvalidArgumentException(sprintf('There is no storage %s.', $storage));
    $now = $this->time->getCurrentTime();
    $rows = [];
    foreach ($this->subscriptions->forStorage($ref->id) as $subscription) {
      $expires = $subscription->getExpires();
      $rows[(string) $subscription->uuid()] = [
        'uuid' => $subscription->uuid(),
        'agent' => $subscription->getAgent(),
        'client' => $subscription->getClient() ?? '',
        'topics' => implode(', ', $subscription->getTopics()),
        'inbox' => $subscription->getInbox(),
        'expires' => $expires === NULL ? '' : gmdate('Y-m-d H:i:s', $expires) . 'Z',
        'status' => $subscription->isLive($now) ? 'active' : ($subscription->isActive() ? 'expired' : 'deactivated'),
        'failures' => $subscription->getFailures(),
      ];
    }
    $format->print($io, [
      'uuid' => 'UUID',
      'agent' => 'Agent',
      'client' => 'Client',
      'topics' => 'Topics',
      'inbox' => 'Inbox',
      'expires' => 'Expires',
      'status' => 'Status',
      'failures' => 'Failures',
    ], $rows, ['uuid', 'agent', 'topics', 'inbox', 'status']);
    return Command::SUCCESS;
  }

  /**
   * Cancels a subscription.
   */
  #[AsCommand(name: 'lws:notify:cancel', description: 'Cancels a subscription.')]
  public function cancel(
    SymfonyStyle $io,
    #[Argument('The storage slug.')]
    string $storage,
    #[Argument('The UUID of the subscription: the last segment of its URL.')]
    string $uuid,
  ): int {
    $ref = $this->storages->get($storage) ?? throw new \InvalidArgumentException(sprintf('There is no storage %s.', $storage));
    $subscription = $this->subscriptions->load($ref, $uuid) ?? throw new \InvalidArgumentException(sprintf('The storage %s has no subscription %s.', $storage, $uuid));
    $this->subscriptions->delete($subscription);
    $io->getErrorStyle()->success(sprintf('Cancelled the subscription %s.', $uuid));
    return Command::SUCCESS;
  }

  /**
   * Makes a new webhook signing key for this site.
   *
   * The new key signs from now on, and every storage description publishes
   * it. The previous one stays published for an hour. Run it as the web
   * server's user: a key file is readable by its owner only.
   */
  #[AsCommand(
    name: 'lws:notify:key:rotate',
    description: 'Makes a new webhook signing key for this site.',
    help: "The new key signs from now on, and every storage description publishes it. The previous one stays published for an hour. Run it as the web server's user: a key file is readable by its owner only.",
  )]
  public function rotateKey(SymfonyStyle $io): int {
    $directory = $this->keys->directory()
      ?? throw new \InvalidArgumentException(sprintf("No signing key directory is configured: set \$settings['%s'] or the private file path.", $this->keys->directorySetting()));
    $kid = $this->keys->rotate();
    $io->getErrorStyle()->success(sprintf('Made the webhook signing key %s in %s; it signs from now on.', $kid, $directory));
    return Command::SUCCESS;
  }

  /**
   * Lists this site's webhook signing keys.
   */
  #[AsCommand(name: 'lws:notify:key:list', description: "Lists this site's webhook signing keys.")]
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

}
