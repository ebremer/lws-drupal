<?php

declare(strict_types=1);

namespace Drupal\lws\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The formats in which the modules' commands print a list: --format.
 */
enum ListFormat: string {

  case Table = 'table';
  case Csv = 'csv';
  case Json = 'json';

  /**
   * Prints a list to standard output.
   *
   * @param \Symfony\Component\Console\Style\SymfonyStyle $io
   *   The command's input and output.
   * @param array<string, string> $labels
   *   The label of each field.
   * @param array<int|string, array<string, mixed>> $rows
   *   The rows, each with every field.
   * @param list<string> $columns
   *   The fields a table shows; all of them if none are named. CSV and JSON
   *   have every field.
   */
  public function print(SymfonyStyle $io, array $labels, array $rows, array $columns = []): void {
    if ($this === self::Table) {
      $columns = $columns ?: array_keys($labels);
      $io->table(
        array_map(static fn (string $field): string => $labels[$field], $columns),
        array_map(static fn (array $row): array => array_map(
          static fn (string $field): string => OutputFormatter::escape((string) $row[$field]),
          $columns,
        ), array_values($rows)),
      );
      return;
    }
    $io->write($this === self::Csv ? self::csv($labels, $rows) : self::json($rows), FALSE, OutputInterface::OUTPUT_RAW);
  }

  /**
   * The rows as CSV, under a line with the labels.
   *
   * @param array<string, string> $labels
   *   The label of each field.
   * @param array<int|string, array<string, mixed>> $rows
   *   The rows.
   */
  private static function csv(array $labels, array $rows): string {
    $stream = fopen('php://memory', 'w+') ?: throw new \RuntimeException('Cannot open a stream in memory.');
    fputcsv($stream, array_values($labels), escape: '');
    foreach ($rows as $row) {
      fputcsv($stream, array_map(static fn (string $field): string => (string) $row[$field], array_keys($labels)), escape: '');
    }
    rewind($stream);
    return (string) stream_get_contents($stream);
  }

  /**
   * The rows as a JSON object, by their keys.
   *
   * @param array<int|string, array<string, mixed>> $rows
   *   The rows.
   */
  private static function json(array $rows): string {
    return json_encode((object) $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
  }

}
