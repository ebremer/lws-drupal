<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

use Drupal\lws\Routing\LwsArea;
use Drupal\lws\Routing\LwsUrlGenerator;
use Drupal\lws\Routing\LwsUrlParser;
use Drupal\lws\Storage\StorageRef;
use Ebremer\Lws\Json\Json;
use Ebremer\Lws\Vocabulary;

/**
 * Reads one storage's ODRL policies and permissions (lws10-odrl-profile).
 *
 * Validation is strict, since a permission grants access. A policy, an item
 * of the "access" of an access request or grant (§4), is a JSON object with:
 *
 * - a "type" that includes Request or Agreement, as the document asks;
 * - a "uid", if it has one, that is a URI (ODRL: the server gives one to a
 *   policy without, DESIGN.md §12);
 * - a "profile" that includes this profile's URI;
 * - a "permission": one or more permission objects, and no prohibition or
 *   obligation, which the decision point cannot enforce, nor an action,
 *   party, target or constraint for all its rules, which it would not apply.
 *
 * A permission (§4.4) is a JSON object with:
 *
 * - "action", a non-empty list of the profile's actions (§5);
 * - "assignee", an absolute URI (§6), and "assigner", if any, another (§7);
 * - "target", one or more targets (§8): the URI of a container or data
 *   resource of the storage, which it applies to alone; or an
 *   AssetCollection whose "source" is a container of the storage, which it
 *   applies to with everything in it, its "refinement" permitting (§10).
 *   URIs are made canonical, as the server writes them. The storage URI as a
 *   source stands for its root container (DESIGN.md §12);
 * - "constraint", if any, a list of client, purpose and dateTime constraints
 *   (§9), and no duty.
 *
 * Every constraint and refinement has an operand and operator the decision
 * point evaluates, and a right operand of the right shape (§9): a string for
 * a client or a media type, a node object for a purpose or type URI, a value
 * object of type xsd:dateTime, with a time zone, for a dateTime. Other
 * members, such as "@context" and "id", are ignored.
 */
final class PolicyParser {

  /**
   * An absolute URI.
   */
  private const URI = '/^[A-Za-z][A-Za-z0-9+.-]*:\S+$/';

  /**
   * A media type, without parameters.
   */
  private const MEDIA_TYPE = '/^[A-Za-z0-9][A-Za-z0-9!#$&^_.+-]*\/[A-Za-z0-9][A-Za-z0-9!#$&^_.+-]*$/';

  /**
   * The members of a policy that would apply to all its rules (ODRL §2.7.1).
   */
  private const POLICY_LEVEL = ['action', 'assignee', 'assigner', 'target', 'constraint'];

  public function __construct(
    private readonly LwsUrlParser $parser,
    private readonly LwsUrlGenerator $urls,
  ) {}

  /**
   * Reads a policy: an item of the "access" of a request or grant (§4).
   *
   * @param mixed $json
   *   The policy object, decoded.
   * @param \Drupal\lws\Storage\StorageRef $storage
   *   The storage it is for.
   * @param string $type
   *   The ODRL class it must be: OdrlProfile::REQUEST or AGREEMENT, whose
   *   permissions must each name their assigner.
   *
   * @return list<\Drupal\lws_authz\Policy\Permission>
   *   Its permissions.
   *
   * @throws \Drupal\lws_authz\Policy\InvalidPolicyException
   *   When it is not a valid policy of that type for the storage.
   */
  public function parsePolicy(mixed $json, StorageRef $storage, string $type): array {
    $policy = Json::members($json) ?? throw new InvalidPolicyException('An access policy is a JSON object: an ODRL ' . $type . '.');
    $types = self::strings($policy['type'] ?? NULL, TRUE) ?? [];
    if (!OdrlProfile::hasType($types, $type)) {
      $earlier = array_intersect(['AccessPolicy', Vocabulary::LWS_NS . 'AccessPolicy'], $types) !== [] ? ' An AccessPolicy object of the drafts before 15 December 2026 is now the permission of a policy (lws10-odrl-profile §4).' : '';
      throw new InvalidPolicyException(sprintf('The policy\'s "type" must include %s.%s', $type, $earlier));
    }
    if (array_key_exists('uid', $policy) && (!is_string($policy['uid']) || preg_match(self::URI, $policy['uid']) !== 1)) {
      throw new InvalidPolicyException('The policy\'s "uid" must be a URI.');
    }
    $profiles = self::strings($policy['profile'] ?? NULL, TRUE);
    if ($profiles === NULL || !in_array(OdrlProfile::URI, $profiles, TRUE)) {
      throw new InvalidPolicyException(sprintf('The policy\'s "profile" must be %s.', OdrlProfile::URI));
    }
    foreach (['prohibition', 'obligation'] as $rule) {
      if (array_key_exists($rule, $policy)) {
        throw new InvalidPolicyException(sprintf('The policy has a "%s", which this server cannot enforce: give permissions alone.', $rule));
      }
    }
    foreach (self::POLICY_LEVEL as $member) {
      if (array_key_exists($member, $policy)) {
        throw new InvalidPolicyException(sprintf('The policy has a "%s" of its own: give it in each permission.', $member));
      }
    }
    $list = $policy['permission'] ?? NULL;
    $list = Json::members($list) !== NULL ? [$list] : $list;
    if (!Json::isList($list) || $list === []) {
      throw new InvalidPolicyException('The policy\'s "permission" must be one or more permission objects.');
    }
    $permissions = [];
    foreach ($list as $i => $item) {
      try {
        $permission = $this->parse($item, $storage);
        if ($type === OdrlProfile::AGREEMENT && $permission->assigner === NULL) {
          throw new InvalidPolicyException('The permission of an Agreement needs an "assigner": the party that grants it.');
        }
      }
      catch (InvalidPolicyException $e) {
        throw new InvalidPolicyException(sprintf('Permission %d: %s', $i + 1, $e->getMessage()), 0, $e);
      }
      $permissions[] = $permission;
    }
    return $permissions;
  }

  /**
   * Reads a permission (§4.4).
   *
   * @param mixed $json
   *   The permission object, decoded.
   * @param \Drupal\lws\Storage\StorageRef $storage
   *   The storage it is for.
   *
   * @throws \Drupal\lws_authz\Policy\InvalidPolicyException
   *   When it is not a valid permission for the storage.
   */
  public function parse(mixed $json, StorageRef $storage): Permission {
    $permission = Json::members($json) ?? throw new InvalidPolicyException('A permission is a JSON object.');
    $actions = self::strings($permission['action'] ?? NULL, FALSE);
    if ($actions === NULL || $actions === [] || array_diff($actions, Permission::ACTIONS) !== []) {
      throw new InvalidPolicyException(sprintf('The permission\'s "action" must be a list of %s.', implode(', ', Permission::ACTIONS)));
    }

    $assignee = $permission['assignee'] ?? NULL;
    if (!is_string($assignee) || preg_match(self::URI, $assignee) !== 1) {
      throw new InvalidPolicyException('The permission\'s "assignee" must be a URI.');
    }
    $assigner = $permission['assigner'] ?? NULL;
    if ($assigner !== NULL && (!is_string($assigner) || preg_match(self::URI, $assigner) !== 1)) {
      throw new InvalidPolicyException('The permission\'s "assigner" must be a URI.');
    }
    if (array_key_exists('duty', $permission)) {
      throw new InvalidPolicyException('The permission has a "duty", which this server cannot enforce.');
    }

    $list = $permission['target'] ?? NULL;
    $list = is_string($list) || Json::members($list) !== NULL ? [$list] : $list;
    if (!Json::isList($list) || $list === []) {
      throw new InvalidPolicyException('The permission needs a "target": the resources it applies to.');
    }
    $targets = [];
    foreach ($list as $target) {
      $target = $this->target($target, $storage);
      $targets[$target->collection ? 'c' . Json::encode($target->toJson()) : 'a' . $target->uri] = $target;
    }

    $constraints = [];
    $list = $permission['constraint'] ?? [];
    if (!Json::isList($list)) {
      throw new InvalidPolicyException('The permission\'s "constraint" must be a list.');
    }
    foreach ($list as $constraint) {
      $constraints[] = self::constraint($constraint, Constraint::CONSTRAINTS);
    }

    return new Permission(
      array_values(array_intersect(Permission::ACTIONS, $actions)),
      $assignee,
      array_values($targets),
      $constraints,
      $assigner,
    );
  }

  /**
   * Reads a target (§8).
   *
   * @throws \Drupal\lws_authz\Policy\InvalidPolicyException
   */
  private function target(mixed $json, StorageRef $storage): Target {
    if (is_string($json)) {
      return Target::asset($this->canonical($json, $storage, FALSE));
    }
    $collection = Json::members($json);
    if ($collection === NULL || !OdrlProfile::hasType($collection['type'] ?? NULL, OdrlProfile::ASSET_COLLECTION)) {
      throw new InvalidPolicyException('A target is the URI of a resource, or an AssetCollection object with the container as its "source".');
    }
    $source = $collection['source'] ?? NULL;
    if (!is_string($source)) {
      throw new InvalidPolicyException('An asset collection needs a "source": the URI of its container.');
    }
    $refinements = [];
    $list = $collection['refinement'] ?? [];
    if (!Json::isList($list)) {
      throw new InvalidPolicyException('An asset collection\'s "refinement" must be a list.');
    }
    foreach ($list as $refinement) {
      $refinements[] = self::constraint($refinement, Constraint::REFINEMENTS);
    }
    return Target::collection($this->canonical($source, $storage, TRUE), $refinements);
  }

  /**
   * The canonical form of a target URI, which must be in the storage.
   *
   * A URI names one resource: "notes" and "notes/" are two, which may both
   * exist. Only the source of an asset collection, which must be a
   * container, may name one without its slash, as it can mean nothing else;
   * and the storage URI, for its root container.
   *
   * @param string $uri
   *   The URI.
   * @param \Drupal\lws\Storage\StorageRef $storage
   *   The storage.
   * @param bool $collection
   *   Whether it is the source of an asset collection.
   *
   * @throws \Drupal\lws_authz\Policy\InvalidPolicyException
   */
  private function canonical(string $uri, StorageRef $storage, bool $collection): string {
    $base = $this->urls->baseUrl();
    $parts = parse_url($uri);
    if (!str_starts_with($uri, $base . '/') || $parts === FALSE || isset($parts['query']) || isset($parts['fragment'])) {
      throw new InvalidPolicyException(sprintf('The target %s is not in the storage %s.', $uri, $storage->uri));
    }
    $path = substr($uri, strlen($base));
    $storagePath = $this->parser->prefix() . '/' . $storage->slug;
    if ($path === $storagePath || $path === $storagePath . '/') {
      if (!$collection) {
        throw new InvalidPolicyException(sprintf('The target %s is the storage, which is no resource: name its root container, %s, or give the asset collection of the storage.', $uri, $storage->uri . 'root/'));
      }
      // The storage URI, with or without its slash: the root container.
      $path = $storagePath . '/root/';
    }
    $target = $this->parser->parse($path);
    if ($collection && $target !== NULL && $target->area === LwsArea::Resource && !str_ends_with($path, '/')) {
      $target = $this->parser->parse($path . '/');
    }
    if ($target === NULL || $target->storage !== $storage->slug) {
      throw new InvalidPolicyException(sprintf('The target %s is not in the storage %s.', $uri, $storage->uri));
    }
    $canonical = $target->area === LwsArea::Resource ? $this->urls->targetUri($target) : NULL;
    if ($canonical === NULL) {
      throw new InvalidPolicyException(sprintf('The target %s is not a container or data resource of the storage %s.', $uri, $storage->uri));
    }
    return $canonical;
  }

  /**
   * Reads a constraint or refinement.
   *
   * @param mixed $json
   *   The constraint object, decoded.
   * @param list<string> $operands
   *   The left operands it may have: Constraint::CONSTRAINTS or REFINEMENTS.
   *
   * @throws \Drupal\lws_authz\Policy\InvalidPolicyException
   */
  private static function constraint(mixed $json, array $operands): Constraint {
    $refinement = $operands === Constraint::REFINEMENTS;
    $what = $refinement ? 'refinement' : 'constraint';
    $constraint = Json::members($json) ?? throw new InvalidPolicyException(sprintf('A %s is a JSON object.', $what));
    $operand = $constraint['leftOperand'] ?? NULL;
    $operator = $constraint['operator'] ?? NULL;
    if (is_string($operand) && !in_array($operand, $operands, TRUE) && isset(Constraint::OPERATORS[$operand])) {
      throw new InvalidPolicyException($refinement
        ? sprintf('A %s constraint is not a refinement: give it in the permission\'s "constraint".', $operand)
        : sprintf('A %s constraint narrows the members of an asset collection: give it in the target\'s "refinement" (lws10-odrl-profile §10).', $operand));
    }
    if (!is_string($operand) || !in_array($operand, $operands, TRUE)) {
      throw new InvalidPolicyException(sprintf('A %s\'s "leftOperand" must be one of %s.', $what, implode(', ', $operands)));
    }
    if (!is_string($operator) || !in_array($operator, Constraint::OPERATORS[$operand], TRUE)) {
      throw new InvalidPolicyException(sprintf('A %s %s\'s "operator" must be one of %s.', $operand, $what, implode(', ', Constraint::OPERATORS[$operand])));
    }
    $right = $constraint['rightOperand'] ?? NULL;
    $isList = in_array($operator, Constraint::LIST_OPERATORS, TRUE);
    $items = $isList ? (Json::isList($right) ? $right : NULL) : [$right];
    if ($items === NULL || $items === []) {
      throw new InvalidPolicyException(sprintf('The %s %s with %s needs a list as its "rightOperand".', $operand, $what, $operator));
    }
    $values = [];
    foreach ($items as $item) {
      $values[] = self::rightOperand($operand, $item);
    }
    return new Constraint($operand, $operator, $isList ? $values : $values[0]);
  }

  /**
   * Reads one value of a right operand, in its JSON-LD form (§9).
   *
   * @throws \Drupal\lws_authz\Policy\InvalidPolicyException
   */
  private static function rightOperand(string $operand, mixed $item): string {
    $object = Json::members($item);
    $node = $object !== NULL && !array_key_exists('@value', $object) ? ($object['id'] ?? $object['@id'] ?? NULL) : NULL;
    $node = is_string($node) ? $node : NULL;
    $value = NULL;
    if ($object !== NULL && is_string($object['@value'] ?? NULL)) {
      $datatype = $object['type'] ?? $object['@type'] ?? NULL;
      $value = in_array($datatype, [OdrlProfile::XSD_DATE_TIME, OdrlProfile::XSD_DATE_TIME_IRI], TRUE) ? $object['@value'] : NULL;
    }
    $result = match ($operand) {
      // A client identifier, a URI: as a string, as the profile's example
      // has it, or as a node object.
      'client' => is_string($item) && preg_match(self::URI, $item) === 1 ? $item : ($node !== NULL && preg_match(self::URI, $node) === 1 ? $node : NULL),
      'purpose', 'type' => $node !== NULL && preg_match(self::URI, $node) === 1 ? $node : NULL,
      'format' => is_string($item) && preg_match(self::MEDIA_TYPE, $item) === 1 ? strtolower($item) : NULL,
      'dateTime' => $value !== NULL && PolicyEvaluator::dateTime($value) !== NULL ? $value : NULL,
      default => NULL,
    };
    return $result ?? throw new InvalidPolicyException(sprintf('%s is not a valid right operand of a %s: %s.', Json::encode($item), $operand, match ($operand) {
      'client' => 'give the client identifier, a URI, as a string',
      'purpose', 'type' => 'give a node object with the URI as its "id"',
      'format' => 'give a media type as a string',
      default => 'give a value object, {"@value": "…", "type": "xsd:dateTime"}, of an xsd:dateTime with a time zone',
    }));
  }

  /**
   * A list of strings, or with $single also a lone string; NULL otherwise.
   *
   * @return list<string>|null
   *   The strings.
   */
  private static function strings(mixed $value, bool $single): ?array {
    if ($single && is_string($value)) {
      return [$value];
    }
    if (!Json::isList($value)) {
      return NULL;
    }
    foreach ($value as $item) {
      if (!is_string($item)) {
        return NULL;
      }
    }
    return array_values($value);
  }

}
