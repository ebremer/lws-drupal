# lws-drupal

Drupal 12 modules that make a Drupal site a [W3C Linked Web Storage (LWS)
1.0](https://w3c.github.io/lws-protocol/) server, following the specifications
as they stood on 18 December 2026: the core [Working Draft of 18 December
2026](https://www.w3.org/TR/2026/WD-lws10-core-20261218/), and the editor's
drafts of its companions, the LWS OAuth Profile, the LWS Access Requests and
Grants and the LWS ODRL Access Profile (of 15 December 2026) and the webhook
notification suite (of 18 December 2026) among them. The design, and the plan
for building it, is in [DESIGN.md](DESIGN.md).

| Module | What it does |
|---|---|
| `lws` | The LWS URL space under `/lws`, problem details, content negotiation, CORS, the guard on outbound requests, settings |
| `lws_authz` | Access tokens: the site's own authorization server, trusted external ones, token validation, the access decision |
| `lws_storage` | Storages and their resources: the storage description, containers, data resources, linksets, the administration pages, console commands |
| `lws_notify` | Notifications: the notification service, webhook subscriptions, and signed deliveries of changes and of access requests and grants (optional) |
| `lws_index` | The type index and type search services: the types of what an agent may read, and the resources that match a filter on types and links (optional) |
| `lws_identity` | Agent identities for Drupal users: an agent URI with a controlled identifier document naming their keys and OpenID Providers, and optionally a storage each (optional) |
| `lws_agent_users` | LWS agents as Drupal users: access policies for Drupal roles, blocking an account to bar its agent, a permission to bypass access policies, and optionally an account for every agent (optional; needs `externalauth`) |
| `lws_projection` | Drupal content as LWS resources: read-only storages of the nodes, media, terms or other content a visitor may view, as JSON, kept up to date (optional) |

## Status

**Drupal 12.** The modules need Drupal 12 and PHP 8.5, and no longer run on
Drupal 11. Their commands are commands of Drupal's own console now,
`vendor/bin/dr`, written `dr` below, and no longer Drush's: see
[Commands](#commands).
Before it **step R7, the specifications of 18 December 2026** (DESIGN.md §10): a storage
description says which specifications, and which versions of them, the storage
implements (#317). Each service lists their URIs in its `conformsTo`:
`https://www.w3.org/TR/lws10-core/` on the `StorageRoot`, where it is required,
`https://www.w3.org/TR/lws10-notifications-webhook/` on the
`NotificationService`, `https://www.w3.org/TR/lws10-index/` on the type index and
type search services, and the ODRL access profile on the access services, as
before. There is nothing to update on a site.
Before it **step R6, the editor's drafts of 15 December 2026**: the LWS
OAuth Profile no longer depends on LWS Core (#325). A `401` names its **realm**,
the storage, whose URI the audience of an access token includes; a client asks
for a token with the URL it requested as the `resource`, and the site's
authorization server works out the realm from it, as it still does from the
storage URI that clients of the earlier drafts send. And the access profile is
a valid **ODRL profile** (#324): each item of an access request or grant is an
ODRL `Request` or `Agreement`, with a `uid`, the profile as its `profile`, and
permissions, each with its `assigner` in a grant; a target is a single resource,
or the `AssetCollection` of a container and everything in it, narrowed by
`format` and `type` refinements; right operands are JSON-LD node and value
objects; documents include the profile's context,
`https://www.w3.org/ns/lws/odrl/v1`, and the access services conform to
`https://www.w3.org/TR/lws10-odrl-profile/`. Stored policies, requests and
grants are rewritten as the profile has them now (`dr updatedb`), and permit
what they did; documents in the earlier form are refused.
Before it **step R5, the editor's drafts of 14 December 2026**: LWS Core
has a section on metadata of its own (#323). Every container and data resource
has an **auxiliary description resource**, at
`/lws/{storage}/description/{uuid}`: RDF about it that clients write, in Turtle,
the empty graph until they do. Its linkset links it with a `describedby` that the
server manages, beside `linkset` and the storage, which no client may change;
the `describedby` links clients had set are kept in the descriptions
(`dr updatedb`). A linkset may also hold links about other contexts, and
every read of a resource sends every link of its linkset as a `Link` header.
Before it **step R4, the specifications of 3 December 2026**: access
requests and grants, and the ODRL access profile, left the core draft for
documents of their own,
[lws10-access](https://w3c.github.io/lws-protocol/lws10-access/) and
[lws10-odrl-profile](https://w3c.github.io/lws-protocol/lws10-odrl-profile/),
word for word; an OpenID Connect ID Token's `aud` must now include its client,
`azp`, from every provider; and the authorization server's metadata always lists
the `https` subject identifier type.
Before it **step R3, the drafts of 30 November 2026**: JSON-LD in the LWS
profile (`application/ld+json; profile="https://www.w3.org/ns/lws/v1"`) in place
of `application/lws+json`, the storage description as `application/cid`, and each
listed data resource's `representations`; clients of the earlier drafts that ask
for the old media types still get them. Authentication and authorization are now
the LWS OAuth Profile's, unchanged. It needs `ebremer/lws-client` `d3202ec`.
Before R3, **step R2, the drafts of 9 November 2026**: a create in a container
that does not exist is *Target Not Found* (`404`), which it already was. Before
that **step R1, the drafts of 19 October 2026**: the authorization
server found through protected resource metadata (RFC 9728), the LWS profile,
and moving resources. After S1, storages, A1, access tokens, S2, data
resources, S3, pagination, S4, metadata and JSON Patch, A2, the authorization
server, A3, access policies, A4, access requests and grants, S5, hardening and
the administration pages, A5, OpenID Connect, S6, notifications, S7, the type
index, I1, agent identities, U1, agent users, and S8, projections. Storages are created at *Content ›
LWS storages* or with commands; everything in them is managed over HTTP, with
access tokens the site issues itself, for self-signed credentials or OpenID
Connect ID Tokens, by their controllers and by the agents their access policies
allow:

| Request | Response |
|---|---|
| `GET /lws/{storage}/` | The storage description (`application/cid`, or `application/lws+cid`/`ld+json`/`json` by `Accept`), to anyone |
| `GET`/`HEAD` a container | A listing in JSON-LD in the LWS profile (`application/ld+json; profile="https://www.w3.org/ns/lws/v1"`, or `application/lws+json`/`json` when asked for) with each member's type, representations (media type and size) and modification time, in pages (100 members by default) linked with `first`, `next`, `prev` and `last`. `Content-Type` always names the profile for JSON-LD; there is no Turtle or other RDF (`406`), in the profile or not |
| `GET`/`HEAD` a data resource | Its bytes, with byte ranges (`206`, `416`) |
| `POST` to a container | `201` and `Location`: a data resource from the body, or a container with `Link: <https://www.w3.org/ns/lws#Container>; rel="type"`. The `Slug` header suggests the name |
| `PUT` a data resource | `204`: its content replaced. There is no create-by-`PUT` |
| `PATCH` a JSON data resource | `204`: a JSON Patch (`application/json-patch+json`) applied, all or nothing (`409` if a `test` fails) |
| `DELETE` | `204`. A container that is not empty needs `Depth: infinity` (`409` otherwise) |
| `GET`, `PUT`, `PATCH /lws/{storage}/meta/{uuid}` | The linkset of a resource (`application/linkset+json`): its own links first, the server's (`linkset`, `describedby` to its description, the storage, its parent and types) and those clients manage, then the links clients set about other contexts, each with its `anchor`. Server-managed links cannot change (`409`), but for `up`: another container there moves the resource, and the answer is `200` with the linkset ([Moving resources](#moving-resources)) |
| `GET`, `PUT /lws/{storage}/description/{uuid}` | The auxiliary description of a resource: RDF about it, in Turtle (`text/turtle`), as a client last wrote it, the empty graph until one does. A `PUT` replaces it with a Turtle document, which must parse (`400`), up to 1 MiB, within the quota; it is neither created nor deleted on its own (`405`). Read and write access to it are those to the resource |
| `GET`/`HEAD` a former URI of a moved resource | `301` with `Location`, to an agent who may read the resource where it is now; anyone else gets what they would if nothing had moved |
| `Link` headers on `POST`; with `Prefer: set-linkset`, on `PUT` and `PATCH` | Set the links clients manage, such as types (`rel="type"`) and licenses; server-managed relations, `describedby` among them, are ignored. Every read sends every link of the linkset back as a `Link` header |
| `If-Match`, `If-None-Match`, `If-(Un)Modified-Since` | `304` or `412` as RFC 9110 says |
| `POST /lws/{storage}/access/requests/` | An access request (`AccessRequest`, JSON-LD in the LWS profile) for the agent itself |
| `POST /lws/{storage}/access/grants/` | An access grant, by a controller: its policies take effect at once |
| `GET` either service, or an entry | The requests and grants the agent may see: all of them for a controller, else its own and the grants that name it |
| `DELETE` an entry | Cancels a request (its agent or a controller), or revokes a grant (a controller), at once |
| `POST /lws/{storage}/notifications/` | With `lws_notify`: a `WebhookSubscription` (JSON-LD in the LWS profile) to resources the agent may read, delivered to its `inbox` ([Notifications](#notifications)) |
| `GET` the service, or a subscription | The agent's live subscriptions, as an LWS container; a subscription's state, to its agent and the controllers |
| `DELETE` a subscription | Cancels it (its agent or a controller) |
| `GET /lws/{storage}/types/index` | With `lws_index`: the distinct types of the resources the agent may read, as a paged `TypeIndex` ([Type index and search](#type-index-and-search)) |
| `QUERY /lws/{storage}/types/search` | With `lws_index`: the resources the agent may read that match an `application/lws-query+json` filter on types and links, as a paged `ContainerPage` |
| `GET /lws/agents/{uuid}` | With `lws_identity`: an agent's controlled identifier document (`application/cid`, or `ld+json`/`json`), to anyone ([Agent identities](#agent-identities)) |
| `GET /lws/roles/{role}` | With `lws_agent_users`: `404`. A role URI names a Drupal role as the assignee of access policies, and nothing else ([Agent users](#agent-users)) |
| `GET /lws/{projection}/root/{entity type}/{bundle}/{id}` | With `lws_projection`: an entity a visitor may view, as JSON (`application/json`), in a read-only storage ([Projections](#projections)) |
| `GET /.well-known/lws-configuration` | The authorization server's metadata (RFC 8414) |
| `GET /.well-known/oauth-protected-resource/lws/{storage}/…` | The protected resource metadata (RFC 9728) of a URL of a storage: that URL, character for character, and the storage's authorization server, to anyone; the same for every URL of the storage. `404` for one that names no storage |
| `POST /lws/oauth/token` | Token exchange (RFC 8693): a self-signed credential or an OpenID Connect ID Token, and the URL requested, for an access token to its realm, the storage |
| `GET /lws/oauth/jwks` | The keys that sign access tokens |
| No token, or a rejected one | `401` with a Bearer challenge whose `realm` is the storage URI, which the audience of a token includes, and whose `resource_metadata` is the URL of the protected resource metadata of the URL requested, a `Link` to the storage, and, for a rejected token, `error`. By default also `as_uri` (the authorization server), for clients of earlier drafts |
| A valid token, but no policy allows it | `403`, or `404` with `lws.settings:conceal_existence` |
| Over the storage's quota | `507` |
| A body larger than the largest content, or than PHP's `post_max_size` for a `POST` | `413`, before any of it is read |
| A body shorter than its `Content-Length` | `400`: nothing is kept |

Successful responses carry `ETag` and `Link` headers (storage, type, parent,
linkset), and errors are RFC 9457 problem details. Every response in the LWS URL
space is sandboxed (`Content-Security-Policy: sandbox`). Content is kept as
managed files in the private file system and never served through Drupal's own
file routes, except to storage administrators, as attachments.

Listings show each agent only what it may read. An agent who may not read
everything in a container gets a page of its own: its `ETag` is of what it sees,
it has no `Last-Modified`, and a page examines at most 1,000 members
(`$settings['lws_storage_scan_limit']`), so it may hold fewer than the page
size and go on with `next`. Its `totalItems` counts the visible members among
the first 1,000, never more than there are (LWS Core §7.1 lets it be
approximate).

```sh
dr lws:storage:create alice --controller=https://id.example/alice --quota=1000000000 --page-size=50
dr lws:key:rotate                                   # a new signing key, as the web server's user
dr lws:as:add main https://as.example --default    # or trust another authorization server
dr lws:storage:list
dr lws:storage:delete alice
dr lws:gc                                           # sweep unreferenced content
```

## Administration

| Page | What it does |
|---|---|
| *Content › LWS storages* (`/admin/content/lws`) | The storages: all of them for storage administrators, and their own for owners with *Manage own LWS storages* |
| `/admin/content/lws/add`, `/admin/content/lws/{id}` | Add or edit a storage: label, slug (fixed once made), controllers, owner, authorization server, quota (such as `10 GB`), page size, whether changes need `If-Match`, and whether it is enabled |
| `/admin/content/lws/{id}/access` | Who may do what in it ([Sharing](#sharing)) |
| `/admin/content/lws/{id}/resources` | A read-only resource browser, which is a View (`lws_resources`, with Views): path, kind, media type, size, creator, and *Download* and *Create media item* |
| `/admin/content/lws/{id}/subscriptions` | With `lws_notify`: who subscribed to what, where it is delivered, and how deliveries fare; *Cancel* |
| `/admin/content/lws/{id}/delete` | Deletes it with everything in it; a large storage is blocked first and emptied in a batch |
| `/user/{uid}/lws-identity` | With `lws_identity`: the user's agent URI and keys; *Add a key*, *Remove*. For the user, with *Manage own LWS agent keys*, and for administrators of agents |
| `/user/{uid}/edit` | With `lws_agent_users`: *LWS agent URI*, the agent that acts as the user, and whether the account was made for one. For administrators of users |
| *Configuration › Web services › Linked Web Storage* | The base URL, path prefix and concealment; on the *Storages* tab, where content goes, the largest content, the largest recursive delete, the page size, whether changes need `If-Match` and what clients may move; on the *Notifications* tab, whether activities name their actor, the limits on subscriptions, and how deliveries are made and retried; on the *Type index* tab, the relations searches may filter on; on the *Agent identities* tab, the OpenID Providers agents' documents name and whether each new agent gets a storage; on the *Agent users* tab, whether agents without an account get one, within which limits, and when unseen ones go; on the *Projections* tab, the projections of Drupal content, each with its storage, the content it holds, the type of each bundle's resources, and whether anyone may read it |

*Create media item* (with Media) copies a data resource's content into a new,
unpublished Media item of a type made from a file. The copy is the site's: later
changes to the resource or to who may access it do not change it.

Creating storages, and everything else here but the access page, needs
*Administer LWS storages*. Whether users may create storages of their own is an
open question (DESIGN.md §14, Q2).

## Sharing

A storage's controllers may do anything in it. Anyone else may do what its
access policies allow. A policy is a permission of the ODRL access profile
([lws10-odrl-profile](https://w3c.github.io/lws-protocol/lws10-odrl-profile/)):

- **who:** an agent, everyone (`http://xmlns.com/foaf/0.1/Agent`, with or
  without a token) or every authenticated agent
  (`http://www.w3.org/ns/auth/acl#AuthenticatedAgent`);
- **may:** `read`, `create`, `modify`, `delete`;
- **in:** single resources, a container without what it contains, or the
  `AssetCollection` of a container, everything in it at any depth, which
  refinements on the `format` and the `type` may narrow, for example to
  containers or data resources;
- **if:** constraints on the `client`, the `purpose` and the `dateTime`, which
  must all hold, as must every refinement. What cannot be evaluated does not
  hold: a container has no format, a resource that does not exist has no format
  or types, and no request states a `purpose`.

The form on the access page and `lws:policy:add` take URIs: a container's, which
ends in a slash, means its asset collection, and *Resources* limits it to
containers or to data resources.

Listings show each agent only the members it may read. Removing a policy takes
effect on the next request.

Policies, grants and subscriptions name resources by URI, so a resource that
moves leaves those of its former URI behind: who may read it, and who hears of
its changes, is then decided where it is now, and a container's policies cover
what is moved into it ([Moving resources](#moving-resources)).

Over LWS, agents ask for access at the storage's `AccessRequestService`, and its
controllers grant it at its `AccessGrantService`
([lws10-access](https://w3c.github.io/lws-protocol/lws10-access/)): each item of
their `access` is an ODRL `Request`, or an `Agreement` whose permissions name
their `assigner`, of the profile, and a grant's permissions are stored with it,
and go when it is revoked. A policy without a `uid` is given one of its
document's. Requests wait on the access page, which approves them, granting
what they ask: each `Request` becomes an `Agreement` granted by the storage's
controller. Or it denies them.

Policies are managed at `/admin/content/lws/{storage id}/access` by storage
administrators and by a storage's owner with *Manage own LWS storages*, or with
commands:

```sh
dr lws:policy:add alice public --target=https://storage.example/lws/alice/root/public/
dr lws:policy:add alice https://id.example/bob --action=read --action=create --until=2026-12-31T23:59:59Z
dr lws:policy:add alice --json=permission.json      # a permission object of an ODRL policy
dr lws:policy:list alice
dr lws:policy:delete alice 3
```

## Moving resources

A client moves a resource to another container of its storage by changing the
`up` link in its linkset (LWS Core, Moving Resources), as the storage
description's `MoveResource` capability says it may, with a JSON Patch of the
document a `GET` of the linkset returns:

```http
PATCH /lws/alice/meta/0b6f… HTTP/1.1
Content-Type: application/json-patch+json
If-Match: "…"

[{"op": "replace", "path": "/linkset/0/up/0/href", "value": "https://storage.example/lws/alice/root/archive/"}]
```

- **A new URI.** URIs here follow the containment hierarchy, so a moved
  resource takes its new container's URI and its name, and the capability
  says `"preservesIdentifier": false`. Its name stays, unless the destination
  holds it already; then it takes one as for a taken `Slug` (`a.txt` →
  `a-1.txt`). The answer is `200` with the linkset, whose `anchor` is the new
  URI, and `Content-Location`: the linkset's URL, which does not change. A
  container moves with everything in it, which keeps its place in it.
- **What stays.** The content and its entity tag, the links clients manage
  (the same write may change them too), the creator, and the linkset's URL.
  The entity tags of both containers change, and a moved container's own.
- **Who may.** An agent who may change the linkset, delete the resource and,
  for a container, everything in it (as `DELETE` with `Depth: infinity`
  needs), and create in the destination, judged by its URI as a `POST` there
  would be: one who may not learns nothing of whether it exists. Otherwise
  `401` or `403` (`404` with concealment), and nothing moves.
- **What is refused,** with `409`: another storage, a URI that is not a
  container's, a container that does not exist, a container into itself or
  one it holds, an `up` with no target or with two, the root, and a path that
  would grow longer than 2,048 characters. A container holding more than the
  largest recursive delete answers `422`. An `up` may be a relative
  reference, resolved against the linkset's URL. Naming the container it is
  in already moves nothing (`204`).
- **Former URIs.** A `GET` or `HEAD` of a URI where nothing exists now, which
  a moved resource had, or which was below a moved container's, answers `301
  Moved Permanently` with the resource's URI, query and all, but only to an
  agent who may read it where it is: anyone else gets what they would if it
  had never been there. A resource made at a former URI takes it over, and a
  deleted one leaves no redirect.
- **Notifications.** A subscriber who may read the resource where it is now
  hears one `Move`, from `origin` to `target`; one who could read it only
  where it was hears a `Delete` of its former URI. Nothing is announced of
  what a moved container holds.
- **Turning it off.** *Moving resources* on the *Storages* tab of the LWS
  settings (`lws_storage.settings:move_applies_to`): data resources,
  containers, both (the default) or neither. Then the capability names only
  those, or is not described at all, and any other change of `up` answers
  `409`. Read-only storages, as projections are, describe none.

## Notifications

With `lws_notify` enabled, each storage description advertises a
`NotificationService` that offers `WebhookSubscription`s (LWS Core §10,
[lws10-notifications-webhook](https://w3c.github.io/lws-protocol/lws10-notifications-webhook/)).
An agent subscribes with a `POST` of its `topic`s, the resources it is about,
and an `inbox`:

```json
{"type": "WebhookSubscription", "topic": ["https://storage.example/lws/alice/root/notes/"], "inbox": "https://app.example/inbox", "expires": "2026-12-31T23:59:59Z"}
```

- **Subscribing.** The agent must be able to read every topic (`403`
  otherwise), with the token's client. A container covers everything in it, at
  any depth; a data resource only itself; the storage URI stands for its root
  container. The inbox must pass the same guard as other outbound requests
  (`422` otherwise). A subscription lasts at most 30 days by default, an agent
  holds at most 20 at a storage (`429`), and the answer is `201` with
  `Location` and the subscription's `expires`.
- **What is delivered.** Each change to a covered resource becomes an Activity
  Streams `Create`, `Update`, `Delete` or `Move`, if the subscriber may read
  the resource when the change is made: removing someone's access stops their
  notifications at once. A move goes to subscriptions that covered the
  resource where it was or cover it where it is ([Moving
  resources](#moving-resources)). The changes of one request go in one notification
  per subscription. Who made a change is withheld unless the settings say
  otherwise. A new or deleted access request or grant is announced to the
  inbox it names, and a grant made by approving a request to the request's
  inbox (lws10-access §8).
- **How.** A `POST` of the `Notification` (JSON-LD in the LWS profile) after the
  response is sent, signed with HTTP Message Signatures (RFC 9421) over
  `@method`, `@scheme`, `@authority`, `@path`, `content-type` and
  `content-digest` (RFC 9530, SHA-256). The key is the site's, published in
  every storage description as a verification method `{storage}#{kid}`
  referenced from `authentication`; `WebhookVerifier` in
  [lws-client](https://github.com/ebremer/lws-client) checks such deliveries.
- **When an inbox fails.** A `5xx`, a `429` or no answer is tried again after
  2 seconds, then after 1, 10 and 60 minutes and 6 hours, the later ones on
  cron. Five failed deliveries in a row deactivate the subscription, and a
  `410 Gone` at once. A deactivated or expired subscription shows
  `"active": false` for a week, then is deleted.

```sh
dr lws:notify:list alice                # the subscriptions to a storage
dr lws:notify:cancel alice <uuid>
dr lws:notify:key:rotate                # a new webhook signing key, as the web server's user
dr queue:run lws_notify_delivery        # deliver what waits for cron now
```

## Type index and search

With `lws_index` enabled, each storage description advertises a
`TypeIndexService` and a `TypeSearchService`
([lws10-index](https://w3c.github.io/lws-protocol/lws10-index/)). A search is
an HTTP `QUERY` (RFC 10008) whose body is a filter in conjunctive normal form:
each member names a relation, and holds groups that must all match, each an
IRI or an array of IRIs of which one must.

```http
QUERY /lws/alice/types/search HTTP/1.1
Content-Type: application/lws-query+json

{"type": [["https://schema.org/Person", "http://xmlns.com/foaf/0.1/Person"], "https://www.w3.org/ns/lws#DataResource"],
 "profile": ["https://shapes.example/PersonShape"]}
```

- **What is indexed.** Each resource's types, as its `Link` headers and
  linkset declare them, with its class (`lws:Container` or
  `lws:DataResource`), and the targets of the other links its clients set. The
  index changes in the same transaction as the resource, so it is never
  behind.
- **Types read from content,** if the *Type index* settings turn it on
  (`lws_index.settings:content_types.enabled`; off by default). Turtle and
  N-Triples content up to `content_types.max_bytes` (256 KiB) is parsed as it
  is saved, and the IRIs it gives the resource itself with `rdf:type`
  (`<> a <https://schema.org/Note> .`) are indexed, searched and filtered
  exactly as declared types are, up to 64 of them. Content that does not parse
  states no type and is stored all the same. They are not added to the linkset.
  JSON-LD is not read, so no remote context is ever fetched. After turning it on
  or off, `dr lws:index:rebuild` reads the content stored before.
- **Which relations a search may filter on.** `type`, and the descriptive
  relations listed on the *Type index* settings tab: by default `about`,
  `author`, `cite-as`, `describedby`, `license`, `profile` and `related`.
  Since the drafts of 14 December 2026 `describedby` is the server's, to a
  resource's auxiliary description, so clients set it no more and a filter on
  it finds nothing.
  Structural relations, such as `up` or `self`, never. The list is not
  published: a filter on any other relation finds nothing, as one on a target
  nothing declares does.
- **What an agent sees.** Only the resources it may read, and the types they
  bear, decided when it asks: removing someone's access removes their results
  at once. Searching needs no token; without one, an agent finds what is
  public. As for listings, an agent who may not read the whole storage has
  each resource checked, a page examines at most
  `$settings['lws_storage_scan_limit']` resources, and `totalItems` counts
  what it may see among the first of them.
- **Pages.** Results come in the order resources were made, types in code
  point order, both in pages of the storage's page size, linked with `first`
  and `next`. A search's page links are read with `GET`: each carries the
  filter, encrypted, so the server keeps nothing between pages.
- **Errors.** `400` without a `Content-Type`, or for a body that is not a
  filter (an empty group, a value that is not an absolute IRI); `415`, with
  `Accept-Query`, for another query format; `406` when `Accept` excludes JSON;
  `422` for a filter of more than 32 groups, 64 IRIs or 4,096 bytes, which is
  never narrowed instead; `404` for a page link that is not one.
  `OPTIONS` answers `Allow: GET, HEAD, QUERY, OPTIONS` and
  `Accept-Query: application/lws-query+json`.

```sh
dr lws:index:rebuild                    # index every resource again
```

## Agent identities

With `lws_identity` enabled, users with the *Have an LWS agent identity*
permission have an agent: an agent URI,
`https://site.example/lws/agents/{user UUID}`, by which LWS storages here and
elsewhere know them. It serves a controlled identifier document (CID 1.0,
`application/cid`, or `ld+json`/`json` by `Accept`) to anyone, and says nothing
about the user but:

- **Keys,** for self-signed credentials
  ([lws10-authn-ssi-cid](https://www.w3.org/TR/lws10-authn-ssi-cid/)): the
  public keys the user adds on the *LWS identity* tab of their account, with
  *Manage own LWS agent keys*, or that a command adds, as `JsonWebKey`
  verification methods, `{agent URI}#{key ID}`. EC P-256 and P-384, Ed25519,
  and RSA of 2048 bits or more, up to 16; a private key is refused. A key may
  expire. A program that holds one signs a JWT whose `sub`, `iss` and
  `client_id` are the agent URI, whose `aud` is the authorization server and
  whose `kid` is the key ID, and exchanges it for an access token.
- **OpenID Providers** ([lws10-authn-openid](https://www.w3.org/TR/lws10-authn-openid/)),
  from the *Agent identities* settings tab: every agent's document names them
  as `lws:OpenIdProvider` services, so an ID Token one of them issues with the
  agent URI as `sub` stands for the agent. List only providers that issue such
  tokens for this site's users. Drupal is not an OpenID Provider itself.

This site's authorization server reads its own agents' documents directly,
never over HTTP and never cached: a key removed, or an account blocked, stops
working here at once, and elsewhere when the document is next read. An account
that is blocked or loses the permission has no document (`404`), and its keys
go when it is deleted.

**A storage for each agent,** if the settings turn it on
(`lws_identity.settings:provisioning.storage`; off by default; it needs
`lws_storage` and the canonical base URL): when an account first has an agent,
it gets a storage named after the user, such as `/lws/zoe-smith/`, controlled
by the agent and owned by the user. Only once: a storage an administrator
deletes is not made again, unless `dr lws:agent:provision` asks for it.

```sh
dr lws:agent:show alice                          # the agent URI and its keys
dr lws:agent:key-add alice key.pub.json --label=laptop --expires=2027-01-01
dr lws:agent:key-generate alice --label=bot > alice.jwk  # the private JWK is printed once, never stored
dr lws:agent:key-delete alice <kid>
dr lws:agent:provision alice                     # a storage for the agent
```

## Agent users

With `lws_agent_users` enabled (it needs the contrib
[`externalauth`](https://www.drupal.org/project/externalauth) module), an LWS
agent can act as a Drupal user. In its LWS requests, and only there, the agent
is that user:

- **Roles are assignees.** An access policy whose assignee is
  `https://site.example/lws/roles/{role}` applies to the agents of the users
  in that role, and one for `…/roles/authenticated` to every agent that acts as
  a user. A change of roles counts from the next request. Role URIs are
  identifiers only, and answer `404`.
- **Blocking bars the agent.** The agent of a blocked user gets `403` for
  everything in the LWS URL space, its own storages included, and its
  subscriptions get no notifications. Unblocking lets it in again, with the
  same tokens.
- **Bypass LWS access policies,** a restricted permission, makes the agent a
  controller of every storage, for support staff. No other Drupal permission
  gives any LWS access. User 1 has it, as it has every permission, so with
  `lws_identity` user 1's own agent controls every storage, unless the site
  turns the super user off (`security.enable_super_user: false` in
  `services.yml`).
- **Attribution.** The files of what the agent writes are the user's, and the
  log names the user. When the account is deleted, the files go to
  Anonymous; the content stays.

Which agents act as users:

- **Linked agents.** An administrator of users sets *LWS agent URI* on the
  user's edit form, or a command does. A user has at most one, and an agent acts
  as at most one user. The link is kept in externalauth's authmap.
- **This site's own agents.** With `lws_identity`, each user's own agent URI
  acts as that user, without a link.
- **Every other agent, in provision mode** (the *Agent users* settings tab;
  off by default). The first valid token of an agent without an account makes
  one for it: no password or e-mail address, a name such as
  `lws-agent-3f9a…`, and the roles the settings give, never an administrator
  role. Such an account cannot log in. It can be limited to tokens of listed
  authorization servers, or to agent URIs that start with listed prefixes, and
  to so many accounts an hour (100 by default). Pseudonymous identifiers make
  an account each. Cron deletes the accounts made this way once unseen for as
  many days as the settings say, their content given to Anonymous.

The access token only ever authenticates requests in the LWS URL space. It
never yields a session, and no other route sees the user.

```sh
dr lws:agent-users:link bob https://bob.example/profile#me
dr lws:agent-users:find https://bob.example/profile#me   # the user, its groups, whether it is blocked
dr lws:agent-users:unlink bob
dr lws:agent-users:prune                                 # now, rather than at cron
```

## Projections

With `lws_projection` enabled (it needs core's Serialization module), Drupal
content can be read over LWS. A projection, on the *Projections* tab of the LWS
settings, names a storage and the content types, media types, vocabularies or
other bundles it holds. It makes that storage, read-only, with a container for
each entity type and bundle, `root/{entity type}/{bundle}/`, holding a JSON
data resource for each entity a visitor may view, named after its ID, such as
`/lws/content/root/node/article/12`:

- **As a visitor sees it.** Only what an anonymous visitor may view, with only
  the fields a visitor may view, serialized as core's REST module serves it
  (`application/json`). Unpublished content is not there.
- **Kept up to date.** Saving or deleting an entity changes its resource when
  the request ends. What did not change is not written again, so entity tags
  and notifications follow real changes. A change to the anonymous role's
  permissions, or to the projection, syncs it on cron, and
  `dr lws:projection:sync` does it at once. Changes that save no entity,
  such as a path alias, wait for the next sync.
- **Typed and linked.** A bundle can be given a type URI, such as
  `https://schema.org/Article`, which its resources declare (`rel="type"`), so
  the type index finds them. Each resource's linkset links the entity's page as
  `alternate`.
- **Read-only.** Every write gets `403`, from controllers too. Who may read is
  the storage's: *Anyone may read it* adds a public read policy; otherwise its
  access page and access requests decide, as for any storage.
- A projection only manages a storage it made itself. Deleting it leaves the
  storage as an ordinary one, with what was projected.

```sh
dr lws:projection:sync            # every projection, now
dr lws:projection:sync content    # one
```

## Access tokens

A storage accepts RFC 9068 access tokens (`typ: at+jwt`, signed with ES256,
ES384, EdDSA, RS256, RS384, RS512, PS256, PS384 or PS512) from one authorization server: its own, set with
`lws:storage:create --authorization-server=<id>`, or the site's default. A token
must name that server as `iss` and include the storage URI, the realm of its
resources, in `aud` (LWS OAuth Profile §5.2.6); the site's own server issues
tokens for the storage alone.

Clients find the server from a refusal. A `401` names its `realm`, the storage
URI, and, in `resource_metadata`, the protected resource metadata (RFC 9728) of
the URL requested, at `/.well-known/oauth-protected-resource` followed by that
URL's path and query, which names the URL and the storage's authorization
server (LWS OAuth Profile §5.2.1). The client asks for a token with the URL it
requested as the `resource`, and makes sure that the token's `aud` includes the
realm. The challenge also carries `as_uri`, which the drafts before 19 October
2026 used, until *Keep the challenge parameter of earlier drafts* is turned off
in the authorization settings (`lws_authz.settings:legacy_challenge`).

By default that server is the site's own, `local`. Its issuer is the LWS base
URL without a trailing slash. For a site at the root of its host that is the
origin, and its metadata is at `/.well-known/lws-configuration`. For a site
below it, say `https://host.example/site`, the issuer keeps the path and its
metadata is at `https://host.example/.well-known/lws-configuration/site`
(RFC 8414 §3.1). Its
token endpoint exchanges an authentication credential for a token to one of the
site's storages (LWS OAuth Profile §5.2.5), for 300 seconds by default and
never longer than the credential lives. The `resource` is a URL of the storage,
the one requested, or the storage URI, as clients of the drafts before 15
December 2026 send; the token's `aud` is the storage URI, the realm. Any other
`resource` is refused with `invalid_target`. It takes self-signed controlled
identifier credentials
([lws10-authn-ssi-cid](https://w3c.github.io/lws-protocol/lws10-authn-ssi-cid/)):
a JWT the agent signs itself, whose `kid` names a key of its controlled
identifier document. The subject may be an HTTPS URI, whose document is fetched,
a `did:key`, or a `did:web`. It also takes ID Tokens of OpenID Providers
([lws10-authn-openid](https://w3c.github.io/lws-protocol/lws10-authn-openid/)),
whose `sub`, `iss` and `azp` become the subject, issuer and client. Requests are
rate-limited per client address and per agent.

An ID Token is accepted from a provider in either of two ways:

- **The subject names it.** The subject's controlled identifier document has a
  service of type `https://www.w3.org/ns/lws#OpenIdProvider` whose
  `serviceEndpoint` is the token's `iss`. The provider's keys come from its
  OpenID Connect Discovery document, and the ID Token's `aud` must include this
  site's authorization server. Both can be turned off in the settings. Its
  `aud` must include its client, `azp`, whatever the settings
  (lws10-authn-openid §4).
- **It is configured.** Configured providers are listed at *OpenID Providers*,
  beside the authorization servers, or managed with `lws:op:add`, `lws:op:list`
  and `lws:op:delete`. Each can:
  - pin its keys;
  - accept ID Tokens that name only their client in `aud` (`--any-audience`),
    as Keycloak's do;
  - be trusted for any subject, without fetching the subject's document
    (`--any-subject`).

```sh
dr lws:op:add keycloak https://idp.example/realms/main --any-audience
```

The keys of the providers are verified as ES256, ES384, EdDSA or, for providers
such as Keycloak that sign with RSA, RS256 to RS512 and PS256 to PS512, with
keys of 2048 bits or more. SAML 2.0 assertions are not taken yet: that suite
will be a module of its own.

It signs with ES256 keys kept as JSON Web Key files, readable by their owner
only, in `$settings['lws_authz_key_directory']`, or `lws_authz/keys` in the
private file system. The first is made when it is needed; `dr lws:key:rotate`
makes a new one, and the old one is published until its tokens have expired.

Other servers are trusted at *Configuration › Web services › LWS authorization
servers* or with `lws:as:add`, `lws:as:list` and `lws:as:delete`; the settings
there choose the default server, the authentication suites, the token
lifetime, and whether challenges keep `as_uri`. A trusted server's
signing keys are either pinned (`--jwks=<file>`) or
fetched from the `jwks_uri` of its metadata at `/.well-known/lws-configuration`,
cached for an hour and fetched again when a token names an unknown key.

Fetches, of keys and of controlled identifier documents, go through a guard
against server-side request forgery: HTTPS only, and never to private, loopback
or link-local addresses. In development, origins can be exempted in
`settings.php`:

```php
$settings['lws_outbound_allowlist'] = ['http://localhost:8080'];
```

## Requirements

- Drupal 12, PHP 8.5 or later.
- [`ebremer/lws-client`](https://github.com/ebremer/lws-client), with
  `JsonPatch::apply()`, RSA verification and, for `lws_notify`, `WebhookSigner`,
  which is not on Packagist yet and has no release. A site that installs this module must name
  its repository and require its `main` branch itself:

  ```sh
  composer config repositories.lws-client vcs https://github.com/ebremer/lws-client
  composer require 'ebremer/lws-client:dev-main'
  ```
- [`pietercolpaert/hardf`](https://github.com/pietercolpaert/hardf) (MIT, no
  dependencies), a Turtle and N-Triples parser, for the types `lws_index` reads
  from content; Composer installs it with this module.
- For `lws_agent_users` only, [`drupal/externalauth`](https://www.drupal.org/project/externalauth)
  2.1 or later, which keeps the links of agents to users, and has only betas for
  Drupal 12 so far: `composer require 'drupal/externalauth:^2.1@beta'`.

## Commands

The commands below are Symfony commands that Drupal's console, `vendor/bin/dr`,
finds in the installed modules; `dr list lws` lists them, and `dr help <command>`
explains one. The lists they print are tables, or `--format=json` or
`--format=csv`, with every field. Messages go to standard error.

`dr updatedb` and `dr queue:run` are not Drupal's: they come with Drush 15, which
is optional (`composer require 'drush/drush:^15'`) and has no `drush` command of
its own any more. Without it, run `/update.php` and cron. Drush 13 and 14 do not
find the modules' commands.

## Upgrading a site from Drupal 11

1. On Drupal 11, install the last version for it, `64ca385` of 25 December 2026,
   and run the database updates.
2. Require `drupal/core-recommended:^12`, this module at a version for Drupal 12,
   and `drupal/externalauth:^2.1@beta` if the site has `lws_agent_users`, all in
   one `composer require … --with-all-dependencies`.
3. Run the database updates again. Storages, policies, keys and subscriptions
   stay as they are.
4. Change scripts that call `drush lws:…` to `dr lws:…`. `lws:storage:delete`
   asks as before, but only `--yes` (`-y`) deletes without being asked, and
   `--fields` is gone.

## Development with DDEV

The site is built with the
[ddev-drupal-contrib](https://github.com/ddev/ddev-drupal-contrib) add-on, which
puts a Drupal codebase (`web/`, `vendor/`) around this checkout and symlinks the
module into `web/modules/custom/lws`. This checkout's `composer.json` then acts
as the site's, and already names the lws-client repository.

```sh
ddev add-on get ddev/ddev-drupal-contrib   # once; commit the files it adds to .ddev/
ddev start
ddev poser                                  # builds the Drupal codebase
ddev symlink-project
# Data resources need a private file system:
echo "\$settings['file_private_path'] = '../private';" >> web/sites/default/settings.php
echo "\$config['lws.settings']['base_url'] = 'https://lws-drupal.ddev.site';" >> web/sites/default/settings.php
ddev launch /core/install.php               # install the site, with the profile Minimal
ddev exec vendor/bin/dr ex:install lws_storage --yes
ddev exec vendor/bin/dr lws:storage:create alice
curl -i https://lws-drupal.ddev.site/lws/alice/         # the storage description
curl -i https://lws-drupal.ddev.site/lws/alice/root/    # 401, naming its protected resource metadata
curl -i https://lws-drupal.ddev.site/.well-known/oauth-protected-resource/lws/alice/root/   # which names the authorization server
```

Checks, as CI runs them:

```sh
ddev exec vendor/bin/phpunit -c web/core web/modules/custom/lws
ddev exec vendor/bin/phpcs --standard=web/modules/custom/lws/phpcs.xml.dist web/modules/custom/lws
ddev exec vendor/bin/phpstan analyse -c web/modules/custom/lws/phpstan.neon.dist
```

## Without DDEV

Any Drupal 12 project can use the checkout through a Composer path repository.
[`.github/build-site.sh`](.github/build-site.sh) is the recipe CI uses:

```sh
sh lws-drupal/.github/build-site.sh drupal lws-drupal
cd drupal
SIMPLETEST_DB=sqlite://localhost//tmp/lws-test.sqlite vendor/bin/phpunit -c web/core web/modules/contrib/lws
```

CI runs the tests on SQLite, and again on MySQL 8.4, MariaDB 11.8 and
PostgreSQL 18. To do the same, point `SIMPLETEST_DB` at an empty database,
such as `mysql://root:secret@127.0.0.1/lws_test` or
`pgsql://postgres:secret@127.0.0.1/lws_test`.

## Deployment notes

- **Set the canonical base URL** at *Configuration › Web services › Linked Web
  Storage*, or `lws.settings:base_url`, for example `https://storage.example`.
  Left empty, LWS URIs are derived from the request's `Host` header, which is
  only acceptable in development. The status report warns about it, and about
  serving LWS from the same host as the site's own pages.
- **Give the authorization server a key directory** outside the web root, in
  `$settings['lws_authz_key_directory']`, or configure the private file system.
  Without one it cannot issue tokens, storages that trust it answer requests
  that need a token with `503`, and the status report says so. Run
  `dr lws:key:rotate` as the web server's user, which must be able to read
  the keys. A site below the root of its host, whose base URL has a path,
  needs the web server or a proxy to send
  `/.well-known/lws-configuration/<path>` to the site's own
  `/.well-known/lws-configuration`, and
  `/.well-known/oauth-protected-resource/<path>/…` to the site's own
  `/.well-known/oauth-protected-resource/…`.
- **Configure the private file system.** Data resources keep their content there,
  under `private://lws/`; until it is set they cannot be created, and the status
  report says so. Another stream wrapper can be chosen with
  `lws_storage.settings:scheme`.
- **Serve LWS over HTTPS.** Access tokens are bearer tokens. The status report
  counts plain HTTP as an error, except on a loopback host.
- **Request size.** *Largest content* (`lws_storage.settings:max_upload_bytes`)
  caps one write, and is refused with `413` before any of it is read. PHP's
  `post_max_size` limits `POST`, which creates, but not `PUT`, which replaces;
  the web server's body limit (Apache's `LimitRequestBody`, 1 GB by default)
  limits both. The status report warns when no largest content is set, or when
  it is larger than `post_max_size`.
- **Keep content out of the web server's reach.** The status report counts
  content in the public file system as an error: anyone who learned a file's
  location could download it, whatever LWS policy says.
- **Let clients find the authorization server.** The status report fetches
  the issuer's metadata, and the protected resource metadata of the first
  storage, as clients do, and warns if a proxy or the web server does not pass
  them to Drupal.
- **Run cron,** which deletes the files of recursively deleted resources and of
  deleted storages, and with `lws_notify` retries notification deliveries.
- **Notifications** (`lws_notify`) are signed with keys kept like the
  authorization server's, in `$settings['lws_notify_key_directory']` or
  `lws_notify/keys` in the private file system; without one they go unsigned,
  and the status report says so. They are delivered after each response is
  sent, which PHP-FPM does without keeping the client waiting. Run as an Apache
  module, PHP sends a response without a body, such as a `204` to `PUT` or
  `DELETE`, only once it is done, so the client waits for the deliveries too;
  the status report warns about it. There, either run PHP-FPM or turn off
  *Deliver at the end of the request* and run the delivery queue often. Inboxes
  must be HTTPS URLs of public hosts; in development, exempt others with
  `lws_outbound_allowlist`.
- **Let `QUERY` through.** Type searches use the HTTP `QUERY` method
  (RFC 10008). Apache and PHP pass it to Drupal, but some proxies, CDNs and
  web application firewalls refuse methods they do not know.
- **Web servers refuse some paths before Drupal sees them:**
  - Drupal's `.htaccess` answers `403` for any path segment that starts with a
    dot, such as `/lws/alice/root/.profile`. LWS never gives a resource such a
    name.
  - Apache answers `404` for an encoded slash (`%2F`) by default. LWS rejects
    those paths anyway.
- **Drupal runs `index.php` through `symfony/runtime`.** Its
  Composer plugin must be allowed (`allow-plugins.symfony/runtime`), or every
  page fails.
