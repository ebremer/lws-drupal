<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Description;

use Drupal\lws\Http\LwsResponse;

/**
 * What the auxiliary description resource of a resource holds (LWS Core §8.2).
 *
 * Turtle, exactly as a client last wrote it; an empty graph, written as
 * nothing at all, until one does.
 */
final class AuxiliaryDescription {

  /**
   * Constructs a description.
   *
   * @param string $turtle
   *   The Turtle document, UTF-8.
   * @param int $changed
   *   When it was last written, as a Unix time; 0 for one never written.
   */
  public function __construct(
    public readonly string $turtle = '',
    public readonly int $changed = 0,
  ) {}

  /**
   * Its size in bytes, which counts towards the storage's quota.
   */
  public function bytes(): int {
    return strlen($this->turtle);
  }

  /**
   * Its strong entity tag.
   *
   * It depends on the document only, so that writing the same Turtle again
   * keeps the tag.
   */
  public function etag(): string {
    return LwsResponse::etag('auxiliary-description', $this->turtle);
  }

}
