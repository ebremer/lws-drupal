<?php

declare(strict_types=1);

namespace Drupal\lws\Http;

/**
 * The LWS media types of the drafts before 23 November 2026.
 *
 * JSON-LD in the LWS profile replaced application/lws+json, and
 * application/cid replaced application/lws+cid (w3c/lws-protocol #307,
 * #306). The server still answers a client that asks for them by name, and
 * still takes request bodies in application/lws+json, so that clients written
 * for the earlier drafts keep working.
 */
final class EarlierMediaType {

  /**
   * JSON-LD in the LWS profile, as the earlier drafts named it.
   */
  public const LWS_JSON = 'application/lws+json';

  /**
   * A storage description, as the earlier drafts named it.
   */
  public const LWS_CID = 'application/lws+cid';

}
