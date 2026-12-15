<?php

declare(strict_types=1);

namespace Drupal\lws_storage\Controller;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\lws\Http\LwsHttpException;
use Drupal\lws\Http\LwsResponse;
use Drupal\lws\Http\MediaTypeNegotiator;
use Drupal\lws\Http\Preconditions;
use Drupal\lws\Http\RequestBody;
use Drupal\lws\Routing\LwsTarget;
use Drupal\lws_storage\Description\AuxiliaryDescription;
use Drupal\lws_storage\Description\AuxiliaryDescriptions;
use Drupal\lws_storage\Entity\LwsResourceInterface;
use Drupal\lws_storage\Entity\LwsStorageInterface;
use Drupal\lws_storage\ResourceLinks;
use Drupal\lws_storage\ResourceRepository;
use Drupal\lws_storage\StorageManager;
use Ebremer\Lws\Http\LinkHeader;
use Ebremer\Lws\LinkRelation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves the auxiliary description resources of resources (LWS Core §8.2).
 *
 * Every container and data resource has one, at {storage}/description/{uuid},
 * linked from the resource and its linkset with rel="describedby": RDF that
 * clients write about the resource, in Turtle, the one media type it is
 * served in. GET reads it, the empty graph until a client writes one; PUT
 * replaces it with a Turtle document, which must parse. Its lifetime is its
 * resource's, so it is neither created nor deleted on its own (405). Access
 * to it is access to the resource: reading it needs Read, writing it Modify.
 */
final class AuxiliaryDescriptionController implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly ResourceRepository $resources,
    private readonly AuxiliaryDescriptions $descriptions,
    private readonly StorageManager $manager,
    private readonly ResourceLinks $links,
  ) {}

  /**
   * Serves a GET or HEAD request for a description.
   */
  public function read(LwsStorageInterface $lws_storage, LwsTarget $lws_target, Request $request): Response {
    $resource = $this->resource($lws_storage, $lws_target);
    $type = MediaTypeNegotiator::negotiate($request->headers->get('Accept'), [AuxiliaryDescriptions::MEDIA_TYPE])
      ?? throw LwsHttpException::notAcceptable([AuxiliaryDescriptions::MEDIA_TYPE]);
    $description = $this->descriptions->find((int) $resource->id());
    $changed = $this->changed($resource, $description);
    $headers = ['Allow' => implode(', ', $lws_target->allowedMethods()), 'Vary' => 'Accept'];
    $links = $this->headerLinks($lws_storage, $resource);
    $status = Preconditions::evaluate($request, $description->etag(), $changed);
    if ($status === 412) {
      throw LwsHttpException::preconditionFailed();
    }
    if ($status === 304) {
      return LwsResponse::empty(Response::HTTP_NOT_MODIFIED, $links, $description->etag(), $headers)
        ->setLastModified(new \DateTimeImmutable('@' . $changed));
    }
    $response = new Response($description->turtle, Response::HTTP_OK, [
      'Content-Type' => $type->contentType(),
      'Cache-Control' => LwsResponse::CACHE_CONTROL,
    ] + $headers);
    $response->headers->set('Link', $links);
    $response->setEtag($description->etag());
    return $response->setLastModified(new \DateTimeImmutable('@' . $changed));
  }

  /**
   * Replaces a description with a Turtle document.
   *
   * Relative IRIs in it are relative to the description's URL, as they are
   * to whoever reads it there. It is kept as the client wrote it.
   */
  public function put(LwsStorageInterface $lws_storage, LwsTarget $lws_target, Request $request): Response {
    $resource = $this->resource($lws_storage, $lws_target);
    $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'))[0]));
    if ($type !== AuxiliaryDescriptions::MEDIA_TYPE) {
      throw LwsHttpException::unsupportedMediaType('A description is RDF in Turtle: send it as text/turtle.');
    }
    $turtle = RequestBody::read($request, AuxiliaryDescriptions::MAX_BYTES);
    AuxiliaryDescriptions::validate($turtle, $this->links->auxiliaryDescriptionUri($lws_storage, $resource));
    $description = $this->manager->replaceDescription(
      $resource,
      $turtle,
      static function (AuxiliaryDescription $current) use ($request): void {
        if (Preconditions::evaluate($request, $current->etag(), $current->changed > 0 ? $current->changed : NULL) !== NULL) {
          throw LwsHttpException::preconditionFailed();
        }
      },
    );
    return LwsResponse::empty(Response::HTTP_NO_CONTENT, [], $description->etag());
  }

  /**
   * The resource a description URL describes.
   *
   * @throws \Drupal\lws\Http\LwsHttpException
   *   404 if there is none.
   */
  private function resource(LwsStorageInterface $storage, LwsTarget $target): LwsResourceInterface {
    return $this->resources->findByUuid($storage, (string) $target->metaId) ?? throw LwsHttpException::notFound();
  }

  /**
   * When a description last changed.
   *
   * When it was written, or else when its resource was created, which
   * created it.
   */
  private function changed(LwsResourceInterface $resource, AuxiliaryDescription $description): int {
    return $description->changed > 0 ? $description->changed : (int) $resource->get('created')->value;
  }

  /**
   * The Link headers of a description: its storage, and what it describes.
   *
   * @return list<string>
   *   Link header values.
   */
  private function headerLinks(LwsStorageInterface $storage, LwsResourceInterface $resource): array {
    return [
      LinkHeader::format($this->links->storageUri($storage), LinkRelation::STORAGE),
      LinkHeader::format($this->links->uri($storage, $resource), ResourceLinks::DESCRIBES),
    ];
  }

}
