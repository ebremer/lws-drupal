<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Linkset;

use Ebremer\Lws\Json\Json;

/**
 * The links clients manage, as Link header values (RFC 8288, RFC 9264 §4.2).
 *
 * Every link of a resource's linkset is sent as a Link header with every
 * read of it (LWS Core §9.2), those its clients set too. Their targets are
 * RFC 9264 target objects, which this turns back into link parameters:
 * strings as quoted strings, arrays of strings as one parameter each, and
 * the arrays of objects of "title*" and other names ending in "*" as RFC
 * 8187 ext-values. Anything a header could not carry as it is, such as a
 * control character or a parameter name that is not a token, is left out of
 * the header: the linkset still has it.
 */
final class LinkTargets {

  /**
   * A token (RFC 9110 §5.6.2), as a parameter name must be.
   */
  private const TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/';

  /**
   * A language tag, loosely (RFC 5646), as an ext-value carries one.
   */
  private const LANGUAGE = '/^[A-Za-z0-9-]{1,64}$/';

  /**
   * Target attributes that a link carries once at most (RFC 8288 §3.4.1).
   */
  private const ONCE = ['media', 'title', 'title*', 'type'];

  /**
   * Members of a target object that are not target attributes.
   */
  private const NOT_ATTRIBUTES = ['href', 'rel', 'rev', 'anchor'];

  /**
   * The Link header values of the links clients manage of a resource.
   *
   * The types they declared, then the other links about the resource, then
   * those about other contexts, each with its anchor.
   *
   * @return list<string>
   *   Link header values, one link each.
   */
  public static function headers(UserMetadata $metadata): array {
    $values = [];
    foreach ($metadata->types as $type) {
      // Checked when they were set; checked again (format()), as a header is
      // no place for anything else.
      $value = self::format(['href' => $type], 'type');
      if ($value !== NULL) {
        $values[] = $value;
      }
    }
    foreach ($metadata->links as $rel => $targets) {
      foreach ($targets as $target) {
        $value = self::format($target, (string) $rel);
        if ($value !== NULL) {
          $values[] = $value;
        }
      }
    }
    foreach ($metadata->anchored as $anchor => $links) {
      if (!Linksets::isUri((string) $anchor)) {
        continue;
      }
      foreach ($links as $rel => $targets) {
        foreach ($targets as $target) {
          $value = self::format($target, (string) $rel, (string) $anchor);
          if ($value !== NULL) {
            $values[] = $value;
          }
        }
      }
    }
    return $values;
  }

  /**
   * The bytes the Link header values of some links take, separators counted.
   */
  public static function bytes(UserMetadata $metadata): int {
    return strlen(implode(', ', self::headers($metadata)));
  }

  /**
   * One target object as a Link header value.
   *
   * @param array<string, mixed> $target
   *   The target object, with its "href".
   * @param string $rel
   *   The relation type.
   * @param string|null $anchor
   *   The link's context, when it is not the resource.
   *
   * @return string|null
   *   The value; NULL when the target or relation cannot be sent.
   */
  public static function format(array $target, string $rel, ?string $anchor = NULL): ?string {
    $href = $target['href'] ?? NULL;
    if (!is_string($href) || !Linksets::isUri($href) || !self::isRelation($rel)) {
      return NULL;
    }
    $value = '<' . $href . '>; rel="' . $rel . '"';
    if ($anchor !== NULL) {
      $value .= '; anchor="' . $anchor . '"';
    }
    foreach ($target as $name => $attribute) {
      $name = (string) $name;
      if (in_array(strtolower($name), self::NOT_ATTRIBUTES, TRUE) || preg_match(self::TOKEN, $name) !== 1) {
        continue;
      }
      $parameters = str_ends_with($name, '*') ? self::extValues($attribute) : self::values($attribute);
      if (in_array(strtolower($name), self::ONCE, TRUE)) {
        $parameters = array_slice($parameters, 0, 1);
      }
      foreach ($parameters as $parameter) {
        $value .= '; ' . $name . '=' . $parameter;
      }
    }
    return $value;
  }

  /**
   * Whether a relation type can be sent as it is in a quoted "rel".
   *
   * A registered type is a token; an extension type, a URI (RFC 8288 §2.1).
   */
  private static function isRelation(string $rel): bool {
    return preg_match(self::TOKEN, $rel) === 1 || Linksets::isUri($rel);
  }

  /**
   * The quoted strings of an attribute: a string, or an array of them.
   *
   * @return list<string>
   *   Quoted strings of printable ASCII; others are left out.
   */
  private static function values(mixed $attribute): array {
    $quoted = [];
    foreach (Json::isList($attribute) ? $attribute : [$attribute] as $value) {
      if (is_string($value) && preg_match('/^[\x20-\x7E]*$/', $value) === 1) {
        $quoted[] = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
      }
    }
    return $quoted;
  }

  /**
   * The ext-values of an attribute whose name ends in "*" (RFC 8187).
   *
   * Its value is an array of objects with a "value" and an optional
   * "language" (RFC 9264 §4.2.4.2).
   *
   * @return list<string>
   *   Ext-values in UTF-8; malformed members are left out.
   */
  private static function extValues(mixed $attribute): array {
    $values = [];
    foreach (Json::isList($attribute) ? $attribute : [] as $member) {
      $members = Json::members($member) ?? [];
      $text = $members['value'] ?? NULL;
      $language = $members['language'] ?? '';
      if (!is_string($text) || preg_match('//u', $text) !== 1 || !is_string($language) || ($language !== '' && preg_match(self::LANGUAGE, $language) !== 1)) {
        continue;
      }
      // RFC 8187 attr-char: ALPHA, DIGIT and "!#$&+-.^_`|~"; all else is
      // percent-encoded.
      $encoded = preg_replace_callback('/[^A-Za-z0-9!#$&+\-.^_`|~]/', static fn (array $match): string => sprintf('%%%02X', ord($match[0])), $text);
      $values[] = "UTF-8'" . $language . "'" . $encoded;
    }
    return $values;
  }

}
