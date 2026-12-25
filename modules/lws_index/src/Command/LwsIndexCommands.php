<?php

declare(strict_types=1);

namespace Drupal\lws_index\Command;

use Drupal\lws_index\Indexer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console commands for the type index.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsIndexCommands {

  public function __construct(
    private readonly Indexer $indexer,
  ) {}

  /**
   * Indexes every resource again.
   *
   * The index is kept as resources change; this rebuilds it should it ever
   * be in doubt, such as after resources were changed in the database
   * directly.
   */
  #[AsCommand(
    name: 'lws:index:rebuild',
    description: 'Indexes every resource again.',
    help: 'The index is kept as resources change; this rebuilds it should it ever be in doubt, such as after resources were changed in the database directly.',
  )]
  public function rebuild(SymfonyStyle $io): int {
    $errors = $io->getErrorStyle();
    $count = $this->indexer->rebuild(static function (int $done) use ($errors): void {
      if ($errors->isVerbose()) {
        $errors->writeln(sprintf('Indexed %d resources.', $done));
      }
    });
    $errors->success(sprintf('Indexed %d resources.', $count));
    return Command::SUCCESS;
  }

}
