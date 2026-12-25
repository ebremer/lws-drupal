<?php

declare(strict_types=1);

namespace Drupal\lws_agent_users\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lws\Agent\RequestingAgent;
use Drupal\lws_agent_users\AgentUsers;
use Drupal\lws_agent_users\Pruner;
use Drupal\user\UserInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console commands for the users agents act as.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsAgentUsersCommands {

  public function __construct(
    private readonly AgentUsers $agentUsers,
    private readonly Pruner $pruner,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Links an agent to a user, which it then acts as.
   */
  #[AsCommand(
    name: 'lws:agent-users:link',
    description: 'Links an agent to a user, which it then acts as.',
    usages: ['alice https://alice.example/profile#me'],
  )]
  public function link(
    SymfonyStyle $io,
    #[Argument('The user: a name, an ID or an e-mail address.')]
    string $user,
    #[Argument('The agent URI.')]
    string $agent,
  ): int {
    $account = $this->user($user);
    $account->set(AgentUsers::URI_FIELD, $agent);
    $violations = $account->get(AgentUsers::URI_FIELD)->validate();
    if ($violations->count() > 0) {
      throw new \InvalidArgumentException(strip_tags((string) $violations->get(0)->getMessage()));
    }
    $account->save();
    $io->getErrorStyle()->success(sprintf('%s acts as %s.', $agent, $account->getAccountName()));
    return Command::SUCCESS;
  }

  /**
   * Unlinks a user's agent.
   */
  #[AsCommand(name: 'lws:agent-users:unlink', description: "Unlinks a user's agent.")]
  public function unlink(
    SymfonyStyle $io,
    #[Argument('The user: a name, an ID or an e-mail address.')]
    string $user,
  ): int {
    $account = $this->user($user);
    $account->set(AgentUsers::URI_FIELD, NULL)->save();
    $io->getErrorStyle()->success(sprintf('No agent acts as %s.', $account->getAccountName()));
    return Command::SUCCESS;
  }

  /**
   * Shows which user an agent acts as.
   */
  #[AsCommand(name: 'lws:agent-users:find', description: 'Shows which user an agent acts as.')]
  public function find(
    SymfonyStyle $io,
    #[Argument('The agent URI.')]
    string $agent,
  ): int {
    $user = $this->agentUsers->find(new RequestingAgent($agent));
    $account = $user === NULL ? NULL : $this->entityTypeManager->getStorage('user')->load($user->uid);
    $io->writeln($account instanceof UserInterface ? sprintf(
      '%s acts as %s (%s)%s, in the groups %s.',
      $agent,
      $account->getAccountName(),
      $account->id(),
      $user->agent->blocked ? ', which is blocked' : '',
      implode(' ', $user->agent->groups),
    ) : sprintf('%s acts as no user.', $agent), OutputInterface::OUTPUT_RAW);
    return Command::SUCCESS;
  }

  /**
   * Deletes the accounts made for agents unseen for the configured time.
   */
  #[AsCommand(name: 'lws:agent-users:prune', description: 'Deletes the accounts made for agents unseen for the configured time.')]
  public function prune(SymfonyStyle $io): int {
    $total = 0;
    do {
      $deleted = $this->pruner->prune();
      $total += $deleted;
    } while ($deleted === Pruner::BATCH);
    $io->getErrorStyle()->success(sprintf('Deleted %d accounts.', $total));
    return Command::SUCCESS;
  }

  /**
   * A user by name, ID or e-mail address.
   *
   * @throws \InvalidArgumentException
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

}
