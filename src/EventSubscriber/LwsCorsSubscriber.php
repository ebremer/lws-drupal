<?php

declare(strict_types=1);

namespace Drupal\lws\EventSubscriber;

use Drupal\lws\Routing\LwsUrlParser;
use Ebremer\Lws\Vocabulary;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Adds CORS headers to every response in the LWS URL space.
 *
 * That is every URL under the prefix, those of storages and those of the
 * authorization server's endpoints alike, the authorization server's
 * metadata, and the protected resource metadata of resources.
 *
 * LWS clients run in browsers on other origins, and authenticate with bearer
 * tokens, never cookies, so any origin may read responses: the token, not the
 * origin, decides what a request may do. Without credentialed requests, the
 * wildcard origin is safe and needs no "Vary: Origin".
 *
 * Core's site-wide CORS middleware can stay off.
 *
 * Every response under the prefix is also sandboxed, unless it sets a
 * Content-Security-Policy of its own: nothing there is a page of this site,
 * so a browser that renders one must give it no origin and run no script.
 * Core already sends "X-Content-Type-Options: nosniff" with every response.
 */
final class LwsCorsSubscriber implements EventSubscriberInterface {

  /**
   * The request headers clients may send.
   */
  public const ALLOW_HEADERS = [
    'Authorization',
    'Content-Type',
    'If-Match',
    'If-None-Match',
    'If-Modified-Since',
    'If-Unmodified-Since',
    'Link',
    'Slug',
    'Prefer',
    'Depth',
    'Range',
  ];

  /**
   * The response headers clients may read.
   */
  public const EXPOSE_HEADERS = [
    'Accept-Patch',
    'Accept-Query',
    'Allow',
    'Content-Location',
    'Content-Range',
    'ETag',
    'Last-Modified',
    'Link',
    'Location',
    'Preference-Applied',
    'Vary',
    'WWW-Authenticate',
  ];

  /**
   * How long browsers may cache a preflight answer, in seconds.
   */
  public const MAX_AGE = 600;

  /**
   * The paths of authorization server metadata.
   *
   * LWS OAuth Profile §5.2.4, RFC 8414.
   */
  public const METADATA_PATHS = ['/.well-known/lws-configuration', '/.well-known/oauth-authorization-server'];

  public function __construct(
    private readonly LwsUrlParser $parser,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [KernelEvents::RESPONSE => ['onResponse']];
  }

  /**
   * Adds the headers.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    $path = $request->getPathInfo();
    $prefix = $this->parser->prefix();
    // Protected resource metadata is at its well-known path followed by the
    // resource's (RFC 9728 §3.1).
    $metadata = in_array($path, self::METADATA_PATHS, TRUE) || str_starts_with($path . '/', Vocabulary::WELL_KNOWN_OAUTH_PROTECTED_RESOURCE . '/');
    if (!$event->isMainRequest() || !(($prefix !== '' && str_starts_with($path, $prefix . '/')) || $metadata)) {
      return;
    }
    $headers = $event->getResponse()->headers;
    $headers->set('Access-Control-Allow-Origin', '*');
    if (!$headers->has('Content-Security-Policy')) {
      $headers->set('Content-Security-Policy', 'sandbox');
    }
    $preflight = $request->isMethod('OPTIONS') && $request->headers->has('Access-Control-Request-Method');
    if (!$preflight) {
      $headers->set('Access-Control-Expose-Headers', implode(', ', self::EXPOSE_HEADERS));
      return;
    }
    // LwsRequestSubscriber, or core for other routes, answered the preflight
    // with the methods the URL allows.
    if ($headers->has('Allow')) {
      $headers->set('Access-Control-Allow-Methods', (string) $headers->get('Allow'));
      $headers->set('Access-Control-Allow-Headers', implode(', ', self::ALLOW_HEADERS));
      $headers->set('Access-Control-Max-Age', (string) self::MAX_AGE);
    }
  }

}
