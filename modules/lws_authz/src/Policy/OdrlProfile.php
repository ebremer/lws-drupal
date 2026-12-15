<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Policy;

/**
 * The terms of the LWS ODRL Access Profile (lws10-odrl-profile).
 *
 * Since 15 December 2026 each item of the "access" of an access request or
 * access grant is an ODRL Policy: a Request or an Agreement, with a "uid",
 * this profile as its "profile", and a list of permissions (§4). The
 * permissions are the decision point's policy model (DESIGN.md D5).
 */
final class OdrlProfile {

  /**
   * The profile's URI.
   *
   * The "profile" of its policies (§4.3), and the "conformsTo" of the access
   * services that support it (lws10-access §4).
   */
  public const URI = 'https://www.w3.org/TR/lws10-odrl-profile/';

  /**
   * Its JSON-LD context, which documents with its policies include (§11).
   */
  public const CONTEXT = 'https://www.w3.org/ns/lws/odrl/v1';

  /**
   * The ODRL namespace.
   */
  public const ODRL = 'http://www.w3.org/ns/odrl/2/';

  /**
   * The policy type of the items of an access request (§4.1).
   */
  public const REQUEST = 'Request';

  /**
   * The policy type of the items of an access grant (§4.1).
   */
  public const AGREEMENT = 'Agreement';

  /**
   * The type of a target that is a container and what it contains (§8.2).
   */
  public const ASSET_COLLECTION = 'AssetCollection';

  /**
   * The datatype of a dateTime constraint's right operand (§9.3).
   */
  public const XSD_DATE_TIME = 'xsd:dateTime';

  /**
   * That datatype as an absolute IRI.
   */
  public const XSD_DATE_TIME_IRI = 'http://www.w3.org/2001/XMLSchema#dateTime';

  /**
   * Whether a type value names an ODRL class, as a term or an IRI.
   */
  public static function isType(mixed $value, string $term): bool {
    return $value === $term || $value === self::ODRL . $term;
  }

  /**
   * Whether a "type" member, a string or a list, includes an ODRL class.
   */
  public static function hasType(mixed $type, string $term): bool {
    foreach (is_array($type) ? $type : [$type] as $value) {
      if (self::isType($value, $term)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
