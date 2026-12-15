<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

use Drupal\lws\Access\Action;
use Drupal\lws\Access\ResourceContext;
use Drupal\lws\Agent\RequestingAgent;
use Ebremer\Lws\ResourceType;

/**
 * Whether a permission permits an action (DESIGN.md §6.5).
 *
 * A permission (lws10-odrl-profile §4.4) permits an action on a resource
 * when:
 *
 * - the action is one of its actions;
 * - its assignee is the agent, the public, or, for an authenticated agent,
 *   every authenticated agent or a group the agent is in;
 * - one of its targets covers the resource (§8): a single resource that is
 *   it, or the asset collection of a container that is it or above it, of
 *   whose refinements the resource satisfies all (§10). Create is judged on
 *   the container the resource is created in, and the refinements on the
 *   resource it creates;
 * - all its constraints hold (§9).
 *
 * Constraints and refinements fail closed: what cannot be evaluated does not
 * hold. So a format refinement never holds for a container, which has no
 * format, nor a format or type refinement for a resource that does not
 * exist, whose format and types are unknown. A purpose constraint never
 * holds, as no request states a purpose (D7). For Create, format and type
 * are those of the new resource; a modification must satisfy them both
 * before and after, and when its outcome is unknown, satisfies a type
 * refinement only by the LWS class it keeps. Permissions stored before 15
 * December 2026 may still have format and type constraints, which hold as
 * refinements of every target would.
 */
final class PolicyEvaluator {

  /**
   * The operators of a type test that hold for more types if for some.
   */
  private const INCLUDES = ['eq', 'isAnyOf', 'isAllOf'];

  /**
   * An XML Schema dateTime with a time zone.
   */
  private const DATE_TIME = '/^-?\d{4,}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/';

  /**
   * Whether a permission permits an action.
   */
  public static function permits(Permission $permission, Action $action, RequestingAgent $agent, ResourceContext $resource, int $now): bool {
    return in_array($action->value, $permission->actions, TRUE)
      && self::assigned($permission, $agent)
      && self::targets($permission, $action, $agent, $resource, $now)
      && self::holds($permission->constraints, $action, $agent, $resource, $now);
  }

  /**
   * Whether a permission is for an agent.
   */
  public static function assigned(Permission $permission, RequestingAgent $agent): bool {
    if ($permission->assignee === Permission::PUBLIC) {
      return TRUE;
    }
    $assignees = [Permission::AUTHENTICATED, $agent->subject, ...$agent->groups];
    return $agent->isAuthenticated() && in_array($permission->assignee, $assignees, TRUE);
  }

  /**
   * Whether a permission's targets cover a resource, refinements and all.
   */
  public static function targets(Permission $permission, Action $action, RequestingAgent $agent, ResourceContext $resource, int $now): bool {
    foreach ($permission->targets as $target) {
      if (self::covers($target, $resource) && self::holds($target->refinements, $action, $agent, $resource, $now)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether a target names a resource, or for a collection, a container above.
   *
   * URIs are compared exactly: "notes" and "notes/" are two resources, which
   * may both exist, so a target on the one never covers the other, nor what
   * is in it. A single resource covers neither what a container contains
   * (§8.1), nor what is created in a data resource, which nothing is.
   */
  public static function covers(Target $target, ResourceContext $resource): bool {
    return $target->uri === $resource->uri || ($target->collection && in_array($target->uri, $resource->ancestors, TRUE));
  }

  /**
   * Whether all constraints hold.
   *
   * @param list<\Drupal\lws_authz\Policy\Constraint> $constraints
   *   The constraints, or the refinements of a target.
   * @param \Drupal\lws\Access\Action $action
   *   The action.
   * @param \Drupal\lws\Agent\RequestingAgent $agent
   *   The agent.
   * @param \Drupal\lws\Access\ResourceContext $resource
   *   The resource.
   * @param int $now
   *   The time of the request, as a Unix time.
   */
  public static function holds(array $constraints, Action $action, RequestingAgent $agent, ResourceContext $resource, int $now): bool {
    foreach ($constraints as $constraint) {
      // Stored policies were validated, but evaluation trusts nothing.
      if (!in_array($constraint->operator, Constraint::OPERATORS[$constraint->leftOperand] ?? [], TRUE)) {
        return FALSE;
      }
      $holds = match ($constraint->leftOperand) {
        'client' => $agent->client !== NULL && self::compare([$agent->client], $constraint),
        'format' => self::all(self::formats($action, $resource), static fn (string $format): bool => self::compare([$format], $constraint)),
        'type' => self::all(self::typeSets($action, $resource), static fn (array $set): bool => ($set['complete'] || in_array($constraint->operator, self::INCLUDES, TRUE)) && self::compare($set['types'], $constraint)),
        'dateTime' => self::compareTime($now, $constraint),
        default => FALSE,
      };
      if (!$holds) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Whether a constraint depends on the resource rather than the request.
   *
   * Refinements do (format and type); constraints hold for every resource
   * alike, but for those stored before 15 December 2026.
   */
  public static function dependsOnResource(Constraint $constraint): bool {
    return in_array($constraint->leftOperand, ['format', 'type'], TRUE);
  }

  /**
   * An xsd:dateTime with a time zone as a Unix time; NULL if it is not one.
   */
  public static function dateTime(string $value): ?int {
    if (preg_match(self::DATE_TIME, $value) !== 1) {
      return NULL;
    }
    try {
      return (new \DateTimeImmutable($value))->getTimestamp();
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * The media types a format constraint must hold for; NULL for one unknown.
   *
   * @return list<string|null>
   *   The media types, without parameters.
   */
  private static function formats(Action $action, ResourceContext $resource): array {
    $formats = $action === Action::Create ? [$resource->change?->mediaType] : [$resource->mediaType];
    if ($action !== Action::Create && $resource->change?->mediaType !== NULL) {
      $formats[] = $resource->change->mediaType;
    }
    return array_map(static fn (?string $format): ?string => $format === NULL ? NULL : strtolower(trim(explode(';', $format)[0])), $formats);
  }

  /**
   * The sets of types a type constraint must hold for; NULL for one unknown.
   *
   * A set is complete, or is known to include its types, and perhaps others:
   * after a linkset write, whose outcome is not known before it is made, a
   * resource still has its LWS class, which no write changes. A test that
   * holds for some types holds for more only if it asks that they be
   * included (INCLUDES).
   *
   * @return list<array{types: list<string>, complete: bool}|null>
   *   The sets.
   */
  private static function typeSets(Action $action, ResourceContext $resource): array {
    $change = $resource->change;
    if ($action === Action::Create) {
      return [$change?->types === NULL ? NULL : ['types' => $change->types, 'complete' => TRUE]];
    }
    // A resource always has its LWS class, so it has no types only if it
    // does not exist.
    $sets = [$resource->types === [] ? NULL : ['types' => $resource->types, 'complete' => TRUE]];
    if ($change !== NULL && $change->typesUnknown) {
      $class = $resource->container ? ResourceType::CONTAINER : ResourceType::DATA_RESOURCE;
      $sets[] = $resource->types === [] ? NULL : ['types' => [$class], 'complete' => FALSE];
    }
    elseif ($change?->types !== NULL) {
      $sets[] = ['types' => $change->types, 'complete' => TRUE];
    }
    return $sets;
  }

  /**
   * Whether a test holds for every value, all of which must be known.
   *
   * @param list<mixed> $values
   *   The values; NULL is unknown.
   * @param callable(mixed): bool $test
   *   The test.
   */
  private static function all(array $values, callable $test): bool {
    foreach ($values as $value) {
      if ($value === NULL || !$test($value)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Compares a set of values, often of one, with a constraint's operand.
   *
   * @param list<string> $values
   *   The values of the request or resource.
   * @param \Drupal\lws_authz\Policy\Constraint $constraint
   *   The constraint.
   */
  private static function compare(array $values, Constraint $constraint): bool {
    $right = (array) $constraint->rightOperand;
    if ($constraint->leftOperand === 'format') {
      $right = array_map('strtolower', $right);
    }
    $common = array_intersect($values, $right);
    return match ($constraint->operator) {
      'eq', 'isAnyOf' => $common !== [],
      'neq', 'isNoneOf' => $common === [],
      'isAllOf' => array_diff($right, $values) === [],
      default => FALSE,
    };
  }

  /**
   * Compares the request time with a dateTime constraint.
   */
  private static function compareTime(int $now, Constraint $constraint): bool {
    $bound = is_string($constraint->rightOperand) ? self::dateTime($constraint->rightOperand) : NULL;
    return $bound !== NULL && match ($constraint->operator) {
      'eq' => $now === $bound,
      'lt' => $now < $bound,
      'lteq' => $now <= $bound,
      'gt' => $now > $bound,
      'gteq' => $now >= $bound,
      default => FALSE,
    };
  }

}
