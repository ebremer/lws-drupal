<?php

declare(strict_types=1);

namespace Drupal\lws_projection\Command;

use Drupal\lws_projection\Projections;
use Drupal\lws_projection\Projector;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Console commands for projections.
 *
 * Each is tagged console.command, with its method, in the module's services.
 */
final class LwsProjectionCommands {

  public function __construct(
    private readonly Projector $projector,
    private readonly Projections $projections,
  ) {}

  /**
   * Syncs projections now, rather than on cron.
   */
  #[AsCommand(
    name: 'lws:projection:sync',
    description: 'Syncs projections now, rather than on cron.',
    help: 'Projects all the content of a projection, and takes out what no longer belongs.',
    usages: ['content'],
  )]
  public function sync(
    SymfonyStyle $io,
    #[Argument('The machine name of a projection; all of them if none is given.')]
    ?string $projection = NULL,
  ): int {
    $projections = $projection === NULL ? $this->projections->all() : array_filter([$this->projections->load($projection)]);
    if ($projections === []) {
      throw new \InvalidArgumentException($projection === NULL ? 'There are no projections.' : sprintf('There is no projection %s.', $projection));
    }
    foreach ($projections as $item) {
      $this->projector->sync($item);
      $io->getErrorStyle()->success(sprintf('Synced %s at /%s/.', $item->label(), $item->getSlug()));
    }
    return Command::SUCCESS;
  }

}
