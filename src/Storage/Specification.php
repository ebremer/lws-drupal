<?php

declare(strict_types=1);

namespace Drupal\lws\Storage;

/**
 * The specifications the services of a storage implement, by their URIs.
 *
 * Since 18 December 2026 a service names them, and their versions, in its
 * "conformsTo" (LWS Core §5.1.5). Each URI is one version of one
 * specification: a W3C specification's is the URI of its latest version, not
 * of a dated draft, and a later version gets another URI, which a service
 * that implements both lists beside this one.
 *
 * The access services name the access profile they support instead
 * (lws10-access §4).
 */
final class Specification {

  /**
   * LWS Core, which the StorageRoot service must name (§5.1.4).
   */
  public const CORE = 'https://www.w3.org/TR/lws10-core/';

  /**
   * The webhook notification suite (lws10-notifications-webhook §9).
   */
  public const NOTIFICATIONS_WEBHOOK = 'https://www.w3.org/TR/lws10-notifications-webhook/';

  /**
   * The type index and type search services (lws10-index).
   */
  public const INDEX = 'https://www.w3.org/TR/lws10-index/';

}
