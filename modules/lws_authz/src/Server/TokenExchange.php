<?php

declare(strict_types=1);

namespace Drupal\lws_authz\Server;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\lws\Routing\LwsArea;
use Drupal\lws\Routing\LwsUrlGenerator;
use Drupal\lws\Routing\LwsUrlParser;
use Drupal\lws\Storage\StorageRef;
use Drupal\lws\Storage\StorageRegistryInterface;
use Drupal\lws_authz\AuthenticationSuite\AuthenticationSuiteManager;
use Drupal\lws_authz\AuthenticationSuite\InvalidCredentialException;
use Drupal\lws_authz\AuthenticationSuite\TokenExchangeContext;
use Drupal\lws_authz\AuthorizationServers;
use Drupal\lws_authz\Token\KeysUnavailableException;
use Ebremer\Lws\Auth\Jwt;
use Ebremer\Lws\TokenType;
use Ebremer\Lws\Vocabulary;
use Psr\Log\LoggerInterface;

/**
 * OAuth 2.0 Token Exchange at this site's authorization server.
 *
 * LWS OAuth Profile §5.2.5, RFC 8693. A client presents an authentication
 * credential as the subject token, and as the resource (RFC 8707) the URL it
 * requested, whose 401 named the realm, and receives an RFC 9068 access token
 * for that realm. The steps, stopping at the first error:
 *
 * 1. the grant type is token exchange (else unsupported_grant_type);
 * 2. resource, subject_token and subject_token_type are present;
 * 3. the resource is a URL in the URL space of a storage of this site that
 *    trusts this authorization server (else invalid_target): the realm of
 *    every such URL is the storage, whose URI the 401 names as its realm.
 *    The storage URI itself, with or without its slash, is such a URL, which
 *    clients of the drafts before 15 December 2026 send;
 * 4. an enabled authentication suite takes the subject token type, and
 *    validates the credential;
 * 5. an access token is minted: "aud" the realm URI, "sub" and "client_id"
 *    from the credential, and a lifetime of the configured one at most,
 *    never outliving the credential.
 *
 * Requests are rate-limited per client address, and issued tokens per
 * subject, through flood control. Subject tokens are never logged; a hash
 * prefix identifies one.
 */
final class TokenExchange {

  /**
   * The flood control event of a token request, per client address.
   */
  public const FLOOD_REQUEST = 'lws_authz.token_request';

  /**
   * The flood control event of an issued token, per subject.
   */
  public const FLOOD_ISSUED = 'lws_authz.token_issued';

  /**
   * The period the rate limits count over, in seconds.
   */
  public const WINDOW = 60;

  public function __construct(
    private readonly LocalAuthorizationServer $server,
    private readonly AuthorizationServers $servers,
    private readonly AuthenticationSuiteManager $suites,
    private readonly SigningKeys $keys,
    private readonly LwsUrlGenerator $urls,
    private readonly LwsUrlParser $parser,
    private readonly FloodInterface $flood,
    private readonly UuidInterface $uuid,
    private readonly TimeInterface $time,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
    // Provided by lws_storage; without it there are no storages to issue for.
    private readonly ?StorageRegistryInterface $storages = NULL,
  ) {}

  /**
   * Exchanges a credential for an access token.
   *
   * @param array<string, string> $parameters
   *   The token request's parameters, each present once.
   * @param string $client
   *   The client's address, for rate limiting.
   *
   * @throws \Drupal\lws_authz\Server\OAuthError
   *   When the request cannot be honoured.
   */
  public function exchange(array $parameters, string $client): IssuedToken {
    $settings = $this->configFactory->get('lws_authz.settings');
    if (!$this->flood->isAllowed(self::FLOOD_REQUEST, (int) $settings->get('rate_limits.client'), self::WINDOW, $client)) {
      throw new OAuthError(429, 'invalid_request', 'Too many token requests; try again in a minute.', ['Retry-After' => (string) self::WINDOW]);
    }
    $this->flood->register(self::FLOOD_REQUEST, self::WINDOW, $client);
    try {
      return $this->issue($parameters, (int) $settings->get('rate_limits.subject'));
    }
    catch (OAuthError $e) {
      $this->logger->info('Refused a token request from @client: @error, @description (subject token @hash)', [
        '@client' => $client,
        '@error' => $e->error,
        '@description' => $e->getMessage(),
        '@hash' => isset($parameters['subject_token']) ? substr(hash('sha256', $parameters['subject_token']), 0, 12) : 'none',
      ]);
      throw $e;
    }
  }

  /**
   * Validates a request and issues the token.
   *
   * @param array<string, string> $parameters
   *   The parameters.
   * @param int $subjectLimit
   *   The tokens a subject may be issued per window.
   *
   * @throws \Drupal\lws_authz\Server\OAuthError
   */
  private function issue(array $parameters, int $subjectLimit): IssuedToken {
    $grantType = $parameters['grant_type'] ?? NULL;
    if ($grantType === NULL || $grantType === '') {
      throw OAuthError::invalidRequest('grant_type is required.');
    }
    if ($grantType !== Vocabulary::GRANT_TYPE_TOKEN_EXCHANGE) {
      throw new OAuthError(400, 'unsupported_grant_type', 'This authorization server supports only ' . Vocabulary::GRANT_TYPE_TOKEN_EXCHANGE . '.');
    }
    $resource = $parameters['resource'] ?? '';
    if ($resource === '') {
      throw OAuthError::invalidRequest('resource is required: the URL requested, whose 401 named its realm.');
    }
    $subjectToken = $parameters['subject_token'] ?? '';
    $subjectTokenType = $parameters['subject_token_type'] ?? '';
    if ($subjectToken === '' || $subjectTokenType === '') {
      throw OAuthError::invalidRequest('subject_token and subject_token_type are required.');
    }
    if (isset($parameters['requested_token_type']) && $parameters['requested_token_type'] !== TokenType::ACCESS_TOKEN) {
      throw OAuthError::invalidRequest('Only ' . TokenType::ACCESS_TOKEN . ' tokens are issued.');
    }
    if (isset($parameters['actor_token'])) {
      throw OAuthError::invalidRequest('Delegation (actor_token) is not supported.');
    }
    if (!$this->server->isAvailable()) {
      throw new OAuthError(503, 'temporarily_unavailable', 'This authorization server has no signing key directory.');
    }

    $storage = $this->realm($resource);
    if ($storage === NULL || $this->servers->forStorage($storage)?->id() !== LocalAuthorizationServer::ID) {
      throw new OAuthError(400, 'invalid_target', 'The resource does not belong to a realm this authorization server issues tokens for.');
    }
    if (isset($parameters['audience']) && !in_array($parameters['audience'], [$storage->uri, rtrim($storage->uri, '/')], TRUE)) {
      throw new OAuthError(400, 'invalid_target', 'The audience must be the realm of the resource, ' . $storage->uri . '.');
    }

    $suite = $this->suites->forTokenType($subjectTokenType)
      ?? throw OAuthError::invalidRequest('This authorization server does not accept subject tokens of type ' . $subjectTokenType . '.');
    $now = (int) $this->time->getCurrentTime();
    $settings = $this->configFactory->get('lws_authz.settings');
    $context = new TokenExchangeContext($this->server->getIssuer(), $now, (int) $settings->get('clock_skew'));
    try {
      $credential = $suite->validate($subjectToken, $context);
    }
    catch (InvalidCredentialException $e) {
      throw OAuthError::invalidRequest($e->getMessage());
    }

    $identifier = hash('sha256', $credential->subject);
    if (!$this->flood->isAllowed(self::FLOOD_ISSUED, $subjectLimit, self::WINDOW, $identifier)) {
      throw new OAuthError(429, 'invalid_request', 'Too many tokens issued to this subject; try again in a minute.', ['Retry-After' => (string) self::WINDOW]);
    }
    $expires = min($now + max(1, (int) $settings->get('token_lifetime')), $credential->expiresAt);
    if ($expires <= $now) {
      throw OAuthError::invalidRequest('The credential expires too soon for a token to be issued for it.');
    }
    try {
      $key = $this->keys->active();
    }
    catch (KeysUnavailableException $e) {
      $this->logger->error('Cannot issue access tokens: @message', ['@message' => $e->getMessage()]);
      throw new OAuthError(503, 'temporarily_unavailable', 'This authorization server cannot sign tokens at the moment.');
    }
    $token = Jwt::sign(['typ' => 'at+jwt', 'kid' => $key['kid']], [
      'iss' => $this->server->getIssuer(),
      'sub' => $credential->subject,
      'client_id' => $credential->client,
      'aud' => $storage->uri,
      'iat' => $now,
      'exp' => $expires,
      'jti' => $this->uuid->generate(),
    ], $key['key']);
    $this->flood->register(self::FLOOD_ISSUED, self::WINDOW, $identifier);
    return new IssuedToken($token, $expires - $now);
  }

  /**
   * The storage of this site whose realm a URL belongs to, if any.
   *
   * The realm of a storage is its URL space: the storage URI and every URL
   * below it where the storage serves something, or could (a resource that
   * does not exist, say), a query allowed (RFC 8707 §2). Not a fragment, a
   * malformed path, such as one with a dot segment, nor a path where nothing
   * can be, which a request gets a 404 for, not a 401. The storage URI
   * without its slash names it too.
   */
  private function realm(string $resource): ?StorageRef {
    $base = $this->urls->baseUrl();
    if ($this->storages === NULL || !str_starts_with($resource, $base . '/') || preg_match('/[\s#]/', $resource) === 1) {
      return NULL;
    }
    $path = explode('?', substr($resource, strlen($base)), 2)[0];
    $prefix = $this->parser->prefix() . '/';
    $slug = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
    if (preg_match(LwsUrlParser::SLUG, $slug) !== 1 || in_array($slug, LwsUrlParser::RESERVED, TRUE)) {
      $target = $this->parser->parse($path);
      $slug = $target !== NULL && !in_array($target->area, [LwsArea::Unknown, LwsArea::Malformed], TRUE) ? $target->storage : NULL;
    }
    return $slug === NULL ? NULL : $this->storages->get($slug);
  }

}
