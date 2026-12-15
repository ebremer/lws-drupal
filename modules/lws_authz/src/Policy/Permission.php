<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

use Ebremer\Lws\ResourceType;
use Ebremer\Lws\Vocabulary;

/**
 * A permission of the ODRL access profile (lws10-odrl-profile §4.4).
 *
 * The policy model of the decision point (DESIGN.md D5): stored policies,
 * and the permissions of the Agreements an access grant carries, are these.
 * A permission lets its assignee perform its actions on its targets while
 * its constraints hold.
 */
final class Permission {

  /**
   * The assignee for everyone, the public (FOAF).
   *
   * The ODRL PartyCollection of all agents, authenticated or not (§6).
   */
  public const PUBLIC = 'http://xmlns.com/foaf/0.1/Agent';

  /**
   * The assignee for every authenticated agent: an extension (DESIGN.md §12).
   */
  public const AUTHENTICATED = 'http://www.w3.org/ns/auth/acl#AuthenticatedAgent';

  /**
   * The actions of the profile (§5).
   */
  public const ACTIONS = ['read', 'modify', 'create', 'delete'];

  /**
   * The kinds of resource an administrator may limit a permission to.
   *
   * Those of the target types of the drafts before 15 December 2026, which
   * a type refinement now expresses.
   */
  public const KINDS = [ResourceType::STORAGE_RESOURCE, ResourceType::CONTAINER, ResourceType::DATA_RESOURCE];

  /**
   * Constructs a permission.
   *
   * @param list<string> $actions
   *   The actions it permits, among ACTIONS.
   * @param string $assignee
   *   The agent it is for, or PUBLIC or AUTHENTICATED.
   * @param list<\Drupal\lws_authz\Policy\Target> $targets
   *   What it applies to: single resources and asset collections.
   * @param list<\Drupal\lws_authz\Policy\Constraint> $constraints
   *   Conditions that must all hold.
   * @param string|null $assigner
   *   The party that grants it, if it says.
   */
  public function __construct(
    public readonly array $actions,
    public readonly string $assignee,
    public readonly array $targets,
    public readonly array $constraints = [],
    public readonly ?string $assigner = NULL,
  ) {}

  /**
   * The JSON of a permission, from what an administrator chooses.
   *
   * A URI that ends in a slash, a container's or the storage's, becomes the
   * asset collection of the container, which covers everything in it; any
   * other names a single data resource. A kind other than StorageResource
   * becomes a type refinement of the collections, as the target types of the
   * drafts before 15 December 2026 did.
   *
   * @param string $assignee
   *   The agent, or PUBLIC or AUTHENTICATED.
   * @param list<string> $actions
   *   The actions.
   * @param string $kind
   *   The kind of resource, among KINDS, as a term or URI.
   * @param list<string> $targets
   *   The target URIs.
   * @param string|null $until
   *   An xsd:dateTime after which it permits nothing, if any.
   * @param string|null $client
   *   The only client it permits, if any.
   *
   * @return array<string, mixed>
   *   The permission object, for PolicyParser::parse().
   */
  public static function document(string $assignee, array $actions, string $kind, array $targets, ?string $until = NULL, ?string $client = NULL): array {
    $kind = str_contains($kind, ':') ? $kind : Vocabulary::LWS_NS . $kind;
    $refinements = $kind === ResourceType::STORAGE_RESOURCE ? [] : [(new Constraint('type', 'eq', $kind))->toJson()];
    $json = [];
    foreach ($targets as $uri) {
      $collection = str_ends_with($uri, '/') || $kind === ResourceType::CONTAINER;
      $json[] = $collection ? Target::collection($uri)->toJson() + ($refinements === [] ? [] : ['refinement' => $refinements]) : $uri;
    }
    $constraints = [];
    if ($until !== NULL) {
      $constraints[] = (new Constraint('dateTime', 'lteq', $until))->toJson();
    }
    if ($client !== NULL) {
      $constraints[] = (new Constraint('client', 'eq', $client))->toJson();
    }
    return [
      'action' => $actions,
      'assignee' => $assignee,
      'target' => $json,
      'constraint' => $constraints,
    ];
  }

  /**
   * The permission as JSON, as an ODRL policy carries it.
   *
   * @return array<string, mixed>
   *   The permission object.
   */
  public function toJson(): array {
    $json = ['action' => $this->actions];
    if ($this->assigner !== NULL) {
      $json['assigner'] = $this->assigner;
    }
    $json['assignee'] = $this->assignee;
    $targets = array_map(static fn (Target $target): string|array => $target->toJson(), $this->targets);
    $json['target'] = count($targets) === 1 ? $targets[0] : $targets;
    if ($this->constraints !== []) {
      $json['constraint'] = array_map(static fn (Constraint $constraint): array => $constraint->toJson(), $this->constraints);
    }
    return $json;
  }

  /**
   * The latest time it can permit anything, from its dateTime constraints.
   *
   * @return int|null
   *   A Unix time; NULL if no constraint ends it.
   */
  public function notAfter(): ?int {
    $end = NULL;
    foreach ($this->constraints as $constraint) {
      if ($constraint->leftOperand === 'dateTime' && in_array($constraint->operator, ['lt', 'lteq', 'eq'], TRUE) && is_string($constraint->rightOperand)) {
        $time = PolicyEvaluator::dateTime($constraint->rightOperand);
        if ($time !== NULL && ($end === NULL || $time < $end)) {
          $end = $time;
        }
      }
    }
    return $end;
  }

}
