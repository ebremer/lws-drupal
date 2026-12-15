<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

use Drupal\lws_authz\AccessService\AccessDocument;
use Ebremer\Lws\ResourceType;
use Ebremer\Lws\Vocabulary;

/**
 * What the access profile of the drafts before 15 December 2026 becomes.
 *
 * Its items were AccessPolicy objects: actions, an assignee, a target of a
 * type (StorageResource, Container or DataResource) with values, each of
 * which covered the resource it named and everything below it, and
 * constraints whose right operands were plain strings. Since then each item
 * is an ODRL policy whose permissions have single resources and asset
 * collections as targets (lws10-odrl-profile §4, §8). Update 11006 rewrites
 * stored policies and documents with these functions:
 *
 * - a container (a URI with its slash), and the storage URI, which stood for
 *   all of it, become the asset collection of the container, the root
 *   container for the storage; a data resource stays itself;
 * - a target type other than StorageResource becomes a type refinement of
 *   the collections. Containers alone were all there could be below a
 *   Container target, so the policy covers what it did; for create, the
 *   type is now that of the resource created, no longer of the container it
 *   is created in;
 * - the format and type constraints of stored policies stay constraints, so
 *   that they permit what they did; those of documents become refinements of
 *   their collections, as the profile has them (§10);
 * - right operands take their JSON-LD form (§9).
 */
final class EarlierProfile {

  /**
   * Whether an item of an "access" is an AccessPolicy of the earlier profile.
   */
  public static function isAccessPolicy(mixed $item): bool {
    if (!is_array($item)) {
      return FALSE;
    }
    $types = is_array($item['type'] ?? NULL) ? $item['type'] : [$item['type'] ?? NULL];
    return array_intersect(['AccessPolicy', Vocabulary::LWS_NS . 'AccessPolicy'], $types) !== [];
  }

  /**
   * The targets of a stored policy of the earlier profile.
   *
   * @param string $targetType
   *   Its target type, as a URI or term.
   * @param list<string> $values
   *   Its target values.
   * @param string $storageUri
   *   The URI of its storage.
   *
   * @return list<\Drupal\lws_authz\Policy\Target>
   *   The targets.
   */
  public static function targets(string $targetType, array $values, string $storageUri): array {
    $kind = str_contains($targetType, ':') ? $targetType : Vocabulary::LWS_NS . $targetType;
    $refinements = in_array($kind, [ResourceType::CONTAINER, ResourceType::DATA_RESOURCE], TRUE) ? [new Constraint('type', 'eq', $kind)] : [];
    $targets = [];
    foreach ($values as $value) {
      if ($storageUri !== '' && in_array($value, [$storageUri, rtrim($storageUri, '/')], TRUE)) {
        $targets[] = Target::collection($storageUri . 'root/', $refinements);
      }
      elseif (str_ends_with($value, '/') || $kind === ResourceType::CONTAINER) {
        $targets[] = Target::collection($value, $refinements);
      }
      else {
        $targets[] = Target::asset($value);
      }
    }
    return $targets;
  }

  /**
   * The ODRL policy an AccessPolicy of a document becomes, without its "uid".
   *
   * @param array<string, mixed> $item
   *   The AccessPolicy object.
   * @param string $policyType
   *   OdrlProfile::REQUEST or AGREEMENT.
   * @param string $storageUri
   *   The URI of the storage of the document.
   * @param string|null $assigner
   *   For an Agreement, the party that granted it.
   *
   * @return array<string, mixed>
   *   The policy.
   */
  public static function policy(array $item, string $policyType, string $storageUri, ?string $assigner): array {
    $types = is_array($item['type'] ?? NULL) ? $item['type'] : [$item['type'] ?? NULL];
    $others = array_values(array_filter($types, static fn (mixed $type): bool => is_string($type) && !self::isAccessPolicy(['type' => $type])));

    $constraints = [];
    $refinements = [];
    foreach (is_array($item['constraint'] ?? NULL) ? $item['constraint'] : [] as $json) {
      $constraint = Constraint::fromJson($json);
      if (in_array($constraint->leftOperand, Constraint::REFINEMENTS, TRUE)) {
        $refinements[] = $constraint;
      }
      else {
        $constraints[] = $constraint->toJson();
      }
    }
    $target = is_array($item['target'] ?? NULL) ? $item['target'] : [];
    $values = is_array($target['value'] ?? NULL) ? $target['value'] : [$target['value'] ?? NULL];
    $targets = [];
    $type = is_string($target['type'] ?? NULL) ? $target['type'] : ResourceType::STORAGE_RESOURCE;
    foreach (self::targets($type, array_values(array_filter($values, 'is_string')), $storageUri) as $converted) {
      if ($converted->collection) {
        $converted = Target::collection($converted->uri, [...$converted->refinements, ...$refinements]);
      }
      $targets[] = $converted->toJson();
    }

    $permission = ['action' => $item['action'] ?? []];
    if ($assigner !== NULL) {
      $permission['assigner'] = $assigner;
    }
    $permission += ['assignee' => $item['assignee'] ?? NULL, 'target' => count($targets) === 1 ? $targets[0] : $targets];
    if ($constraints !== []) {
      $permission['constraint'] = $constraints;
    }
    return [
      'type' => [$policyType, ...$others],
      'profile' => OdrlProfile::URI,
      'permission' => [$permission],
    ];
  }

  /**
   * An access request or grant document with the policies of the profile.
   *
   * Its AccessPolicy items become ODRL policies with a "uid" from its "id",
   * and its context includes the profile's. Other items are left alone.
   *
   * @param array<string, mixed> $document
   *   The document as it was served, with its "id".
   * @param string $policyType
   *   OdrlProfile::REQUEST for a request, AGREEMENT for a grant.
   * @param string $storageUri
   *   The URI of its storage.
   * @param string|null $assigner
   *   For a grant, the party that granted it.
   *
   * @return array<string, mixed>
   *   The document.
   */
  public static function document(array $document, string $policyType, string $storageUri, ?string $assigner): array {
    $context = $document['@context'] ?? [Vocabulary::LWS_CONTEXT];
    $context = is_array($context) ? $context : [$context];
    if (!in_array(OdrlProfile::CONTEXT, $context, TRUE)) {
      $context[] = OdrlProfile::CONTEXT;
    }
    $document = ['@context' => $context] + $document;
    $access = $document['access'] ?? NULL;
    if (is_array($access) && array_is_list($access)) {
      foreach ($access as $i => $item) {
        if (self::isAccessPolicy($item)) {
          $document['access'][$i] = self::policy($item, $policyType, $storageUri, $assigner);
        }
      }
    }
    $id = $document['id'] ?? NULL;
    return is_string($id) ? AccessDocument::identify($document, $id) : $document;
  }

}
