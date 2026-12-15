<?php

declare(strict_types=1);

namespace Drupal\lws_authz\AccessService;

use Drupal\lws\Routing\LwsUrlGenerator;
use Drupal\lws\Storage\StorageServiceInterface;
use Drupal\lws_authz\Policy\OdrlProfile;
use Ebremer\Lws\ServiceType;

/**
 * Advertises a storage's access request and grant services (lws10-access §4).
 *
 * Both conform to the ODRL access profile, which they name by its URI
 * (lws10-odrl-profile §4.3).
 */
final class AccessServices implements StorageServiceInterface {

  public function __construct(
    private readonly LwsUrlGenerator $urls,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function services(string $storageUri, string $slug): array {
    return [
      [
        'type' => ServiceType::ACCESS_REQUEST,
        'serviceEndpoint' => $this->urls->accessUri($slug, 'requests'),
        'conformsTo' => [OdrlProfile::URI],
      ],
      [
        'type' => ServiceType::ACCESS_GRANT,
        'serviceEndpoint' => $this->urls->accessUri($slug, 'grants'),
        'conformsTo' => [OdrlProfile::URI],
      ],
    ];
  }

}
