<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Linkset;

use Drupal\lws\Http\LwsHttpException;
use Drupal\lws\Http\LwsResponse;
use Drupal\lws_storage\Description\AuxiliaryDescriptions;
use Drupal\lws_storage\Entity\LwsResourceInterface;
use Drupal\lws_storage\Entity\LwsStorageInterface;
use Drupal\lws_storage\ResourceLinks;
use Ebremer\Lws\Http\Link;
use Ebremer\Lws\Http\LinkHeader;
use Ebremer\Lws\Json\Json;
use Ebremer\Lws\LinkRelation;
use Ebremer\Lws\MediaType;
use Ebremer\Lws\Vocabulary;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;

/**
 * Linkset documents of resources (LWS Core §8.1, RFC 9264).
 *
 * A resource's linkset holds the server-managed links, which the server
 * derives, and the user-defined links its clients manage (§8.1):
 *
 * - read-only: "linkset" (the linkset itself), "describedby" (the auxiliary
 *   description, §8.2) and the storage (§8.1.1). No write can change them;
 *   one that tries is refused (409);
 * - modifiable: "up" and "type" (§8.1.2). A client moves a resource to
 *   another container by changing "up" in the linkset itself (LWS Core,
 *   Moving Resources), which StorageManager::changeLinkset() decides on; it
 *   may add types, but not change the LWS class;
 * - user-defined (§8.1.3): any other relation, about the resource or about
 *   another context, its anchor, each in a link context object of its own.
 *
 * Clients set them with Link headers on create, with "Prefer: set-linkset"
 * on updates, or by changing the linkset itself. The document lists the
 * resource's own link context first, so that /linkset/0 addresses it in a
 * JSON Patch, as LWS Core's examples of a move do, and every link context
 * object has its anchor (§8.1).
 */
final class Linksets {

  /**
   * Relations only the server sets, other than "type".
   */
  public const SERVER_MANAGED = [
    LinkRelation::UP,
    LinkRelation::LINKSET,
    LinkRelation::STORAGE,
    ResourceLinks::DESCRIBEDBY,
    LinkRelation::FIRST,
    LinkRelation::NEXT,
    LinkRelation::PREV,
    LinkRelation::LAST,
  ];

  /**
   * The read-only server-managed relations (LWS Core §8.1.1).
   *
   * Every linkset has each once, for its resource, as the server set it.
   */
  public const READ_ONLY = [
    LinkRelation::LINKSET,
    ResourceLinks::DESCRIBEDBY,
    LinkRelation::STORAGE,
  ];

  /**
   * The most bytes the links clients manage may take as Link headers.
   *
   * Every read of a resource sends every link of its linkset (LWS Core
   * §9.2), and the proxies in front of a site limit the size of response
   * headers: nginx's default buffer for them is 4 or 8 KiB.
   */
  public const MAX_LINK_BYTES = 8192;

  /**
   * Target attributes whose values are single strings (RFC 9264 §4.2.4.1).
   */
  private const STRING_ATTRIBUTES = ['media', 'title', 'type'];

  /**
   * The most types a client may give a resource.
   *
   * They are sent in a Link header with every response about it, which
   * proxies limit.
   */
  public const MAX_TYPES = 32;

  /**
   * The longest link target, in bytes.
   */
  public const MAX_HREF_BYTES = 2048;

  /**
   * An absolute URI (RFC 3986 §4.3).
   *
   * It has nothing a Link header would need to escape, such as ">", quotes,
   * spaces or control characters.
   */
  private const ABSOLUTE_URI = '/^[A-Za-z][A-Za-z0-9+.-]*:[A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]+$/';

  public function __construct(
    private readonly ResourceLinks $links,
  ) {}

  /**
   * The linkset document of a resource, as a GET returns it.
   *
   * Its own link context comes first: the read-only links, its container
   * and types, then the links clients set. Links clients set about other
   * contexts follow, one link context object for each anchor.
   *
   * @return array{linkset: list<array<string, mixed>>}
   *   The document.
   */
  public function document(LwsStorageInterface $storage, LwsResourceInterface $resource): array {
    $readOnly = $this->readOnly($storage, $resource);
    $context = ['anchor' => $this->links->uri($storage, $resource)];
    $context[LinkRelation::LINKSET] = [$readOnly[LinkRelation::LINKSET]];
    $parent = $resource->getParent();
    if ($parent !== NULL) {
      $context[LinkRelation::UP] = [['href' => $this->links->uri($storage, $parent)]];
    }
    $metadata = $resource->getUserMetadata();
    $context[LinkRelation::TYPE] = [['href' => $this->links->type($resource)]];
    foreach ($metadata->types as $type) {
      $context[LinkRelation::TYPE][] = ['href' => $type];
    }
    $context[ResourceLinks::DESCRIBEDBY] = [$readOnly[ResourceLinks::DESCRIBEDBY]];
    $context[LinkRelation::STORAGE] = [$readOnly[LinkRelation::STORAGE]];
    foreach ($metadata->links as $rel => $targets) {
      // Relations the server now manages, which clients could once set,
      // were moved out when it began to (lws_storage_update_11003).
      if (!array_key_exists($rel, $context) && !self::isServerManaged((string) $rel)) {
        $context[$rel] = $targets;
      }
    }
    $linkset = [$context];
    foreach ($metadata->anchored as $anchor => $links) {
      $linkset[] = ['anchor' => (string) $anchor] + $links;
    }
    return ['linkset' => $linkset];
  }

  /**
   * The target objects of a resource's read-only links (LWS Core §8.1.1).
   *
   * @return array<string, array<string, string>>
   *   The one target of each read-only relation.
   */
  public function readOnly(LwsStorageInterface $storage, LwsResourceInterface $resource): array {
    return [
      LinkRelation::LINKSET => [
        'href' => $this->links->linksetUri($storage, $resource),
        'type' => MediaType::LINKSET_JSON,
      ],
      ResourceLinks::DESCRIBEDBY => [
        'href' => $this->links->auxiliaryDescriptionUri($storage, $resource),
        'type' => AuxiliaryDescriptions::MEDIA_TYPE,
      ],
      LinkRelation::STORAGE => ['href' => $this->links->storageUri($storage)],
    ];
  }

  /**
   * The entity tag of a linkset document.
   *
   * It depends on the document only, so the same tag serves every media type
   * the linkset is offered in, and conditional writes work whichever one a
   * client read.
   *
   * @param array<string, mixed> $document
   *   The document.
   */
  public static function etag(array $document): string {
    return LwsResponse::etag(Json::encode($document));
  }

  /**
   * User metadata from the Link headers of a write (§9.1).
   *
   * Server-managed relations and LWS classes are ignored: a client cannot
   * override them (§9.1). So are links about another context (with an
   * anchor): a client sets those in the linkset itself.
   *
   * @param list<\Ebremer\Lws\Http\Link> $links
   *   The parsed Link headers.
   */
  public function fromLinkHeaders(array $links): UserMetadata {
    $types = [];
    $targets = [];
    foreach ($links as $link) {
      if (isset($link->params['anchor']) || !self::isUri($link->href)) {
        continue;
      }
      if ($link->rel === LinkRelation::TYPE) {
        if (!self::isLws($link->href)) {
          $types[] = $link->href;
        }
        continue;
      }
      if (self::isServerManaged($link->rel)) {
        continue;
      }
      $target = self::target($link);
      if (!in_array($target, $targets[$link->rel] ?? [], TRUE)) {
        $targets[$link->rel][] = $target;
      }
    }
    return self::limit(new UserMetadata(self::limitTypes($types), $targets));
  }

  /**
   * What a linkset document a client sent, or a patch made, asks for.
   *
   * The link context objects whose anchor is the resource, or that have
   * none, give its links; the others give links about other contexts, which
   * may be of any relation but the server-managed ones (§8.1.3). Anchors are
   * resolved against the linkset's URL.
   *
   * @param mixed $document
   *   The document, as Json::decode() returns it.
   * @param \Drupal\lws_storage\Entity\LwsStorageInterface $storage
   *   The storage.
   * @param \Drupal\lws_storage\Entity\LwsResourceInterface $resource
   *   The resource the linkset describes.
   * @param bool $complete
   *   Whether the server-managed links must still be there, as in the result
   *   of patching the document a GET returns; a document a client PUTs may
   *   leave them out, and they stay as they are.
   *
   * @return \Drupal\lws_storage\Linkset\LinksetUpdate
   *   The links clients manage, and the container the "up" link names.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   422 when it is not a linkset document, or its user-defined links
   *   cannot be kept; 409 when it would change a read-only link, the LWS
   *   class or a server-managed relation about another context, or leave the
   *   resource in no container or in more than one.
   */
  public function fromDocument(mixed $document, LwsStorageInterface $storage, LwsResourceInterface $resource, bool $complete): LinksetUpdate {
    $linkset = Json::members($document)['linkset'] ?? NULL;
    if (!Json::isList($linkset)) {
      throw LwsHttpException::unprocessable('A linkset document has a "linkset" array of link context objects.');
    }
    $uri = $this->links->uri($storage, $resource);
    $base = $this->links->linksetUri($storage, $resource);
    $class = $this->links->type($resource);
    $readOnly = $this->readOnly($storage, $resource);

    $types = [];
    $links = [];
    $anchored = [];
    $sawClass = FALSE;
    $ups = NULL;
    /** @var array<string, list<array<string, mixed>>> $fixed */
    $fixed = [];
    foreach ($linkset as $item) {
      $context = self::members($item);
      if ($context === NULL) {
        throw LwsHttpException::unprocessable('Every member of the "linkset" array is a link context object.');
      }
      $anchor = $uri;
      if (array_key_exists('anchor', $context)) {
        $anchor = is_string($context['anchor']) ? self::resolve($base, $context['anchor']) : NULL;
        if ($anchor === NULL || strlen($anchor) > self::MAX_HREF_BYTES) {
          throw LwsHttpException::unprocessable('The "anchor" of a link context object is a URI reference.');
        }
      }
      if ($anchor !== $uri) {
        foreach (self::anchoredLinks($context, $anchor, $uri) as $rel => $targets) {
          $anchored[$anchor][$rel] = self::union($anchored[$anchor][$rel] ?? [], $targets);
        }
        continue;
      }
      foreach ($context as $name => $value) {
        $rel = LinkHeader::normalizeRel((string) $name);
        if ($rel === 'anchor') {
          continue;
        }
        if ($rel === LinkRelation::UP) {
          $ups = [...($ups ?? []), ...self::resolvedTargets($value, $rel, $base)];
          continue;
        }
        if (in_array($rel, self::READ_ONLY, TRUE)) {
          $fixed[$rel] = [...($fixed[$rel] ?? []), ...self::readOnlyTargets($value, $rel, $base)];
          continue;
        }
        $targets = self::targets($value, $rel);
        $hrefs = array_column($targets, 'href');
        if ($rel === LinkRelation::TYPE) {
          foreach ($hrefs as $href) {
            if (!self::isLws($href)) {
              $types[] = $href;
            }
            elseif ($href === $class) {
              $sawClass = TRUE;
            }
            else {
              throw LwsHttpException::conflict(sprintf('The resource is a %s; the linkset cannot make it a %s.', $class, $href));
            }
          }
        }
        elseif (self::isServerManaged($rel)) {
          throw LwsHttpException::conflict(sprintf('The "%s" relation is server-managed and cannot be changed.', $rel));
        }
        elseif ($targets !== []) {
          $links[$rel] = self::union($links[$rel] ?? [], $targets);
        }
      }
    }
    foreach ($readOnly as $rel => $target) {
      self::checkReadOnly($rel, $target, $fixed[$rel] ?? NULL, $complete);
    }
    if ($complete && !$sawClass) {
      throw LwsHttpException::conflict('The LWS class among the types is server-managed and cannot be removed.');
    }
    $metadata = self::limit(new UserMetadata(self::limitTypes($types), $links, $anchored));
    return new LinksetUpdate($metadata, self::up($resource, $ups, $complete));
  }

  /**
   * The user-defined links of a link context object about another context.
   *
   * @param array<array-key, mixed> $context
   *   The link context object's members.
   * @param string $anchor
   *   Its anchor, resolved.
   * @param string $uri
   *   The URI of the resource whose linkset it is in.
   *
   * @return array<string, list<array<string, mixed>>>
   *   Targets by relation type.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   409 for a server-managed relation, which only the resource has; 422
   *   for targets that are not target objects with an absolute "href".
   */
  private static function anchoredLinks(array $context, string $anchor, string $uri): array {
    $links = [];
    foreach ($context as $name => $value) {
      $rel = LinkHeader::normalizeRel((string) $name);
      if ($rel === 'anchor') {
        continue;
      }
      if ($rel === LinkRelation::TYPE || self::isServerManaged($rel)) {
        throw LwsHttpException::conflict(sprintf('The "%s" relation is server-managed: a linkset has it for its resource, %s, alone, not for %s.', $rel, $uri, $anchor));
      }
      $targets = self::targets($value, $rel);
      if ($targets !== []) {
        $links[$rel] = self::union($links[$rel] ?? [], $targets);
      }
    }
    return $links;
  }

  /**
   * Checks that a document leaves a read-only link as it is (§8.1.1).
   *
   * @param string $rel
   *   The relation.
   * @param array<string, string> $expected
   *   Its one target, as the server set it.
   * @param list<array<string, mixed>>|null $targets
   *   Its targets in the document, with absolute "href"s; NULL when the
   *   document has none.
   * @param bool $complete
   *   Whether the document must still have it.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   409 when the document changes it, or leaves it out though it must have
   *   it.
   */
  private static function checkReadOnly(string $rel, array $expected, ?array $targets, bool $complete): void {
    if ($targets === NULL) {
      if ($complete) {
        throw LwsHttpException::conflict(sprintf('The "%s" link is server-managed and cannot be removed.', $rel));
      }
      return;
    }
    $unchanged = count($targets) === 1;
    foreach ($unchanged ? $targets[0] : [] as $name => $value) {
      // A target attribute the client leaves out stays as the server set it.
      if (!array_key_exists($name, $expected) || $value !== $expected[$name]) {
        $unchanged = FALSE;
      }
    }
    if (!$unchanged) {
      throw LwsHttpException::conflict(sprintf('The "%s" link is server-managed and cannot be changed: its one target is %s.', $rel, $expected['href']));
    }
  }

  /**
   * The targets of a read-only relation in a document, "href"s resolved.
   *
   * @return list<array<string, mixed>>
   *   Target objects.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   422 when they are not an array of target objects whose "href" is a URI
   *   reference.
   */
  private static function readOnlyTargets(mixed $value, string $rel, string $base): array {
    $hrefs = self::resolvedTargets($value, $rel, $base);
    $targets = [];
    foreach ($value as $i => $target) {
      $targets[] = ['href' => $hrefs[$i]] + (self::members($target) ?? []);
    }
    return $targets;
  }

  /**
   * Targets with others' added once each.
   *
   * @param list<array<string, mixed>> $targets
   *   Targets.
   * @param list<array<string, mixed>> $more
   *   More.
   *
   * @return list<array<string, mixed>>
   *   Both.
   */
  private static function union(array $targets, array $more): array {
    foreach ($more as $target) {
      if (!in_array($target, $targets, TRUE)) {
        $targets[] = $target;
      }
    }
    return $targets;
  }

  /**
   * Refuses user metadata whose Link headers would be too large.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   422 beyond MAX_LINK_BYTES.
   */
  public static function limit(UserMetadata $metadata): UserMetadata {
    if (LinkTargets::bytes($metadata) > self::MAX_LINK_BYTES) {
      throw LwsHttpException::unprocessable(sprintf('Every read of a resource sends the links its clients set as Link headers, which may take at most %d bytes.', self::MAX_LINK_BYTES));
    }
    return $metadata;
  }

  /**
   * The container a linkset document asks its resource to be in.
   *
   * Every resource but the storage root is in one container (LWS Core §6.3),
   * so the "up" link of any other has one target, and the root's none.
   *
   * @param \Drupal\lws_storage\Entity\LwsResourceInterface $resource
   *   The resource.
   * @param list<string>|null $ups
   *   The targets of the "up" link, as absolute URIs; NULL when the document
   *   has none.
   * @param bool $complete
   *   Whether the document must still have the link.
   *
   * @return string|null
   *   The container's URI; NULL when the document leaves the resource where
   *   it is without naming it, or it is the root.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   409 for any other number of targets.
   */
  private static function up(LwsResourceInterface $resource, ?array $ups, bool $complete): ?string {
    if ($resource->isRoot()) {
      if ($ups !== NULL && $ups !== []) {
        throw LwsHttpException::conflict('The storage root is in no container, so it has no "up" link.');
      }
      return NULL;
    }
    if ($ups === NULL && !$complete) {
      return NULL;
    }
    if ($ups === NULL || $ups === []) {
      throw LwsHttpException::conflict('Every resource but the storage root is in a container, so its "up" link cannot be removed.');
    }
    if (count($ups) > 1) {
      throw LwsHttpException::conflict('A resource is in one container, so its "up" link has one target.');
    }
    return $ups[0];
  }

  /**
   * The targets of a relation in a linkset document, as absolute URIs.
   *
   * For "up" and the read-only relations, whose targets the server compares
   * with its own. A target may be a relative reference, which is resolved
   * against the URL of the linkset (RFC 9264 §4.2.2, RFC 3986 §5), as in LWS
   * Core's own example of a move. The links clients set must be absolute.
   *
   * @return list<string>
   *   The URIs.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   422 when they are not an array of target objects whose "href" is a URI
   *   reference.
   */
  private static function resolvedTargets(mixed $value, string $rel, string $base): array {
    if (!Json::isList($value)) {
      throw LwsHttpException::unprocessable(sprintf('The "%s" relation must be an array of target objects.', $rel));
    }
    $hrefs = [];
    foreach ($value as $target) {
      $href = (self::members($target) ?? [])['href'] ?? NULL;
      $resolved = is_string($href) ? self::resolve($base, $href) : NULL;
      if ($resolved === NULL) {
        throw LwsHttpException::unprocessable(sprintf('Every target of the "%s" relation needs an "href" that is a URI reference.', $rel));
      }
      $hrefs[] = $resolved;
    }
    return $hrefs;
  }

  /**
   * A URI reference resolved against a base URI (RFC 3986 §5).
   *
   * Unlike the targets clients set, it is never stored, so it may be longer
   * than MAX_HREF_BYTES, as the URI of a deeply nested container is.
   *
   * @return string|null
   *   The absolute URI; NULL when the reference is not one, or resolves to
   *   one that cannot be sent as it is.
   */
  private static function resolve(string $base, string $reference): ?string {
    try {
      $uri = (string) UriResolver::resolve(new Uri($base), new Uri($reference));
    }
    catch (\InvalidArgumentException) {
      return NULL;
    }
    return preg_match(self::ABSOLUTE_URI, $uri) === 1 ? $uri : NULL;
  }

  /**
   * The target objects of one relation in a linkset document.
   *
   * @return list<array<string, mixed>>
   *   Targets, each with an absolute "href".
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   422 when they are not an array of target objects.
   */
  private static function targets(mixed $value, string $rel): array {
    if (!Json::isList($value)) {
      throw LwsHttpException::unprocessable(sprintf('The "%s" relation must be an array of target objects.', $rel));
    }
    $targets = [];
    foreach ($value as $target) {
      $members = self::members($target);
      if ($members === NULL || !is_string($members['href'] ?? NULL) || !self::isUri($members['href'])) {
        throw LwsHttpException::unprocessable(sprintf('Every target of the "%s" relation needs an absolute "href".', $rel));
      }
      $targets[] = ['href' => $members['href']] + $members;
    }
    return $targets;
  }

  /**
   * The target object of a Link header (RFC 9264 §4.2.4).
   *
   * @return array<string, mixed>
   *   The target, with its attributes.
   */
  private static function target(Link $link): array {
    $target = ['href' => $link->href];
    foreach ($link->params as $name => $value) {
      if (in_array($name, ['rel', 'rev', 'anchor'], TRUE)) {
        continue;
      }
      if (str_ends_with($name, '*')) {
        $target[$name] = [['value' => LinkHeader::decodeExtValue($value) ?? $value]];
      }
      else {
        $target[$name] = in_array($name, self::STRING_ATTRIBUTES, TRUE) ? $value : [$value];
      }
    }
    return $target;
  }

  /**
   * The members of a JSON object, including an empty one; NULL otherwise.
   *
   * @return array<array-key, mixed>|null
   *   The members.
   */
  private static function members(mixed $value): ?array {
    return $value instanceof \stdClass ? get_object_vars($value) : Json::members($value);
  }

  /**
   * Whether a value is an absolute URI that can be sent as it is.
   */
  public static function isUri(string $value): bool {
    return strlen($value) <= self::MAX_HREF_BYTES && preg_match(self::ABSOLUTE_URI, $value) === 1;
  }

  /**
   * Whether a URI is in the LWS namespace, in any case.
   *
   * Its scheme and host are case-insensitive, so a type that differs only in
   * case may be taken for an LWS class.
   */
  private static function isLws(string $uri): bool {
    return stripos($uri, Vocabulary::LWS_NS) === 0;
  }

  /**
   * Whether a relation is one only the server sets.
   *
   * Relation types compare case-insensitively (RFC 8288 §2.1), extension
   * relations too.
   */
  private static function isServerManaged(string $rel): bool {
    return in_array(strtolower($rel), array_map('strtolower', self::SERVER_MANAGED), TRUE);
  }

  /**
   * The distinct types, if there are not too many.
   *
   * @param list<string> $types
   *   The types.
   *
   * @return list<string>
   *   The distinct types.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   422 for more than MAX_TYPES.
   */
  private static function limitTypes(array $types): array {
    $types = array_values(array_unique($types));
    if (count($types) > self::MAX_TYPES) {
      throw LwsHttpException::unprocessable(sprintf('A resource may have at most %d types.', self::MAX_TYPES));
    }
    return $types;
  }

}
