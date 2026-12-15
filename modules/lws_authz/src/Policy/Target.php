<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

/**
 * A target of a permission (lws10-odrl-profile §8).
 *
 * Either a single Storage Resource, an ODRL Asset, which the permission
 * applies to alone, a container without what it contains (§8.1); or the
 * ODRL AssetCollection of a container: the container and every resource
 * in it at any depth, those that satisfy all its refinements (§8.2, §10).
 */
final class Target {

  /**
   * Constructs a target; use the named constructors.
   *
   * @param string $uri
   *   The resource; for a collection, its source container.
   * @param bool $collection
   *   Whether it is the asset collection of the container.
   * @param list<\Drupal\lws_authz\Policy\Constraint> $refinements
   *   For a collection, the refinements its members must satisfy.
   */
  private function __construct(
    public readonly string $uri,
    public readonly bool $collection,
    public readonly array $refinements = [],
  ) {}

  /**
   * A single resource.
   */
  public static function asset(string $uri): self {
    return new self($uri, FALSE);
  }

  /**
   * The asset collection of a container.
   *
   * @param string $source
   *   The container URI.
   * @param list<\Drupal\lws_authz\Policy\Constraint> $refinements
   *   The refinements its members must satisfy.
   */
  public static function collection(string $source, array $refinements = []): self {
    return new self($source, TRUE, $refinements);
  }

  /**
   * The target as JSON, as a permission carries it.
   *
   * @return string|array<string, mixed>
   *   The URI of a single resource, or an AssetCollection object.
   */
  public function toJson(): string|array {
    if (!$this->collection) {
      return $this->uri;
    }
    $json = ['type' => OdrlProfile::ASSET_COLLECTION, 'source' => $this->uri];
    if ($this->refinements !== []) {
      $json['refinement'] = array_map(static fn (Constraint $refinement): array => $refinement->toJson(), $this->refinements);
    }
    return $json;
  }

  /**
   * A target as it was stored, from toJson().
   *
   * Stored targets were validated, but evaluation trusts nothing: one that
   * cannot be read matches no resource.
   */
  public static function fromJson(mixed $json): self {
    if (is_string($json)) {
      return self::asset($json);
    }
    if (!is_array($json) || !is_string($json['source'] ?? NULL) || !OdrlProfile::hasType($json['type'] ?? NULL, OdrlProfile::ASSET_COLLECTION)) {
      return self::asset('');
    }
    $refinements = $json['refinement'] ?? [];
    return self::collection($json['source'], array_map(Constraint::fromJson(...), is_array($refinements) ? array_values($refinements) : [NULL]));
  }

}
