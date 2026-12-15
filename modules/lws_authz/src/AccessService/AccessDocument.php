<?php

declare(strict_types=1);

namespace Drupal\lws_authz\AccessService;

/**
 * A valid access request or access grant document (lws10-access §5).
 */
final class AccessDocument {

  /**
   * Constructs a document.
   *
   * @param string $kind
   *   The kind: "request" or "grant".
   * @param array<string, mixed> $document
   *   The document as submitted, with an @context and a type list that name
   *   what they must; without its "id".
   * @param list<\Drupal\lws_authz\Policy\Permission> $permissions
   *   The permissions of its policies, as they are enforced.
   * @param string|null $inbox
   *   Its inbox, if it names one.
   */
  public function __construct(
    public readonly string $kind,
    public readonly array $document,
    public readonly array $permissions,
    public readonly ?string $inbox,
  ) {}

  /**
   * The assignees of its permissions.
   *
   * @return list<string>
   *   The assignees, once each.
   */
  public function assignees(): array {
    return array_values(array_unique(array_map(static fn ($permission): string => $permission->assignee, $this->permissions)));
  }

  /**
   * The document as served, with its URI.
   *
   * Each policy in its "access" that has no "uid" is given one, from the
   * document's URI, so that every one is an ODRL policy (ODRL §2.1;
   * lws10-odrl-profile §4.2): "#policy" for one, "#policy-1" and so on for
   * several.
   *
   * @param string $id
   *   The URI of the document.
   *
   * @return array<string, mixed>
   *   The document.
   */
  public function identified(string $id): array {
    return self::identify($this->document, $id);
  }

  /**
   * A document with its URI, and a "uid" for each policy without.
   *
   * @param array<string, mixed> $document
   *   The document.
   * @param string $id
   *   Its URI.
   *
   * @return array<string, mixed>
   *   The document, its "id" first.
   */
  public static function identify(array $document, string $id): array {
    $document = ['id' => $id] + $document;
    $access = $document['access'] ?? [];
    if (is_array($access)) {
      foreach ($access as $i => $policy) {
        if (is_array($policy) && !array_key_exists('uid', $policy)) {
          $uid = $id . (count($access) === 1 ? '#policy' : '#policy-' . ($i + 1));
          $document['access'][$i] = self::insertAfter($policy, 'type', ['uid' => $uid]);
        }
      }
    }
    return $document;
  }

  /**
   * An object with members inserted after one of its members, or first.
   *
   * @param array<string, mixed> $object
   *   The object.
   * @param string $after
   *   The member to insert after.
   * @param array<string, mixed> $members
   *   The members to insert.
   *
   * @return array<string, mixed>
   *   The object.
   */
  private static function insertAfter(array $object, string $after, array $members): array {
    $position = array_search($after, array_keys($object), TRUE);
    $position = $position === FALSE ? 0 : $position + 1;
    return array_slice($object, 0, $position, TRUE) + $members + array_slice($object, $position, NULL, TRUE);
  }

}
