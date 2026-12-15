<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Linkset;

/**
 * The links of a resource that its clients manage (LWS Core §8.1).
 *
 * Server-managed relations (linkset, describedby, storage, up, the LWS
 * class) are never part of it: the server derives them. User-defined links
 * may be about the resource, or about another context, their anchor, as
 * links in its linkset (LWS Core §8.1.3).
 */
final class UserMetadata {

  /**
   * Constructs user metadata.
   *
   * @param list<string> $types
   *   The types declared with rel="type", other than LWS classes.
   * @param array<string, list<array<string, mixed>>> $links
   *   Other relations of the resource: targets by relation type, each an
   *   RFC 9264 target object with "href" and any target attributes.
   * @param array<string, array<string, list<array<string, mixed>>>> $anchored
   *   Links about other contexts: by anchor, an absolute URI, the targets of
   *   each relation type, as for $links.
   */
  public function __construct(
    public readonly array $types = [],
    public readonly array $links = [],
    public readonly array $anchored = [],
  ) {}

  /**
   * Whether there is no user metadata.
   */
  public function isEmpty(): bool {
    return $this->types === [] && $this->links === [] && $this->anchored === [];
  }

  /**
   * This metadata with another's types and targets added.
   *
   * Targets already present are not repeated.
   */
  public function with(UserMetadata $other): self {
    $types = array_values(array_unique([...$this->types, ...$other->types]));
    $anchored = $this->anchored;
    foreach ($other->anchored as $anchor => $links) {
      $anchored[$anchor] = self::merge($anchored[$anchor] ?? [], $links);
    }
    return new self($types, self::merge($this->links, $other->links), $anchored);
  }

  /**
   * Targets by relation type, with others' added once each.
   *
   * @param array<string, list<array<string, mixed>>> $links
   *   Targets by relation type.
   * @param array<string, list<array<string, mixed>>> $more
   *   Targets to add.
   *
   * @return array<string, list<array<string, mixed>>>
   *   Both.
   */
  private static function merge(array $links, array $more): array {
    foreach ($more as $rel => $targets) {
      foreach ($targets as $target) {
        if (!in_array($target, $links[$rel] ?? [], TRUE)) {
          $links[$rel][] = $target;
        }
      }
    }
    return $links;
  }

}
