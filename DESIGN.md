# Drupal LWS: design

Drupal 12 modules that make a Drupal site a **W3C Linked Web Storage (LWS) 1.0** server: a storage
(resource) server, an OAuth 2.0 authorization server for it, and the optional services the LWS
specifications define around them.

| | |
|---|---|
| **Status** | Draft for review. Nothing is implemented yet |
| **Date** | 2026-10-07 |
| **Spec baseline** | The specifications of **18 December 2026**, the text of `w3c/lws-protocol` @ `e72696c`: LWS Core's **W3C Working Draft of 18 December 2026** ([`WD-lws10-core-20261218`](https://www.w3.org/TR/2026/WD-lws10-core-20261218/), #317: services name the specifications they implement in `conformsTo`); the webhook notification suite of 18 December (#317: its URI); the LWS OAuth Profile of 15 December (#325: the realm of a `401`); the LWS ODRL Access Profile of 15 December (#324: a valid ODRL profile), with the LWS Access Requests and Grants; and the other companion drafts as they stood at that commit; see [§2](#2-specification-baseline) |
| **Target platform** | Drupal `^12` (PHP 8.5+, Symfony 8). Until 25 December 2026, Drupal `^11.3` (PHP 8.3+, Symfony 7) |
| **How to review** | Decisions that need your sign-off are tagged **[D1]…[D15]** and gathered in [§13](#13-decisions-for-review). Open questions are in [§14](#14-open-questions) |

---

## Contents

1. [Goals and non-goals](#1-goals-and-non-goals)
2. [Specification baseline](#2-specification-baseline)
3. [Architecture](#3-architecture)
4. [URL space](#4-url-space)
5. [Storage module: `lws_storage`](#5-storage-module-lws_storage)
6. [Authorization module: `lws_authz`](#6-authorization-module-lws_authz)
7. [Optional modules](#7-optional-modules)
8. [Cross-cutting concerns](#8-cross-cutting-concerns)
9. [Libraries and the PHP LWS client](#9-libraries-and-the-php-lws-client)
10. [Implementation plan](#10-implementation-plan)
11. [Testing and conformance](#11-testing-and-conformance)
12. [Spec interpretation decisions](#12-spec-interpretation-decisions)
13. [Decisions for review](#13-decisions-for-review)
14. [Open questions](#14-open-questions)
15. [Appendix A: Core MUST checklist](#appendix-a-core-must-checklist)

---

## 1. Goals and non-goals

### Goals

- **Conformance.** A Drupal site running these modules is an *LWS Server* as defined by LWS Core
  §2.3, and passes the Touchstone conformance harness for every area it advertises.
- **A complete stack in one site.** The site can host many storages, issue access tokens for them
  through RFC 8693 token exchange, validate the three authentication suites, and enforce access
  policy. Each part can also be deployed alone:
  - storage only, trusting an external authorization server;
  - authorization server only, issuing tokens for remote storages.
- **Idiomatic Drupal.** The modules use entities (resource content is stored as managed `file`
  entities), services, plugins, config, Views, console commands, the
  queue and the authentication-provider system. Site builders get an admin UI, and other modules
  get events and hooks to extend.
- **Interoperability.** The server works with `ebremer/lws-client` (all languages), the Java
  `lws-server` authorization server, and the Keycloak `lws-authn` OpenID provider.

### Non-goals for 1.0

These may become later steps; see [§14](#14-open-questions).

- Projecting existing Drupal content (nodes, media, users) as LWS resources. *Built after all, as
  the optional `lws_projection`* ([§7.4](#74-lws_projection-drupal-content-as-lws-resources), S8).
- RDF processing: Turtle content negotiation, SPARQL Update `PATCH`, JSON-LD expansion. (One exception, opt-in: `lws_index` can read the types Turtle and N-Triples content states, after S7.)
- DPoP (RFC 9449), WebDAV, resumable uploads, Solid/WAC compatibility.
- Moving resources (proposed upstream in #237). *Built after all, once the drafts of 19 October
  2026 defined it* ([§5.8](#58-moving-resources), R1).
- Storages on their own hostnames, one per storage.

---

## 2. Specification baseline

| Document | Version used | Module |
|---|---|---|
| [lws10-core](https://w3c.github.io/lws-protocol/lws10-core/) | **[WD 2026-12-18](https://www.w3.org/TR/2026/WD-lws10-core-20261218/)** (`e72696c`, #317: `conformsTo`, the URIs of the specifications a service or capability implements, required of the `StorageRoot`; its section, Specification Versions, is §5.1.5, so the description's representation is §5.1.6). Before it the ED of 14 December 2026 (`dee55cc`, #323: a Metadata section of its own, §8, before Operations, so every section from Operations on is numbered one higher; the auxiliary description resource; read-only server-managed links), and [WD 2026-12-03](https://www.w3.org/TR/2026/WD-lws10-core-20261203/) (`c301ba4`: Access Requests and Grants moved out to the two documents below; JSON-LD in the LWS profile, `application/cid` and representations since 23 November) | `lws_storage`, `lws_authz` |
| [lws10-oauth](https://w3c.github.io/lws-protocol/lws10-oauth/) | **ED @ `44b0657`, 15 December 2026** (#325: no longer depends on LWS Core; a `401`'s challenge MUST carry a `realm`, the realm URI, which a token's `aud` includes; a token request's `resource` is the URL requested, whose realm the authorization server works out, `invalid_target` otherwise; "storage server" is now "resource server"; numbering unchanged). Before it `c301ba4` (core's Authentication §4 and Authorization §5, with their numbering, since 23 November; a server MUST conform to it, as a resource server since #325. #312: an authorization server MUST support the `https` subject identifier type, and list it) | `lws_authz` |
| [lws10-access](https://w3c.github.io/lws-protocol/lws10-access/) | **ED @ `c7e94f0`, 15 December 2026**; `e72696c` changed only an example, whose `StorageRoot` has a `conformsTo` (#324: its examples are ODRL policies of the profile; `conformsTo` names the profile by `https://www.w3.org/TR/lws10-odrl-profile/`; an access profile MAY define a context of its own; numbering unchanged). Before it `c301ba4` (new: core's §10 but the access profile, word for word: discovery §4, data model §5, serialization §6, protocol §7, notifications §8, and the security and privacy considerations, §9 and §10, that were core §15.2 and §16.1) | `lws_authz`, `lws_notify` |
| [lws10-odrl-profile](https://w3c.github.io/lws-protocol/lws10-odrl-profile/) | **ED @ `c7e94f0`, 15 December 2026** (#324: a valid ODRL profile, identified by `https://www.w3.org/TR/lws10-odrl-profile/`: each item of an `access` is an ODRL Policy, a `Request` or an `Agreement`, with a `uid`, the profile and permissions, §4; actions §5; assignee §6; assigner, required in an Agreement, §7; targets, single resources or the `AssetCollection` of a container, §8; constraints, `client`, `purpose` and `dateTime`, §9; refinements of collections, `format` and `type`, §10; a JSON-LD context of its own, `https://www.w3.org/ns/lws/odrl/v1`, §11; its terms §12; security §13; privacy §14). Before it `c301ba4` (new: core's §10.3, the access profile, word for word: types §4, actions §5, assignee §6, targets §7, constraints §8) | `lws_authz` |
| [lws10-authn-ssi-cid](https://www.w3.org/TR/lws10-authn-ssi-cid/) | WD 2026-11-16 (wording only since 2026-09-21, terms from the OAuth Profile; covers `did:key` and `did:web` subjects) | `lws_authz` |
| [lws10-authn-openid](https://www.w3.org/TR/lws10-authn-openid/) | **WD 2026-12-03** (#315: the ID Token's `aud` MUST include the client identifier; wording only from 2026-08-03 to 2026-11-16) | `lws_authz` |
| [lws10-authn-saml](https://www.w3.org/TR/lws10-authn-saml/) | WD 2026-11-16 (wording and the example's XML only since 2026-08-03) | `lws_authz` (later step) |
| lws10-authn-ssi-did-key | Discontinued 2026-09-18; subsumed by SSI-CID | not implemented on its own |
| [lws10-notifications-webhook](https://w3c.github.io/lws-protocol/lws10-notifications-webhook/) | **ED @ `e72696c`, 18 December 2026** (#317: its URI, `https://www.w3.org/TR/lws10-notifications-webhook/`, which a `NotificationService` that offers `WebhookSubscription` SHOULD name in `conformsTo`, in a new §9, so that Security Considerations is §10). Before it `81768d3` (deliveries and subscriptions in JSON-LD in the LWS profile) | `lws_notify` |
| [lws10-index](https://w3c.github.io/lws-protocol/lws10-index/) | ED @ `e72696c`, unchanged since `81768d3` (the type index and search results in JSON-LD in the LWS profile) | `lws_index` |
| [lws10-vocab](https://w3c.github.io/lws-protocol/lws10-vocab/) | `vocabulary.yml` @ `e72696c` (#317 gives `dcterms:conformsTo` the range `IRI`, so the context reads its values as IRIs; #324 drops `AccessProfile` and `AccessPolicy` and the ODRL properties, and defines `create` and `client` by the ODRL profile; #323 adds the `ExposedMetadata` capability and its `properties`, which this server does not offer; `Representation` and `representations` since `81768d3`; `StorageResource`, `MoveResource`, `appliesTo` and `preservesIdentifier` since `9a08ff6`) | `lws` |

Section numbers below (§5.1.4 and so on) are those of the core Working Draft of 18 December 2026;
those of the LWS OAuth Profile (authentication and authorization), `lws10-access` (access
requests and grants) and `lws10-odrl-profile` (access policies) name their document, and are
those of their drafts of 15 December 2026.

The **18 December change that matters here** (step R7), #317, the **versions of the
specifications** a storage implements (§5.1.5):

- the `StorageRoot` service MUST have a **`conformsTo`** that lists
  `https://www.w3.org/TR/lws10-core/`, and every other service SHOULD have one that names the
  specifications that define it; a capability MAY. Each URI is one version of one specification, a
  W3C specification's the URI of its latest version; a later version gets another, listed beside it;
- a notification suite defines the URI that identifies it; the webhook suite's is
  `https://www.w3.org/TR/lws10-notifications-webhook/`.

The **15 December changes that matter here** (step R6):

- #325, the **LWS OAuth Profile no longer depends on LWS Core**: a `401`'s challenge MUST carry a
  **`realm`**, an absolute URI, the *realm URI* of the URL requested, to which the audience of an
  access token for it is restricted; the client asks for a token with that URL as the `resource`
  (RFC 8707), and the authorization server MUST work out its realm, which it puts in `aud`, or
  refuse with `invalid_target`; the client checks that `aud` includes the realm, and no longer
  reads the storage description. The `Link` to the storage is no longer the OAuth Profile's to
  require (core still requires it of every `GET` and `HEAD`);
- #324, the **access profile is a valid ODRL profile**: each item of an access request's or
  grant's `access` is an ODRL `Request` or `Agreement` with a `uid`, the profile's URI as its
  `profile` and a list of **permissions**, whose `assigner` an Agreement requires; a target is a
  single resource, or the **`AssetCollection`** of a container, which covers everything in it and
  which **refinements** on `format` and `type` narrow; constraints are on the `client`, the
  `purpose` and the `dateTime`; a right operand is a string, a node object for a URI, or a value
  object; documents include the profile's context, `https://www.w3.org/ns/lws/odrl/v1`; and access
  services name the profile by `https://www.w3.org/TR/lws10-odrl-profile/`.

The **14 December change that matters here** (step R5), #323, a section on **Metadata** (§8) of
its own:

- every container and data resource has an **auxiliary description resource** (§8.2): RDF about it
  that clients write, available as `text/turtle`, created and deleted with it;
- its linkset (§8.1) has **read-only server-managed links**, once each and anchored at the
  resource, which no client may change: `linkset`, `describedby` (to the description, so clients can
  no longer set `describedby` themselves) and `lws#storage`; every link context object has an
  explicit `anchor`; clients may add links about **other contexts**;
- every read sends **every link of the linkset** as a `Link` header (§9.2), the links clients set too.

The **3 December changes that matter here** (step R4):

- #310: **access requests and grants** left the core draft, word for word, for two documents of
  their own, `lws10-access` and `lws10-odrl-profile`;
- #315: an OpenID Connect ID Token's **`aud` MUST include its client**, `azp`;
- #312: an authorization server **MUST support the `https` subject identifier type**, and
  `subject_identifier_types_supported`, when present, MUST include `"https"`.

The **30 November changes that matter here** (step R3):

- #307: **JSON-LD in the LWS profile**, `application/ld+json; profile="https://www.w3.org/ns/lws/v1"`, replaces `application/lws+json`
  for containers, subscriptions, notifications, access requests and grants, and the index services,
  always naming the profile in `Content-Type`;
- #306: a storage description is **`application/cid`** (CID 1.0), not `application/lws+cid`;
- #277: a data resource in a listing describes its **`representations`**, each with a `format` and a
  `size`, one of them in the media type it was last created or replaced with, instead of a `format`
  and `size` of its own;
- #299: core's Authentication and Authorization moved, unchanged, into the **LWS OAuth Profile**.

The **19 October changes that matter here** (step R1):

- #256: a `401` names the **protected resource metadata** (RFC 9728) of the URL requested, which
  names the authorization server, instead of `as_uri` and `realm`; an access token's `aud`
  *includes* the storage URI ([§6.7](#67-protected-resource-metadata-and-the-401-challenge));
- #253: only `application/lws+json` is required of containers, and the **LWS profile**
  (`https://www.w3.org/ns/lws/v1`) says when another RDF media type may be chosen
  ([§12](#12-spec-interpretation-decisions), rows 18 and 19);
- #237: **moving resources** between containers, by changing the `up` link of a linkset
  ([§5.8](#58-moving-resources)).

The 5 October change before them was #255: JSON Patch (RFC 6902, `application/json-patch+json`) is
the baseline `PATCH` format for resources and linksets. JSON Merge Patch is an optional extra.

---

## 3. Architecture

### 3.1 Modules

The repository is one Drupal project, `lws`, with submodules:

```
lws/                              ← this repository (composer type: drupal-module)
├── lws.info.yml                  "Linked Web Storage" — shared API, no UI
├── src/                          Drupal\lws\…
├── modules/
│   ├── lws_authz/                "LWS Authorization" — authorization server, token validation, policy
│   ├── lws_storage/              "LWS Storage" — the storage (resource) server
│   ├── lws_notify/               "LWS Notifications" — §10 + webhook suite          (optional)
│   ├── lws_index/                "LWS Type Index" — lws10-index                     (optional)
│   ├── lws_identity/             "LWS Identity" — Drupal users as LWS agents        (optional)
│   └── lws_agent_users/          "LWS Agent Users" — LWS agents as Drupal users     (optional add-on)
├── tests/                        cross-module e2e (PHP LWS client) and Touchstone config
└── DESIGN.md
```

```mermaid
graph LR
  lws["lws<br/>(shared API)"]
  authz["lws_authz<br/>(AS + token validation + PDP)"]
  storage["lws_storage<br/>(resource server)"]
  notify["lws_notify"]
  index["lws_index"]
  identity["lws_identity"]
  authz --> lws
  storage --> authz
  notify --> storage
  index --> storage
  identity --> authz
  agentusers["lws_agent_users<br/>(needs contrib externalauth)"]
  agentusers --> authz
```

**[D1] Module split.**

- **`lws`** holds no entities and no routes. It provides:
  - the protocol primitives: vocabulary, media types, headers, problem details, preconditions,
    JSON Patch and pagination cursors;
  - the URL-space path processor;
  - the *seams* both halves meet at:
    - `RequestingAgent`, the agent value object;
    - `AccessDecisionInterface`, the policy decision point (PDP);
    - `StorageRegistryInterface`;
    - the `lws.storage_service` tag that storage services register under.
- **`lws_authz`** is everything about *who* and *may they*:
  - the embedded authorization server;
  - the Drupal authentication provider that validates access tokens at the storage;
  - the policy model and its evaluation;
  - the access request and access grant services (lws10-access).

  It depends only on `lws`, so it can run as a standalone AS for remote storages.
- **`lws_storage`** is everything about *resources*: storages, containers, data resources,
  linksets, auxiliary descriptions, the storage description and the operations of §9. It asks `lws_authz` who the caller
  is and whether the operation is allowed.

Putting the PDP and lws10-access in `lws_authz` keeps "what is allowed" in one module. Grants are
a protocol front end over the policy store, not a storage feature.

### 3.2 The seams

```php
namespace Drupal\lws\Agent;

/** Who is making a request, as established by a validated access token. */
final class RequestingAgent {
  public function __construct(
    public readonly ?string $subject,   // agent URI (token `sub`); NULL = unauthenticated
    public readonly ?string $client,    // token `client_id`
    public readonly ?string $issuer,    // token `iss`
    public readonly ?string $tokenId,   // token `jti`, for audit only
  ) {}
  public function isAuthenticated(): bool { return $this->subject !== NULL; }
}

namespace Drupal\lws\Access;

interface AccessDecisionInterface {
  /** Decides one operation on one resource. Never throws for "deny". */
  public function decide(RequestingAgent $agent, Action $action, ResourceContext $resource): Decision;

  /** A decider bound to one agent, for evaluating many resources (container listings). */
  public function forAgent(RequestingAgent $agent, StorageRef $storage): AgentAccessScope;
}
```

`ResourceContext` is a plain value object: storage URI, resource URI, ancestor container URIs,
kind, media type and declared types. The PDP therefore never loads storage entities.
`Action` is an enum of the four actions of lws10-odrl-profile §5 plus `Control`, which covers
managing grants.

### 3.3 Request flow

```mermaid
sequenceDiagram
  autonumber
  participant C as LWS client
  participant S as Drupal lws_storage
  participant A as Drupal lws_authz (AS)
  participant I as Identity (CID doc, OIDC OP, SAML IdP)
  C->>S: GET /lws/alice/root/notes/
  S-->>C: 401 WWW-Authenticate Bearer resource_metadata=https://site.example/.well-known/oauth-protected-resource/lws/alice/root/notes/<br/>plus a Link header with rel lws storage pointing at the storage URI
  C->>A: GET /.well-known/oauth-protected-resource/lws/alice/root/notes/ (resource, authorization_servers)
  C->>A: GET /.well-known/lws-configuration
  C->>A: POST /lws/oauth/token (token-exchange, resource=storage URI, subject_token)
  A->>I: dereference sub, OIDC discovery or trusted cert (cached, SSRF-guarded)
  A-->>C: 200 access_token (at+jwt, aud=storage URI, at most 300 s), issued_token_type, token_type Bearer
  C->>S: GET /lws/alice/root/notes/ with Authorization Bearer token
  S->>S: validate token (OAuth Profile §5.2.6.2), then RequestingAgent, PDP, operation
  S-->>C: 200 application/ld+json (LWS profile) with Link and ETag headers
```

---

## 4. URL space

### 4.1 Layout

**[D2]** Each storage gets a URI of its own, which its `401` responses link to and which is the
`aud` of its tokens.
Its root container sits one level below it. System services live beside the root container, never
inside it.

| URL (default `/lws` prefix, configurable) | Resource | Provided by |
|---|---|---|
| `https://site.example/.well-known/lws-configuration` | AS metadata (RFC 8414) | `lws_authz` |
| `https://site.example/lws/oauth/token` | Token endpoint (RFC 8693) | `lws_authz` |
| `https://site.example/lws/oauth/jwks` | AS public keys | `lws_authz` |
| `https://site.example/.well-known/oauth-protected-resource/lws/{s}/…` | Protected resource metadata (RFC 9728) of each URL of a storage ([§6.7](#67-protected-resource-metadata-and-the-401-challenge)) | `lws_authz` |
| `https://site.example/lws/{s}/` | **Storage URI** (`id`, `aud`, the `401`'s storage link); serves the storage description | `lws_storage` |
| `https://site.example/lws/{s}/root/` | Storage root container | `lws_storage` |
| `https://site.example/lws/{s}/root/…` | Containers (`…/`) and data resources | `lws_storage` |
| `https://site.example/lws/{s}/meta/{uuid}` | Linkset resource of the resource `{uuid}` | `lws_storage` |
| `https://site.example/lws/{s}/description/{uuid}` | Auxiliary description resource of the resource `{uuid}`, in Turtle (§8.2) | `lws_storage` |
| `https://site.example/lws/{s}/access/requests/[{id}]` | `AccessRequestService` | `lws_authz` |
| `https://site.example/lws/{s}/access/grants/[{id}]` | `AccessGrantService` | `lws_authz` |
| `https://site.example/lws/{s}/notifications/[{id}]` | `NotificationService` (webhook) | `lws_notify` |
| `https://site.example/lws/{s}/types/index`, `…/types/search` | `TypeIndexService`, `TypeSearchService` | `lws_index` |
| `https://site.example/lws/agents/{uuid}` | An agent's controlled identifier document | `lws_identity` |

Why this layout:

- **It matches the spec's own example.** The storage `https://storage.example/` has its root at
  `https://storage.example/root/`.
- **It matches the PHP client's interop layout.** Its mock server and `InteropTest` use
  `{base}/` and `{base}/root/`, so the client's tests run against Drupal unchanged.
- **The storage contains everything at a `/` boundary.** A single token, whose audience is the
  storage URI, covers resources, linksets, grants and subscriptions: the storage is the realm of
  every URL in it, as the challenge's `realm` says (OAuth Profile §5.2.1, since 15 December 2026;
  clients of the drafts before 19 October 2026 checked containment against it too).
- **There are no name collisions.** Users can never create `meta`, `description`, `access` or
  `notifications` inside the root, because those names do not live in the root.
- **The storage URI needs no content negotiation trick.** The alternative, which `lws-server`
  chose, is to make the storage URI and the root container the same URI and switch on `Accept`.

Storage slugs match `[a-z0-9][a-z0-9-]{0,62}`. The canonical scheme, host and prefix come from
config (`lws.settings:base_url`), never from the request's `Host` header. See
[§8.4](#84-security).

### 4.2 Routing variable-depth paths in Drupal

Drupal's router cannot match a parameter that spans `/`. `RouteProvider` splits the path into
segments and matches *pattern outlines*. It also right-trims `/` from the path before inbound path
processors see it, and again before matching. LWS needs arbitrary depth, and it needs the trailing
slash, because `…/notes` and `…/notes/` are different resources.

The skeleton (Step 0) implements this. Five pieces work together, all driven by one parser,
`LwsUrlParser`. It reads the **raw** path from `$request->getPathInfo()`, which is not URL-decoded,
keeps its case and keeps its trailing slash. It returns an `LwsTarget`: the storage slug, the area
(`description`, `resource`, `meta`, `unknown` or `malformed`) and the decoded segment names.

1. **`LwsPathProcessor`**, an inbound path processor at priority 1100, runs above core's
   `path_processor_decode` (1000), so its `$path` argument still matches the raw path. It works
   like core's `PathProcessorFiles` for `/system/files/…`, mapping every URL under the prefix to a
   fixed internal path per area: `/_lws/description`, `/_lws/resource`, `/_lws/meta`,
   `/_lws/unknown`. It does **not** pass the target along on the request. The router caches the
   processed path per URL and skips path processors on a cache hit, so anything a processor
   stores on the request is gone from the second request on.
2. **`LwsRouteEnhancer`** parses the URL again after routing; enhancers run on every request. It
   hands the controller an `$lws_target` argument. When an internal path is requested directly, the
   URL doesn't parse to that route's area, and the answer is `404`.
3. **`LwsRequestSubscriber`** (`kernel.request`, priority 1010) answers two kinds of request before
   core does:
   - **Malformed paths get `400`.** Core's `RedirectLeadingSlashesSubscriber` (priority 1000)
     redirects any path containing `//` to the path with the slashes collapsed. In LWS that is a
     different resource.
   - **`OPTIONS` gets `204` with the target's `Allow`, unauthenticated.** Core's
     `OptionsRequestSubscriber` (priority 1000) answers *every* `OPTIONS` request itself with the
     union of the methods of all routes on the path. Declaring an `OPTIONS` route does not stop it.
4. **`LwsExceptionSubscriber`** (`kernel.exception`, priority 250) renders every error under the
   prefix as RFC 9457 problem details. It runs ahead of core's `Fast404ExceptionHtmlSubscriber`
   (priority 200), which would otherwise answer a `404` for a name such as `notes.txt` with an HTML
   page. It also runs ahead of the exception logger (50), so `4xx` protocol traffic is not logged
   as site errors; `5xx` is logged to the `lws` channel.
5. **`DisallowLwsRequests`**, a page-cache request policy, keeps everything under the prefix, and
   any request carrying `Authorization: Bearer` or `DPoP`, out of the page cache.

Protected resource metadata, at `/.well-known/oauth-protected-resource` followed by a resource's
path ([§6.7](#67-protected-resource-metadata-and-the-401-challenge)), has the same problem of
depth. `lws_authz`'s `ResourceMetadataPathProcessor` (priority 1100) maps every such path onto the
one route at `/.well-known/oauth-protected-resource`, whose controller reads the raw path from the
request; the route is `no_cache`, so the page cache never stores it either.

Internal routes match on method. Every LWS route carries:

- `_auth: ['lws_bearer']`. Cookie authentication is never used on LWS routes; see
  [§8.4](#84-security);
- `no_cache: TRUE`;
- `_access: 'TRUE'` for now. Step A1 replaces it with `_lws_access`, the access check in
  [§5.4](#54-request-pipeline).

Checked against Drupal 11.4.8 by kernel tests, and by curl through Apache with the page cache
enabled.

Outbound, `LwsUrlGenerator` builds absolute canonical URIs from entities. LWS code never uses
`Url::fromRoute()` for protocol URIs.

---

## 5. Storage module: `lws_storage`

### 5.1 Entities

**`lws_storage`** is a content entity, not config. Storages are created at runtime, per user or
per project, and must not be exported with site config.

| Field | Type | Notes |
|---|---|---|
| `id`, `uuid` | | |
| `slug` | string, unique, binary collation | URI segment |
| `label` | string | |
| `controllers` | string (URI), multiple | *Storage controllers* (agents) with full control |
| `owner` | entity ref → `user`, optional | Drupal user who administers it in the UI |
| `authorization_server` | string | `local`, or the id of an `lws_trusted_as` config entity; the `authorization_servers` of the storage's protected resource metadata |
| `quota_bytes`, `used_bytes` | integer | `507` when exceeded |
| `settings` | map | Page size, `require_if_match`, `conceal_existence`, … (defaults come from `lws_storage.settings`) |
| `status`, `created`, `changed` | | A blocked storage answers `503` |

The root container is not a field: it is the storage's resource with no parent, created in the
same transaction as the storage. S1 implements `slug`, `label`, `controllers`, `owner`, `status`,
`created` and `changed`, and A1 adds `authorization_server` (empty for the site's default, which is
`lws_authz.settings:authorization_server`); the other fields arrive with the steps that use them
(S2, S3).

**`lws_resource`** is a content entity, not revisionable in 1.0, and has no bundles.

| Field | Type | Notes |
|---|---|---|
| `id`, `uuid` | | The `uuid` names the linkset (`…/meta/{uuid}`) and the auxiliary description (`…/description/{uuid}`), and appears in the content file's URI |
| `storage` | entity ref | |
| `parent` | entity ref → `lws_resource` | `NULL` only for the root |
| `name` | string, **binary** collation | Last path segment; containers end in `/`. Unique per `(parent, name)` |
| `path` | string(2048), binary | Materialized path relative to the storage URI, e.g. `root/notes/a.txt`. Used for URL lookup (through `path_hash`) and subtree queries (prefix). Rewritten, with its hash, for a resource that moves and everything in it ([§5.8](#58-moving-resources)) |
| `path_hash` | char(64) | SHA-256 of `path`. Unique per `(storage, path_hash)`, because MySQL cannot index the whole of a 2048-character `utf8mb4` column |
| `kind` | `container` \| `data` | |
| `content` | core `file` field → `file` entity | Data resources only: the current version of the content ([§5.3](#53-content-as-managed-files)). The File entity holds the `uri`, `filename` (the resource name), `filemime` (the media type; default `application/octet-stream`), `filesize` and `uid`, so those are not duplicated here |
| `content_sha256` | char(43) | base64url. Feeds the ETag, and later `Repr-Digest` |
| `version` | integer | Bumped on every change. For containers this includes membership changes and changes to members' listed metadata |
| `types` | string (URI), multiple | User-declared `rel="type"` values (for listings, the `type` constraint and the type index) |
| `links` | JSON (big text) | User-managed linkset relations of the resource, minus the server-managed ones |
| `anchored_links` | JSON (big text) | User-defined links about other contexts: by anchor, the targets of each relation (§8.1.3, R5) |
| `links_version` | integer | Feeds the linkset ETag |
| `created`, `changed`, `meta_changed` | timestamp | `changed` feeds `Last-Modified` and `modified` in listings |
| `creator`, `creator_client` | string (URI) | Audit only. Never used for access decisions |

S1 implements `storage`, `parent`, `name`, `path`, `path_hash`, `kind`, `version`, `created` and
`changed`. The content fields and `creator` arrive with S2, and `types` and the `links` fields with
S4, `anchored_links` with R5. A container's `version` is incremented with an SQL expression (`version + 1`) inside the
transaction that changes its membership, so concurrent creates in one container are all counted.

The **auxiliary descriptions** (§8.2, R5) are not a field: a listing loads its members, and a
description may hold a megabyte. They are rows of their own table, `lws_auxiliary_description`
(`resource_id`, `storage_id`, the Turtle as the client wrote it, its `bytes`, `changed`). A resource
without a row has the empty graph as its description, so every resource has one from its creation,
and its row goes with it (`hook_lws_resource_delete`, and the storage's).

A custom `SqlContentEntityStorageSchema` adds the unique and prefix indexes. Name and path columns
use `'binary' => TRUE`, so on MySQL they get `utf8mb4_bin`: LWS URIs are case-sensitive, and the
default collation is not. PostgreSQL compares case-sensitively anyway, but orders by the
database's collation rather than by bytes, so members may be listed in another order there.

`content` uses core's `file` field type rather than a plain entity reference. Core then tracks file
usage whenever a resource is saved or deleted, and Views can relate resources to their files.

### 5.2 Operations

Every write is one database transaction. The table maps each operation to its HTTP behaviour.

| Operation | Behaviour (spec §) |
|---|---|
| **Storage description** `GET/HEAD {s}/` | CID document ([§5.5](#55-storage-description)). `application/cid` by default; `application/lws+cid` (the drafts before 23 November 2026), `application/ld+json` and `application/json` by negotiation; otherwise `406`. `Vary: Accept`. Readable by anyone. `Link: <{s}/>; rel="…lws#storage"` (§5.1) |
| **Read data resource** `GET/HEAD` | The stored bytes with the stored `Content-Type`. Headers: `ETag` (strong), `Last-Modified`, `Accept-Ranges: bytes`, single-range `206`/`416`, the `416` as problem details (§9.2, §9.6, RFC 7233), `Allow`, `Accept-Patch` (JSON resources), and a `Link` for every link of its linkset (§8.1, §9.2): `lws#storage`, `type` (`lws#DataResource` plus user types), `up`, `linkset` (`type="application/linkset+json"`), `describedby` (its auxiliary description, `type="text/turtle"`) and the links clients set, those about other contexts with their `anchor` (R5). Served with Symfony `BinaryFileResponse` for local stream wrappers, and a ranged `StreamedResponse` otherwise |
| **Read container** `GET/HEAD` | Container representation (§7.1) with items `{id, type, representations, modified}`; a data resource has one representation, `{format, size}`, the one it is stored in. JSON-LD in the LWS profile, which LWS Core requires, always naming the profile in `Content-Type`, for `application/ld+json` with or without the profile parameter, a wildcard or no `Accept`; the same document as `application/lws+json` (the drafts before 23 November 2026) and `application/json` when the client prefers them; `Vary: Accept` is sent. JSON-LD asked for only in other profiles is not chosen. Turtle and the other RDF media types are not offered ([§12](#12-spec-interpretation-decisions), #18). Anything else is `406`. Paginated: see [§5.6](#56-container-listings-and-pagination) |
| **Conditional read** | `If-None-Match` / `If-Modified-Since` → `304`, with the same `Link`s; `If-Range` (§9.2; RFC 9110 §13) |
| **Create** `POST` to a container | Creates a container when `Link: <https://www.w3.org/ns/lws#Container>; rel="type"` is present (body ignored), otherwise a data resource from the body and `Content-Type`. The name comes from the `Slug` hint, sanitised to `[A-Za-z0-9._~-]` and made unique (`a.txt` → `a-1.txt`), or else from a generated id. A name never starts with `.`: Drupal's `.htaccess` refuses such path segments with `403`. Other `Link` headers become user-managed metadata (`rel="type"` → `types`); server-managed relations in them (`describedby` among them since R5), and links with an `anchor`, are ignored (§9.1). Response: `201`, absolute `Location`, a `Link` for every link of the new resource's linkset, as for a read, and `ETag`. Missing target → `404`; target is not a container → `405`. Quota → `507`; rejected by a Drupal file validator → `422` |
| **Replace** `PUT` | Data resources only. Replaces bytes and media type. Missing resource → `404` (§9.3: there is no PUT-to-create); container → `405`. `204` on success. With `Prefer: set-linkset` and `Link` headers, also replaces the user-managed links of the resource atomically (links about other contexts, which `Link` headers do not set, stay) and answers `Preference-Applied: set-linkset` |
| **Patch** `PATCH` | `application/json-patch+json` (RFC 6902) on JSON resources (`application/json` and `*/*+json`). Optional `application/merge-patch+json`. Non-JSON resource or other patch format → `415` with `Accept-Patch`. Malformed patch → `400`; failed `test` or missing path → `409`; result not valid JSON for the media type → `422`. `Prefer: set-linkset` works as for `PUT` |
| **Delete** `DELETE` | `204`. Removes the resource, its linkset, its auxiliary description and its parent's membership atomically (§9.4). A non-empty container without `Depth: infinity` → `409`; any other `Depth` value → `400`. Recursive delete is allowed only if the agent may delete *every* descendant, otherwise `403` and nothing is removed. The root cannot be deleted (`405`) |
| **Write preconditions** | `If-Match`, `If-None-Match`, `If-Unmodified-Since` → `412`, evaluated in RFC 9110 §13.2.2 order *inside* the transaction against a row locked with `SELECT … FOR UPDATE`, after its container's (every write locks down the tree, and the storage's quota row last). Optional per-storage `require_if_match` → `428` (off by default; see [§12](#12-spec-interpretation-decisions)) |
| **Linkset** `GET/HEAD meta/{uuid}` | `application/linkset+json`, `{"linkset":[{"anchor":"<resource URI>", …}, …]}` (§8.1). The resource's own link context first: the read-only `linkset`, `describedby` and `lws#storage`, the modifiable `up` and `type`, and the relations clients set; then one link context object for each other context clients set links about. Every one has its `anchor`. `ETag`; `Allow: GET, HEAD, PUT, PATCH, OPTIONS`; `Accept-Patch: application/json-patch+json` |
| **Linkset** `PATCH` / `PUT` | A JSON Patch applies to the **document a GET returns** (`/linkset/0/license`), not to the storage form. Link context objects whose anchor is the resource, or that have none, give its links; the others, links about other contexts (§8.1.3), anchors resolved against the linkset's URL. A changed read-only link, a changed LWS class `type`, or a server-managed relation about another context → `409`; a `PUT` may leave the server-managed links out, and they stay (R5). Not a linkset document, or targets without an absolute `href` → `422`. The links clients set may take 8 KiB as `Link` headers (`422` beyond; [§12](#12-spec-interpretation-decisions) row 33). Another container as `up` moves the resource: `200` with the linkset, whose anchor is its new URI, and `Content-Location` ([§5.8](#58-moving-resources)); otherwise `204`. `412` on a failed precondition (§9.3). The linkset is deleted with its resource |
| **Auxiliary description** `GET/HEAD description/{uuid}` | `text/turtle` only (`406` otherwise), as the client wrote it; the empty graph (an empty body) until one does (§8.2). `ETag`, `Last-Modified` (when written, or else when the resource was created), `Allow: GET, HEAD, PUT, OPTIONS`, `Link` to the storage and `rel="describes"` to the resource. Read access to it is read access to the resource (R5) |
| **Auxiliary description** `PUT` | Replaces it with a Turtle document (`text/turtle`, else `415`), which must parse, as UTF-8, relative IRIs against its URL (`400` otherwise), up to 1 MiB (`413`). Kept as written, and counted towards the quota (`507`). Needs modify access to the resource; `412` on a failed precondition; `204` with the new `ETag`. Subscribers to the resource hear of it as an `Update`. `POST`, `PATCH` and `DELETE` → `405`: it lives as long as its resource ([§12](#12-spec-interpretation-decisions) row 34) |
| **Former URI** `GET/HEAD` | Where nothing exists, but a moved resource was: `301` with `Location`, to an agent who may read it where it is now; otherwise as for any URI where nothing exists ([§5.8](#58-moving-resources)) |
| **`OPTIONS`** | `204` with `Allow` and `Accept-Patch` for that resource kind. Unauthenticated, as CORS preflight requires, so it is answered from the shape of the URL alone: it never reveals whether a resource exists |
| **Errors** | `application/problem+json` (RFC 9457) everywhere |

ETags are opaque and strong:

| Resource | ETag value | Why |
|---|---|---|
| Data resource | `base64url(sha256(content_sha256 ‖ filemime))[0..22]` | Identical bytes give an identical tag, so an idempotent `PUT` keeps it. Changing the type changes it |
| Container | `"c{version}"`; a page adds the cursor (`"c{version}.{cursor-hash}"`) | Stable between a `GET` and a later `DELETE … If-Match`, which Touchstone relies on |
| Linkset | Hash of the canonical document | |
| Auxiliary description | Hash of the Turtle as written | Writing the same Turtle again keeps it |

### 5.3 Content as managed files

**[D11]** Each version of a data resource's content is a permanent, managed `file` entity,
referenced from the resource's `content` field. The bytes live at
`{scheme}://lws/{storage-uuid}/{aa}/{bb}/{resource-uuid}.{random}`. The random suffix, rather
than the version, means two concurrent writes to one resource never share a file. The scheme
defaults to `private`; any stream wrapper works, for example S3 through `s3fs` or Flysystem.

- **Writing.** The request body (`php://input`) is streamed straight to the new URI and hashed as
  it goes. Core's `file.repository` `writeData()` is not used, because it holds the whole body in
  memory. Then, in one transaction:
  1. a permanent File entity is created for the new URI, with `filename` = the resource name and
     `filemime` = the request `Content-Type`; core fills in `filesize`;
  2. the resource's `content` field is pointed at the new file, and the resource is saved. Core's
     file field adds a usage of the new file by the resource and removes the usage of the old one.
- **Readers never see a half-written resource**, because only the field reference moves, and it
  moves inside the transaction.
- **Superseded versions.** After commit, a post-commit callback
  (`TransactionManagerInterface::addPostTransactionCallback()`) deletes the previous File entity,
  which also deletes its bytes, **if it has no usage left**. If something else still uses it, for
  example a Media item an administrator made from it, the file is kept. The resource simply no
  longer points at it.
- **Rollback.** If the transaction fails, the new File entity disappears with it, and a `catch`
  block deletes the new bytes.
- **Never temporary.** Files are created permanent, so core's cron never purges them as temporary
  files.
- **Validation.** Before the transaction, the new File entity goes through core's file validation
  service (`file.validator`). Validators that other modules attach there, such as virus scanning,
  therefore apply to LWS uploads. A rejection → `422`.
- **Paths never come from client input.** File URIs are made of UUIDs, so path traversal through
  resource names is impossible by construction.
- **Clean-up is guaranteed.** A queue worker, `lws_storage_gc`, sweeps two cases:
  - File entities under the LWS directory with no usage;
  - bytes with no File entity, left by a crash between writing and committing.

  Recursive deletes queue their files rather than deleting them inside the request.
- **Size limits come from several places.** Request size is limited by quota and by
  `lws_storage.settings:max_upload_bytes`. The deployment must also allow it: PHP's
  `post_max_size` still applies to `POST`, and so do web-server body limits. `hook_requirements()`
  reports any mismatch.

**Direct downloads are refused.** Core serves private files at `/system/files/…`. The file
module's own `hook_file_download()` implementation grants access through any entity that references
the file, which would let Drupal entity access override LWS policy. To keep LWS policy
authoritative, `lws_storage` implements `hook_file_download()`:

- It returns `-1` for every URI under the LWS directory unless the user has
  `administer lws storages`. A `-1` from any module wins over every grant.
- Core checks image-style derivatives of private images through the same hook, so they are covered
  too.

LWS clients always read content through its LWS URL.

**Containment integrity (§6.3)** comes from four mechanisms:

- a resource and its parent's `version` are written in the same transaction;
- `(parent, name)` is unique, so a concurrent create that loses retries with the next suffix;
- the parent must be a container, so no orphans can exist;
- a container never moves into itself or below itself ([§5.8](#58-moving-resources)), and names
  cannot contain `/`, so no cycles can form.

### 5.4 Request pipeline

1. **Page cache.** The `lws.page_cache_request_policy` service denies caching for anything under
   the LWS prefix, and for any request with `Authorization: Bearer`. It works like `basic_auth`'s
   `DisallowBasicAuthRequests`. Without it, core's page cache would treat a bearer request as
   anonymous: it could serve a cached public response, or cache a private one.
2. **Authentication** (priority 300). The `lws_bearer` provider from `lws_authz` *applies* to
   every request under the LWS prefix, with or without a token, and to nothing else. Claiming the
   whole URL space keeps every other provider out of it: a session cookie never authenticates an
   LWS request, and outside the prefix `Bearer` is left to `simple_oauth`. The provider never
   throws. It looks the storage up through `StorageRegistryInterface`, validates any token against
   the storage's authorization server and URI, and puts an `Authentication` (agent, RFC 6750 error,
   storage URI, issuer, and whether the challenge keeps the parameters of earlier drafts) in the
   request attribute `_lws_auth`. A valid token also makes the current user
   an `LwsAccount`. A failed validation is acted on by the access check, after routing.
3. **Path processing.** `LwsPathProcessor` maps the URL to an internal route path, and
   `LwsRouteEnhancer` gives the controller `$lws_target`
   ([§4.2](#42-routing-variable-depth-paths-in-drupal)). Malformed paths and `OPTIONS` were already
   answered by `LwsRequestSubscriber`.
4. **Parameter conversion.** `LwsRouteEnhancer` runs ahead of core's parameter conversion and
   supplies the storage slug. The `lws_storage` converter loads the storage: `404` if there is
   none, `503` if it is blocked. The resource itself is looked up through `ResourceRepository`, by
   the controller and, from A1, by the access check. For `POST` the target must be a container.
5. **Access** (`_lws_access`).
   1. A token that was present but invalid → `401` with `error="invalid_token"`, even on public
      resources (OAuth Profile §5.2.6.2).
   2. Map the method to an `Action` (lws10-odrl-profile §5):

      | Method | Action |
      |---|---|
      | GET, HEAD, OPTIONS | `read` (`OPTIONS` is exempt) |
      | POST | `create`, checked on the target container |
      | PUT, PATCH | `modify` |
      | DELETE | `delete` |

      A linkset or an auxiliary description inherits its resource's decision: read for `GET`,
      modify for writes.
   3. Ask the PDP.
   4. If it denies:
      - no token → `401` challenge;
      - authenticated → `403`;
      - but `404` instead if the storage sets `conceal_existence` and the agent cannot read the
        parent (§9.4 allows it).
6. **Controller.** Evaluate preconditions, run the operation in a transaction, and build the
   response with `LwsResponseBuilder`. The builder sends:
   - `Link` (`lws#storage` on every `GET` and `HEAD`), `ETag`, `Last-Modified`, `Allow`,
     `Accept-Patch` and `Vary`;
   - `Cache-Control: private` unless the resource is publicly readable;
   - for data resources, `X-Content-Type-Options: nosniff` and `Content-Security-Policy: sandbox`
     (see [§8.4](#84-security)).
7. **Exception subscriber** (LWS paths only). Renders problem details. A `401` adds
   `WWW-Authenticate: Bearer realm="{s}/", resource_metadata="…"[, as_uri="…"][, error="…"]` and
   `Link: <{s}/>; rel="…lws#storage"` (OAuth Profile §5.2.1, Authorization Server Discovery;
   [§6.7](#67-protected-resource-metadata-and-the-401-challenge)). A `405` adds `Allow`; a `415`
   adds `Accept-Patch`.
8. **After commit.** The storage dispatches `LwsResourceEvent` (`created`, `updated`,
   `metadata_updated`, `deleted`, `moved`) once the transaction has committed: right after the
   operation, or at the end of the request when an outer transaction committed it, never from
   the commit itself (S6). `lws_notify` and `lws_index` listen; nothing else depends on it.

### 5.5 Storage description

`StorageDescriptionBuilder` assembles the CID document from services tagged `lws.storage_service`.
Each tagged service contributes a `service` entry, and optionally `capability` entries and
`verificationMethod` entries.

```json
{
  "@context": ["https://www.w3.org/ns/cid/v1", "https://www.w3.org/ns/lws/v1"],
  "id": "https://site.example/lws/alice/",
  "type": "Storage",
  "capability": [{
    "type": "https://www.w3.org/ns/lws#PatchSupport",
    "format": {
      "application/json": ["application/json-patch+json", "application/merge-patch+json"],
      "application/linkset+json": ["application/json-patch+json", "application/merge-patch+json"]
    }
  }, {
    "type": "MoveResource",
    "appliesTo": ["DataResource", "Container"],
    "preservesIdentifier": false
  }],
  "service": [
    {"type": "StorageRoot", "serviceEndpoint": "https://site.example/lws/alice/root/",
     "conformsTo": ["https://www.w3.org/TR/lws10-core/"]},
    {"type": "AccessRequestService", "serviceEndpoint": "https://site.example/lws/alice/access/requests/",
     "conformsTo": ["https://www.w3.org/TR/lws10-odrl-profile/"]},
    {"type": "AccessGrantService", "serviceEndpoint": "https://site.example/lws/alice/access/grants/",
     "conformsTo": ["https://www.w3.org/TR/lws10-odrl-profile/"]}
  ]
}
```

**[D3]** The core draft's capability example uses a placeholder IRI
(`https://feature.example/PatchSupport`). This design uses the same IRI as `lws-server`,
`https://www.w3.org/ns/lws#PatchSupport`, so the two servers advertise patch support identically.
That term is **not** defined in `lws10-vocab` yet, and it changes if the working group mints a
different one. Clients must not depend on it; `Accept-Patch` is the normative signal.

Each service names the specifications that define it, and so their versions, in `conformsTo`
(§5.1.5, since 18 December 2026): the `StorageRoot` LWS Core, as it must; the `NotificationService`
the webhook suite; the `TypeIndexService` and `TypeSearchService` lws10-index; and the access
services the ODRL access profile ([§12](#12-spec-interpretation-decisions) rows 47 and 48). The URIs
are the constants of `Drupal\lws\Storage\Specification`, and the access profile's is
`OdrlProfile::URI`. The capabilities have none (row 49).

The `MoveResource` capability is a term of the `lws/v1` context. It names the kinds of resource
`lws_storage.settings:move_applies_to` lets clients move, and is left out when that names none,
or for a storage whose policy decision point refuses the writes of a move even to an agent that
controls every storage, as a projection's does ([§5.8](#58-moving-resources)).

### 5.6 Container listings and pagination

- **Order and cursors.** Items are ordered by `name` under binary collation. Pagination uses
  keyset cursors, so it stays stable while the container changes. A cursor is an opaque string,
  `?page=<base64url(iv ‖ tag ‖ ciphertext)>`: the name it starts after, encrypted with AES-256-GCM
  under a key derived from the site's private key, with the container's UUID as associated data.
  Nobody can read it, as a filtered page may end on a member the agent cannot see (S5). The IV is
  a MAC of the container and the name, so one position always makes one cursor.
  - `first` (the container URI) is always present, and `next` is present when more items exist
    (§11.1.3).
  - `prev` and `last` are sent when the listing is a plain query (step 3 below); `last` starts at
    the multiple of the page size that following `next` from the first page reaches.
  - A tampered cursor, or one signed for another container (such as one deleted and created again
    at the same URI) → `404`. A cursor whose member has since been deleted still works: the page
    starts after where that name would be.
  - The first page's entity tag is the container's (`"c{version}"`); other pages add a hash of the
    cursor.
- **Page size.** Set per storage (`page_size`); the default is `lws_storage.settings:page_size`,
  100. Touchstone's multi-page tests need a page size below 5 on the test storage.
- **Authorization filtering (§6.5).** Listings come from `AccessDecisionInterface::forAgent()`.
  1. The PDP pre-computes the agent's applicable policies once per request.
  2. It answers per item in memory.
  3. When the agent may read the whole container subtree and no constraint narrows it, the
     listing is a plain SQL page (resources joined to `file_managed` for `format` and `size`),
     and `totalItems` is a `COUNT(*)`.
  4. Otherwise the server scans in keyset order until a page is filled, or until it has examined
     `$settings['lws_storage_scan_limit']` members (1,000), or one page's worth if that is more;
     a page that stops early links `next` from the last member examined.
  5. `totalItems` counts the visible members among the first `lws_storage_scan_limit`, so it is
     exact for most containers and never more than the truth, which §7.1.1 allows. An estimate
     would tell how many members the agent cannot see.
  6. A filtered page's entity tag is a hash of what it shows (`"f…"`), and it has no
     `Last-Modified`: both would otherwise change with members the agent cannot see. Every
     listing sends `Vary: Accept, Authorization`.

### 5.7 Admin UI, permissions, commands

- **Admin UI:**
  - `/admin/config/services/lws`: settings for the base URL, prefix and stream wrapper;
  - `/admin/content/lws`: storages (a View) and a read-only resource browser. The browser is a
    View over `lws_resource` with a relationship to each resource's file, so it shows the file
    name, MIME type, size and owner. Download links use core's private-file route, which the
    download hook ([§5.3](#53-content-as-managed-files)) limits to `administer lws storages`. The
    browser calls services directly, not HTTP, so it needs no token;
  - a "Create media item" action **copies** the file into the site's default file scheme and
    creates a Media item from the copy. Publishing to the site is then an explicit editorial act:
    later LWS policy changes do not affect it, and it does not affect LWS;
  - uploads through the UI are deferred; clients do that.
- **Permissions:**

  | Permission | Allows |
  |---|---|
  | `administer lws` | Site settings |
  | `administer lws storages` | All storages |
  | `create lws storage` | Creating a storage |
  | `manage own lws storages` | Storages whose `owner` is the user |
- **Commands,** of Drupal's console, `dr` (Drush's until Drupal 12):
  - `lws:storage:create <slug> --controller=<agent-uri>…`
  - `lws:storage:list`
  - `lws:storage:delete`
  - `lws:gc`

### 5.8 Moving resources

A client moves a resource by changing the `up` link of its linkset (Moving Resources, w3c/lws-protocol
#237). Every linkset write works out which container it asks for: the `up` targets the patched
document leaves, or those a `PUT` document names (one that leaves `up` out keeps it). Relative
references are resolved against the linkset's URL; the URI is compared by its decoded segments.
The container the resource is in is no move; any other is moved to in the transaction of the rest
of the write (`StorageManager::changeLinkset()`), all or nothing:

1. **Allowed?** `lws_storage.settings:move_applies_to` names `DataResource`, `Container`, both or
   neither. A kind it leaves out → `409`, as before moves existed. Not a container URI of the same
   storage, no target, two targets, the root → `409`.
2. **Authorized,** before anything is told about the destination. `Modify` on the resource, by the
   route's access check, as for any linkset write; then, on the locked rows, `Delete` on the
   resource, `Create` on the destination as a `POST` there is judged, by its URI with the
   resource's format and types, whether it exists or not; for a container, `Delete` on every
   descendant, within `max_recursive_delete` (`422` beyond it). A refusal is a `403` (`401`
   without a token, `404` with concealment).
3. **Checked.** The destination must exist (`409`), and a container may not move into itself or
   below itself (`409`, with the draft's problem detail). The name stays unless the destination
   holds it or its twin; then it is chosen as for a taken `Slug`. A path past 2,048 characters,
   the resource's or one below it → `409`.
4. **Done.** The resource's `parent` and `name` change, and `LwsResource::preSave()` derives its
   path; the paths and hashes of its descendants are rewritten by prefix, computed in PHP. Both
   containers are touched, and a moved container's version too. Content, user metadata, creator,
   UUIDs and so the linkset URLs stay.

**Locks.** The resource's container and the resource, as every change locks them, then the
destination, then the descendants down the tree. The destination is on another branch, so an
operation that holds it and waits for one of these can hold up a move that waits for it; the
database gives up on one of the two, which runs again (`transactional()`).

**Identifiers.** URIs are derived from paths, so they are not preserved: the capability says
`"preservesIdentifier": false`, and a move answers `200` with the linkset (anchor = the new URI)
and `Content-Location` (its URL, unchanged). Where a resource was is recorded in
`lws_resource_move` (storage, former path and its hash → resource ID), deleted with the resource
or its storage. A `GET` or `HEAD` of a resource URI where nothing exists looks for the record of
that path, or of the nearest container above it where nothing exists either, and follows the
resource from there (further moves too); if it finds one the agent may read, the answer is `301`
to its URI. The access check grants such a request on that read alone (`LwsAccessCheck::MOVED_ONLY`),
so an agent who may read the resource only where it is now is redirected too, and the controller
then serves nothing but the redirect. Anyone else gets the answer of a URI where nothing ever was.

**What follows, and what does not.** Policies, grants and subscriptions name URIs, so they stay
where they are: a moved resource is governed by the policies of where it is now (Security and
Privacy Considerations, "Moving Resources Between Containers"). The type index is keyed by
resource ID and searches read paths live, so it follows. Types read from content are read again
for the moved resource, not for what a moved container holds, whose content states them of
itself as `<>` all the same (`dr lws:index:rebuild` reads them all again). A move announces
one `moved` event, of the resource, with its context before and after; `lws_notify` sends a
`Move` (`origin`, `target`) to subscribers who may read it where it is now and whose
subscriptions covered it before or cover it now, and a `Delete` of the former URI to those who
could read it only where it was.

---

## 6. Authorization module: `lws_authz`

`lws_authz` has three parts, each usable alone:

1. **Token validation at the storage** (OAuth Profile §5.2.6). Validates access tokens from the
   local AS or any trusted external AS.
2. **The embedded authorization server** (OAuth Profile §5.2.4–§5.2.5). Provides metadata, JWKS
   and token exchange, with the authentication suites as plugins.
3. **Policy.** Provides the PDP, the policy store, the access request and access grant services
   (lws10-access), and the UI.

### 6.1 Token validation at the storage (OAuth Profile §5.2.6)

`AccessTokenValidator` performs these checks, rejecting on any failure:

1. **Structure.** The token is a compact JWS. The header has `typ` = `at+jwt` or
   `application/at+jwt` (RFC 9068 §4) and
   `alg` from an allow-list (ES256, ES384, EdDSA; RS256 and PS256 once `lws-client` verifies RSA,
   by A5). `none` and `HS*` are never accepted, and neither is a `crit` header.
2. **Issuer.** `iss` must be the storage's configured AS: `local`, or a `lws_trusted_as` config
   entity.
3. **Signature.** Verified with a key from that AS's `jwks_uri`. The metadata document is fetched
   from `/.well-known/lws-configuration`, with RFC 8414 path insertion if the issuer has a path.
   Pinned JWKS are also supported, for air-gapped setups and for Touchstone's
   `HarnessIssuedTokens`.
   - Keys are cached in a `cache.lws` bin.
   - An unknown `kid` triggers one refetch, rate-limited by flood control (key rotation, as
     OAuth Profile §5.2.6.2 requires).
4. **Audience.** `aud`, a string or an array of strings, must **include** the realm URI of the
   target (OAuth Profile, Token Validation, since 15 December 2026): the URI of the storage that
   contains it, which the `401`'s `realm` names, with or without its trailing slash. Until the
   drafts of 19 October 2026 it had to be that URI alone. This site's server issues tokens with
   that one value, as the OAuth Profile's Security Considerations advise (Token Security), and an
   external server trusted for a storage must work out the same realm from the URL a client
   requests.
5. **Time.** `exp` must be in the future; `nbf`, if present, must have passed; `iat` must not be in
   the future. Clock skew allowed: 60 s, configurable.
6. **Required claims.** `sub` (a URI), `client_id` (a URI) and `jti` must be present
   (OAuth Profile §5.2.5.2).

The result is a `RequestingAgent(sub, client_id, iss, jti)`. Failures map to `error="invalid_token"`
(bad signature, expired, wrong audience) or `invalid_request` (malformed), with an
`error_description` that leaks nothing.

**Agent ↔ Drupal user ([D4]).** By default, LWS agents are *not* Drupal users. The `LwsAccount`
is an anonymous Drupal session (uid `0`, role `anonymous`) that carries the `RequestingAgent`.
Drupal permissions play no part in LWS decisions; only the PDP does.

The optional add-on `lws_agent_users`
([§7.5](#75-lws_agent_users-lws-agents-as-drupal-users-optional-add-on)) maps agents to Drupal user
accounts through the contrib `externalauth` module. When it is enabled, the provider puts the
mapped user (uid and roles) on the `LwsAccount`. Either way:

- LWS routes are not reachable with cookies;
- the provider applies to no other route;
- so a bearer token can never act as a Drupal user outside LWS.

### 6.2 Authorization server metadata (OAuth Profile §5.2.4)

The issuer is the LWS base URL without a trailing slash. For a site at the root of its host that is
the site origin (`https://site.example`), with no path, and the metadata URL is exactly
`/.well-known/lws-configuration`, as OAuth Profile §5.2.4 states. For a site below the root
(base URL `https://host.example/site`) the issuer keeps the path, and its metadata is at
`https://host.example/.well-known/lws-configuration/site` (RFC 8414 §3.1). Drupal answers at its own
`/.well-known/lws-configuration` either way, so such a site needs the web server or a proxy to send
the RFC 8414 URL there; `hook_requirements()` fetches the metadata as a client would and checks for
this.

Until 14 October 2026 the issuer was always the origin. A site below the root then had its metadata
at the root of the host, outside the site, where another application on the same host may answer
for its own issuer; several LWS servers behind one host, each under its own path, could not work.
With the path in the issuer each has a metadata URL of its own.

```json
{
  "issuer": "https://site.example",
  "token_endpoint": "https://site.example/lws/oauth/token",
  "jwks_uri": "https://site.example/lws/oauth/jwks",
  "grant_types_supported": ["urn:ietf:params:oauth:grant-type:token-exchange"],
  "response_types_supported": ["token"],
  "token_endpoint_auth_methods_supported": ["none"],
  "claims_supported": ["sub", "iss", "client_id", "aud", "exp", "iat", "jti"],
  "subject_token_types_supported": [
    "urn:ietf:params:oauth:token-type:jwt",
    "urn:ietf:params:oauth:token-type:id_token",
    "urn:ietf:params:oauth:token-type:saml2"
  ],
  "subject_identifier_types_supported": ["https", "did:key", "did:web"]
}
```

`subject_token_types_supported` lists only the suites that are enabled.
`subject_identifier_types_supported` lists URI scheme names and `did:` methods, as the OAuth
Profile has spelled them since 3 December 2026 (#312): `"https"`, which every authorization server
MUST support and list, comes first whatever suites are enabled, then the types the enabled suites
accept ([§12](#12-spec-interpretation-decisions) row 29). The metadata is also served at
`/.well-known/oauth-authorization-server`, for generic OAuth clients.

### 6.3 Token exchange (OAuth Profile §5.2.5)

`POST /lws/oauth/token` takes `application/x-www-form-urlencoded`, with no client authentication
(public clients; the client is identified by the credential). It runs these steps, stopping at the
first error:

1. Check that `grant_type` is `urn:ietf:params:oauth:grant-type:token-exchange`. Otherwise →
   `unsupported_grant_type`.
2. Check that `resource`, `subject_token` and `subject_token_type` are present (`resource` is
   required by OAuth Profile §5.2.5.1; the other two by RFC 8693). Otherwise → `invalid_request`.
3. Work out the realm of `resource` (OAuth Profile §5.2.5.1, since 15 December 2026): the URL
   requested, whose `401` named the realm. It must be a URL of a storage of this site that trusts
   this authorization server, where the storage serves something or could, its query allowed
   (RFC 8707); the realm is the storage, whose URI the `401`'s `realm` gave. The storage URI
   itself, with or without its slash, which clients of the earlier drafts send as they found it
   in the `401`'s `lws#storage` link, is such a URL. A fragment, a malformed path, a place where
   nothing can be (which a request gets a `404` for, not a `401`), another site's or storage's URL,
   or a storage that trusts another server → `invalid_target`. An `audience`, if given, must be
   the realm URI.
4. Select the authentication suite plugin by `subject_token_type`. A disabled or unknown type →
   `invalid_request`.
5. The suite validates the credential ([§6.4](#64-authentication-suites)) and returns a
   `ValidatedCredential(subject, issuer, client, audience, expiresAt)`. Failure →
   `invalid_request` (RFC 8693 §2.2.2).
6. Check that the audience contains this AS's issuer, if the suite requires it (SSI-CID: always;
   OpenID: by default, per trusted issuer). See [§12](#12-spec-interpretation-decisions).
7. Mint an RFC 9068 access token:
   - header `typ: at+jwt`, `alg: ES256` and `kid`;
   - claims `iss`, `sub` and `client_id`;
   - `aud` = the realm URI, the storage URI as the `401` names it, a single string;
   - `iat`, and a UUIDv4 `jti`;
   - `exp` = now + `min(300 s, credential exp − now)`.
8. Respond `200` with `{access_token, issued_token_type:
   "urn:ietf:params:oauth:token-type:access_token", token_type: "Bearer", expires_in}`, plus
   `Cache-Control: no-store`. Errors are RFC 6749 §5.2 JSON, also `no-store`.

**Abuse controls.** Requests are rate-limited per IP and per subject through Drupal's flood
service. Request size is capped. `subject_token` is never logged; failures log only a hash prefix
of the token (Privacy Considerations).

**Signing keys.**

- **Storage.** ES256 (P-256). The private keys are PEM files under a directory set in
  `settings.php` (`$settings['lws_authz_key_directory']`), outside the web root and the database.
  The Key module can supply them instead, if it is installed.
- **Key ids.** `kid` is the RFC 7638 thumbprint.
- **Rotation.** `dr lws:key:rotate` adds a key and makes it active. The JWKS keeps publishing
  retired keys for at least the maximum token lifetime plus clock skew.

### 6.4 Authentication suites

A plugin type, `LwsAuthenticationSuite`, uses a PHP attribute. A suite is one class:

```php
#[LwsAuthenticationSuite(
  id: 'ssi_cid',
  label: new TranslatableMarkup('Self-signed controlled identifier'),
  token_type: 'urn:ietf:params:oauth:token-type:jwt',
)]
final class SsiCidSuite extends AuthenticationSuiteBase {
  public function validate(string $subjectToken, TokenExchangeContext $context): ValidatedCredential;
}
```

| Suite | Token type | Validation |
|---|---|---|
| **SSI-CID** (first) | `…:token-type:jwt` | `alg` must not be `none`. `sub` = `iss` = `client_id`. `aud` includes this AS. `exp` and `iat` required. `kid` selects a verification method of the subject's controlled identifier document, through its `authentication` relationship (CID 1.0 §3.3); it must be controlled by the subject, and be `JsonWebKey` or `Multikey`. Signature per RFC 7515 §5.2. Subjects: `https:` (dereferenced; `id` must equal `sub`), `did:key` (resolved locally) and `did:web` (over HTTPS) |
| **OpenID Connect** | `…:token-type:id_token` | `alg` must not be `none`. Identifiers: `sub` → subject, `iss` → issuer, `azp` → client. `aud` must include `azp` (#315) and, unless a configured provider waives it, this AS. Trust is pre-configured per issuer (`lws_trusted_issuer`) **or** discovered: dereference `sub` as a CID document, require a `service` with `type` `https://www.w3.org/ns/lws#OpenIdProvider` and `serviceEndpoint` equal to `iss`, then run OIDC discovery to get `jwks_uri`. Then OIDC Core §3.1.3.7 validation |
| **SAML 2.0** (later, a module of its own) | `…:token-type:saml2` | Trust is out-of-band only (`lws_trusted_issuer` with IdP certificates). Exactly one assertion, with one enveloped signature over it (defends against signature wrapping). `NameID` → subject, `Issuer` → issuer, `SubjectConfirmationData/@Recipient` → client, `Audience` must include this AS. `NotBefore`/`NotOnOrAfter` checked |

**Outbound fetches** (CID documents, OIDC discovery, JWKS) go through `lws.outbound_http`. It is
Drupal's Guzzle client with an SSRF guard:

- HTTPS only, except for a dev allow-list;
- private, loopback and link-local addresses refused after DNS resolution;
- cURL pinned to the checked addresses (`CURLOPT_RESOLVE`), on a fresh connection that is never
  reused, so neither DNS rebinding nor a kept-alive connection can bypass the check;
- at most 3 redirects, followed by hand and each re-checked;
- 256 KiB body cap and 5 s timeout.

Callers cache what they fetch: discovered keys for an hour, failures for a minute.

**Config entities:**

- `lws_trusted_issuer`: an OpenID Provider (issuer URL, optional pinned JWKS,
  `require_as_audience`, `verify_subject`). The SAML module will bring its own, for entity IDs
  and certificates;
- `lws_trusted_as`: an external authorization server for a storage (issuer, optional pinned JWKS).

Being config, both deploy across environments.

### 6.5 Policy model and the PDP

The core defines no ACL language for storages. The only policy vocabulary the LWS specifications
define is the ODRL-based **access profile** of lws10-odrl-profile (core §10.3 until 3 December
2026), a valid ODRL profile since 15 December 2026 (#324). **[D5]** The PDP uses that profile as
*its own* policy model: the unit it enforces is the profile's **permission** (§4.4), so each
permission of the Agreements of an access grant (lws10-access) maps 1:1 to stored policy, with no
translation layer. Until 15 December the unit was the `AccessPolicy` object, which a permission
replaced (R6).

**`lws_policy`** is a content entity, one row per permission.

| Field | Notes |
|---|---|
| `storage` | |
| `source` | `controller` (a storage controller, implicit), `admin` (created in the Drupal UI) or `grant:{id}` (created by an access grant; deleted with it) |
| `actions` | Subset of `read`, `modify`, `create`, `delete` |
| `assignee` | Agent URI, or `http://xmlns.com/foaf/0.1/Agent` for the public, the ODRL PartyCollection of all agents. Optionally `http://www.w3.org/ns/auth/acl#AuthenticatedAgent` (extension, [§12](#12-spec-interpretation-decisions)). With `lws_agent_users`, also a Drupal role, as `https://site.example/lws/roles/{role}` ([§7.5](#75-lws_agent_users-lws-agents-as-drupal-users-optional-add-on)) |
| `targets` | JSON list of targets (§8), at least one ([§12](#12-spec-interpretation-decisions)): the URI of a single container or data resource, which it applies to alone, or `{type: AssetCollection, source, refinement?}` for a container and everything in it at any depth [D6], refined by `format` and `type` (§10). Until R6, `target_type` (`lws#StorageResource`, `lws#Container` or `lws#DataResource`) and `target_values`, URIs that each covered what was below them; update 11006 rewrote them |
| `constraints` | JSON list of `{leftOperand, operator, rightOperand}` (§9), right operands in their JSON-LD form |
| `not_after` | Derived from `dateTime` `lteq`/`lt`. Lets cron purge expired policies; evaluation never relies on it. A big integer: it may lie past 2038 |

A permission's `assigner` is kept in its grant's document, not in the policy: an administrator's
policies have none.

**Evaluation** (`PolicyEvaluator::permits`, through `PolicyAccessDecision::decide`):

```
decide(agent, action, resource):
  user = mappedUser(agent)                                -- NULL unless lws_agent_users is enabled
  if user and user.isBlocked():                           → DENY     (agent kill switch)
  if agent.subject ∈ storage.controllers:                 → PERMIT   (storage controller)
  if user and user.hasPermission('bypass lws access policy'): → PERMIT
  assignees = {agent.subject, foaf:Agent}
              ∪ {acl:AuthenticatedAgent if agent.isAuthenticated()}
              ∪ roleUris(user)                            -- empty without lws_agent_users
  for each permission p in storage where action ∈ p.actions and p.assignee ∈ assignees:
    if no target of p covers the resource: continue
    if all constraints hold for (agent, resource, now):   → PERMIT
  → DENY

covers(t, resource):
  if t.uri == resource.uri:                       return refinements(t) hold   -- §8.1, §8.2
  if t is an AssetCollection and t.uri ∈ resource.ancestorUris:                -- [D6]
                                                  return refinements(t) hold
  return false
```

`create` is evaluated against the **target container** (§5): a single container lets resources be
created directly in it, the asset collection of a container in it or any container below it. The
refinements of a collection are evaluated against the **resource being created**, whose type and
format come from the request's `Link` and `Content-Type` headers. Until R6 a target type was
checked against the container; a `type` refinement on `lws#Container` now lets only containers be
created.

**Constraints** (lws10-odrl-profile §9) and **refinements** (§10). All of them must hold. Every
left operand must be supported, and unknown operands or operators fail closed. A constraint applies
to the request, a refinement to each member of an asset collection, the container too. The parser
refuses `format` and `type` as constraints and `client`, `purpose` and `dateTime` as refinements;
the policies stored before R6 may still have `format` and `type` constraints, which hold as
refinements of every target would (update 11006 kept them, so that they permit what they did).

| `leftOperand` | Of | Value compared | Right operand | Operators |
|---|---|---|---|---|
| `client` | constraint | Token `client_id` | a string, or a node object | `eq`, `neq`, `isAnyOf`, `isNoneOf` |
| `purpose` | constraint | **No request-time source in the core** → fail closed, unless a site configures a source, such as a token claim | a node object | `eq`, `isAnyOf` [D7] |
| `dateTime` | constraint | Request time | a value object of type `xsd:dateTime`, with a time zone | `eq`, `lt`, `lteq`, `gt`, `gteq` |
| `format` | refinement | Resource media type; for `create`, the request `Content-Type` | a string | `eq`, `neq`, `isAnyOf`, `isNoneOf` |
| `type` | refinement | The resource's types: the LWS class plus user `rel="type"` | a node object | `eq` (contains), `isAnyOf`, `isAllOf`, `isNoneOf` |

A modification must satisfy a collection's refinements both before and after. A linkset write
could change any type but the LWS class, so for it `eq`, `isAnyOf` and `isAllOf` hold only by the
LWS class, which no write changes, and `isNoneOf` does not hold (fail closed).

**Performance.** `forAgent()` loads the agent's candidate policies for a storage once per request,
indexed by target URI. Each `decide()` is then a lookup of the resource URI and its ancestors (at
most `depth + 1` hash lookups) plus the constraint checks. Nothing is cached across requests, so
revocation takes effect immediately. A listing reads a container's members without a check each
when a permission's asset collection covers the container without refinements and its
constraints hold (`readsSubtree()`); a search looks only where the agent's targets are, and
anywhere when one is the root container's collection (`readableTargets()`).

**Drupal UI.** A storage's `owner` (a Drupal user) and administrators manage policies
under `/admin/content/lws/{storage}/access`:

- a "Share" form (agent URI, actions, target URIs, kind, expiry, client): a URI that ends in a
  slash, a container's, is its asset collection, others a single resource, and a kind other than
  "containers and data resources" a `type` refinement (`Permission::document()`), as the
  command `lws:policy:add` does;
- a list of active grants and pending access requests, with Approve and Deny buttons. Approve
  creates an access grant.

### 6.6 Access requests and grants (lws10-access)

The two services are LWS containers, rendered with the same container and pagination code as
storage listings.

| Endpoint | Who | Behaviour |
|---|---|---|
| `POST access/requests/` | Any authenticated agent | Validates JSON-LD in the LWS profile (or `application/lws+json`, `application/json`): the `@context` includes `https://www.w3.org/ns/lws/v1` and, for the policies of the ODRL profile, `https://www.w3.org/ns/lws/odrl/v1` (lws10-odrl-profile §11; both are added when there is none); `type` ∋ `AccessRequest`; `storage` = this storage; `access` is a non-empty list of valid ODRL `Request`s of the profile (§4): a `profile` that includes `https://www.w3.org/TR/lws10-odrl-profile/`, a `uid` that is a URI if any, one or more permissions, and no prohibition, obligation, duty, or action, party, target or constraint for all its rules; every permission's `assignee` = the requesting agent (lws10-odrl-profile §13). `201` + `Location`. Rate-limited and size-capped |
| `GET access/requests/[{id}]` | Controllers; the requester for their own | Listing or document (lws10-access §10) |
| `DELETE access/requests/{id}` | Requester or controller | Cancels the request |
| `POST access/grants/` | **Storage controllers only** (`Control`) | Validates the same way (`type` ∋ `AccessGrant`; each policy an `Agreement`, whose permissions each name their `assigner`, §7). Creates one `lws_policy` per permission in the same transaction. `201` + `Location` |
| `GET access/grants/[{id}]` | Controllers; assignees for their own. A client-constrained grant is hidden from other clients (lws10-odrl-profile §14) | Listing or document |
| `DELETE access/grants/{id}` | Controllers | Revokes the grant: deletes it and its policies atomically. Takes effect on the next request |

Stored documents gain an `id`, and each policy without a `uid` one of the document's: `{id}#policy`,
or `{id}#policy-1` and so on when there are several (ODRL requires a `uid` of every policy; a
client cannot know the document's URI before it is made). Approving a request on the access page
(`AccessRecords::approve()`) grants what it asks: each `Request` becomes an `Agreement` with a
`uid` of the grant, and each permission's `assigner` is the one the request names if it controls
the storage, or else the storage's first controller, or the storage URI when it has none
([§12](#12-spec-interpretation-decisions) row 38). Documents in the form of the drafts before 15
December 2026, with `AccessPolicy` items, are refused (`422`, with a hint); update 11006 rewrote
those stored ([§10](#re-baselines), R6).

Notifications (lws10-access §8, SHOULD) are sent when `lws_notify` is enabled (S6):

- a `Create` activity for a new access request or grant, and a `Delete` when one is cancelled,
  answered or revoked, delivered to the `inbox` it names;
- a grant made by approving a request is also announced to the request's inbox, in the same
  notification as the request's `Delete`.

Controllers learn of new requests on the access page: topics are resources of the storage, so no
subscription covers the requests service.

The section is marked "needs to align" in the core, so the payload is the core notification data
model.

### 6.7 Protected resource metadata and the 401 challenge

Since the drafts of 19 October 2026 a client finds the authorization server through OAuth 2.0
Protected Resource Metadata (RFC 9728), as the LWS OAuth Profile's Authorization Server Discovery describes.

- **The challenge.** Every `401` in the LWS URL space carries
  `WWW-Authenticate: Bearer realm="<storage URI>", resource_metadata="<URL>"` and the
  `lws#storage` link (OAuth Profile §5.2.1; core §6.1.2 for the link). Since 15 December 2026 the
  `realm` is required: the realm URI of the URL requested, which is the storage's, whose URI the
  audience of a token for it includes. The client sends the URL it requested as the token
  request's `resource`, and checks that the token's `aud` includes the realm
  ([§6.3](#63-token-exchange-oauth-profile-525)); before, it sent the URI of the `lws#storage`
  link, which the token endpoint still takes.
  The metadata URL is that of the metadata **of the URL the client requested**: the origin of the base URL,
  `/.well-known/oauth-protected-resource`, the base URL's path, the path Drupal received (raw,
  still percent-encoded) and the query as sent (RFC 9728 §3.1). `LwsExceptionSubscriber` is the
  only place a challenge is made: `BearerChallenge::unauthorized()` formats it, and
  `LwsUrlGenerator::requestUri()` and `resourceMetadataUri()` build the URL. A rejected token adds
  `error` and `error_description`. A storage without an authorization server still answers `503`:
  there is no metadata to point to.
- **Earlier drafts.** `as_uri` (the issuer) follows `realm` and `resource_metadata` while
  `lws_authz.settings:legacy_challenge` is on, the default; update 11005 turns it on for existing
  sites. The drafts let a challenge carry other parameters, and clients of the drafts of 5 October
  2026 look for it, with the `realm` they had too, of the same value (until R6 it followed only
  with `as_uri`). `lws_authz` records the setting on the `Authentication` outcome, so `lws` never
  reads `lws_authz`'s configuration.
- **The document.** `GET` and `HEAD /.well-known/oauth-protected-resource{path}[?query]` answer
  `200` with `application/json`:

  ```json
  {
    "resource": "https://site.example/lws/alice/root/notes/",
    "authorization_servers": ["https://site.example"],
    "bearer_methods_supported": ["header"]
  }
  ```

  - `resource` is the base URL, then what follows the well-known segment, then the query:
    character for character the URL requested, since a client discards metadata whose `resource`
    is not identical to it (RFC 9728 §3.3). Nothing is decoded or normalised.
  - `authorization_servers` holds the issuer of the storage's one authorization server
    (`AuthorizationServers::forStorage()`), which the LWS OAuth Profile makes REQUIRED.
  - There are no DPoP members (Q6), and no `resource_name`: a storage's label is published
    nowhere else.
- **Nothing revealed, no token needed.** The path is parsed as the request for the resource
  would be, and only the storage it names counts: the document is the same for every URL of a
  storage, of a resource that exists or not, readable or not, apart from `resource`, which only
  repeats the request. Nothing stored is looked up. A path that names no storage, a storage
  without an authorization server, or a place where nothing can be (an unknown or malformed path)
  gets `404` problem details. `lws_bearer` claims these requests and leaves them anonymous, so no
  `Authorization` header, stale, invalid or of another scheme, can have another provider refuse
  them.
- **Caching and CORS.** `Cache-Control: public, max-age=300`, as for the AS metadata; the route is
  `no_cache`, so the page cache never keeps it. Any origin may read it, preflight included.
- **Sites below the root.** For the base URL `https://host.example/site`, the metadata of
  `https://host.example/site/lws/alice/root/` is at
  `https://host.example/.well-known/oauth-protected-resource/site/lws/alice/root/`, outside the
  site. The web server or a proxy must send `/.well-known/oauth-protected-resource/site/…` to the
  site's own `/.well-known/oauth-protected-resource/…`, as it sends the AS metadata
  ([§6.2](#62-authorization-server-metadata-oauth-profile-524)). The status report
  (`lws_storage`) fetches the metadata of the first storage as a client would, and says where to
  send it when it does not arrive.

---

## 7. Optional modules

These come after the two core modules ([§10](#10-implementation-plan), steps S6–S8, I1 and U1). They
are described briefly here; each gets its own design note when it starts.

### 7.1 `lws_notify`: notifications (§10) and the webhook suite

- **Discovery.** `NotificationService` at `{s}/notifications/`, with `subscriptionType:
  ["WebhookSubscription"]` and the webhook suite's URI in `conformsTo` (§5.1.5, since R7).
- **Subscriptions.** `POST` (JSON-LD in the LWS profile, or `application/lws+json`: `type`, `topic[]`, `inbox`, `expires`) → `201`
  with `Location` and `{type, subscription, expires}`.
  - The subscriber must be able to read every topic (§10.3.3), through its client.
  - Topics are resources of the storage; the storage URI stands for its root container.
  - A subscription is stored as an `lws_subscription` entity, with the subscriber's agent and
    client.
  - `GET` lists the caller's live subscriptions as an LWS container; `GET`/`DELETE` act on one,
    for its agent or a controller.
- **Delivery.**
  1. `LwsResourceEvent`s become `Create`, `Update`, `Delete` or `Move` activities (§10.2.3); a
     subscriber who could read a moved resource only where it was gets a `Delete` of its former
     URI ([§5.8](#58-moving-resources)).
  2. Each subscription that covers the resource is checked against the PDP **when the change is
     made**, for the subscriber's agent and client (§10.3.3). A queued retry checks again.
  3. A request's activities are batched, one notification per subscription or inbox, and
     delivered after the response is sent. Later retries, and what does not fit the time budget,
     go through the Queue API, on cron.
  4. The `POST` to the inbox carries `Content-Digest: sha-256` (RFC 9530) and an RFC 9421
     signature over `@method @scheme @authority @path content-type content-digest`, with
     `created`, `keyid = {s}#{kid}` and `alg`.
  5. `5xx`, `429` and no answer are retried with backoff; other answers fail at once. Repeated
     failure deactivates the subscription, and `410 Gone` does at once.
- **Signing key.** The site's P-256 key, kept like the authorization server's, published in every
  storage description as a `verificationMethod` (`JsonWebKey`) referenced from `authentication`.
- **Privacy.** `actor` is omitted unless configured (Privacy §16.1). The SSRF guard applies to
  inbox URLs, when subscribing and at every delivery.

### 7.2 `lws_index`: type index and type search

- **`GET types/index`** returns a paginated `TypeIndex` of the distinct types of the resources the
  agent can read.
- **`QUERY types/search`** (RFC 10008) takes `application/lws-query+json`, a conjunctive normal
  form over `type` and the descriptive relations the site lets searches filter on, and answers a
  paginated `ContainerPage`. Errors are `400`, `415` (with `Accept-Query`), `406`, `422` and, for
  a page link that is not one, `404`. `OPTIONS` returns `Allow: GET, HEAD, QUERY, OPTIONS` and
  `Accept-Query`; `GET` serves only the pages of results.
- **Storage.** A derived table, `lws_index_link(resource_id, storage_id, rel, href, hash)`, kept
  by entity hooks in the transaction that changes the resource. The index spec allows it to lag;
  this one does not. Results are always filtered live through `forAgent()`, and narrowed to where
  the agent may read anything (`readableTargets()`).
- **Risk checked first.** `QUERY` survives Apache, Symfony 7.4 (which counts it as safe) and
  Drupal's method matching.

### 7.3 `lws_identity`: Drupal users as LWS agents

This makes Drupal a *complete* LWS stack, as the Keycloak `lws-authn` extension does for Keycloak.

- **Agent URI.** Every Drupal user can have one: `https://site.example/lws/agents/{uuid}`. It serves
  a CID 1.0 controlled identifier document (JSON-LD).
- **OpenID.** If an OpenID provider runs on the site (for example `simple_oauth` with OpenID
  Connect), the document lists it as a `…lws#OpenIdProvider` service.
- **Self-signed keys.** Users can register public keys as `authentication` verification methods,
  for SSI-CID.
- **Provisioning.** Optionally, a storage is created for each new user, with that user's agent URI
  as controller. With `lws_agent_users` enabled, that URI is also linked to the user in the
  authmap, so tokens for it act as that user.

Built in step I1 ([§10](#10-implementation-plan)), with two changes: the OpenID Providers are a
list the site configures, as Drupal is not one, and there is no authmap link: `lws_agent_users`
(U1) maps these agents to their users without one.

### 7.4 `lws_projection`: Drupal content as LWS resources

Exposes selected Drupal entity bundles as **read-only** LWS storages, so that nodes, media and
taxonomy appear as data resources: JSON from core's serializer, as an anonymous visitor may see
them. A projection (a config entity) names a storage and the bundles it holds, each optionally with
a type URI; its storage has a container per entity type and bundle,
`root/{entity type}/{bundle}/`, and in it a resource per entity, named after its ID.

Built in step S8 ([§10](#10-implementation-plan)), with one change: the content is materialized in
an ordinary storage, kept up to date, rather than served from a second `ResourceBackend`.

### 7.5 `lws_agent_users`: LWS agents as Drupal users (optional add-on)

**[D15]** This add-on maps external LWS agents to Drupal user accounts, through the authmap of the
contrib `externalauth` module. It is off by default, and nothing in the core modules depends on it.
It is the inverse of `lws_identity`, which gives Drupal users agent URIs.

- **Mapping.** After a token validates, the provider looks up the authmap (provider `lws`) for the
  token's `sub`.
  - The authmap's `authname` column holds 128 characters, and agent URIs can be longer. The
    authname is therefore `sha256:` plus the hex digest of the agent URI, and the full URI is kept
    in a user field, `lws_agent_uri`.
  - The authmap's primary key is (uid, provider), so each Drupal user maps to at most one agent.
    That fits provisioned accounts. A local user with several agent identities picks one; this is
    a known limitation.
- **Provisioning modes** (config):

  | Mode | Behaviour |
  |---|---|
  | `link_only` (default) | Only agents linked to an account map to a user. An administrator links them on the user edit form, or `lws_identity` links local users automatically. Every other agent stays uid `0` |
  | `provision` | The first valid token from an agent creates an account through `externalauth`: no password, no email, a username derived from the hash, and default roles from config. Can be limited to listed issuers or subject patterns |

- **What it enables:**
  - *Roles as policy assignees.* A policy's `assignee` can be
    `https://site.example/lws/roles/{role}`, and the PDP matches it when the mapped user has that
    role. Sharing with "Editors" then follows Drupal role membership.
  - *A kill switch.* Blocking the user in Drupal denies that agent everywhere (`403`), without
    touching any grant.
  - *A bypass permission.* `bypass lws access policy` gives storage-controller rights on every
    storage, for support staff. Like `bypass node access`, it is marked restricted.
  - *Attribution.* File entities (`uid`) and the audit log carry the user, so Drupal's user and file
    admin screens show who wrote what. Hooks and ECA models can react to LWS events with a real
    user.
  - *Groups, later.* The same pattern extends to Group module memberships as assignees
    (`…/lws/groups/{id}`).
- **Guardrails:**
  - The mapped user is set only on LWS routes (`_auth` is unchanged). A token never yields a
    Drupal session and never reaches another route.
  - Drupal permissions never grant LWS access, except through the restricted bypass permission and
    role assignees in explicit policies.
  - Provisioned accounts cannot log in interactively.
  - Role URIs are identifiers only. Dereferencing one gives `404`, so membership is not disclosed.
  - **Privacy.** Accounts store an agent URI and a last-seen time. With pairwise (pseudonymous)
    subject identifiers, each pseudonym becomes its own account. A cron job cancels provisioned
    accounts unseen for a configurable period, using the "reassign content to Anonymous" method.

---

## 8. Cross-cutting concerns

### 8.1 Headers

`LwsResponseBuilder` is the only place that builds `Link` headers. It uses the PHP client's
`LinkHeader` formatter. Every `GET` and `HEAD` response on a Storage Resource carries:

| Header | When |
|---|---|
| `Link … rel="https://www.w3.org/ns/lws#storage"` | Always (§5.1.2), including linksets, service containers and the description itself |
| `Link … rel="up"` | Any non-root resource (§6.2) |
| `Link … rel="linkset"; type="application/linkset+json"` | Any resource |
| `Link … rel="type"` | The LWS class, plus each user type |
| `Link … rel="describedby"; type="text/turtle"` | Any resource: its auxiliary description (§8.1.1, R5) |
| `Link` for every other link of the linkset | The links clients set, those about other contexts with `anchor` (§9.2, R5); target attributes as parameters, `title*` and other `*` names as RFC 8187 ext-values, and what a header cannot carry left out |
| `ETag` | Always (§9.2) |

### 8.2 CORS

Browser clients need CORS on every LWS route, the token endpoint, the AS metadata and protected
resource metadata. `lws` handles CORS for its own paths with a response subscriber and the
`OPTIONS` routes:

- methods: `GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS, QUERY`;
- allowed headers include `Authorization`, `Content-Type`, `If-Match`, `If-None-Match`,
  `If-Modified-Since`, `If-Unmodified-Since`, `Link`, `Slug`, `Prefer`, `Depth`, `Range`;
- exposed headers: `Link`, `Location`, `Content-Location`, `ETag`, `Last-Modified`,
  `WWW-Authenticate`, `Allow`, `Accept-Patch`, `Accept-Query`, `Content-Range`,
  `Preference-Applied`, `Vary`;
- no credentials (cookies are never used).

Core's site-wide `cors.config` can stay off.

### 8.3 Caching

- **Drupal caches.** The page cache is bypassed as in [§5.4](#54-request-pipeline). Responses are
  plain Symfony responses, not `CacheableResponseInterface`, so the dynamic page cache ignores
  them.
- **HTTP caches.** A public resource gets `Cache-Control: public, no-cache` with validators.
  Everything else gets `private`. `Vary: Accept, Authorization, Origin` where relevant.
- **Every LWS response sets `Cache-Control` explicitly.** For a plain response whose
  `Cache-Control` is Symfony's default (`no-cache, private`), core's `FinishResponseSubscriber`
  removes `ETag`, `Last-Modified` and `Vary`, and LWS requires ETags. Symfony sorts directives, so
  `private, no-cache` counts as the default too; the skeleton uses
  `private, no-cache, max-age=0`.
- **Internal caches.** JWKS, AS metadata, CID documents and OIDC discovery are cached in the
  `cache.lws` bin.

### 8.4 Security

| Threat | Mitigation |
|---|---|
| **Stored XSS from user content served on the Drupal origin.** An uploaded HTML or SVG file opened in a browser would run with access to admin sessions | Data resources are always sent with `Content-Security-Policy: sandbox` and `X-Content-Type-Options: nosniff`. **[D8]** We recommend serving LWS from a **separate, cookie-less hostname** (`storage.site.example`) that maps to the same Drupal: set `lws.settings:base_url` and allow the host in `trusted_host_patterns`. `hook_requirements()` warns when LWS shares the admin origin |
| CSRF through cookies | LWS routes accept no cookie authentication (`_auth: ['lws_bearer']` only), and bearer tokens are not ambient |
| Host-header injection into storage URIs, `resource_metadata`, `aud` or `Location` | Canonical URIs come from config only. The `trusted_host_patterns` setting is required |
| Token theft and replay | Tokens last ≤300 s and are bound to one audience. Tokens are never logged (hash prefixes only). `Cache-Control: no-store` on token responses. DPoP is a later step ([§14](#14-open-questions)) |
| JOSE pitfalls | `alg` allow-list per key type. `none` and `HS*` are rejected. The key type must match `alg`. `typ` is checked. The `kid` must belong to the expected issuer or subject |
| SSRF through `sub`, `iss`, `jwks_uri` and inbox URLs | `lws.outbound_http` guard ([§6.4](#64-authentication-suites)) |
| Resource exhaustion | Quotas (`507`), upload caps, recursive-delete limit (`lws_storage.settings:max_recursive_delete`, which bounds the move of a container too; above it → `422` with a problem detail), page-size cap, flood control on the token endpoint, access-request service and subscriptions. Since S5: bodies are refused by their `Content-Length` before they are read (`413`, or `507` when the quota cannot hold them), small bodies (linksets, patches, access documents) are read no further than their limit, a recursive delete counts before it loads or locks anything, a filtered listing examines a bounded number of members, a patch has at most 1,000 operations and 32 `copy`s, and a patched document may not grow past its limit, user types are at most 32 URIs of at most 2,048 bytes, and paths at most 2,048 characters |
| Bypassing LWS policy through core's private-file route (`/system/files/…`) or image styles | `hook_file_download()` returns `-1` for every LWS file to users without `administer lws storages` ([§5.3](#53-content-as-managed-files)). Administrators get it as an attachment, with `CSP: sandbox` (S5) |
| Information disclosure | Listings filtered per agent (§6.5). Optional `404` concealment. Problem details never echo token contents. Grants and requests visible only to the parties involved (lws10-access §10). A former URI redirects only an agent who may read the moved resource, and a move is told to a subscriber who may not read it where it is now as a `Delete` ([§5.8](#58-moving-resources)) |
| Moves widening or narrowing access | A move needs `Delete` on the resource and all it holds and `Create` in the destination, so it reaches no further than a delete and a create would. Policies are not moved: the destination's apply. The capability is described only for what `move_applies_to` names, and moving can be turned off |
| Path traversal and name tricks | Content file URIs are made of UUIDs. Names are segment-validated: no `/`, `.` or `..`, no control characters, case-sensitive. Names made from `Slug` are ASCII (`[A-Za-z0-9._~-]`), so there is nothing to normalise; only `createContainer()` (Drush, tests) takes others, as given. A name and its twin with or without the slash (`notes`, `notes/`) are never both taken, and policy targets match exactly. Paths are at most 2,048 characters (`400` beyond) |

### 8.5 Logging and audit

Every write logs to the `lws` logger channel: storage, resource UUID, action, agent, client, `jti`
and outcome. It never logs credentials or content. Access-grant creation and revocation also go to
watchdog at `notice` level.

---

## 9. Libraries and the PHP LWS client

**[D9]** Reuse `ebremer/lws-client` at **runtime**, for protocol primitives only, behind thin
adapters in `lws`. It has no Composer runtime dependencies (ext-curl, json, openssl and sodium
only), and these parts work without its HTTP layer:

| Client class (`Ebremer\Lws\…`) | Used by the server for |
|---|---|
| `Vocabulary`, `MediaType`, `LinkRelation`, `ResourceType`, `ServiceType`, `TokenType`, `Prefer`, `AccessAction`, `ActivityType`, `ConstraintOperand`, `ConstraintOperator` | Constants, so client and server cannot disagree on an IRI |
| `Http\LinkHeader`, `Http\Link`, `Http\WwwAuthenticate`, `Http\Slug`, `Http\StructuredFields` | Formatting outgoing `Link`/`WWW-Authenticate`; parsing incoming `Link`/`Slug`/`Prefer`; `Signature-Input`/`Content-Digest` for webhooks |
| `Json\JsonPatch`, `Json\JsonPointer` | Parsing and validating incoming patches. **The client has no applier**; see below |
| `Auth\Jwt`, `Auth\SigningKey`, `Auth\VerificationKey` | Minting ES256 `at+jwt`, building the JWKS, verifying ES256/ES384/EdDSA signatures. The server adds all claim validation |
| `Auth\DidKey`, `Auth\ControlledIdentifierDocument`, `Model\VerificationMethod` | `did:key` resolution and CID documents (SSI-CID, `lws_identity`) |
| `Model\StorageDescription`, `ContainerPage`, `Linkset`, `Access\*` | **Tests**: parsing the server's own output (round-trip conformance) |
| `Notification\WebhookVerifier` | **Tests**: verifying our webhook signatures. Its `signatureBase()` is shared with the signer |
| `Notification\WebhookSigner` | Signing webhook deliveries (`lws_notify`) |

**Gaps to close upstream in `lws-client`.** Each would help clients as well.

1. **`JsonPatch::apply()`.** An RFC 6902 applier: atomic, with `test` semantics. *Written with S4,*
   with a new cross-language fixture, `conformance/fixtures/json-patch-apply.json` (RFC 6902
   Appendix A and edge cases), rather than the community suite.
2. **RSA verification (RS256, PS256) in `VerificationKey`.** Most OpenID providers sign with RS256
   by default, Keycloak included. Today the client verifies only ES256, ES384 and EdDSA.
3. **A `WebhookSigner`**, the counterpart of `WebhookVerifier`. *Written with S6,* and tested
   against the conformance vectors: the Ed25519 one comes out byte for byte.
4. **Publish to Packagist.** A drupal.org release can only depend on packages there. Until then,
   the site's `composer.json` uses a VCS repository. Not needed while releases are on GitHub only
   (Q8).

If you'd rather not couple the server to the client ([§14](#14-open-questions), Q4), the fallback is
`web-token/jwt-library` for JOSE and an in-house JSON Patch applier. The adapters in `lws` make
either swap local.

**Other libraries:**

- `robrichards/xmlseclibs`, for SAML XML-DSig, used with strict structural checks. Needed in step
  A5 only.
- Drupal's own Guzzle client.
- Contrib `externalauth`, for the `lws_agent_users` add-on only.
- No RDF library in 1.0.

---

## 10. Implementation plan

The work is split into steps per module, and the steps interleave. Each step ends in a reviewable
merge with passing tests; the build order is at the end of this section.

### Step 0: Foundation (`lws`)

- **Scope:**
  - `composer.json`, info files, the `lws.settings` config schema and settings form;
  - coding standards (`phpcs` with Drupal and DrupalPractice), `phpstan` (level 8,
    `phpstan-drupal`), and the DDEV setup (PHP 8.3, MariaDB and PostgreSQL, HTTPS);
  - CI on GitHub Actions, with an SQLite and MySQL matrix.
- **Code:**
  - the seams ([§3.2](#32-the-seams)) and `LwsPathProcessor` with `LwsTarget`;
  - `LwsUrlGenerator`, `ProblemResponse`, `Preconditions` (RFC 9110 §13.2.2), `PaginationCursor`;
  - the `lws.outbound_http` SSRF guard;
  - the CORS subscriber and the page-cache request policy;
  - the adapters over `ebremer/lws-client`.
- **Exit:** unit tests for the path parser (trailing slashes, percent-encoding, case),
  preconditions (the RFC 9110 matrix), cursors and the SSRF guard (DNS-rebinding cases).

**Done in the walking skeleton:**

- `composer.json` and the info file; the `lws.settings` schema (base URL and prefix), but no
  settings form yet;
- phpcs (Drupal and DrupalPractice), phpstan level 8, and a DDEV config for `ddev-drupal-contrib`;
- CI on GitHub Actions: PHP 8.3 and 8.4, latest Drupal 11, SQLite;
- the URL space ([§4.2](#42-routing-variable-depth-paths-in-drupal)): `LwsUrlParser`,
  `LwsPathProcessor`, `LwsRouteEnhancer`, `LwsRequestSubscriber`, `LwsExceptionSubscriber`;
- `LwsUrlGenerator`, `ProblemResponse`, `LwsResponse`, `LinkHeader`;
- the page-cache request policy;
- placeholder responses (`UrlSpaceController`), which S1 replaces.

Since then, S1 added the settings form and `hook_requirements()`, A1 the seams, the SSRF guard
and the CORS subscriber, S2 `Preconditions`, and S3 `PaginationCursor`. Q4 was decided for using `lws-client` directly,
with no adapters.

The MySQL, MariaDB and PostgreSQL CI followed after S7 ("After S7: the database CI", below).

### Storage module steps

**S1. Storages, the URL space and the storage description.**

- **Scope:**
  - the `lws_storage` and `lws_resource` entities, the storage schema and indexes;
  - creating a storage with its root;
  - internal routes and the `lws_target` parameter converter;
  - `GET`/`HEAD` of the storage description (CID, content negotiation, `lws#storage` link);
  - `GET`/`HEAD` of an empty root container;
  - `drush lws:storage:create`;
  - the `lws.storage_service` tag.
- **Auth:** none yet. Kernel and functional tests inject a `RequestingAgent` through a test-only
  authentication provider.
- **Spec:** §5.1, §6.1, §6.2, §7.1.
- **Exit:** functional tests show that the description validates through
  `Model\StorageDescription::parse()` and that the root listing validates through
  `ContainerPage::parse()`.

**Done.** Differences from the plan above:

- **More was built:**
  - content negotiation for descriptions and containers, with the requested profile echoed;
  - container listings with members (no pagination yet; that is S3);
  - `lws:storage:list` and `lws:storage:delete`;
  - the settings form, and status-report checks for the base URL, a shared host and the private
    file system;
  - blocked storages answering `503`.
- **Built differently:**
  - the root is the resource with no parent, not a `root` field;
  - storages are converted by a route parameter converter, and resources are looked up by the
    controller;
  - kernel tests drive requests through the HTTP kernel; there is no test-only authentication
    provider yet, because nothing checks access before A1.
- **lws-client (Q4: reuse):** the server uses its `MediaType`, `LinkRelation`, `ResourceType`,
  `ServiceType`, `Vocabulary` and `Http\LinkHeader`, replacing the module's own constants and
  formatter. Tests parse the server's responses with its `StorageDescription` and `ContainerPage`.
- **Verified:** 123 tests; and through Apache with Drush, curl and the PHP LWS client itself
  (`discoverStorage`, `getStorageDescription`, `readContainer`, `listContainer`).
- **Requirement raised to Drupal 11.3**, for `#[Hook('runtime_requirements')]` and the
  `RequirementSeverity` enum.

**S2. Data resources and containers (create, read, replace, delete).**

- **Scope:**
  - `POST` to create data resources and containers (`Slug`, initial `Link` metadata), returning
    `201`, `Location` and the link headers;
  - `GET`/`HEAD` with ranges;
  - `PUT` replace, and `DELETE` (including `Depth: infinity` and `409`);
  - content as managed files ([§5.3](#53-content-as-managed-files)): the atomic reference swap,
    usage-aware clean-up, `file.validator`, `hook_file_download()` and the garbage-collection
    queue;
  - ETags, `Last-Modified`, and conditional requests (`304`, `412`, `428` option);
  - quotas (`507`), problem details, and `OPTIONS` with `Allow`.
- **Spec:** §6.3, §9.1, §9.2, §9.3 (PUT), §9.4, §9.6.
- **Exit:** kernel tests on containment integrity under concurrent creates (two processes, same
  `Slug`); functional tests for every status code in [§5.2](#52-operations); the PHP client's
  `quickstart.php`, with auth disabled, runs green.

**Done.** Differences from the plan above:

- **More was built:**
  - a read-only linkset at `meta/{uuid}` with the server-managed `up` and `type`, because every
    create, read and listing must link one (§8.1); S4 makes it writable;
  - the `lws:gc` Drush command, which sweeps unused file entities and bytes left without one
    (older than an hour, so a write in progress is never touched);
  - `drush lws:storage:create --quota`, and used and quota bytes in `lws:storage:list`.
- **Built differently:**
  - methods a URL's shape does not allow (`PUT` on a container, `POST` on a data resource,
    `DELETE` on the root) are refused with `405` before authentication, like `OPTIONS`;
  - file URIs take a random suffix instead of the version (see [§5.3](#53-content-as-managed-files));
  - core always runs its insecure-upload check, which refuses names such as `app.js`. Content is
    validated under its stored UUID name, so that check does not apply to LWS names;
  - data resources are served with exactly their stored media type: Symfony's `prepare()` and
    PHP's `default_charset` would add `charset=UTF-8` to any `text/*` type. `BinaryFileResponse`
    also left the file's length on a `416`, which is fixed;
  - `require_if_match` is a site-wide setting for now; per-storage settings come with S5;
  - a create locks the parent first, so a create racing a recursive delete of its container
    gets `404` instead of leaving an orphan.
- **Left for later:** user `Link` metadata on create and `Prefer: set-linkset` (S4); a
  `StreamedResponse` for remote stream wrappers, which may not seek (S5); the request-size check
  against `post_max_size` in the status report (S5).
- **Exit criteria:**
  - concurrent creates: a kernel test forces the lost race (a hook takes the name between the
    check and the insert) and the create retries with the next name. Through Apache, 20
    simultaneous `POST`s with the same `Slug` all got `201` with 20 distinct names, and the
    container's version rose by exactly 20;
  - every status in [§5.2](#52-operations) that S2 covers has a kernel test: `201`, `204`, `206`,
    `304`, `400`, `401`, `403`, `404`, `405`, `409`, `412`, `413`, `415`, `416`, `422`, `428`,
    `507`;
  - `quickstart.php`, with a bearer token in place of token exchange (A2) and without `PATCH`
    (S4), runs green.
- **Touchstone,** with harness-issued tokens (see A1): containers 18/18, conditional requests
  9/9, discovery 7/7, storage authorization 17/17, data resources 16/17 (the failure is `PATCH`,
  S4), linksets 6/9 (writes, S4). Its authorization-server tests ran against the trusted
  `lws-server`, which refuses to issue tokens for other storages (A2 brings Drupal's own).
  Pagination, access grants and notifications were inapplicable.
- **Verified:** 258 tests; and through Apache with curl, the PHP LWS client and Touchstone.

**S3. Container listings, content negotiation and pagination.**

- **Scope:**
  - the container representation;
  - the equivalence of `lws+json`, `ld+json` and `json`, with `Vary`;
  - keyset pagination (`first`, `next`, `prev`);
  - the `forAgent()` filtering hook, using a stub PDP until A3;
  - `totalItems`.
- **Spec:** §6.5, §7.1, §11.1.
- **Exit:** with a page size of 5, the client's `listContainer()` walks 8 items across 2 pages;
  stale cursors give `404`.

**Done.** Differences from the plan above:

- **Built as planned:** keyset pages with `first`, `next`, `prev` and `last`; `totalItems` across
  pages; `AccessDecisionInterface::forAgent()` with `AgentAccessScopeInterface`, whose
  `readsSubtree()` lets a listing be a plain query, and `mayRead()` filters member by member
  otherwise. Until A3 only controllers read listings, so the filtered path is exercised by a test
  policy.
- **Built differently:** cursors are signed rather than versioned, so a listing that changes
  between pages keeps working; only a forged or foreign cursor is "stale" (`404`). The filtered
  path counts the visible members by scanning, and offers only `next`; the threshold for an
  approximate count waits until listings that large are filtered (A3).
- **Exit criteria:** with a page size of 5, the PHP client's `listContainer()` walked 8 members
  across 2 pages through Apache. Stale and forged cursors give `404` (kernel tests).
- **Touchstone:** pagination 4/4 with a page size of 2 (the single-page test is then
  inapplicable) and the single-page test with the default size; 83 passed in `core` overall, the
  failures being `PATCH`, linkset writes (S4) and the authorization server (A2).
- **Verified:** 267 tests.

**S4. Metadata: linksets, link headers and JSON Patch.**

- **Scope:**
  - linkset `GET`, `HEAD`, `PUT` and `PATCH` (JSON Patch on the GET document, protection of
    server-managed relations, `422`);
  - user types in `Link` headers;
  - `Prefer: set-linkset` on `PUT` and `PATCH`;
  - `PATCH` on JSON data resources (JSON Patch, plus merge patch as an option);
  - `Accept-Patch` and the `PatchSupport` capability;
  - the upstream `JsonPatch::apply()`.
- **Spec:** §8.1, §9.1 (initial metadata), §9.3.
- **Exit:** the JSON Patch fixture suite passes. Linkset round-trips go through
  `Model\Linkset::parse()`.

**Done.** Differences from the plan above:

- **Built as planned:**
  - linksets take `PUT` (`application/linkset+json`) and `PATCH` (JSON Patch on the document a
    `GET` returns), conditionally (`412`); the result must be a linkset of the resource (`422`),
    and server-managed relations (`up`, `linkset`, `lws#storage`, the pagination relations, LWS
    classes among the types) cannot change (`409`). A `PUT` may leave them out;
  - user types and other relations from a create's `Link` headers, with target attributes as
    RFC 9264 §4.2.4 says; server-managed relations and links with an `anchor` are ignored;
  - `Prefer: set-linkset` on `PUT` (replace) and `PATCH` (add), atomic with the content, answered
    with `Preference-Applied`;
  - `PATCH` on JSON resources (`application/json` and `+json`): applied to the content as it is
    once the resource is locked, all or nothing; a failed `test` or a missing location is `409`,
    content that is not JSON `422`, another patch format `415` with `Accept-Patch`;
  - `Accept-Patch` on JSON resources and linksets, and the `PatchSupport` capability;
  - user types in `Link` headers and in listings (`"type": ["DataResource", "…"]`).
- **Left out:** JSON Merge Patch (optional), and `Prefer: PreferLinkRelations` on linkset reads,
  which the plan allowed to slip.
- **Built differently:** the linkset entity tag is a digest of the document alone, the same for
  `application/linkset+json` and `application/json`, so conditional writes work whichever was read.
  There is no `links_version`.
- **Exit criteria:** the client's apply fixture (50 cases) passes in `lws-client` and again through
  HTTP `PATCH` against Drupal. Linkset round trips are parsed with `Model\Linkset::parse()`.
- **Touchstone:** data resources 17/17 and linksets 8/8 (the ninth applies only to servers without
  linkset `PUT`); `core` has 83 passed, the only failures being the authorization server's (A2).
  `quickstart.php`, with a bearer token in place of token exchange, runs green with its `PATCH`.
- **`lws-client` must be released first:** the module now needs `JsonPatch::apply()`, so CI, which
  installs `lws-client` `dev-main` from GitHub, passes only once that change is pushed.
- **Verified:** 276 tests.

**S5. Hardening and the admin UI.**

- **Scope:**
  - the admin Views (including the resource browser's file relationship), settings forms and
    permissions;
  - the browser's "Create media item" action, which copies the file;
  - `hook_requirements()`: HTTPS, private file path, `post_max_size`, key directory, well-known
    reachability, shared-origin warning;
  - the `CSP: sandbox` and `nosniff` headers;
  - recursive-delete limits;
  - a performance pass: 10,000-item containers; listing p95 under 150 ms for controllers.
- **Exit:** a security review of S1–S4, and a load-test report.

**Done.** Differences from the plan above:

- **Built:**
  - **Storage pages.** `/admin/content/lws` (a tab of *Content*, and a menu link) lists storages:
    all of them for `administer lws storages`, their own for owners with `manage own lws storages`.
    Add, edit and delete forms; tabs *Edit*, *Access*, *Resources* and *Delete*.
  - **The storage form.** The slug is fixed once the storage exists; `LwsStorage::preSave()`
    refuses a rename however it is attempted. The authorization server is a choice. The quota is
    given as a size (`10 GB`) and shown back exactly. The form sets the page size (at most 1,000)
    and whether changes need `If-Match`, which is now per storage (`require_if_match`: empty for
    the site default; update hook `lws_storage_update_11001`). A new storage gets its root
    container in `postSave()`, inside the transaction that saves it, however it is created.
  - **Deleting a storage.** One of more than 200 resources is blocked first, so it answers `503`,
    then emptied in a batch, deepest first.
  - **The *Storages* settings tab** (`lws_storage.settings`): content scheme, largest content
    (as a size), largest recursive delete, page size and `If-Match`.
  - **The resource browser.** A View, `lws_resources`, in `config/optional`, over `lws_resource`
    with a relationship to the content file (`LwsResourceViewsData`, as core relates no file base
    field). It shows path, kind, media type, size, creator and changed time, with exposed filters
    on the start of the path and the kind. Its operations come from `LwsResourceListBuilder`:
    *Download* and *Create media item*.
  - ***Create media item*** (with Media). The content is copied into the upload location of a
    media type made from a file (`File` source and its subclasses). The type is suggested by the
    content's extension, and an extension is added for the media type when the name has none.
    The item is created unpublished. The copy stays temporary, owned by the user, until the item
    is saved, as an upload through Media's own form would be.
  - **Status report:**
    - HTTPS: an error, or a warning on a loopback host;
    - largest content against `post_max_size`, and its absence;
    - content in a public file system: an error;
    - the authorization server's metadata, fetched from the issuer as clients fetch it.
  - **Headers.** `Content-Security-Policy: sandbox` on every response under the prefix that sets
    none. Core already sends `nosniff` everywhere. Administrators' downloads through
    `/system/files` are attachments, with `CSP: sandbox`.
  - **Content in streams that cannot seek** (deferred from S2). `ContentResponse` reaches a range
    by reading past the bytes before it, since `BinaryFileResponse` would send it from the start.
    A test stream wrapper that cannot seek proves it.
  - **`tests/load/`**: the load test below, to run again.
- **Security review of S1–S4.** An agent separate from the one that built them reviewed S1–S4,
  and its findings were checked against the code before they were fixed:
  1. **High: a policy on `…/notes` covered the container `…/notes/` and all in it, and the
     reverse.** `PolicyEvaluator::covers()` compared URIs without their trailing slash, and both
     names could exist. Now targets match exactly. A policy for containers alone may name one
     without its slash, as it can mean nothing else. A name is refused while its twin with or
     without the slash exists.
  2. **Medium: `Link` header injection.** A linkset type href with `>` was sent in every
     response's `Link` header, which could forge `rel="…lws#storage"` and send clients to another
     authorization server. Now:
     - hrefs must be RFC 3986 URIs, at most 2,048 bytes;
     - a resource has at most 32 types;
     - the LWS namespace, and server-managed relations, compare case-insensitively;
     - stored types are checked again before they are sent.
  3. **Medium: a recursive delete loaded and locked the whole subtree before checking the
     limit, and its `422` gave the count.** Now:
     - emptiness is one `LIMIT 1` query;
     - the count is capped at the limit plus one, and taken before anything is loaded or locked;
     - the message gives the limit only.
  4. **Medium/low: filtered listings scanned the whole container twice.** Now a page examines at
     most `lws_storage_scan_limit` members (see [§5.6](#56-container-listings-and-pagination)).
     Cursors are encrypted, as a page may now end on a hidden member.
  5. **Medium/low: bodies.**
     - A body that ended before its `Content-Length` was kept as a whole new version. Now `400`,
       and nothing is kept.
     - Limits applied only once the bytes were on disk. Now `Content-Length` is compared with the
       largest content (`413`), the quota's room (`507`) and, for `POST`, `post_max_size`
       (`413`), before anything is read. The quota's room also stops a body without a length as
       it streams.
  6. **Low: a `PUT` with a media type starting with a symbol** (`+x/y`) passed the access check
     as no change of format. The controller now accepts only types the access check reads (RFC
     6838 §4.2).
  7. **Low: one listing tag for all agents.** It also changed with members the agent cannot
     see. Filtered pages now get their own tag, have no `Last-Modified`, and send
     `Vary: Accept, Authorization`.
  8. **Low: small bodies were read whole before their size was checked.** This covered linksets,
     patches, access documents, and the content a patch applies to. Now they are read no further
     than their limit, and checked by size first. A patch has at most 1,000 operations and 32
     `copy`s, and the document is checked after each `copy`.
  9. **Low: nesting beyond the 2,048-character path column was a `500`.** It is now a `400`.

  Also from the review: a path alias whose source is under `/_lws/` could take LWS traffic. That
  is a denial of service by someone with *Create URL aliases*, not a leak, and stays a known
  limitation. Two items are unchanged:
  - the quota counts content, not metadata or the number of resources;
  - a base URL left empty follows the `Host` header, which the status report flags.

  The NFC claim of [§8.4](#84-security) was corrected: names from `Slug` are ASCII.
- **Built differently:**
  - **The storage list is an entity list builder, not a View.** Owners must see their own
    storages, and a View's access is one permission. The browser's page belongs to the module,
    and embeds the View. The page therefore exists, and says what is missing, without Views. A
    View cannot have a tab on a path with a named argument either.
  - **Cursors are encrypted, not signed.** AES-256-GCM with the container as associated data,
    and a synthetic IV (a MAC of the container and the name), so one position makes one cursor.
  - **`nosniff`, `CSP: sandbox` on data and the recursive-delete limit existed since S2.** S5
    extends the sandbox to every response, and makes the limit cheap to enforce.
- **Left out:** the `create lws storage` permission. Only administrators create storages until
  Q2 says whether users may create their own.
- **Load test.** `tests/load/` makes a storage whose container `big/` holds 10,000 data resources,
  half `text/plain`. Its controller lists `big/`; a viewer, who may read the containers and the
  text, gets filtered pages. ApacheBench, 500 requests each, against Apache with mod_php 8.3 and
  opcache, Drupal 11.4 on SQLite, in Docker Desktop on a Windows laptop, with the module on the
  container's file system. Pages hold 100 members.

  | Request | Concurrency | p50 | p95 | p99 |
  |---|---|---|---|---|
  | `OPTIONS` (the floor: no route, no token) | 1 | 10 ms | 16 ms | — |
  | Storage description (public) | 1 | 13 ms | 15 ms | 17 ms |
  | Controller: `root/` (one member) | 1 | 19 ms | 21 ms | 25 ms |
  | **Controller: `big/`, first page** | 1 | 35 ms | **40 ms** | 43 ms |
  | Controller: `big/`, second page | 1 | 36 ms | 40 ms | 50 ms |
  | Controller: `big/`, last page | 1 | 36 ms | 41 ms | 63 ms |
  | Controller: `big/`, `304` | 1 | 18 ms | 24 ms | 28 ms |
  | Controller: a data resource | 1 | 20 ms | 24 ms | 31 ms |
  | **Controller: `big/`, first page** | 4 | 55 ms | **97 ms** | 116 ms |
  | Viewer: `big/`, first page (filtered) | 1 | 125 ms | 214 ms | 421 ms |
  | Viewer: a data resource | 1 | 34 ms | 52 ms | 62 ms |
  | Viewer: `big/`, first page (filtered) | 4 | 132 ms | 199 ms | 218 ms |

  - **The target holds.** A controller's listing has p95 = 40 ms at concurrency 1, and 97 ms at
    concurrency 4, under 150 ms.
  - **Where the controller's time goes.** In-process, its page takes 23 ms, `totalItems` (a
    `COUNT`) included.
  - **Filtered pages examine about 1,200 members:** about 200 to fill the page, and 1,000 for the
    count. Two changes cut that from 417 ms to 125 ms at p50:
    - building the access contexts a batch at a time, with media types in one query instead of
      through each file entity;
    - the module on a local file system instead of the bind mount.
  - **The bind mount.** With the code on the Windows drive, every `file_exists()` of the
    autoloader costs 1.8 ms instead of 0.002 ms, which added about 90 ms to every request.
    Measure on a local file system.
  - **Populating.** Creating the 10,000 resources took 75 s, 7.5 ms each.
- **Verified:**
  - 479 tests; phpcs and phpstan (level 8) are clean;
  - the pages through Apache, with Views, on the development site;
  - Touchstone `core`: 102 passed, 1 failed (the SHOULD on inbox notifications, for S6),
    20 inapplicable, as after A4;
  - Touchstone `auth/cid`: 22/22.

**S6. Notifications (`lws_notify`).**

- **Scope:** the notification service and webhook subscriptions; delivering changes to resources,
  and access requests and grants; signing ([§7.1](#71-lws_notify-notifications-10-and-the-webhook-suite)).
- **Spec:** §10, §16.1; lws10-access §8; lws10-notifications-webhook.
- **Exit:** Touchstone's notification tests, in `core`, and its webhook suite pass.

**Done.** Differences from the plan above:

- **Built as planned:**
  - **`WebhookSigner` in `lws-client`.** It makes the `Content-Digest` (SHA-256 or SHA-512) and
    the signature, with `created`, `keyid` and `alg`, through `WebhookVerifier::signatureBase()`.
    It reproduces the Ed25519 conformance vector byte for byte, and its P-256 and P-384
    signatures pass `WebhookVerifier`.
  - **Resource events.** `LwsResourceEvent`, one per resource changed, carries the resource's
    access context: as it is, or for a deleted one as it was. A recursive delete sends one per
    member, members first.
  - **The service.** `{s}/notifications/` (`LwsArea::Notifications`) is advertised with
    `subscriptionType: ["WebhookSubscription"]`. A subscription request is refused with:
    - `422` for a missing or unoffered `type`, a missing, empty or foreign `topic`, more than 32
      topics, an `inbox` that is not an absolute http(s) URL or that the outbound guard refuses,
      or an `expires` that is malformed or past. Why the guard refused an inbox is logged, not
      told: what a host resolves to here is no subscriber's business;
    - `403` for a topic the agent may not read, whether or not it exists, so the refusal tells
      nothing;
    - `429` beyond 20 live subscriptions per agent and storage;
    - `415`, `400` and `413` as elsewhere. Subscribing is flood-limited to 60 an hour per agent.

    A subscription lasts at most 30 days, which is also what one that asks for no end gets. Its
    representation is that of `lws-server`: `id`, `type`, `subscription`, `topic`, `inbox`,
    `expires` and `active`.
  - **Delivery.**
    - A subscription covers a resource if a topic is the resource or a container above it.
    - The PDP decides for the subscriber's agent and client as the change is made.
    - Activities have `id` (`urn:uuid:`), `type`, `object` (`id`, and `type`: `Container` or
      `DataResource`, then the types clients declared), `published` (UTC, milliseconds), and
      `target` or `origin`.
    - One activity is sent as an object and several as an array, at most 100 in a notification.
    - Deliveries are made on `kernel.terminate`, within a time budget (10 s). The first retry
      (after 2 s) happens there; the later ones (1 min, 10 min, 1 h, 6 h) are queue items that
      cron runs when they are due (`DelayedRequeueException`). A queued retry keeps only the
      activities the subscriber may still read.
    - Outcomes are classified as `lws-server` does: `5xx`, `429` and no answer are retried; `410`
      deactivates; any other answer, or a URL the guard refuses for good, is a failure. Five
      failed deliveries in a row deactivate a subscription.
  - **Keys.** `SigningKeys` now takes a name, a retention and a purpose, so `lws_notify` keeps its
    P-256 keys like the authorization server's, in `$settings['lws_notify_key_directory']` or
    `lws_notify/keys`, with a retired key published for an hour. `lws` gained
    `StorageKeysInterface`: a storage service that also implements it adds verification methods,
    which the description lists under `verificationMethod` and references from `authentication`.
    Without a usable key, deliveries go unsigned, and the status report says why.
  - **Outbound.** `OutboundHttp` gained `post()`, which follows no redirect (a `3xx` is the
    answer), and `assertAllowed()`, the guard's check without a request.
  - **Administration:**
    - a *Subscriptions* tab on each storage, listing subscriptions with how their deliveries
      fare, and *Cancel*;
    - a *Notifications* settings tab;
    - status report entries for the webhook key, the delivery queue, and inline delivery under
      mod_php (below);
    - Drush `lws:notify:list`, `lws:notify:cancel`, `lws:notify:key:rotate` and
      `lws:notify:key:list`.
- **Built differently:**
  - **Authorization is decided when the change is made,** rather than when it is delivered: the
    core asks about read access "at the time the event occurs". A queued retry decides again, so
    a revocation meanwhile stops it too.
  - **Events are dispatched after the transaction, not from its commit.** A Drupal transaction
    commits in its destructor. There PHP 8.3 lets no fiber switch, and Drupal suspends the
    current fiber to batch entity loads, so a listener that loaded an entity failed with "Cannot
    switch fibers". The commit callback now only records the events. `StorageManager` dispatches
    them once the operation's transaction is released, or at the end of the request
    (`needs_destruction`) when an outer transaction committed them.
  - **Access requests and grants** go to the inboxes they name, not to subscribers of the
    requests service (see §6.6).
  - **Inline delivery and mod_php.** Under PHP-FPM the response is complete before deliveries
    start. As an Apache module, PHP completes a response without a body only when it is done:
    measured on the development site with a 4-second inbox, a `201` with `Content-Length`
    returned in 0.3 s, but a `204` to `PUT` waited 4.4 s. The status report warns about this,
    and the settings can leave all delivery to cron.
- **Left out:**
  - WebSocket and server-sent-event channels;
  - limits per inbox host: the per-agent limits and flood control bound how much one agent can
    make the site send;
  - a slow inbox costs each delivery up to the timeout (5 s), within a request's budget (10 s).
    One that keeps timing out is deactivated; one that answers slowly is not.
- **Verified:**
  - 578 tests; phpcs and phpstan (level 8) are clean. `lws-client`: 199 tests, phpstan
    clean;
  - Touchstone `core`: 117 passed, 0 failed, 6 inapplicable, up from 102, 1 and 20. The
    notification tests pass, and so does `access-grant-inbox-notified`, the SHOULD that waited
    for S6. Still inapplicable: four pagination tests (a page size under five),
    `linkset-put-405-when-unsupported`, and `notification-not-delivered-for-unreadable-resource`,
    which needs a server where access to a container does not reach its members;
  - Touchstone `notifications/webhook`: 11/11, the MAY retry and deactivation included;
  - the development site allow-lists its own origin, `http://localhost:8899`, as Touchstone
    subscribes with the storage URI as the inbox of the subscriptions it never delivers to.

**S7. Type index (`lws_index`).**

- **Scope:** the type index and type search services, the index they look up, and their discovery
  ([§7.2](#72-lws_index-type-index-and-type-search)).
- **Spec:** lws10-index; RFC 10008.
- **Exit:** Touchstone's `index` suite passes.

**Done.** Differences from the plan above:

- **Built as planned:**
  - **The spike.** `QUERY` reaches Drupal: Apache passes it to PHP, Symfony 7.4 knows it as a
    safe method, and Drupal's router matches a route with `methods: [QUERY]`.
  - **The services.** `{s}/types/index` and `{s}/types/search` (`LwsArea::Types`) are advertised
    as `TypeIndexService` and `TypeSearchService`. `LwsTarget::queryFormats()` gives
    `Accept-Query`, on `OPTIONS` and on a `415`, from the shape of the URL, as `Allow` is.
  - **Filters** (`FilterParser`):
    - `@` members are ignored, a member whose value is an empty array is no constraint, and
      duplicate groups count once. Registered relation types compare case-insensitively.
    - `400` for a body that is not a JSON object, a value that is not an array, a group that is
      empty or holds anything but IRIs, and a value that is not an absolute IRI (RFC 3987, with
      at most one `#`).
    - `422` beyond 32 groups, 64 IRIs or 4,096 bytes in all; a filter is never narrowed.
  - **Results** are `ContainerPage`s without an `id`. Their items are described as container
    members are (`ResourceLinks::describe()`, now shared with listings) and negotiated as listings
    are, with `Vary: Accept, Authorization` and `Cache-Control: private`. There is no
    `Content-Location`.
  - **Authorization** is decided for each request through `forAgent()`, and counts are of the
    agent's view.
- **Built differently:**
  - **The index is kept by entity hooks, not from `LwsResourceEvent`.** The hooks run inside the
    transaction that saves or deletes the resource, so the index is never behind and rolls back
    with the change. Events come after the commit: a failure between the two would leave the
    index wrong until a rebuild. `lws_index_link` holds the resource, its storage, the relation,
    the target and a SHA-256 of relation and target, which queries look up. Types include the LWS
    class. Installing the module indexes the resources that exist; `drush lws:index:rebuild` does
    it again, safely beside live writes.
  - **Every relation clients set is indexed; which ones a search may filter on is decided when it
    runs.**
    - `lws_index.settings:relations` lists them, by default `about`, `author`, `cite-as`,
      `describedby`, `license`, `profile` and `related`, and a *Type index* settings tab edits
      the list.
    - Structural relations (`up`, `self`, `linkset`, the pagination relations and others) are
      refused there, and ignored if configured anyway.
    - Changing the list needs no rebuild.
    - A filter on any other relation runs as one on a target nothing declares: the same query,
      with a hash no entry has. Neither the answer nor its timing tells the configuration.
  - **Narrowing.** `AgentAccessScopeInterface` gained `readableTargets()`: the resources and
    containers whose subtrees hold everything an agent may read, from its policies' targets, or
    NULL when there is no such bound. For an agent who may not read the whole storage, a search
    looks only there (path hashes, and path prefixes for containers), then checks each resource
    it finds. A few grants in a large storage then cost little. As for filtered listings, a page
    examines at most the scan limit and may end early with `next`, and counts are of what the
    agent may see among the first resources examined.
  - **The type index of such an agent** checks the types in order, each until it finds a resource
    the agent may read that bears it. A page that reaches the scan limit links a next page that
    goes on from that type and resource.
  - **Result pages are read with `GET`.**
    - A search's `first` and `next` links are `types/search?page=…`, with a cursor that carries
      the filter and the position, compressed and encrypted with `PaginationCursor`.
    - The server keeps no state between pages.
    - A cursor is bound to the storage and the service, not to the agent: whoever follows a link
      sees only what they may read.
    - `types/search` therefore allows `GET` and `HEAD`; without a cursor they answer `400`.
  - **Anonymous agents may search,** and find what is public, rather than being challenged: the
    services are not resources a token unlocks.
- **Left out:**
  - types read from content (a MAY): parsing Turtle or JSON-LD is a non-goal ([§1](#1-goals-and-non-goals)); added later, opt-in, for Turtle and N-Triples (below);
  - `Content-Location` result resources;
  - query formats other than `application/lws-query+json`.
- **Verified:**
  - 637 tests; phpcs and phpstan (level 8) are clean;
  - Touchstone `index`: 35 passed, 2 failed (both advisory), 2 inapplicable.
    - `type-search-type-from-content` (MAY) fails, as types are not read from content.
    - `type-search-reflects-update` (SHOULD) fails. It changes the types with a `PUT` that
      carries `Link` headers but no `Prefer: set-linkset`, which core says must not change
      metadata, so only a server that reads the Turtle body can pass it.
    - Inapplicable: `type-search-content-location-protected`, as there is no `Content-Location`;
      and at the default page size `type-search-next-page`. That one passes with a page size of
      2, where `type-search-and-or` becomes inapplicable instead, as it reads only the first
      page.
  - Touchstone `core`: 117 passed, 0 failed, 6 inapplicable, as before;
  - only on SQLite. The new queries (correlated `EXISTS`, `DISTINCT` ordered by an alias, `LIKE`
    on path prefixes) wait for the database CI.

**After S7: MySQL and MariaDB.** The first deployment on MariaDB (11.8, `READ COMMITTED`) failed
18 MUST tests that SQLite passes, under Touchstone's 16 tests at once: 15 ended `cantTell` because
creating their containers answered `500`, and three failed. A copy of the dev site on MariaDB
did the same (12 `cantTell`, 31 deadlocks logged). Two causes, both fixed:

- **Deadlocks (error 1213).**
  - A recursive delete locked its descendants with `path LIKE 'prefix%' … FOR UPDATE`. `path`
    has no index, so the query read, and locked, every resource of the storage: two recursive
    deletes waited for each other, and a create holding its container waited for them.
    `ResourceRepository::descendantPaths()` now walks the tree through `parent`, one level at a
    time, so it reads and locks the subtree alone.
  - Writes locked rows in different orders: a create its container, then the storage's quota
    row; a replace the resource, the quota row, then the container. Every write now locks down
    the tree, a container before its members (`StorageManager::lock()` locks the container
    first), and the quota row last (`charge()` moved to the end of `insert()` and `swap()`).
  - When the database still gives up on a transaction (1213, 1205, or PostgreSQL's 40001 and
    40P01, `TransactionConflict`), the operation runs again, up to three times in all
    (`StorageManager::transactional()`), but only when its transaction is the outermost; then
    the LWS URL space answers `503` with `Retry-After: 1` rather than `500`.
  - The callbacks that release a former version's file, after a replace or a delete, now run only
    once the transaction committed: core calls them after a rollback too, when the resource still
    refers to the file.
- **Times past 2038 (error 1264).** A policy's `not_after` and a subscription's `expires` were
  core `timestamp` columns, 32-bit integers on MySQL; a grant valid until 2999 was refused. Both
  are big integers now (the storage schema handlers), and `lws_authz_update_11004` and
  `lws_notify_update_11001` change the columns of existing sites (`SchemaUpdates`).
- **Verified:**
  - 653 tests pass on SQLite and on MariaDB 11.8; phpcs and phpstan (level 8) are clean. The new
    ones force a deadlock through a precondition (`ConcurrencyTest`), and take a column through
    the update (`LargeTimesTest`);
  - Touchstone against the MariaDB copy of the dev site, 16 tests at once: before, 181 passed,
    4 failed, 12 `cantTell`; after, 195 passed, 2 failed (the advisory index tests above),
    0 `cantTell`, and InnoDB counted no deadlock in three runs.

**After S7: types read from content.** lws10-index lets a server derive types from a resource's
representation (a MAY), and then they "MUST be treated identically" to those of `Link` headers.
Clients of RDF storages often state a type only in the content (`<> a schema:Note`), which the
other LWS servers tested read and lws-drupal did not.

- **Opt-in:** `lws_index.settings:content_types.enabled`, off by default, on the *Type index*
  settings tab; `lws_index_update_11001` adds the setting to existing sites, off.
- **What is read** (`ContentTypes`): `text/turtle` and `application/n-triples` content up to
  `content_types.max_bytes` (256 KiB), parsed by `pietercolpaert/hardf` (MIT, no dependencies)
  with the resource's URI as the base. Its types are the IRI objects of `rdf:type` statements
  whose subject is the resource itself, at most 64. Content that does not parse states none and
  is stored all the same. JSON-LD is not read: expanding it may fetch remote contexts.
- **Where they go:** `Indexer::entries()` adds them to the resource's index entries, beside the
  declared types. They are read as the write is saved, in its transaction, like the rest of the
  index, so the size limit bounds the cost; they are not added to the linkset (a content `PUT`
  does not change metadata, LWS Core). `drush lws:index:rebuild` reads stored content anew.
- **Verified:** Touchstone against the MariaDB copy of the dev site, with the setting on:
  `type-search-type-from-content` passes, 196 passed, 1 failed, 0 `cantTell`. The failure is
  `type-search-reflects-update`, which changes a type set by a `Link` header at creation with a
  `PUT` that has no `Prefer: set-linkset`; core keeps the linkset, so the old type stays.

**After S7: the database CI.** Step 0 left CI on SQLite alone.

- **CI:** a `database` job runs the tests again on PHP 8.4 against three servers. MySQL 8.4 keeps
  its default, `REPEATABLE READ`, as on sites installed before Drupal 10.1. MariaDB 11.8 is set to
  `READ COMMITTED`, as Drupal's installer sets it. PostgreSQL 17 is the third.
- **Found:**
  - **The content sweeper.** `ContentSweeper` chose the file entities it may delete with
    `LIKE 'private://lws/%'`. That ignores case on PostgreSQL, where Drupal makes it `ILIKE`, and
    on SQLite, so another module's unused `private://LWS/…` file would have been deleted. The
    URIs are now matched exactly after the query.
  - **Member order on PostgreSQL.** PostgreSQL orders container members by the database's
    collation (`en_US.utf8` in the official image), not by bytes, so `notes/` comes before
    `Notes/`. Its columns have no binary option, so `'binary' => TRUE` changes nothing there, and
    comparisons stay case-sensitive. Listings and their cursors compare names only in the
    database, so pages agree with either order, and LWS defines none. One test assumed byte
    order.
  - Nothing else. The row locks, the retries after a deadlock, the 64-bit times and the index
    queries (a correlated `EXISTS`, `DISTINCT` ordered by an alias, `LIKE` on path prefixes) pass
    on all three servers.
- **Verified:** 657 tests pass on each of SQLite, MySQL 8.4, MariaDB 11.8 and PostgreSQL 17, in
  Docker, and phpcs and phpstan (level 8) are clean. On GitHub, the first run's database jobs
  could not pull their images from Docker Hub; the next run, for I1, passed on all three.

**After S7: rebuilding beside live writes.** `Indexer::rebuild()` emptied the table and then
indexed every resource. A change saved meanwhile could insert a row the rebuild inserted too, and
one of the two failed with a duplicate key.

- **Now:** each resource is indexed in its own transaction, under the row lock its changes take
  (`StorageManager::lock()`), as it is then, writing only what differs, and retried after a
  deadlock as StorageManager's operations are. The rows of resources that no longer exist go last.
  The index stays whole while it runs.
- **Verified:** on MariaDB 11.8, two processes changed the types of 20 resources for 30 seconds
  while a third rebuilt the index. Before: 582 of 803 rebuilds and 60 changes failed, and 2
  resources ended up indexed wrong. After: 352 rebuilds and 4,258 changes, none failed, and the
  index matched every resource. The type index tests pass on all four databases.

**S8 (optional). `lws_projection`: Drupal content as LWS resources**
([§7.4](#74-lws_projection-drupal-content-as-lws-resources)).

**Done** (decided 2026-10-09: an optional module, Q1). Differences from §7.4's first sketch:

- **Materialized, not a second backend.** The sketch served projected content from an alternative
  `ResourceBackend` behind the parameter converter. Every part of the read path (the access check,
  the controller, listings and their cursors, linksets, entity tags, the type index, notifications)
  works on `lws_resource` entities, so a second backend meant either an abstraction through all of
  `lws_storage` or a second implementation of LWS reads. Instead the `Projector` writes each entity
  into an ordinary storage through `StorageManager`, and everything else works as it does: the
  conformance of reads, the type index finding projected resources by their types, and
  subscribers notified of changes to content.
  - **The cost:** a copy of each entity's JSON, and a delay for changes that save no entity. Saves
    and deletes are projected when the request ends; a change to the anonymous role's permissions,
    or to the projection, queues a sync, run on cron in steps of 100 entities, or at once with
    `drush lws:projection:sync`. Node access grants changed without a save, or a path alias, wait
    for the next sync.
- **As a visitor sees it.** An entity is projected only if an anonymous visitor may view it, and
  serialized by core's serializer (`json`, as core's REST module serves it) with the anonymous user
  as the account, so only the fields a visitor may view; the whole runs as Anonymous through the
  account switcher, and the files are Anonymous's. Access results are reset first, as Drupal keeps
  them for the life of the process. An entity whose ID is not a valid resource name is skipped.
- **Only what changed is written**, compared byte for byte with the stored content, so entity tags,
  modification times and notifications follow real changes.
- **Links:** a bundle's type URI as a declared type (`rel="type"`), and the entity's page as
  `alternate` (`type="text/html"`) in the resource's linkset, with the canonical base URL.
- **Read-only:** `ReadOnlyProjections` decorates the access decision and refuses Create, Modify and
  Delete in a projected storage to everyone, controllers included (`403`, or `401` without a
  token). Read and Control are decided as for any storage. *Anyone may read it* keeps one public
  read policy, by its source (`lws_projection:{id}`); others are the storage's own.
- **Safety:** a projection manages only the storage it made, which State records by its ID. A
  storage of the same slug made otherwise is never taken over, made read-only or pruned; the form
  refuses a taken or reserved slug. Deleting a projection leaves its storage as an ordinary one. The
  last step of a sync takes out the containers of bundles no longer projected and the resources of
  entities that are gone, a chunk at a time, under the largest recursive delete.
- **Dependencies:** a projection depends on the modules of its entity types and on bundles that are
  configuration, such as content types. One that goes takes its content out of the projection,
  rather than the projection with it.
- **Not built:** translations (the default translation only); a sync on a schedule, for changes
  that save no entity.
- **Verified:**
  - kernel tests: a sync and what it serves (only published articles, as JSON, without fields a
    visitor may not see, typed, with the page in the linkset), a second sync writing nothing; writes
    refused even with a policy that allows them; a storage of the same slug left alone; saves,
    unpublishing, publishing and deleting projected when the request ends, and a save that changes
    nothing writing nothing; the anonymous role losing and regaining *access content*; changes to
    the projection, a content type deleted, and the projection deleted; the form;
  - on the development site, through Apache: the storage, the listing, an article as JSON and a
    draft's `404`, a write's `401`, and edits made from Drush projected when Drush ended;
  - the 7 new tests pass on SQLite, MySQL 8.4, MariaDB 11.8 and PostgreSQL 17, and phpcs and
    phpstan (level 8) are clean. No other module changed.

### Authorization module steps

**A1. Token validation at the storage.**

- **Scope:**
  - the `lws_bearer` authentication provider and `LwsAccount`;
  - `AccessTokenValidator` (OAuth Profile §5.2.6.2), the `lws_trusted_as` config entity,
    pinned JWKS, JWKS discovery, caching and rotation;
  - the `_lws_access` check, wired to a default PDP (controllers only, public read optional);
  - the `401` challenge (`as_uri`, `realm`, `error`, `lws#storage` link), and `403` vs `404`;
  - coexistence with `simple_oauth`.
- **Spec:** OAuth Profile §5.2.1, §5.2.6.
- **Exit:**
  - functional tests with tokens signed by a test key that cover each validation failure:
    signature, issuer, multiple or wrong `aud`, `exp`, `nbf`, `iat`, `typ`, `alg: none`;
  - the server accepts tokens from the Java `lws-server`'s AS when that AS is configured as
    trusted;
  - Touchstone can run with `HarnessIssuedTokens`.

**Done.** Differences from the plan above:

- **Built differently:**
  - the provider claims the whole LWS URL space, not only `at+jwt` tokens from trusted issuers
    (see [§5.4](#54-request-pipeline));
  - each storage trusts one authorization server: its own `authorization_server`, or the site's
    default. The token's `iss` must be that server, so a server trusted for one storage cannot
    mint tokens for another;
  - a storage whose server is missing answers `503` where a `401` challenge would have no
    `as_uri` to send the client to;
  - `LwsAccount` is an anonymous session that carries the agent; there is no `lws_agent` role.
- **Left out:**
  - public read. Every storage is private until A3, where public access is an access policy with
    `foaf:Agent` as assignee. A storage-wide flag now would be a mode to remove later;
  - RS256 and PS256, which wait for RSA verification in `lws-client` (by A5).
- **More was built:** an admin UI for trusted servers (list, add, edit, delete, a "default"
  checkbox), the `lws:as:add`, `lws:as:list` and `lws:as:delete` Drush commands, and a status
  report entry for the default server.
- **Exit criteria:**
  - the token fault matrix runs as kernel tests through the HTTP kernel, mirroring Touchstone's
    `core/storage_authorization` faults;
  - **`lws-server`'s AS cannot issue tokens for another storage:** its token endpoint refuses any
    `resource` but its own storage (`invalid_target`). So the server was checked against
    `lws-server` as Touchstone's `HarnessIssuedTokens` would: Drupal trusted `lws-server`'s issuer
    and discovered its keys from its metadata, and tokens signed with `lws-server`'s own key were
    accepted. Restarting `lws-server` with a new key showed rotation: the new key's tokens were
    accepted after one refresh, the old key's refused. Minting for other storages would need a
    change to `lws-server`;
  - **Touchstone waits for S2:** it provisions its test containers with `POST`. (After S2,
    `core/storage_authorization` passes 17/17 with harness-issued tokens.)
- **Verified:** 203 tests; and through Apache with curl, the PHP LWS client (with
  `BearerTokenAuthenticator`) and a live `lws-server`. The SSRF guard was checked with Drupal's
  real cURL client: an HTTPS fetch, the size cap, loopback refusal, and the pin (a fetch pinned to
  another address connects there and fails the certificate check).

**A2. Embedded authorization server: metadata, keys, token exchange and the SSI-CID suite.**

- **Scope:**
  - `/.well-known/lws-configuration` and `/lws/oauth/jwks`;
  - key management with `drush lws:key:rotate`;
  - the token endpoint ([§6.3](#63-token-exchange-oauth-profile-525)) and the authentication-suite
    plugin type;
  - the **SSI-CID** suite with HTTPS, `did:key` and `did:web` subjects;
  - storage-registry checks for `resource`;
  - flood control.
- **Spec:** OAuth Profile §4, §5.2.4, §5.2.5, lws10-authn-ssi-cid.
- **Exit:** the PHP client's `TokenExchangeAuthenticator` with `SelfSignedCredentials::didKey()`
  runs `quickstart.php` end to end with no shortcuts. The Touchstone areas
  `authorization_server`, `storage_authorization` and `auth/cid` pass.

**Done.** Differences from the plan above:

- **Built as planned:**
  - the metadata at `/.well-known/lws-configuration`, and at `/.well-known/oauth-authorization-server`
    for generic OAuth clients. It lists the token types and subject identifier types of the enabled
    suites only;
  - the key set at `{prefix}/oauth/jwks`, and the token endpoint at `{prefix}/oauth/token`, which
    follows [§6.3](#63-token-exchange-oauth-profile-525):
    - errors are RFC 6749 §5.2 JSON with `no-store`;
    - a `resource` that is not a storage of this site trusting this server is `invalid_target`,
      as is an `audience` other than that storage;
    - a `requested_token_type` other than an access token, an `actor_token`, a parameter given
      twice and a body over 64 KiB are refused;
  - the `LwsAuthenticationSuite` plugin type: an attribute with the token type and the subject
    identifier types, and the enabled suites in `lws_authz.settings:suites`;
  - the SSI-CID suite, with HTTPS, `did:key` and `did:web` subjects:
    - the claims are checked before anything is fetched;
    - methods are retrieved as CID 1.0 §3.3 says: embedded in `authentication` or referenced from
      it, controlled by the subject, in its document, `JsonWebKey` or `Multikey` (and their 2020
      predecessors), not revoked or expired;
    - the `kid` selects a method by its ID, its JWK's `kid`, or its fragment;
    - documents are cached for five minutes and failures for one; why a fetch failed is logged,
      never told to the client;
  - access tokens: ES256, `kid` the RFC 7638 thumbprint, `aud` the `resource` as given, and a
    lifetime of 300 seconds that never outlives the credential;
  - flood control per client address (100 requests a minute) and per subject (30 tokens a minute),
    answered `429` with `Retry-After`;
  - `drush lws:key:rotate`. A retired key stays published for the token lifetime plus the clock
    skew, and the next rotation deletes it.
- **Built differently:**
  - keys are private JWK files, not PEM: `{unix time}-{kid}.jwk`, readable by their owner only and
    written atomically. The newest is the active one, and the first is made when it is first
    needed. The directory falls back to `lws_authz/keys` in the private file system. There is no
    Key module integration;
  - this site's server has the reserved ID `local` and is the default (an empty setting means it
    too). Deleting the default trusted server, or unchecking its "default" box, makes `local` the
    default again. Without a key directory `local` is unavailable, and its storages answer `503`
    as A1's do for a missing server;
  - the endpoints follow the configurable prefix: their routes are built, and a change of prefix
    rebuilds the router. CORS now covers the whole prefix, the reserved segments included, and the
    metadata.
- **Left out:**
  - tokens for remote storages. This server issues tokens only for this site's storages; a
    "configured remote" storage would need a configuration entity no step plans yet;
  - credentials without a `kid`, which the discontinued did:key suite allowed. `lws-server` still
    accepts them;
  - the OpenID Connect and SAML suites, which are A5.
- **More was built:**
  - a settings form, a tab beside the server list: the default server, the suites, the token
    lifetime, the clock skew and the rate limits;
  - `drush lws:key:list`, and `local` in `lws:as:list`;
  - status report entries for this site's server: no key directory, an active key the web server
    cannot read (made by `drush` as another user), and a site in a subdirectory, whose metadata URL
    needs a rewrite.
- **Exit criteria:**
  - `quickstart.php` with `TokenExchangeAuthenticator` and `SelfSignedCredentials::didKey()` runs
    end to end against the dev site through Apache, `PATCH` included. Its one change is that the
    key is read from a file rather than generated: until A3 only controllers may write, so the
    storage was created with that `did:key` as its controller;
  - Touchstone: `core` has 86 passed and none failed. `authorization_server` passes 9/9 and
    `storage_authorization` 17/17, with harness-issued tokens signed by Drupal's own key.
    `auth/cid` passes 22/22, its HTTPS subjects served by the harness's fixture host, which the
    outbound allow-list admits.
- **Verified:** 323 tests; phpcs and phpstan (level 8) are clean.

**A3. Policy decision point.**

- **Scope:**
  - the `lws_policy` entity and `PolicyEvaluator` (targets, recursive scope, constraints);
  - `forAgent()` for listings;
  - controllers, public and (optionally) authenticated-agent access;
  - the "Share" UI and the policy list.
- **Spec:** §2.2, §6.5; lws10-odrl-profile.
- **Exit:** a unit-test matrix over actions × target types × constraints × operators, all
  fail-closed. Functional tests show alice, bob and anonymous seeing different listings of the
  same container.

**Done.** Differences from the plan above:

- **Built as planned:**
  - the `lws_policy` content entity: actions, assignee, target type and values, constraints,
    `not_after`, source and owner;
  - `PolicyEvaluator`:
    - targets cover their resources and everything below a container, the storage URI included;
      a container may be named without its trailing slash;
    - assignees are the agent, `foaf:Agent`, and for an authenticated agent
      `acl:AuthenticatedAgent`;
    - the constraints and operators of the table in [§6.5](#65-policy-model-and-the-pdp) fail
      closed, and `purpose` never holds (D7);
  - `forAgent()` loads the agent's read policies once. A listing is a plain query when a
    `StorageResource` policy without format or type constraints covers the container, and is
    checked member by member otherwise; `totalItems` counts what the agent sees;
  - the access page at `/admin/content/lws/{storage}/access`: the controllers, the policies with
    a Remove operation, and the Share form. It is open to storage administrators, and to a
    storage's owner with the new `manage own lws storages` permission;
  - `create` is judged on the target container, and format and type on the new resource, from
    `Content-Type` and `Link`.
- **Built differently:**
  - a policy's storage is the storage entity's ID, not a reference, since `lws_authz` does not
    depend on `lws_storage`. A deleted storage's policies are deleted with it (`hook_entity_delete`),
    and cron deletes expired policies made by administrators;
  - `AccessPolicyParser` reads the JSON form strictly. It makes target URIs canonical, and they must
    be the storage or resources in it. The Share form and Drush use it, as access grants will (A4);
  - the resource context carries the format and types of an existing resource, and a
    `ResourceChange` for writes. A modification must satisfy format and type constraints before
    and after: a `PUT`'s `Content-Type`, and the types `Prefer: set-linkset` sets. A linkset write
    never satisfies a type constraint, as its outcome is unknown until it is made;
  - a resource that does not exist has no format or types, so a policy limited by them refuses it
    (`403`, not `404`). Negative operators therefore cannot reveal what exists;
  - `lws.settings:conceal_existence` ([§12](#12-spec-interpretation-decisions) #15) turns refusals
    of valid tokens into `404`; it is off by default;
  - `lws:policy:add`, `lws:policy:list` and `lws:policy:delete`, and an update hook that installs
    the entity type on existing sites.
- **Left out:** role assignees and the `bypass lws access policy` permission (U1), pending access
  requests on the access page (A4), and a purpose source (D7). The storage list at
  `/admin/content/lws` is S5's, so for now the access page is reached by its URL.
- **`lws-server` differs:** it supports only `eq`, `isAnyOf`, `gteq` and `lteq`; this design's
  `neq`, `isNoneOf`, `isAllOf`, `lt`, `gt` and `eq` on `dateTime` are extensions in practice.
- **Exit criteria:**
  - the unit matrix of actions × target types × places, and of operands × operators, 78
    cases, all failing closed where they cannot be evaluated;
  - one container, four listings: alice (controller) sees `a.txt`, `b.png`, `d.html` and `sub/`.
    Bob, allowed text and the containers, sees `a.txt`, `b.png` (through the public's policy) and
    `sub/`. The public, allowed photos and the containers, sees `b.png` and `sub/`, as does carol,
    who has no policy.
- **Verified:** 438 tests; phpcs and phpstan (level 8) are clean. The PHP client's
  `quickstart.php`, with only its autoload path changed, runs end to end with a random `did:key`
  agent on a storage shared with every authenticated agent, which removes A2's workaround. Share
  and Remove work through Apache. Touchstone is unchanged (`core` 86 passed, `auth/cid` 22/22);
  its `access_grants` area waits for A4.

**A4. Access request and access grant services.**

- **Scope:**
  - both endpoints ([§6.6](#66-access-requests-and-grants-lws10-access)), document validation
    with the client's `Access\*` parsers in tests;
  - grant ⇄ policy transactions and revocation;
  - privacy filtering;
  - notification hooks, which become active with `lws_notify`;
  - the approve and deny UI.
- **Spec:** lws10-access; lws10-odrl-profile §9, §10.
- **Exit:** the Touchstone `access_grants` area passes; revoking a grant takes effect on the next
  request.

**Done.** Differences from the plan above:

- **Built as planned:**
  - both services, at `{s}/access/requests/` and `{s}/access/grants/`, are LWS containers: an
    `application/lws+json` listing with `rel="type"` `Container`, `first` and `next` links and
    `Accept-Post`. Each entry is an `application/lws+json` data resource;
  - the storage description advertises them, as `AccessRequestService` and `AccessGrantService`
    with `conformsTo` the access profile, through the `lws.storage_service` tag;
  - `POST`:
    - any authenticated agent may submit a request, but only for itself (`403` otherwise). It is
      rate-limited per agent (30 an hour by default) and capped at 64 KiB;
    - only the storage's controllers may submit a grant;
    - a document must have a `type` with the right term, a `storage` naming this storage, a
      non-empty `access` of policies that A3's parser accepts, and any `inbox` must be an http(s)
      URL. A missing `@context` gets the LWS context. Other members are kept;
    - the errors are `422`; a body that is not JSON is `400`, another media type `415`, and one
      too large `413`;
  - a grant becomes one `lws_policy` per policy, source `grant:{uuid}`, in the same transaction.
    `DELETE` revokes it with its policies, also in one transaction, effective on the next request;
  - privacy (lws10-access §10, lws10-odrl-profile §10): controllers see everything, and a
    submitter sees its own entries. A grant is also visible to the agents its policies name,
    except through a client that every such policy's `client` constraint excludes;
  - `DELETE` cancels a request (its submitter or a controller) or revokes a grant (a controller);
  - notification hooks: `AccessRecordEvent::CREATED` and `DELETED`, which for a grant made by
    approving a request carries the request. `lws_notify` (S6) will deliver them;
  - the access page lists the waiting requests with Approve and Deny:
    - Approve grants what the request asks, in a grant that names its inbox, and settles the
      request;
    - Deny deletes the request;
    - a grant's policies show its URI, and removing one revokes the whole grant.
- **Built differently:**
  - one entity type, `lws_access`, holds requests and grants, with a `kind`. It keeps the document
    as submitted, plus its `id`; the policies do the enforcing;
  - the endpoints are in `lws_authz`, which finds the storage through `StorageRegistryInterface`.
    `StorageRef` gained `enabled`, so that a blocked storage answers `503`;
  - the LWS URL space gained an `Access` area for `{s}/access/{requests|grants}/[{uuid}]`;
  - an approved or denied request is deleted rather than given a status.
- **Left out:** delivering notifications (S6), and Drush commands for requests and grants.
- **Exit criteria:**
  - Touchstone `access_grants` passes 16 of 17. The failure is `access-grant-inbox-notified`, a
    SHOULD that waits for notification delivery (S6);
  - revocation takes effect on the next request, in kernel tests and in Touchstone's
    `access-grant-revoke`.
- **Verified:** 452 tests; phpcs and phpstan (level 8) are clean. Touchstone `core` has
  102 passed and that one SHOULD failed, up from 86 passed. Of the 20 still inapplicable, 15
  await notifications (S6), 4 need a page size under five, and one applies only to servers
  without linkset `PUT`. `auth/cid` passes 22/22.

**A5. OpenID Connect and SAML suites.**

- **Scope:**
  - **OpenID:** the `lws_trusted_issuer` config entity; trust through CID discovery (the
    `OpenIdProvider` service); OIDC discovery; RS256 support (upstream). The test OP is
    `lws-authn` (Keycloak) in DDEV.
  - **SAML:** an `xmlseclibs` validator with signature-wrapping defences.
- **Spec:** lws10-authn-openid, lws10-authn-saml.
- **Exit:** the Touchstone `auth/oidc` and `auth/saml` areas pass, and an end-to-end run with
  Keycloak `lws-authn` ID tokens succeeds.

**Done, for OpenID Connect; SAML waits** (decided 2026-10-08: not now, and then as a module of
its own, `lws_authz_saml`, so that sites without it never load `xmlseclibs`). Differences from
the plan above:

- **Built:**
  - **RSA verification in `lws-client`.** RS256, RS384 and RS512 go through ext-openssl.
    PS256, PS384 and PS512, which ext-openssl cannot verify, are the raw RSA operation followed
    by EMSA-PSS-VERIFY (RFC 8017 §9.1.2) in PHP. Keys must have 2048 bits or more. A JWK's `alg`
    pins a key to one algorithm, and without one an RSA key verifies any RSA algorithm
    (`VerificationKey::supports()`). The vectors are RFC 7515 A.2 and RFC 7520 §4.2, plus
    OpenSSL and Python signatures, including PSS with 2057- and 2052-bit moduli.
  - **Algorithms.** Access tokens of trusted servers, SSI-CID credentials and ID Tokens accept
    those algorithms too, beside ES256, ES384 and EdDSA. `JsonWebKeySet` skips encryption keys
    (`use: enc`, `alg: RSA-OAEP`), as Keycloak publishes one beside its signing key.
  - **The `openid` suite** (`OpenIdConnect`, `urn:ietf:params:oauth:token-type:id_token`,
    subject identifier type `https`). It applies the checks in this order:
    1. the header: no `none`, HMAC, `crit` or `typ: at+jwt`;
    2. `sub` and `azp` are URIs, and `iss` is a URL;
    3. the audience;
    4. `exp`, `iat` and `nbf`;
    5. the provider's keys and the signature;
    6. only then, the subject's document.

    Only an ID Token its issuer signed can therefore make the site fetch a subject URL.
  - **Discovery.** A provider's keys come from `{iss}/.well-known/openid-configuration`, whose
    `issuer` must be `iss` exactly. They are cached like an authorization server's: an hour, a
    minute for failures, and a refresh at most once a minute for an unknown `kid`.
    `AuthorizationServerKeys::openIdProviderKeys()` shares that logic.
  - **Trusted OpenID Providers** (`lws_trusted_issuer`). Each has:
    - pinned keys, or keys from discovery;
    - `require_as_audience` (default on). Without it, `aud` must include `azp`, as OpenID
      Connect Core §3.1.3.7 has it for the relying party, which suits providers such as Keycloak
      whose ID Tokens name only their client and its audiences;
    - `verify_subject` (default on). Without it, the provider is trusted for any subject: a
      pre-existing trust relationship (§5), with no document fetched.

    They come with a form and a list beside the authorization servers, and Drush commands
    `lws:op:add`, `lws:op:list` and `lws:op:delete`.
  - **Providers that are not configured** are trusted when the subject's controlled identifier
    document names them: a `service` of type `lws:OpenIdProvider`, written as the full IRI, as
    `OpenIdProvider` under the LWS context, or as a term or compact IRI the document's own
    context defines, whose `serviceEndpoint` is `iss`. Two settings govern this:
    - `lws_authz.settings:openid.discovery` turns it off;
    - `openid.require_as_audience` sets the audience rule for them.
  - **Setup.** The suite is on for new sites. Update hook `lws_authz_update_11003` adds its
    settings but leaves it off on existing ones.
- **Built differently:**
  - **The provider for the end-to-end test** is a deployed Keycloak, an existing realm and
    client used as they are: nothing was configured on it. It is not one in DDEV. Its ID Tokens
    name its own deployment and their client, not this site, so the development site trusts it
    with `--any-audience`.
- **Verified:**
  - Touchstone `auth/oidc` 6/6, `auth/cid` 22/22, and `core` as after S5;
  - from the development site, the realm's RS256 key is discovered through the outbound guard,
    and an agent's identity document served beside it names the realm;
  - 517 tests; phpcs and phpstan (level 8) are clean;
  - `lws-client`: 193 tests; phpstan clean.
- **Left out:** SAML (above); Q6 and Q7 are unchanged.

**A6 (optional).** DPoP-bound tokens.

**I1 (optional). `lws_identity`: Drupal users as LWS agents** ([§7.3](#73-lws_identity-drupal-users-as-lws-agents)).

**Done** (decided 2026-10-09: an optional module, Q3). Differences from §7.3:

- **Built as planned:**
  - **Agent URIs:** `{base URL}{prefix}/agents/{user UUID}`, the reserved segment `agents`, for
    active accounts with the *Have an LWS agent identity* permission (`use lws agent identity`).
    A UUID cannot be enumerated and survives a rename. Any other account, or UUID, is a `404`
    problem.
  - **The document** (`AgentDocuments`): `@context` CID v1, `id`, the agent's keys as `JsonWebKey`
    methods of `authentication` (`{agent}#{kid}`, `controller`, `publicKeyJwk`, and `expires` for
    a key that expires), and `service` entries of type `lws:OpenIdProvider`. Nothing else about
    the user. Served as `application/cid`, `application/ld+json` or `application/json`, the same
    body, and as `application/cid` for any other `Accept` rather than a `406`: verifiers ask with
    many. A strong `ETag` and `no-cache`, so `304`s are cheap and a removed key is gone for anyone
    who revalidates; never in the page cache; CORS as for the rest of the URL space.
  - **Keys** (`lws_agent_key`, `AgentKeys`): public JWKs of the types the SSI-CID suite verifies
    (EC P-256 and P-384, Ed25519, RSA of 2048 bits or more), up to 16 per agent. Private members,
    JWK Sets, `use` other than `sig`, `key_ops` without `verify`, and an `alg` the key cannot
    sign with are refused; only the public members, `alg` and `kid` are kept. The key ID is the
    JWK's `kid` if it is 1 to 64 unreserved characters, else its RFC 7638 thumbprint, and is
    unique per agent, as is the key itself. `expires` is a big integer (not a 32-bit core
    timestamp, after S7's MySQL findings).
  - **Provisioning** (`Provisioner`, off by default): when an account first has an agent, a
    storage named after the user (transliterated, `-2`… for a taken or reserved slug), with the
    agent URI as controller and the user as owner. It runs on `user_insert` and `user_update`, so
    an account approved or given the permission later gets one then, and records it in user data,
    so a storage an administrator deletes is not made again. It needs the configured base URL:
    the storage records the agent URI.
- **Built differently:**
  - **OpenID Providers are configured** (`lws_identity.settings:openid_providers`), rather than
    the site's own. `simple_oauth` cannot be an LWS OpenID Provider as it is: its ID Tokens name
    the user ID as `sub`, and its client IDs are not URIs, which LWS needs as `azp`. A listed
    provider must issue ID Tokens whose `sub` is the agent URI. Keycloak with `lws-authn` can: its
    subject mapper reads it from a user attribute, which only administrators may write.
  - **Local resolution.** `lws_authz`'s `DocumentResolver` reads documents under this site's
    agents segment through `LocalDocumentsInterface`, which `lws_identity` provides as the service
    of that name, rather than over HTTP. A request from the site to itself passes the outbound
    guard only on a public address, and holds a second PHP worker while the first waits. They are
    not cached, so a key removed or an account blocked stops working here at once. `lws_authz`
    does not depend on `lws_identity`: without it the argument is NULL.
  - **No authmap link:** `lws_agent_users` (U1) maps this site's agents to their users itself.
- **Also built:** the *LWS identity* tab on the user page (`/user/{uid}/lws-identity`: the agent
  URI, the keys, *Add a key*, *Remove*), for the user with *Manage own LWS agent keys* while they
  have an agent, and for *Administer LWS agents*; the *Agent identities* settings tab; Drush
  commands `lws:agent:show`, `lws:agent:key-add`, `lws:agent:key-generate` (which prints the
  private JWK once and stores only the public key), `lws:agent:key-delete` and
  `lws:agent:provision`. A user's keys are deleted with the account; a storage it controlled stays.
- **Verified:**
  - kernel tests of the document, its serving, local resolution, key rules, provisioning, the
    pages' access and the key forms, and a sign-in: an agent's self-signed credential exchanged
    at this site's authorization server for a token to a storage it controls, with no HTTP
    request, refused once the key is removed, has expired, or the account is blocked;
  - on the development site, through Apache: the document, a `404` for an unknown agent, a
    provisioned storage, and the same sign-in with a key from `lws:agent:key-generate`, over HTTP;
  - 686 tests (29 of them new) pass on SQLite, MySQL 8.4, MariaDB 11.8 and PostgreSQL 17, and phpcs
    and phpstan (level 8) are clean.

**U1 (optional add-on). `lws_agent_users`.**

- **Scope:** the authmap mapping, both provisioning modes, role assignees, blocking, the bypass
  permission and pruning ([§7.5](#75-lws_agent_users-lws-agents-as-drupal-users-optional-add-on)).
- **Exit:**
  - functional tests for each mode;
  - a blocked user's token gets `403`;
  - a change of role membership takes effect on the next request;
  - a bearer token never reaches a non-LWS route as the mapped user.

**Done** (decided 2026-10-09: `link_only` by default, Q9). Differences from §7.5:

- **Built as planned:**
  - **The link:** the externalauth authmap, provider `lws`, authname `sha256:` and the hex SHA-256
    of the agent URI, and the URI itself in the user field `lws_agent_uri`, which administrators
    of users edit on the user form (with a constraint: an absolute URI, no other user's, and not
    one of this site's own agents) or Drush sets. The field is the source; user hooks keep the
    authmap in step, and externalauth drops the entry with the account.
  - **What the user makes of the agent,** read on every request, so a change counts from the
    next: its roles as groups, `{base URL}{prefix}/roles/{role}` (the reserved segment `roles`;
    `authenticated` included), which `PolicyAccessDecision` and `PolicyEvaluator` match as
    assignees; a blocked user denied everything, not even as a controller; and the restricted
    permission *Bypass LWS access policies* (`bypass lws access policy`) as a controller of every
    storage, Control included. No other Drupal permission counts. User 1 has the bypass, as it
    has every permission, so with `lws_identity` user 1's own agent controls every storage unless
    the site turns the super user off, and its keys matter as much as the account's password.
  - **The mapped user is the current user** of the agent's LWS requests (`AgentUserSession`), and
    only there: `LwsBearerProvider` applies in the LWS URL space alone, and is not a global
    provider. It never starts a session: core records a session's user only at login.
  - **`provision` mode:** the first valid token of an agent without an account makes one through
    `ExternalAuth::register()`: no password or e-mail address, the name `lws-agent-` and 24 hex
    digits of the URI's hash, the configured roles but never an administrator role, and the flag
    field `lws_agent_provisioned`. Two first requests at once make one account: the second finds
    the first's. Such an account cannot log in: the login form clears its user ID after the
    password check, so it fails as a wrong password does and counts against the flood limits.
  - **Pruning** on cron, when `prune_after_days` is set: provisioned accounts unseen for that long,
    50 a run, cancelled with `user_cancel_reassign` in a batch run in one pass. "Seen" is core's
    `access` time, which `UserRequestSubscriber` updates as the agent's user is the current user;
    an account never seen counts from its creation. The status messages the cancellation leaves
    are removed, as automated cron would show them to whoever's request ran it.
- **Built differently:**
  - **The seam.** `lws` defines `AgentUsersInterface::find(agent, provision)`, which
    `lws_agent_users` provides as the service of that name; `LwsBearerProvider` and lws_notify's
    `Subscriptions::agentOf()` take it as an optional argument, so subscribers are judged as their
    user is at the change and at delivery. What the user makes of the agent travels on the agent:
    `RequestingAgent` gained `groups`, `blocked` and `controlsEveryStorage`, so the access
    decision still decides from the agent and the policies alone.
  - **This site's agents** (`lws_identity`) act as their users without an authmap entry: the
    agent URI names the user's UUID. So they keep working with an external agent linked to the
    same user, beside the limit of one authmap entry per user and provider. A blocked user's own
    agent is found still, so that it is barred, while its document is gone.
  - **Provisioning limits:** authorization servers by issuer (the token's `iss`; a storage's own
    server signs every token it issues, whoever the agent is), agent URI prefixes rather than
    patterns, and a new limit of accounts per hour for the whole site (100 by default, through
    the flood service). With self-signed DIDs anyone can mint agents, each with a token from this
    site's own server; the limit bounds what that costs. An agent over a limit goes on as an agent.
  - **Blocked agents get `403` everywhere in the URL space**, from a request subscriber after
    authentication, for what needs no access decision too: a storage description, an access
    request, a URL that names nothing. Their tokens stay valid, so unblocking lets them in again.
  - **Attribution** needed `lws_storage`: content files were saved as Anonymous's (`uid` 0), and
    are now the current user's (still Anonymous for an agent without `lws_agent_users`; the
    administrator on administration pages). When a user is deleted, `lws_storage` gives the LWS
    files to Anonymous: core leaves them naming a user who is gone.
- **Not built:** Group module memberships as assignees (`…/lws/groups/{id}`, reserved); a
  status-report entry for provisioning without limits. Accounts made for agents can still be
  logged into by an administrator's one-time link (`drush uli`), which is the administrator's to
  use.
- **Also built:** the *Agent users* settings tab; Drush commands `lws:agent-users:link`, `unlink`,
  `find` and `prune`. Uninstalling removes the links; the accounts stay, without passwords.
- **Verified:**
  - kernel tests, through the HTTP kernel, of both modes; a change of roles counting from the next
    request; a blocked user's token getting `403` everywhere (its own storage, the description, a
    URL that names nothing) and let in again, unblocked, with the same token; the bypass, and
    Drupal permissions giving nothing else; the token outside the LWS URL space, and no session;
    attribution; the field's rules and access; the provisioning limits; the login refusal; pruning
    and the last-seen time; the settings form; uninstalling; this site's own agents; subscribers;
  - on the development site, through Apache: a role policy letting a user's own agent in, `403`
    once the user is blocked and `200` again unblocked with the same token, a file it wrote owned
    by the user, no `Set-Cookie`, and `403` for `/user/{uid}` and `/admin/people` with its token;
    and the Drush commands;
  - 702 tests (16 of them new) pass on SQLite and MariaDB 11.8, and the new ones on MySQL 8.4 and
    PostgreSQL 17; phpcs and phpstan (level 8) are clean.

### Re-baselines

**R1. The drafts of 19 October 2026.** The core Working Draft `WD-lws10-core-20261019`
(`w3c/lws-protocol` @ `9a08ff6`) and the authentication suites' Working Drafts of 15 October, which
changed only wording ([§2](#2-specification-baseline)). Touchstone, re-baselined the same day
(its D-0100), failed only the `401` challenge against the site as it was, 14 MUST tests; it found
moving inapplicable, with no `MoveResource` described, and Turtle containers too (`406`).

**Done.** In three parts:

- **Authorization server discovery** (#256, [§6.7](#67-protected-resource-metadata-and-the-401-challenge)):
  - every `401` names, as `resource_metadata`, the protected resource metadata of the URL
    requested, built in one place (`BearerChallenge::unauthorized()`), and links to the storage;
  - `lws_authz` serves that metadata at `/.well-known/oauth-protected-resource` followed by any
    path, through a path processor as for the URL space, to anyone and alike for every URL of a
    storage; the status report checks that the web server sends it there for a site below the root;
  - `as_uri` and `realm` still follow, for clients of the earlier drafts, unless
    `lws_authz.settings:legacy_challenge` is off (update 11005); `Authentication`'s `realm` and
    `asUri` became `storageUri` and `issuer`;
  - an access token's `aud` needs to include the storage URI, no longer to be it alone.
- **The LWS profile** (#253, [§12](#12-spec-interpretation-decisions) rows 18 and 19): `profile`
  read as a list of URIs; `ld+json` chosen for a container, and for the listings that are
  containers, only when no profile or the LWS profile is asked for, and then named in
  `Content-Type`. No Turtle or other RDF syntax (`406`), as before.
- **Moving resources** (#237, [§5.8](#58-moving-resources), [§12](#12-spec-interpretation-decisions)
  rows 22 to 28): a change of `up` in a linkset moves the resource, and its members with it;
  `lws_storage.settings:move_applies_to` (both kinds by default), the `MoveResource` capability,
  `301` from former URIs (the new table `lws_resource_move`, update 11002), and `Move` activities.

**Not built:** Turtle, TriG, N-Triples and N-Quads for containers, which need a JSON-LD 1.1
processor; types `lws_index` read from the Turtle content of a moved container's members are not
re-read with their new URIs until `drush lws:index:rebuild`.

- **Verified:**
  - kernel tests of the challenge (encoded paths, queries, a base URL with a path, the legacy
    parameters), the metadata (the same for existing, absent and private URLs, a bad Authorization
    header, CORS), audiences, profile negotiation, and of moves: the draft's examples, containers
    with members, refusals, authorization, `301`s, notifications, the type index and projections;
    a client-side check follows `resource_metadata` with `ebremer/lws-client`'s own classes;
  - Touchstone (its D-0100 baseline), run on Docker Desktop against its `lws-drupal` target image
    built from this step: conformant, 210 passed, 0 failed, 11 inapplicable, the move tests among the
    passed; before this step, on the conformance host, 188 passed, 14 failed, 19 inapplicable;
  - 764 tests (53 of them new) pass on SQLite, MySQL 8.4, MariaDB 11.8 and PostgreSQL 17; phpcs
    and phpstan (level 8) are clean.

**R2. The drafts of 9 November 2026.** The core Working Draft `WD-lws10-core-20261109`
(`w3c/lws-protocol` @ `db64f56`; the Working Draft of 23 October carried #263 alone) and the SAML
suite's of the same day, which fixed its example's XML. One normative change, #263: a create in a
container that does not exist is no longer "MUST 404 unless another status code is more
appropriate" but the *Target Not Found* outcome, `404`. The status table gains `401`, `403` and
`404`, each with optional RFC 9457 details. A server MAY answer `404` for `403` so as not to reveal
that a resource exists. A create adds one resource to one existing container. #281 made the
section references dynamic, and the section numbers did not change.

**Nothing to build.** The access check judges a URI where nothing exists by the URI, as it would a
resource there. So whoever may create there (the storage's controllers, an agent within a policy,
or the public within one) reaches `post()`, which answers `404` for a missing container. There is no
create-by-`PUT`, and nothing is created on the way. Whoever may not is refused as at any URI there:
`403`, `404` with `conceal_existence` (the new MAY, which §8.5 already allowed for deletes), `401`
with the challenge without a token. The references to that setting now cite §8.7.

- **Verified:**
  - a kernel test, `PolicyAccessTest::testCreateInMissingContainer`: the core's example, and every
    one of those agents, with and without concealment; it passed against the code as it was;
  - Touchstone master `14f315e` (its D-0111 baseline, these drafts: the two create-in-missing-
    container tests retired), on the conformance host against `main` `4ee4a5c`: conformant, 208
    passed, 0 failed, 11 inapplicable, `status-404-instead-of-403` (MAY) passed;
  - 765 tests pass on SQLite, and the new test's file on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17;
    phpcs and phpstan (level 8) are clean on the changed files.

**R3. The drafts of 30 November 2026.** The core Working Draft `WD-lws10-core-20261123`
(`w3c/lws-protocol` @ `81768d3`, as it stood on 30 November), the authentication suites' of 16
November (wording, and terms from the new profile), and the editor's drafts of the **LWS OAuth
Profile**, the vocabulary, the index services and the webhook suite. Three changes are normative
for a storage, and each needed code:

- **#307, JSON-LD in the LWS profile.** `application/ld+json; profile="https://www.w3.org/ns/lws/v1"` replaces
  `application/lws+json` wherever the drafts named it: container representations, subscription
  requests and responses, webhook deliveries, access requests and grants, and the index services'
  answers; a server MUST include the profile parameter in `Content-Type`. `MediaTypeNegotiator`
  gives a type it chose without a profile named the server's first profile for it, so JSON-LD in
  the profile names it whether or not the client asked; containers, the access and notification
  services and the index offer `application/ld+json` first, then `application/lws+json`, then
  `application/json`, and entries (an access document, a subscription) are in the profile too.
  Deliveries are signed as the new type. Request bodies are taken in all three.
- **#306, `application/cid`.** The storage description is offered as `application/cid` first, then
  `application/lws+cid`, `application/ld+json` and `application/json`.
- **#277, representations.** `ResourceLinks::describe()` gives a data resource
  `"representations": [{"format", "size"}]`, the one representation it is stored in, in place of
  its own `format` and `size`; listings, search results and the access and notification services'
  members alike.
- **#299, the LWS OAuth Profile.** Core's Authentication (§4) and Authorization (§5) moved, with
  their numbering, into `lws10-oauth`; core requires a server to conform to it and allows other
  authorization mechanisms. No behaviour changed. Every citation of them now names the profile, and
  every other core citation moved down by one section (§9.2 is §8.2, §11 is §10, and so on); a
  number of citations that had been left at the numbering of 5 October 2026 were corrected too.

**The earlier drafts' media types are still answered.** A client that ranks `application/lws+json`
or `application/lws+cid` strictly above the current type gets the same document under that name
(`Drupal\lws\Http\EarlierMediaType`), and `application/lws+json` bodies are accepted, so that
clients of the earlier drafts keep working. `ebremer/lws-client` `d3202ec` (the same drafts) is
needed for `MediaType::LWS_JSONLD` and `MediaType::CID`.

- **Verified:**
  - 772 tests pass on SQLite (`StorageHttpTest::testMemberRepresentations`,
    `MediaTypeNegotiatorTest::testNoAcceptHeader` and five negotiation cases are new; the profile, storage description, access, notification and index tests follow
    the new types), and the eight changed kernel test files on MySQL 8.4, MariaDB 11.8 and
    PostgreSQL 17; phpcs is clean, and phpstan (level 8) on the changed files;
  - Touchstone master `3d81dd9` (its D-0115 baseline, these specifications: 221 tests), locally
    (`run-all.sh --no-build`, the target image built from this branch with lws-client `d3202ec`'s
    PHP library over it): its first run found that a request without an `Accept` header got
    `application/ld+json` without the profile (a subscription's response, a type search), which the
    kernel tests could not see, as `Request::create()` always sets one; fixed, and run `e0e7d18f`
    is conformant: 209 passed, 0 failed, 12 inapplicable.

**R4. The specifications of 3 December 2026.** The core Working Draft `WD-lws10-core-20261203` and
the OpenID Connect suite's `WD-lws10-authn-openid-20261203` (`w3c/lws-protocol` @ `c301ba4`), and
the editor's drafts at that commit of the LWS OAuth Profile and of two new documents
([§2](#2-specification-baseline)). The SAML and SSI-CID suites, the webhook suite, the index
services and the vocabulary did not change. Three changes, two of which needed code:

- **#310, access requests and grants leave the core.** Core §10 moved word for word into two
  editor's drafts, with the terms access grant, access profile and access request:
  - the **LWS Access Requests and Grants** (`lws10-access`): discovery, the request and grant
    documents, their JSON-LD, the endpoints and notifications, with the security and privacy
    considerations that were core §15.2 and §16.1;
  - the **LWS ODRL Access Profile** (`lws10-odrl-profile`): core §10.3, the `AccessPolicy` that
    is this design's policy model [D5], with the considerations about the assignee and client
    constraints.

  No behaviour changed. Every citation names the new documents: core §10.1 is now lws10-access
  §4, §10.2 is §5, §10.4 is §6, §10.5 is §7 and §10.6 is §8; §10.3.2 is lws10-odrl-profile §5
  and §10.3.5 is §8. Every core citation from LWS Media Type on moved down by one section
  (§11.1.3 is now §10.1.3, and Privacy §16.2 is §15.1).
- **#315, the ID Token's `aud` MUST include the client identifier**, where it SHOULD, after OpenID
  Connect Core §3.1.3.7. The OpenID suite required `azp` in `aud` only of providers that waive
  this authorization server as the audience (`require_as_audience` off, `--any-audience`). It now
  requires it of every ID Token, and this server too where the provider's setting asks for it
  ([§12](#12-spec-interpretation-decisions) row 10). An ID Token that names only this server,
  which was accepted, is now refused. Keycloak's ID Tokens name their client, and so do
  Touchstone's. The form, the settings page and `lws:op:add`/`lws:op:list` say so.
- **#312, the `https` subject identifier type.** `subject_identifier_types_supported` lists URI
  scheme names (`"https"`, where the text suggested `"https:"`). An authorization server MUST
  support the `https` type, and the member, when present, MUST include `"https"`. The metadata
  already spelled it `"https"`, from the suites, but listed nothing when no suite was enabled.
  Now `"https"` comes first whatever the suites ([§12](#12-spec-interpretation-decisions) row 29).

- **Verified:**
  - 774 tests pass on SQLite (`OpenIdTest`'s refusals of an ID Token that names only this server
    and of one that names another client are new; `TokenExchangeTest` expects `["https"]` with no
    suite). The first full run failed two cases of `TokenExchangeTest::testCredentialFaults`, "issued
    in the future" and "not yet valid": their data provider took `time() + 600` when the suite
    started, 13 minutes before them on a loaded machine. Its provider and `OpenIdTest`'s now give
    times relative to when the test runs, and both files pass again;
  - `OpenIdTest` and `TokenExchangeTest` on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17; phpcs and
    phpstan (level 8) are clean;
  - Touchstone master `f236958` (its D-0127 baseline, these specifications, with D-0128's format
    0.20.0: 262 tests), locally (`run-all.sh --no-build`, the target image built from this branch):
    run `0247d683` is conformant, 238 passed, 2 failed, 22 inapplicable. The new MUST,
    `authz-metadata-subject-identifier-types-include-https`, passed. The two failures are SHOULDs
    added on 1 December (D-0121, D-0122), after R3's run, and not about these drafts:
    - `move-preserves-identifier` asks every storage that moves resources to keep their
      identifiers, which this one does not, by decision ([§12](#12-spec-interpretation-decisions)
      row 22);
    - `error-problem-details-416`: the `416` for an unsatisfiable range was not problem details
      (`application/problem+json`). Fixed after the run: `ContentResponse` sends problem details,
      with `instance` and their own type and length, in place of the content's
      (`ResourceOperationsTest::testRanges`). Run `506ada62`, from the image built again, is
      conformant: 239 passed, 1 failed (`move-preserves-identifier`), 22 inapplicable.

**R5. The editor's drafts of 14 December 2026.** `w3c/lws-protocol` @ `dee55cc`: one change since
R4, #323, which reorganized how LWS Core presents metadata, and the vocabulary's two new terms for
it. The OAuth Profile, the authentication suites, lws10-access, lws10-odrl-profile, the webhook
suite and the index services did not change (11 December's `c7b30d0` changed only
`Implementations.md`). The core has a section on **Metadata** of its own, §8, before Operations,
so every section from Operations on is numbered one higher: create is §9.1, read §9.2, update
§9.3, delete §9.4, moving §9.5, the status table §9.6, notifications §10, LWS Media Type §11,
security §15 and privacy §16. Every citation names the new numbers. Old §8.1, "Resource metadata",
gave way to §8.1, the linkset resource, and §8.2, the auxiliary description resource:

- **The auxiliary description resource** (§8.2): every container and data resource has one, made
  and deleted with it, available as `text/turtle`, for clients to attach arbitrary RDF about the
  resource. It is at `{s}/description/{uuid}`, beside the linkset
  ([§4.1](#41-layout)), and served by `AuxiliaryDescriptionController`: `GET`/`HEAD` in Turtle,
  `PUT` of a Turtle document that must parse, kept as written in a table of its own
  ([§5.1](#51-entities)), up to 1 MiB and within the quota; no `PATCH`, `POST` or `DELETE`
  ([§12](#12-spec-interpretation-decisions) row 34). Until a client writes one it is the empty
  graph, so existing resources have theirs at once. Access to it is access to the resource, and
  subscribers to the resource hear of a change to it as an `Update`. The optional `ExposedMetadata`
  capability, which would show properties of descriptions in listings, is not offered (row 35).
- **Read-only server-managed links** (§8.1.1): `linkset` (the linkset itself), `describedby` (the
  description) and `lws#storage`, once each in every linkset, anchored at the resource. The linkset
  document now has all three, and every link context object its `anchor`. A write that changes
  one, adds a target or an attribute, or (in a `PATCH`) removes one, is refused with `409`; a
  `PUT` may leave them out (row 31). `describedby` was a relation like any other, which clients
  set; it is the server's now, and update 11003 moves the targets clients had set into the
  descriptions, as `wdrs:describedby` triples (row 30). `Link` headers that name it on a create
  or an update are ignored, as for the other server-managed relations.
- **User-defined links about other contexts** (§8.1.3): a linkset may hold link context objects
  whose anchor is not the resource. They are kept, in the new field `anchored_links`, and listed
  after the resource's own context, which stays at `/linkset/0`. A link context object that tried
  to make a server-managed relation, `type` among them, about another context is refused with
  `409` (row 32); one whose anchor is not a URI reference, with `422`.
- **Every link in `Link` headers** (§9.2): every read of a resource, a `304` and a create's `201`
  send every link of its linkset, the links clients set too, with their target attributes (row 33
  limits their size to 8 KiB), and those about other contexts with `anchor`. Before, only the
  server-managed links and the types were sent.

lws_index indexes the relations clients set, as lws10-index derives them from the `Link` headers
they send: no longer `describedby`, which a type search may still name but which now finds nothing.
lws10-index's own example of such a search, and core's example of a linkset `PUT` (§9.3), still
show `describedby` set by a client; both are left over from before #323.

- **Verified:**
  - 791 tests pass on SQLite (`AuxiliaryDescriptionTest` is new; `MetadataAndPatchTest` tests
    the read-only links, links about other contexts, the `Link` headers and their limit;
    `DeliveryTest` a description's `Update`). The kernel tests of `lws_storage`, the type search
    and indexer tests, `DeliveryTest`, `MoveNotificationTest` and the projection tests, 203 in
    all, pass on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17; phpcs and phpstan (level 8) are clean;
  - update 11003 on a site of `190de7a` with `describedby` links set by clients (the Touchstone
    target image of 3 December, then this branch's on the same database and files, whose
    `drush updatedb` ran it): the targets went to the descriptions as `wdrs:describedby` triples,
    `license` stayed, the index lost its `describedby` rows, and the quota counts the
    descriptions;
  - Touchstone `7795d2a` (its D-0127 baseline, the specifications of 3 December, which #323
    postdates), locally (`run-all.sh --no-build`, the target image built from this branch): run
    `3e65ffa2` is conformant, 235 passed, 1 failed (`move-preserves-identifier`, a SHOULD, by
    decision, row 22), 26 inapplicable. Four of lws10-index's MAY tests that passed in R4's run
    are inapplicable now: they set `describedby` through the linkset, which is refused (`409`), as
    #323 asks. Touchstone has no tests of #323 yet.

**R6. The editor's drafts of 15 December 2026.** `w3c/lws-protocol` @ `c7e94f0`: two changes
since R5, which leave LWS Core as it was but for one word (#325: a server conforms to the OAuth
Profile's requirements for a *resource* server) and keep every section number of the documents
they change, but for lws10-odrl-profile's.

- **#325, the realm of a `401`** (LWS OAuth Profile §5.2.1, §5.2.5.1, §5.2.6.2;
  [§6.7](#67-protected-resource-metadata-and-the-401-challenge)): the OAuth Profile no longer
  depends on LWS Core. A challenge MUST carry `realm`, the realm URI of the URL requested, to
  which the audience of a token for it is restricted; a client asks for a token with the URL it
  requested as `resource`, and checks that the token's `aud` includes the realm, instead of
  reading the storage description; the authorization server MUST work out the realm of the
  `resource`, put it in `aud`, and refuse one of no realm it issues tokens for with
  `invalid_target`.
  - Every `401` names its storage as the realm (`BearerChallenge::unauthorized()`), first, as the
    draft's example has it; `as_uri` alone is left to `lws_authz.settings:legacy_challenge`. The
    `Link` to the storage stays, as core §6.1.2 asks of every `GET` and `HEAD`.
  - The token endpoint (`TokenExchange::realm()`) takes any URL where a storage of the site that
    trusts it serves something, or could, and the storage URI with or without its slash, which
    clients of the earlier drafts send; the token's `aud` is the storage URI, the realm, whatever
    form was sent (it was the `resource` as given). A fragment, a malformed path, or a place where
    nothing can be is `invalid_target` ([§12](#12-spec-interpretation-decisions) row 37).
  - Token validation did not change: `aud` must include the storage URI, the realm.
- **#324, the access profile is a valid ODRL profile** (lws10-odrl-profile, whose sections are
  renumbered: policies §4, actions §5, assignee §6, assigner §7, targets §8, constraints §9,
  refinements §10, context §11, terms §12, security §13, privacy §14):
  - **the policy model** ([§6.5](#65-policy-model-and-the-pdp)): the unit the PDP enforces is the
    profile's permission (`Permission`, which replaced `AccessPolicy`), with targets (`Target`):
    single resources, which cover themselves alone, a container without what it contains, and the
    `AssetCollection`s of containers, which cover everything in them, refined by `format` and
    `type` (`Constraint::REFINEMENTS`); constraints are on the `client`, the `purpose` and the
    `dateTime` (`Constraint::CONSTRAINTS`). `lws_policy` keeps one permission, its targets in the
    new JSON field `targets`;
  - **the documents** ([§6.6](#66-access-requests-and-grants-lws10-access)): each item of an
    `access` is an ODRL policy (`PolicyParser::parsePolicy()`), a `Request` or an `Agreement`,
    with the profile's URI as its `profile`, a `uid` the server gives when there is none, and
    permissions, which name their `assigner` in a grant; right operands in their JSON-LD form,
    strictly; the `@context` includes `https://www.w3.org/ns/lws/odrl/v1`; and the access services
    conform to `https://www.w3.org/TR/lws10-odrl-profile/`. Approving a request makes its
    Requests the grant's Agreements, granted by the storage's controller (rows 38 to 46);
  - **the administration**: the Share form, `lws:policy:add` and projections' public policies
    make a container's URI its asset collection, and a kind a `type` refinement
    (`Permission::document()`); the access page and `lws:policy:list` show targets and
    refinements;
  - **update 11006** (`EarlierProfile`) rewrote what was stored with the earlier profile: each
    policy's target type and values became targets (a container's URI, or the storage's, the
    collection of the container, or of the root; a data resource itself; a target type other than
    StorageResource a type refinement), and its constraints their JSON-LD form, keeping `format`
    and `type` as constraints, so that it permits what it did; each stored request and grant got
    ODRL policies with `uid`s, the profile's context, and in a grant the controller who made it as
    the assigner. The columns `target_type` and `target_values` were dropped. Documents in the
    earlier form are refused now (row 43).

  One permission does differ from the policy it was: one of a Container target type with
  `create`, which let any resource be created in its containers, now lets only containers be
  created there, as a `type` refinement judges the resource created (§10). A storage's
  administrators can give such permissions again without the kind.

**Not built:** the purpose of a request (D7); prohibitions, obligations and duties, which are
refused (row 41). The step needs nothing new of `ebremer/lws-client`: the profile's terms are
this module's own (`OdrlProfile`).

- **Verified:**
  - 823 tests pass on SQLite (`PolicyParserTest` and `EarlierProfileTest` are new, with
    `ProfileUpdateTest`, which builds the schema and data of R5 and runs update 11006;
    `PolicyEvaluatorTest`, `AccessServiceTest`, `PolicyAccessTest`, `TokenExchangeTest` and
    `StorageAuthorizationTest` test the rest). `ProfileUpdateTest`, `AccessServiceTest`,
    `PolicyAccessTest`, `HardeningTest`, `MoveTest`, `AuxiliaryDescriptionTest`, the type index and
    search tests, `DeliveryTest` and `ProjectionTest`, 76 in all, pass on MySQL 8.4, MariaDB 11.8
    and PostgreSQL 17; phpcs and phpstan (level 8) are clean;
  - update 11006 on the development site, a site of R5 whose policies had each target type, the
    storage URI and a `format` constraint among their targets, with an access request and a grant
    of R5 added: the policies kept what they permit, the columns went without leftovers for field
    purging, the documents became Requests and Agreements, and the request was then approved;
  - Touchstone `7795d2a` (its D-0127 baseline, the specifications of 3 December, before both
    changes), locally (`run-all.sh --no-build`, the target image built from this branch): run
    `4c2c561a`, 205 passed, 11 failed, 46 inapplicable, against 235, 1 and 26 in R5. Every
    difference is Touchstone's access grants and requests, still `AccessPolicy` objects of the
    earlier profile, which are refused (`422`): seven tests of `access/` fail on them, three of
    `core/notifications` and `index/` fail at the grant they begin with, and twenty more that set
    up their access with a grant, or look for the earlier profile's URI in `conformsTo`, are
    inapplicable. The one other failure is `move-preserves-identifier` (a SHOULD, by decision, row
    22). Its challenge tests pass with the `realm`. Touchstone has no tests of #324 or #325 yet.

**R7. The specifications of 18 December 2026.** The core Working Draft `WD-lws10-core-20261218`
(`w3c/lws-protocol` @ `e72696c`) and the webhook suite's editor's draft of the same commit: one
change since R6, #317, which says how a storage advertises the versions of the specifications it
implements. The OAuth Profile, the authentication suites, lws10-odrl-profile and lws10-index did
not change, and lws10-access only in an example.

- **`conformsTo` on every service** (§5.1.1, §5.1.4, §5.1.5, §10.1; lws10-notifications-webhook §9;
  [§5.5](#55-storage-description)): the `StorageRoot` service names
  `https://www.w3.org/TR/lws10-core/`, which it MUST; the `NotificationService` names
  `https://www.w3.org/TR/lws10-notifications-webhook/`, and the `TypeIndexService` and
  `TypeSearchService` `https://www.w3.org/TR/lws10-index/` ([§12](#12-spec-interpretation-decisions)
  row 47), which they SHOULD. The access services named the access profile already, and name only
  that (row 48). The URIs are in `Drupal\lws\Storage\Specification`.
- **Capabilities** have no `conformsTo`, which is OPTIONAL: `MoveResource` is then read as
  the version of LWS Core that the `StorageRoot` names defines it (row 49).
- The new rules for **clients** (a `conformsTo` value is a URI; URIs, services and capabilities a
  client does not know are ignored) do not fall on these modules, which read no storage description.

§5.1.5, Specification Versions, is new, so the description's representation is §5.1.6; every other
section of the core that is cited here keeps its number. There is nothing to update on a site: the
description is built for each request, and its entity tag, a hash of it, changes with it. The step
needs nothing new of `ebremer/lws-client`.

- **Verified:**
  - 823 tests pass on SQLite (`StorageHttpTest` asks every service for a `conformsTo` of URIs, and
    the `StorageRoot` for LWS Core's; `SubscriptionServiceTest` and `TypeSearchTest` for theirs;
    `AccessServiceTest` already did). `StorageHttpTest`, `SubscriptionServiceTest`, `TypeSearchTest`,
    `AccessServiceTest`, `ResourceMetadataTest`, `MoveTest`, `ProjectionTest` and both
    `DeliveryTest`s, 102 in all, pass on MySQL 8.4, MariaDB 11.8 and PostgreSQL 17; phpcs and phpstan
    (level 8) are clean on Drupal 11.4.8. On 11.5, which CI had built with since R5, phpstan was not:
    see below;
  - Touchstone `1ca64bf` (its D-0133 baseline, these specifications, 273 tests), locally
    (`run-all.sh --no-build`, the target image built from this tree): run `f0b988b5` is conformant,
    252 passed, 1 failed, 20 inapplicable. Its four new tests of #317 pass
    (`discovery-storage-root-conforms-to` and `discovery-conforms-to-uris`, MUSTs;
    `discovery-additional-services-conform-to` and `webhook-service-conforms-to`, SHOULDs), and so do
    its tests of #323, #324 and #325, which R5 and R6 had none of. The one failure is
    `move-preserves-identifier` (a SHOULD, by decision, row 22); the inapplicable tests are of
    options not offered here, such as SAML, exposed metadata and containers in Turtle.

**After R7: Drupal 11.5.** CI builds its site with the newest Drupal 11, and 11.5 came with Guzzle 8
and deprecations that phpstan reported, so its PHP 8.3 and 8.4 jobs failed from R5 on, before their
tests; the jobs on MySQL, MariaDB and PostgreSQL passed. The module runs on 11.3 and up as before:

- `Pruner` cancels accounts with core's `AccountCancellation` service where there is one, from 11.5
  on, and with `user_cancel()`, which it replaced, before (`DeprecationHelper`);
- `OutboundHttp` opens its buffer with Guzzle's `Utils::tryFopen()`, which throws when it cannot;
- the tests change roles with `grantPermission()` and `revokePermission()`, and their mock HTTP
  handlers answer with the interface's type.
- **Left to do, before Drupal 13:** 11.5 also deprecates committing a transaction by letting its
  object go out of scope, for `Transaction::commitOrRelease()`. `StorageManager`, `AccessRecords` and
  `Indexer` do that, which shows as a notice in the tests and fails none.
- **Verified:** phpcs and phpstan (level 8) are clean and all 823 tests pass on SQLite, on Drupal
  11.5.1 (Guzzle 8.8) with PHP 8.3 and 8.4, and on Drupal 11.4.8 (Guzzle 7.15) with PHP 8.3.
  `PruningTest` deletes accounts by the service on 11.5 and by `user_cancel()` on 11.4. With the real
  client and network, `OutboundHttp` behaves the same on both versions of Guzzle: a redirect is
  followed, a body over the limit is cut off, HTTP and private addresses are refused, and the
  connection goes to the pinned address.

**After R7: deadlocks on Drupal 11.5.** With Drupal 11.5.1 on MariaDB, a few writes answered `500` in
most runs of Touchstone, in different tests each time. A stress test showed worse: some writes were
answered with success and were not in the database.

- **Cause:** loading, saving and charging for an entity write to `cache_entity` in the operation's
  transaction. When such a write meets a deadlock, MySQL and MariaDB roll all of the transaction back.
  Until 11.4, core's `DatabaseBackend` threw the error, and the operation ran again. From 11.5 on,
  `setMultiple()`, `deleteMultiple()`, `invalidateMultiple()` and `deleteAll()` take any error for a
  missing table and send the query again, which then succeeds outside a transaction. What came before it
  is undone. If a callback is added to the transaction later, core throws ("Root transaction end
  callbacks can only be added when there is an active transaction"), hence the `500`. If not, as after
  `StorageManager::charge()`, which comes last, nothing notices.
- **The cache throws conflicts:** inside a transaction, `ConflictAwareDatabaseBackend` tries each write
  itself first, and throws a conflict (`TransactionConflict`) at once. Every other error is left to
  core, which makes a missing table. `LwsServiceProvider` gives `cache.backend.database` a factory that
  makes these bins, unless the site has put another class there. This holds for every bin in the
  database, and for other modules' transactions too: they get the error that they got until 11.4.
- **A deadlock inside an entity save:** the save's savepoint goes with the transaction, but PDO still
  takes the transaction for open. Core fails to roll back to the savepoint (error 1305), which hides
  the deadlock and leaves the savepoint on core's stack, so rolling back the operation's transaction
  fails too. `TransactionConflict` now knows that error. It is safe to run the work again then: a
  statement that had succeeded after the deadlock would have told PDO that there is no transaction, and
  core would not have looked for the savepoint. `RetriedTransaction` then voids core's stack, which
  core means for its drivers; they do not do it here.
- **One retry for all:** `RetriedTransaction` has what `StorageManager` and `Indexer` each had, and
  `AccessRecords` uses it as well, whose grants and deletes ran once.
- **Not done:** turning off the persistent cache of this project's entity types. It would avoid most of
  these deadlocks, but existing sites would need an update in four modules, and core's `file` entities,
  which are saved in the same transactions, would still meet them.
- **Verified:** twelve writers for a minute on Drupal 11.5.1 and MariaDB 11.8.10. Before: 24,598
  operations, 2,026 of them answered with success and not stored, one for each deadlock in the cache.
  After: 23,096 operations, none of them lost, and 37 refused as conflicts after three attempts. In six
  runs of Touchstone there were 31 deadlocks, 15 of them in an entity save, and no `500`; all six were
  conformant. `DeadlockTest` makes real deadlocks with a second process on MySQL and MariaDB. All 838
  tests pass on Drupal 11.5.1 with SQLite, MySQL 8.4 and PostgreSQL 17, and on 11.4.15 with SQLite and
  MariaDB 11.8. On 11.5.1 with MariaDB one failed, `TokenExchangeTest::testExchange`: it counts a second
  too few when the clock ticks between a credential and its token. It does so without this change too,
  about once in 130 runs either way.
  Drupal 11.3 has the same cache classes as 11.4, and was not run: Composer refuses its releases, which
  all have security advisories.

**After R7: Drupal 12, and no longer Drupal 11.** Drupal 12.0 came on 11 December 2026. 11.3 has had no
support since that day, and 11.4 gets security fixes only until April 2027. The modules now ask for
Drupal `^12` and PHP 8.5, and `64ca385` is the last version for Drupal 11.

- **The commands are Drupal's.** Drush 15, the only Drush for Drupal 12, has no `drush` command and does
  not find modules' Drush commands: it adds its own to Drupal's console, `dr`. The 30 commands are Symfony
  commands now, in each module's `Command` namespace, with the names, arguments and options they had. Each
  class has several, one per method; Drupal finds only classes that are one command by themselves, so the
  modules' services tag each method `console.command`, and a test compares the tags with the attributes.
- **What differs in them:** lists are tables, or `--format=csv` or `--format=json` with every field
  (`ListFormat`), without Drush's other formats and its `--fields`; messages go to standard error, except
  the answer of `lws:agent-users:find`, which is output now; `lws:storage:delete` deletes without being
  asked only with `--yes`, and fails when it deletes nothing; a number that is none, such as
  `--quota=1G`, is refused, and was cut off at its digits before.
- **The end of a command:** `dr` ends without ending the kernel, so services with changes left to announce
  are not destructed, as they were under Drush. Content saved by any command, cron's among them, would
  have been projected and announced to nobody. `StorageManager`, `Projector` and `Notifier` therefore
  also listen to the console's `TERMINATE` event, in the order they have at the end of a request.
- **The database cache** hides deadlocks in Drupal 12 as in 11.5, so `ConflictAwareDatabaseBackend`
  stays. Twelve writers for 25 seconds, on Drupal 12.0.1 and MariaDB 11.8.10: without it 9,533 operations
  were reported as done and 1,315 of them were not in the database, one for each deadlock in the cache;
  with it 6,539 were, and none was missing. Seven of the writers stopped early at a conflict that the
  retries did not settle, as they should.
- **Gone:** `Pruner`'s way for Drupal before 11.5 (`user_cancel()`).
- **Tests:** Drupal's packages have no tests since 12.0, so CI's site has `drupal/core` from source.
  PHPUnit 12 takes a mock without expectations for a mistake; those are stubs now. Drupal 12 needs
  PostgreSQL 18, which CI has now.
- **Left to do, before Drupal 13:** as above, transactions committed by going out of scope (also after
  `commitOrRelease()`, Drupal runs what waits for a commit only once the transaction's object is gone);
  and native return types for the methods that implement interfaces of Drupal, which Symfony's
  `DebugClassLoader` asks for in the tests.
- **Verified:** on Drupal 12.0.1 and PHP 8.5, phpcs and phpstan (level 8) are clean, and all 859 tests
  pass with SQLite, MySQL 8.4, MariaDB 11.8 and PostgreSQL 18, but for the one or two that each skips as
  another database's. The three tests of what a command changes fail without the `TERMINATE` listeners.
  Touchstone gives a new site, and a site made on Drupal 11.5.1 and updated, what it gives Drupal
  11.5.1: 271 of 291 tests passed, 1 failed (a SHOULD), 19 do not apply. Not seen running: the DDEV
  setup, and CI on GitHub.

### Build order and milestones

```
Step 0 ─ S1 ─ A1 ─ S2 ─ S3 ─ S4 ─ A2 ─ A3 ─ A4 ─ S5 ─ A5 ─ (S6 notify) ─ (S7 index) ─ (I1 identity) ─ (U1 agent users) ─ (S8 projection) ─ R1 ─ R2 ─ R3 ─ R4 ─ R5 ─ R6 ─ R7
            │              │         │              │
           M1             M2        M3             M4
```

| Milestone | After | What works |
|---|---|---|
| **M1** | S1 + A1 | A read-only storage protected by tokens from a trusted external AS |
| **M2** | S2–S4 | Full core CRUD, containers, pagination and linksets: the bulk of Touchstone `core/*` |
| **M3** | A2 | A self-contained LWS stack: Drupal issues its own tokens (SSI-CID) |
| **M4** | A3–A4 + S5 | Multi-agent policy, grants and requests; hardened. **First tagged release (1.0.0-alpha1)**, on GitHub (Q8) |

M5 and later cover the remaining suites and the optional modules.

A1 comes **before** S2, so that every write path is built and tested under real authorization from
the start. Nothing gets a temporary "open" mode that later has to be removed.

---

## 11. Testing and conformance

| Layer | Tooling | Covers |
|---|---|---|
| Unit | PHPUnit (`UnitTestCase`) | Path parser, preconditions, cursors, JSON Patch, policy evaluator, constraint operators, JWT claim checks, SSRF guard, ETag derivation |
| Kernel | `KernelTestBase` (SQLite, MySQL, MariaDB and PostgreSQL) | Entity schema and indexes, containment integrity, transactions and rollback of content files, file usage and clean-up of superseded files, `hook_file_download()` denial, policy storage, grant ⇄ policy atomicity |
| Functional | `BrowserTestBase` + Guzzle (as JSON:API's tests do) | Every row of [§5.2](#52-operations) and [§6](#6-authorization-module-lws_authz); headers checked exactly |
| Golden samples | `lws-client/conformance/fixtures/responses/*.json` | The server's storage description, container page, linkset, OAuth and problem responses have the shapes the clients expect |
| Client end-to-end | `ebremer/lws-client` (dev dependency): `php/examples/quickstart.php`, `php/tests/InteropTest.php` | The 13-step interop scenario against a DDEV site. The URL layout ([§4.1](#41-layout)) matches the mock server's, so the scenario runs unchanged |
| Multi-language | `lws-client/driver` adapters (`lws-driver/1`) | The same operations from the JS, Java, Python, Go and other clients against Drupal |
| Conformance | **Touchstone** (Docker image / GitHub Action) | 221 server tests, baselined on WD 2026-10-19. Run in CI on every merge to `main` from M2 |
| W3C test suite | `lws-contrib/lws-test-suite` | Run through Touchstone, which maps it; the suite itself is stale against the WD |

The Touchstone target would be registered like this. Credentials come from CI secrets, never this
file.

```yaml
targets:
  drupal:
    baseUrl: https://lws.ddev.site/lws/touchstone/root/
    adapter: env
    capabilities: [Authentication, HarnessIssuedTokens, ReachableFixtures]   # + SamlTrust after A5
    properties:
      cidUrl.alice: https://lws.ddev.site/lws/agents/<alice-uuid>  # or a did:key via didkey.jwk.alice
      cidUrl.bob: https://lws.ddev.site/lws/agents/<bob-uuid>
      fixtures.baseUrl: https://touchstone-fixtures.ddev.site/
```

Set up for this target:

- the `touchstone` storage trusts the harness's AS key through a pinned-JWKS `lws_trusted_as`;
- the storage's page size is set low;
- `alice` is the controller.

---

## 12. Spec interpretation decisions

These are places where the drafts are silent, ambiguous or optional, and the choice this design
makes. Where `lws-server` (the Java implementation) chose differently, that is noted.

| # | Topic | Choice here | Reason / note |
|---|---|---|---|
| 1 | Storage URI vs root container | Distinct: `{s}/` and `{s}/root/` [D2] | Spec example; the client's interop layout; no conneg overloading. *`lws-server` makes them the same URI* |
| 2 | Linkset URIs | `{s}/meta/{uuid}` | Server-managed, collision-free, discoverable only through `rel="linkset"` (§8.1). Spec examples use `….meta`; both conform |
| 3 | Identity hint | `Slug` honoured, sanitised and uniquified | The draft no longer names `Slug` (#224), but clients and Touchstone send it |
| 4 | `PUT` to a missing resource | `404`; there is no create-by-PUT | §9.3 |
| 5 | `If-Match` on writes | Optional (`require_if_match`, default **off**) | Spec SHOULD. *`lws-server` requires it (`428`)* |
| 6 | Policy scope over containers | Recursive for the `AssetCollection` of a container, which covers its descendants [D6]; a single container's URI covers it alone | Since 15 December 2026 the profile says so itself (lws10-odrl-profile §8.1, §8.2). Before, a target URI covered its descendants, which mirrored subscription scope; update 11006 made such targets collections |
| 7 | `purpose` constraint | Fails closed unless a purpose source is configured [D7] | The core defines no way for a request to state a purpose |
| 8 | Grant without `target` | Refused (`422`) | The profile has made `target` REQUIRED since 15 December 2026 (§8); before, it was OPTIONAL, but "everything" or "nothing" were both surprising. Same as `lws-server` |
| 9 | Public and authenticated assignees | `foaf:Agent` (spec); `acl:AuthenticatedAgent` as an extension | The ODRL access profile names only `foaf:Agent` (lws10-odrl-profile §6; core §10.3.3 before 3 December 2026) |
| 10 | OpenID `aud` must include the AS | Yes by default, relaxable per trusted issuer. `azp` must be among the audiences always | The suite requires the client in `aud` (a MUST since 3 December 2026, #315; a SHOULD before), and asks the issuer to add any other target audience, such as an AS; accepting any ID token lets any relying party replay it at this AS |
| 11 | OpenID client | `azp` required | The suite says the ID token MUST use `azp` for the client |
| 12 | Credentials presented directly to the storage | Not accepted; token exchange only | The baseline mechanism. *`lws-server` accepts them by default* |
| 13 | JSON Patch on non-JSON resources | `415` with `Accept-Patch` | §9.3 requires support "minimally"; patching non-JSON representations is ill-defined |
| 14 | `PreferLinkRelations` syntax | `Prefer: include="rel …"` / `omit="rel …"` on linkset reads (step S4, may slip) | The core names the preference, not its syntax; the syntax matches `lws-server` |
| 15 | Denied but existing | `403` by default; `404` when `conceal_existence` is on | §9.4 MUST `403`, MAY `404`; since 9 November 2026 the status table (now §9.6) allows `404` for `403` for every operation |
| 16 | Notification payload for access requests and grants | The core notification data model | lws10-access §8 is marked "needs to align" |
| 17 | Drupal role assignees | Extension URIs `…/lws/roles/{role}` (with `lws_agent_users`) | The access profile allows any URI as an `assignee`; role membership stays inside Drupal and is never disclosed |
| 18 | Containers in RDF media types | Only JSON-LD in the LWS profile (`application/lws+json` before 23 November 2026), and the same document as `application/lws+json` and as `application/json`. `text/turtle`, `application/trig`, `application/n-triples` and `application/n-quads` → `406`, in the profile or not. JSON-LD asked for only in other profiles, JSON-LD's own forms (`…/json-ld#compacted`) among them, is not chosen | The drafts require only JSON-LD in the LWS profile (LWS Profile, Content Negotiation), and a server must not choose an RDF media type it cannot produce the profile in. Turtle isomorphic to the JSON-LD needs a JSON-LD 1.1 processor, which this module does not have ([§1](#1-goals-and-non-goals)). *`lws-server` serves Turtle, N-Triples, RDF/XML, TriG and N-Quads in the profile, derived from the `lws+json` page* |
| 19 | The LWS profile beyond containers | The notification service's listing and the access request and grant services, which are LWS containers, negotiate as containers do. Their entries, the type index and pages of search results are in no profile: JSON-LD asked for in one is not chosen for them, and none is named | The profile is defined for container representations, and lws10-index says a search's `ContainerPage` is not one. *`lws-server` does the same* |
| 20 | `as_uri` in challenges | Still sent, after `realm` and `resource_metadata`, unless `lws_authz.settings:legacy_challenge` is off. `realm`, which went with it until R6, is required since 15 December 2026 | The drafts of 19 October 2026 replaced it but allow other parameters, and clients of earlier drafts look for it. *`lws-server` does the same (`lws.oauth.legacy-challenge`)* |
| 21 | Protected resource metadata of URLs that name no protected resource | `404` for a path that names no storage, a storage without an authorization server, or a place where nothing can be; the same document for every other URL of a storage, whether anything is there or not | Storages are public, so the `404` reveals nothing, and within a storage nothing stored is looked up ([§6.7](#67-protected-resource-metadata-and-the-401-challenge)). *`lws-server` holds one storage, and answers every path alike* |
| 22 | Identifiers of moved resources | Not preserved (`"preservesIdentifier": false`): the URI is the destination's and the name; the linkset URL stays | URIs are derived from paths, as in the draft's second example. *`lws-server` does the same* |
| 23 | Former URIs | `301` to `GET`/`HEAD`, for an agent who may read the resource where it is now, even if it may not read where it was; otherwise as if nothing had moved. Kept until the resource or its storage is deleted; a resource made there takes the URI over | Moving Resources SHOULD `301`; Privacy Considerations: the same access control as the moved resource, or `404` |
| 24 | Destination in another storage | Refused (`409`) | The draft allows refusing it |
| 25 | Name taken in the destination | Another name, as for a taken `Slug` (`a.txt` → `a-1.txt`) | The draft is silent; refusing would make some moves impossible |
| 26 | Relative references in a linkset | `up` targets, the targets of the read-only links and anchors are resolved against the linkset's URL (RFC 9264, RFC 3986 §5); the targets of the links clients set need absolute URIs | The draft's own example uses `/alice/archive/` |
| 27 | Path too long after a move | Refused (`409`), as the destination is too deep | Creates refuse it with `400`, as the request names the nesting |
| 28 | Notifications of a move | One `Move` to a subscriber who may read the resource where it is now; a `Delete` of the former URI to one who could read it only where it was; nothing for what a moved container holds | The draft asks for one `Move`; a subscriber who may not read the new place must not learn it |
| 29 | `subject_identifier_types_supported` | Always sent, `"https"` first, then the types the enabled suites accept; `"https"` even with no suite enabled | The OAuth Profile: an AS MUST support `https`, and the member, if present, MUST include it (#312). With no suite, `subject_token_types_supported` is `[]`, which says that nothing is accepted. *`lws-server` lists `https` and `did:key`* |
| 30 | `describedby` links clients set before 14 December 2026 | Moved into the resource's auxiliary description by update 11003, as `<resource> wdrs:describedby <target>` triples (the resource relative to the description's URL), and dropped from the type index | The relation is server-managed now (§8.1.1), and POWDER's `wdrs:describedby` is what it means; dropping them would lose what clients said |
| 31 | Read-only links in a write | A `PUT` may leave them out (they stay) or repeat them as a `GET` gave them, target attributes left out or not; a changed, added or removed target, or an attribute changed or added → `409` | §8.1.1: "any attempt by a client to modify them is an error and MUST be rejected"; the moving section asks servers to preserve what a client may not change. `409`, as for the other server-managed relations, since the drafts name no status |
| 32 | Server-managed relations about other contexts | Refused (`409`), `type` among them | §8.1.1 and §8.1.2 allow one link of each read-only relation and of `up` per linkset, anchored at the resource, and let servers restrict `type`; issue #334 may relax this |
| 33 | Size of the links clients set | At most 8 KiB as `Link` headers (`Linksets::MAX_LINK_BYTES`; `422` beyond), besides 32 types and 2 KiB a target | §9.2 sends every link with every read, and proxies limit response headers (nginx's default buffer is 4 or 8 KiB) |
| 34 | Operations on an auxiliary description | `GET`/`HEAD` and `PUT`, in `text/turtle` only; no `PATCH`, `POST` or `DELETE` (`405`) | §8.2 requires `text/turtle` and allows others; the operations on auxiliary resources are not specified yet (issue #322). A resource's description lives as long as the resource, so there is nothing to create or delete; `PUT` of an empty document empties it |
| 35 | Exposed metadata | Not offered: no `ExposedMetadata` capability, and listings show no properties from descriptions | §8.2.1 is optional; its example is still to come, and the vocabulary gives `properties` the range `xsd:boolean` |
| 36 | Links about other contexts in `Link` headers of writes | Ignored, on create and with `Prefer: set-linkset`, as before; a `PUT` with `set-linkset` keeps the resource's links about other contexts | Those forms set the resource's own metadata (§9.1, §9.3); links about other contexts are set in the linkset itself (§8.1.3) |
| 37 | The realm of a URL | A storage is one realm: its URI, with its slash, is the realm URI of every URL in it. A token request's `resource` belongs to it when it is the storage URI (with or without its slash, as clients of the drafts before 15 December 2026 send) or a URL where the storage serves something or could, a query allowed; a fragment, a malformed path or a place where nothing can be → `invalid_target` | OAuth Profile §5.2.1 and §5.2.5.1 (#325) leave the realm to the server; the storage is what a token was for, and is the audience clients of every draft check. A place where nothing can be gets a `404`, never a `401` to name a realm |
| 38 | The `assigner` of a grant made by approving a request | The request's own, if it is a controller of the storage; else the storage's first controller; else the storage URI. Update 11006 gave the grants made before R6 the controller who submitted them, or the same | An Agreement requires one (lws10-odrl-profile §7); a Drupal administrator who approves has no agent URI, and acts for the storage's controllers |
| 39 | A policy without `uid` | Accepted; the server gives it `{document}#policy`, or `#policy-1` and so on for several. A `uid` a client gives is kept, but a grant made by approving a request gives its Agreements their own | ODRL requires a `uid` of every policy (§4.2 refers to it), and the examples derive it from the document's URI, which a client cannot know before the server makes it |
| 40 | The storage URI as a target | As an asset collection's `source`, its root container: everything in the storage. As a single target, refused (`422`) | The storage URI names the storage description, which is no Storage Resource (§8); before R6 a target of the storage URI covered everything, and update 11006 made such targets the root's collection |
| 41 | What a policy cannot say here | `prohibition`, `obligation` and `duty`, and an `action`, `assignee`, `assigner`, `target` or `constraint` given for all of a policy's rules, are refused (`422`) | The PDP enforces permissions alone, and fails closed: a prohibition or duty it ignored, or a policy-level constraint it did not apply, would grant more than the grantor meant (ODRL §2.7) |
| 42 | Right operands | Strict: a node object for a `purpose` or `type` URI, a value object typed `xsd:dateTime` (or its IRI) with a time zone for a `dateTime`, a string for a `format`; for a `client`, a string, as the profile's example has it, or a node object. A URI as a plain string is refused where a node object is due | lws10-odrl-profile §9: a URI MUST be a node object, other values value objects; a string is an `xsd:string`, which an RDF reading would not compare with an IRI |
| 43 | Documents of the access profile of earlier drafts | Refused (`422`, with a hint); those stored were rewritten by update 11006. Stored policies kept their `format` and `type` constraints, which hold as refinements of every target, so that they permit what they did; their documents have them as refinements of their collections | The profile of 3 December 2026 (`lws#AccessProfile`) is no longer defined, and the vocabulary dropped its terms (#324) |
| 44 | `@context` of access requests and grants | Without one, both the LWS context and the profile's are added; one without the profile's → `422` | lws10-odrl-profile §11: a document whose policies use the profile MUST include both |
| 45 | `create` on a single data resource | Accepted, and never permits a create | §5: for `create`, a single target MUST identify a container; nothing is created in a data resource, so the target simply covers no container |
| 46 | `type` refinements on linkset writes | `eq`, `isAnyOf` and `isAllOf` hold by the resource's LWS class, which no write changes; anything else does not hold | The outcome of a linkset write is not known before it is made; the profile's kind restriction became a `type` refinement on the LWS class in R6, and a linkset write under one was allowed before |
| 47 | The URI of lws10-index in `conformsTo` | `https://www.w3.org/TR/lws10-index/`, on the `TypeIndexService` and the `TypeSearchService` | Each additional service SHOULD name the specifications that define it (§5.1.4), but lws10-index, unlike the webhook suite, does not say what its URI is. §5.1.5 identifies a W3C specification by the URI of its latest version, which this will be; it is not published at `/TR/` yet. *`lws-server` uses the same URI* |
| 48 | `conformsTo` of the access services | The ODRL access profile's URI alone, not lws10-access's | lws10-access §4 gives the property on these services a meaning of its own, the access profiles supported at the endpoint, and its example lists the profile alone, since #317 too; a client that read every value as a profile would take lws10-access for one |
| 49 | `conformsTo` of capabilities | None | OPTIONAL (§5.1.1). Without one, `MoveResource` is of the version of LWS Core that the `StorageRoot` names (§5.1.5); no specification defines `PatchSupport` yet ([D3]) |

---

## 13. Decisions for review

| # | Decision | Recommendation |
|---|---|---|
| **D1** | Module split: `lws` / `lws_authz` / `lws_storage`, plus optional modules | As in [§3.1](#31-modules). `lws_storage` depends on `lws_authz`, not the reverse |
| **D2** | URL layout | `{prefix}/{slug}/` storage, `…/root/` root, services beside the root |
| **D3** | `PatchSupport` capability IRI | Same IRI as `lws-server` (`lws#PatchSupport`, not yet in the vocabulary); clients rely on `Accept-Patch` |
| **D4** | LWS agents vs Drupal users | Agents are not users by default; the `lws_agent_users` add-on maps them (D15) |
| **D5** | Policy model | The ODRL access profile (lws10-odrl-profile) *is* the policy model; the permissions of a grant's Agreements map 1:1 to policies (since R6; its `AccessPolicy` objects before) |
| **D6** | Policy scope | Recursive over containment, for the asset collection of a container (the profile's own, since R6) |
| **D7** | `purpose` | Fail closed |
| **D8** | Hosting | Recommend a separate cookie-less hostname for LWS; always send `CSP: sandbox` |
| **D9** | PHP LWS client | Runtime dependency for primitives, with upstream additions: `JsonPatch::apply`, RSA verification, `WebhookSigner`, Packagist. **Decided: reuse** (Q4) |
| **D10** | Entities over custom tables | Content entities for storages, resources, policies, grants, requests and subscriptions. This gives Views, admin UI and hooks; hot paths use direct SQL where the entity query is too slow |
| **D11** | Content storage | Managed `file` entities, one per content version, in a stream wrapper (`private://` by default). Atomic reference swap; usage-aware deletion; core file validators apply; direct `/system/files` downloads denied |
| **D12** | Cookies on LWS routes | Never; `lws_bearer` only |
| **D13** | AS issuer | The LWS base URL: the site origin for a site at the root of its host, so its metadata sits exactly at `/.well-known/lws-configuration`; with the path for a site below it, whose metadata is at that URL followed by the path (RFC 8414 §3.1; changed 2026-10-14, [§6.2](#62-authorization-server-metadata-oauth-profile-524)) |
| **D14** | Build order | A1 before S2: no unauthenticated mode, ever |
| **D15** | External agents as Drupal users | Optional add-on `lws_agent_users` over contrib `externalauth`; `link_only` by default (Q9); roles as assignees, blocking, a restricted bypass permission |

---

## 14. Open questions

1. **Q1. Native storage only, or project Drupal content too?** This design makes Drupal a host for
   LWS storages. If "expose Drupal" should also mean "nodes, media and users readable over LWS",
   `lws_projection` ([§7.4](#74-lws_projection-drupal-content-as-lws-resources)) moves up the plan.
   Which matters more to you? *Decided 2026-10-09: both, with Drupal content projected by the
   optional `lws_projection`* (S8).
2. **Q2. How are storages provisioned?** Created by an admin or through Drush only, or one storage
   per Drupal user automatically (needs `lws_identity`)?
3. **Q3. Should Drupal also be an identity provider?** `lws_identity` (CID documents for users,
   with OpenID through `simple_oauth`) would make the site a complete stack. Is that in scope, or
   is the Keycloak `lws-authn` the IdP? *Decided 2026-10-09: `lws_identity`, as an optional
   module* (step I1): agent URIs, documents and keys, with OpenID through providers the site
   configures, such as Keycloak `lws-authn`, as Drupal itself is not one.
4. **Q4. Coupling to `ebremer/lws-client`.** *Decided 2026-10-08: reuse it.* `JsonPatch::apply()`
   was added with S4, RSA verification with A5, and a `WebhookSigner` with S6. The client still
   needs a tagged release, so that a release of this module can require a version rather than its
   `main` branch; Packagist only before a drupal.org release (Q8).
5. **Q5. Separate storage hostname.** Should it be a hard requirement, or a recommendation with a
   status-report warning (as designed)?
6. **Q6. DPoP.** `lws-server` supports DPoP-bound tokens. Is DPoP wanted for 1.0, or later (A6)?
7. **Q7. Directly presented credentials.** `lws-server` accepts them by default. Should Drupal
   offer that as an opt-in, for clients that predate token exchange?
8. **Q8. Release home.** drupal.org project `lws` (requires the client on Packagist), GitHub only,
   or both? *Decided 2026-10-09: GitHub only, for now.* Releases are tags of this repository; a
   drupal.org project can follow later, once the client is on Packagist.
9. **Q9. Provisioning default for `lws_agent_users`.** `link_only`, as designed, or `provision`?
   Provisioning makes role-based sharing work for agents nobody has linked, at the cost of an
   account per agent ever seen. *Decided 2026-10-09: `link_only`, as designed.* `provision`
   stays a mode a site can choose.

---

## Appendix A: Core MUST checklist

Each MUST in LWS Core (the WD of 2026-12-18), the LWS OAuth Profile, the LWS Access Requests and Grants and the LWS ODRL Access Profile (EDs as of 2026-12-15) that falls on a server, and the step that delivers it.

| § | Requirement | Step |
|---|---|---|
| OAuth Profile 5.2.1 | `401` carries `WWW-Authenticate` with `realm`, an absolute URI, the realm URI of the URL requested (#325, R6), and `resource_metadata` (RFC 9728), the URL of the protected resource metadata of the URL requested, which names an authorization server (drafts of 19 October 2026; `as_uri` and `realm` before). The `Link` to the storage, which it required from 19 October to 15 December 2026, is core §6.1.2's | A1, R6, [§6.7](#67-protected-resource-metadata-and-the-401-challenge) |
| OAuth Profile 5.2.4 | AS metadata (RFC 8414) at `/.well-known/lws-configuration`; the `https` subject identifier type supported, and `"https"` in `subject_identifier_types_supported` (#312, R4) | A2, R4 |
| OAuth Profile 5.2.5.1 | Token endpoint supports token exchange; `resource` required: the URL requested, whose realm the server works out and puts in `aud`, refusing one of no realm it issues tokens for with `invalid_target` (RFC 8707; #325, R6; a known, trusted storage before); all presented tokens validated | A2, R6 |
| OAuth Profile 5.2.5.2 | RFC 6749 §5.1 response; RFC 9068 token with `sub`, `iss`, `client_id`, `aud`, `exp`, `iat`, `jti`; §5.2 errors | A2 |
| OAuth Profile 5.2.6.2 | Signature (from `jwks_uri`, key rotation), `iss`, `aud` including the realm URI of the target, the storage URI (a single `aud` before 19 October 2026), `exp`/`nbf`/`iat`; `401` with a conforming challenge, `realm` and `resource_metadata` (R6), and `error` on failure; deny when policy forbids | A1, A3, R6 |
| 5.1.1, 5.1.4 | Description: `id` = storage URI, `type` ∋ `Storage`, `service` with `StorageRoot`, whose `conformsTo` contains `https://www.w3.org/TR/lws10-core/`; each `conformsTo` a set of URIs (#317, R7) | S1, R7 |
| 5.1.2 | `Link rel="…lws#storage"` on every `GET`/`HEAD`; storage URI returns `application/cid` (`application/lws+cid` before 23 November 2026, R3) | S1, R3 |
| 5.1.5 | A `conformsTo` lists the URI of each version of a specification that the service or capability implements (#317, R7) | R7 |
| 5.1.6 | `@context` begins `[cid/v1, lws/v1]` (§5.1.5 before 18 December 2026) | S1 |
| 6.2 | `rel="up"` on every non-root resource | S1–S2 |
| 6.3 | Atomic membership on create and delete; no orphans, no cycles | S2 |
| 6.5 | A listing includes every readable member | S3, A3 |
| 7.1 | `id`, `type`, `totalItems`, `items` (empty array when empty); item `id` and `type`; `representations` for data resources, each with `format` (and `size`), the stored media type among them (a `format` of their own before 23 November 2026, R3) | S3, R3 |
| 8.1 | A linkset for every container and data resource, made and deleted with it, `application/linkset+json`, discoverable by `rel="linkset"`; every link context object with an explicit `anchor`; the read-only `linkset`, `describedby` and `lws#storage`, once each, anchored at the resource, unchangeable (a write that tries is refused); `type` with the LWS class; `up` once, but none for the root; links of other relations, about any context, managed by clients (#323, R5). Before 14 December it also asked of linksets `Allow` with `GET` and `PATCH`, `Accept-Patch: application/json-patch+json`, JSON Patch and `ETag`, which they still have | S4, R5 |
| 8.2 | An auxiliary description resource for every container and data resource, made and deleted with it, available as `text/turtle` (#323, R5) | R5 |
| 9 (intro) | Operations are atomic | S2 |
| 9.1 | `201` + `Location`; `up`, `linkset` (+ `type`) links; server metadata not overridable by client links; creating a container needs the `lws#Container` type link; missing container → *Target Not Found*, `404`, for whoever may create there (#263, R2), one container level per create; metadata initialization includes the linkset and the description (R5) | S2, S4, R5 |
| 9.2 | Range requests; `ETag`; every link of the linkset as a `Link` header, `linkset`, `up` and `type` among them (#323, R5); `HEAD` supported | S2, R5 |
| 9.3 | PUT/PATCH change content only, unless `Prefer: set-linkset` (then honoured or `501`/ignored); JSON Patch supported; `412` on a failed precondition | S2, S4 |
| 9.4 | Atomic removal from the parent; non-empty container without recursion → `409`; `204`; `403` vs `401` | S2, A1 |
| 9.5 (Moving Resources) | A storage that lets clients move resources describes `MoveResource` (`appliesTo`, `preservesIdentifier`); one that does not refuses a change of `up`. The destination is an existing container; no cycles; atomic; delete on the resource (recursively for a container) and create in the destination authorized first; content and user metadata kept; `200` with the linkset and `Content-Location` when the identifier changes; one `Move` with `origin` and `target` | R1, [§5.8](#58-moving-resources) |
| 10.x | `NotificationService`, data model, authorization at subscription and at delivery (if advertised) | S6 |
| lws10-access 4–8 | Services advertised, conforming to the profile by its URI (R6); `Location` on `POST`; JSON-LD serialization, with the LWS context and the profile's (R6) (core §10 before 3 December 2026, R4) | A4, R6 |
| lws10-odrl-profile 4–11 | Each item of `access` an ODRL `Request` or `Agreement` of the profile, with permissions; an Agreement's permissions name their `assigner`; the actions `read`, `modify`, `create` and `delete`; targets that are single resources or the `AssetCollection`s of containers; the constraints `client`, `purpose` and `dateTime`, and the refinements `format` and `type`, all of which must hold; right operands in their JSON-LD form; both contexts (if advertised) (#324, R6; `AccessPolicy` objects before, and core §10.3 before 3 December 2026, R4) | A3, A4, R6 |
| 11.1 | Description serializable as `application/cid`; containers support JSON-LD in the LWS profile, naming the profile in `Content-Type` (`application/lws+json` before 23 November 2026, R3); an RDF media type with the LWS profile is chosen only if the server produces the profile in it, and then names it (`lws+json`/`ld+json`/`json` equivalence before 19 October 2026); pagination `first`, `next`, `200` | S1, S3 |
