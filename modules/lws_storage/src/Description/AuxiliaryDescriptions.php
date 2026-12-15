<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Description;

use Drupal\Core\Database\Connection;
use Drupal\lws\Http\LwsHttpException;
use Drupal\lws\Routing\LwsUrlGenerator;
use Ebremer\Lws\Http\LinkHeader;
use pietercolpaert\hardf\TriGParser;

/**
 * The auxiliary description resources of resources (LWS Core §8.2).
 *
 * Every container and data resource has one, from its creation to its
 * deletion: RDF that clients write about the resource, served as Turtle. A
 * resource whose description was never written, or was written empty, has
 * no row here, and its description is the empty graph; a row holds what a
 * client last wrote, as it wrote it. Rows go with their resource
 * (LwsStorageHooks) and, as content does, count towards their storage's
 * quota (StorageManager::replaceDescription()).
 */
final class AuxiliaryDescriptions {

  /**
   * The table of descriptions.
   */
  public const TABLE = 'lws_auxiliary_description';

  /**
   * The only media type of a description: RDF 1.2 Turtle.
   */
  public const MEDIA_TYPE = 'text/turtle';

  /**
   * The largest description, in bytes.
   */
  public const MAX_BYTES = 1048576;

  /**
   * The RDF property of the "describedby" relation (POWDER, as registered).
   */
  public const WDRS_DESCRIBEDBY = 'http://www.w3.org/2007/05/powder-s#describedby';

  public function __construct(
    private readonly Connection $database,
  ) {}

  /**
   * The description of a resource; the empty graph if none was written.
   */
  public function find(int $resourceId): AuxiliaryDescription {
    $row = $this->database->select(self::TABLE, 'd')
      ->fields('d', ['turtle', 'changed'])
      ->condition('resource_id', $resourceId)
      ->execute()
      ?->fetchAssoc();
    if (!is_array($row)) {
      return new AuxiliaryDescription();
    }
    // PostgreSQL hands back a bytea column as a stream.
    $turtle = is_resource($row['turtle']) ? (string) stream_get_contents($row['turtle']) : (string) $row['turtle'];
    return new AuxiliaryDescription($turtle, (int) $row['changed']);
  }

  /**
   * Writes the description of a resource, in the caller's transaction.
   *
   * @param int $resourceId
   *   The resource.
   * @param int $storageId
   *   Its storage.
   * @param \Drupal\lws_storage\Description\AuxiliaryDescription $description
   *   The description; an empty one removes the row.
   */
  public function save(int $resourceId, int $storageId, AuxiliaryDescription $description): void {
    if ($description->turtle === '') {
      $this->forget($resourceId);
      return;
    }
    $this->database->merge(self::TABLE)
      ->key('resource_id', $resourceId)
      ->fields([
        'storage_id' => $storageId,
        'turtle' => $description->turtle,
        'bytes' => $description->bytes(),
        'changed' => $description->changed,
      ])
      ->execute();
  }

  /**
   * The bytes the descriptions of some resources take.
   *
   * @param list<int> $resourceIds
   *   The resources.
   */
  public function bytes(array $resourceIds): int {
    $bytes = 0;
    foreach (array_chunk($resourceIds, 500) as $chunk) {
      $query = $this->database->select(self::TABLE, 'd')->condition('resource_id', $chunk, 'IN');
      $query->addExpression('SUM([bytes])', 'bytes');
      $bytes += (int) $query->execute()?->fetchField();
    }
    return $bytes;
  }

  /**
   * Removes the description of a deleted resource.
   */
  public function forget(int $resourceId): void {
    $this->database->delete(self::TABLE)->condition('resource_id', $resourceId)->execute();
  }

  /**
   * Removes the descriptions of the resources of a deleted storage.
   */
  public function forgetStorage(int $storageId): void {
    $this->database->delete(self::TABLE)->condition('storage_id', $storageId)->execute();
  }

  /**
   * Moves the "describedby" links clients set into descriptions.
   *
   * Until LWS Core of 14 December 2026 "describedby" was a relation like any
   * other, which clients could set in a linkset. Now the server manages it:
   * it links a resource to its auxiliary description (§8.1.1). The targets
   * clients set are kept there, as RDF: for each, a triple of the resource,
   * wdrs:describedby and the target, which is what the relation means
   * (POWDER). The resource is named relative to the description, so that it
   * does not depend on the host the site is reached at. For lws_storage's
   * update 11003; it can run again, as it finds nothing left to move.
   *
   * @return int
   *   The resources whose links it moved.
   */
  public function adoptDescribedbyLinks(int $time): int {
    $query = $this->database->select('lws_resource', 'r')
      ->fields('r', ['id', 'storage', 'path', 'links'])
      ->condition('links', '%' . $this->database->escapeLike('escribed') . '%', 'LIKE');
    $rows = $query->execute()?->fetchAll() ?? [];
    $moved = 0;
    foreach ($rows as $row) {
      $links = json_decode((string) $row->links, TRUE);
      if (!is_array($links)) {
        continue;
      }
      $targets = NULL;
      foreach ($links as $rel => $values) {
        if (LinkHeader::normalizeRel((string) $rel) === 'describedby') {
          $targets ??= [];
          foreach (is_array($values) ? $values : [] as $target) {
            if (is_string($target['href'] ?? NULL)) {
              $targets[] = $target['href'];
            }
          }
          unset($links[$rel]);
        }
      }
      if ($targets === NULL) {
        continue;
      }
      $id = (int) $row->id;
      $storageId = (int) $row->storage;
      $path = (string) $row->path;
      $container = str_ends_with($path, '/');
      $resource = '../' . implode('/', array_map(LwsUrlGenerator::encodeSegment(...), explode('/', rtrim($path, '/')))) . ($container ? '/' : '');
      $turtle = "# The \"describedby\" links clients set in this resource's linkset, kept when\n"
        . "# the server began to manage that relation (LWS Core of 14 December 2026).\n";
      foreach (array_values(array_unique($targets)) as $target) {
        // Targets were checked to be absolute URIs with nothing an IRIREF
        // must escape.
        $turtle .= '<' . $resource . '> <' . self::WDRS_DESCRIBEDBY . '> <' . $target . "> .\n";
      }
      $current = $this->find($id);
      $description = new AuxiliaryDescription($current->turtle === '' ? $turtle : $current->turtle . "\n" . $turtle, $time);
      $this->save($id, $storageId, $description);
      $this->database->update('lws_resource')
        ->fields([
          'links' => $links === [] ? NULL : json_encode($links, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
          'meta_changed' => $time,
        ])
        ->condition('id', $id)
        ->execute();
      $this->database->update('lws_storage')
        ->expression('used_bytes', '[used_bytes] + :bytes', [':bytes' => $description->bytes() - $current->bytes()])
        ->condition('id', $storageId)
        ->execute();
      // lws_index held the links as searchable relations.
      if ($this->database->schema()->tableExists('lws_index_link')) {
        $this->database->delete('lws_index_link')
          ->condition('resource_id', $id)
          ->condition('rel', 'describedby')
          ->execute();
      }
      $moved++;
    }
    return $moved;
  }

  /**
   * Checks that a body is a Turtle document a description can hold.
   *
   * @param string $turtle
   *   The body.
   * @param string $base
   *   The URL of the description, which relative IRIs are resolved against.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   413 when it is too large; 400 when it is not UTF-8 or not Turtle.
   */
  public static function validate(string $turtle, string $base): void {
    if (strlen($turtle) > self::MAX_BYTES) {
      throw LwsHttpException::contentTooLarge(self::MAX_BYTES);
    }
    if (preg_match('//u', $turtle) !== 1) {
      throw LwsHttpException::badRequest('A description is Turtle, which is UTF-8.');
    }
    try {
      (new TriGParser(['format' => 'turtle', 'documentIRI' => $base]))->parse($turtle);
    }
    catch (\Throwable $e) {
      throw LwsHttpException::badRequest('The description is not Turtle: ' . $e->getMessage());
    }
  }

  /**
   * The table's schema, for hook_schema() and the update that adds it.
   *
   * @return array<string, mixed>
   *   The schema.
   */
  public static function schema(): array {
    return [
      'description' => 'The auxiliary description resources of LWS resources: Turtle as clients wrote it.',
      'fields' => [
        'resource_id' => [
          'description' => 'The ID of the lws_resource described.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'storage_id' => [
          'description' => 'The ID of its lws_storage.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
        ],
        'turtle' => [
          'description' => 'The Turtle document, UTF-8, as the client wrote it.',
          'type' => 'blob',
          'size' => 'big',
          'not null' => TRUE,
        ],
        'bytes' => [
          'description' => 'Its size in bytes, which counts towards the quota.',
          'type' => 'int',
          'unsigned' => TRUE,
          'not null' => TRUE,
          'default' => 0,
        ],
        'changed' => [
          'description' => 'When it was last written, as a Unix time.',
          'type' => 'int',
          'not null' => TRUE,
          'default' => 0,
        ],
      ],
      'primary key' => ['resource_id'],
      'indexes' => [
        'storage' => ['storage_id'],
      ],
    ];
  }

}
