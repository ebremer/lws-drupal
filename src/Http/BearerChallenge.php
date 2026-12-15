<?php

declare(strict_types=1);

namespace Drupal\lws\Http;

use Drupal\lws\Agent\Authentication;

/**
 * Formats Bearer challenges for WWW-Authenticate (RFC 6750 §3).
 */
final class BearerChallenge {

  /**
   * A Bearer challenge with its parameters as quoted strings.
   *
   * @param array<string, string|null> $params
   *   Parameter names and values, in order; NULL values are left out.
   */
  public static function format(array $params): string {
    $parts = [];
    foreach ($params as $name => $value) {
      if ($value !== NULL) {
        $parts[] = $name . '="' . addcslashes($value, '"\\') . '"';
      }
    }
    return 'Bearer' . ($parts === [] ? '' : ' ' . implode(', ', $parts));
  }

  /**
   * The challenge of a 401 in the LWS URL space.
   *
   * A conforming challenge (LWS OAuth Profile §5.2.1) carries "realm" (RFC
   * 9110 §11.5), the realm URI of the URL the client requested, which is the
   * URI of its storage, and which the audience of an access token for it
   * includes; and "resource_metadata" (RFC 9728 §5.1), the URL of the
   * protected resource metadata of the URL requested, which names the
   * authorization server. While the outcome asks for it, "as_uri" follows:
   * the drafts before 19 October 2026 required it, with the same realm,
   * clients written against those drafts still look for it, and the current
   * ones let a challenge carry other parameters. A rejected token adds its
   * "error" and "error_description" (RFC 6750 §3.1).
   *
   * @param string $resourceMetadata
   *   The URL of the protected resource metadata of the requested URL.
   * @param \Drupal\lws\Agent\Authentication $authentication
   *   The outcome of authenticating the request, which names the storage.
   */
  public static function unauthorized(string $resourceMetadata, Authentication $authentication): string {
    return self::format([
      'realm' => $authentication->storageUri,
      'resource_metadata' => $resourceMetadata,
      'as_uri' => $authentication->legacyChallenge ? $authentication->issuer : NULL,
      'error' => $authentication->error,
      'error_description' => $authentication->errorDescription,
    ]);
  }

}
